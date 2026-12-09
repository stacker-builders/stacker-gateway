<?php

namespace App\Support;

use App\Models\KycDocument;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * P2.3 / R2-16 — quotas de volume (além do RateLimiter) para upload KYC autenticado.
 * Mensagens uniformes; sem PII nos erros.
 */
final class KycUploadQuota
{
    public static function assertCanStore(User $subject, string $kind, int $incomingBytes): void
    {
        $cfg = config('getfy.kyc_security', []);
        $maxDay = max(1, (int) ($cfg['max_uploads_per_day'] ?? 40));
        $maxKindDay = max(1, (int) ($cfg['max_replacements_per_kind_per_day'] ?? 8));
        $maxBytes = max(1, (int) ($cfg['max_total_bytes_per_user'] ?? 104_857_600));

        if (! Schema::hasTable('kyc_documents')) {
            return;
        }

        $uploadsToday = KycDocument::query()
            ->where('user_id', $subject->id)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($uploadsToday >= $maxDay) {
            throw ValidationException::withMessages([
                'upload' => 'Limite diário de envio de documentos atingido. Tente novamente amanhã.',
            ]);
        }

        $kindToday = KycDocument::query()
            ->where('user_id', $subject->id)
            ->where('kind', $kind)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($kindToday >= $maxKindDay) {
            throw ValidationException::withMessages([
                'upload' => 'Limite diário de substituições deste documento atingido. Tente novamente amanhã.',
            ]);
        }

        $used = (int) KycDocument::query()
            ->where('user_id', $subject->id)
            ->sum('size_bytes');

        $bytesToFree = (int) KycDocument::query()
            ->where('user_id', $subject->id)
            ->where('kind', $kind)
            ->active()
            ->sum('size_bytes');

        $projected = max(0, $used - $bytesToFree) + max(0, $incomingBytes);
        if ($projected > $maxBytes) {
            throw ValidationException::withMessages([
                'upload' => 'Limite de armazenamento de documentos atingido. Substitua um arquivo menor ou contate o suporte.',
            ]);
        }
    }

    /**
     * Marca ativos do kind como supersedidos e remove o blob do disco (metadados permanecem).
     *
     * @return int Bytes liberados no disco
     */
    public static function supersedeActiveKind(User $subject, string $kind): int
    {
        $freed = 0;
        $disk = Storage::disk('local');

        KycDocument::query()
            ->where('user_id', $subject->id)
            ->where('kind', $kind)
            ->active()
            ->get()
            ->each(function (KycDocument $old) use ($disk, &$freed) {
                $path = (string) ($old->disk_path ?? '');
                $size = (int) ($old->size_bytes ?? 0);

                $old->forceFill(['superseded_at' => now()])->save();

                if ($path !== '' && $disk->exists($path)) {
                    $disk->delete($path);
                    $freed += $size;
                    $old->forceFill([
                        'disk_path' => '',
                        'size_bytes' => 0,
                    ])->save();
                }
            });

        return $freed;
    }
}
