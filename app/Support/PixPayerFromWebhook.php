<?php

namespace App\Support;

use App\Models\Order;

/**
 * Nome e CPF de quem pagou o PIX, extraídos do webhook da adquirente.
 */
final class PixPayerFromWebhook
{
    public const META_NAME = 'pix_payer_name';

    public const META_DOCUMENT = 'pix_payer_document';

    /**
     * @param  array<string, mixed>  $payload
     * @return array{name: ?string, document: ?string}|null
     */
    public static function extract(string $gatewaySlug, array $payload): ?array
    {
        $extracted = match ($gatewaySlug) {
            'okto' => self::fromOkto($payload),
            'pushinpay' => self::fromPushinPay($payload),
            default => null,
        };

        if ($extracted === null) {
            return null;
        }

        if ($extracted['name'] === null && $extracted['document'] === null) {
            return null;
        }

        return $extracted;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function persistOnOrder(Order $order, string $gatewaySlug, array $payload): void
    {
        $extracted = self::extract($gatewaySlug, $payload);
        if ($extracted === null) {
            return;
        }

        $order->refresh();
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $changed = false;

        if ($extracted['name'] !== null && trim((string) ($meta[self::META_NAME] ?? '')) === '') {
            $meta[self::META_NAME] = $extracted['name'];
            $changed = true;
        }

        if ($extracted['document'] !== null && trim((string) ($meta[self::META_DOCUMENT] ?? '')) === '') {
            $meta[self::META_DOCUMENT] = $extracted['document'];
            $changed = true;
        }

        if (! $changed) {
            return;
        }

        $order->update(['metadata' => $meta]);
    }

    /**
     * @return array{payer_name: ?string, payer_document: ?string}
     */
    public static function displayFieldsFromOrder(Order $order): array
    {
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $name = trim((string) ($meta[self::META_NAME] ?? ''));
        $document = BrazilianDocuments::digits((string) ($meta[self::META_DOCUMENT] ?? ''));

        return [
            'payer_name' => $name !== '' ? $name : null,
            'payer_document' => $document !== ''
                ? (PlatformCustomerDirectory::formatCpf($document) ?? $document)
                : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{name: ?string, document: ?string}
     */
    private static function fromOkto(array $payload): array
    {
        $invoice = is_array($payload['Invoice'] ?? null) ? $payload['Invoice'] : [];
        $info = is_array($invoice['transactionInfo'] ?? null) ? $invoice['transactionInfo'] : [];

        return [
            'name' => self::normalizeName($info['name'] ?? null),
            'document' => self::normalizeDocument($info['taxId'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{name: ?string, document: ?string}
     */
    private static function fromPushinPay(array $payload): array
    {
        $source = $payload;
        if (! isset($payload['payer_name']) && ! isset($payload['payer_national_registration'])
            && is_array($payload['data'] ?? null)) {
            $source = $payload['data'];
        }

        return [
            'name' => self::normalizeName($source['payer_name'] ?? null),
            'document' => self::normalizeDocument($source['payer_national_registration'] ?? null),
        ];
    }

    private static function normalizeName(mixed $value): ?string
    {
        $name = trim((string) $value);
        if ($name === '') {
            return null;
        }

        return mb_substr($name, 0, 140);
    }

    private static function normalizeDocument(mixed $value): ?string
    {
        $digits = BrazilianDocuments::digits(is_scalar($value) ? (string) $value : '');
        if ($digits === '' || ! BrazilianDocumentDigits::isValidCpfOrCnpjLength($digits)) {
            return null;
        }

        return $digits;
    }
}
