<?php

namespace App\Services\Payout;

use App\Models\Setting;
use App\Services\CajuPay\CajuPayPayoutGrossUp;

/**
 * Define se o cash-out envia o líquido exato ou soma a taxa de saque do adquirente.
 *
 * CajuPay: desligado por padrão (valor líquido exato).
 * Demais adquirentes de payout: ligado por padrão, preservando o envio com taxa.
 */
class PayoutFeeGrossUp
{
    /** @var list<string> */
    public const SLUGS = [
        'cajupay',
        'spacepag',
        'woovi',
        'bspay',
        'versell',
        'xflow',
        'okto',
        'xpag',
        'pushinpay',
        'onlyup',
    ];

    public static function supports(string $slug): bool
    {
        return in_array($slug, self::SLUGS, true);
    }

    public static function settingKey(string $slug): string
    {
        if ($slug === 'cajupay') {
            return CajuPayPayoutGrossUp::SETTING_KEY;
        }

        return $slug.'_gross_up_payout_fee';
    }

    public static function enabled(string $slug): bool
    {
        if ($slug === 'cajupay') {
            return CajuPayPayoutGrossUp::enabled();
        }

        if (! self::supports($slug)) {
            return false;
        }

        $raw = Setting::get(self::settingKey($slug), '1', null);
        if ($raw === null || $raw === '') {
            return true;
        }
        if ($raw === '0' || $raw === 0 || $raw === false) {
            return false;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    public static function setEnabled(string $slug, bool $enabled): void
    {
        if ($slug === 'cajupay') {
            CajuPayPayoutGrossUp::setEnabled($enabled);

            return;
        }

        if (! self::supports($slug)) {
            return;
        }

        Setting::set(self::settingKey($slug), $enabled ? '1' : '0', null);
    }
}
