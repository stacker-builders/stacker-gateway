<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\LogsSellerActivity;
use App\Models\Product;
use App\Services\SellerActivityLogService;
use App\Services\TeamAccessService;
use App\Support\ExternalSalesPageUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ProductExternalSalesPageController extends Controller
{
    use LogsSellerActivity;

    public function update(Request $request, Product $produto): RedirectResponse
    {
        $this->authorizeProduct($produto);

        $validated = $request->validate([
            'external_sales_page_enabled' => ['boolean'],
            'external_sales_page_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $enabled = $request->boolean('external_sales_page_enabled');
        $url = trim((string) ($validated['external_sales_page_url'] ?? ''));

        if ($enabled && $url === '') {
            return back()->withErrors([
                'external_sales_page_url' => 'Informe a URL HTTPS da página de vendas.',
            ])->withInput();
        }

        if ($url !== '') {
            $reason = ExternalSalesPageUrl::rejectionReason($url);
            if ($reason !== null) {
                return back()->withErrors([
                    'external_sales_page_url' => $reason,
                ])->withInput();
            }
        }

        $produto->external_sales_page_enabled = $enabled;
        $produto->external_sales_page_url = $url !== '' ? $url : null;
        $produto->save();

        $this->logSellerActivity(SellerActivityLogService::EXTERNAL_SALES_PAGE_UPDATED, $produto, [
            'name' => $produto->name,
            'enabled' => $enabled,
        ]);

        $tab = $request->query('tab');
        $redirect = route('produtos.edit', $produto).($tab ? '?tab='.urlencode((string) $tab) : '');

        return redirect($redirect)->with('success', 'Página de vendas externa atualizada.');
    }

    private function authorizeProduct(Product $produto): void
    {
        $user = auth()->user();
        if ((int) $produto->tenant_id !== (int) $user->tenant_id) {
            abort(403);
        }

        if ($user->isTeam()) {
            $allowed = app(TeamAccessService::class)->allowedProductIdsFor($user);
            if (! in_array($produto->id, $allowed, true)) {
                abort(403);
            }
        }
    }
}
