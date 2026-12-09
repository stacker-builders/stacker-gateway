<?php

namespace App\Support\Rls;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Self-view de afiliado sem OR em actor GUC nas policies (limite P3.2).
 * DEFINER no lab: filtra por affiliate_user_id passado após Auth::id() na app.
 * Runtime comprometido ainda pode chamar com outro id — documentado (não é anti-SQLi).
 */
class AffiliateCommissionRls
{
    /**
     * @return Collection<int, object>
     */
    public static function listForAffiliateUser(int $affiliateUserId): Collection
    {
        if ($affiliateUserId <= 0) {
            return collect();
        }

        if (RlsContext::enabled() && DB::getDriverName() === 'pgsql') {
            try {
                return collect(DB::select(
                    'SELECT * FROM rls_lab.affiliate_commissions_for_user(?)',
                    [$affiliateUserId]
                ));
            } catch (\Throwable $e) {
                if ((bool) config('getfy.rls.require_lab_sentinel', false)) {
                    throw $e;
                }
            }
        }

        return collect(DB::table('affiliate_commissions')
            ->where('affiliate_user_id', $affiliateUserId)
            ->orderByDesc('id')
            ->get());
    }
}
