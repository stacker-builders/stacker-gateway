<?php

namespace App\Support\Rls;

use Illuminate\Support\Facades\DB;

/**
 * Aplica app.actor_user_id antes de chamar DEFINER de afiliado (P3.5).
 * Não é fronteira de confiança sozinha — o DEFINER ainda valida coincidência.
 */
final class AffiliateActorContext
{
    public static function apply(int $actorUserId): void
    {
        if ($actorUserId <= 0 || DB::getDriverName() !== 'pgsql') {
            return;
        }

        // is_local=true quando há transação aberta; false para sessão HTTP do middleware.
        $isLocal = RlsContext::enabled() && DB::transactionLevel() > 0;
        DB::statement('SELECT set_config(?, ?, ?)', [
            'app.actor_user_id',
            (string) $actorUserId,
            $isLocal,
        ]);
    }
}
