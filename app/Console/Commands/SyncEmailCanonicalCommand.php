<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\NormalizedEmail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Reaplica canônico via Eloquent (corrige linhas alteradas por DB::table bypass).
 * Não faz merge; respeita conflitos existentes.
 */
class SyncEmailCanonicalCommand extends Command
{
    protected $signature = 'email-canonical:sync-missing {--dry-run : Só reporta}';

    protected $description = 'Sincroniza email_canonical em usuários sem valor (sem resolver conflitos automaticamente)';

    public function handle(): int
    {
        if (! Schema::hasColumn('users', 'email_canonical')) {
            $this->error('Coluna email_canonical ausente.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $updated = 0;
        $skippedConflict = 0;

        User::query()
            ->where(function ($q): void {
                $q->whereNull('email_canonical')->where('email_canonical_conflict', false);
            })
            ->orderBy('id')
            ->chunkById(200, function ($users) use ($dry, &$updated, &$skippedConflict): void {
                foreach ($users as $user) {
                    $canonical = NormalizedEmail::canonicalForUniqueness($user->email);
                    if ($canonical === '') {
                        continue;
                    }
                    $holder = User::query()
                        ->where('email_canonical', $canonical)
                        ->where('id', '!=', $user->id)
                        ->orderBy('id')
                        ->value('id');
                    if ($holder !== null) {
                        $skippedConflict++;
                        if (! $dry) {
                            $user->forceFill([
                                'email_canonical' => null,
                                'email_canonical_conflict' => true,
                            ])->saveQuietly();
                        }

                        continue;
                    }
                    $updated++;
                    if (! $dry) {
                        $user->forceFill([
                            'email_canonical' => $canonical,
                            'email_canonical_conflict' => false,
                        ])->saveQuietly();
                    }
                }
            });

        $this->info(($dry ? '[dry-run] ' : '')."updated={$updated} marked_conflict={$skippedConflict}");

        return self::SUCCESS;
    }
}
