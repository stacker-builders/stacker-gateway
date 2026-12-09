<?php

/**
 * P2.1 / R3-25 — allowlist explícita (sem wildcard por padrão).
 *
 * WL: defina CORS_ALLOWED_ORIGINS com origens HTTPS dos painéis/apps autorizados
 * (separadas por vírgula). APP_URL e CHECKOUT_CORS_ORIGINS entram automaticamente.
 * CORS_ALLOW_ANY=true reabre '*' (emergência apenas — não use com credentials).
 */

$allowAny = filter_var(env('CORS_ALLOW_ANY', false), FILTER_VALIDATE_BOOLEAN);

$origins = [];
foreach ([env('APP_URL'), env('CORS_ALLOWED_ORIGINS'), env('CHECKOUT_CORS_ORIGINS')] as $raw) {
    if (! is_string($raw) || trim($raw) === '') {
        continue;
    }
    foreach (explode(',', $raw) as $part) {
        $part = trim($part);
        if ($part === '') {
            continue;
        }
        $origins[] = rtrim($part, '/');
    }
}
$origins = array_values(array_unique($origins));

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'oauth/*', 'mcp'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowAny ? ['*'] : $origins,

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Content-Type', 'Accept', 'Authorization', 'X-Requested-With', 'X-Inertia', 'X-Inertia-Version', 'X-Socket-Id', 'X-Request-Id'],

    'exposed_headers' => ['X-Request-Id'],

    'max_age' => 86400,

    'supports_credentials' => ! $allowAny && $origins !== [],

];
