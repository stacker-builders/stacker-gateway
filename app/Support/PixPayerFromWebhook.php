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
            'woovi' => self::fromWoovi($payload),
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

        if ($changed) {
            $order->update(['metadata' => $meta]);
            $order->refresh();
        }

        self::applyPlaceholderCustomerIdentity($order);
    }

    public static function applyPlaceholderCustomerIdentity(Order $order): void
    {
        if (! $order->isPixGoSale() && ! $order->isVakinhaSale()) {
            return;
        }

        $meta = is_array($order->metadata) ? $order->metadata : [];
        $payerName = trim((string) ($meta[self::META_NAME] ?? ''));
        $payerDocument = BrazilianDocuments::digits((string) ($meta[self::META_DOCUMENT] ?? ''));
        $updates = [];

        if ($payerName !== '' && self::customerNameIsPlaceholder($order, $meta)) {
            $meta['consumer_name'] = $payerName;
            $meta['customer_name'] = $payerName;
            $updates['metadata'] = $meta;
        }

        if ($payerDocument !== '' && self::customerCpfIsPlaceholder($order, $meta)) {
            $updates['cpf'] = $payerDocument;
        }

        if ($updates === []) {
            return;
        }

        $order->update($updates);
    }

    public static function customerNameForDisplay(Order $order, ?string $currentName): ?string
    {
        $currentName = trim((string) $currentName);
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $payerName = trim((string) ($meta[self::META_NAME] ?? ''));

        if (($order->isPixGoSale() || $order->isVakinhaSale()) && $payerName !== '' && self::customerNameIsPlaceholder($order, $meta, $currentName)) {
            return $payerName;
        }

        return $currentName !== '' ? $currentName : null;
    }

    public static function customerDocumentForDisplay(Order $order): ?string
    {
        $current = BrazilianDocuments::digits((string) ($order->cpf ?? ''));
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $payerDocument = BrazilianDocuments::digits((string) ($meta[self::META_DOCUMENT] ?? ''));

        if (($order->isPixGoSale() || $order->isVakinhaSale()) && $payerDocument !== '' && self::customerCpfIsPlaceholder($order, $meta)) {
            return PlatformCustomerDirectory::formatCpf($payerDocument) ?? $payerDocument;
        }

        $raw = trim((string) ($order->cpf ?? ''));

        return $raw !== '' ? $raw : null;
    }

    public static function customerEmailForDisplay(Order $order): ?string
    {
        $email = trim((string) ($order->email ?? ''));
        if ($email === '') {
            return null;
        }

        $meta = is_array($order->metadata) ? $order->metadata : [];
        if ($order->isPixGoSale() && self::pixGoEmailIsPlaceholder($email, $meta)) {
            return null;
        }

        return $email;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function customerNameIsPlaceholder(Order $order, array $meta, ?string $currentName = null): bool
    {
        $name = trim((string) ($currentName ?? ($meta['consumer_name'] ?? $meta['customer_name'] ?? '')));

        if ($order->isVakinhaSale()) {
            return $name === '';
        }

        if (array_key_exists('pixgo_placeholder_name', $meta)) {
            return filter_var($meta['pixgo_placeholder_name'], FILTER_VALIDATE_BOOLEAN);
        }

        return $name === '' || FakeConsumerData::isGeneratedName($name);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function customerCpfIsPlaceholder(Order $order, array $meta): bool
    {
        if ($order->isVakinhaSale()) {
            return BrazilianDocuments::digits((string) ($order->cpf ?? '')) === '';
        }

        if (array_key_exists('pixgo_placeholder_cpf', $meta)) {
            return filter_var($meta['pixgo_placeholder_cpf'], FILTER_VALIDATE_BOOLEAN);
        }

        return BrazilianDocuments::digits((string) ($order->cpf ?? '')) === '';
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function pixGoEmailIsPlaceholder(string $email, array $meta): bool
    {
        if (array_key_exists('pixgo_placeholder_email', $meta)) {
            return filter_var($meta['pixgo_placeholder_email'], FILTER_VALIDATE_BOOLEAN);
        }

        return str_ends_with(strtolower($email), '@pixgo.local');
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

    /**
     * @param  array<string, mixed>  $payload
     * @return array{name: ?string, document: ?string}
     */
    private static function fromWoovi(array $payload): array
    {
        $candidates = [
            data_get($payload, 'payer'),
            data_get($payload, 'charge.payer'),
            data_get($payload, 'pix.payer'),
            data_get($payload, 'pix.charge.payer'),
            data_get($payload, 'pix.debitParty.holder'),
            data_get($payload, 'debitParty.holder'),
        ];

        foreach ($candidates as $node) {
            if (! is_array($node)) {
                continue;
            }

            $name = self::normalizeName($node['name'] ?? null);
            $document = self::normalizeDocument(self::wooviTaxId($node['taxID'] ?? $node['taxId'] ?? null));
            if ($name !== null || $document !== null) {
                return [
                    'name' => $name,
                    'document' => $document,
                ];
            }
        }

        return [
            'name' => null,
            'document' => null,
        ];
    }

    private static function wooviTaxId(mixed $taxId): mixed
    {
        if (is_array($taxId)) {
            return $taxId['taxID'] ?? $taxId['taxId'] ?? $taxId['tax_id'] ?? null;
        }

        return $taxId;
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
