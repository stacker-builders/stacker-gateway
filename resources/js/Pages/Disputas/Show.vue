<script setup>
import { useForm, usePage, Link, router } from '@inertiajs/vue3';
import LayoutInfoprodutor from '@/Layouts/LayoutInfoprodutor.vue';
import VendasTabs from '@/components/vendas/VendasTabs.vue';
import Button from '@/components/ui/Button.vue';

defineOptions({ layout: LayoutInfoprodutor });

const props = defineProps({
    dispute: { type: Object, required: true },
});

const page = usePage();

const form = useForm({
    text: '',
    attachments: [],
});

function formatBRL(cents) {
    return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format((Number(cents) || 0) / 100);
}

function onFiles(e) {
    form.attachments = Array.from(e.target.files || []);
}

function submitDefense() {
    form.post(`/vendas/disputas/${props.dispute.id}/defesa`, {
        forceFormData: true,
        preserveScroll: true,
    });
}

function generateDossier() {
    router.post(`/vendas/disputas/${props.dispute.id}/gerar-dossie`, {}, { preserveScroll: true });
}

function statusLabel(status) {
    const map = {
        open: 'Aberta',
        defense_received: 'Defesa recebida',
        defense_submitted: 'Defesa enviada',
        resolved_won: 'Ganha',
        resolved_lost: 'Perdida',
        cancelled: 'Cancelada',
    };
    return map[status] ?? status;
}
</script>

<template>
    <div class="mx-auto max-w-2xl space-y-6">
        <VendasTabs />
        <Link href="/vendas/disputas" class="text-sm text-[var(--color-primary)] hover:underline">← Voltar às disputas</Link>

        <div
            v-if="page.props.flash?.success"
            class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-900/50 dark:bg-emerald-950/40"
        >
            {{ page.props.flash.success }}
        </div>
        <div
            v-if="page.props.flash?.error"
            class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900 dark:border-red-900/50 dark:bg-red-950/40"
        >
            {{ page.props.flash.error }}
        </div>

        <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-sm dark:border-zinc-800 dark:bg-zinc-900/60">
            <h1 class="text-lg font-semibold text-zinc-900 dark:text-white">Disputa MED — pedido #{{ dispute.order?.public_reference ?? dispute.order?.id }}</h1>
            <dl class="mt-4 grid gap-2 text-sm">
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Cliente</dt>
                    <dd class="text-right">{{ dispute.customer?.name || '—' }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">E-mail do cliente</dt>
                    <dd class="break-all text-right">{{ dispute.customer?.email || '—' }}</dd>
                </div>
                <div v-if="dispute.reason" class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Motivo</dt>
                    <dd class="text-right">{{ dispute.reason }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Valor contestado</dt>
                    <dd class="font-medium">{{ formatBRL(dispute.amount_cents) }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Origem</dt>
                    <dd>{{ dispute.origin_label || 'Infoproduto' }}</dd>
                </div>
                <div class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Status</dt>
                    <dd>{{ statusLabel(dispute.status) }}</dd>
                </div>
                <div v-if="dispute.txid" class="flex justify-between gap-4">
                    <dt class="text-zinc-500">TXID</dt>
                    <dd class="truncate font-mono text-xs">{{ dispute.txid }}</dd>
                </div>
                <div v-if="dispute.defended_at" class="flex justify-between gap-4">
                    <dt class="text-zinc-500">Defesa enviada em</dt>
                    <dd>{{ new Date(dispute.defended_at).toLocaleString('pt-BR') }}</dd>
                </div>
            </dl>
            <p
                v-if="dispute.balance_held"
                class="mt-4 rounded-lg border border-orange-200 bg-orange-50 px-3 py-2 text-sm text-orange-950 dark:border-orange-900/50 dark:bg-orange-950/30 dark:text-orange-100"
            >
                O saldo desta venda está retido até a solução. Se a disputa for ganha, o valor volta para a carteira. Se for perdida, o valor sai da carteira.
            </p>
            <p class="mt-3 text-sm text-zinc-600 dark:text-zinc-400">
                A defesa vai para a {{ dispute.platform_name || 'plataforma' }}. Ela protocola na adquirente e você acompanha o resultado nesta tela.
            </p>
            <p v-if="dispute.seller_defense?.text" class="mt-4 rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-800">
                {{ dispute.seller_defense.text }}
            </p>
            <ul v-if="dispute.seller_defense?.attachments?.length" class="mt-3 space-y-1 text-sm">
                <li v-for="file in dispute.seller_defense.attachments" :key="file.index">
                    <a
                        :href="`/vendas/disputas/${dispute.id}/anexos/${file.index}`"
                        class="text-[var(--color-primary)] hover:underline"
                    >
                        {{ file.name }}
                    </a>
                </li>
            </ul>
            <div class="mt-4 flex flex-wrap gap-2">
                <Button type="button" variant="outline" @click="generateDossier">
                    Gerar prova de entrega (PDF)
                </Button>
                <a
                    v-if="dispute.has_dossier"
                    :href="`/vendas/disputas/${dispute.id}/dossie`"
                    class="inline-flex items-center rounded-lg border border-zinc-300 px-3 py-2 text-sm hover:bg-zinc-50 dark:border-zinc-600"
                >
                    Baixar dossiê
                </a>
            </div>
        </div>

        <form
            v-if="dispute.can_submit_defense"
            class="space-y-4 rounded-2xl border border-orange-200 bg-orange-50/50 p-6 dark:border-orange-900/50 dark:bg-orange-950/20"
            @submit.prevent="submitDefense"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <h2 class="font-medium text-zinc-900 dark:text-white">
                    Enviar defesa para a {{ dispute.platform_name || 'plataforma' }}
                </h2>
                <a
                    href="/vendas/disputas/como-defender"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm font-medium text-zinc-800 hover:bg-zinc-50 dark:border-zinc-600 dark:bg-zinc-900 dark:text-zinc-100 dark:hover:bg-zinc-800"
                >
                    Como montar uma boa defesa
                </a>
            </div>
            <p class="text-xs text-zinc-600 dark:text-zinc-400">
                Descreva a entrega do produto ou serviço. Até 10 anexos (PDF, JPG, PNG), 8 MiB cada.
                A {{ dispute.platform_name || 'plataforma' }} junta este material ao dossiê e envia à adquirente.
            </p>
            <textarea
                v-model="form.text"
                rows="6"
                required
                class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-600 dark:bg-zinc-900"
                placeholder="Explique o motivo da venda e comprove a entrega..."
            />
            <p v-if="form.errors.text" class="text-xs text-red-600">{{ form.errors.text }}</p>
            <input type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.webp" class="text-sm" @change="onFiles" />
            <p v-if="form.errors.attachments" class="text-xs text-red-600">{{ form.errors.attachments }}</p>
            <Button type="submit" :disabled="form.processing">
                {{ dispute.status === 'defense_received' ? 'Atualizar defesa' : 'Enviar defesa' }}
            </Button>
        </form>

        <p v-else-if="dispute.status === 'defense_submitted'" class="text-sm text-zinc-600 dark:text-zinc-400">
            A {{ dispute.platform_name || 'plataforma' }} já enviou a defesa à adquirente.
        </p>
        <p v-else-if="!dispute.is_open" class="text-sm text-zinc-500">Esta disputa não aceita mais defesa.</p>
    </div>
</template>
