<?php

namespace App\Gateways\PushinPay;

use App\Gateways\Contracts\GatewayDriver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PushinPayDriver implements GatewayDriver
{
    private const BASE_URL_PRODUCTION = 'https://api.pushinpay.com.br/api';

    private const BASE_URL_SANDBOX = 'https://api-sandbox.pushinpay.com.br/api';

    private function getBaseUrl(array $credentials): string
    {
        $sandbox = isset($credentials['sandbox']) && filter_var($credentials['sandbox'], FILTER_VALIDATE_BOOLEAN);

        return $sandbox ? self::BASE_URL_SANDBOX : self::BASE_URL_PRODUCTION;
    }

    private function getToken(array $credentials): ?string
    {
        $token = trim((string) ($credentials['api_token'] ?? ''));
        if ($token === '') {
            $token = trim((string) ($credentials['api_key'] ?? ''));
        }

        return $token !== '' ? $token : null;
    }

    private function http(string $token, int $timeoutSeconds = 20): \Illuminate\Http\Client\PendingRequest
    {
        $timeoutSeconds = min(120, max(5, $timeoutSeconds));
        $connectTimeoutSeconds = min(60, max(2, (int) ceil($timeoutSeconds / 4)));

        return Http::withToken($token)
            ->acceptJson()
            ->asJson()
            ->timeout($timeoutSeconds)
            ->withOptions(['connect_timeout' => $connectTimeoutSeconds]);
    }

    /**
     * @param  array<string, string>  $credentials
     */
    public function testConnection(array $credentials): bool
    {
        $token = $this->getToken($credentials);
        if ($token === null) {
            return false;
        }
        $baseUrl = $this->getBaseUrl($credentials);
        try {
            $response = $this->http($token)->get($baseUrl.'/transactions', ['per_page' => 1]);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::debug('PushinPayDriver testConnection error', ['message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @param  array<string, string>  $credentials
     * @param  array{name: string, document: string, email: string}  $consumer
     * @return array{transaction_id: string, qrcode?: string, copy_paste?: string, raw?: array}
     */
    public function createPixPayment(
        array $credentials,
        float $amount,
        array $consumer,
        string $externalId,
        string $postbackUrl,
        array $options = []
    ): array {
        $token = $this->getToken($credentials);
        if ($token === null) {
            throw new \RuntimeException('Pushin Pay: API Token não configurado.');
        }
        $valueCentavos = (int) round($amount * 100);
        if ($valueCentavos < 50) {
            throw new \RuntimeException('Pushin Pay: o valor mínimo do PIX é R$ 0,50.');
        }
        $baseUrl = $this->getBaseUrl($credentials);
        $body = [
            'value' => $valueCentavos,
            'webhook_url' => $postbackUrl,
        ];
        $response = $this->http($token)->post($baseUrl.'/pix/cashIn', $body);

        if (! $response->successful()) {
            $message = $response->json('message', 'Não foi possível gerar o PIX.');
            if (is_array($message)) {
                $message = json_encode($message);
            }
            $errors = $response->json('errors', []);
            if (is_array($errors) && $errors !== []) {
                $first = reset($errors);
                $message = is_array($first) ? (reset($first) ?? $message) : (string) $first;
            }
            Log::warning('PushinPayDriver createPixPayment failed', [
                'status' => $response->status(),
                'message' => $message,
            ]);
            throw new \RuntimeException('Pushin Pay: '.trim((string) $message));
        }

        $data = $response->json();
        $id = $data['id'] ?? null;
        if (empty($id)) {
            throw new \RuntimeException('Pushin Pay: resposta sem identificador da transação.');
        }

        return [
            'transaction_id' => (string) $id,
            'qrcode' => $data['qr_code_base64'] ?? null,
            'copy_paste' => $data['qr_code'] ?? null,
            'raw' => $data,
        ];
    }

    /**
     * @param  array<string, string>  $credentials
     */
    public function getTransactionStatus(string $transactionId, array $credentials): ?string
    {
        $token = $this->getToken($credentials);
        if ($token === null) {
            return null;
        }
        $cacheKey = 'pushinpay:tx-status:'.hash('sha256', $transactionId.'|'.$this->getBaseUrl($credentials).'|'.$token);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $status = $this->fetchTransactionStatus($transactionId, $token, $this->getBaseUrl($credentials));
        if (is_string($status) && $status !== '') {
            Cache::put($cacheKey, $status, 60);
        }

        return $status;
    }

    /**
     * Consulta sem o cache de 60s. O webhook usa isto para não perder um pagamento
     * que o checkout acabou de ver como pendente.
     */
    public function refreshTransactionStatus(string $transactionId, array $credentials): ?string
    {
        $token = $this->getToken($credentials);
        if ($token === null) {
            return null;
        }
        $cacheKey = 'pushinpay:tx-status:'.hash('sha256', $transactionId.'|'.$this->getBaseUrl($credentials).'|'.$token);
        $status = $this->fetchTransactionStatus($transactionId, $token, $this->getBaseUrl($credentials));
        if (is_string($status) && $status !== '') {
            Cache::put($cacheKey, $status, 60);

            return $status;
        }

        $cached = Cache::get($cacheKey);

        return is_string($cached) && $cached !== '' ? $cached : $status;
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array{amount: int|float|string, blocked_balance?: int|float|string}
     */
    public function fetchAccountBalance(array $credentials): array
    {
        $token = $this->getToken($credentials);
        if ($token === null) {
            throw new \RuntimeException('Pushin Pay: API Token não configurado.');
        }
        try {
            $response = $this->http($token, 8)->get($this->getBaseUrl($credentials).'/balance');
        } catch (\Throwable $e) {
            throw new \RuntimeException('Pushin Pay: falha ao consultar saldo.', 0, $e);
        }
        if (! $response->successful()) {
            throw new \RuntimeException('Pushin Pay: falha ao consultar saldo (HTTP '.$response->status().').');
        }
        $data = $response->json();
        if (! is_array($data) || ! is_numeric($data['amount'] ?? null)) {
            throw new \RuntimeException('Pushin Pay: resposta de saldo inválida.');
        }

        return $data;
    }

    /**
     * Saque PIX. POST /pix/cashOut. Valor em centavos, mínimo 100 (R$ 1,00).
     * A PushinPay só liquida chave vinculada ao CPF/CNPJ do titular da conta.
     *
     * @param  array<string, mixed>  $credentials
     * @return array{ok: bool, pending?: bool, transaction_id?: string|null, status?: string|null, error?: string, raw?: array<string, mixed>}
     */
    public function createCashOut(
        array $credentials,
        int $valueCentavos,
        string $pixKey,
        string $receiverNationalRegistration,
        string $webhookUrl
    ): array {
        $token = $this->getToken($credentials);
        if ($token === null) {
            return ['ok' => false, 'error' => 'Pushin Pay: API Token não configurado.'];
        }
        if ($valueCentavos < 100) {
            return ['ok' => false, 'error' => 'Pushin Pay: o valor mínimo do saque é R$ 1,00.'];
        }

        $document = preg_replace('/\D/', '', $receiverNationalRegistration) ?? '';
        $keyDigits = preg_replace('/\D/', '', $pixKey) ?? '';
        if ($document === '' || ! in_array(strlen($document), [11, 14], true)) {
            return ['ok' => false, 'error' => 'Pushin Pay: informe o CPF ou CNPJ do titular da chave PIX.'];
        }
        if ($keyDigits === '' || ! in_array(strlen($keyDigits), [11, 14], true)) {
            return ['ok' => false, 'error' => 'Pushin Pay: o saque só aceita chave PIX do tipo CPF ou CNPJ.'];
        }

        $body = [
            'value' => $valueCentavos,
            'pix_key_type' => 'national_registration',
            'pix_key' => $keyDigits,
            'receiver_national_registration' => $document,
        ];
        $webhookUrl = trim($webhookUrl);
        if ($webhookUrl !== '') {
            $body['webhook_url'] = $webhookUrl;
        }

        try {
            $response = $this->http($token)->post($this->getBaseUrl($credentials).'/pix/cashOut', $body);
        } catch (\Throwable $e) {
            Log::warning('PushinPayDriver createCashOut request failed', [
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return ['ok' => false, 'error' => 'Pushin Pay: falha de comunicação ao solicitar o saque.'];
        }

        $data = $response->json();
        $raw = is_array($data) ? $data : [];
        if (! $response->successful()) {
            $message = $raw['message'] ?? $raw['error'] ?? 'Não foi possível solicitar o saque.';
            if (is_array($message)) {
                $message = json_encode($message);
            }
            $errors = $raw['errors'] ?? [];
            if (is_array($errors) && $errors !== []) {
                $first = reset($errors);
                $message = is_array($first) ? (reset($first) ?? $message) : (string) $first;
            }
            Log::warning('PushinPayDriver createCashOut failed', [
                'status' => $response->status(),
                'message' => $message,
            ]);

            return [
                'ok' => false,
                'error' => 'Pushin Pay: '.trim((string) $message),
                'raw' => $raw,
            ];
        }

        $id = trim((string) ($raw['id'] ?? ''));
        if ($id === '') {
            return ['ok' => false, 'error' => 'Pushin Pay: resposta de saque sem identificador.', 'raw' => $raw];
        }

        $status = strtolower(trim((string) ($raw['status'] ?? 'created')));
        if (in_array($status, ['canceled', 'cancelled'], true)) {
            return [
                'ok' => false,
                'error' => 'Pushin Pay: o saque foi cancelado. A chave PIX precisa pertencer ao titular da conta.',
                'transaction_id' => $id,
                'status' => 'cancelled',
                'raw' => $raw,
            ];
        }

        return [
            'ok' => true,
            'pending' => $status !== 'paid',
            'transaction_id' => $id,
            'status' => $status === 'paid' ? 'paid' : 'pending',
            'raw' => $raw,
        ];
    }

    /**
     * Status do saque: a consulta é a mesma da cobrança (GET /transactions/{id}).
     *
     * @param  array<string, mixed>  $credentials
     */
    public function getCashOutStatus(string $transactionId, array $credentials): ?string
    {
        return $this->refreshTransactionStatus($transactionId, $credentials);
    }

    /**
     * Estorno total. POST /transactions/{id}/refund. Prazo da PushinPay: 30 dias.
     * Não cancela uma assinatura PIX recorrente.
     *
     * @param  array<string, mixed>  $credentials
     * @return array{success: bool, pending?: bool, message?: string, error_code?: string, raw?: array<string, mixed>}
     */
    public function refundTransaction(array $credentials, string $txId, float $amount, string $externalId): array
    {
        $transactionId = trim($txId);
        if ($transactionId === '') {
            return [
                'success' => false,
                'message' => 'Pushin Pay: ID da cobrança ausente para estorno.',
                'error_code' => 'missing_charge_id',
            ];
        }
        $token = $this->getToken($credentials);
        if ($token === null) {
            return [
                'success' => false,
                'message' => 'Pushin Pay: API Token não configurado.',
                'error_code' => 'missing_token',
            ];
        }

        try {
            $response = $this->http($token)->post(
                $this->getBaseUrl($credentials).'/transactions/'.rawurlencode($transactionId).'/refund'
            );
        } catch (\Throwable $e) {
            Log::warning('PushinPayDriver refundTransaction request failed', [
                'order_id' => $externalId,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return [
                'success' => false,
                'message' => 'Pushin Pay: falha de comunicação ao solicitar estorno.',
                'error_code' => 'transport',
            ];
        }

        $data = $response->json();
        $raw = is_array($data) ? $data : [];
        if (! $response->successful()) {
            $message = $raw['message'] ?? 'Não foi possível estornar.';
            if (is_array($message)) {
                $message = json_encode($message);
            }

            return [
                'success' => false,
                'message' => 'Pushin Pay: '.trim((string) $message),
                'raw' => $raw,
            ];
        }

        return [
            'success' => true,
            'pending' => false,
            'message' => 'Estorno enviado à Pushin Pay.',
            'raw' => $raw,
        ];
    }

    /**
     * Responde uma infração MED. POST /infractions/{id}/med.
     *
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    public function submitInfractionDefense(array $credentials, string $infractionId, string $defense): array
    {
        $infractionId = trim($infractionId);
        $defense = trim($defense);
        if ($infractionId === '' || $defense === '') {
            throw new \InvalidArgumentException('Pushin Pay: infração ou texto da defesa ausente.');
        }
        $token = $this->getToken($credentials);
        if ($token === null) {
            throw new \RuntimeException('Pushin Pay: API Token não configurado.');
        }

        $response = $this->http($token)->post(
            $this->getBaseUrl($credentials).'/infractions/'.rawurlencode($infractionId).'/med',
            [
                'defense' => $defense,
                'files' => [],
            ]
        );

        $data = $response->json();
        $raw = is_array($data) ? $data : [];
        if (! $response->successful()) {
            $message = $raw['message'] ?? 'Não foi possível enviar a defesa.';
            if (is_array($message)) {
                $message = json_encode($message);
            }
            throw new \RuntimeException('Pushin Pay: '.trim((string) $message));
        }

        return $raw;
    }

    /**
     * Confirma na API que a infração MED existe para a transação.
     * GET /transactions/{id}/infraction e, se preciso, GET /infractions.
     *
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>|null
     */
    public function findInfraction(array $credentials, string $infractionId, string $transactionId): ?array
    {
        $infractionId = trim($infractionId);
        $transactionId = trim($transactionId);
        if ($infractionId === '' || $transactionId === '') {
            return null;
        }
        $token = $this->getToken($credentials);
        if ($token === null) {
            return null;
        }
        $baseUrl = $this->getBaseUrl($credentials);

        $byTransaction = $this->fetchTransactionInfraction($transactionId, $token, $baseUrl);
        if (is_array($byTransaction) && $this->infractionMatches($byTransaction, $infractionId, $transactionId)) {
            return $byTransaction;
        }

        foreach ($this->listInfractions($token, $baseUrl) as $row) {
            if ($this->infractionMatches($row, $infractionId, $transactionId)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchTransactionInfraction(string $transactionId, string $token, string $baseUrl): ?array
    {
        try {
            $response = $this->http($token)->get($baseUrl.'/transactions/'.rawurlencode($transactionId).'/infraction');
        } catch (\Throwable $e) {
            Log::warning('PushinPayDriver getTransactionInfraction error', [
                'transaction_id' => $transactionId,
                'message' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        return $this->unwrapInfraction($response->json());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listInfractions(string $token, string $baseUrl): array
    {
        try {
            $response = $this->http($token)->get($baseUrl.'/infractions');
        } catch (\Throwable $e) {
            Log::warning('PushinPayDriver listInfractions error', [
                'message' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $json = $response->json();
        $rows = [];
        if (is_array($json) && isset($json['data']) && is_array($json['data'])) {
            $rows = $json['data'];
        } elseif (is_array($json) && array_is_list($json)) {
            $rows = $json;
        }

        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function unwrapInfraction(mixed $json): ?array
    {
        if (! is_array($json) || $json === []) {
            return null;
        }
        if (isset($json['data']) && is_array($json['data'])) {
            $data = $json['data'];
            if ($data === []) {
                return null;
            }
            if (array_is_list($data)) {
                $first = $data[0] ?? null;

                return is_array($first) ? $first : null;
            }

            return $data;
        }
        if (isset($json['id'])) {
            return $json;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function infractionMatches(array $row, string $infractionId, string $transactionId): bool
    {
        $remoteId = trim((string) ($row['id'] ?? $row['infraction_id'] ?? ''));
        if ($remoteId === '' || strcasecmp($remoteId, $infractionId) !== 0) {
            return false;
        }

        $remoteTx = trim((string) ($row['transaction_id'] ?? ''));
        if ($remoteTx === '' && isset($row['transaction']) && is_array($row['transaction'])) {
            $remoteTx = trim((string) ($row['transaction']['id'] ?? ''));
        }
        if ($remoteTx === '') {
            $remoteTx = trim((string) ($row['external_id'] ?? ''));
        }
        if ($remoteTx === '') {
            return true;
        }

        return strcasecmp($remoteTx, $transactionId) === 0;
    }

    private function fetchTransactionStatus(string $transactionId, string $token, string $baseUrl): ?string
    {
        try {
            $response = $this->http($token)->get($baseUrl.'/transactions/'.$transactionId);

            if (! $response->successful()) {
                if ($response->status() === 404) {
                    return null;
                }
                Log::debug('PushinPayDriver getTransactionStatus error', [
                    'transaction_id' => $transactionId,
                    'status' => $response->status(),
                ]);

                return null;
            }
            $data = $response->json();
            if (is_array($data) && $data === []) {
                return null;
            }
            $status = $data['status'] ?? null;
            if (! is_string($status)) {
                return null;
            }
            $status = strtolower($status);
            if ($status === 'paid') {
                return 'paid';
            }
            if ($status === 'canceled' || $status === 'cancelled') {
                return 'cancelled';
            }

            return 'pending';
        } catch (\Throwable $e) {
            Log::debug('PushinPayDriver getTransactionStatus error', [
                'transaction_id' => $transactionId,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function createCardPayment(
        array $credentials,
        float $amount,
        array $consumer,
        string $externalId,
        array $card
    ): array {
        throw new \RuntimeException('Pushin Pay não suporta pagamento com cartão.');
    }

    public function createBoletoPayment(
        array $credentials,
        float $amount,
        array $consumer,
        string $externalId,
        string $notificationUrl
    ): array {
        throw new \RuntimeException('Pushin Pay não suporta boleto.');
    }
}
