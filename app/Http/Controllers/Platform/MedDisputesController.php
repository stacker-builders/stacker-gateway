<?php

namespace App\Http\Controllers\Platform;

use App\Gateways\GatewayRegistry;
use App\Http\Controllers\Controller;
use App\Models\MedDispute;
use App\Models\Order;
use App\Models\User;
use App\Services\CajuPay\CajuPayMedService;
use App\Services\Med\MedDefenseDossierService;
use App\Services\Med\MedPolicyService;
use App\Services\Med\MedResolutionService;
use App\Services\Med\MedSellerDefenseService;
use App\Services\Med\PlatformInfractionReportService;
use App\Services\Bspay\BspayMedService;
use App\Services\ChargebackDefensePdfService;
use App\Services\PlatformAuditService;
use App\Services\PushinPay\PushinPayMedService;
use App\Services\Versell\VersellMedService;
use App\Services\Woovi\WooviMedService;
use App\Services\Xflow\XflowMedService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MedDisputesController extends Controller
{
    public function __construct(
        protected CajuPayMedService $medService,
        protected VersellMedService $versellMedService,
        protected BspayMedService $bspayMedService,
        protected PushinPayMedService $pushinPayMedService,
        protected XflowMedService $xflowMedService,
        protected WooviMedService $wooviMedService,
        protected MedResolutionService $resolutionService,
        protected MedDefenseDossierService $dossierService,
        protected MedSellerDefenseService $sellerDefense,
        protected MedPolicyService $policy,
    ) {}

    public function index(Request $request): Response
    {
        $status = $request->query('status', 'open');
        $party = $request->query('party', 'platform');
        $tenantId = $request->query('tenant_id');

        $q = MedDispute::query()
            ->with(['order.product', 'tenantOwner'])
            ->orderByDesc('id');

        if ($party === 'platform') {
            $q->platformManaged();
        } elseif ($party === 'tenant') {
            $q->tenantManaged();
        }

        if ($status === 'open') {
            $q->open();
        } elseif ($status === 'resolved') {
            $q->whereNotIn('status', MedDispute::openStatuses());
        }

        if ($tenantId !== null && $tenantId !== '') {
            $q->where('tenant_id', (int) $tenantId);
        }

        $rows = $q->paginate(30)->withQueryString();

        // API PIX: se a Caju já encerrou e o webhook falhou, concilia ao listar "Abertas".
        if ($status === 'open' && $party === 'tenant') {
            $this->medService->reconcileOpenDisputesFromRemote($rows->getCollection());
            $rows->setCollection(
                $rows->getCollection()
                    ->map(fn (MedDispute $d) => $d->fresh() ?? $d)
                    ->filter(fn (MedDispute $d) => $d->isOpen())
                    ->values()
            );
        }

        return Inertia::render('Platform/MedDisputes/Index', [
            'disputes' => $rows->through(fn (MedDispute $d) => $this->serialize($d)),
            'filters' => [
                'status' => $status,
                'party' => $party,
                'tenant_id' => $tenantId,
            ],
            'pageTitle' => 'Disputas MED',
        ]);
    }

    public function infracoes(Request $request, PlatformInfractionReportService $report): Response
    {
        return Inertia::render('Platform/MedDisputes/Infracoes', [
            ...$report->payload($request),
            'pageTitle' => 'Infrações gerais',
        ]);
    }

    public function show(MedDispute $dispute): Response
    {
        $dispute->load(['order.product', 'order.user', 'tenantOwner', 'resolvedBy']);
        if ($dispute->isTenantManaged() && $dispute->isOpen()) {
            $dispute = $this->medService->reconcileFromRemoteIfNeeded($dispute);
            $dispute->load(['order.product', 'order.user', 'tenantOwner', 'resolvedBy']);
        }

        return Inertia::render('Platform/MedDisputes/Show', [
            'dispute' => $this->serialize($dispute, true),
            'pageTitle' => 'Disputa MED #'.$dispute->id,
        ]);
    }

    public function generateDossier(MedDispute $dispute): RedirectResponse
    {
        try {
            $this->dossierService->generate($dispute);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Não foi possível gerar o dossiê: '.$e->getMessage());
        }

        return back()->with('success', 'Dossiê PDF gerado com sucesso.');
    }

    public function downloadDossier(MedDispute $dispute): BinaryFileResponse|RedirectResponse
    {
        if (! $this->dossierService->isAvailable($dispute)) {
            try {
                $this->dossierService->generate($dispute);
                $dispute->refresh();
            } catch (\Throwable $e) {
                report($e);

                return back()->with('error', 'Dossiê indisponível.');
            }
        }

        $path = $this->dossierService->downloadPath($dispute);
        if ($path === null) {
            return back()->with('error', 'Dossiê indisponível.');
        }

        return response()->download($path, 'med-dossie-'.$dispute->id.'.pdf');
    }

    public function exportChargebackDefense(
        Request $request,
        MedDispute $dispute,
        ChargebackDefensePdfService $defense,
    ): HttpResponse|RedirectResponse {
        $dispute->loadMissing('order');
        $order = $dispute->order;
        if ($order === null) {
            return back()->with('error', 'Esta disputa não tem pedido para emitir a contestação.');
        }

        PlatformAuditService::log('platform.dispute.chargeback_defense.exported', [
            'dispute_id' => $dispute->id,
            'order_id' => $order->id,
            'user_id' => $order->user_id,
        ], $request);

        $filename = $defense->filename($order);
        $binary = $defense->renderPdf($order);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function submitDefense(Request $request, MedDispute $dispute): RedirectResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'min:10', 'max:10000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:8192', 'mimes:pdf,jpg,jpeg,png,webp'],
        ]);

        $uploaded = $request->file('attachments', []) ?? [];
        $acceptsFiles = $this->defensePanel($dispute) === null
            && ! PushinPayMedService::isPushinPayDispute($dispute);
        $forwardFiles = $acceptsFiles
            ? $this->sellerDefense->filesForAcquirer($dispute, $uploaded)
            : $uploaded;

        try {
            if (VersellMedService::isVersellDispute($dispute)) {
                $this->versellMedService->submitDefense(
                    $dispute,
                    $validated['text'],
                    $forwardFiles
                );
            } elseif (BspayMedService::isBspayDispute($dispute)) {
                $this->bspayMedService->submitDefense(
                    $dispute,
                    $validated['text'],
                    $forwardFiles
                );
            } elseif (PushinPayMedService::isPushinPayDispute($dispute)) {
                if ($uploaded !== []) {
                    return back()->with('error', 'A PushinPay recebe o texto da defesa por aqui. Baixe os anexos do infoprodutor e envie os arquivos no painel da PushinPay.');
                }
                $this->pushinPayMedService->submitDefense($dispute, $validated['text']);
            } elseif (XflowMedService::isXflowDispute($dispute)) {
                $this->xflowMedService->submitDefense($dispute, $validated['text']);

                return back()->with('success', 'Defesa registrada. Envie também no painel da Xflow (Disputas), dentro do prazo — a API não recebe a contestação.');
            } elseif (WooviMedService::isWooviDispute($dispute)) {
                $this->wooviMedService->submitDefense($dispute, $validated['text']);

                return back()->with('success', 'Defesa registrada. Envie as evidências no painel da Woovi, dentro do prazo.');
            } else {
                $this->medService->submitDefense(
                    $dispute,
                    $validated['text'],
                    $forwardFiles
                );
            }
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', $e->getMessage() ?: 'Não foi possível enviar a defesa.');
        }

        $dispute->loadMissing('order');
        $acquirer = $this->acquirerLabel($dispute->order) ?? 'adquirente';

        return back()->with('success', 'Defesa enviada à '.$acquirer.'.');
    }

    public function downloadAttachment(MedDispute $dispute, int $index): BinaryFileResponse|RedirectResponse
    {
        $path = $this->sellerDefense->absolutePath($dispute, $index);
        if ($path === null) {
            return back()->with('error', 'Anexo indisponível.');
        }

        return response()->download($path, $this->sellerDefense->downloadName($dispute, $index));
    }

    public function resolve(Request $request, MedDispute $dispute): RedirectResponse
    {
        $validated = $request->validate([
            'outcome' => ['required', 'string', 'in:won,lost,cancelled'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->resolutionService->resolve(
                $dispute,
                $validated['outcome'],
                $request->user(),
                $validated['note'] ?? null
            );
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', $e->getMessage() ?: 'Não foi possível resolver a disputa.');
        }

        return redirect()
            ->route('plataforma.disputas.show', $dispute)
            ->with('success', 'Disputa MED resolvida.');
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(MedDispute $dispute, bool $detail = false): array
    {
        $order = $dispute->order;
        $owner = $dispute->tenantOwner;

        $data = [
            'id' => $dispute->id,
            'responsible_party' => $dispute->responsible_party,
            'cajupay_dispute_id' => $dispute->cajupay_dispute_id,
            'cajupay_payment_id' => $dispute->cajupay_payment_id,
            'status' => $dispute->status,
            'outcome' => $dispute->outcome,
            'amount_cents' => $dispute->amount_cents,
            'txid' => $dispute->txid,
            'reason' => $dispute->reason,
            'reason_code' => $dispute->reason_code,
            'defense_text' => $dispute->defense_text,
            'seller_defense' => $this->sellerDefense->publicPayload($dispute),
            'defended_at' => $dispute->defended_at?->toIso8601String(),
            'opened_at' => $dispute->opened_at?->toIso8601String(),
            'resolved_at' => $dispute->resolved_at?->toIso8601String(),
            'resolution_note' => $dispute->resolution_note,
            'has_dossier' => $this->dossierService->isAvailable($dispute),
            'contestacao_url' => $order
                ? route('plataforma.disputas.contestacao', $dispute)
                : null,
            'is_open' => $dispute->isOpen(),
            'defense_panel' => $this->defensePanel($dispute),
            'defense_via_acquirer_panel' => $this->defensePanel($dispute) !== null,
            'order_origin' => $order ? $this->policy->orderOriginLabel($order) : null,
            'acquirer_name' => $this->acquirerLabel($order),
            'tenant' => $owner ? [
                'id' => $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
            ] : null,
            'order' => $order ? [
                'id' => $order->id,
                'public_reference' => $order->public_reference,
                'amount' => (float) $order->amount,
                'status' => $order->status,
                'gateway' => $order->gateway,
            ] : null,
        ];

        if ($detail && $order) {
            $data['order']['email'] = $order->email;
            $data['order']['product_name'] = $order->product?->name;
            $data['customer'] = [
                'name' => $order->customerDisplayName(),
                'email' => $order->customerDisplayEmail(),
            ];
        }

        if ($detail && $dispute->resolvedBy) {
            $data['resolved_by'] = [
                'id' => $dispute->resolvedBy->id,
                'name' => $dispute->resolvedBy->name,
            ];
        }

        return $data;
    }

    private function acquirerLabel(?Order $order): ?string
    {
        if ($order === null) {
            return null;
        }

        $slug = strtolower(trim((string) $order->gateway));
        if ($slug === '') {
            return null;
        }

        $def = GatewayRegistry::get($slug);
        $name = is_array($def) ? trim((string) ($def['name'] ?? '')) : '';
        if ($name !== '') {
            return $name;
        }

        return Str::headline(str_replace(['_', '-'], ' ', $slug));
    }

    private function defensePanel(MedDispute $dispute): ?string
    {
        if (WooviMedService::isWooviDispute($dispute)) {
            return 'woovi';
        }
        if (XflowMedService::isXflowDispute($dispute)) {
            return 'xflow';
        }
        if (PushinPayMedService::isPushinPayDispute($dispute)) {
            return 'pushinpay';
        }

        return null;
    }
}
