<?php

namespace App\Services\Vakinha;

use App\Events\OrderPending;
use App\Events\PixGenerated;
use App\Models\Order;
use App\Models\VakinhaCampaign;
use App\Models\VakinhaMessage;
use App\Services\CajuPay\CajuPayAccountResolver;
use App\Services\MerchantOperationalGuard;
use App\Services\MinimumChargeService;
use App\Services\PaymentService;
use App\Support\BrazilianDocuments;
use App\Support\SaleOrigin;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VakinhaDonationService
{
    public const CACHE_PREFIX = 'vakinha.donation.';

    public const CACHE_TTL_HOURS = 25;

    /**
     * @param  array{name: string, email: string, cpf: string, anonymous?: bool, message?: string}  $donor
     * @return array{order: Order, token: string, qrcode: ?string, copy_paste: ?string}
     */
    public function donate(VakinhaCampaign $campaign, float $amountBrl, array $donor): array
    {
        if (! $campaign->canAcceptDonations()) {
            throw ValidationException::withMessages([
                'amount' => 'Esta Vakinha não está recebendo doações no momento.',
            ]);
        }

        $tenantId = (int) $campaign->tenant_id;
        MerchantOperationalGuard::assertCanAcceptPayments($tenantId);
        app(MinimumChargeService::class)->assertPlatformCheckout($amountBrl, $tenantId);

        $cpf = BrazilianDocuments::digits($donor['cpf'] ?? '');
        $requireCpf = $campaign->require_cpf !== false;
        if ($requireCpf || $cpf !== '') {
            if (! BrazilianDocuments::isValidCpf($cpf)) {
                throw ValidationException::withMessages([
                    'cpf' => 'Informe um CPF válido.',
                ]);
            }
        }

        $name = trim((string) ($donor['name'] ?? ''));
        $email = strtolower(trim((string) ($donor['email'] ?? '')));
        $anonymous = (bool) ($donor['anonymous'] ?? false);

        $consumer = [
            'name' => $name,
            'email' => $email,
            'cpf' => $cpf,
            'document' => $cpf,
        ];

        $metadata = [
            'source' => 'vakinha',
            'sale_origin' => SaleOrigin::VAKINHA,
            'checkout_payment_method' => 'pix',
            'consumer_name' => $name,
            'vakinha_campaign_id' => $campaign->id,
            'vakinha_campaign_slug' => $campaign->slug,
            'vakinha_campaign_title' => $campaign->title,
            'vakinha_anonymous' => $anonymous,
            'reconcile_until' => now()->addHours(24)->toIso8601String(),
        ];

        $order = Order::create([
            'tenant_id' => $tenantId,
            'user_id' => null,
            'product_id' => null,
            'status' => 'pending',
            'amount' => round($amountBrl, 2),
            'email' => $email,
            'cpf' => $cpf !== '' ? $cpf : null,
            'phone' => null,
            'customer_ip' => request()->ip(),
            'gateway' => null,
            'gateway_id' => null,
            'payment_method' => 'pix',
            'sale_origin' => SaleOrigin::VAKINHA,
            'cajupay_account_id' => app(CajuPayAccountResolver::class)->accountIdForPayment($tenantId, 'vakinha'),
            'metadata' => $metadata,
        ]);

        event(new OrderPending($order));

        try {
            $result = app(PaymentService::class)->createPixPayment($order, null, $consumer);
        } catch (\Throwable $e) {
            $order->delete();

            throw ValidationException::withMessages([
                'amount' => $e->getMessage() ?: 'Não foi possível gerar o PIX.',
            ]);
        }

        $qrcode = $result['qrcode'] ?? null;
        $copyPaste = $result['copy_paste'] ?? null;

        $order->update([
            'metadata' => array_merge($order->metadata ?? [], [
                'pix_qrcode' => $qrcode,
                'pix_copy_paste' => $copyPaste,
            ]),
        ]);

        event(new PixGenerated($order, [
            'qrcode' => $qrcode,
            'copy_paste' => $copyPaste,
            'transaction_id' => $result['transaction_id'] ?? null,
        ]));

        $this->storeMessage($campaign, $order, $name, $anonymous, $donor['message'] ?? null);

        $token = Str::random(32);
        Cache::put(self::CACHE_PREFIX.$token, [
            'order_id' => $order->id,
            'campaign_id' => $campaign->id,
            'slug' => $campaign->slug,
            'qrcode' => $qrcode,
            'copy_paste' => $copyPaste,
        ], now()->addHours(self::CACHE_TTL_HOURS));

        return [
            'order' => $order->fresh(),
            'token' => $token,
            'qrcode' => $qrcode,
            'copy_paste' => $copyPaste,
        ];
    }

    /**
     * @return array{order_id: int, campaign_id: int, slug: string}|null
     */
    public function resolveToken(string $token): ?array
    {
        $stored = Cache::get(self::CACHE_PREFIX.$token);
        if (! is_array($stored) || empty($stored['order_id'])) {
            return null;
        }

        return [
            'order_id' => (int) $stored['order_id'],
            'campaign_id' => (int) ($stored['campaign_id'] ?? 0),
            'slug' => (string) ($stored['slug'] ?? ''),
        ];
    }

    public static function applyPaidDonation(Order $order): void
    {
        if (! $order->isVakinhaSale()) {
            return;
        }

        $meta = is_array($order->metadata) ? $order->metadata : [];
        if (! empty($meta['vakinha_counted'])) {
            self::publishMessage($order);

            return;
        }

        $campaignId = (int) ($meta['vakinha_campaign_id'] ?? 0);
        if ($campaignId < 1) {
            return;
        }

        $campaign = VakinhaCampaign::query()->lockForUpdate()->find($campaignId);
        if ($campaign === null) {
            return;
        }

        $campaign->raised_amount = round((float) $campaign->raised_amount + (float) $order->amount, 2);
        $campaign->donations_count = (int) $campaign->donations_count + 1;
        $campaign->save();

        $meta['vakinha_counted'] = true;
        $order->metadata = $meta;
        $order->save();

        self::publishMessage($order);
    }

    public static function reversePaidDonation(Order $order): void
    {
        if (! $order->isVakinhaSale()) {
            return;
        }

        self::hideMessage($order);

        $meta = is_array($order->metadata) ? $order->metadata : [];
        if (empty($meta['vakinha_counted']) || ! empty($meta['vakinha_reversed'])) {
            return;
        }

        $campaignId = (int) ($meta['vakinha_campaign_id'] ?? 0);
        $campaign = $campaignId > 0 ? VakinhaCampaign::query()->lockForUpdate()->find($campaignId) : null;
        if ($campaign !== null) {
            $campaign->raised_amount = max(0, round((float) $campaign->raised_amount - (float) $order->amount, 2));
            $campaign->donations_count = max(0, (int) $campaign->donations_count - 1);
            $campaign->save();
        }

        $meta['vakinha_reversed'] = true;
        $order->metadata = $meta;
        $order->save();
    }

    private function storeMessage(VakinhaCampaign $campaign, Order $order, string $name, bool $anonymous, mixed $raw): void
    {
        $body = VakinhaMessage::clean(is_string($raw) ? $raw : '');
        if ($body === '') {
            return;
        }

        VakinhaMessage::query()->create([
            'vakinha_campaign_id' => $campaign->id,
            'tenant_id' => $campaign->tenant_id,
            'order_id' => $order->id,
            'donor_name' => $name !== '' ? $name : 'Apoiador',
            'anonymous' => $anonymous,
            'amount' => $order->amount,
            'body' => $body,
        ]);
    }

    public static function publishMessage(Order $order): void
    {
        VakinhaMessage::query()
            ->where('order_id', $order->id)
            ->whereNull('published_at')
            ->whereNull('hidden_at')
            ->update(['published_at' => now()]);
    }

    public static function hideMessage(Order $order): void
    {
        VakinhaMessage::query()
            ->where('order_id', $order->id)
            ->whereNull('hidden_at')
            ->update(['hidden_at' => now()]);
    }
}
