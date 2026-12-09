<?php

namespace App\Support\Rls;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Impede ativação acidental do modo experimental fora de bancos descartáveis.
 */
class RlsLabGuard
{
    public static function assertAllowed(): void
    {
        if (! (bool) config('getfy.rls.lab_guard', true)) {
            return;
        }

        $driver = DB::getDriverName();
        if ($driver !== 'pgsql') {
            throw new RuntimeException(
                'GETFY_RLS_EXPERIMENTAL recusado: driver '.$driver.' (somente pgsql de laboratório).'
            );
        }

        $database = (string) DB::connection()->getDatabaseName();
        $prefixes = config('getfy.rls.allowed_database_prefixes', ['stacker_p32_rls', 'stacker_p33_rls']);
        $ok = false;
        foreach ((array) $prefixes as $prefix) {
            if (is_string($prefix) && $prefix !== '' && str_starts_with($database, $prefix)) {
                $ok = true;
                break;
            }
        }
        if (! $ok) {
            throw new RuntimeException(
                'GETFY_RLS_EXPERIMENTAL recusado: database "'.$database.'" não está no allowlist de laboratório.'
            );
        }

        if ((bool) config('getfy.rls.require_lab_sentinel', false)) {
            $row = DB::selectOne(
                "SELECT value FROM rls_lab.rls_lab_meta WHERE key = 'environment' LIMIT 1"
            );
            if (! $row || ($row->value ?? '') !== 'P32_DISPOSABLE_LAB_ONLY') {
                throw new RuntimeException(
                    'GETFY_RLS_EXPERIMENTAL recusado: sentinel rls_lab ausente (sem fallback silencioso).'
                );
            }
        }
    }
}
