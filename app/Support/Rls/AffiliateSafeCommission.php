<?php

namespace App\Support\Rls;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Linhas de comissão + snapshot seguro do pedido (P3.4/P3.5).
 * Não expõe email/cpf do comprador.
 * P3.5: actor GUC obrigatório no DEFINER — deriva de Auth::id() (não do parâmetro cliente).
 */
class AffiliateSafeCommission
{
    /**
     * @return Collection<int, object>
     */
    public static function forUser(int $affiliateUserId): Collection
    {
        if ($affiliateUserId <= 0) {
            return collect();
        }

        $actorId = (int) (Auth::id() ?? 0);
        if ($actorId <= 0 || $actorId !== $affiliateUserId) {
            return collect();
        }

        if (RlsContext::enabled() && DB::getDriverName() === 'pgsql') {
            try {
                AffiliateActorContext::apply($actorId);

                return collect(DB::select(
                    'SELECT * FROM rls_lab.affiliate_commissions_safe_for_user(?)',
                    [$affiliateUserId]
                ));
            } catch (\Throwable $e) {
                if ((bool) config('getfy.rls.require_lab_sentinel', false)) {
                    throw $e;
                }
            }
        }

        return AffiliateCommissionRls::listForAffiliateUser($affiliateUserId);
    }
}
