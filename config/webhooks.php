<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Política quando a reconfirmação via API do gateway falha (null) em
    | eventos destrutivos: cancelamento, rejeição e reembolso.
    |--------------------------------------------------------------------------
    |
    | accept = comportamento legado: aplica a mudança local mesmo sem conseguir
    |         consultar o gateway (ex.: API indisponível).
    | reject = fail-closed: não altera o pedido; o job pode retentar (útil quando
    |         o webhook de entrada não é confiável, ex. Mercado Pago sem assinatura).
    |
    */
    'reconfirm_fail_policy' => [
        'default' => env('WEBHOOK_RECONFIRM_FAIL_POLICY', 'reject'),

        'mercadopago' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_MERCADOPAGO', 'reject'),
        'spacepag' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_SPACEPAG', 'reject'),
        'pushinpay' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_PUSHINPAY', 'reject'),
        'asaas' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_ASAAS', 'reject'),
        'woovi' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_WOOVI', 'reject'),
        'xflow' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_XFLOW', 'reject'),
        'okto' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_OKTO', 'reject'),
        'xpag' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_XPAG', 'reject'),
        'bspay' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_BSPAY', 'reject'),
        'versell' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_VERSELL', 'reject'),
        'efi' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_EFI'),
        'stripe' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_STRIPE'),
        'onlyup' => env('WEBHOOK_RECONFIRM_FAIL_POLICY_ONLYUP', 'reject'),
    ],

    /*
    |--------------------------------------------------------------------------
    | BSPay — IPs oficiais de origem dos webhooks
    | @see https://doc.bspay.co/webhooks
    |--------------------------------------------------------------------------
    */
    'bspay' => [
        'source_ips' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'BSPAY_WEBHOOK_SOURCE_IPS',
                '185.193.127.186,2a0a:3840:1337:127::b9c1:7fba:1337'
            ))
        ))),
        // Em produção deve permanecer false. Só liberar com consciência de risco.
        'skip_ip_check' => filter_var(env('BSPAY_WEBHOOK_SKIP_IP_CHECK', false), FILTER_VALIDATE_BOOLEAN),
        'skip_ip_check_in_testing' => filter_var(env('BSPAY_WEBHOOK_SKIP_IP_CHECK_IN_TESTING', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mercado Pago — tolerância do timestamp (ts) do header x-signature
    |--------------------------------------------------------------------------
    |
    | 0 = desativa checagem de frescor (ainda valida HMAC). Default 15 min.
    |
    */
    'mercadopago' => [
        'signature_tolerance_seconds' => (int) env('MERCADOPAGO_WEBHOOK_SIGNATURE_TOLERANCE', 900),
    ],
];
