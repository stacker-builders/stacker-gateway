<script setup>
import { Head } from '@inertiajs/vue3';

defineOptions({ layout: null });

const props = defineProps({
    message: {
        type: String,
        default: 'Muitas tentativas. Aguarde alguns minutos e tente novamente.',
    },
    retry_after: {
        type: Number,
        default: null,
    },
});

function goBack() {
    if (window.history.length > 1) {
        window.history.back();
        return;
    }
    window.location.assign('/');
}
</script>

<template>
    <Head title="Muitas tentativas" />
    <div class="flex min-h-screen items-center justify-center bg-zinc-50 px-4 py-16 dark:bg-zinc-950">
        <div
            class="w-full max-w-md rounded-2xl border border-zinc-200 bg-white p-8 shadow-sm dark:border-zinc-800 dark:bg-zinc-900"
            role="alert"
        >
            <p class="text-sm font-medium text-amber-700 dark:text-amber-400">Limite de tentativas</p>
            <h1 class="mt-2 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Aguarde um instante</h1>
            <p class="mt-3 text-sm leading-6 text-zinc-600 dark:text-zinc-300">
                {{ message }}
            </p>
            <p v-if="retry_after" class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                Você pode tentar de novo em {{ retry_after }} segundos.
            </p>
            <button
                type="button"
                class="mt-6 inline-flex items-center justify-center rounded-xl bg-zinc-900 px-4 py-2.5 text-sm font-medium text-white transition hover:bg-zinc-700 dark:bg-zinc-100 dark:text-zinc-900 dark:hover:bg-white"
                @click="goBack"
            >
                Voltar
            </button>
        </div>
    </div>
</template>
