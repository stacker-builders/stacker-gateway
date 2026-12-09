<?php

namespace App\Support;

use App\Models\CheckoutSession;
use App\Models\Product;
use App\Models\ProductAffiliateEnrollment;

final class AffiliateOrderMetadata
{
    /**
     * P1.3 / R2-15: só ecoa/persiste ref com enrollment aprovado no produto (sem auto-indicação).
     */
    public static function sanitizePublicRef(Product $product, ?string $rawRef): string
    {
        $ref = trim((string) $rawRef);
        if ($ref === '' || ! $product->affiliate_enabled) {
            return '';
        }

        $enrollment = ProductAffiliateEnrollment::findApprovedByRefForProduct($ref, $product);
        if ($enrollment === null) {
            return '';
        }

        if ((int) $enrollment->affiliate_user_id === (int) $product->tenant_id) {
            return '';
        }

        return $ref;
    }

    /**
     * @param  array<string, mixed>  $orderMetadata
     * @return array<string, mixed>
     */
    public static function merge(
        array $orderMetadata,
        Product $product,
        ?string $affiliateRef = null,
        ?CheckoutSession $checkoutSession = null,
    ): array {
        if (! empty($orderMetadata['affiliate_enrollment_id'])) {
            return $orderMetadata;
        }

        $ref = self::sanitizePublicRef($product, $affiliateRef);
        if ($ref === '' && $checkoutSession !== null) {
            $ref = self::sanitizePublicRef($product, $checkoutSession->affiliate_ref);
        }
        if ($ref === '') {
            return $orderMetadata;
        }

        $enrollment = ProductAffiliateEnrollment::findApprovedByRefForProduct($ref, $product);
        if ($enrollment === null) {
            return $orderMetadata;
        }

        $orderMetadata['affiliate_user_id'] = $enrollment->affiliate_user_id;
        $orderMetadata['affiliate_enrollment_id'] = $enrollment->id;
        $orderMetadata['affiliate_ref'] = $ref;
        $orderMetadata['sale_origin'] = \App\Support\SaleOrigin::AFFILIATE_LINK;

        return $orderMetadata;
    }
}
