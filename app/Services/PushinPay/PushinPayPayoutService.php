<?php

namespace App\Services\PushinPay;

use App\Gateways\PushinPay\PushinPayDriver;
use App\Models\GatewayCredential;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Payout\GatewayPayoutEconomics;
use App\Services\Payout\PayoutDestinationValidator;
use App\Services\Payout\PayoutUserSettings;
use App\Services\Payout\WithdrawalPayoutDestination;
use App\Services\Withdrawal\WithdrawalMinimumService;
use App\Support\BrazilianDocumentDigits;
use App\Support\GatewayWebhookUrl;

class PushinPayPayoutService
{
    public function __construct(
        private ?PushinPayDriver $driver = null,
    ) {
        $this->driver ??= new PushinPayDriver;
    }

    /**
     * @return array{ok: bool, pending?: bool, transaction_id?: string|null, error?: string}
     */
    public function sendWithdrawalToPix(Withdrawal $withdrawal, User $owner): array
    {
        $credential = GatewayCredential::resolveForPayment(null, 'pushinpay');
        if ($credential === null || ! $credential->is_connected) {
            return ['ok' => false, 'error' => 'Saque automático não configurado pela plataforma (Pushin Pay).'];
        }
        $credentials = $credential->getDecryptedCredentials();
        $token = trim((string) ($credentials['api_token'] ?? $credentials['api_key'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'error' => 'Configure o API Token da Pushin Pay nas adquirentes da plataforma.'];
        }

        $net = (float) $withdrawal->net_amount;
        if ($net <= 0) {
            return ['ok' => false, 'error' => 'Valor líquido do saque inválido.'];
        }

        $economics = GatewayPayoutEconomics::fromCredentialsArray('pushinpay', $credentials);
        $requiredNet = WithdrawalMinimumService::effectiveRequiredMinNet($economics);
        $minCents = (int) max(100, (int) round($requiredNet * 100));
        $apiAmount = GatewayPayoutEconomics::amountSentToApi('pushinpay', $net, $economics);
        $amountCents = (int) round(((float) $withdrawal->amount) * 100);
        if ($amountCents < $minCents) {
            return ['ok' => false, 'error' => 'O valor mínimo do saque é R$ '.number_format($requiredNet, 2, ',', '.').'.'];
        }

        $settings = is_array($owner->payout_settings) ? $owner->payout_settings : [];
        $fromWithdrawal = WithdrawalPayoutDestination::fromWithdrawal($withdrawal);
        $pixKey = $fromWithdrawal['pix_key'] ?? PayoutUserSettings::pixKey($settings);
        $pixKeyType = $fromWithdrawal['pix_key_type'] ?? PayoutUserSettings::pixKeyType($settings);
        $ownerDoc = $fromWithdrawal['key_owner_document'] ?? PayoutUserSettings::cajuPixOwnerDocument($settings);
        if ($pixKey === '') {
            return ['ok' => false, 'error' => 'Cadastre a chave PIX de destino (CPF ou CNPJ) no Financeiro antes de solicitar o saque.'];
        }

        $resolvedDoc = PayoutDestinationValidator::resolveOwnerDocument($pixKeyType, $pixKey, $ownerDoc !== '' ? $ownerDoc : null);
        $keyDigits = BrazilianDocumentDigits::onlyDigits($pixKey);
        if ($resolvedDoc === null || ! in_array(strtolower($pixKeyType), ['cpf', 'cnpj', 'national_registration'], true)) {
            return ['ok' => false, 'error' => 'A Pushin Pay só envia saque para chave PIX do tipo CPF ou CNPJ.'];
        }
        if ($keyDigits === '' || ! BrazilianDocumentDigits::isValidCpfOrCnpjLength($keyDigits)) {
            return ['ok' => false, 'error' => 'A chave PIX de destino precisa ser o CPF ou CNPJ do titular.'];
        }

        $transferCents = (int) max(100, (int) round($apiAmount * 100));
        $result = $this->driver->createCashOut(
            $credentials,
            $transferCents,
            $keyDigits,
            $resolvedDoc,
            GatewayWebhookUrl::forGateway('pushinpay')
        );
        if (! ($result['ok'] ?? false)) {
            return ['ok' => false, 'error' => $result['error'] ?? 'Falha ao processar o saque na Pushin Pay.'];
        }

        $tid = $result['transaction_id'] ?? null;

        return [
            'ok' => true,
            'pending' => (bool) ($result['pending'] ?? true),
            'transaction_id' => is_string($tid) && $tid !== '' ? $tid : (string) $withdrawal->id,
        ];
    }
}
