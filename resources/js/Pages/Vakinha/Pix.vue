<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import QrcodeVue from 'qrcode.vue';
import { copyTextToClipboard } from '@/lib/copyText';
import { usePlatformBranding } from '@/composables/usePlatformBranding';

defineOptions({ layout: null });

const props = defineProps({
    token: { type: String, required: true },
    qrcode: { type: String, default: null },
    copy_paste: { type: String, default: '' },
    amount_formatted: { type: String, default: 'R$ 0,00' },
    status: { type: String, default: 'pending' },
    campaign_title: { type: String, default: 'Vakinha' },
    campaign_slug: { type: String, default: '' },
});

const { branding, appName } = usePlatformBranding();
const logoUrl = computed(() => branding.value?.app_logo || branding.value?.app_logo_icon || '');
const status = ref(props.status === 'completed' ? 'completed' : 'pending');
const copied = ref(false);
const confirmChecking = ref(false);
const confirmFeedback = ref('');
let pollInterval = null;
let statusInFlight = false;

const qrcodeSrc = computed(() => {
    const q = (props.qrcode || '').trim();
    if (!q) return '';
    if (q.startsWith('data:') || /^https?:\/\//i.test(q)) return q;
    return `data:image/png;base64,${q}`;
});

async function copyPix() {
    copied.value = await copyTextToClipboard(props.copy_paste);
}

async function checkStatus(refresh = false) {
    if (statusInFlight) return { status: status.value || 'pending' };
    statusInFlight = true;
    try {
        const { data } = await axios.get('/vakinha/status', {
            params: { token: props.token, refresh: refresh ? 1 : undefined },
        });
        if (data.status === 'completed') {
            status.value = 'completed';
            confirmFeedback.value = 'Pagamento aprovado! Redirecionando...';
            if (pollInterval) clearInterval(pollInterval);
            const slug = data.campaign_slug || props.campaign_slug;
            if (slug) router.visit(`/vakinha/${slug}/obrigado`);
        }
        return data;
    } catch {
        return { status: 'pending' };
    } finally {
        statusInFlight = false;
    }
}

function onConfirmPayment() {
    confirmChecking.value = true;
    confirmFeedback.value = 'Aguardando...';
    checkStatus(true).then((data) => {
        confirmChecking.value = false;
        if (data.status !== 'completed') {
            confirmFeedback.value = 'Ainda aguardando. O pagamento é confirmado automaticamente.';
        }
    });
}

onMounted(() => {
    if (status.value !== 'completed') {
        checkStatus();
        pollInterval = setInterval(checkStatus, 2500);
    } else if (props.campaign_slug) {
        router.visit(`/vakinha/${props.campaign_slug}/obrigado`);
    }
});

onUnmounted(() => {
    if (pollInterval) clearInterval(pollInterval);
});
</script>

<template>
    <Head title="Pagar doação com PIX" />
    <div class="min-h-screen bg-zinc-50">
        <header class="border-b border-zinc-200 bg-white">
            <div class="mx-auto flex h-16 max-w-lg items-center px-4">
                <img v-if="logoUrl" :src="logoUrl" :alt="appName" class="h-9 max-w-[180px] object-contain" />
                <span v-else class="font-semibold">{{ appName }}</span>
            </div>
        </header>
        <main class="mx-auto max-w-lg px-4 py-8">
            <div class="rounded-2xl border border-zinc-200 bg-white p-6 text-center shadow-sm">
                <p class="text-sm text-zinc-500">{{ campaign_title }}</p>
                <h1 class="mt-1 text-2xl font-semibold">{{ amount_formatted }}</h1>
                <p class="mt-2 text-sm text-zinc-500">Pague com PIX para confirmar sua doação.</p>
                <div class="mt-6 flex justify-center">
                    <img v-if="qrcodeSrc" :src="qrcodeSrc" alt="QR Code PIX" class="h-52 w-52" />
                    <QrcodeVue v-else-if="copy_paste" :value="copy_paste" :size="208" />
                </div>
                <p class="mt-4 break-all rounded-lg bg-zinc-50 p-3 text-left text-xs text-zinc-600">{{ copy_paste }}</p>
                <button type="button" class="mt-4 w-full rounded-xl bg-zinc-900 px-4 py-3 text-sm font-semibold text-white" @click="copyPix">
                    {{ copied ? 'Código copiado' : 'Copiar código PIX' }}
                </button>
                <button
                    type="button"
                    class="mt-3 w-full rounded-xl border border-zinc-300 bg-white px-4 py-3 text-sm font-semibold text-zinc-900 disabled:opacity-70"
                    :disabled="confirmChecking || status === 'completed'"
                    @click="onConfirmPayment"
                >
                    {{ confirmChecking ? 'Verificando...' : 'Confirmar pagamento' }}
                </button>
                <p class="mt-4 text-xs text-zinc-500">Aguardando confirmação do pagamento…</p>
                <p v-if="confirmFeedback" class="mt-2 text-xs text-zinc-500">{{ confirmFeedback }}</p>
            </div>
        </main>
    </div>
</template>
