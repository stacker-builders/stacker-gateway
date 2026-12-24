<?php

namespace App\Services\Xflow;

use App\Gateways\Xflow\XflowDriver;
use App\Models\GatewayCredential;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Payout\GatewayPayoutEconomics;
use App\Services\Payout\PayoutUserSettings;
use App\Services\Payout\WithdrawalPayoutDestination;
use App\Services\Withdrawal\WithdrawalMinimumService;

class XflowPayoutService
{
    public function __construct(
        private ?XflowDriver $driver = null,
    ) {
        $this->driver ??= new XflowDriver;
    }

    /**
     * @return array{ok: bool, pending?: bool, transaction_id?: string|null, pending_approval?: bool, error?: string}
     */
    public function sendWithdrawalToPix(Withdrawal $withdrawal, User $owner): array
    {
        $credential = GatewayCredential::resolveForPayment(null, 'xflow');
        if ($credential === null || ! $credential->is_connected) {
            return ['ok' => false, 'error' => 'Saque automático não configurado pela plataforma (Xflow).'];
        }
        $credentials = $credential->getDecryptedCredentials();
        if (trim((string) ($credentials['public_key'] ?? '')) === '' || trim((string) ($credentials['secret_key'] ?? '')) === '') {
            return ['ok' => false, 'error' => 'Configure a chave pública e o segredo da Xflow nas adquirentes da plataforma.'];
        }

        $net = (float) $withdrawal->net_amount;
        if ($net <= 0) {
            return ['ok' => false, 'error' => 'Valor líquido do saque inválido.'];
        }

        $economics = GatewayPayoutEconomics::fromCredentialsArray('xflow', $credentials);
        $requiredNet = WithdrawalMinimumService::effectiveRequiredMinNet($economics);
        $minCents = (int) max(1, (int) round($requiredNet * 100));
        $apiAmount = GatewayPayoutEconomics::amountSentToApi('xflow', $net, $economics);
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

        $transferCents = (int) max(1, (int) round($apiAmount * 100));
        $result = $this->driver->createTransfer(
            $credentials,
            $transferCents,
            $pixKey,
            $pixKeyType,
            'saque-'.$withdrawal->id,
            'Saque #'.$withdrawal->id
        );
        if (! ($result['ok'] ?? false)) {
            return ['ok' => false, 'error' => $result['error'] ?? 'Falha ao processar o saque na Xflow.'];
        }

        $tid = $result['transaction_id'] ?? null;

        return [
            'ok' => true,
            'pending' => true,
            'transaction_id' => is_string($tid) && $tid !== '' ? $tid : null,
            'pending_approval' => (bool) ($result['pending_approval'] ?? false),
        ];
    }
}
