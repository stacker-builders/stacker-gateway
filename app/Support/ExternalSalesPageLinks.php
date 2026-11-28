<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductOffer;
use App\Models\SubscriptionPlan;

/**
 * Links da página de vendas externa e o snippet que o infoprodutor cola na landing.
 * O ref do afiliado entra na URL cadastrada; o checkout direto não é alterado.
 */
final class ExternalSalesPageLinks
{
    public static function activeUrl(Product $product): ?string
    {
        if (! $product->external_sales_page_enabled) {
            return null;
        }

        $url = trim((string) ($product->external_sales_page_url ?? ''));
        if (! ExternalSalesPageUrl::isAllowed($url)) {
            return null;
        }

        return $url;
    }

    /**
     * Mantém os parâmetros e o fragmento da URL cadastrada e define o ref deste afiliado.
     */
    public static function withRef(Product $product, string $ref): ?string
    {
        $ref = trim($ref);
        if ($ref === '' || strlen($ref) > 32) {
            return null;
        }

        $url = self::activeUrl($product);
        if ($url === null) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $query = [];
        if (! empty($parts['query'])) {
            parse_str((string) $parts['query'], $query);
        }
        $query['ref'] = $ref;

        $built = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return $parts['scheme'].'://'.$parts['host'].$port.$path.($built !== '' ? '?'.$built : '').$fragment;
    }

    /**
     * @return list<string>
     */
    public static function checkoutSlugs(Product $product): array
    {
        $product->loadMissing([
            'offers' => fn ($q) => $q->orderBy('position')->orderBy('id'),
            'subscriptionPlans' => fn ($q) => $q->orderBy('position')->orderBy('id'),
        ]);

        $slugs = [];
        $push = function (?string $slug) use (&$slugs): void {
            $slug = strtolower(trim((string) $slug));
            if (preg_match('/^[a-z0-9]{6,16}$/', $slug) === 1) {
                $slugs[$slug] = $slug;
            }
        };

        $push($product->checkout_slug);
        foreach ($product->offers as $offer) {
            if ($offer instanceof ProductOffer) {
                $push($offer->checkout_slug);
            }
        }
        foreach ($product->subscriptionPlans as $plan) {
            if ($plan instanceof SubscriptionPlan) {
                $push($plan->checkout_slug);
            }
        }

        return array_values($slugs);
    }

    public static function scriptTag(Product $product): ?string
    {
        if (self::activeUrl($product) === null) {
            return null;
        }

        $slugs = self::checkoutSlugs($product);
        if ($slugs === []) {
            return null;
        }

        $src = url('/js/checkout-tracking.js?v='.CheckoutTrackingScript::VERSION);
        $srcAttr = htmlspecialchars($src, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $slugAttr = htmlspecialchars(implode(',', $slugs), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return '<script src="'.$srcAttr.'" data-checkout="'.$slugAttr.'" defer></script>';
    }
}
