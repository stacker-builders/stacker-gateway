<?php

namespace App\Http\Controllers\Platform;

use App\Gateways\GatewayRegistry;
use App\Http\Controllers\Controller;
use App\Models\InboundGatewayWebhook;
use App\Models\MedDispute;
use App\Services\PlatformAuditService;
use App\Services\PushinPay\PushinPayMedService;
use App\Support\PlatformTransactionsListing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class InboundWebhooksController extends Controller
{
    public function index(Request $request): Response
    {
        $gateway = trim((string) $request->query('gateway', ''));
        $q = trim((string) $request->query('q', ''));
        $perPage = PlatformTransactionsListing::normalizePerPage($request->query('per_page'));

        $acquirers = $this->acquirerOptions();
        $allowedSlugs = array_column($acquirers, 'slug');
        if ($gateway !== '' && ! in_array($gateway, $allowedSlugs, true)) {
            $gateway = '';
        }

        if (! Schema::hasTable('inbound_gateway_webhooks')) {
            $empty = new LengthAwarePaginator([], 0, $perPage, 1, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);

            return Inertia::render('Platform/Webhooks/Index', [
                'webhooks' => $empty,
                'acquirers' => $acquirers,
                'filters' => [
                    'gateway' => $gateway !== '' ? $gateway : null,
                    'q' => $q !== '' ? $q : null,
                    'per_page' => $perPage,
                ],
            ]);
        }

        $query = InboundGatewayWebhook::query()->orderByDesc('id');
        if ($gateway !== '') {
            $query->where('gateway_slug', $gateway);
        }

        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('event', 'like', $like)
                    ->orWhere('transaction_id', 'like', $like)
                    ->orWhere('path', 'like', $like);
            });
        }

        $webhooks = $query->paginate($perPage)->withQueryString();
        $webhooks->through(fn (InboundGatewayWebhook $row) => $this->mapRow($row));

        return Inertia::render('Platform/Webhooks/Index', [
            'webhooks' => $webhooks,
            'acquirers' => $acquirers,
            'filters' => [
                'gateway' => $gateway !== '' ? $gateway : null,
                'q' => $q !== '' ? $q : null,
                'per_page' => $perPage,
            ],
        ]);
    }

    public function acceptMed(Request $request, InboundGatewayWebhook $inboundWebhook): RedirectResponse
    {
        if (! $this->canAcceptMed($inboundWebhook)) {
            return back()->with('error', 'Este webhook não pode ser aceito manualmente.');
        }

        $payload = is_array($inboundWebhook->payload) ? $inboundWebhook->payload : [];

        try {
            $dispute = app(PushinPayMedService::class)->acceptAfterRemoteConfirm($payload);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::warning('InboundWebhooks: aceite manual de MED falhou', [
                'inbound_id' => $inboundWebhook->id,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return back()->with('error', $e->getMessage());
        }

        $note = 'MED aceito manualmente pelo admin. Disputa #'.$dispute->id.'.';
        $previous = trim((string) ($inboundWebhook->response_body ?? ''));
        $inboundWebhook->forceFill([
            'response_body' => $previous !== '' ? $previous."\n".$note : $note,
        ])->save();

        PlatformAuditService::log('platform.webhook.med_accepted_manually', [
            'inbound_webhook_id' => $inboundWebhook->id,
            'dispute_id' => $dispute->id,
            'order_id' => $dispute->order_id,
            'infraction_id' => $payload['infraction_id'] ?? null,
            'transaction_id' => $payload['transaction_id'] ?? null,
        ], $request);

        return back()->with('success', 'MED validado. O pedido foi marcado em disputa e o saldo do vendedor foi retido.');
    }

    /**
     * @return list<array{slug: string, name: string}>
     */
    private function acquirerOptions(): array
    {
        $bySlug = [];
        foreach (GatewayRegistry::all() as $def) {
            $slug = (string) ($def['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $bySlug[$slug] = [
                'slug' => $slug,
                'name' => (string) ($def['name'] ?? $slug),
            ];
        }

        if (Schema::hasTable('inbound_gateway_webhooks')) {
            $stored = InboundGatewayWebhook::query()
                ->distinct()
                ->orderBy('gateway_slug')
                ->pluck('gateway_slug');
            foreach ($stored as $slug) {
                if (! is_string($slug) || $slug === '' || isset($bySlug[$slug])) {
                    continue;
                }
                $bySlug[$slug] = [
                    'slug' => $slug,
                    'name' => $slug,
                ];
            }
        }

        $rows = array_values($bySlug);
        usort($rows, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(InboundGatewayWebhook $row): array
    {
        $def = GatewayRegistry::get((string) $row->gateway_slug);
        $medValidated = $this->medAlreadyValidated($row);

        return [
            'id' => $row->id,
            'gateway_slug' => $row->gateway_slug,
            'gateway_name' => is_array($def) ? (string) ($def['name'] ?? $row->gateway_slug) : $row->gateway_slug,
            'http_method' => $row->http_method,
            'path' => $row->path,
            'event' => $row->event,
            'transaction_id' => $row->transaction_id,
            'http_status' => $row->http_status,
            'response_body' => $row->response_body,
            'payload' => is_array($row->payload) ? $row->payload : null,
            'headers' => is_array($row->headers) ? $row->headers : null,
            'ip' => $row->ip,
            'created_at' => $row->created_at?->toIso8601String(),
            'can_accept_med' => $this->canAcceptMed($row) && ! $medValidated,
            'med_validated' => $medValidated,
        ];
    }

    private function canAcceptMed(InboundGatewayWebhook $row): bool
    {
        if (strtolower((string) $row->gateway_slug) !== 'pushinpay') {
            return false;
        }
        if (strtolower(trim((string) $row->event)) !== 'med_created') {
            return false;
        }
        $status = $row->http_status;
        if ($status !== null && $status >= 200 && $status < 300) {
            return false;
        }
        $payload = is_array($row->payload) ? $row->payload : [];
        $transactionId = trim((string) ($payload['transaction_id'] ?? ''));
        $infractionId = trim((string) ($payload['infraction_id'] ?? ''));

        return $transactionId !== '' && $infractionId !== '';
    }

    private function medAlreadyValidated(InboundGatewayWebhook $row): bool
    {
        if (strtolower((string) $row->gateway_slug) !== 'pushinpay') {
            return false;
        }
        if (strtolower(trim((string) $row->event)) !== 'med_created') {
            return false;
        }
        if (! Schema::hasTable('med_disputes')) {
            return false;
        }
        $payload = is_array($row->payload) ? $row->payload : [];
        $infractionId = trim((string) ($payload['infraction_id'] ?? ''));
        if ($infractionId === '') {
            return false;
        }

        return MedDispute::query()
            ->where('cajupay_dispute_id', PushinPayMedService::REMOTE_ID_PREFIX.$infractionId)
            ->exists();
    }
}
