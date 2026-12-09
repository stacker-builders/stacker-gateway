<?php

namespace App\Jobs;

use App\Models\Webhook;
use App\Models\WebhookLog;
use App\Services\SellerIntegrationVisibility;
use App\Support\SafeOutboundHttp;
use InvalidArgumentException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DispatchWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public int $webhookId,
        public string $eventClass,
        public array $payload
    ) {
        $this->onQueue((string) config('queue.webhooks_queue', 'webhooks'));
    }

    public function handle(): void
    {
        $webhook = Webhook::find($this->webhookId);

        if (! $webhook || ! $webhook->is_active) {
            return;
        }

        $tenantId = $webhook->tenant_id !== null ? (int) $webhook->tenant_id : null;
        if (! SellerIntegrationVisibility::effectiveForTenant(SellerIntegrationVisibility::WEBHOOK, $tenantId)) {
            return;
        }

        $eventLabel = config('webhook_events.events')[$this->eventClass] ?? $this->eventClass;
        $eventSlug = config('webhook_events.event_slugs')[$this->eventClass] ?? $this->eventClass;
        $body = [
            'event' => $eventSlug,
            'event_label' => $eventLabel,
            'payload' => $this->payload,
            'timestamp' => now()->toIso8601String(),
        ];

        try {
            // `bearer_token` é cast como encrypted; se APP_KEY estiver incorreta/mudou, isso pode lançar exceção.
            $token = null;
            try {
                $token = $webhook->bearer_token;
            } catch (\Throwable $e) {
                WebhookLog::create([
                    'webhook_id' => $webhook->id,
                    'event' => $eventSlug,
                    'event_label' => $eventLabel,
                    'request_payload' => $body,
                    'response_status' => null,
                    'response_body' => null,
                    'success' => false,
                    'error_message' => 'Bearer token inválido',
                    'source' => 'job',
                ]);

                return;
            }

            $response = SafeOutboundHttp::post(
                (string) $webhook->url,
                (string) json_encode($body),
                ['Content-Type' => 'application/json'],
                is_string($token) ? $token : null,
            );
            $responseStatus = $response->status();
            $responseBody = $response->body();
            $success = $response->successful();

            WebhookLog::create([
                'webhook_id' => $webhook->id,
                'event' => $eventSlug,
                'event_label' => $eventLabel,
                'request_payload' => $body,
                'response_status' => $responseStatus,
                'response_body' => strlen($responseBody) > 2000 ? substr($responseBody, 0, 2000).'…' : $responseBody,
                'success' => $success,
                'error_message' => $success ? null : 'HTTP '.$responseStatus,
                'source' => 'job',
            ]);

            if (! $success) {
                if ($this->job) {
                    $this->release($this->backoff);
                }
            }
        } catch (InvalidArgumentException $e) {
            WebhookLog::create([
                'webhook_id' => $webhook->id,
                'event' => $eventSlug,
                'event_label' => $eventLabel,
                'request_payload' => ['blocked' => true, 'reason' => $e->getMessage()],
                'response_status' => null,
                'response_body' => null,
                'success' => false,
                'error_message' => 'URL bloqueada: '.$e->getMessage(),
                'source' => 'job',
            ]);
        } catch (\Throwable $e) {
            WebhookLog::create([
                'webhook_id' => $webhook->id,
                'event' => $eventSlug,
                'event_label' => $eventLabel,
                'request_payload' => $body,
                'response_status' => null,
                'response_body' => null,
                'success' => false,
                'error_message' => 'Falha de entrega',
                'source' => 'job',
            ]);
            if ($this->job) {
                $this->release($this->backoff);
            }
        }
    }
}
