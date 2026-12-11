<?php

return [
    /*
    | Proxies confiáveis (Caddy, Traefik, load balancer).
    | "*" é reinterpretado como redes privadas — ver TrustedProxyResolver.
    | Lista explícita de IPs/CIDRs separados por vírgula é respeitada.
    */
    'proxies' => env('TRUSTED_PROXIES'),
];
