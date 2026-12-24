<script setup>
import { computed } from 'vue';
import { router } from '@inertiajs/vue3';
import VueApexCharts from 'vue3-apexcharts';

const props = defineProps({
    performance: { type: Object, required: true },
    valuesVisible: { type: Boolean, default: true },
    isDarkMode: { type: Boolean, default: false },
});

const emit = defineEmits(['toggle-values']);

const money = (value) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(value) || 0);
const number = (value) => new Intl.NumberFormat('pt-BR').format(Number(value) || 0);

function shownMoney(value) {
    return props.valuesVisible ? money(value) : '••••••';
}

function shownNumber(value) {
    return props.valuesVisible ? number(value) : '••••';
}

function changePeriod(month, year) {
    router.get('/dashboard', { aba: 'desempenho', mes: month, ano: year }, { preserveState: false });
}

const kpis = computed(() => {
    const data = props.performance?.kpis || {};
    return [
        { key: 'revenue', label: 'Faturamento no mês', value: shownMoney(data.revenue?.value), hint: data.revenue?.hint },
        { key: 'paid_sales', label: 'Vendas pagas', value: shownNumber(data.paid_sales?.value), hint: data.paid_sales?.hint },
        { key: 'ticket', label: 'Ticket médio', value: shownMoney(data.ticket?.value), hint: data.ticket?.hint },
        { key: 'net', label: 'Recebido líquido', value: shownMoney(data.net?.value), hint: data.net?.hint },
        { key: 'fees', label: 'Taxas no mês', value: shownMoney(data.fees?.value), hint: data.fees?.hint },
        { key: 'withdrawn', label: 'Sacado este mês', value: shownMoney(data.withdrawn?.value), hint: data.withdrawn?.hint },
    ];
});

const axisColor = computed(() => (props.isDarkMode ? '#a1a1aa' : '#71717a'));
const gridColor = computed(() => (props.isDarkMode ? '#3f3f46' : '#e4e4e7'));

const dailyOptions = computed(() => ({
    chart: { type: 'line', toolbar: { show: false }, fontFamily: 'inherit', zoom: { enabled: false } },
    colors: ['var(--color-primary)', '#0f766e'],
    stroke: { width: [0, 3], curve: 'smooth' },
    plotOptions: { bar: { borderRadius: 4, columnWidth: '55%' } },
    dataLabels: { enabled: false },
    xaxis: {
        categories: (props.performance?.daily || []).map((point) => String(point.day)),
        labels: { style: { colors: axisColor.value, fontSize: '11px' } },
    },
    yaxis: [
        { labels: { style: { colors: axisColor.value }, formatter: (value) => (props.valuesVisible ? money(value) : '') } },
        { opposite: true, labels: { style: { colors: axisColor.value }, formatter: (value) => (props.valuesVisible ? number(value) : '') } },
    ],
    grid: { borderColor: gridColor.value, strokeDashArray: 4 },
    legend: { labels: { colors: axisColor.value } },
    tooltip: {
        theme: props.isDarkMode ? 'dark' : 'light',
        y: { formatter: (value, { seriesIndex }) => (seriesIndex === 0 ? shownMoney(value) : shownNumber(value)) },
    },
}));

const dailySeries = computed(() => [
    { name: 'Vendido', type: 'column', data: (props.performance?.daily || []).map((point) => (props.valuesVisible ? point.revenue : 0)) },
    { name: 'Vendas', type: 'line', data: (props.performance?.daily || []).map((point) => (props.valuesVisible ? point.sales : 0)) },
]);

const monthlyOptions = computed(() => ({
    chart: { type: 'line', toolbar: { show: false }, fontFamily: 'inherit', zoom: { enabled: false } },
    colors: ['var(--color-primary)', '#0f766e', '#b45309'],
    stroke: { width: [0, 0, 3], curve: 'smooth' },
    plotOptions: { bar: { borderRadius: 4, columnWidth: '48%' } },
    dataLabels: { enabled: false },
    xaxis: {
        categories: (props.performance?.monthly || []).map((point) => point.label),
        labels: { style: { colors: axisColor.value, fontSize: '11px' } },
    },
    yaxis: [
        { labels: { style: { colors: axisColor.value }, formatter: (value) => (props.valuesVisible ? money(value) : '') } },
        { opposite: true, labels: { style: { colors: axisColor.value }, formatter: (value) => (props.valuesVisible ? number(value) : '') } },
    ],
    grid: { borderColor: gridColor.value, strokeDashArray: 4 },
    legend: { labels: { colors: axisColor.value } },
    tooltip: {
        theme: props.isDarkMode ? 'dark' : 'light',
        y: { formatter: (value, { seriesIndex }) => (seriesIndex === 2 ? shownNumber(value) : shownMoney(value)) },
    },
}));

const monthlySeries = computed(() => [
    { name: 'Vendido', type: 'column', data: (props.performance?.monthly || []).map((point) => (props.valuesVisible ? point.revenue : 0)) },
    { name: 'Recebido', type: 'column', data: (props.performance?.monthly || []).map((point) => (props.valuesVisible ? point.net : 0)) },
    { name: 'Vendas', type: 'line', data: (props.performance?.monthly || []).map((point) => (props.valuesVisible ? point.sales : 0)) },
]);

const buyerOptions = computed(() => ({
    chart: { type: 'donut', fontFamily: 'inherit' },
    labels: (props.performance?.buyers?.items || []).map((item) => item.label),
    colors: ['var(--color-primary)', '#0f766e', '#a1a1aa'],
    legend: { position: 'bottom', labels: { colors: axisColor.value } },
    dataLabels: { enabled: false },
    stroke: { width: 0 },
    plotOptions: {
        pie: {
            donut: {
                size: '72%',
                labels: {
                    show: true,
                    total: {
                        show: true,
                        label: 'No mês',
                        formatter: () => shownMoney(props.performance?.buyers?.total || 0),
                    },
                },
            },
        },
    },
    tooltip: { y: { formatter: (value) => shownMoney(value) } },
}));

const buyerSeries = computed(() => (props.performance?.buyers?.items || []).map((item) => (props.valuesVisible ? item.amount : 0)));

const cashflowOptions = computed(() => ({
    chart: { type: 'line', toolbar: { show: false }, fontFamily: 'inherit', zoom: { enabled: false } },
    colors: ['var(--color-primary)', '#be123c', '#0f766e'],
    stroke: { width: [0, 0, 3], curve: 'smooth' },
    plotOptions: { bar: { borderRadius: 4, columnWidth: '48%' } },
    dataLabels: { enabled: false },
    xaxis: {
        categories: (props.performance?.cashflow || []).map((point) => point.label),
        labels: { style: { colors: axisColor.value, fontSize: '11px' } },
    },
    yaxis: { labels: { style: { colors: axisColor.value }, formatter: (value) => (props.valuesVisible ? money(value) : '') } },
    grid: { borderColor: gridColor.value, strokeDashArray: 4 },
    legend: { labels: { colors: axisColor.value } },
    tooltip: { theme: props.isDarkMode ? 'dark' : 'light', y: { formatter: (value) => shownMoney(value) } },
}));

const cashflowSeries = computed(() => [
    { name: 'Entradas', type: 'column', data: (props.performance?.cashflow || []).map((point) => (props.valuesVisible ? point.inflow : 0)) },
    { name: 'Saques', type: 'column', data: (props.performance?.cashflow || []).map((point) => (props.valuesVisible ? point.withdrawn : 0)) },
    { name: 'Saldo do mês', type: 'line', data: (props.performance?.cashflow || []).map((point) => (props.valuesVisible ? point.balance : 0)) },
]);

const selectClass = 'rounded-xl border border-zinc-200 bg-white px-3 py-2 text-sm text-zinc-800 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-100';
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <p class="text-xs font-semibold uppercase tracking-[0.16em] text-[var(--color-primary)]">Análise da conta</p>
                <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Meu desempenho</h1>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">{{ performance.month_label }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <label class="sr-only" for="performance-month">Mês</label>
                <select
                    id="performance-month"
                    :class="selectClass"
                    :value="performance.month"
                    @change="changePeriod(Number($event.target.value), performance.year)"
                >
                    <option v-for="month in performance.months" :key="month.value" :value="month.value">{{ month.label }}</option>
                </select>
                <label class="sr-only" for="performance-year">Ano</label>
                <select
                    id="performance-year"
                    :class="selectClass"
                    :value="performance.year"
                    @change="changePeriod(performance.month, Number($event.target.value))"
                >
                    <option v-for="year in performance.years" :key="year" :value="year">{{ year }}</option>
                </select>
                <button
                    type="button"
                    class="rounded-xl border border-zinc-200 bg-white px-3 py-2 text-sm text-zinc-700 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-200"
                    @click="emit('toggle-values')"
                >
                    {{ valuesVisible ? 'Ocultar valores' : 'Mostrar valores' }}
                </button>
            </div>
        </div>

        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <div
                v-for="card in kpis"
                :key="card.key"
                class="rounded-2xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900"
            >
                <div class="h-1 w-10 rounded-full bg-[var(--color-primary)]"></div>
                <p class="mt-3 text-sm text-zinc-500 dark:text-zinc-400">{{ card.label }}</p>
                <p class="mt-1 text-2xl font-semibold text-zinc-900 dark:text-white">{{ card.value }}</p>
                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ card.hint }}</p>
            </div>
        </div>

        <div class="grid gap-4 xl:grid-cols-[1.6fr_0.8fr]">
            <section class="rounded-2xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Vendas por dia</h2>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ performance.month_label }}</p>
                <VueApexCharts type="line" height="280" :options="dailyOptions" :series="dailySeries" />
            </section>
            <section class="rounded-2xl border border-zinc-200 bg-[color-mix(in_srgb,var(--color-primary)_6%,white)] p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Destaques</h2>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">O que puxou o resultado</p>
                <div class="mt-4 space-y-3">
                    <div class="rounded-xl bg-white/80 p-3 dark:bg-zinc-800">
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Melhor mês do ano</p>
                        <p class="font-semibold text-zinc-900 dark:text-white">{{ shownMoney(performance.highlights?.best_month?.amount) }}</p>
                        <p class="text-xs text-zinc-500 dark:text-zinc-300">{{ performance.highlights?.best_month?.label }}</p>
                    </div>
                    <div class="rounded-xl bg-white/80 p-3 dark:bg-zinc-800">
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Melhor dia do mês</p>
                        <p class="font-semibold text-zinc-900 dark:text-white">{{ shownMoney(performance.highlights?.best_day?.amount) }}</p>
                        <p class="text-xs text-zinc-500 dark:text-zinc-300">{{ performance.highlights?.best_day?.label }}</p>
                    </div>
                    <div class="rounded-xl bg-white/80 p-3 dark:bg-zinc-800">
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Faturamento no ano</p>
                        <p class="font-semibold text-zinc-900 dark:text-white">{{ shownMoney(performance.highlights?.year_revenue) }}</p>
                        <p class="text-xs text-zinc-500 dark:text-zinc-300">{{ performance.year }}</p>
                    </div>
                    <div class="rounded-xl bg-white/80 p-3 dark:bg-zinc-800">
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Dias com venda no mês</p>
                        <p class="font-semibold text-zinc-900 dark:text-white">{{ performance.highlights?.days_with_sale }}/{{ performance.highlights?.days_in_month }}</p>
                        <p class="text-xs text-zinc-500 dark:text-zinc-300">{{ performance.highlights?.days_with_sale_percent }}% dos dias</p>
                    </div>
                </div>
            </section>
        </div>

        <div class="grid gap-4 xl:grid-cols-[1.6fr_0.8fr]">
            <section class="rounded-2xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Faturamento por mês</h2>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">Vendido, recebido e quantidade em {{ performance.year }}</p>
                <VueApexCharts type="line" height="280" :options="monthlyOptions" :series="monthlySeries" />
            </section>
            <section class="rounded-2xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Quem compra de você</h2>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">Pessoa física e jurídica em {{ performance.month_label }}</p>
                <VueApexCharts v-if="buyerSeries.some((value) => value > 0)" type="donut" height="280" :options="buyerOptions" :series="buyerSeries" />
                <p v-else class="mt-10 text-center text-sm text-zinc-500">Nenhuma venda paga neste mês.</p>
                <div class="mt-2 space-y-1">
                    <p v-for="item in performance.buyers?.items || []" :key="item.key" class="flex justify-between text-sm text-zinc-600 dark:text-zinc-300">
                        <span>{{ item.label }} · {{ item.percent }}%</span>
                        <span>{{ shownMoney(item.amount) }}</span>
                    </p>
                </div>
            </section>
        </div>

        <section class="rounded-2xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Entradas e saídas</h2>
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Quanto entrou de vendas e quanto saiu em saques, mês a mês</p>
            <VueApexCharts type="line" height="280" :options="cashflowOptions" :series="cashflowSeries" />
        </section>
    </div>
</template>
