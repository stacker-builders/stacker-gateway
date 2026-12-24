<?php

namespace App\Services\Bspay;

use App\Gateways\Bspay\BspayDriver;
use App\Models\GatewayCredential;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Payout\GatewayPayoutEconomics;
use App\Services\Payout\PayoutUserSettings;
use App\Services\Payout\WithdrawalPayoutDestination;
use App\Services\Withdrawal\WithdrawalMinimumService;
use App\Support\GatewayWebhookUrl;

class BspayPayoutService
{
    public function __construct(private ?BspayDriver $driver = null)
    {
        $this->driver ??= new BspayDriver;
    }

    /**
     * @return array{ok: bool, pending?: bool, transaction_id?: string|null, error?: string}
     */
    public function sendWithdrawalToPix(Withdrawal $withdrawal, User $owner): array
    {
        $credential = GatewayCredential::resolveForPayment(null, 'bspay');
        if ($credential === null || ! $credential->is_connected) {
            return ['ok' => false, 'error' => 'Saque automático não configurado pela plataforma (BSPay).'];
        }
        $credentials = $credential->getDecryptedCredentials();
        if (trim((string) ($credentials['client_id'] ?? '')) === '' || trim((string) ($credentials['client_secret'] ?? '')) === '') {
            return ['ok' => false, 'error' => 'Configure Client ID e Client Secret da BSPay nas adquirentes da plataforma.'];
        }

        $net = (float) $withdrawal->net_amount;
        if ($net <= 0) {
            return ['ok' => false, 'error' => 'Valor líquido do saque inválido.'];
        }

        $economics = GatewayPayoutEconomics::fromCredentialsArray('bspay', $credentials);
        $requiredNet = WithdrawalMinimumService::effectiveRequiredMinNet($economics);
        $minCents = (int) max(1, (int) round($requiredNet * 100));
        $apiAmount = GatewayPayoutEconomics::amountSentToApi('bspay', $net, $economics);
        $amountCents = (int) round(((float) $withdrawal->amount) * 100);
        if ($amountCents < $minCents) {
            return ['ok' => false, 'error' => 'O valor mínimo do saque é R$ '.number_format($requiredNet, 2, ',', '.').'.'];
        }

        $settings = is_array($owner->payout_settings) ? $owner->payout_settings : [];
        $fromWithdrawal = WithdrawalPayoutDestination::fromWithdrawal($withdrawal);
        $pixKey = $fromWithdrawal['pix_key'] ?? PayoutUserSettings::pixKey($settings);
        $pixKeyType = $fromWithdrawal['pix_key_type'] ?? PayoutUserSettings::pixKeyType($settings);
        if ($pixKey === '') {
            return ['ok' => false, 'error' => 'Cadastre a chave PIX de destino no Financeiro antes de solicitar o saque.'];
        }

        $label = PayoutUserSettings::pixLabel($settings);
        $result = $this->driver->createPixCashout(
            $credentials,
            $apiAmount,
            $pixKey,
            $pixKeyType,
            (string) $withdrawal->id,
            GatewayWebhookUrl::forGateway('bspay'),
            $label
        );
        if (! ($result['ok'] ?? false)) {
            return ['ok' => false, 'error' => $result['error'] ?? 'Falha ao processar o saque na BSPay.'];
        }

        $tid = $result['transaction_id'] ?? null;

        return [
            'ok' => true,
            'pending' => true,
            'transaction_id' => is_string($tid) && $tid !== '' ? $tid : null,
        ];
    }
}
