<?php

namespace App\Support;

/**
 * Controles server-side do instalador (P0.5 / P0.6 / R3-18).
 * Não depender só do frontend nem só de config cache.
 */
final class InstallerGuard
{
    public const COOKIE_INSTALLER = 'getfy_installer_token';

    public const COOKIE_ADMIN_BOOTSTRAP = 'getfy_admin_bootstrap';

    public static function isAppInstalled(?string $basePath = null): bool
    {
        $base = $basePath ?? base_path();
        $envPath = $base.DIRECTORY_SEPARATOR.'.env';
        if (! is_file($envPath)) {
            return false;
        }
        $content = (string) file_get_contents($envPath);

        return (bool) preg_match('/^\s*APP_INSTALLED\s*=\s*["\']?true["\']?\s*(?:#|$)/mi', $content);
    }

    public static function isInstallerEnabled(): bool
    {
        $env = getenv('INSTALLER_ENABLED');
        if ($env === false || $env === '') {
            if (function_exists('config')) {
                try {
                    return (bool) config('getfy.installer.enabled', true);
                } catch (\Throwable) {
                    return true;
                }
            }

            return true;
        }

        return filter_var($env, FILTER_VALIDATE_BOOLEAN);
    }

    public static function expectedToken(?string $basePath = null): string
    {
        $base = $basePath ?? (function_exists('base_path') ? base_path() : dirname(__DIR__, 2));
        $fromEnv = getenv('INSTALLER_TOKEN');
        if (is_string($fromEnv) && trim($fromEnv) !== '') {
            return trim($fromEnv);
        }
        $file = $base.DIRECTORY_SEPARATOR.'.install-token';
        if (is_file($file)) {
            return trim((string) file_get_contents($file));
        }

        try {
            $cfg = config('getfy.installer.token');
            if (is_string($cfg) && trim($cfg) !== '') {
                return trim($cfg);
            }
        } catch (\Throwable) {
            // standalone api.php
        }

        return '';
    }

    /**
     * Exige token não vazio para ações mutáveis do instalador.
     */
    public static function assertTokenValid(?string $provided, ?string $basePath = null): bool
    {
        $expected = self::expectedToken($basePath);
        if ($expected === '') {
            return false;
        }
        if (! is_string($provided) || $provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    /**
     * Garante arquivo .install-token em fresh install (Stacker Agent / WL).
     */
    public static function ensureInstallTokenFile(?string $basePath = null): string
    {
        $base = $basePath ?? base_path();
        $existing = self::expectedToken($base);
        if ($existing !== '') {
            return $existing;
        }
        $file = $base.DIRECTORY_SEPARATOR.'.install-token';
        $token = bin2hex(random_bytes(32));
        @file_put_contents($file, $token."\n", LOCK_EX);

        return $token;
    }

    public static function adminBootstrapTokenPath(?string $basePath = null): string
    {
        $base = $basePath ?? (function_exists('base_path') ? base_path() : dirname(__DIR__, 2));

        return $base.DIRECTORY_SEPARATOR.'.install-admin-token';
    }

    /**
     * Token one-shot para /criar-admin após instalação legítima.
     */
    public static function ensureAdminBootstrapToken(?string $basePath = null): string
    {
        $path = self::adminBootstrapTokenPath($basePath);
        if (is_file($path)) {
            $existing = trim((string) file_get_contents($path));
            if ($existing !== '') {
                return $existing;
            }
        }
        $token = bin2hex(random_bytes(32));
        @file_put_contents($path, $token."\n", LOCK_EX);

        return $token;
    }

    public static function expectedAdminBootstrapToken(?string $basePath = null): string
    {
        $path = self::adminBootstrapTokenPath($basePath);
        if (! is_file($path)) {
            return '';
        }

        return trim((string) file_get_contents($path));
    }

    /**
     * Autoriza criação do primeiro admin: token de bootstrap OU token de instalação (Agent).
     */
    public static function assertAdminBootstrapValid(?string $provided, ?string $basePath = null): bool
    {
        if (! is_string($provided) || $provided === '') {
            return false;
        }

        $admin = self::expectedAdminBootstrapToken($basePath);
        if ($admin !== '' && hash_equals($admin, $provided)) {
            return true;
        }

        return self::assertTokenValid($provided, $basePath);
    }

    public static function consumeAdminBootstrapToken(?string $basePath = null): void
    {
        $path = self::adminBootstrapTokenPath($basePath);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Emite cookie HttpOnly do instalador (Path=/install) — o JS não precisa do valor.
     */
    public static function emitInstallerCookie(string $token, ?string $basePath = null): void
    {
        if ($token === '' || headers_sent()) {
            return;
        }
        $secure = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? null) === '443');
        setcookie(self::COOKIE_INSTALLER, $token, [
            'expires' => time() + 86400,
            'path' => '/install',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    public static function emitAdminBootstrapCookie(string $token): void
    {
        if ($token === '' || headers_sent()) {
            return;
        }
        $secure = (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? null) === '443');
        setcookie(self::COOKIE_ADMIN_BOOTSTRAP, $token, [
            'expires' => time() + 86400,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    public static function clearAdminBootstrapCookie(): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::COOKIE_ADMIN_BOOTSTRAP, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => false,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
}
