<?php

namespace App\Services;

use App\Models\Order;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use App\Support\BrazilianDocuments;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class SellerPerformanceService
{
    /** @var array<int, string> */
    private const MONTHS = [
        1 => 'Janeiro',
        2 => 'Fevereiro',
        3 => 'Março',
        4 => 'Abril',
        5 => 'Maio',
        6 => 'Junho',
        7 => 'Julho',
        8 => 'Agosto',
        9 => 'Setembro',
        10 => 'Outubro',
        11 => 'Novembro',
        12 => 'Dezembro',
    ];

    /**
     * @param  list<string>|null  $allowedProductIds
     * @return array<string, mixed>
     */
    public function forTenant(?int $tenantId, int $year, int $month, ?array $allowedProductIds = null): array
    {
        $now = Carbon::now();
        $year = max(2000, min($now->year, $year));
        $month = max(1, min(12, $month));

        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $previousStart = $monthStart->copy()->subMonth()->startOfMonth();
        $previousEnd = $previousStart->copy()->endOfMonth();
        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();

        $rangeStart = $previousStart->lt($yearStart) ? $previousStart : $yearStart;
        $orders = $this->paidSales($tenantId, $rangeStart, $yearEnd, $allowedProductIds);
        $breakdowns = $this->breakdowns($orders, (int) ($tenantId ?? 0));

        $monthOrders = $this->between($orders, $monthStart, $monthEnd);
        $previousOrders = $this->between($orders, $previousStart, $previousEnd);
        $yearOrders = $this->between($orders, $yearStart, $yearEnd);

        $current = $this->totals($monthOrders, $breakdowns);
        $previous = $this->totals($previousOrders, $breakdowns);
        $withdrawn = $this->withdrawnTotal($tenantId, $monthStart, $monthEnd);
        $previousWithdrawn = $this->withdrawnTotal($tenantId, $previousStart, $previousEnd);

        $hadSaleBeforeMonth = $this->hadSaleBefore($tenantId, $monthStart, $allowedProductIds);
        $revenueHint = (! $hadSaleBeforeMonth && $current['revenue'] > 0)
            ? 'Primeiro mês com vendas'
            : $this->compareHint($current['revenue'], $previous['revenue'], 'Sem base de comparação');

        $daysInMonth = $monthStart->daysInMonth;
        $daysWithSale = $monthOrders
            ->map(fn (Order $order) => $order->created_at?->toDateString())
            ->filter()
            ->unique()
            ->count();

        return [
            'year' => $year,
            'month' => $month,
            'month_label' => self::MONTHS[$month].' de '.$year,
            'years' => $this->availableYears($tenantId, $allowedProductIds, $now->year),
            'months' => collect(self::MONTHS)->map(fn (string $label, int $value) => [
                'value' => $value,
                'label' => $label,
            ])->values()->all(),
            'kpis' => [
                'revenue' => $this->kpi($current['revenue'], $revenueHint),
                'paid_sales' => $this->kpi($current['count'], $this->compareHint($current['count'], $previous['count'], 'Sem base de comparação'), false),
                'ticket' => $this->kpi($current['ticket'], $this->compareHint($current['ticket'], $previous['ticket'], 'Sem base de comparação')),
                'net' => $this->kpi($current['net'], $this->compareHint($current['net'], $previous['net'], 'Sem base de comparação')),
                'fees' => $this->kpi($current['fees'], $this->compareHint($current['fees'], $previous['fees'], 'Sem base de comparação')),
                'withdrawn' => $this->kpi($withdrawn, $this->compareHint($withdrawn, $previousWithdrawn, 'Nenhum saque no mês anterior')),
            ],
            'daily' => $this->dailySeries($monthOrders, $monthStart, $daysInMonth),
            'highlights' => [
                'best_month' => $this->bestMonth($yearOrders),
                'best_day' => $this->bestDay($monthOrders, $month),
                'year_revenue' => round((float) $yearOrders->sum(fn (Order $order) => (float) $order->amount), 2),
                'days_with_sale' => $daysWithSale,
                'days_in_month' => $daysInMonth,
                'days_with_sale_percent' => $daysInMonth > 0 ? round(($daysWithSale / $daysInMonth) * 100, 0) : 0,
            ],
            'monthly' => $this->monthlySeries($yearOrders, $breakdowns, $year),
            'buyers' => $this->buyerSplit($monthOrders),
            'cashflow' => $this->cashflowSeries($tenantId, $yearOrders, $breakdowns, $year),
        ];
    }

    /**
     * @param  list<string>|null  $allowedProductIds
     * @return Collection<int, Order>
     */
    private function paidSales(?int $tenantId, Carbon $start, Carbon $end, ?array $allowedProductIds): Collection
    {
        if ($tenantId === null || $tenantId < 1) {
            return collect();
        }

        $query = Order::forTenant($tenantId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$start, $end])
            ->where(function ($inner) {
                $inner->whereNull('metadata->source')
                    ->orWhere('metadata->source', '!=', 'vakinha');
            });

        if (is_array($allowedProductIds)) {
            $query->whereIn('product_id', $allowedProductIds ?: ['__none__']);
        }

        return $query->get(['id', 'tenant_id', 'amount', 'cpf', 'payment_method', 'gateway', 'metadata', 'created_at', 'product_id']);
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array<int, array{gross: float, fee: float, net: float}>
     */
    private function breakdowns(Collection $orders, int $tenantId): array
    {
        if ($orders->isEmpty() || $tenantId < 1) {
            return [];
        }

        $wallet = [];
        if (Schema::hasTable('wallet_transactions')) {
            $wallet = WalletTransaction::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('order_id', $orders->pluck('id')->all())
                ->whereIn('type', [
                    WalletTransaction::TYPE_CREDIT_SALE,
                    WalletTransaction::TYPE_CREDIT_SALE_PENDING,
                ])
                ->get(['order_id', 'type', 'amount_gross', 'amount_fee', 'amount_net', 'meta'])
                ->groupBy('order_id')
                ->all();
        }

        $result = [];
        foreach ($orders as $order) {
            $stored = $this->fromWallet($wallet[$order->id] ?? null);
            if ($stored === null) {
                $estimated = OrderFeeBreakdownService::forOrder($order, $tenantId);
                $stored = [
                    'gross' => (float) $estimated['gross'],
                    'fee' => (float) $estimated['fee'],
                    'net' => (float) $estimated['net'],
                ];
            }
            $result[(int) $order->id] = $stored;
        }

        return $result;
    }

    /**
     * @param  Collection<int, WalletTransaction>|null  $txs
     * @return array{gross: float, fee: float, net: float}|null
     */
    private function fromWallet(?Collection $txs): ?array
    {
        if ($txs === null || $txs->isEmpty()) {
            return null;
        }

        $credits = $txs->where('type', WalletTransaction::TYPE_CREDIT_SALE);
        if ($credits->isNotEmpty()) {
            return [
                'gross' => round((float) $credits->sum('amount_gross'), 2),
                'fee' => round((float) $credits->sum('amount_fee'), 2),
                'net' => round((float) $credits->sum('amount_net'), 2),
            ];
        }

        $pending = $txs
            ->where('type', WalletTransaction::TYPE_CREDIT_SALE_PENDING)
            ->filter(function (WalletTransaction $tx) {
                $meta = is_array($tx->meta) ? $tx->meta : [];

                return empty($meta['released_at']);
            });

        if ($pending->isEmpty()) {
            return null;
        }

        return [
            'gross' => round((float) $pending->sum('amount_gross'), 2),
            'fee' => round((float) $pending->sum('amount_fee'), 2),
            'net' => round((float) $pending->sum('amount_net'), 2),
        ];
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return Collection<int, Order>
     */
    private function between(Collection $orders, Carbon $start, Carbon $end): Collection
    {
        return $orders->filter(function (Order $order) use ($start, $end) {
            $created = $order->created_at;

            return $created !== null && $created->betweenIncluded($start, $end);
        })->values();
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @param  array<int, array{gross: float, fee: float, net: float}>  $breakdowns
     * @return array{revenue: float, count: int, ticket: float, net: float, fees: float}
     */
    private function totals(Collection $orders, array $breakdowns): array
    {
        $revenue = round((float) $orders->sum(fn (Order $order) => (float) $order->amount), 2);
        $count = $orders->count();
        $net = 0.0;
        $fees = 0.0;
        foreach ($orders as $order) {
            $row = $breakdowns[(int) $order->id] ?? ['net' => (float) $order->amount, 'fee' => 0.0];
            $net += (float) $row['net'];
            $fees += (float) $row['fee'];
        }

        return [
            'revenue' => $revenue,
            'count' => $count,
            'ticket' => $count > 0 ? round($revenue / $count, 2) : 0.0,
            'net' => round($net, 2),
            'fees' => round($fees, 2),
        ];
    }

    private function withdrawnTotal(?int $tenantId, Carbon $start, Carbon $end): float
    {
        if ($tenantId === null || $tenantId < 1 || ! Schema::hasTable('withdrawals')) {
            return 0.0;
        }

        return round((float) Withdrawal::query()
            ->where('tenant_id', $tenantId)
            ->where('status', MerchantWithdrawalService::STATUS_PAID)
            ->whereBetween('created_at', [$start, $end])
            ->sum('amount'), 2);
    }

    /**
     * @param  list<string>|null  $allowedProductIds
     */
    private function hadSaleBefore(?int $tenantId, Carbon $monthStart, ?array $allowedProductIds): bool
    {
        if ($tenantId === null || $tenantId < 1) {
            return false;
        }

        $query = Order::forTenant($tenantId)
            ->where('status', 'completed')
            ->where('created_at', '<', $monthStart)
            ->where(function ($inner) {
                $inner->whereNull('metadata->source')
                    ->orWhere('metadata->source', '!=', 'vakinha');
            });

        if (is_array($allowedProductIds)) {
            $query->whereIn('product_id', $allowedProductIds ?: ['__none__']);
        }

        return $query->exists();
    }

    /**
     * @param  list<string>|null  $allowedProductIds
     * @return list<int>
     */
    private function availableYears(?int $tenantId, ?array $allowedProductIds, int $currentYear): array
    {
        $firstYear = $currentYear;
        if ($tenantId !== null && $tenantId > 0) {
            $query = Order::forTenant($tenantId)
                ->where('status', 'completed')
                ->where(function ($inner) {
                    $inner->whereNull('metadata->source')
                        ->orWhere('metadata->source', '!=', 'vakinha');
                });
            if (is_array($allowedProductIds)) {
                $query->whereIn('product_id', $allowedProductIds ?: ['__none__']);
            }
            $first = $query->min('created_at');
            if (is_string($first) && $first !== '') {
                $firstYear = min($currentYear, (int) Carbon::parse($first)->year);
            }
        }

        return range($firstYear, $currentYear);
    }

    /**
     * @return array{value: float|int, hint: string}
     */
    private function kpi(float|int $value, string $hint, bool $money = true): array
    {
        return [
            'value' => $money ? round((float) $value, 2) : (int) $value,
            'hint' => $hint,
        ];
    }

    private function compareHint(float|int $current, float|int $previous, string $empty): string
    {
        if ((float) $previous <= 0) {
            return $empty;
        }

        $delta = round((((float) $current - (float) $previous) / (float) $previous) * 100, 1);
        $formatted = number_format(abs($delta), 1, ',', '.');
        if ($delta > 0) {
            return '+'.$formatted.'% vs mês anterior';
        }
        if ($delta < 0) {
            return '-'.$formatted.'% vs mês anterior';
        }

        return 'Igual ao mês anterior';
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return list<array{day: int, revenue: float, sales: int}>
     */
    private function dailySeries(Collection $orders, Carbon $monthStart, int $daysInMonth): array
    {
        $byDay = [];
        foreach ($orders as $order) {
            $day = (int) $order->created_at?->day;
            if ($day < 1) {
                continue;
            }
            $byDay[$day] ??= ['revenue' => 0.0, 'sales' => 0];
            $byDay[$day]['revenue'] += (float) $order->amount;
            $byDay[$day]['sales']++;
        }

        $series = [];
        for ($day = 1; $day <= $daysInMonth; $day++) {
            $series[] = [
                'day' => $day,
                'revenue' => round((float) ($byDay[$day]['revenue'] ?? 0), 2),
                'sales' => (int) ($byDay[$day]['sales'] ?? 0),
            ];
        }

        return $series;
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array{label: string, amount: float}
     */
    private function bestMonth(Collection $orders): array
    {
        $byMonth = [];
        foreach ($orders as $order) {
            $month = (int) $order->created_at?->month;
            $byMonth[$month] = ($byMonth[$month] ?? 0) + (float) $order->amount;
        }
        if ($byMonth === []) {
            return ['label' => '—', 'amount' => 0.0];
        }
        arsort($byMonth);
        $month = (int) array_key_first($byMonth);

        return [
            'label' => self::MONTHS[$month] ?? '—',
            'amount' => round((float) $byMonth[$month], 2),
        ];
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array{label: string, amount: float}
     */
    private function bestDay(Collection $orders, int $month): array
    {
        $byDay = [];
        foreach ($orders as $order) {
            $day = (int) $order->created_at?->day;
            $byDay[$day] = ($byDay[$day] ?? 0) + (float) $order->amount;
        }
        if ($byDay === []) {
            return ['label' => '—', 'amount' => 0.0];
        }
        arsort($byDay);
        $day = (int) array_key_first($byDay);

        return [
            'label' => 'Dia '.$day.' de '.mb_strtolower(self::MONTHS[$month] ?? ''),
            'amount' => round((float) $byDay[$day], 2),
        ];
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @param  array<int, array{gross: float, fee: float, net: float}>  $breakdowns
     * @return list<array{month: int, label: string, revenue: float, net: float, sales: int}>
     */
    private function monthlySeries(Collection $orders, array $breakdowns, int $year): array
    {
        $series = [];
        for ($month = 1; $month <= 12; $month++) {
            $series[$month] = [
                'month' => $month,
                'label' => mb_substr(self::MONTHS[$month], 0, 3),
                'revenue' => 0.0,
                'net' => 0.0,
                'sales' => 0,
            ];
        }

        foreach ($orders as $order) {
            $month = (int) $order->created_at?->month;
            if (! isset($series[$month])) {
                continue;
            }
            $series[$month]['revenue'] += (float) $order->amount;
            $series[$month]['net'] += (float) ($breakdowns[(int) $order->id]['net'] ?? $order->amount);
            $series[$month]['sales']++;
        }

        return array_values(array_map(function (array $row) {
            $row['revenue'] = round($row['revenue'], 2);
            $row['net'] = round($row['net'], 2);

            return $row;
        }, $series));
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return array{total: float, items: list<array{key: string, label: string, amount: float, percent: float}>}
     */
    private function buyerSplit(Collection $orders): array
    {
        $buckets = [
            'pf' => ['label' => 'Pessoa física', 'amount' => 0.0],
            'pj' => ['label' => 'Pessoa jurídica', 'amount' => 0.0],
            'unknown' => ['label' => 'Não informado', 'amount' => 0.0],
        ];

        foreach ($orders as $order) {
            $digits = BrazilianDocuments::digits((string) ($order->cpf ?? ''));
            $key = strlen($digits) === 14 ? 'pj' : (strlen($digits) === 11 ? 'pf' : 'unknown');
            $buckets[$key]['amount'] += (float) $order->amount;
        }

        $total = round(array_sum(array_column($buckets, 'amount')), 2);
        $items = [];
        foreach ($buckets as $key => $bucket) {
            $amount = round((float) $bucket['amount'], 2);
            if ($key === 'unknown' && $amount <= 0) {
                continue;
            }
            $items[] = [
                'key' => $key,
                'label' => $bucket['label'],
                'amount' => $amount,
                'percent' => $total > 0 ? round(($amount / $total) * 100, 0) : 0,
            ];
        }

        return ['total' => $total, 'items' => $items];
    }

    /**
     * @param  Collection<int, Order>  $yearOrders
     * @param  array<int, array{gross: float, fee: float, net: float}>  $breakdowns
     * @return list<array{month: int, label: string, inflow: float, withdrawn: float, balance: float}>
     */
    private function cashflowSeries(?int $tenantId, Collection $yearOrders, array $breakdowns, int $year): array
    {
        $series = [];
        for ($month = 1; $month <= 12; $month++) {
            $start = Carbon::create($year, $month, 1)->startOfDay();
            $end = $start->copy()->endOfMonth();
            $inflow = 0.0;
            foreach ($yearOrders as $order) {
                if ($order->created_at?->betweenIncluded($start, $end)) {
                    $inflow += (float) ($breakdowns[(int) $order->id]['net'] ?? $order->amount);
                }
            }
            $withdrawn = $this->withdrawnTotal($tenantId, $start, $end);
            $series[] = [
                'month' => $month,
                'label' => mb_substr(self::MONTHS[$month], 0, 3),
                'inflow' => round($inflow, 2),
                'withdrawn' => $withdrawn,
                'balance' => round($inflow - $withdrawn, 2),
            ];
        }

        return $series;
    }
}
