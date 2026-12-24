<script setup>
import { ref, computed, onMounted, provide, watch, defineAsyncComponent } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import LayoutInfoprodutor from '@/Layouts/LayoutInfoprodutor.vue';
import { useI18n } from '@/composables/useI18n';
import { useSellerDashboardTemplate } from '@/composables/useSellerDashboardTemplate';
import DashboardViewVakinha from '@/components/dashboard/DashboardViewVakinha.vue';
import DashboardViewPerformance from '@/components/dashboard/DashboardViewPerformance.vue';

defineOptions({ layout: LayoutInfoprodutor });

const page = usePage();
const { isAurora, isKawaii, isNoir } = useSellerDashboardTemplate();

const dashboardView = computed(() => {
    if (isNoir.value) {
        return defineAsyncComponent(() => import('@/components/dashboard/DashboardViewNoir.vue'));
    }
    if (isKawaii.value) {
        return defineAsyncComponent(() => import('@/components/dashboard/DashboardViewKawaii.vue'));
    }
    if (isAurora.value) {
        return defineAsyncComponent(() => import('@/components/dashboard/DashboardViewAurora.vue'));
    }

    return defineAsyncComponent(() => import('@/components/dashboard/DashboardViewDefault.vue'));
});
const hasAchievementsProgress = computed(() => !!(page.props.achievementsProgress ?? null));
const { t } = useI18n();

const valuesVisible = ref(true);
const isDarkMode = ref(false);

onMounted(() => {
    isDarkMode.value = document.documentElement.classList.contains('dark');
});

const props = defineProps({
    period: { type: String, default: 'hoje' },
    from: { type: String, default: null },
    to: { type: String, default: null },
    chart_granularity: { type: String, default: 'day' },
    vendas_totais: { type: Number, default: 0 },
    vendas_api: { type: Number, default: 0 },
    quantidade_vendas_api: { type: Number, default: 0 },
    vendas_pendentes: { type: Number, default: 0 },
    quantidade_vendas: { type: Number, default: 0 },
    ticket_medio: { type: Number, default: 0 },
    formas_pagamento: { type: Array, default: () => [] },
    taxa_conversao: { type: Number, default: 0 },
    abandono_carrinho: { type: Number, default: 0 },
    taxa_abandono_compras: { type: Number, default: 0 },
    compras_periodo: { type: Number, default: 0 },
    reembolsos_count: { type: Number, default: 0 },
    reembolsos_total: { type: Number, default: 0 },
    quantidade_produtos: { type: Number, default: 0 },
    grafico_vendas: { type: Array, default: () => [] },
    has_affiliate_enrollments: { type: Boolean, default: false },
    affiliate_stats: { type: Object, default: null },
    affiliate_recent_sales: { type: Array, default: () => [] },
    vakinha_dashboard: { type: Object, default: null },
    performance: { type: Object, default: null },
});

const showVakinhaTab = computed(() => Boolean(props.vakinha_dashboard) && Boolean(page.props.vakinha_enabled_effective));
const medOpenCount = computed(() => Number(page.props.med_open_count ?? 0));
const activeTab = computed(() => {
    const query = String(page.url || '').split('?')[1] || '';
    const aba = new URLSearchParams(query).get('aba');
    if (aba === 'desempenho') return 'desempenho';
    if (showVakinhaTab.value && aba === 'vakinha') return 'vakinha';
    return 'vendas';
});

function dashboardQuery(extra = {}) {
    const tab = extra.aba || activeTab.value;
    const period = extra.period ?? props.period ?? 'hoje';
    const query = { period };
    if (period === 'personalizado') {
        query.from = extra.from || fromDate.value || props.from || todayIso();
        query.to = extra.to || toDate.value || props.to || todayIso();
    }
    if (tab === 'vakinha') {
        query.aba = 'vakinha';
    }
    if (tab === 'desempenho') {
        query.aba = 'desempenho';
        query.mes = extra.mes ?? props.performance?.month;
        query.ano = extra.ano ?? props.performance?.year;
    }
    return query;
}

function setDashboardTab(tab) {
    router.get('/dashboard', dashboardQuery({ aba: tab }), { preserveState: false });
}

const periodOptions = [
    { value: 'hoje', label: t('period.today', 'Hoje') },
    { value: 'ontem', label: t('period.yesterday', 'Ontem') },
    { value: '7dias', label: t('period.7days', '7 dias') },
    { value: 'mes', label: t('period.month', 'Mês') },
    { value: 'ano', label: t('period.year', 'Ano') },
    { value: 'total', label: t('period.total', 'Total') },
    { value: 'personalizado', label: t('period.custom', 'Personalizado') },
];

const fromDate = ref(props.from ?? '');
const toDate = ref(props.to ?? '');

watch(() => props.from, (value) => { fromDate.value = value ?? ''; });
watch(() => props.to, (value) => { toDate.value = value ?? ''; });

function todayIso() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');

    return `${y}-${m}-${day}`;
}

const dashboardLabels = computed(() => ({
    totalSales: t('dashboard.total_sales', 'Vendas totais'),
    apiSales: t('dashboard.api_sales', 'Vendas API'),
    pendingSales: t('dashboard.pending_sales', 'Vendas pendentes'),
    salesCount: t('dashboard.sales_count', 'Quantidade de vendas'),
    avgTicket: t('dashboard.avg_ticket', 'Ticket médio'),
    paymentMethods: t('dashboard.payment_methods', 'Formas de pagamento'),
    noPayments: t('dashboard.no_payments', 'Nenhum pagamento no período'),
    conversionRate: t('dashboard.conversion_rate', 'Taxa de conversão geral'),
    cartAbandonment: t('dashboard.cart_abandonment', 'Carrinho abandonado / compras'),
    abandonedCount: t('dashboard.abandoned_count', 'abandonados'),
    purchasesCount: t('dashboard.purchases_count', 'compras'),
    refunds: t('dashboard.refunds', 'Reembolso'),
    ordersCount: t('dashboard.orders_count', 'pedido(s)'),
    products: t('dashboard.products', 'Produtos'),
    salesPerformance: t('dashboard.sales_performance', 'Desempenho de vendas'),
    noSalesData: t('dashboard.no_sales_data', 'Nenhum dado de vendas no período'),
}));

function setPeriod(value) {
    if (value === 'personalizado') {
        const today = todayIso();
        router.get('/dashboard', dashboardQuery({
            period: 'personalizado',
            from: fromDate.value || props.from || today,
            to: toDate.value || props.to || today,
        }), { preserveState: false });
        return;
    }
    router.get('/dashboard', dashboardQuery({ period: value }), { preserveState: false });
}

function applyCustomPeriod() {
    const today = todayIso();
    router.get('/dashboard', dashboardQuery({
        period: 'personalizado',
        from: fromDate.value || today,
        to: toDate.value || today,
    }), { preserveState: false });
}

function chartCategory(point) {
    if (props.chart_granularity === 'hour') {
        return `${Number(point.data)}h`;
    }
    const parts = String(point.data || '').split('-');
    if (props.chart_granularity === 'month' && parts.length >= 2) {
        return `${parts[1]}/${parts[0]}`;
    }
    const day = parts[2];
    const month = parts[1];

    return day && month ? `${day}/${month}` : point.data;
}

provide('dashboardCustomPeriod', {
    from: fromDate,
    to: toDate,
    period: computed(() => props.period),
    startLabel: computed(() => t('dashboard.date_start', 'Data inicial')),
    endLabel: computed(() => t('dashboard.date_end', 'Data final')),
    applyLabel: computed(() => t('dashboard.apply_period', 'Aplicar')),
    apply: applyCustomPeriod,
});

function formatBRL(value) {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
}

function displayCurrency(value) {
    return valuesVisible.value ? formatBRL(value) : '••••••';
}

function displayNumber(value) {
    return valuesVisible.value ? String(value) : '—';
}

const chartSeries = computed(() => [
    {
        name: t('sales.tab_sales', 'Vendas'),
        data: valuesVisible.value
            ? props.grafico_vendas.map((d) => d.total)
            : props.grafico_vendas.map(() => 0),
    },
]);

const chartOptions = computed(() => ({
    chart: {
        type: 'area',
        toolbar: { show: false },
        zoom: { enabled: false },
        fontFamily: 'inherit',
        animations: { enabled: true, speed: 600 },
    },
    colors: ['var(--color-primary)'],
    dataLabels: {
        enabled: true,
        formatter: (v) => (valuesVisible.value ? formatBRL(v) : ''),
        style: { fontSize: '11px' },
        offsetY: -4,
    },
    stroke: { curve: 'smooth', width: 2.5 },
    fill: {
        type: 'gradient',
        gradient: {
            shadeIntensity: 0.3,
            opacityFrom: 0.5,
            opacityTo: 0.08,
        },
    },
    markers: {
        size: 4,
        strokeWidth: 2,
        hover: { size: 6 },
    },
    xaxis: {
        categories: props.grafico_vendas.map((d) => chartCategory(d)),
        labels: { style: { colors: '#71717a', fontSize: '12px' } },
        axisBorder: { show: true },
        crosshairs: { show: true },
    },
    yaxis: {
        labels: {
            style: { colors: '#71717a', fontSize: '12px' },
            formatter: (v) => formatBRL(v),
        },
    },
    grid: {
        borderColor: 'var(--chart-grid, #e4e4e7)',
        strokeDashArray: 4,
        xaxis: { lines: { show: false } },
        yaxis: { lines: { show: true } },
        padding: { top: 20, right: 10, bottom: 0, left: 0 },
    },
    tooltip: {
        theme: isDarkMode.value ? 'dark' : 'light',
        shared: true,
        intersect: false,
        x: { format: props.chart_granularity === 'hour' ? 'HH' : 'dd/MM/yyyy' },
        y: { formatter: (v) => (valuesVisible.value ? formatBRL(v) : '••••••') },
        style: { fontSize: '13px' },
    },
    crosshairs: {
        stroke: { width: 1, dashArray: 4 },
    },
}));

provide('auroraDashboard', {
    vendas_totais: computed(() => props.vendas_totais),
    grafico_vendas: computed(() => props.grafico_vendas),
    valuesVisible,
    formatCurrency: computed(() => formatBRL),
});

provide('kawaiiDashboard', {
    vendas_totais: computed(() => props.vendas_totais),
    grafico_vendas: computed(() => props.grafico_vendas),
    valuesVisible,
    formatCurrency: computed(() => formatBRL),
});

const sharedViewProps = computed(() => ({
    title: t('dashboard.title', 'Dashboard'),
    subtitle: t('dashboard.subtitle', 'Visão geral de desempenho, vendas e métricas do período.'),
    hasAchievementsProgress: hasAchievementsProgress.value,
    period: props.period,
    periodOptions,
    valuesVisible: valuesVisible.value,
    periodLabel: t('dashboard.period', 'Período'),
    hideValuesLabel: t('dashboard.hide_values', 'Ocultar valores'),
    showValuesLabel: t('dashboard.show_values', 'Mostrar valores'),
    vendas_totais: props.vendas_totais,
    vendas_api: props.vendas_api,
    quantidade_vendas_api: props.quantidade_vendas_api,
    vendas_pendentes: props.vendas_pendentes,
    quantidade_vendas: props.quantidade_vendas,
    ticket_medio: props.ticket_medio,
    formas_pagamento: props.formas_pagamento,
    taxa_conversao: props.taxa_conversao,
    abandono_carrinho: props.abandono_carrinho,
    taxa_abandono_compras: props.taxa_abandono_compras,
    compras_periodo: props.compras_periodo,
    reembolsos_count: props.reembolsos_count,
    reembolsos_total: props.reembolsos_total,
    quantidade_produtos: props.quantidade_produtos,
    grafico_vendas: props.grafico_vendas,
    chartOptions: chartOptions.value,
    chartSeries: chartSeries.value,
    labels: dashboardLabels.value,
    displayCurrency,
    displayNumber,
}));
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap gap-2">
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-medium"
                :class="activeTab === 'vendas'
                    ? 'bg-[var(--color-primary)] text-white'
                    : 'border border-zinc-200 bg-white text-zinc-700 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-200'"
                @click="setDashboardTab('vendas')"
            >
                Vendas
            </button>
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-medium"
                :class="activeTab === 'desempenho'
                    ? 'bg-[var(--color-primary)] text-white'
                    : 'border border-zinc-200 bg-white text-zinc-700 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-200'"
                @click="setDashboardTab('desempenho')"
            >
                Meu desempenho
            </button>
            <button
                v-if="showVakinhaTab"
                type="button"
                class="rounded-xl px-4 py-2 text-sm font-medium"
                :class="activeTab === 'vakinha'
                    ? 'bg-[var(--color-primary)] text-white'
                    : 'border border-zinc-200 bg-white text-zinc-700 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-200'"
                @click="setDashboardTab('vakinha')"
            >
                Vakinha
            </button>
        </div>

        <div
            v-if="medOpenCount > 0"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-orange-200 bg-orange-50 px-4 py-3 text-sm text-orange-950 dark:border-orange-900/50 dark:bg-orange-950/30 dark:text-orange-100"
        >
            <p>Existem valores bloqueados na conta. Consulte a área de infrações para revisar os detalhes.</p>
            <Link
                href="/vendas/disputas"
                class="inline-flex items-center rounded-lg bg-orange-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-orange-700"
            >
                Ver
            </Link>
        </div>

        <DashboardViewPerformance
            v-if="activeTab === 'desempenho' && performance"
            :performance="performance"
            :values-visible="valuesVisible"
            :is-dark-mode="isDarkMode"
            @toggle-values="valuesVisible = !valuesVisible"
        />
        <DashboardViewVakinha
            v-else-if="activeTab === 'vakinha' && vakinha_dashboard"
            :period="period"
            :period-options="periodOptions"
            :values-visible="valuesVisible"
            :chart-granularity="chart_granularity"
            :dashboard="vakinha_dashboard"
            :display-currency="displayCurrency"
            :display-number="displayNumber"
            :is-dark-mode="isDarkMode"
            @update:period="setPeriod"
            @toggle-values="valuesVisible = !valuesVisible"
        />
        <component
            :is="dashboardView"
            v-else-if="dashboardView"
            v-bind="sharedViewProps"
            @update:period="setPeriod"
            @toggle-values="valuesVisible = !valuesVisible"
        />
    </div>
</template>
