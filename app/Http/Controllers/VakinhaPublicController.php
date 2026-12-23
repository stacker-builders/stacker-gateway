<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use App\Models\VakinhaCampaign;
use App\Models\VakinhaMessage;
use App\Services\MinimumChargeService;
use App\Services\Vakinha\VakinhaDonationService;
use App\Support\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VakinhaPublicController extends Controller
{
    public function show(string $slug): Response
    {
        $campaign = $this->findCampaign($slug);
        $owner = User::query()->find($campaign->tenant_id);

        $recent = Order::query()
            ->where('tenant_id', $campaign->tenant_id)
            ->where('status', 'completed')
            ->where('metadata->source', 'vakinha')
            ->where('metadata->vakinha_campaign_id', $campaign->id)
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(function (Order $order) {
                $meta = is_array($order->metadata) ? $order->metadata : [];
                $anonymous = ! empty($meta['vakinha_anonymous']);

                return [
                    'name' => $anonymous ? 'Anônimo' : (string) ($meta['consumer_name'] ?? 'Apoiador'),
                    'amount' => (float) $order->amount,
                    'created_at' => $order->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $organizerName = $owner?->trade_name ?: ($owner?->name ?: 'Organizador');
        $messages = VakinhaMessage::query()
            ->where('vakinha_campaign_id', $campaign->id)
            ->visible()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(VakinhaMessage::PER_PAGE, ['*'], 'mensagens')
            ->withQueryString()
            ->through(fn (VakinhaMessage $message) => $message->toPublicArray($organizerName));

        $goal = $campaign->goal_amount !== null ? (float) $campaign->goal_amount : null;
        $raised = (float) $campaign->raised_amount;
        $progress = ($goal !== null && $goal > 0) ? min(100, round(($raised / $goal) * 100, 1)) : null;

        $shareDescription = trim(html_entity_decode(strip_tags((string) $campaign->description), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $shareDescription = preg_replace('/\s+/u', ' ', $shareDescription) ?? '';
        if (mb_strlen($shareDescription) > 180) {
            $shareDescription = rtrim(mb_substr($shareDescription, 0, 177)).'...';
        }
        if ($shareDescription === '') {
            $shareDescription = 'Ajude esta Vakinha.';
        }

        view()->share('sharePreview', [
            'title' => $campaign->title,
            'description' => $shareDescription,
            'image' => $campaign->imageUrl(),
            'url' => $campaign->publicUrl(),
        ]);

        return Inertia::render('Vakinha/Show', [
            'campaign' => [
                'title' => $campaign->title,
                'slug' => $campaign->slug,
                'description' => HtmlSanitizer::sanitizeLessonHtml($campaign->description),
                'image_url' => $campaign->imageUrl(),
                'goal_amount' => $goal,
                'raised_amount' => $raised,
                'donations_count' => (int) $campaign->donations_count,
                'progress_percent' => $progress,
                'ends_at' => $campaign->ends_at?->toIso8601String(),
                'created_at' => $campaign->created_at?->toIso8601String(),
                'suggested_amounts' => $campaign->suggestedAmountsList(),
                'can_donate' => $campaign->canAcceptDonations(),
                'require_cpf' => $campaign->require_cpf !== false,
                'status_label' => $campaign->statusLabel(),
                'organizer_name' => $organizerName,
                'public_url' => $campaign->publicUrl(),
            ],
            'recent_donations' => $recent,
            'messages' => $messages,
            'minimum_charge_brl' => app(MinimumChargeService::class)->platformMinimumBrlForTenant((int) $campaign->tenant_id),
            'maximum_charge_brl' => app(MinimumChargeService::class)->platformMaximumBrlForTenant((int) $campaign->tenant_id),
        ]);
    }

    public function donate(Request $request, string $slug, VakinhaDonationService $service): RedirectResponse
    {
        $campaign = $this->findCampaign($slug);

        $requireCpf = $campaign->require_cpf !== false;
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'cpf' => [$requireCpf ? 'required' : 'nullable', 'string', 'max:14'],
            'anonymous' => ['nullable', 'boolean'],
            'message' => ['nullable', 'string', 'max:'.VakinhaMessage::MAX_LENGTH],
        ]);

        $result = $service->donate($campaign, round((float) $validated['amount'], 2), [
            'name' => $validated['name'],
            'email' => $validated['email'],
            'cpf' => (string) ($validated['cpf'] ?? ''),
            'anonymous' => $request->boolean('anonymous'),
            'message' => (string) ($validated['message'] ?? ''),
        ]);

        return redirect()->route('vakinha.pix', ['token' => $result['token']]);
    }

    public function pix(Request $request, VakinhaDonationService $service): Response
    {
        $token = $request->query('token');
        if (! is_string($token) || $token === '') {
            abort(404);
        }

        $resolved = $service->resolveToken($token);
        if ($resolved === null) {
            abort(404);
        }

        $order = Order::findOrFail($resolved['order_id']);
        $cached = \Illuminate\Support\Facades\Cache::get(VakinhaDonationService::CACHE_PREFIX.$token);
        $meta = is_array($order->metadata) ? $order->metadata : [];
        $campaign = VakinhaCampaign::query()->find($resolved['campaign_id']);

        $copyPaste = (is_array($cached) ? ($cached['copy_paste'] ?? null) : null)
            ?? ($meta['pix_copy_paste'] ?? null);
        if (is_string($copyPaste)) {
            $copyPaste = trim($copyPaste);
        } else {
            $copyPaste = null;
        }

        return Inertia::render('Vakinha/Pix', [
            'token' => $token,
            'order_id' => $order->id,
            'qrcode' => (is_array($cached) ? ($cached['qrcode'] ?? null) : null) ?? ($meta['pix_qrcode'] ?? null),
            'copy_paste' => $copyPaste ?? '',
            'amount' => (float) $order->amount,
            'amount_formatted' => 'R$ '.number_format((float) $order->amount, 2, ',', '.'),
            'status' => $order->status,
            'created_at' => $order->created_at?->timestamp ?? time(),
            'expiry_seconds' => 86400,
            'campaign_title' => $campaign?->title ?? (string) ($meta['vakinha_campaign_title'] ?? 'Vakinha'),
            'campaign_slug' => $campaign?->slug ?? (string) ($meta['vakinha_campaign_slug'] ?? ''),
        ]);
    }

    public function status(Request $request, VakinhaDonationService $service): JsonResponse
    {
        $token = $request->query('token');
        if (! is_string($token) || $token === '') {
            return response()->json(['status' => 'invalid'], 400);
        }

        $resolved = $service->resolveToken($token);
        if ($resolved === null) {
            return response()->json(['status' => 'not_found'], 404);
        }

        $order = Order::find($resolved['order_id']);
        if (! $order) {
            return response()->json(['status' => 'not_found'], 404);
        }

        if ($order->status === 'pending') {
            $freshLookup = filter_var($request->query('refresh'), FILTER_VALIDATE_BOOLEAN);
            app(\App\Services\PendingOrderGatewaySync::class)->tryComplete(
                $order,
                $freshLookup,
                [],
                'vakinha_status_poll',
            );
            $order->refresh();
        }

        return response()->json([
            'status' => $order->status,
            'campaign_slug' => $resolved['slug'],
        ]);
    }

    public function thanks(string $slug): Response
    {
        $campaign = $this->findCampaign($slug);

        return Inertia::render('Vakinha/Obrigado', [
            'campaign' => [
                'title' => $campaign->title,
                'slug' => $campaign->slug,
                'public_url' => $campaign->publicUrl(),
            ],
        ]);
    }

    private function findCampaign(string $slug): VakinhaCampaign
    {
        $campaign = VakinhaCampaign::query()->where('slug', $slug)->first();
        if ($campaign === null) {
            abort(404);
        }

        return $campaign;
    }
}
