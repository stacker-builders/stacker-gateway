<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick, inject } from 'vue';
import { useForm, router } from '@inertiajs/vue3';
import axios from 'axios';
import { User, UserRound, Mail, ShoppingBag, Loader2, CreditCard, Tag, Check, Pencil, ScanQrCode, X, AlertCircle, FileText, MapPin } from 'lucide-vue-next';
import CheckoutDropdown from './CheckoutDropdown.vue';
import CheckoutOrderBumps from './CheckoutOrderBumps.vue';
import CheckoutPaymentMethods from './CheckoutPaymentMethods.vue';
import AsaasCard from './gateways/asaas/Card.vue';
import CajuPaySdkMount from './CajuPaySdkMount.vue';
import PaypalButtons from './PaypalButtons.vue';
import CheckoutTurnstile from './CheckoutTurnstile.vue';
import {
    CHECKOUT_PAGARME_TOKENIZE_FORM_ID,
    PAGARME_TOKENIZE_FORM_ACTION,
    loadPagarmeTokenizeScript,
    ensurePagarmeCheckoutInit,
    requestPagarmeTokenFromForm,
    resetPagarmeTokenizeScriptState,
} from '@/composables/usePagarmeTokenizecard.js';
import { requestCieloPaymentToken, formatCieloSopHolderName } from '@/composables/useCieloSilentOrderPost.js';
import { encryptPagBankCard } from '@/composables/usePagBankEncryptCard.js';
import { loadCajuPaySdk } from '@/composables/useCajuPaySdk';
import { isValidCpf } from '@/utils/brazilianDocuments.js';
import { navigateAfterCheckout } from '@/lib/checkoutRedirect.js';
import { trackCheckoutAddPaymentInfo, trackCheckoutPurchase } from '@/composables/useCheckoutPurchaseTracking.js';
import { applyMetaAdvancedMatching } from '@/composables/useMetaCheckoutTracking.js';
import { splitCustomerName, normalizeMetaPhone } from '@/lib/metaTracking/browserPixel.js';
import { getMetricsSessionKey } from '@/lib/metricsTracking.js';
import CheckoutLegalFooter from './CheckoutLegalFooter.vue';
import { usePlatformBranding } from '@/composables/usePlatformBranding';

const STORAGE_KEY = 'checkout_draft';

const checkoutIdempotencyKey = ref(
    typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID()
        : `ck-${Date.now()}-${Math.random().toString(36).slice(2)}`
);
const checkoutSubmitting = ref(false);
const honeypotWebsite = ref('');
const turnstileToken = ref('');
const turnstileRef = ref(null);

/** Mesmas chaves que CheckoutSession::TRACKING_FIELD_KEYS (UTMfy + funis). */
const TRACKING_PARAM_KEYS = [
    'utm_source',
    'utm_medium',
    'utm_campaign',
    'utm_content',
    'utm_term',
    'sck',
    'src',
];

function utmStorageKey() {
    return `getfy_checkout_utm_${String(props.productId)}`;
}

function affiliateRefStorageKey() {
    return `getfy_checkout_aff_ref_${String(props.productId)}`;
}

function readStoredAffiliateRef() {
    if (typeof window === 'undefined' || typeof sessionStorage === 'undefined') {
        return '';
    }
    try {
        return String(sessionStorage.getItem(affiliateRefStorageKey()) || '').trim();
    } catch (_) {
        return '';
    }
}

function persistAffiliateRef(value) {
    const next = String(value || '').trim();
    if (!next || typeof sessionStorage === 'undefined') {
        return;
    }
    try {
        sessionStorage.setItem(affiliateRefStorageKey(), next);
    } catch (_) {
        /* ignore quota / private mode */
    }
}

function resolveAffiliateRef() {
    const fromProp = String(props.affiliateRef || '').trim();
    if (fromProp) {
        return fromProp;
    }
    if (typeof window !== 'undefined') {
        const fromUrl = String(new URLSearchParams(window.location.search).get('ref') || '').trim();
        if (fromUrl) {
            return fromUrl;
        }
    }
    return readStoredAffiliateRef();
}

function readUtmsFromUrl() {
    if (typeof window === 'undefined') return {};
    const p = new URLSearchParams(window.location.search);
    const o = {};
    TRACKING_PARAM_KEYS.forEach((k) => {
        const v = p.get(k);
        if (v != null && String(v).trim() !== '') o[k] = String(v).trim();
    });
    return o;
}

function mergeStoredUtms() {
    if (typeof window === 'undefined') return {};
    const fromUrl = readUtmsFromUrl();
    let stored = {};
    try {
        const raw = sessionStorage.getItem(utmStorageKey());
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && typeof parsed === 'object') stored = parsed;
        }
    } catch (_) {
        stored = {};
    }
    return { ...stored, ...fromUrl };
}

function getUtmPayload() {
    const m = mergeStoredUtms();
    const out = {};
    TRACKING_PARAM_KEYS.forEach((k) => {
        if (m[k]) out[k] = m[k];
    });
    return out;
}

function appendUtms(payload) {
    Object.assign(payload, getUtmPayload());
    return payload;
}

function getCsrfToken() {
    const match = typeof document !== 'undefined' && document.cookie ? document.cookie.match(/XSRF-TOKEN=([^;]+)/) : null;
    if (match) {
        try {
            return decodeURIComponent(match[1]);
        } catch (_) {}
    }
    return '';
}

function getCookie(name) {
    if (typeof document === 'undefined') return null;
    // escape para montar regex segura
    const escaped = String(name).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const m = document.cookie ? document.cookie.match(new RegExp('(?:^|; )' + escaped + '=([^;]*)')) : null;
    if (!m) return null;
    try {
        return decodeURIComponent(m[1]);
    } catch (_) {
        return m[1];
    }
}

function getMetaCookiePayload() {
    const fbp = getCookie('_fbp');
    const fbc = getCookie('_fbc');
    const ua = typeof navigator !== 'undefined' ? (navigator.userAgent || '') : '';
    const out = {};
    if (fbp) out.fbp = fbp;
    if (fbc) out.fbc = fbc;
    if (ua) out.user_agent = ua;
    return out;
}

const EMAIL_PROVIDERS = [
    '@gmail.com',
    '@hotmail.com',
    '@outlook.com',
    '@yahoo.com.br',
    '@icloud.com',
    '@live.com.br',
    '@bol.com.br',
    '@uol.com.br',
];

const props = defineProps({
    productId: { type: [Number, String], required: true },
    productOfferId: { type: Number, default: null },
    subscriptionPlanId: { type: Number, default: null },
    checkoutSessionToken: { type: String, default: '' },
    contentKey: { type: String, default: '' },
    contentName: { type: String, default: '' },
    tenantId: { type: [Number, String], default: null },
    /** Código ref de afiliado (query `ref` ou servidor). */
    affiliateRef: { type: String, default: '' },
    orderBumps: { type: Array, default: () => [] },
    orderBumpIds: { type: Array, default: () => [] },
    primaryColor: { type: String, default: '#7427F1' },
    formatPrice: { type: Function, default: (v, c) => `R$ ${Number(v).toFixed(2)}` },
    priceInCurrency: { type: Function, default: (v) => Number(v) || 0 },
    config: { type: Object, default: () => ({}) },
    /** Métodos disponíveis: [{ id: 'pix'|'card'|'boleto', label: string, gateway_name?: string }] */
    availablePaymentMethods: { type: Array, default: () => [] },
    /** Preenchido quando o usuário aceita o cupom no exit popup (mostra o campo e preenche) */
    prefillCoupon: { type: String, default: '' },
    t: { type: Function, default: (k) => k },
    displayCurrency: { type: String, default: 'BRL' },
    /** Código do país (ISO) detectado por geo para pré-selecionar o DDI do telefone */
    suggestedCountryCode: { type: String, default: null },
    /** Payee code Efí para tokenização de cartão (obrigatório quando payment_method === 'card' com gateway efi). */
    cardPayeeCode: { type: String, default: '' },
    /** Se o gateway Efí está em homologação: token deve ser gerado com setEnvironment('sandbox'). */
    cardEfiSandbox: { type: Boolean, default: false },
    /** Publishable Key Stripe para tokenização de cartão (quando gateway cartão é stripe). */
    cardStripePublishableKey: { type: String, default: '' },
    /** Se o gateway Stripe está em ambiente de teste. */
    cardStripeSandbox: { type: Boolean, default: false },
    /** Se o Stripe Link está habilitado no Card Element (disableLink = !value). */
    cardStripeLinkEnabled: { type: Boolean, default: true },
    cardInstallmentsEnabled: { type: Boolean, default: false },
    cardMaxInstallments: { type: Number, default: 1 },
    checkoutTotalBrl: { type: Number, default: 0 },
    conversionPixels: { type: Object, default: () => ({}) },
    requiresShipping: { type: Boolean, default: false },
    productSubtotalBrl: { type: Number, default: 0 },
    /** Public Key Mercado Pago para Payment Brick (cartão). */
    cardMercadopagoPublicKey: { type: String, default: '' },
    /** Se o gateway Mercado Pago está em sandbox. */
    cardMercadopagoSandbox: { type: Boolean, default: false },
    /** Chaves por gateway slug para gateways de plugin (checkout_payload_keys). Ex.: { 'meu-gateway': { publishable_key: '...' } } */
    cardGatewayKeys: { type: Object, default: () => ({}) },
    paypalClientId: { type: String, default: '' },
    paypalSandbox: { type: Boolean, default: false },
    /** Participantes OpenX para PIX automático (organisationId / authorisationServerId). */
    linaopenxPixAuto: { type: Object, default: () => ({ participants: [] }) },
    checkoutLocale: { type: String, default: 'pt_BR' },
    /** Cloudflare Turnstile: { enabled, site_key, mode } */
    turnstile: { type: Object, default: () => ({ enabled: false, site_key: '', mode: 'pix_boleto' }) },
    checkoutBuilderPreview: { type: Boolean, default: false },
    /** Aviso legal da plataforma (texto interpolado, com {termos}/{privacidade}). Vazio = Termos · Privacidade. */
    platformCheckoutNotice: { type: String, default: '' },
});

/** Apple Pay e Google Pay aparecem em qualquer aparelho; o botão nativo decide a disponibilidade. */
const checkoutPaymentMethodsForDevice = computed(() => {
    return Array.isArray(props.availablePaymentMethods) ? [...props.availablePaymentMethods] : [];
});

function tf(key, fallback = '') {
    const fn = props.t;
    const v = typeof fn === 'function' ? fn(key) : null;
    if (!v || v === key) return fallback;
    return v;
}

const affiliateRefEffective = ref(resolveAffiliateRef());
onMounted(() => {
    const resolved = resolveAffiliateRef();
    if (resolved) {
        affiliateRefEffective.value = resolved;
        persistAffiliateRef(resolved);
    }
});

watch(
    () => props.affiliateRef,
    (value) => {
        const next = String(value || '').trim();
        if (next) {
            affiliateRefEffective.value = next;
            persistAffiliateRef(next);
        }
    }
);

function appendUtmsAndAffiliate(payload) {
    appendUtms(payload);
    const ref = String(affiliateRefEffective.value || resolveAffiliateRef() || '').trim();
    if (ref) {
        affiliateRefEffective.value = ref;
        persistAffiliateRef(ref);
        payload.affiliate_ref = ref;
    }
    Object.assign(payload, getMetaCookiePayload());
    try {
        const msid = getMetricsSessionKey();
        if (msid) payload.metrics_session_key = msid;
    } catch (_) {
        // tracking interno opcional
    }
    return payload;
}

const emit = defineEmits(['coupon-applied', 'coupon-cleared', 'update:orderBumpIds', 'purchase-confirmed', 'update:shippingAmount']);

const shippingQuoteLoading = ref(false);
const shippingQuoteError = ref('');
const shippingAmountLocal = ref(0);
const shippingDeliveryHint = ref('');

async function fetchShippingQuote() {
    if (!props.requiresShipping) return;
    const cep = (form.address_zipcode || form.shipping_cep || '').replace(/\D/g, '');
    if (cep.length < 8) return;
    shippingQuoteLoading.value = true;
    shippingQuoteError.value = '';
    try {
        const { data } = await axios.post(
            '/checkout/shipping-quote',
            appendUtmsAndAffiliate({
                product_id: props.productId,
                product_offer_id: props.productOfferId,
                subscription_plan_id: props.subscriptionPlanId,
                cep,
                order_bump_ids: props.orderBumpIds,
                coupon_code: form.coupon_code || '',
            }),
            { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': getCsrfToken() } }
        );
        shippingAmountLocal.value = Number(data.shipping_amount) || 0;
        const min = data.delivery_days_min;
        const max = data.delivery_days_max;
        shippingDeliveryHint.value =
            min != null ? `Entrega estimada: ${min}${max != null && max !== min ? `–${max}` : ''} dias úteis` : '';
        emit('update:shippingAmount', shippingAmountLocal.value);
    } catch (e) {
        shippingQuoteError.value = e?.response?.data?.message || 'Não foi possível calcular o frete.';
        shippingAmountLocal.value = 0;
        emit('update:shippingAmount', 0);
    } finally {
        shippingQuoteLoading.value = false;
    }
}

function isCardPaymentApprovedStatus(status) {
    return ['approved', 'paid', 'settled', 'completed'].includes(String(status || '').toLowerCase());
}

function emitPurchaseConfirmed(orderId, triggerType = 'approved') {
    const oid = orderId !== null && orderId !== undefined ? String(orderId) : '';
    if (!oid) return;
    emit('purchase-confirmed', {
        orderId: oid,
        value: Math.max(0, Number(props.checkoutTotalBrl) || 0),
        currency: 'BRL',
        triggerType,
    });
}

const checkoutConversionPixelsRef = inject('checkoutConversionPixelsRef', null);

function buildThankYouUrl(orderId, extra = {}) {
    const params = new URLSearchParams();
    params.set('order_id', String(orderId));
    Object.entries(extra || {}).forEach(([key, value]) => {
        if (value !== undefined && value !== null && String(value) !== '') {
            params.set(key, String(value));
        }
    });
    const token = String(props.checkoutSessionToken || '').trim();
    if (token) {
        params.set('checkout_session_token', token);
    }
    return `/checkout/obrigado?${params.toString()}`;
}

async function completeApprovedPurchase(orderId, redirectUrl, triggerType = 'approved') {
    const url = redirectUrl;
    if (!url) return;

    cardApproved.value = true;
    cardApprovedRedirectUrl.value = url;

    const api = checkoutConversionPixelsRef?.value ?? null;
    const customer = currentMetaCustomer();
    const purchaseValue = Math.max(0, Number(props.checkoutTotalBrl) || 0);
    await trackCheckoutAddPaymentInfo({
        orderId,
        checkoutSessionToken: props.checkoutSessionToken || '',
        value: purchaseValue,
        currency: 'BRL',
        contentKey: props.contentKey || '',
        contents: currentMetaContents(),
        contentName: props.contentName || '',
        customer,
        pixels: props.conversionPixels || {},
    });
    await trackCheckoutPurchase({
        orderId,
        checkoutSessionToken: props.checkoutSessionToken || '',
        value: purchaseValue,
        currency: 'BRL',
        contentKey: props.contentKey || '',
        contents: currentMetaContents(),
        contentName: props.contentName || '',
        customer,
        triggerType,
        pixels: props.conversionPixels || {},
        conversionPixelsApi: api,
        settleDelayMs: 350,
    });

    emitPurchaseConfirmed(orderId, triggerType);
    navigateAfterCheckout(url);
}

function sleepMs(ms) {
    return new Promise((resolve) => setTimeout(resolve, ms));
}

const CARD_STATUS_PENDING = ['pending', 'in_process', 'in_mediation', 'authorized', 'processing', 'requires_action'];

async function pollCardOrderUntilSettled(statusToken, orderId) {
    const started = Date.now();
    while (Date.now() - started < 90000) {
        try {
            const res = await axios.get('/checkout/order-status', {
                params: { token: statusToken },
                headers: { Accept: 'application/json' },
                withCredentials: true,
            });
            const data = res?.data || {};
            if (data.status === 'completed' && data.redirect_url) {
                await completeApprovedPurchase(data.order_id || orderId, data.redirect_url, 'approved');
                return 'completed';
            }
            if (['rejected', 'cancelled', 'failed'].includes(String(data.status || ''))) {
                return 'rejected';
            }
        } catch (_) {
            /* segue tentando */
        }
        await sleepMs(2000);
    }
    return 'timeout';
}

async function settleCardPaymentByPolling(data) {
    const token = data?.status_token;
    if (!token) return 'timeout';
    const outcome = await pollCardOrderUntilSettled(token, data.order_id);
    if (outcome === 'rejected') {
        cardRefusedMessage.value = 'Pagamento recusado. Verifique os dados do cartão e tente novamente.';
        showCardRefusedModal.value = true;
    } else if (outcome !== 'completed') {
        cardRefusedMessage.value = 'Pagamento em processamento. Você receberá a confirmação por e-mail.';
        showCardRefusedModal.value = true;
    }
    return outcome;
}

const customerFields = computed(() => props.config?.customer_fields ?? { name: true, cpf: true, phone: true, coupon: false });
const showName = computed(() => customerFields.value.name !== false);
const pixUsesStripe = computed(() => {
    const methods = Array.isArray(props.availablePaymentMethods) ? props.availablePaymentMethods : [];
    return methods.some((method) => method?.id === 'pix' && method?.gateway_slug === 'stripe');
});
const showCpf = computed(() => {
    if (form.payment_method === 'open_finance' || pixUsesStripe.value || isLinaOpenxPixAuto.value) {
        return true;
    }
    if (currentMethodGatewaySlug.value === 'pagbank' && ['pix', 'card', 'boleto'].includes(form.payment_method)) {
        return props.displayCurrency === 'BRL';
    }
    return customerFields.value.cpf === true && props.displayCurrency === 'BRL';
});
const showPhone = computed(() => customerFields.value.phone === true || currentMethodGatewaySlug.value === 'pagbank');
const showCouponByConfig = computed(() => customerFields.value.coupon === true);
const showCouponField = computed(() => showCouponByConfig.value || Boolean(props.prefillCoupon));
const orderBumpColor = computed(() => props.config?.appearance?.order_bump_color || '#F59E0B');
const { branding, appName } = usePlatformBranding();
const platformLogoUrl = computed(() =>
    String(branding.value?.app_logo || branding.value?.app_logo_icon || '').trim()
);

/** Gateway do cartão / wallets (primeiro método cartão ou Apple/Google Pay na lista visível no dispositivo). */
const cardGatewaySlug = computed(() => {
    const methods = checkoutPaymentMethodsForDevice.value;
    const m = methods.find((x) => ['card', 'apple_pay', 'google_pay'].includes(x.id));
    return (m?.gateway_slug || '').toLowerCase();
});
/** Slug do gateway do método atualmente selecionado (fluxo CajuPay draft = referência). */
const currentMethodGatewaySlug = computed(() => {
    const methods = checkoutPaymentMethodsForDevice.value;
    const m = methods.find((x) => x.id === form.payment_method);
    return (m?.gateway_slug || '').toLowerCase();
});
const isCajuPaySdkFlow = computed(() => ['card', 'apple_pay', 'google_pay'].includes(form.payment_method)
    && currentMethodGatewaySlug.value === 'cajupay');
const isCajuPayWalletSdk = computed(() => isCajuPaySdkFlow.value
    && (form.payment_method === 'apple_pay' || form.payment_method === 'google_pay'));
const isCardMethodSelected = computed(() => form.payment_method === 'card');
const isCardGatewayStripe = computed(() => isCardMethodSelected.value && currentMethodGatewaySlug.value === 'stripe');
const isCardGatewayEfi = computed(() => isCardMethodSelected.value && currentMethodGatewaySlug.value === 'efi');
const isCardGatewayMercadopago = computed(() => isCardMethodSelected.value && currentMethodGatewaySlug.value === 'mercadopago');
const isCardGatewayAsaas = computed(() => isCardMethodSelected.value && currentMethodGatewaySlug.value === 'asaas');
const isCardGatewayPagarme = computed(() => isCardMethodSelected.value && currentMethodGatewaySlug.value === 'pagarme');
const isCardGatewayPagbank = computed(() => isCardMethodSelected.value && currentMethodGatewaySlug.value === 'pagbank');
const isCardGatewayCielo = computed(() => isCardMethodSelected.value && currentMethodGatewaySlug.value === 'cielo');
const isCardGatewayCajupay = computed(() => isCardMethodSelected.value && currentMethodGatewaySlug.value === 'cajupay');
const isCardPaymentFamily = computed(() => ['card', 'apple_pay', 'google_pay'].includes(form.payment_method));
const isPaypalMethodSelected = computed(() => form.payment_method === 'paypal');
const isLinaOpenxPixAuto = computed(() => form.payment_method === 'pix_auto' && currentMethodGatewaySlug.value === 'linaopenx');
const linaPixAutoParticipants = computed(() => {
    const list = props.linaopenxPixAuto?.participants;
    return Array.isArray(list) ? list : [];
});
const linaOrganisationId = ref('');
const linaAuthorisationServerId = ref('');
const linaBankKey = ref('');
function applyLinaBankKey(key) {
    const [orgId, asId] = String(key || '').split('|');
    linaOrganisationId.value = orgId || '';
    linaAuthorisationServerId.value = asId || '';
}
watch(linaPixAutoParticipants, (list) => {
    if (!Array.isArray(list) || list.length !== 1) return;
    linaBankKey.value = `${list[0].organisation_id}|${list[0].authorisation_server_id}`;
    applyLinaBankKey(linaBankKey.value);
}, { immediate: true });
watch(linaBankKey, (key) => applyLinaBankKey(key));
const paypalButtonsReady = computed(() => {
    if (!isPaypalMethodSelected.value) return false;
    if (!(props.paypalClientId || '').trim()) return false;
    const email = (form.email || '').trim();
    if (!email.includes('@')) return false;
    if (showName.value && !(form.name || '').trim()) return false;
    if (showCpf.value && (form.cpf || '').replace(/\D/g, '').length < 11) return false;
    if (showPhone.value && !isCheckoutPhoneComplete()) return false;
    if (props.requiresShipping) {
        const cep = (form.address_zipcode || '').replace(/\D/g, '');
        if (cep.length < 8) return false;
        if (!(form.address_street || '').trim() || !(form.address_number || '').trim()) return false;
        if (!(form.address_city || '').trim() || (form.address_state || '').trim().length !== 2) return false;
    }
    return true;
});
const isCajupayCardOnly = computed(() => isCajuPaySdkFlow.value && form.payment_method === 'card');
const isCajupayCheckoutUi = computed(() => isCajuPaySdkFlow.value);
/** Apple/Google Pay CajuPay: o SDK exibe o botão de pagar; escondemos o submit principal do formulário. */
const hidePrimarySubmitForCajupayWallet = computed(() => isCajuPayWalletSdk.value);
const isStripeWallet = computed(() =>
    (form.payment_method === 'apple_pay' || form.payment_method === 'google_pay')
    && currentMethodGatewaySlug.value === 'stripe'
);
const hidePrimarySubmitForStripeWallet = computed(() => isStripeWallet.value);
const hidePrimarySubmitForPaypal = computed(() => isPaypalMethodSelected.value);

const primarySubmitButtonLabel = computed(() => {
    const pm = form.payment_method;
    if (pm === 'pix') return tf('checkout.gerar_pix', 'Gerar PIX');
    if (pm === 'pix_auto' && isLinaOpenxPixAuto.value) return tf('checkout.pagar_pix_auto_banco', 'Autorizar no banco');
    if (pm === 'pix_auto') return tf('checkout.gerar_pix_auto', 'Gerar PIX (renovação automática)');
    if (pm === 'open_finance') return tf('checkout.pagar_open_finance', 'Pix Automático');
    if (pm === 'boleto') return tf('checkout.gerar_boleto', 'Gerar boleto');
    if (pm === 'apple_pay' || pm === 'google_pay') return 'Continuar';
    if (pm === 'card') {
        if (isCardGatewayAsaas.value && asaasCardStep.value === 1) return 'Continuar';
        return tf('checkout.pagar_cartao', 'Pagar com cartão');
    }
    return tf('checkout.submit_button', 'Concluir compra');
});
const cardPagarmePublicKey = computed(() => {
    const k = props.cardGatewayKeys?.pagarme;
    return (k && typeof k.public_key === 'string' ? k.public_key : '').trim();
});
const cardPagbankPublicKey = computed(() => {
    const k = props.cardGatewayKeys?.pagbank;
    return (k && typeof k.public_key === 'string' ? k.public_key : '').trim();
});
/** Base da API v5 para POST /tokens (alinhada a config/services.pagarme.base_url no backend). */
const cardPagarmeApiBaseUrl = computed(() => {
    const k = props.cardGatewayKeys?.pagarme;
    const u = k && typeof k.api_base_url === 'string' ? k.api_base_url.trim() : '';
    return u !== '' ? u.replace(/\/$/, '') : 'https://api.pagar.me/core/v5';
});
/** Endereço de entrega (produto físico) — exibido antes da forma de pagamento. */
const showDeliveryAddressBlock = computed(() => props.requiresShipping);

/** Cobrança/boleto/Pagar.me — após escolher o método (não duplica o bloco de entrega). */
const showBillingAddressBlock = computed(
    () =>
        !props.requiresShipping &&
        (form.payment_method === 'boleto' || isCardGatewayPagarme.value || isCardGatewayPagbank.value)
);

const pagarmeTokenizeFormId = CHECKOUT_PAGARME_TOKENIZE_FORM_ID;

watch(cardPagarmePublicKey, (next, prev) => {
    if (prev && next !== prev) {
        resetPagarmeTokenizeScriptState();
    }
});

const countryCodes = [
    { code: '55', country: 'BR', label: 'Brasil', flag: '🇧🇷' },
    { code: '1', country: 'US', label: 'EUA', flag: '🇺🇸' },
    { code: '351', country: 'PT', label: 'Portugal', flag: '🇵🇹' },
    { code: '54', country: 'AR', label: 'Argentina', flag: '🇦🇷' },
    { code: '52', country: 'MX', label: 'México', flag: '🇲🇽' },
    { code: '57', country: 'CO', label: 'Colômbia', flag: '🇨🇴' },
    { code: '34', country: 'ES', label: 'Espanha', flag: '🇪🇸' },
    { code: '39', country: 'IT', label: 'Itália', flag: '🇮🇹' },
    { code: '33', country: 'FR', label: 'França', flag: '🇫🇷' },
    { code: '49', country: 'DE', label: 'Alemanha', flag: '🇩🇪' },
    { code: '44', country: 'GB', label: 'Reino Unido', flag: '🇬🇧' },
    { code: '81', country: 'JP', label: 'Japão', flag: '🇯🇵' },
];

function getDefaultCountryCode() {
    const suggested = (props.suggestedCountryCode || '').toUpperCase();
    if (!suggested && typeof navigator !== 'undefined') {
        const lang = String(navigator.language || '').trim();
        const region = lang.split('-')[1]?.toUpperCase?.() || '';
        if (region) {
            const navFound = countryCodes.find((c) => c.country === region);
            if (navFound) return navFound.code;
        }
    } else if (!suggested) {
        return '55';
    }
    const found = countryCodes.find((c) => c.country === suggested);
    return found ? found.code : '55';
}

const form = useForm({
    product_id: props.productId,
    payment_method: '',
    email: '',
    name: '',
    cpf: '',
    phone: '',
    country_code: getDefaultCountryCode(),
    coupon_code: '',
    address_zipcode: '',
    address_street: '',
    address_number: '',
    address_neighborhood: '',
    address_city: '',
    address_state: '',
    shipping_cep: '',
    shipping_street: '',
    shipping_number: '',
    shipping_complement: '',
    shipping_neighborhood: '',
    shipping_city: '',
    shipping_state: '',
});

const turnstileActive = computed(() => {
    const cfg = props.turnstile || {};
    if (!cfg.enabled || !cfg.site_key) return false;
    const mode = cfg.mode || 'pix_boleto';
    if (mode === 'disabled') return false;
    if (mode === 'all_payments') return true;
    return ['pix', 'boleto', 'pix_auto', 'open_finance'].includes(form.payment_method);
});

watch(
    () => checkoutPaymentMethodsForDevice.value,
    (list) => {
        const methods = Array.isArray(list) ? list : [];
        if (methods.length > 0 && (!form.payment_method || !methods.some((m) => m.id === form.payment_method))) {
            form.payment_method = methods[0].id;
        }
    },
    { immediate: true }
);
const phoneDigits = ref('');
const phoneCountryOpen = ref(false);

const showEmailDropdown = ref(false);
const emailDropdownCloseTimer = ref(null);
const filteredEmailSuggestions = computed(() => {
    const email = (form.email || '').trim();
    const atIdx = email.indexOf('@');
    if (atIdx >= 0 && email.slice(atIdx + 1).length > 0) return [];
    return EMAIL_PROVIDERS;
});
const shouldShowEmailDropdown = computed(() => {
    const email = (form.email || '').trim();
    if (!showEmailDropdown.value || email.length === 0) return false;
    const atIdx = email.indexOf('@');
    const hasCharAfterAt = atIdx >= 0 && email.slice(atIdx + 1).length > 0;
    return !hasCharAfterAt;
});
function openEmailDropdown() {
    if (emailDropdownCloseTimer.value) {
        clearTimeout(emailDropdownCloseTimer.value);
        emailDropdownCloseTimer.value = null;
    }
    const email = (form.email || '').trim();
    const atIdx = email.indexOf('@');
    if (atIdx >= 0 && email.slice(atIdx + 1).length > 0) {
        showEmailDropdown.value = false;
        return;
    }
    showEmailDropdown.value = true;
}
function scheduleCloseEmailDropdown() {
    emailDropdownCloseTimer.value = setTimeout(() => {
        showEmailDropdown.value = false;
        emailDropdownCloseTimer.value = null;
    }, 200);
}
function selectEmailSuggestion(provider) {
    const current = form.email || '';
    const beforeAt = current.includes('@') ? current.split('@')[0] : current;
    form.email = beforeAt + provider;
    showEmailDropdown.value = false;
}

const cpfDisplay = ref('');
function formatCpf(value) {
    const digits = (value || '').replace(/\D/g, '').slice(0, 11);
    if (digits.length <= 3) return digits;
    if (digits.length <= 6) return `${digits.slice(0, 3)}.${digits.slice(3)}`;
    return `${digits.slice(0, 3)}.${digits.slice(3, 6)}.${digits.slice(6, 9)}-${digits.slice(9)}`;
}
function onCpfInput(e) {
    const digits = (e.target.value || '').replace(/\D/g, '').slice(0, 11);
    cpfDisplay.value = formatCpf(digits);
    form.cpf = digits;
}

const phoneDisplay = ref('');
function formatPhone(value, countryCode) {
    const d = (value || '').replace(/\D/g, '').slice(0, 15);
    if (countryCode === '55') {
        if (d.length === 0) return '';
        if (d.length <= 2) return `(${d}${d.length < 2 ? '' : ') '}`;
        return `(${d.slice(0, 2)}) ${d.slice(2, 7)}${d.length > 7 ? '-' : ''}${d.slice(7, 11)}`;
    }
    return d.replace(/(\d{2})(?=\d)/g, '$1 ').trim();
}
function onPhoneInput(e) {
    const digits = (e.target.value || '').replace(/\D/g, '').slice(0, 15);
    phoneDigits.value = digits;
    phoneDisplay.value = formatPhone(digits, form.country_code);
}
watch(
    () => form.country_code,
    () => {
        phoneDisplay.value = formatPhone(phoneDigits.value, form.country_code);
    }
);
watch(
    () => props.prefillCoupon,
    (code) => {
        if (code) form.coupon_code = code;
    },
    { immediate: true }
);

// Persistência dos dados no localStorage e modo resumo (pronto para pagar / editar dados)
const showEditForm = ref(true);
let saveDraftTimeout = null;

function loadDraft() {
    try {
        const raw = typeof localStorage !== 'undefined' ? localStorage.getItem(STORAGE_KEY) : null;
        if (!raw) return;
        const draft = JSON.parse(raw);
        if (!draft || typeof draft !== 'object') return;
        if (draft.email) form.email = draft.email;
        if (draft.name != null) form.name = draft.name;
        if (draft.cpf != null) {
            form.cpf = String(draft.cpf).replace(/\D/g, '').slice(0, 11);
            cpfDisplay.value = formatCpf(form.cpf);
        }
        if (draft.phone_digits != null) {
            phoneDigits.value = String(draft.phone_digits).replace(/\D/g, '').slice(0, 15);
            phoneDisplay.value = formatPhone(phoneDigits.value, draft.country_code || form.country_code);
        }
        if (draft.country_code) form.country_code = draft.country_code;
        if (draft.email && draft.email.trim() !== '') showEditForm.value = false;
    } catch (_) {}
}

function saveDraft() {
    if (saveDraftTimeout) clearTimeout(saveDraftTimeout);
    saveDraftTimeout = setTimeout(() => {
        try {
            const email = (form.email || '').trim();
            if (!email) return;
            const draft = {
                email,
                name: (form.name || '').trim(),
                cpf: (form.cpf || '').replace(/\D/g, ''),
                phone_digits: phoneDigits.value || '',
                country_code: form.country_code || '55',
            };
            if (typeof localStorage !== 'undefined') localStorage.setItem(STORAGE_KEY, JSON.stringify(draft));
        } catch (_) {}
    }, 400);
}

onMounted(() => {
    loadDraft();
    try {
        const merged = mergeStoredUtms();
        if (Object.keys(merged).length > 0 && typeof sessionStorage !== 'undefined') {
            sessionStorage.setItem(utmStorageKey(), JSON.stringify(merged));
        }
    } catch (_) {}
    // Não forçar showEditForm = true aqui: o watch em form.payment_method já abre o form quando o usuário escolhe PIX/Boleto.
    // Se forçássemos aqui, ao carregar com draft salvo + primeiro método = boleto/pix, os dados "fixos" e o botão Editar dados nunca apareceriam.
});

watch(
    () => [form.email, form.name, form.cpf, form.country_code, phoneDigits.value],
    () => saveDraft(),
    { deep: true }
);

let trackTimeout = null;
let contactSyncTimeout = null;
const trackStepSent = ref({ form_started: false, form_filled: false });

function currentCheckoutPhone() {
    return showPhone.value ? `${form.country_code || ''}${phoneDigits.value || ''}` : '';
}

function isCheckoutPhoneComplete() {
    return Boolean(normalizeMetaPhone(currentCheckoutPhone()));
}

function currentMetaCustomer() {
    const phone = currentCheckoutPhone();
    return {
        email: form.email || '',
        phone,
        tenantId: props.tenantId,
        ...splitCustomerName(form.name),
    };
}

function currentMetaContents() {
    const selected = new Set((props.orderBumpIds || []).map((id) => String(id)));
    const bumps = (props.orderBumps || []).filter((bump) => selected.has(String(bump.id)));
    const bumpTotal = bumps.reduce((sum, bump) => sum + (Number(bump.amount_brl) || 0), 0);
    const total = Math.max(0, Number(props.checkoutTotalBrl) || 0);
    const mainPrice = Math.max(0, Math.round((total - bumpTotal) * 100) / 100);
    const rows = [];
    const key = String(props.contentKey || '').trim();
    if (key) {
        rows.push({ id: key, quantity: 1, item_price: mainPrice });
    }
    bumps.forEach((bump) => {
        const id = String(bump.content_id || '').trim();
        if (!id) return;
        rows.push({
            id,
            quantity: 1,
            item_price: Math.max(0, Number(bump.amount_brl) || 0),
        });
    });
    return rows;
}

function buildTrackContactPayload(email, name) {
    const cpf = (form.cpf || '').replace(/\D/g, '');
    const phone = (showPhone.value ? `${form.country_code || ''}${phoneDigits.value || ''}` : '').trim();
    return {
        session_token: props.checkoutSessionToken,
        email: email || undefined,
        name: name || undefined,
        cpf: cpf.length >= 11 ? cpf : undefined,
        phone: phone !== '' ? phone : undefined,
    };
}

async function postTrackApi(step, email, name) {
    await axios.post('/api/checkout/track', {
        ...buildTrackContactPayload(email, name),
        step,
    });
}

function callTrackApi(step, email, name) {
    if (props.checkoutBuilderPreview) return;
    if (!props.checkoutSessionToken) return;
    if (trackStepSent.value[step]) return;
    trackStepSent.value[step] = true;
    if (trackTimeout) clearTimeout(trackTimeout);
    trackTimeout = setTimeout(async () => {
        try {
            await postTrackApi(step, email, name);
        } catch (_) {
            trackStepSent.value[step] = false;
        }
        trackTimeout = null;
    }, 500);
}

function syncContactFields(email, name) {
    if (props.checkoutBuilderPreview) return;
    if (!props.checkoutSessionToken) return;
    if (!trackStepSent.value.form_started && !trackStepSent.value.form_filled) return;
    if (contactSyncTimeout) clearTimeout(contactSyncTimeout);
    contactSyncTimeout = setTimeout(async () => {
        try {
            await postTrackApi('form_filled', email, name);
        } catch (_) {}
        contactSyncTimeout = null;
    }, 500);
}

watch(
    () => [form.email, form.name, form.cpf, form.country_code, phoneDigits.value],
    () => {
        const email = (form.email || '').trim();
        const name = (form.name || '').trim();
        const hasEmail = email.length > 0 && email.includes('@');
        const hasName = name.length > 0;
        if (hasEmail && !trackStepSent.value.form_started) {
            callTrackApi('form_started', email, name);
        }
        const needsName = (props.config?.customer_fields?.name ?? true) !== false;
        if (hasEmail && (!needsName || hasName) && !trackStepSent.value.form_filled) {
            callTrackApi('form_filled', email, name);
        }
        if (hasEmail) {
            applyMetaAdvancedMatching(props.conversionPixels || {}, currentMetaCustomer()).catch(() => {});
        }
        if (hasEmail && (trackStepSent.value.form_started || trackStepSent.value.form_filled)) {
            syncContactFields(email, name);
        }
    },
    { deep: true }
);

// PIX/Boleto: abrir formulário para preencher endereço/nome/CPF. PIX automático: se dados já preenchidos, manter resumo (não mostrar inputs). Cartão/outros: colapsar para resumo se dados já preenchidos.
watch(
    () => form.payment_method,
    (method) => {
        if (method === 'pix_auto') {
            const emailOk = (form.email || '').trim().length > 0 && (form.email || '').includes('@');
            const nameOk = (form.name || '').trim().length > 0;
            const cpfOk = !showCpf.value || ((form.cpf || '').replace(/\D/g, '').length >= 11);
            if (emailOk && nameOk && cpfOk) {
                showEditForm.value = false;
            } else {
                showEditForm.value = true;
            }
        } else if (method === 'pix' || method === 'boleto' || method === 'open_finance' || method === 'paypal') {
            showEditForm.value = true;
        } else if (method === 'card' || method === 'apple_pay' || method === 'google_pay') {
            if ((form.email || '').trim().length > 0 && (form.email || '').includes('@')) {
                showEditForm.value = false;
            } else {
                showEditForm.value = true;
            }
        } else if ((form.email || '').trim().length > 0 && (form.email || '').includes('@')) {
            showEditForm.value = false;
        }
    }
);
watch(
    () => Object.keys(form.errors || {}).length,
    (count) => {
        if (count > 0 && (form.payment_method === 'pix' || form.payment_method === 'pix_auto' || form.payment_method === 'boleto'
            || form.payment_method === 'open_finance' || form.payment_method === 'paypal'
            || isCardGatewayPagarme.value || isCardGatewayPagbank.value)) {
            showEditForm.value = true;
        }
    }
);

const couponValidationError = ref('');
const couponValidating = ref(false);
let couponValidateTimeout = null;
watch(
    () => (form.coupon_code || '').trim(),
    (code) => {
        couponValidationError.value = '';
        if (couponValidateTimeout) clearTimeout(couponValidateTimeout);
        if (!code) {
            emit('coupon-cleared');
            return;
        }
        couponValidateTimeout = setTimeout(async () => {
            couponValidating.value = true;
            try {
                const body = {
                    product_id: props.productId,
                    coupon_code: code,
                };
                if (props.productOfferId) body.product_offer_id = props.productOfferId;
                if (props.subscriptionPlanId) body.subscription_plan_id = props.subscriptionPlanId;
                const { data } = await axios.post('/checkout/validate-coupon', body);
                if (data.valid) {
                    emit('coupon-applied', {
                        discount_amount: data.discount_amount,
                        final_price: data.final_price,
                    });
                } else {
                    couponValidationError.value = data.message || 'Cupom inválido.';
                    emit('coupon-cleared');
                }
            } catch (err) {
                const msg = err.response?.data?.message ?? err.response?.data?.errors?.coupon_code?.[0] ?? 'Não foi possível validar o cupom.';
                couponValidationError.value = msg;
                emit('coupon-cleared');
            } finally {
                couponValidating.value = false;
            }
        }, 400);
    }
);
const flagImgUrl = (code) => `https://flagcdn.com/24x18/${(code || 'br').toLowerCase()}.png`;
const currentCountry = computed(() => countryCodes.find((c) => c.code === form.country_code)?.country ?? 'BR');
const currentCountryOption = computed(() => countryCodes.find((c) => c.code === form.country_code) || countryCodes[0]);

function selectPhoneCountry(c) {
    form.country_code = c.code;
    phoneCountryOpen.value = false;
}

const addressCepLoading = ref(false);
const boletoAddressFetched = computed(() => !!(form.address_street || '').trim());
const addressCepError = ref('');
const boletoManualAddress = ref(false);
function onAddressCepInput(e) {
    const digits = (e.target.value || '').replace(/\D/g, '').slice(0, 8);
    form.address_zipcode = digits.length > 5 ? `${digits.slice(0, 5)}-${digits.slice(5)}` : digits;
}
async function fetchAddressByCep() {
    const cep = (form.address_zipcode || '').replace(/\D/g, '').slice(0, 8);
    if (cep.length < 8) return;
    addressCepLoading.value = true;
    addressCepError.value = '';
    try {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 8000);
        const res = await fetch(`https://viacep.com.br/ws/${cep}/json/`, { signal: controller.signal });
        clearTimeout(timeout);

        if (!res.ok) {
            addressCepError.value = 'Não foi possível buscar o CEP. Verifique o número e tente novamente.';
            boletoManualAddress.value = true;
            return;
        }

        const data = await res.json().catch(() => null);
        if (!data || data.erro) {
            addressCepError.value = 'CEP não encontrado. Verifique e tente novamente.';
            boletoManualAddress.value = true;
            return;
        }

        if (data.logradouro) form.address_street = data.logradouro;
        if (props.requiresShipping) {
            form.shipping_street = data.logradouro;
            form.shipping_neighborhood = data.bairro || form.shipping_neighborhood;
            form.shipping_city = data.localidade || form.shipping_city;
            form.shipping_state = data.uf || form.shipping_state;
            await fetchShippingQuote();
        }
        if (data.bairro) form.address_neighborhood = data.bairro;
        if (data.localidade) form.address_city = data.localidade;
        if (data.uf) form.address_state = data.uf;
    } catch (_) {
        addressCepError.value = 'Não foi possível buscar o CEP agora. Tente novamente.';
        boletoManualAddress.value = true;
    } finally {
        addressCepLoading.value = false;
    }
}

const inputClass =
    'block w-full rounded-xl border-2 border-gray-100 bg-gray-50/80 px-4 py-3.5 pl-12 text-base font-medium text-gray-900 placeholder-gray-400 transition focus:border-gray-200 focus:bg-white focus:outline-none focus:ring-2 focus:ring-offset-0';
const inputClassWithIcon = inputClass;

// Desktop: nome e email só → email full. Telefone ativo → email | telefone. CPF ativo (sem telefone) → email | cpf. Telefone e CPF ativos → email full, depois telefone | cpf.
const emailColSpan = computed(() => {
    if (showPhone.value && showCpf.value) return 'sm:col-span-2';
    if (showPhone.value || showCpf.value) return 'sm:col-span-1';
    return 'sm:col-span-2';
});

const phoneInputClass =
    'w-full min-w-0 rounded-xl border-0 bg-transparent py-3.5 pr-4 pl-2 text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0';
const phoneWrapperClass =
    'flex items-stretch overflow-hidden rounded-xl border-2 border-gray-100 bg-gray-50/80 transition focus-within:border-gray-200 focus-within:bg-white focus-within:ring-2 focus-within:ring-offset-0';
const phoneSelectClass =
    'absolute left-0 top-0 h-full w-12 cursor-pointer border-0 bg-transparent py-0 pl-0 opacity-0 focus:outline-none focus:ring-0';
const phoneFlagWrapClass = 'relative flex h-10 w-12 shrink-0 items-center justify-center self-center';

// Bandeiras de cartão: prefixos BIN para detecção (ordem: prefixos mais longos primeiro)
const CARD_BRANDS = [
    { name: 'Elo', slug: 'elo', prefixes: ['636368', '636297', '636269', '438935', '504175', '451416', '627780', '5067', '4576', '4011', '506', '509', '636', '6500', '6504', '6505', '6507', '6509', '6516', '6550'] },
    { name: 'Hipercard', slug: 'hipercard', prefixes: ['606282', '3841', '60', '38'] },
    { name: 'Hiper', slug: 'hiper', prefixes: ['637095', '637599', '637609', '637612', '637600', '637568', '637'] },
    { name: 'American Express', slug: 'amex', prefixes: ['34', '37'] },
    { name: 'Diners Club', slug: 'diners', prefixes: ['300', '301', '302', '303', '304', '305', '36', '39'] },
    { name: 'Discover', slug: 'discover', prefixes: ['6011', '644', '645', '646', '647', '648', '649', '65'] },
    { name: 'JCB', slug: 'jcb', prefixes: ['3528', '3529', '3530', '3531', '3532', '3533', '3534', '3535', '3536', '3537', '3538', '3539', '3540', '3541', '3542', '3543', '3544', '3545', '3546', '3547', '3548', '3549', '3550', '3551', '3552', '3553', '3554', '3555', '3556', '3557', '3558', '3559', '3560', '3561', '3562', '3563', '3564', '3565', '3566', '3567', '3568', '3569', '3570', '3571', '3572', '3573', '3574', '3575', '3576', '3577', '3578', '3579', '3580', '3581', '3582', '3583', '3584', '3585', '3586', '3587', '3588', '3589'] },
    { name: 'Aura', slug: 'aura', prefixes: ['50'] },
    { name: 'MasterCard', slug: 'mastercard', prefixes: ['2221', '2222', '2223', '2224', '2225', '2226', '2227', '2228', '2229', '223', '224', '225', '226', '227', '228', '229', '23', '24', '25', '26', '27', '2720', '51', '52', '53', '54', '55'] },
    { name: 'Visa', slug: 'visa', prefixes: ['4'] },
];

function getCardBrandFromNumber(digits) {
    if (!digits || digits.length < 2) return null;
    const normalized = String(digits).replace(/\D/g, '');
    for (const brand of CARD_BRANDS) {
        for (const prefix of brand.prefixes) {
            if (normalized.startsWith(prefix)) return brand;
        }
    }
    return null;
}

/** PAN completo para token Pagar.me (13–19 dígitos; Amex 15). */
function pagarmePanLengthComplete(digits) {
    const d = String(digits || '');
    if (d.length < 13) return false;
    if ((d.startsWith('34') || d.startsWith('37')) && d.length === 15) return true;
    if (d.length === 16) return true;
    if (d.length === 19) return true;

    return false;
}

/** Pagar.me: titular sem números nem símbolos (só letras e espaços). */
function sanitizePagarmeHolderName(raw) {
    const s = String(raw || '')
        .normalize('NFD')
        .replace(/\p{M}/gu, '')
        .replace(/[^a-zA-Z\s]/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

    return s.length >= 2 ? s : 'Cliente';
}

function formatCheckoutCardError(err) {
    const d = err?.response?.data;
    if (d && typeof d === 'object') {
        if (typeof d.message === 'string' && d.message.trim() !== '') {
            return d.message;
        }
        if (d.errors && typeof d.errors === 'object') {
            for (const key of Object.keys(d.errors)) {
                const arr = d.errors[key];
                if (Array.isArray(arr) && arr[0]) {
                    return String(arr[0]);
                }
            }
        }
    }
    if (err?.message && typeof err.message === 'string') {
        return err.message;
    }
    return 'Não foi possível processar o cartão. Tente novamente.';
}

// Dados de cartão: apenas refs locais, NUNCA em draft/localStorage
const cardHolderName = ref('');
const cardNumberDisplay = ref('');
const cardNumberDigits = ref('');
const cardExpMonth = ref('');
const cardExpYear = ref('');
const cardCvv = ref('');
const cardFormError = ref('');
const cardTokenizing = ref(false);
const cardApproved = ref(false);
const cardApprovedRedirectUrl = ref('');
const showCardRefusedModal = ref(false);
const cardRefusedMessage = ref('');
const cardNumberInput = ref(null);
const cardExpMonthInput = ref(null);
const cardExpYearInput = ref(null);
const cardCvvInput = ref(null);
const showFullCardNumber = ref(true);
const selectedInstallments = ref(1);
const cieloExpirationDate = computed(() => {
    const month = String(cardExpMonth.value || '').replace(/\D/g, '').padStart(2, '0').slice(0, 2);
    let year = String(cardExpYear.value || '').replace(/\D/g, '');
    if (year.length === 2) {
        year = `20${year}`;
    }
    if (month.length !== 2 || year.length !== 4) {
        return '';
    }
    return `${month}/${year}`;
});
const MIN_PARCELA_BRL = 5;
const effectiveCardMaxInstallments = computed(() => {
    if (!props.cardInstallmentsEnabled) return 1;
    const hardCap = isCardGatewayMercadopago.value ? 18 : 12;
    const configured = Math.min(hardCap, Math.max(1, Number(props.cardMaxInstallments) || 1));
    const total = Number(props.checkoutTotalBrl) || 0;
    if (total < MIN_PARCELA_BRL) return 1;
    return Math.min(configured, Math.max(1, Math.floor(total / MIN_PARCELA_BRL)));
});
const showInstallmentsSelect = computed(() => (
    form.payment_method === 'card'
    && props.cardInstallmentsEnabled
    && effectiveCardMaxInstallments.value > 1
    && !isCardGatewayStripe.value
    && !isCardGatewayMercadopago.value
    && !isCardGatewayAsaas.value
    && !isCajuPaySdkFlow.value
));
function currentInstallments() {
    return Math.min(effectiveCardMaxInstallments.value, Math.max(1, selectedInstallments.value));
}
function installmentOptionLabel(n) {
    if (n <= 1) {
        return tf('checkout.installments_cash', 'À vista');
    }
    const total = Number(props.checkoutTotalBrl) || 0;
    const each = props.formatPrice(props.priceInCurrency(total / n), props.displayCurrency);
    return tf('checkout.installments_times', '{n}x de {amount} sem juros')
        .replace('{n}', String(n))
        .replace('{amount}', each);
}
watch(effectiveCardMaxInstallments, (max) => {
    if (selectedInstallments.value > max) {
        selectedInstallments.value = max;
    }
});
const asaasCardStep = ref(1);
const asaasCardData = ref({});
const asaasAddressData = ref({});

// Stripe Elements (quando gateway cartão é Stripe)
const stripeCardRef = ref(null);
const stripeInstance = ref(null);
const stripeCardElement = ref(null);
const stripeElements = ref(null);
const stripeWalletRef = ref(null);
const stripeWalletButton = ref(null);
const stripeWalletMessage = ref('');
let stripeWalletRequest = null;
let stripeWalletGeneration = 0;

// Mercado Pago Card Payment Brick (cartão)
const mercadopagoBrickContainer = ref(null);
const mercadopagoBrickController = ref(null);
const mercadopagoBrickReady = ref(false);
const mercadopagoBrickError = ref('');

const cardBrandFromNumber = computed(() => getCardBrandFromNumber(cardNumberDigits.value));
const cardBrandImage = computed(() => {
    const brand = cardBrandFromNumber.value;
    return brand ? `/images/gateways/cards/${brand.slug}.svg` : '/images/gateways/card.png';
});

const cardNumberComplete = computed(() => {
    const d = cardNumberDigits.value;
    if (isCardGatewayPagarme.value || isCardGatewayPagbank.value) {
        return pagarmePanLengthComplete(d);
    }

    return d.length === 16;
});
const cardNumberMasked = computed(() => {
    const d = cardNumberDigits.value;
    if (d.length < 4) return '';
    return d.slice(-4);
});

function onCardNumberInput(e) {
    const maxPan = isCardGatewayPagarme.value || isCardGatewayPagbank.value ? 19 : 16;
    const v = (e.target.value || '').replace(/\D/g, '').slice(0, maxPan);
    cardNumberDigits.value = v;
    const parts = [];
    for (let i = 0; i < v.length; i += 4) parts.push(v.slice(i, i + 4));
    cardNumberDisplay.value = parts.join(' ');
    const panComplete = isCardGatewayPagarme.value || isCardGatewayPagbank.value ? pagarmePanLengthComplete(v) : v.length === 16;
    if (panComplete) {
        showFullCardNumber.value = false;
        nextTick(() => {
            if (cardExpMonthInput.value) cardExpMonthInput.value.focus();
        });
    }
}
function reopenCardNumberEdit() {
    showFullCardNumber.value = true;
    nextTick(() => {
        cardNumberInput.value?.focus();
    });
}
function onCardNumberBlur() {
    const d = cardNumberDigits.value;
    if (isCardGatewayPagarme.value || isCardGatewayPagbank.value) {
        if (pagarmePanLengthComplete(d)) showFullCardNumber.value = false;
    } else if (d.length === 16) {
        showFullCardNumber.value = false;
    }
}
function onCardExpInput(e, part) {
    const v = (e.target.value || '').replace(/\D/g, '');
    if (part === 'month') {
        const m = v.slice(0, 2);
        if (m.length === 1 && parseInt(m, 10) > 1) {
            cardExpMonth.value = '0' + m;
        } else {
            cardExpMonth.value = m.slice(0, 2);
        }
        if (cardExpMonth.value.length === 2) {
            nextTick(() => {
                if (cardExpYearInput.value) cardExpYearInput.value.focus();
            });
        }
    } else {
        cardExpYear.value = v.slice(0, 4);
        if (cardExpYear.value.length >= 2) {
            nextTick(() => {
                if (cardCvvInput.value) cardCvvInput.value.focus();
            });
        }
    }
}
function onCardCvvInput(e) {
    const max = isCardGatewayPagarme.value || isCardGatewayPagbank.value ? 4 : 3;
    cardCvv.value = (e.target.value || '').replace(/\D/g, '').slice(0, max);
}

// Limpar erro de cartão ao trocar método ou editar campos
watch(
    () => form.payment_method,
    () => { cardFormError.value = ''; }
);
watch(
    () => [cardHolderName.value, cardNumberDigits.value, cardExpMonth.value, cardExpYear.value, cardCvv.value],
    () => { cardFormError.value = ''; },
    { deep: true }
);

watch(
    () => [form.payment_method, isStripeWallet.value, props.cardStripePublishableKey, props.checkoutTotalBrl],
    async ([, active]) => {
        destroyStripeWallet();
        if (!active) return;
        await nextTick();
        await initStripeWallet();
    },
    { immediate: true }
);

watch(
    () => [form.payment_method, isCardGatewayStripe.value, props.cardStripePublishableKey, props.cardStripeLinkEnabled, props.checkoutLocale],
    async ([method, isStripe]) => {
        destroyStripeCardElement();
        if (method !== 'card' || !isStripe) {
            return;
        }
        await nextTick();
        initStripeCardElement();
    },
    { immediate: true }
);

watch(
    () => [form.payment_method, isCardGatewayMercadopago.value, props.cardMercadopagoPublicKey, props.checkoutTotalBrl, effectiveCardMaxInstallments.value, props.checkoutLocale],
    async ([method, isMP, , totalBrl, maxInst, locale], previous) => {
        if (method !== 'card' || !isMP) {
            destroyMercadopagoBrick();
            return;
        }
        await nextTick();
        const amount = Math.max(0.01, Number(totalBrl) || 0);
        const prevMax = Array.isArray(previous) ? previous[4] : undefined;
        const prevLocale = Array.isArray(previous) ? previous[5] : undefined;
        const localeChanged = Array.isArray(previous) && prevLocale !== locale;
        const ctrl = mercadopagoBrickController.value
            ?? (typeof window !== 'undefined' ? window.cardPaymentBrickController : null);
        // Preferir update() (doc Brick) em vez de remount quando só o valor muda.
        if (!localeChanged && ctrl && typeof ctrl.update === 'function' && mercadopagoBrickReady.value && prevMax === maxInst) {
            try {
                await ctrl.update({ amount });
                return;
            } catch (_) {
                // cai no remount abaixo
            }
        }
        loadMercadopagoBrick().catch((err) => {
            mercadopagoBrickError.value = err?.message || 'Não foi possível carregar o formulário de pagamento. Verifique sua conexão e tente recarregar.';
        });
    },
    { immediate: true }
);

const cajupayMountRef = ref(null);
const cajupaySessionToken = ref('');
/** Base da API para o SDK (proxy same-origin em HTTP local; API direta em HTTPS). */
const cajupaySdkBaseUrl = ref('');
const cajupayPollingToken = ref('');
const cajupayError = ref('');
const cajupayPolling = ref(false);
const cajupaySessionLoading = ref(false);
const cajupayMissingFieldsHint = ref('');
const cajupayMethodsAvailable = ref([]);
/** Após POST /checkout/cajupay/confirm-order com sucesso (wallets podem materializar antes do 1º confirm do SDK). */
const cajupayOrderMaterialized = ref(false);
let cajupayPollTimer = null;
let cajupaySessionDebounce = null;

function stopCajuPayPolling() {
    if (cajupayPollTimer) {
        clearTimeout(cajupayPollTimer);
        cajupayPollTimer = null;
    }
    cajupayPolling.value = false;
}

function resetCajuPaySessionState() {
    cajupaySessionToken.value = '';
    cajupaySdkBaseUrl.value = '';
    cajupayPollingToken.value = '';
    cajupayMethodsAvailable.value = [];
    cajupayOrderMaterialized.value = false;
    cajupayError.value = '';
    stopCajuPayPolling();
}

/** Pré-carrega script do SDK quando o fluxo CajuPay está ativo. */
async function refreshCajupayWalletProbe() {
    if (!isCajupayCheckoutUi.value) {
        return;
    }
    try {
        await loadCajuPaySdk();
    } catch (_) {
        /* opcional */
    }
}

watch(
    () => [form.payment_method, isCajuPaySdkFlow.value],
    () => {
        if (isCajupayCheckoutUi.value) {
            void refreshCajupayWalletProbe();
        }
    },
    { immediate: true }
);

watch(
    () => [form.payment_method, isCajuPaySdkFlow.value],
    () => {
        if (!isCajupayCheckoutUi.value) {
            resetCajuPaySessionState();
        }
    }
);

const cajuPayPayer = computed(() => ({
    name: form.name || '',
    email: form.email || '',
    document: (form.cpf || '').replace(/\D/g, ''),
    phone: showPhone.value ? `${form.country_code || ''}${phoneDigits.value || ''}` : '',
}));

function cajupayPayerKey() {
    const payer = cajuPayPayer.value;

    return [payer.name, payer.email, payer.document, payer.phone].join('|');
}

function buildCajuPaySessionPayload() {
    const payload = {
        product_id: form.product_id,
        payment_method: form.payment_method,
        coupon_code: (form.coupon_code || '').trim() || null,
        email: form.email || '',
        name: form.name || '',
        cpf: (form.cpf || '').replace(/\D/g, '') || '',
        phone: showPhone.value ? `${form.country_code || ''}${phoneDigits.value || ''}` : '',
    };
    if (props.productOfferId) payload.product_offer_id = props.productOfferId;
    if (props.subscriptionPlanId) payload.subscription_plan_id = props.subscriptionPlanId;
    if (props.checkoutSessionToken) payload.checkout_session_token = props.checkoutSessionToken;
    if (props.displayCurrency) payload.display_currency = props.displayCurrency;
    if (props.checkoutLocale) payload.checkout_locale = props.checkoutLocale;
    if (Array.isArray(props.orderBumpIds) && props.orderBumpIds.length > 0) {
        payload.order_bump_ids = props.orderBumpIds
            .map((id) => (typeof id === 'number' ? id : parseInt(id, 10)))
            .filter((n) => !Number.isNaN(n));
    }
    appendUtmsAndAffiliate(payload);
    return payload;
}

function buildPaypalPayload() {
    const payload = {
        product_id: form.product_id,
        payment_method: 'paypal',
        email: form.email,
        name: showName.value ? form.name : '',
        cpf: showCpf.value ? (form.cpf || '').replace(/\D/g, '') : '',
        phone: showPhone.value ? form.country_code + phoneDigits.value : '',
        coupon_code: (form.coupon_code || '').trim() || null,
        website: honeypotWebsite.value,
        turnstile_token: turnstileActive.value ? turnstileToken.value : '',
        checkout_session_token: props.checkoutSessionToken?.trim() || '',
        checkout_locale: props.checkoutLocale || 'pt_BR',
    };
    if (props.productOfferId) payload.product_offer_id = props.productOfferId;
    if (props.subscriptionPlanId) payload.subscription_plan_id = props.subscriptionPlanId;
    if (props.displayCurrency) payload.display_currency = props.displayCurrency;
    if (Array.isArray(props.orderBumpIds) && props.orderBumpIds.length > 0) {
        payload.order_bump_ids = props.orderBumpIds
            .map((id) => (typeof id === 'number' ? id : parseInt(id, 10)))
            .filter((n) => !Number.isNaN(n));
    }
    if (props.requiresShipping) {
        payload.shipping_cep = (form.address_zipcode || '').replace(/\D/g, '').slice(0, 8);
        payload.shipping_street = (form.address_street || '').trim();
        payload.shipping_number = (form.address_number || '').trim();
        payload.shipping_complement = (form.address_complement || '').trim();
        payload.shipping_neighborhood = (form.address_neighborhood || '').trim();
        payload.shipping_city = (form.address_city || '').trim();
        payload.shipping_state = (form.address_state || '').trim().slice(0, 2).toUpperCase();
    }
    appendUtmsAndAffiliate(payload);
    return payload;
}

async function onPaypalApproved(result) {
    const oid = result?.order_id;
    const url = result?.redirect_url;
    if (oid && url) {
        await completeApprovedPurchase(oid, url, 'approved');
        return;
    }
    if (url) {
        navigateAfterCheckout(url);
    }
}

function onPaypalError(message) {
    const msg = typeof message === 'string' && message.trim()
        ? message
        : 'Não foi possível pagar com PayPal. Tente novamente.';
    form.setError('payment_method', msg);
}

function cajupayMissingCustomerLabels() {
    const email = (form.email || '').trim();
    const emailOk = email.length >= 5 && /.+@.+\..+/.test(email);
    const nameOk = !showName.value || (form.name || '').trim().length >= 2;
    const cpfDigits = (form.cpf || '').replace(/\D/g, '');
    const cpfOk = !showCpf.value || (cpfDigits.length === 11 && isValidCpf(cpfDigits));
    const phoneOk = !showPhone.value || isCheckoutPhoneComplete();
    const missing = [];
    if (showName.value && !nameOk) missing.push('nome');
    if (!emailOk) missing.push('e-mail');
    if (showCpf.value && !cpfOk) missing.push('CPF');
    if (showPhone.value && !phoneOk) missing.push('telefone');

    return missing;
}

function cajupayMinimumFieldsReady() {
    const missing = cajupayMissingCustomerLabels();
    if (missing.length === 0) {
        cajupayMissingFieldsHint.value = '';

        return true;
    }
    const list = missing.length === 1
        ? missing[0]
        : `${missing.slice(0, -1).join(', ')} e ${missing[missing.length - 1]}`;
    cajupayMissingFieldsHint.value = `Preencha ${list} acima para carregar o pagamento.`;

    return false;
}

function validateCajuPayCustomerFields() {
    const errors = {};
    const email = (form.email || '').trim();
    if (email.length < 5 || !/.+@.+\..+/.test(email)) {
        errors.email = 'E-mail obrigatório.';
    }
    if (showName.value && (form.name || '').trim().length < 2) {
        errors.name = 'Informe seu nome completo.';
    }
    if (showCpf.value) {
        const cpfDigits = (form.cpf || '').replace(/\D/g, '');
        if (cpfDigits.length !== 11 || !isValidCpf(cpfDigits)) {
            errors.cpf = 'CPF inválido.';
        }
    }
    if (showPhone.value && !isCheckoutPhoneComplete()) {
        errors.phone = 'Telefone inválido.';
    }
    if (Object.keys(errors).length > 0) {
        Object.entries(errors).forEach(([k, v]) => form.setError(k, v));
        showEditForm.value = true;
        return false;
    }
    form.clearErrors('email', 'name', 'cpf', 'phone');
    return true;
}

async function ensureCajuPaySession({ silent = false } = {}) {
    if (!isCajuPaySdkFlow.value) return null;
    if (cajupaySessionToken.value) return cajupaySessionToken.value;
    if (cajupaySessionLoading.value) return null;
    if (!cajupayMinimumFieldsReady()) return null;

    cajupaySessionLoading.value = true;
    if (!silent) cajupayError.value = '';
    const payerKeyAtRequest = cajupayPayerKey();
    try {
        const res = await axios.post('/checkout/cajupay/session', buildCajuPaySessionPayload(), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': getCsrfToken(),
            },
            withCredentials: true,
        });
        const data = res?.data || {};
        if (!data.success || !data.token) {
            cajupayError.value = data?.message || 'Não foi possível iniciar o pagamento na CajuPay.';
            return null;
        }
        if (cajupayPayerKey() !== payerKeyAtRequest) {
            scheduleEnsureCajuPaySession();

            return null;
        }
        cajupaySessionToken.value = data.token;
        cajupaySdkBaseUrl.value = typeof data.sdk_base_url === 'string' ? data.sdk_base_url.trim() : '';
        cajupayPollingToken.value = data.polling_token || '';
        cajupayMethodsAvailable.value = Array.isArray(data.methods_available) ? data.methods_available : [];

        if (cajupayMethodsAvailable.value.length > 0 && data.method_supported === false) {
            const methodLabel = form.payment_method === 'apple_pay' ? 'Apple Pay'
                : form.payment_method === 'google_pay' ? 'Google Pay'
                : form.payment_method === 'card' ? 'Cartão'
                : 'Esse método de pagamento';
            cajupayError.value = `${methodLabel} não está disponível para esta conta CajuPay no momento. Selecione outra forma de pagamento (ex.: Cartão).`;
        }

        return data.token;
    } catch (e) {
        const msg = e?.response?.data?.message || e?.message || 'Falha ao iniciar pagamento.';
        cajupayError.value = msg;
        return null;
    } finally {
        cajupaySessionLoading.value = false;
    }
}

function scheduleEnsureCajuPaySession() {
    if (cajupaySessionDebounce) clearTimeout(cajupaySessionDebounce);
    cajupaySessionDebounce = setTimeout(() => {
        ensureCajuPaySession({ silent: true });
    }, 800);
}

async function pollCajuPayOrderStatus() {
    if (!cajupayPollingToken.value) return;
    try {
        const res = await axios.get('/checkout/order-status', {
            params: { token: cajupayPollingToken.value },
            headers: { Accept: 'application/json' },
            withCredentials: true,
        });
        const data = res?.data || {};
        if (data.status === 'completed' && data.redirect_url) {
            stopCajuPayPolling();
            cardApproved.value = true;
            cardApprovedRedirectUrl.value = data.redirect_url;
            const oid = data.order_id;
            if (oid) {
                await completeApprovedPurchase(oid, data.redirect_url, 'approved');
            }
            return;
        }
        if (['rejected', 'cancelled', 'failed'].includes(data.status)) {
            stopCajuPayPolling();
            cajupayError.value = 'Pagamento recusado. Tente novamente ou use outro método.';
        }
    } catch (_) {
        /* segue tentando */
    }
    cajupayPollTimer = setTimeout(pollCajuPayOrderStatus, 2000);
}

function startCajuPayPolling(token) {
    if (!token) return;
    cajupayPollingToken.value = token;
    cajupayPolling.value = true;
    stopCajuPayPolling();
    cajupayPolling.value = true;
    cajupayPollTimer = setTimeout(pollCajuPayOrderStatus, 2000);
}

watch(() => form.payment_method, () => {
    turnstileToken.value = '';
    turnstileRef.value?.reset?.();
    cajupayError.value = '';
    if (cajupaySessionToken.value) {
        resetCajuPaySessionState();
    }
    if (isCajuPaySdkFlow.value) {
        cajupayMinimumFieldsReady();
        scheduleEnsureCajuPaySession();
    } else {
        cajupayMissingFieldsHint.value = '';
    }
});

watch(
    () => [form.email, form.name, form.cpf, form.country_code, phoneDigits.value],
    () => {
        if (!isCajuPaySdkFlow.value || cajupaySessionToken.value) return;
        cajupayMinimumFieldsReady();
        scheduleEnsureCajuPaySession();
    },
);

watch(
    () => [form.coupon_code, props.orderBumpIds, props.productOfferId, props.subscriptionPlanId],
    () => {
        if (!isCajuPaySdkFlow.value) return;
        if (cajupaySessionToken.value) {
            resetCajuPaySessionState();
        }
        scheduleEnsureCajuPaySession();
    },
    { deep: true },
);

async function postCajuPayConfirmOrder() {
    const pollingToken = cajupayPollingToken.value;
    if (!pollingToken) {
        throw new Error('Sessão de pagamento não iniciada. Aguarde ou recarregue a página.');
    }
    const orderPayload = {
        polling_token: pollingToken,
        email: form.email,
        name: showName.value ? form.name : '',
        cpf: showCpf.value ? (form.cpf || '').replace(/\D/g, '') : '',
        phone: showPhone.value ? form.country_code + phoneDigits.value : '',
        installments: cajupayMountRef.value?.getInstallments?.() ?? 1,
    };
    appendUtmsAndAffiliate(orderPayload);
    const orderRes = await axios.post('/checkout/cajupay/confirm-order', orderPayload, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': getCsrfToken(),
        },
        withCredentials: true,
    });
    const orderData = orderRes?.data || {};
    if (!orderData.success) {
        throw new Error(orderData?.message || 'Não foi possível registrar o pedido.');
    }
    return orderData;
}

async function beforeCajuPayWalletPrime() {
    if (!isCajuPayWalletSdk.value) return;
    if (cajupayOrderMaterialized.value) return;
    if (!validateCajuPayCustomerFields()) {
        throw new Error('Preencha e-mail e os dados obrigatórios acima antes de usar a carteira.');
    }
    try {
        await postCajuPayConfirmOrder();
    } catch (e) {
        const fieldErrors = e?.response?.data?.errors;
        if (fieldErrors && typeof fieldErrors === 'object') {
            Object.entries(fieldErrors).forEach(([k, v]) => form.setError(k, Array.isArray(v) ? v[0] : v));
            showEditForm.value = true;
        }
        throw new Error(e?.response?.data?.message || e?.message || 'Não foi possível registrar o pedido.');
    }
    cajupayOrderMaterialized.value = true;
    startCajuPayPolling(cajupayPollingToken.value);
}

async function submitCajuPaySdkFlow(paymentMethod) {
    cajupayError.value = '';
    cardFormError.value = '';

    if (!validateCajuPayCustomerFields()) {
        cajupayError.value = 'Preencha os dados do cliente acima antes de finalizar o pagamento.';
        return;
    }

    cardTokenizing.value = true;
    try {
        let token = cajupaySessionToken.value;
        let pollingToken = cajupayPollingToken.value;
        if (!token) {
            await ensureCajuPaySession();
            token = cajupaySessionToken.value;
            pollingToken = cajupayPollingToken.value;
            if (!token) {
                throw new Error(cajupayError.value || 'Não foi possível iniciar o pagamento na CajuPay.');
            }
            await nextTick();
            const start = Date.now();
            while (!cajupayMountRef.value?.isReady?.() && Date.now() - start < 8000) {
                await new Promise((r) => { setTimeout(r, 150); });
            }
        }

        if (!cajupayMountRef.value?.isReady?.()) {
            throw new Error('Aguarde o checkout CajuPay terminar de carregar e tente novamente.');
        }

        try {
            await postCajuPayConfirmOrder();
            cajupayOrderMaterialized.value = true;
        } catch (e) {
            const fieldErrors = e?.response?.data?.errors;
            if (fieldErrors && typeof fieldErrors === 'object') {
                Object.entries(fieldErrors).forEach(([k, v]) => form.setError(k, Array.isArray(v) ? v[0] : v));
                showEditForm.value = true;
                throw new Error(e?.response?.data?.message || 'Dados do cliente incompletos.');
            }
            throw e;
        }

        cajupayMountRef.value?.setPayer?.(cajuPayPayer.value);

        await cajupayMountRef.value.confirm();
        if (!cajupayPolling.value) {
            startCajuPayPolling(pollingToken);
        }
    } catch (e) {
        const msg = e?.response?.data?.message || e?.message || 'Falha ao processar pagamento.';
        cajupayError.value = msg;
        cardFormError.value = msg;
        showCardRefusedModal.value = true;
        cardRefusedMessage.value = msg;
    } finally {
        cardTokenizing.value = false;
    }
}

onMounted(() => {
    if (isCajuPaySdkFlow.value) {
        scheduleEnsureCajuPaySession();
    }
});

onBeforeUnmount(() => {
    stopCajuPayPolling();
    if (cajupaySessionDebounce) clearTimeout(cajupaySessionDebounce);
    destroyMercadopagoBrick();
    destroyStripeWallet();
    resetCajuPaySessionState();
});

function closeRefusedModal() {
    showCardRefusedModal.value = false;
    cardRefusedMessage.value = '';
}
function onRefusedTryOtherCard(e) {
    if (e) {
        e.preventDefault();
        e.stopPropagation();
    }
    showCardRefusedModal.value = false;
    cardRefusedMessage.value = '';
    cardFormError.value = '';
    showFullCardNumber.value = true;
}
function onRefusedOtherPaymentMethod(e) {
    if (e) {
        e.preventDefault();
        e.stopPropagation();
    }
    showCardRefusedModal.value = false;
    cardRefusedMessage.value = '';
    const other = checkoutPaymentMethodsForDevice.value.find((m) => m.id !== 'card');
    if (other) form.payment_method = other.id;
}

function checkoutLocaleTag() {
    return String(props.checkoutLocale || 'pt_BR').replace('_', '-');
}

function stripeLocale() {
    const tag = checkoutLocaleTag().toLowerCase();
    if (tag.startsWith('en')) return 'en';
    if (tag.startsWith('es')) return 'es';
    if (tag.startsWith('it')) return 'it';
    return 'pt-BR';
}

function mercadoPagoLocale() {
    const tag = checkoutLocaleTag().toLowerCase();
    if (tag.startsWith('en')) return 'en-US';
    if (tag.startsWith('es')) return 'es-AR';
    if (tag.startsWith('it')) return 'en-US';
    return 'pt-BR';
}

async function initStripeCardElement() {
    if (!props.cardStripePublishableKey?.trim() || !stripeCardRef.value) return;
    try {
        const { loadStripe } = await import('@stripe/stripe-js');
        const stripe = await loadStripe(props.cardStripePublishableKey.trim(), { locale: stripeLocale() });
        if (!stripe) return;
        stripeInstance.value = stripe;
        const elements = stripe.elements();
        stripeElements.value = elements;
        const cardElement = elements.create('card', {
            style: { base: { fontSize: '16px', color: '#1f2937' } },
            hidePostalCode: true,
            disableLink: !props.cardStripeLinkEnabled,
        });
        cardElement.mount(stripeCardRef.value);
        stripeCardElement.value = cardElement;
    } catch (e) {
        console.warn('Stripe init failed', e);
    }
}

function destroyStripeWallet() {
    stripeWalletGeneration += 1;
    stripeWalletMessage.value = '';
    try {
        stripeWalletButton.value?.unmount?.();
    } catch (_) {}
    stripeWalletButton.value = null;
    stripeWalletRequest = null;
    if (stripeWalletRef.value) {
        stripeWalletRef.value.innerHTML = '';
    }
}

function stripeWalletAmountCents() {
    const total = Math.max(0, Number(props.checkoutTotalBrl) || 0);
    return Math.round(total * 100);
}

async function submitStripeWalletPayment(paymentMethodId) {
    const payload = {
        product_id: form.product_id,
        payment_method: form.payment_method,
        email: form.email,
        name: showName.value ? form.name : '',
        cpf: showCpf.value ? (form.cpf || '').replace(/\D/g, '') : '',
        phone: showPhone.value ? form.country_code + phoneDigits.value : '',
        coupon_code: (form.coupon_code || '').trim() || null,
        payment_token: paymentMethodId,
        installments: 1,
    };
    if (props.productOfferId) payload.product_offer_id = props.productOfferId;
    if (props.subscriptionPlanId) payload.subscription_plan_id = props.subscriptionPlanId;
    if (props.checkoutSessionToken) payload.checkout_session_token = props.checkoutSessionToken;
    if (props.displayCurrency) payload.display_currency = props.displayCurrency;
    if (Array.isArray(props.orderBumpIds) && props.orderBumpIds.length > 0) {
        payload.order_bump_ids = props.orderBumpIds.map((id) => (typeof id === 'number' ? id : parseInt(id, 10))).filter((n) => !Number.isNaN(n));
    }
    appendUtmsAndAffiliate(payload);
    const res = await axios.post('/checkout', payload, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': getCsrfToken(),
        },
        withCredentials: true,
    });
    const data = res?.data;
    if (data?.requires_action && data.client_secret && stripeInstance.value) {
        const { error } = await stripeInstance.value.confirmCardPayment(data.client_secret);
        if (error) {
            throw new Error(error.message || 'Falha na confirmação do pagamento.');
        }
    }
    if (data?.status_token && !isCardPaymentApprovedStatus(data.status)) {
        await settleCardPaymentByPolling(data);
        return;
    }
    if (data?.success && isCardPaymentApprovedStatus(data.status)) {
        const url = data.redirect_url || (data.order_id ? buildThankYouUrl(data.order_id) : null);
        if (url) {
            await completeApprovedPurchase(data.order_id, url, 'approved');
        }
        return;
    }
    throw new Error(data?.message || 'Pagamento não aprovado.');
}

async function initStripeWallet() {
    if (!isStripeWallet.value || !props.cardStripePublishableKey?.trim() || !stripeWalletRef.value) return;
    const generation = ++stripeWalletGeneration;
    stripeWalletMessage.value = '';
    const amount = stripeWalletAmountCents();
    if (amount < 50) {
        stripeWalletMessage.value = 'O valor mínimo para a carteira Stripe é R$ 0,50.';
        return;
    }
    try {
        const { loadStripe } = await import('@stripe/stripe-js');
        const stripe = await loadStripe(props.cardStripePublishableKey.trim());
        if (!stripe || generation !== stripeWalletGeneration) return;
        stripeInstance.value = stripe;
        const paymentRequest = stripe.paymentRequest({
            country: 'BR',
            currency: 'brl',
            total: {
                label: form.payment_method === 'apple_pay' ? 'Apple Pay' : 'Google Pay',
                amount,
            },
            requestPayerName: true,
            requestPayerEmail: true,
        });
        const availability = await paymentRequest.canMakePayment();
        if (generation !== stripeWalletGeneration) return;
        const wantsApple = form.payment_method === 'apple_pay';
        const available = wantsApple ? Boolean(availability?.applePay) : Boolean(availability?.googlePay);
        if (!available) {
            stripeWalletMessage.value = wantsApple
                ? 'Apple Pay não está disponível neste aparelho ou navegador.'
                : 'Google Pay não está disponível neste aparelho ou navegador.';
            return;
        }
        const elements = stripe.elements();
        const button = elements.create('paymentRequestButton', {
            paymentRequest,
            style: {
                paymentRequestButton: {
                    type: 'buy',
                    theme: 'dark',
                    height: '48px',
                },
            },
        });
        button.mount(stripeWalletRef.value);
        stripeWalletButton.value = button;
        stripeWalletRequest = paymentRequest;
        paymentRequest.on('paymentmethod', async (event) => {
            if (generation !== stripeWalletGeneration) {
                event.complete('fail');
                return;
            }
            cardTokenizing.value = true;
            cardFormError.value = '';
            try {
                await submitStripeWalletPayment(event.paymentMethod.id);
                event.complete('success');
            } catch (error) {
                event.complete('fail');
                cardFormError.value = formatCheckoutCardError(error);
                cardRefusedMessage.value = cardFormError.value;
                showCardRefusedModal.value = true;
            } finally {
                cardTokenizing.value = false;
            }
        });
    } catch (error) {
        if (generation === stripeWalletGeneration) {
            stripeWalletMessage.value = 'Não foi possível carregar a carteira Stripe.';
        }
    }
}

function destroyStripeCardElement() {
    if (stripeCardElement.value && stripeCardRef.value) {
        try {
            stripeCardElement.value.unmount();
        } catch (_) {}
        stripeCardElement.value = null;
    }
    stripeElements.value = null;
    stripeInstance.value = null;
}

function destroyMercadopagoBrick() {
    try {
        const ctrl = mercadopagoBrickController.value ?? (typeof window !== 'undefined' ? window.cardPaymentBrickController : null);
        if (ctrl?.unmount) ctrl.unmount();
    } catch (_) {}
    mercadopagoBrickController.value = null;
    mercadopagoBrickReady.value = false;
    mercadopagoBrickError.value = '';
    if (typeof window !== 'undefined') window.cardPaymentBrickController = null;
}

function submitCardWithMercadopagoFormData(formData) {
    const brickInstallments = Number(formData?.installments);
    const requested = Number.isFinite(brickInstallments) && brickInstallments >= 1
        ? Math.floor(brickInstallments)
        : 1;
    const payload = {
        product_id: form.product_id,
        payment_method: 'card',
        email: form.email,
        name: showName.value ? form.name : '',
        cpf: showCpf.value ? (form.cpf || '').replace(/\D/g, '') : '',
        phone: showPhone.value ? form.country_code + phoneDigits.value : '',
        coupon_code: (form.coupon_code || '').trim() || null,
        payment_token: JSON.stringify(formData),
        installments: Math.min(effectiveCardMaxInstallments.value, Math.max(1, requested)),
    };
    if (props.productOfferId) payload.product_offer_id = props.productOfferId;
    if (props.subscriptionPlanId) payload.subscription_plan_id = props.subscriptionPlanId;
    if (props.checkoutSessionToken) payload.checkout_session_token = props.checkoutSessionToken;
    if (props.displayCurrency) payload.display_currency = props.displayCurrency;
    if (Array.isArray(props.orderBumpIds) && props.orderBumpIds.length > 0) {
        payload.order_bump_ids = props.orderBumpIds.map((id) => (typeof id === 'number' ? id : parseInt(id, 10))).filter((n) => !Number.isNaN(n));
    }
    appendUtmsAndAffiliate(payload);
    return axios.post('/checkout', payload, {
        headers: {
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': getCsrfToken(),
        },
        withCredentials: true,
    });
}

async function loadMercadopagoBrick() {
    mercadopagoBrickError.value = '';
    if (!props.cardMercadopagoPublicKey?.trim() || !mercadopagoBrickContainer.value) return;
    destroyMercadopagoBrick();
    return new Promise((resolve, reject) => {
        if (typeof window !== 'undefined' && window.MercadoPago) {
            initMercadopagoBrick().then(resolve).catch(reject);
            return;
        }
        const script = document.createElement('script');
        script.src = 'https://sdk.mercadopago.com/js/v2';
        script.async = true;
        script.onload = () => {
            initMercadopagoBrick().then(resolve).catch(reject);
        };
        script.onerror = () => reject(new Error('Falha ao carregar Mercado Pago.'));
        document.head.appendChild(script);
    });
}

async function initMercadopagoBrick() {
    const mp = new window.MercadoPago(props.cardMercadopagoPublicKey.trim(), { locale: mercadoPagoLocale() });
    const bricksBuilder = mp.bricks();
    const amount = Math.max(0.01, Number(props.checkoutTotalBrl) || 0);
    const email = (form.email || '').trim() || undefined;
    const nameParts = (form.name || '').trim().split(/\s+/);
    const maxInstallments = Math.max(1, Number(effectiveCardMaxInstallments.value) || 1);
    const settings = {
        initialization: {
            amount,
            payer: {
                email,
                firstName: nameParts[0] || undefined,
                lastName: nameParts.slice(1).join(' ') || undefined,
            },
        },
        customization: {
            paymentMethods: {
                minInstallments: 1,
                maxInstallments,
            },
        },
        callbacks: {
            onReady: () => {
                mercadopagoBrickReady.value = true;
            },
            onSubmit: (formData, additionalData) => {
                const data = formData?.formData ?? formData;
                if (!data || typeof data !== 'object') {
                    cardFormError.value = 'Dados do cartão inválidos.';
                    return Promise.reject();
                }
                // Doc MP Brick: incluir payment type (credit_card/debit_card) quando disponível.
                if (additionalData?.paymentTypeId && !data.payment_type_id) {
                    data.payment_type_id = additionalData.paymentTypeId;
                }
                return new Promise((resolve, reject) => {
                    cardTokenizing.value = true;
                    cardFormError.value = '';
                    submitCardWithMercadopagoFormData(data)
                        .then(async (res) => {
                            const payload = res?.data;
                            const isJson = payload && typeof payload === 'object' && !Array.isArray(payload);
                            const status = String(payload?.status || '').toLowerCase();
                            const approved = isCardPaymentApprovedStatus(status);
                            if (isJson && payload.success && approved) {
                                const url = payload.redirect_url
                                    || (payload.order_id
                                        ? buildThankYouUrl(payload.order_id, { next: 'login' })
                                        : null);
                                if (url) {
                                    await completeApprovedPurchase(payload.order_id, url, 'approved');
                                    resolve();
                                    return;
                                }
                            }
                            if (isJson && ['rejected', 'refused', 'cancelled', 'canceled', 'failed'].includes(status)) {
                                const msg = payload.message
                                    || 'Pagamento recusado. Verifique os dados do cartão e tente novamente.';
                                cardFormError.value = typeof msg === 'string' ? msg : 'Pagamento recusado.';
                                reject();
                                return;
                            }
                            // pending / in_process: consulta o pedido até aprovar, para ainda abrir o upsell.
                            if (isJson && (payload.pending || CARD_STATUS_PENDING.includes(status))) {
                                if (payload.status_token) {
                                    const outcome = await settleCardPaymentByPolling(payload);
                                    if (outcome === 'completed') {
                                        resolve();
                                        return;
                                    }
                                    if (outcome === 'rejected') {
                                        cardFormError.value = cardRefusedMessage.value || 'Pagamento recusado.';
                                        reject();
                                        return;
                                    }
                                }
                                cardFormError.value = payload.message
                                    || 'Pagamento em processamento. Você receberá a confirmação em breve.';
                                resolve();
                                return;
                            }
                            const msg = (isJson && payload.message)
                                || 'Pagamento não aprovado. Verifique os dados do cartão e tente novamente.';
                            cardFormError.value = typeof msg === 'string' ? msg : 'Pagamento não aprovado.';
                            reject();
                        })
                        .catch((err) => {
                            const msg = err?.response?.data?.message || err?.message || 'Não foi possível processar o pagamento.';
                            cardFormError.value = typeof msg === 'string' ? msg : 'Não foi possível processar o pagamento.';
                            reject();
                        })
                        .finally(() => {
                            cardTokenizing.value = false;
                        });
                });
            },
            onError: (err) => {
                const msg = err?.message || 'Erro no formulário de pagamento.';
                cardFormError.value = msg;
                mercadopagoBrickError.value = msg;
            },
        },
    };
    const controller = await bricksBuilder.create('cardPayment', 'cardPaymentBrick_container', settings);
    mercadopagoBrickController.value = controller;
    if (typeof window !== 'undefined') window.cardPaymentBrickController = controller;
}

/** Carrega o SDK do Mercado Pago (para tokenização no checkout transparente). */
function loadMercadoPagoScript() {
    if (typeof window !== 'undefined' && window.MercadoPago) {
        return Promise.resolve();
    }
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = 'https://sdk.mercadopago.com/js/v2';
        script.async = true;
        script.onload = () => resolve();
        script.onerror = () => reject(new Error('Falha ao carregar Mercado Pago.'));
        document.head.appendChild(script);
    });
}

/** Mapeia slug da bandeira (do nosso getCardBrandFromNumber) para payment_method_id do MP. */
function mpPaymentMethodIdFromSlug(slug) {
    const map = { visa: 'visa', mastercard: 'master', amex: 'amex', elo: 'elo', hipercard: 'hipercard', aura: 'aura' };
    return map[slug] || slug || 'visa';
}

/** Checkout transparente MP: gera token do cartão e retorna payment_token no formato esperado pelo backend (JSON com token, payment_method_id, payer, installments). */
async function getMercadoPagoCardToken() {
    const publicKey = (props.cardMercadopagoPublicKey || '').trim();
    if (!publicKey) throw new Error('Mercado Pago não configurado (Public Key).');

    await loadMercadoPagoScript();
    const mp = new window.MercadoPago(publicKey, { locale: mercadoPagoLocale() });

    const cardNumber = cardNumberDigits.value.replace(/\D/g, '');
    const month = cardExpMonth.value.padStart(2, '0');
    const year = cardExpYear.value.length === 2 ? '20' + cardExpYear.value : cardExpYear.value;
    const securityCode = cardCvv.value;
    const cardholderName = (cardHolderName.value || form.name || '').trim() || 'Titular';

    let tokenId = null;
    if (typeof mp.createCardToken === 'function') {
        try {
            const result = await mp.createCardToken({
                cardNumber,
                cardExpirationMonth: month,
                cardExpirationYear: year,
                securityCode,
                cardholderName,
            });
            tokenId = result?.id ?? result?.token ?? null;
        } catch (_) {}
    }
    if (!tokenId) {
        const res = await fetch(
            `https://api.mercadopago.com/v1/card_tokens?public_key=${encodeURIComponent(publicKey)}`,
            {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    card_number: cardNumber,
                    expiration_month: month,
                    expiration_year: year,
                    security_code: securityCode,
                    cardholder_name: cardholderName,
                }),
            }
        );
        const data = await res.json();
        if (!res.ok) {
            const msg = data?.message || data?.cause?.[0]?.description || 'Não foi possível validar o cartão.';
            throw new Error(msg);
        }
        tokenId = data.id;
    }
    if (!tokenId) throw new Error('Não foi possível gerar o token do cartão.');

    const brand = getCardBrandFromNumber(cardNumberDigits.value);
    const paymentMethodId = brand ? mpPaymentMethodIdFromSlug(brand.slug) : 'visa';

    const nameParts = ((form.name || '') || cardholderName).trim().split(/\s+/);
    const firstName = nameParts[0] || 'Nome';
    const lastName = nameParts.slice(1).join(' ') || ' ';
    const doc = (form.cpf || '').replace(/\D/g, '');
    const payer = {
        email: (form.email || '').trim(),
        first_name: firstName,
        last_name: lastName,
    };
    if (doc.length >= 11) {
        payer.identification = { type: doc.length === 11 ? 'CPF' : 'CNPJ', number: doc };
    }
    const formData = {
        token: tokenId,
        payment_method_id: paymentMethodId,
        installments: Math.min(props.cardMaxInstallments || 1, Math.max(1, selectedInstallments.value)),
        payer,
    };

    const last4 = cardNumber.slice(-4);
    return { payment_token: JSON.stringify(formData), card_mask: last4 ? `****${last4}` : '' };
}

async function getStripePaymentMethod() {
    if (!stripeInstance.value || !stripeCardElement.value) throw new Error('Stripe não está pronto. Recarregue a página.');
    const name = (cardHolderName.value || form.name || '').trim() || undefined;
    const { error, paymentMethod } = await stripeInstance.value.createPaymentMethod({
        type: 'card',
        card: stripeCardElement.value,
        billing_details: { name },
    });
    if (error) throw new Error(error.message || 'Não foi possível validar o cartão.');
    if (!paymentMethod?.id) throw new Error('Não foi possível obter o método de pagamento.');
    return { payment_token: paymentMethod.id, card_mask: paymentMethod.card?.last4 ? `****${paymentMethod.card.last4}` : '' };
}

/** Fallback: POST /tokens na API v5 (mesmo domínio deve estar liberado). */
async function getPagarmePaymentTokenViaApi() {
    const pk = cardPagarmePublicKey.value;
    if (!pk) {
        throw new Error('Public Key da Pagar.me não configurada.');
    }
    const base = cardPagarmeApiBaseUrl.value;
    const url = `${base}/tokens?appId=${encodeURIComponent(pk)}`;
    const monthNum = parseInt(String(cardExpMonth.value || '').replace(/\D/g, '').slice(0, 2), 10);
    if (!Number.isFinite(monthNum) || monthNum < 1 || monthNum > 12) {
        throw new Error('Mês de validade inválido.');
    }
    const expYearRaw = String(cardExpYear.value || '').replace(/\D/g, '');
    let expYearNum;
    if (expYearRaw.length === 4) {
        expYearNum = parseInt(expYearRaw, 10);
    } else if (expYearRaw.length === 2) {
        expYearNum = parseInt(expYearRaw, 10);
    } else {
        throw new Error('Ano de validade inválido. Informe AA ou AAAA.');
    }
    if (!Number.isFinite(expYearNum)) {
        throw new Error('Ano de validade inválido.');
    }
    const holderName = sanitizePagarmeHolderName((cardHolderName.value || form.name || '').trim());
    const cardPayload = {
        number: cardNumberDigits.value,
        holder_name: holderName,
        exp_month: monthNum,
        exp_year: expYearNum,
        cvv: String(cardCvv.value || ''),
    };
    const body = {
        type: 'card',
        card: cardPayload,
    };
    const res = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(body),
    });
    let data = {};
    try {
        data = await res.json();
    } catch {
        data = {};
    }
    if (!res.ok) {
        const msg = data?.message || (Array.isArray(data?.errors) && data.errors[0]?.message) || 'Não foi possível tokenizar o cartão.';
        throw new Error(typeof msg === 'string' ? msg : 'Não foi possível tokenizar o cartão.');
    }
    const id = data?.id;
    if (!id || typeof id !== 'string') {
        throw new Error('Resposta inválida da Pagar.me.');
    }
    const installments = currentInstallments();
    const last4 = data?.card?.last_four_digits || cardNumberDigits.value.slice(-4);
    return {
        payment_token: JSON.stringify({ card_token: id, installments }),
        card_mask: last4 ? `****${last4}` : '',
    };
}

async function getPagarmePaymentToken() {
    const pk = cardPagarmePublicKey.value;
    if (!pk) {
        throw new Error('Public Key da Pagar.me não configurada.');
    }
    await nextTick();
    try {
        await loadPagarmeTokenizeScript(pk);
        ensurePagarmeCheckoutInit();
        const { token } = await requestPagarmeTokenFromForm(pagarmeTokenizeFormId);
        const installments = currentInstallments();
        const last4 = cardNumberDigits.value.length >= 4 ? cardNumberDigits.value.slice(-4) : '';
        return {
            payment_token: JSON.stringify({ card_token: token, installments }),
            card_mask: last4 ? `****${last4}` : '',
        };
    } catch {
        return getPagarmePaymentTokenViaApi();
    }
}

async function getPagBankPaymentToken() {
    const pk = cardPagbankPublicKey.value;
    if (!pk) {
        throw new Error('Chave pública da PagBank não configurada.');
    }
    const encrypted = await encryptPagBankCard({
        publicKey: pk,
        holder: (cardHolderName.value || form.name || '').trim(),
        number: cardNumberDigits.value,
        expMonth: cardExpMonth.value,
        expYear: cardExpYear.value,
        securityCode: cardCvv.value,
    });
    const installments = currentInstallments();
    const last4 = cardNumberDigits.value.length >= 4 ? cardNumberDigits.value.slice(-4) : '';
    return {
        payment_token: JSON.stringify({ encrypted_card: encrypted, installments }),
        card_mask: last4 ? `****${last4}` : '',
    };
}

async function getCieloPaymentToken() {
    await nextTick();
    return requestCieloPaymentToken({
        productId: form.product_id,
        installments: currentInstallments(),
    });
}

async function getEfiPaymentToken() {
    const EfiPay = (await import('payment-token-efi')).default;
    const env = props.cardEfiSandbox ? 'sandbox' : 'production';
    const instance = EfiPay.CreditCard.setAccount(props.cardPayeeCode.trim()).setEnvironment(env);
    instance.setCardNumber(cardNumberDigits.value);
    const brand = await instance.verifyCardBrand();
    if (!brand || brand === 'unsupported') {
        throw new Error('Bandeira do cartão não suportada.');
    }
    instance.setCreditCardData({
        brand,
        number: cardNumberDigits.value,
        cvv: cardCvv.value,
        expirationMonth: cardExpMonth.value.padStart(2, '0'),
        expirationYear: cardExpYear.value.length === 2 ? '20' + cardExpYear.value : cardExpYear.value,
        reuse: false,
        holderName: (cardHolderName.value || form.name || '').trim() || undefined,
        holderDocument: (form.cpf || '').replace(/\D/g, '') || undefined,
    });
    const result = await instance.getPaymentToken();
    if (result && typeof result === 'object' && result.payment_token) {
        return { payment_token: result.payment_token, card_mask: result.card_mask || '' };
    }
    throw new Error('Não foi possível gerar o token do cartão.');
}

function submit() {
    const methods = checkoutPaymentMethodsForDevice.value;
    if (methods.length === 0) {
        form.setError('payment_method', 'Nenhum método de pagamento disponível.');
        return;
    }
    const paymentMethod = methods.some((m) => m.id === form.payment_method) ? form.payment_method : '';
    if (!paymentMethod) {
        form.setError('payment_method', 'Selecione um método de pagamento.');
        return;
    }
    form.clearErrors('payment_method');

    if (paymentMethod === 'paypal') {
        return;
    }

    const isCardLikeSubmit = paymentMethod === 'card' || paymentMethod === 'apple_pay' || paymentMethod === 'google_pay';

    if (isStripeWallet.value) {
        cardFormError.value = stripeWalletMessage.value || 'Use o botão Apple Pay ou Google Pay para pagar.';
        return;
    }

    if (isCardLikeSubmit) {
        cardFormError.value = '';
        if (isCajuPaySdkFlow.value) {
            void submitCajuPaySdkFlow(paymentMethod);
            return;
        }
        if (paymentMethod === 'card' && isCardGatewayAsaas.value) {
            if (asaasCardStep.value === 1) {
                asaasCardStep.value = 2;
                return;
            }
            const card = asaasCardData.value;
            const addr = asaasAddressData.value;
            const nameOk = (card?.card_holder_name || '').trim().length >= 3;
            const numberOk = (card?.card_number || '').replace(/\D/g, '').length >= 13;
            const expOk = (card?.card_expiry_month || '').length === 2 && (card?.card_expiry_year || '').length >= 2;
            const cvvOk = (card?.card_ccv || '').length >= 3;
            const zipOk = (addr?.address_zipcode || '').replace(/\D/g, '').length >= 8;
            const streetOk = (addr?.address_street || '').trim().length >= 2;
            const numOk = (addr?.address_number || '').trim().length >= 1;
            const cityOk = (addr?.address_city || '').trim().length >= 2;
            const stateOk = (addr?.address_state || '').trim().length === 2;
            if (!nameOk || !numberOk || !expOk || !cvvOk) {
                cardFormError.value = props.t('checkout.card_fill_all') || 'Preencha todos os dados do cartão.';
                return;
            }
            if (!zipOk || !streetOk || !numOk || !cityOk || !stateOk) {
                cardFormError.value = 'Preencha o endereço completo (CEP, rua, número, cidade e UF).';
                return;
            }
            cardTokenizing.value = true;
            cardFormError.value = '';
            const payload = {
                product_id: form.product_id,
                payment_method: 'card',
                email: form.email,
                name: showName.value ? form.name : '',
                cpf: showCpf.value ? (form.cpf || '').replace(/\D/g, '') : '',
                phone: showPhone.value ? form.country_code + phoneDigits.value : '',
                coupon_code: (form.coupon_code || '').trim() || null,
                card_holder_name: (card?.card_holder_name || '').trim(),
                card_number: (card?.card_number || '').replace(/\D/g, ''),
                card_expiry_month: (card?.card_expiry_month || '').replace(/\D/g, '').slice(0, 2),
                card_expiry_year: (card?.card_expiry_year || '').replace(/\D/g, '').slice(-4),
                card_ccv: (card?.card_ccv || '').replace(/\D/g, ''),
                installments: Math.min(props.cardMaxInstallments || 1, Math.max(1, card?.installments || 1)),
                address_zipcode: (addr?.address_zipcode || '').replace(/\D/g, ''),
                address_street: (addr?.address_street || '').trim(),
                address_number: (addr?.address_number || '').trim(),
                address_neighborhood: (addr?.address_neighborhood || '').trim(),
                address_city: (addr?.address_city || '').trim(),
                address_state: (addr?.address_state || '').trim().slice(0, 2).toUpperCase(),
            };
            if (props.productOfferId) payload.product_offer_id = props.productOfferId;
            if (props.subscriptionPlanId) payload.subscription_plan_id = props.subscriptionPlanId;
            if (props.checkoutSessionToken) payload.checkout_session_token = props.checkoutSessionToken;
            if (props.displayCurrency) payload.display_currency = props.displayCurrency;
            if (Array.isArray(props.orderBumpIds) && props.orderBumpIds.length > 0) {
                payload.order_bump_ids = props.orderBumpIds.map((id) => (typeof id === 'number' ? id : parseInt(id, 10))).filter((n) => !Number.isNaN(n));
            }
            appendUtmsAndAffiliate(payload);
            axios.post('/checkout', payload, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': getCsrfToken() },
                withCredentials: true,
            })
                .then(async (res) => {
                    const data = res?.data;
                    const isJson = data && typeof data === 'object' && !Array.isArray(data);
                    if (isJson && data.success && data.requires_action && typeof data.redirect_url === 'string' && data.redirect_url) {
                        window.location.assign(data.redirect_url);
                        return;
                    }
                    if (isJson && data.success && isCardPaymentApprovedStatus(data.status) && data.redirect_url) {
                        await completeApprovedPurchase(data.order_id, data.redirect_url, 'approved');
                    } else if (isJson && data.status_token && CARD_STATUS_PENDING.includes(String(data.status || '').toLowerCase())) {
                        await settleCardPaymentByPolling(data);
                    } else if (isJson && !data.success) {
                        const msg = data.message || 'Pagamento não aprovado.';
                        cardFormError.value = typeof msg === 'string' ? msg : 'Pagamento não aprovado.';
                        showCardRefusedModal.value = true;
                        cardRefusedMessage.value = cardFormError.value;
                    }
                })
                .catch((err) => {
                    const msg = formatCheckoutCardError(err);
                    cardFormError.value = msg;
                    showCardRefusedModal.value = true;
                    cardRefusedMessage.value = cardFormError.value;
                })
                .finally(() => { cardTokenizing.value = false; });
            return;
        }
        if (isCardGatewayMercadopago.value) {
            cardFormError.value = props.t('checkout.use_mercadopago_below') || 'Use o botão de pagamento do Mercado Pago abaixo.';
            return;
        }
        if (isCardGatewayStripe.value) {
            if (!props.cardStripePublishableKey || !props.cardStripePublishableKey.trim()) {
                cardFormError.value = props.t('checkout.card_not_configured') || 'Pagamento por cartão não está configurado.';
                return;
            }
            if (!stripeCardElement.value) {
                cardFormError.value = 'Aguarde o formulário do cartão carregar.';
                return;
            }
        } else if (isCardGatewayPagarme.value || isCardGatewayPagbank.value) {
            const publicKeyOk = isCardGatewayPagbank.value ? cardPagbankPublicKey.value : cardPagarmePublicKey.value;
            if (!publicKeyOk) {
                cardFormError.value = props.t('checkout.card_not_configured') || 'Pagamento por cartão não está configurado.';
                return;
            }
            const nameOk = (cardHolderName.value || form.name || '').trim().length >= 3;
            const numberOk = cardNumberDigits.value.length >= 13 && cardNumberDigits.value.length <= 19;
            const expOk = cardExpMonth.value.length === 2 && parseInt(cardExpMonth.value, 10) >= 1 && parseInt(cardExpMonth.value, 10) <= 12
                && (cardExpYear.value.length === 2 || cardExpYear.value.length === 4);
            const cvvOk = cardCvv.value.length >= 3 && cardCvv.value.length <= 4;
            if (!nameOk || !numberOk || !expOk || !cvvOk) {
                cardFormError.value = props.t('checkout.card_fill_all') || 'Preencha todos os dados do cartão corretamente.';
                return;
            }
            const zipOk = (form.address_zipcode || '').replace(/\D/g, '').length >= 8;
            const streetOk = (form.address_street || '').trim().length >= 2;
            const numOk = (form.address_number || '').trim().length >= 1;
            const neighOk = (form.address_neighborhood || '').trim().length >= 2;
            const cityOk = (form.address_city || '').trim().length >= 2;
            const stateOk = (form.address_state || '').trim().length === 2;
            if (!zipOk || !streetOk || !numOk || !neighOk || !cityOk || !stateOk) {
                cardFormError.value = 'Preencha o endereço de cobrança completo (CEP, rua, número, bairro, cidade e UF).';
                return;
            }
        } else if (isCardGatewayCielo.value) {
            const nameOk = (cardHolderName.value || form.name || '').trim().length >= 3;
            const numberOk = cardNumberDigits.value.length >= 13 && cardNumberDigits.value.length <= 19;
            const expOk = cardExpMonth.value.length === 2 && parseInt(cardExpMonth.value, 10) >= 1 && parseInt(cardExpMonth.value, 10) <= 12
                && (cardExpYear.value.length === 2 || cardExpYear.value.length === 4);
            const cvvOk = cardCvv.value.length >= 3 && cardCvv.value.length <= 4;
            if (!nameOk || !numberOk || !expOk || !cvvOk) {
                cardFormError.value = props.t('checkout.card_fill_all') || 'Preencha todos os dados do cartão corretamente.';
                return;
            }
        } else {
            if (!props.cardPayeeCode || !props.cardPayeeCode.trim()) {
                cardFormError.value = props.t('checkout.card_not_configured') || 'Pagamento por cartão não está configurado.';
                return;
            }
            const nameOk = (cardHolderName.value || form.name || '').trim().length >= 3;
            const numberOk = cardNumberDigits.value.length >= 13 && cardNumberDigits.value.length <= 16;
            const expOk = cardExpMonth.value.length === 2 && parseInt(cardExpMonth.value, 10) >= 1 && parseInt(cardExpMonth.value, 10) <= 12
                && (cardExpYear.value.length === 2 || cardExpYear.value.length === 4);
            const cvvOk = cardCvv.value.length === 3;
            if (!nameOk || !numberOk || !expOk || !cvvOk) {
                cardFormError.value = props.t('checkout.card_fill_all') || 'Preencha todos os dados do cartão corretamente.';
                return;
            }
        }
        cardTokenizing.value = true;
        cardFormError.value = '';
        const getTokenPromise = isCardGatewayStripe.value
            ? getStripePaymentMethod()
            : isCardGatewayPagarme.value
                ? getPagarmePaymentToken()
                : isCardGatewayPagbank.value
                    ? getPagBankPaymentToken()
                    : isCardGatewayCielo.value
                        ? getCieloPaymentToken()
                        : getEfiPaymentToken();
        getTokenPromise
            .then(({ payment_token, card_mask }) => {
                const payload = {
                    product_id: form.product_id,
                    payment_method: 'card',
                    email: form.email,
                    name: showName.value ? form.name : '',
                    cpf: showCpf.value ? (form.cpf || '').replace(/\D/g, '') : '',
                    phone: showPhone.value ? form.country_code + phoneDigits.value : '',
                    coupon_code: (form.coupon_code || '').trim() || null,
                    payment_token,
                    card_mask: card_mask || undefined,
                    installments: currentInstallments(),
                };
                if (isCardGatewayPagarme.value || isCardGatewayPagbank.value) {
                    payload.address_zipcode = (form.address_zipcode || '').replace(/\D/g, '').slice(0, 8);
                    payload.address_street = (form.address_street || '').trim();
                    payload.address_number = (form.address_number || '').trim();
                    payload.address_neighborhood = (form.address_neighborhood || '').trim();
                    payload.address_city = (form.address_city || '').trim();
                    payload.address_state = (form.address_state || '').trim().slice(0, 2).toUpperCase();
                }
                if (props.productOfferId) payload.product_offer_id = props.productOfferId;
                if (props.subscriptionPlanId) payload.subscription_plan_id = props.subscriptionPlanId;
                if (props.checkoutSessionToken) payload.checkout_session_token = props.checkoutSessionToken;
                if (props.displayCurrency) payload.display_currency = props.displayCurrency;
                if (Array.isArray(props.orderBumpIds) && props.orderBumpIds.length > 0) {
                    payload.order_bump_ids = props.orderBumpIds.map((id) => (typeof id === 'number' ? id : parseInt(id, 10))).filter((n) => !Number.isNaN(n));
                }
                appendUtmsAndAffiliate(payload);
                return axios.post('/checkout', payload, {
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': getCsrfToken(),
                    },
                    withCredentials: true,
                });
            })
            .then(async (res) => {
                const data = res?.data;
                const isJson = data && typeof data === 'object' && !Array.isArray(data);
                if (isJson && data.success && data.requires_action && data.client_secret && stripeInstance.value) {
                    const { error } = await stripeInstance.value.confirmCardPayment(data.client_secret);
                    if (error) {
                        cardRefusedMessage.value = error.message || 'Falha na confirmação do pagamento.';
                        showCardRefusedModal.value = true;
                        cardTokenizing.value = false;
                        return;
                    }
                    if (data.status_token) {
                        await settleCardPaymentByPolling(data);
                        return;
                    }
                    const url = data.redirect_url || (data.order_id ? buildThankYouUrl(data.order_id) : null);
                    if (url && !url.replace(/\/$/, '').endsWith(window.location.origin + '/checkout')) {
                        await completeApprovedPurchase(data.order_id, url, 'approved');
                        return;
                    }
                }
                if (isJson && data.requires_action && typeof data.redirect_url === 'string' && data.redirect_url && !data.client_secret) {
                    window.location.assign(data.redirect_url);
                    return;
                }
                if (isJson && data.status_token && !isCardPaymentApprovedStatus(data.status) && CARD_STATUS_PENDING.includes(String(data.status || '').toLowerCase())) {
                    await settleCardPaymentByPolling(data);
                    return;
                }
                if (isJson && data.success) {
                    if (!isCardPaymentApprovedStatus(data.status) && !data.requires_action) {
                        const pendingMsg = typeof data.message === 'string' && data.message.trim() !== ''
                            ? data.message
                            : 'Pagamento em processamento. Aguarde a confirmação.';
                        cardRefusedMessage.value = pendingMsg;
                        showCardRefusedModal.value = true;
                        cardTokenizing.value = false;
                        return;
                    }
                    const url = data.redirect_url;
                    const isPostUrl = (u) => !u || u.replace(/\/$/, '') === window.location.origin + '/checkout';
                    if (url && !isPostUrl(url) && isCardPaymentApprovedStatus(data.status)) {
                        await completeApprovedPurchase(data.order_id, url, 'approved');
                        return;
                    }
                    if (url && isPostUrl(url)) {
                        cardTokenizing.value = false;
                        return;
                    }
                    if (data.order_id && isCardPaymentApprovedStatus(data.status)) {
                        const fallback = buildThankYouUrl(data.order_id, { next: 'login' });
                        await completeApprovedPurchase(data.order_id, fallback, 'approved');
                        return;
                    }
                    const pendingMsg = typeof data.message === 'string' && data.message.trim() !== ''
                        ? data.message
                        : 'Pagamento em processamento. Verifique seu e-mail.';
                    cardRefusedMessage.value = pendingMsg;
                    showCardRefusedModal.value = true;
                    cardTokenizing.value = false;
                    return;
                }
                if (res.request?.responseURL && res.request.responseURL !== window.location.href && typeof data === 'string') {
                    const finalUrl = res.request.responseURL;
                    if (!finalUrl.replace(/\/$/, '').endsWith('/checkout')) {
                        cardApproved.value = true;
                        // Não temos um order_id garantido aqui, mas quando existir no JSON acima já emitimos.
                        setTimeout(() => { window.location.href = finalUrl; }, 1200);
                        return;
                    }
                }
                cardTokenizing.value = false;
            })
            .catch((err) => {
                let msg = formatCheckoutCardError(err);
                if (isCardGatewayPagarme.value && typeof msg === 'string') {
                    if (/verification failed|cart[aã]o verific/i.test(msg)) {
                        msg += '\n\nO cartão 4000000000000028 simula recusa na Pagar.me (comportamento esperado). Para sucesso use 4000000000000010; após qualquer erro, recarregue a página para gerar um novo token.';
                    } else if (/n[uú]mero do cart[aã]o|cart[aã]o inv[aá]lido|invalid card/i.test(msg)) {
                        msg += '\n\nEm BRL, CPF é obrigatório. Use 4000000000000010 sem espaços, validade futura, CVV 123, pk_test_/sk_test_ da mesma conta e domínio liberado. Se já tentou antes, recarregue o checkout (token de uso único). Confira captura de cartão e modo teste no painel Pagar.me.';
                    }
                }
                cardRefusedMessage.value = msg;
                showCardRefusedModal.value = true;
            })
            .finally(() => {
                if (!cardApproved.value) cardTokenizing.value = false;
            });
        return;
    }

    if (!validateCajuPayCustomerFields()) {
        return;
    }
    if (!props.checkoutSessionToken?.trim()) {
        form.setError('payment_method', 'Sessão de checkout inválida. Recarregue a página e tente novamente.');
        return;
    }
    if (turnstileActive.value && !turnstileToken.value) {
        form.setError('payment_method', 'Aguarde a verificação de segurança ou tente novamente.');
        return;
    }
    if (checkoutSubmitting.value) {
        return;
    }
    checkoutSubmitting.value = true;

    const payload = {
        product_id: form.product_id,
        payment_method: paymentMethod,
        email: form.email,
        name: showName.value ? form.name : '',
        cpf: (showCpf.value || paymentMethod === 'open_finance' || isLinaOpenxPixAuto.value) ? (form.cpf || '').replace(/\D/g, '') : '',
        phone: showPhone.value ? form.country_code + phoneDigits.value : '',
        coupon_code: (form.coupon_code || '').trim() || null,
        idempotency_key: checkoutIdempotencyKey.value,
        website: honeypotWebsite.value,
        turnstile_token: turnstileActive.value ? turnstileToken.value : '',
        checkout_session_token: props.checkoutSessionToken?.trim() || '',
    };
    if (props.productOfferId) payload.product_offer_id = props.productOfferId;
    if (props.subscriptionPlanId) payload.subscription_plan_id = props.subscriptionPlanId;
    if (props.displayCurrency) payload.display_currency = props.displayCurrency;
    if (Array.isArray(props.orderBumpIds) && props.orderBumpIds.length > 0) {
        payload.order_bump_ids = props.orderBumpIds.map((id) => (typeof id === 'number' ? id : parseInt(id, 10))).filter((n) => !Number.isNaN(n));
    }
    if (paymentMethod === 'boleto') {
        payload.address_zipcode = (form.address_zipcode || '').replace(/\D/g, '').slice(0, 8);
        payload.address_street = (form.address_street || '').trim();
        payload.address_number = (form.address_number || '').trim();
        payload.address_neighborhood = (form.address_neighborhood || '').trim();
        payload.address_city = (form.address_city || '').trim();
        payload.address_state = (form.address_state || '').trim().slice(0, 2).toUpperCase();
    }
    if (props.requiresShipping) {
        payload.shipping_cep = (form.address_zipcode || '').replace(/\D/g, '').slice(0, 8);
        payload.shipping_street = (form.address_street || '').trim();
        payload.shipping_number = (form.address_number || '').trim();
        payload.shipping_complement = (form.address_complement || '').trim();
        payload.shipping_neighborhood = (form.address_neighborhood || '').trim();
        payload.shipping_city = (form.address_city || '').trim();
        payload.shipping_state = (form.address_state || '').trim().slice(0, 2).toUpperCase();
    }
    appendUtmsAndAffiliate(payload);

    if (paymentMethod === 'open_finance' || isLinaOpenxPixAuto.value) {
        const cpfDigits = (payload.cpf || '').replace(/\D/g, '');
        if (cpfDigits.length < 11) {
            checkoutSubmitting.value = false;
            form.setError('cpf', paymentMethod === 'open_finance'
                ? 'Informe um CPF válido para pagar com Pix Automático.'
                : 'Informe um CPF válido para autorizar o PIX automático.');
            showEditForm.value = true;
            return;
        }
        if (isLinaOpenxPixAuto.value) {
            if (linaPixAutoParticipants.value.length === 0) {
                checkoutSubmitting.value = false;
                form.setError('payment_method', 'Não foi possível carregar os bancos para o PIX automático. Recarregue a página e tente novamente.');
                return;
            }
            if (!linaOrganisationId.value || !linaAuthorisationServerId.value) {
                checkoutSubmitting.value = false;
                form.setError('payment_method', 'Selecione o banco para autorizar o PIX automático.');
                return;
            }
            payload.lina_organisation_id = linaOrganisationId.value || '';
            payload.lina_authorisation_server_id = linaAuthorisationServerId.value || '';
        }
        axios.post('/checkout', payload, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': getCsrfToken(),
            },
            withCredentials: true,
        })
            .then((res) => {
                const data = res?.data;
                if (data && data.success && data.redirect_url) {
                    window.location.href = data.redirect_url;
                    return;
                }
                form.setError('payment_method', data?.message || (isLinaOpenxPixAuto.value
                    ? 'Não foi possível iniciar o PIX automático.'
                    : 'Não foi possível iniciar o Pix Automático.'));
            })
            .catch((err) => {
                const fallback = isLinaOpenxPixAuto.value
                    ? 'Não foi possível iniciar o PIX automático. Tente novamente.'
                    : 'Não foi possível iniciar o Pix Automático. Tente novamente.';
                const msg = err?.response?.data?.message
                    || err?.response?.data?.errors?.payment_method?.[0]
                    || err?.response?.data?.errors?.cpf?.[0]
                    || fallback;
                form.setError('payment_method', typeof msg === 'string' ? msg : fallback);
                showEditForm.value = true;
            })
            .finally(() => {
                checkoutSubmitting.value = false;
            });
        return;
    }

    form.transform(() => payload).post('/checkout', {
        onError: (errors) => {
            const msg = errors?.payment_method
                || errors?.checkout_session_token
                || errors?.turnstile_token
                || errors?.email
                || (typeof errors === 'object' && Object.values(errors).flat?.()[0]);
            if (msg && !form.errors.payment_method) {
                form.setError('payment_method', Array.isArray(msg) ? msg[0] : msg);
            }
        },
        onFinish: () => {
            checkoutSubmitting.value = false;
        },
    });
}
</script>

<template>
    <section data-id="customer_info" data-checkout="form" class="relative">
        <!-- Modal Aprovado (cartão) -->
        <Teleport to="body">
            <div
                v-if="cardApproved"
                data-checkout="modal-card-approved"
                class="fixed inset-0 z-50 flex items-center justify-center p-4"
                role="dialog"
                aria-modal="true"
                aria-labelledby="approved-title"
            >
                <div class="absolute inset-0 bg-black/40 backdrop-blur-sm" aria-hidden="true" />
                <div
                    class="relative w-full max-w-sm rounded-2xl border border-gray-200/80 bg-white p-8 shadow-2xl"
                    role="document"
                >
                    <div class="flex flex-col items-center text-center">
                        <div class="flex h-16 w-16 items-center justify-center rounded-full bg-green-100">
                            <Check class="h-9 w-9 text-green-600" stroke-width="2.5" />
                        </div>
                        <h2 id="approved-title" class="mt-5 text-lg font-semibold text-gray-900">Pagamento aprovado!</h2>
                        <p class="mt-1.5 text-sm text-gray-600">Redirecionando...</p>
                    </div>
                </div>
            </div>
        </Teleport>

        <div class="mb-6 flex items-center gap-3" data-checkout="form-section-dados-header">
            <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-gray-100 text-gray-600" aria-hidden="true">
                <UserRound class="h-5 w-5" />
            </span>
            <h2 class="text-lg font-semibold tracking-tight text-gray-900">{{ t('checkout.seus_dados') }}</h2>
        </div>
        <form class="space-y-5" data-checkout="checkout-form-element" @submit.prevent="submit">
            <input v-model="form.product_id" type="hidden" />
            <div class="absolute -left-[9999px] h-0 w-0 overflow-hidden" aria-hidden="true">
                <label for="checkout-website-hp">Website</label>
                <input
                    id="checkout-website-hp"
                    v-model="honeypotWebsite"
                    type="text"
                    name="website"
                    tabindex="-1"
                    autocomplete="off"
                />
            </div>
            <div
                v-if="Object.keys(form.errors).length > 0"
                class="rounded-xl border border-red-200 bg-red-50/90 px-4 py-3 text-sm font-medium text-red-800"
                data-checkout="form-errors"
                role="alert"
            >
                {{ t('checkout.corrija_erros') || 'Corrija os erros abaixo antes de continuar.' }}
            </div>
            <div v-if="showEditForm" class="grid grid-cols-1 gap-5 sm:grid-cols-2 sm:gap-4" data-checkout="form-fields">
                <div v-if="showName" class="relative sm:col-span-2" data-checkout="field-name">
                    <label for="checkout-name" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.name') }}</label>
                    <div class="relative">
                        <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                            <UserRound class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <input
                            id="checkout-name"
                            v-model="form.name"
                            type="text"
                            :required="showName"
                            :class="inputClassWithIcon"
                            :placeholder="t('checkout.name_placeholder')"
                        />
                    </div>
                    <p v-if="form.errors.name" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.name }}</p>
                </div>
                <div class="relative" :class="emailColSpan" data-checkout="field-email">
                    <label for="checkout-email" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.email') }}</label>
                    <div class="relative">
                        <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                            <Mail class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <input
                            id="checkout-email"
                            v-model="form.email"
                            type="email"
                            autocomplete="email"
                            required
                            :class="inputClassWithIcon"
                            :placeholder="t('checkout.email_placeholder')"
                            @focus="openEmailDropdown()"
                            @input="openEmailDropdown()"
                            @blur="scheduleCloseEmailDropdown()"
                        />
                        <ul
                            v-if="shouldShowEmailDropdown && filteredEmailSuggestions.length > 0"
                            class="absolute left-0 right-0 top-full z-10 mt-1 max-h-48 overflow-auto rounded-xl border border-gray-200 bg-white py-1 shadow-lg"
                            role="listbox"
                        >
                            <li
                                v-for="opt in filteredEmailSuggestions"
                                :key="opt"
                                role="option"
                                class="cursor-pointer px-4 py-2.5 text-sm text-gray-700 hover:bg-gray-50"
                                @mousedown.prevent="selectEmailSuggestion(opt)"
                            >
                                {{ opt }}
                            </li>
                        </ul>
                    </div>
                    <p v-if="form.errors.email" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.email }}</p>
                </div>
                <div v-if="showPhone && !showCpf" class="relative sm:col-span-1" data-checkout="field-phone">
                    <label for="checkout-phone" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.phone') }}</label>
                    <div :class="phoneWrapperClass">
                        <div class="flex h-full w-[4.5rem] shrink-0 items-center">
                            <CheckoutDropdown
                                v-model:open="phoneCountryOpen"
                                :aria-label="t('checkout.country_code_label')"
                                align="left"
                                teleport
                                class="h-full w-full"
                            >
                                <template #trigger>
                                    <div
                                        class="flex min-w-0 items-center gap-2 self-stretch rounded-l-xl border-0 bg-transparent py-3.5 pl-3 pr-2 text-sm font-medium text-gray-700"
                                    >
                                    <img
                                        :src="flagImgUrl(currentCountry)"
                                        :alt="''"
                                        class="h-4 w-6 shrink-0 object-contain"
                                        width="24"
                                        height="18"
                                    />
                                    <span class="shrink-0">+{{ form.country_code }}</span>
                                </div>
                            </template>
                            <button
                                v-for="c in countryCodes"
                                :key="c.code"
                                type="button"
                                role="option"
                                class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm transition hover:bg-gray-50"
                                :class="form.country_code === c.code ? 'bg-gray-50 font-medium text-gray-900' : 'text-gray-700'"
                                @click="selectPhoneCountry(c)"
                            >
                                <img
                                    :src="flagImgUrl(c.country)"
                                    :alt="''"
                                    class="h-4 w-6 shrink-0 object-contain"
                                    width="24"
                                    height="18"
                                />
                                <span class="min-w-0 flex-1">{{ c.label }}</span>
                                <span class="shrink-0 text-gray-500">+{{ c.code }}</span>
                                <Check v-if="form.country_code === c.code" class="h-4 w-4 shrink-0 text-gray-500" />
                            </button>
                            </CheckoutDropdown>
                        </div>
                        <input
                            id="checkout-phone"
                            :value="phoneDisplay"
                            type="text"
                            inputmode="tel"
                            :class="phoneInputClass"
                            :placeholder="form.country_code === '55' ? t('checkout.phone_placeholder_br') : t('checkout.phone_placeholder_other')"
                            @input="onPhoneInput"
                        />
                    </div>
                    <p v-if="form.errors.phone" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.phone }}</p>
                </div>
                <div v-if="showCpf && !showPhone" class="relative sm:col-span-1" data-checkout="field-cpf">
                    <label for="checkout-cpf" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.cpf') }}</label>
                    <div class="relative">
                        <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                            <CreditCard class="h-5 w-5" aria-hidden="true" />
                        </span>
                        <input
                            id="checkout-cpf"
                            :value="cpfDisplay"
                            type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            :required="showCpf"
                            :class="inputClassWithIcon"
                            :placeholder="t('checkout.cpf_placeholder')"
                            maxlength="14"
                            @input="onCpfInput"
                        />
                    </div>
                    <p v-if="form.errors.cpf" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.cpf }}</p>
                </div>
                <template v-if="showPhone && showCpf">
                    <div class="relative sm:col-span-1" data-checkout="field-phone">
                        <label for="checkout-phone-both" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.phone') }}</label>
                        <div :class="phoneWrapperClass">
                            <div class="flex h-full w-[4.5rem] shrink-0 items-center">
                                <CheckoutDropdown
                                    v-model:open="phoneCountryOpen"
                                    :aria-label="t('checkout.country_code_label')"
                                    align="left"
                                    teleport
                                    class="h-full w-full"
                                >
                                    <template #trigger>
                                        <div
                                            class="flex min-w-0 items-center gap-2 self-stretch rounded-l-xl border-0 bg-transparent py-3.5 pl-3 pr-2 text-sm font-medium text-gray-700"
                                        >
                                            <img
                                                :src="flagImgUrl(currentCountry)"
                                                :alt="''"
                                                class="h-4 w-6 shrink-0 object-contain"
                                                width="24"
                                                height="18"
                                            />
                                            <span class="shrink-0">+{{ form.country_code }}</span>
                                        </div>
                                    </template>
                                    <button
                                        v-for="c in countryCodes"
                                        :key="c.code"
                                        type="button"
                                        role="option"
                                        class="flex w-full items-center gap-3 px-4 py-2.5 text-left text-sm transition hover:bg-gray-50"
                                        :class="form.country_code === c.code ? 'bg-gray-50 font-medium text-gray-900' : 'text-gray-700'"
                                        @click="selectPhoneCountry(c)"
                                    >
                                        <img
                                            :src="flagImgUrl(c.country)"
                                            :alt="''"
                                            class="h-4 w-6 shrink-0 object-contain"
                                            width="24"
                                            height="18"
                                        />
                                        <span class="min-w-0 flex-1">{{ c.label }}</span>
                                        <span class="shrink-0 text-gray-500">+{{ c.code }}</span>
                                        <Check v-if="form.country_code === c.code" class="h-4 w-4 shrink-0 text-gray-500" />
                                    </button>
                                </CheckoutDropdown>
                            </div>
                            <input
                                id="checkout-phone-both"
                                :value="phoneDisplay"
                                type="text"
                                inputmode="tel"
                                :class="phoneInputClass"
                                :placeholder="form.country_code === '55' ? t('checkout.phone_placeholder_br') : t('checkout.phone_placeholder_other')"
                                @input="onPhoneInput"
                            />
                        </div>
                        <p v-if="form.errors.phone" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.phone }}</p>
                    </div>
                    <div class="relative sm:col-span-1" data-checkout="field-cpf">
                        <label for="checkout-cpf-both" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.cpf') }}</label>
                        <div class="relative">
                            <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                                <CreditCard class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <input
                                id="checkout-cpf-both"
                                :value="cpfDisplay"
                                type="text"
                                inputmode="numeric"
                                autocomplete="off"
                                :required="showCpf"
                                :class="inputClassWithIcon"
                                :placeholder="t('checkout.cpf_placeholder')"
                                maxlength="14"
                                @input="onCpfInput"
                            />
                        </div>
                        <p v-if="form.errors.cpf" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.cpf }}</p>
                    </div>
                </template>
            </div>
            <div v-else class="space-y-4" data-checkout="form-collapsed-summary">
                <div class="rounded-xl border-2 border-gray-100 bg-gray-50/80 p-4 space-y-2.5" data-checkout="form-data-summary">
                    <p v-if="showName" class="flex justify-between gap-2 text-sm">
                        <span class="text-gray-600">{{ t('checkout.name') }}</span>
                        <span class="font-medium text-gray-900 text-right">{{ form.name || '–' }}</span>
                    </p>
                    <p class="flex justify-between gap-2 text-sm">
                        <span class="text-gray-600">{{ t('checkout.email') }}</span>
                        <span class="font-medium text-gray-900 text-right break-all">{{ form.email }}</span>
                    </p>
                    <p v-if="showPhone" class="flex justify-between gap-2 text-sm">
                        <span class="text-gray-600">{{ t('checkout.phone') }}</span>
                        <span class="font-medium text-gray-900 text-right">{{ phoneDisplay || '–' }}</span>
                    </p>
                    <p v-if="showCpf" class="flex justify-between gap-2 text-sm">
                        <span class="text-gray-600">{{ t('checkout.cpf') }}</span>
                        <span class="font-medium text-gray-900 text-right">{{ cpfDisplay || '–' }}</span>
                    </p>
                </div>
                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3 py-2 text-xs font-medium text-gray-600 transition hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2"
                    data-checkout="form-edit-dados"
                    @click="showEditForm = true"
                >
                    <Pencil class="h-3.5 w-3.5" />
                    {{ t('checkout.editar_dados') }}
                </button>
            </div>
            <div v-if="showCouponField" data-checkout="field-coupon">
                <label for="checkout-coupon" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.coupon_label') }}</label>
                <div class="relative">
                    <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                        <Tag class="h-5 w-5" aria-hidden="true" />
                    </span>
                    <input
                        id="checkout-coupon"
                        v-model="form.coupon_code"
                        type="text"
                        :class="inputClassWithIcon"
                        :placeholder="t('checkout.coupon_placeholder')"
                        autocomplete="off"
                    />
                </div>
                <p v-if="couponValidationError || form.errors.coupon_code" class="mt-1.5 text-sm font-medium text-red-600">
                    {{ couponValidationError || form.errors.coupon_code }}
                </p>
                <p v-if="couponValidating" class="mt-1.5 text-sm text-gray-500">{{ t('checkout.validating_coupon') }}</p>
            </div>

            <!-- Você pode gostar (order bumps): abaixo dos dados, antes da forma de pagamento -->
            <CheckoutOrderBumps
                v-if="orderBumps && orderBumps.length"
                :order-bumps="orderBumps"
                :selected-ids="orderBumpIds"
                :primary-color="primaryColor"
                :order-bump-color="orderBumpColor"
                :t="t"
                :format-price="formatPrice"
                :price-in-currency="priceInCurrency"
                :display-currency="displayCurrency"
                class="mt-8"
                @update:selected-ids="emit('update:orderBumpIds', $event)"
            />

            <!-- Endereço de entrega (produto físico) — antes da forma de pagamento -->
            <div
                v-if="showDeliveryAddressBlock"
                class="mt-8 space-y-4 rounded-xl border-2 border-emerald-100 bg-emerald-50/40 p-4"
                data-checkout="form-delivery-address"
            >
                <div class="flex items-center gap-2 text-gray-700">
                    <MapPin class="h-5 w-5 shrink-0 text-emerald-600" aria-hidden="true" />
                    <span class="text-sm font-medium">Endereço de entrega</span>
                </div>
                <div class="text-sm text-gray-600">
                    <p v-if="shippingQuoteLoading">Calculando frete…</p>
                    <p v-else-if="shippingQuoteError" class="font-medium text-red-600">{{ shippingQuoteError }}</p>
                    <p v-else-if="shippingAmountLocal > 0">
                        Frete: <strong>{{ formatPrice(shippingAmountLocal, 'BRL') }}</strong>
                        <span v-if="shippingDeliveryHint" class="block text-xs text-gray-500">{{ shippingDeliveryHint }}</span>
                    </p>
                    <p v-else class="text-xs text-gray-500">Informe o CEP para calcular o frete.</p>
                </div>
                <div v-if="!boletoAddressFetched" class="flex flex-col gap-2 sm:flex-row sm:items-end sm:gap-2">
                    <div class="min-w-0 flex-1">
                        <label for="checkout-delivery-cep" class="mb-2 block text-sm font-medium text-gray-700">CEP</label>
                        <div class="relative">
                            <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                                <MapPin class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <input
                                id="checkout-delivery-cep"
                                :value="form.address_zipcode"
                                type="text"
                                inputmode="numeric"
                                maxlength="9"
                                :class="inputClassWithIcon"
                                placeholder="00000-000"
                                @input="onAddressCepInput"
                                @blur="fetchAddressByCep"
                            />
                        </div>
                        <p v-if="form.errors.address_zipcode" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.address_zipcode }}</p>
                        <p v-else-if="addressCepError" class="mt-1.5 text-sm font-medium text-red-600">{{ addressCepError }}</p>
                    </div>
                    <button
                        type="button"
                        :disabled="addressCepLoading || (form.address_zipcode || '').replace(/\D/g, '').length < 8"
                        class="shrink-0 self-start rounded-xl border-2 border-gray-200 bg-white px-4 py-3 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:opacity-50 sm:h-[3.25rem] sm:self-end"
                        @click="fetchAddressByCep"
                    >
                        <Loader2 v-if="addressCepLoading" class="h-5 w-5 animate-spin" />
                        <span v-else>{{ t('checkout.endereco_boleto_buscar') }}</span>
                    </button>
                </div>
                <div v-if="!boletoAddressFetched" class="pt-1">
                    <button
                        type="button"
                        class="text-xs font-medium text-gray-600 underline decoration-gray-300 underline-offset-2 hover:text-gray-800"
                        @click="boletoManualAddress = !boletoManualAddress"
                    >
                        {{ boletoManualAddress ? 'Ocultar preenchimento manual' : 'Preencher endereço manualmente' }}
                    </button>
                </div>
                <div v-if="!boletoAddressFetched && boletoManualAddress" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="mb-2 block text-sm font-medium text-gray-700">Rua</label>
                        <input v-model="form.address_street" type="text" :class="inputClass" placeholder="Rua" />
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">Número</label>
                        <input v-model="form.address_number" type="text" :class="inputClass" placeholder="Nº" />
                        <p v-if="form.errors.address_number" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.address_number }}</p>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">Complemento</label>
                        <input v-model="form.address_complement" type="text" :class="inputClass" placeholder="Apto, bloco…" />
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">Bairro</label>
                        <input v-model="form.address_neighborhood" type="text" :class="inputClass" placeholder="Bairro" />
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">Cidade</label>
                        <input v-model="form.address_city" type="text" :class="inputClass" placeholder="Cidade" />
                    </div>
                    <div class="max-w-[12rem]">
                        <label class="mb-2 block text-sm font-medium text-gray-700">UF</label>
                        <input v-model="form.address_state" type="text" maxlength="2" :class="inputClass" placeholder="UF" />
                    </div>
                    <p v-if="form.errors.address_street || form.errors.address_neighborhood || form.errors.address_city || form.errors.address_state" class="sm:col-span-2 text-sm font-medium text-red-600">
                        {{ form.errors.address_street || form.errors.address_neighborhood || form.errors.address_city || form.errors.address_state }}
                    </p>
                </div>
                <template v-else>
                    <p class="text-xs font-medium text-gray-500">
                        {{ [form.address_street, form.address_neighborhood, [form.address_city, form.address_state].filter(Boolean).join(' - ')].filter(Boolean).join(', ') }}
                    </p>
                    <div class="max-w-[12rem]">
                        <label for="checkout-delivery-number" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.endereco_boleto_numero') }}</label>
                        <input
                            id="checkout-delivery-number"
                            v-model="form.address_number"
                            type="text"
                            :class="inputClassWithIcon"
                            placeholder="Nº"
                        />
                        <p v-if="form.errors.address_number" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.address_number }}</p>
                    </div>
                    <div class="max-w-md">
                        <label class="mb-2 block text-sm font-medium text-gray-700">Complemento</label>
                        <input v-model="form.address_complement" type="text" :class="inputClass" placeholder="Apto, bloco… (opcional)" />
                    </div>
                    <p v-if="form.errors.address_street || form.errors.address_neighborhood || form.errors.address_city || form.errors.address_state" class="text-sm font-medium text-red-600">
                        {{ form.errors.address_street || form.errors.address_neighborhood || form.errors.address_city || form.errors.address_state }}
                    </p>
                </template>
            </div>

            <!-- Forma de pagamento (componentes por gateway em gateways/<slug>/) -->
            <CheckoutPaymentMethods
                v-model="form.payment_method"
                :available-payment-methods="checkoutPaymentMethodsForDevice"
                :primary-color="primaryColor"
                :t="t"
            />
            <div
                v-if="isLinaOpenxPixAuto && linaPixAutoParticipants.length > 1"
                class="mt-3 space-y-2"
            >
                <label for="lina-pix-auto-bank" class="block text-sm font-medium text-gray-700">Banco para autorizar o PIX automático</label>
                <select
                    id="lina-pix-auto-bank"
                    v-model="linaBankKey"
                    :class="inputClass"
                >
                    <option value="" disabled>Selecione o banco</option>
                    <option
                        v-for="bank in linaPixAutoParticipants"
                        :key="bank.organisation_id + ':' + bank.authorisation_server_id"
                        :value="bank.organisation_id + '|' + bank.authorisation_server_id"
                    >
                        {{ bank.name }}
                    </option>
                </select>
            </div>
            <p
                v-else-if="isLinaOpenxPixAuto && linaPixAutoParticipants.length === 0"
                class="mt-3 text-sm font-medium text-amber-700"
            >
                Não foi possível carregar os bancos para o PIX automático. Recarregue a página e tente novamente.
            </p>
            <p v-if="form.errors.payment_method" class="text-sm font-medium text-red-600">{{ form.errors.payment_method }}</p>

            <!-- Formulário de cartão (Stripe Elements ou campos Efí) -->
            <div
                v-if="isCardPaymentFamily"
                :class="
                    isCajupayCardOnly
                        ? 'space-y-2'
                        : 'space-y-4 rounded-xl border-2 border-gray-100 bg-gray-50/50 p-4'
                "
                data-checkout="form-card-panel"
            >
                <div
                    v-if="!isCajupayCardOnly"
                    class="flex items-center gap-2 text-gray-700"
                >
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center">
                        <img
                            v-if="form.payment_method === 'apple_pay'"
                            src="/images/gateways/apple.png"
                            alt=""
                            class="h-6 w-6 object-contain"
                        />
                        <img
                            v-else-if="form.payment_method === 'google_pay'"
                            src="/images/gateways/gpay.png"
                            alt=""
                            class="h-6 w-6 object-contain"
                        />
                        <img v-else src="/images/gateways/card.png" alt="" class="h-6 w-6 object-contain" />
                    </span>
                    <span class="text-sm font-medium">{{
                        form.payment_method === 'apple_pay'
                            ? 'Apple Pay'
                            : form.payment_method === 'google_pay'
                              ? 'Google Pay'
                              : t('checkout.dados_cartao') || 'Dados do cartão'
                    }}</span>
                </div>
                <p v-if="cardFormError" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm font-medium text-red-700" role="alert">
                    {{ cardFormError }}
                </p>
                <div v-if="isStripeWallet" class="space-y-3">
                    <p
                        v-if="!cardStripePublishableKey?.trim()"
                        class="rounded-xl border-2 border-amber-200 bg-amber-50/80 px-4 py-3 text-sm font-medium text-amber-800"
                    >
                        Configure a Publishable Key da Stripe nas credenciais do gateway.
                    </p>
                    <p v-else-if="stripeWalletMessage" class="text-sm text-gray-600">{{ stripeWalletMessage }}</p>
                    <div ref="stripeWalletRef" class="min-h-[48px]" />
                </div>
                <!-- Mercado Pago: Card Payment Brick -->
                <div v-else-if="isCardGatewayMercadopago" class="min-h-[280px]">
                    <p v-if="!cardMercadopagoPublicKey?.trim()" class="rounded-xl border-2 border-amber-200 bg-amber-50/80 px-4 py-3 text-sm font-medium text-amber-800">
                        Configure a Public Key do Mercado Pago nas credenciais do gateway (cartão).
                    </p>
                    <p v-else-if="mercadopagoBrickError" class="rounded-xl border-2 border-red-200 bg-red-50/80 px-4 py-3 text-sm font-medium text-red-700" role="alert">
                        {{ mercadopagoBrickError }}
                    </p>
                    <div v-else ref="mercadopagoBrickContainer" class="min-h-[280px]">
                        <div id="cardPaymentBrick_container" class="min-h-[260px]" />
                    </div>
                </div>
                <!-- Asaas: 2 etapas (cartão + endereço com CEP) -->
                <div v-else-if="isCardGatewayAsaas" class="space-y-4">
                    <AsaasCard
                        :method="checkoutPaymentMethodsForDevice.find((m) => m.id === 'card') || { id: 'card', label: t('checkout.method_card') || 'Cartão' }"
                        :selected="true"
                        :primary-color="primaryColor"
                        :card-data="asaasCardData"
                        :address-data="asaasAddressData"
                        :step="asaasCardStep"
                        :format-price="formatPrice"
                        :price-in-currency="priceInCurrency"
                        :display-currency="displayCurrency"
                        :card-installments-enabled="cardInstallmentsEnabled && effectiveCardMaxInstallments > 1"
                        :card-max-installments="effectiveCardMaxInstallments"
                        :checkout-total-brl="checkoutTotalBrl"
                        :t="t"
                        @update:cardData="asaasCardData = $event"
                        @update:addressData="asaasAddressData = $event"
                        @update:step="asaasCardStep = $event"
                    />
                </div>
                <!-- Stripe: Card Element (dados do cartão não passam pelo nosso servidor) -->
                <template v-else-if="isCardGatewayStripe">
                    <div class="relative sm:col-span-2">
                        <label for="card-holder-stripe" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.card_holder') || 'Nome no cartão' }}</label>
                        <div class="relative">
                            <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                                <User class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <input
                                id="card-holder-stripe"
                                v-model="cardHolderName"
                                type="text"
                                autocomplete="cc-name"
                                :class="inputClassWithIcon"
                                :placeholder="t('checkout.card_holder_placeholder') || 'Como está impresso no cartão'"
                            />
                        </div>
                    </div>
                    <div ref="stripeCardRef" class="rounded-xl border-2 border-gray-100 bg-white px-4 py-3 min-h-[3.25rem]" />
                </template>
                <!-- Pagar.me: mesmo layout do cartão Efí (validade + CVV na barra ao lado do PAN mascarado); form="" + tokenizecard -->
                <div v-else-if="isCardGatewayPagarme" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <p v-if="!cardPagarmePublicKey" class="sm:col-span-2 rounded-xl border-2 border-amber-200 bg-amber-50/80 px-4 py-3 text-sm font-medium text-amber-800">
                        Configure a Public Key (pk_...) da Pagar.me nas credenciais do gateway.
                    </p>
                    <template v-else>
                        <div class="relative sm:col-span-2">
                            <label for="card-holder-pagarme" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.card_holder') || 'Nome no cartão' }}</label>
                            <div class="relative">
                                <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                                    <User class="h-5 w-5" aria-hidden="true" />
                                </span>
                                <input
                                    id="card-holder-pagarme"
                                    v-model="cardHolderName"
                                    type="text"
                                    autocomplete="cc-name"
                                    :form="pagarmeTokenizeFormId"
                                    data-pagarmecheckout-element="holder_name"
                                    name="pagarme_holder_name"
                                    :class="inputClassWithIcon"
                                    :placeholder="t('checkout.card_holder_placeholder') || 'Como está impresso no cartão'"
                                />
                            </div>
                        </div>
                        <div class="relative sm:col-span-2">
                            <label for="card-number-pagarme" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.card_pan_placeholder') || t('checkout.card_number') || 'Número do cartão' }}</label>
                            <div class="flex flex-nowrap items-stretch overflow-hidden rounded-xl border-2 border-gray-100 bg-gray-50/80 transition focus-within:border-gray-200 focus-within:bg-white focus-within:ring-2 focus-within:ring-offset-0">
                                <span class="pointer-events-none flex h-full min-h-[3.25rem] w-10 shrink-0 items-center justify-center text-gray-400">
                                    <img
                                        :src="cardBrandImage"
                                        alt=""
                                        class="block h-5 w-5 flex-shrink-0 object-contain self-center"
                                        aria-hidden="true"
                                        @error="(e) => { const el = e.target; if (!el.src || !el.src.endsWith('card.png')) { el.onerror = null; el.src = '/images/gateways/card.png'; } }"
                                    />
                                </span>
                                <template v-if="!cardNumberComplete || showFullCardNumber">
                                    <input
                                        id="card-number-pagarme"
                                        ref="cardNumberInput"
                                        :value="cardNumberDisplay"
                                        type="text"
                                        inputmode="numeric"
                                        autocomplete="cc-number"
                                        maxlength="23"
                                        class="min-w-0 flex-1 border-0 bg-transparent py-3.5 pr-4 pl-2 text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0"
                                        :placeholder="t('checkout.card_pan_placeholder') || t('checkout.card_number') || 'Número do cartão'"
                                        @input="onCardNumberInput"
                                        @blur="onCardNumberBlur"
                                    />
                                </template>
                                <template v-else>
                                    <button
                                        type="button"
                                        class="min-w-0 flex-1 cursor-pointer py-3.5 pl-2 text-left text-base font-medium tabular-nums text-gray-700 hover:text-gray-900 focus:outline-none focus:ring-0"
                                        :title="t('checkout.click_to_edit') || 'Clique para editar o número'"
                                        @click="reopenCardNumberEdit"
                                    >
                                        {{ cardNumberMasked }}
                                    </button>
                                    <div class="flex shrink-0 items-center gap-1.5 pr-3">
                                        <input
                                            id="card-exp-month-pagarme"
                                            ref="cardExpMonthInput"
                                            type="text"
                                            inputmode="numeric"
                                            :form="pagarmeTokenizeFormId"
                                            data-pagarmecheckout-element="exp_month"
                                            name="pagarme_exp_month"
                                            class="w-9 border-0 bg-transparent py-3.5 px-0 text-center text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0"
                                            placeholder="MM"
                                            maxlength="2"
                                            :value="cardExpMonth"
                                            @input="(e) => onCardExpInput(e, 'month')"
                                        />
                                        <span class="text-gray-300 text-sm">/</span>
                                        <input
                                            id="card-exp-year-pagarme"
                                            ref="cardExpYearInput"
                                            type="text"
                                            inputmode="numeric"
                                            :form="pagarmeTokenizeFormId"
                                            data-pagarmecheckout-element="exp_year"
                                            name="pagarme_exp_year"
                                            class="w-9 border-0 bg-transparent py-3.5 px-0 text-center text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0"
                                            placeholder="AA"
                                            maxlength="4"
                                            :value="cardExpYear"
                                            @input="(e) => onCardExpInput(e, 'year')"
                                        />
                                        <input
                                            id="card-cvv-pagarme"
                                            ref="cardCvvInput"
                                            :value="cardCvv"
                                            type="text"
                                            inputmode="numeric"
                                            autocomplete="cc-csc"
                                            maxlength="4"
                                            :form="pagarmeTokenizeFormId"
                                            data-pagarmecheckout-element="cvv"
                                            name="pagarme_cvv"
                                            class="w-11 border-0 bg-transparent py-3.5 px-0 text-center text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0"
                                            placeholder="CVV"
                                            @input="onCardCvvInput"
                                        />
                                    </div>
                                </template>
                            </div>
                            <input
                                type="text"
                                readonly
                                tabindex="-1"
                                autocomplete="off"
                                :value="cardNumberDigits"
                                :form="pagarmeTokenizeFormId"
                                data-pagarmecheckout-element="number"
                                name="pagarme_number"
                                class="absolute left-0 top-full h-px w-px overflow-hidden border-0 p-0 opacity-0"
                                aria-hidden="true"
                            />
                        </div>
                    </template>
                </div>
                <!-- Cartão / Apple Pay / Google Pay (CajuPay SDK, draft session — referência) -->
                <div v-else-if="isCajuPaySdkFlow" class="space-y-2">
                    <p v-if="cajupayError" class="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm font-medium text-red-700" role="alert">
                        {{ cajupayError }}
                    </p>
                    <div
                        class="rounded-xl border-2 border-gray-100 bg-white px-4"
                        :class="form.payment_method === 'card' ? 'py-2' : 'py-3'"
                    >
                        <CajuPaySdkMount
                            ref="cajupayMountRef"
                            :payment-method="form.payment_method"
                            :session-token="cajupaySessionToken"
                            :api-base-url="cajupaySdkBaseUrl"
                            :initial-payer="cajuPayPayer"
                            :locale="(checkoutLocale || '').replace('_', '-')"
                            :before-wallet-prime="beforeCajuPayWalletPrime"
                            container-id="cajupay-method"
                        />
                        <div
                            v-if="!cajupaySessionToken && (cajupaySessionLoading || cajupayMissingFieldsHint)"
                            class="mt-2 flex items-center gap-2 text-sm text-gray-600"
                        >
                            <Loader2 v-if="cajupaySessionLoading" class="h-4 w-4 shrink-0 animate-spin text-gray-500" />
                            <AlertCircle v-else class="h-4 w-4 shrink-0 text-gray-500" />
                            <span>
                                {{
                                    cajupaySessionLoading
                                        ? 'Inicializando pagamento seguro…'
                                        : cajupayMissingFieldsHint
                                }}
                            </span>
                        </div>
                    </div>
                    <p v-if="cajupayPolling" class="text-xs text-gray-500">Aguardando confirmação do pagamento…</p>
                    <button
                        v-if="isCajuPayWalletSdk"
                        type="button"
                        class="mt-1 w-full text-center text-xs font-medium text-gray-500 underline decoration-gray-400 hover:text-gray-700"
                        @click="submitCajuPaySdkFlow(form.payment_method)"
                    >
                        Pagamento não concluiu? Tentar novamente
                    </button>
                    <p
                        v-if="hidePrimarySubmitForCajupayWallet && cardTokenizing && !cardApproved"
                        class="text-sm text-gray-500"
                    >
                        Aguardando confirmação do pagamento…
                    </p>
                </div>
                <!-- Efí / Cielo: campos manuais (Cielo tokeniza via Silent Order Post, sem PAN no backend) -->
                <div v-else-if="isCardGatewayEfi || isCardGatewayCielo || isCardGatewayPagbank" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <p v-if="isCardGatewayPagbank && !cardPagbankPublicKey" class="sm:col-span-2 rounded-xl border-2 border-amber-200 bg-amber-50/80 px-4 py-3 text-sm font-medium text-amber-800">
                        Configure a chave pública do cartão nas credenciais da PagBank.
                    </p>
                    <template v-else>
                    <template v-if="isCardGatewayCielo">
                        <input type="hidden" class="bp-sop-cardholdername" :value="formatCieloSopHolderName(cardHolderName || form.name)" />
                        <input type="hidden" class="bp-sop-cardnumber" :value="cardNumberDigits" />
                        <input type="hidden" class="bp-sop-cardexpirationdate" :value="cieloExpirationDate" />
                        <input type="hidden" class="bp-sop-cardcvv bp-sop-cardcvvc" :value="cardCvv" />
                        <input type="hidden" class="bp-sop-cardtype" value="creditCard" />
                    </template>
                    <div class="relative sm:col-span-2">
                        <label for="card-holder" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.card_holder') || 'Nome no cartão' }}</label>
                        <div class="relative">
                            <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                                <User class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <input
                                id="card-holder"
                                v-model="cardHolderName"
                                type="text"
                                autocomplete="cc-name"
                                :class="inputClassWithIcon"
                                :placeholder="t('checkout.card_holder_placeholder') || 'Como está impresso no cartão'"
                            />
                        </div>
                    </div>
                    <div class="relative sm:col-span-2">
                        <label for="card-number" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.card_pan_placeholder') || t('checkout.card_number') || 'Número do cartão' }}</label>
                        <div class="flex flex-nowrap items-stretch overflow-hidden rounded-xl border-2 border-gray-100 bg-gray-50/80 transition focus-within:border-gray-200 focus-within:bg-white focus-within:ring-2 focus-within:ring-offset-0">
                            <span class="pointer-events-none flex h-full min-h-[3.25rem] w-10 shrink-0 items-center justify-center text-gray-400">
                                <img
                                    :src="cardBrandImage"
                                    alt=""
                                    class="block h-5 w-5 flex-shrink-0 object-contain self-center"
                                    aria-hidden="true"
                                    @error="(e) => { const el = e.target; if (!el.src || !el.src.endsWith('card.png')) { el.onerror = null; el.src = '/images/gateways/card.png'; } }"
                                />
                            </span>
                            <template v-if="!cardNumberComplete || showFullCardNumber">
                                <input
                                    id="card-number"
                                    ref="cardNumberInput"
                                    :value="cardNumberDisplay"
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="cc-number"
                                    maxlength="19"
                                    class="min-w-0 flex-1 border-0 bg-transparent py-3.5 pr-4 pl-2 text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0"
                                    :placeholder="t('checkout.card_pan_placeholder') || t('checkout.card_number') || 'Número do cartão'"
                                    @input="onCardNumberInput"
                                    @blur="onCardNumberBlur"
                                />
                            </template>
                            <template v-else>
                                <button
                                    type="button"
                                    class="min-w-0 flex-1 cursor-pointer py-3.5 pl-2 text-left text-base font-medium tabular-nums text-gray-700 hover:text-gray-900 focus:outline-none focus:ring-0"
                                    :title="t('checkout.click_to_edit') || 'Clique para editar o número'"
                                    @click="reopenCardNumberEdit"
                                >
                                    {{ cardNumberMasked }}
                                </button>
                                <div class="flex shrink-0 items-center gap-1.5 pr-3">
                                    <input
                                        id="card-exp-month"
                                        ref="cardExpMonthInput"
                                        type="text"
                                        inputmode="numeric"
                                        class="w-9 border-0 bg-transparent py-3.5 px-0 text-center text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0"
                                        placeholder="MM"
                                        maxlength="2"
                                        :value="cardExpMonth"
                                        @input="(e) => onCardExpInput(e, 'month')"
                                    />
                                    <span class="text-gray-300 text-sm">/</span>
                                    <input
                                        id="card-exp-year"
                                        ref="cardExpYearInput"
                                        type="text"
                                        inputmode="numeric"
                                        class="w-9 border-0 bg-transparent py-3.5 px-0 text-center text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0"
                                        placeholder="AA"
                                        maxlength="4"
                                        :value="cardExpYear"
                                        @input="(e) => onCardExpInput(e, 'year')"
                                    />
                                    <input
                                        id="card-cvv"
                                        ref="cardCvvInput"
                                        :value="cardCvv"
                                        type="text"
                                        inputmode="numeric"
                                        autocomplete="cc-csc"
                                        :maxlength="isCardGatewayPagbank ? 4 : 3"
                                        class="w-11 border-0 bg-transparent py-3.5 px-0 text-center text-base font-medium text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-0"
                                        placeholder="CVV"
                                        @input="onCardCvvInput"
                                    />
                                </div>
                            </template>
                        </div>
                    </div>
                    </template>
                </div>
                <!-- Parcelas (Pagar.me, Efí e Cielo; Stripe/MP/Asaas/CajuPay têm UI própria) -->
                <div
                    v-if="showInstallmentsSelect"
                    class="mt-4"
                    data-checkout="form-installments"
                >
                    <label for="installments-select" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.installments') }}</label>
                    <select
                        id="installments-select"
                        v-model.number="selectedInstallments"
                        class="w-full rounded-xl border-2 border-gray-200 bg-white px-4 py-3 text-base font-medium text-gray-900 shadow-sm transition focus:outline-none focus:ring-2 focus:ring-offset-1"
                        :style="{ '--tw-ring-color': primaryColor }"
                    >
                        <option
                            v-for="n in effectiveCardMaxInstallments"
                            :key="n"
                            :value="n"
                        >
                            {{ installmentOptionLabel(n) }}
                        </option>
                    </select>
                </div>
            </div>

            <!-- Endereço para boleto ou cartão Pagar.me (billing address na API) -->
            <div
                v-if="showBillingAddressBlock"
                class="space-y-4 rounded-xl border-2 border-gray-100 bg-gray-50/50 p-4"
                data-checkout="form-billing-address"
            >
                <div class="flex items-center gap-2 text-gray-700">
                    <MapPin class="h-5 w-5 shrink-0 text-gray-500" aria-hidden="true" />
                    <span class="text-sm font-medium">
                        {{ ['card', 'apple_pay', 'google_pay'].includes(form.payment_method)
                            ? tf('checkout.endereco_cobranca', 'Endereço de cobrança')
                            : tf('checkout.endereco_boleto', 'Endereço') }}
                    </span>
                </div>
                <div v-if="props.requiresShipping" class="text-sm text-gray-600">
                    <p v-if="shippingQuoteLoading">Calculando frete…</p>
                    <p v-else-if="shippingQuoteError" class="font-medium text-red-600">{{ shippingQuoteError }}</p>
                    <p v-else-if="shippingAmountLocal > 0">
                        Frete: <strong>{{ formatPrice(shippingAmountLocal, 'BRL') }}</strong>
                        <span v-if="shippingDeliveryHint" class="block text-xs text-gray-500">{{ shippingDeliveryHint }}</span>
                    </p>
                </div>
                <!-- 1) Só CEP + Buscar -->
                <div v-if="!boletoAddressFetched" class="flex flex-col gap-2 sm:flex-row sm:items-end sm:gap-2">
                    <div class="min-w-0 flex-1">
                        <label for="checkout-address-cep" class="mb-2 block text-sm font-medium text-gray-700">
                            {{ ['card', 'apple_pay', 'google_pay'].includes(form.payment_method) ? 'CEP' : t('checkout.endereco_boleto_cep') }}
                        </label>
                        <div class="relative">
                            <span class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-gray-400">
                                <MapPin class="h-5 w-5" aria-hidden="true" />
                            </span>
                            <input
                                id="checkout-address-cep"
                                :value="form.address_zipcode"
                                type="text"
                                inputmode="numeric"
                                maxlength="9"
                                :class="inputClassWithIcon"
                                placeholder="00000-000"
                                @input="onAddressCepInput"
                                @blur="fetchAddressByCep"
                            />
                        </div>
                        <p v-if="form.errors.address_zipcode" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.address_zipcode }}</p>
                        <p v-else-if="addressCepError" class="mt-1.5 text-sm font-medium text-red-600">{{ addressCepError }}</p>
                    </div>
                    <button
                        type="button"
                        :disabled="addressCepLoading || (form.address_zipcode || '').replace(/\\D/g, '').length < 8"
                        class="shrink-0 self-start rounded-xl border-2 border-gray-200 bg-white px-4 py-3 text-sm font-medium text-gray-700 transition hover:bg-gray-50 disabled:opacity-50 sm:h-[3.25rem] sm:self-end"
                        @click="fetchAddressByCep"
                    >
                        <Loader2 v-if="addressCepLoading" class="h-5 w-5 animate-spin" />
                        <span v-else>{{ t('checkout.endereco_boleto_buscar') }}</span>
                    </button>
                </div>
                <div v-if="!boletoAddressFetched" class="pt-1">
                    <button
                        type="button"
                        class="text-xs font-medium text-gray-600 underline decoration-gray-300 underline-offset-2 hover:text-gray-800"
                        @click="boletoManualAddress = !boletoManualAddress"
                    >
                        {{ boletoManualAddress ? 'Ocultar preenchimento manual' : 'Preencher endereço manualmente' }}
                    </button>
                </div>

                <!-- fallback manual quando CEP falhar -->
                <div v-if="!boletoAddressFetched && boletoManualAddress" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="mb-2 block text-sm font-medium text-gray-700">Rua</label>
                        <input v-model="form.address_street" type="text" :class="inputClass" placeholder="Rua" />
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">Número</label>
                        <input v-model="form.address_number" type="text" :class="inputClass" placeholder="Nº" />
                        <p v-if="form.errors.address_number" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.address_number }}</p>
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">Bairro</label>
                        <input v-model="form.address_neighborhood" type="text" :class="inputClass" placeholder="Bairro" />
                    </div>
                    <div>
                        <label class="mb-2 block text-sm font-medium text-gray-700">Cidade</label>
                        <input v-model="form.address_city" type="text" :class="inputClass" placeholder="Cidade" />
                    </div>
                    <div class="max-w-[12rem]">
                        <label class="mb-2 block text-sm font-medium text-gray-700">UF</label>
                        <input v-model="form.address_state" type="text" maxlength="2" :class="inputClass" placeholder="UF" />
                    </div>
                    <p v-if="form.errors.address_street || form.errors.address_neighborhood || form.errors.address_city || form.errors.address_state" class="sm:col-span-2 text-sm font-medium text-red-600">
                        {{ form.errors.address_street || form.errors.address_neighborhood || form.errors.address_city || form.errors.address_state }}
                    </p>
                </div>

                <!-- 2) Após buscar: endereço em texto + campo Número -->
                <template v-else>
                    <p class="text-xs font-medium text-gray-500">
                        {{ [form.address_street, form.address_neighborhood, [form.address_city, form.address_state].filter(Boolean).join(' - ')].filter(Boolean).join(', ') }}
                    </p>
                    <div class="max-w-[12rem]">
                        <label for="checkout-address-number" class="mb-2 block text-sm font-medium text-gray-700">{{ t('checkout.endereco_boleto_numero') }}</label>
                        <input
                            id="checkout-address-number"
                            v-model="form.address_number"
                            type="text"
                            :class="inputClassWithIcon"
                            placeholder="Nº"
                        />
                        <p v-if="form.errors.address_number" class="mt-1.5 text-sm font-medium text-red-600">{{ form.errors.address_number }}</p>
                    </div>
                    <p v-if="form.errors.address_street || form.errors.address_neighborhood || form.errors.address_city || form.errors.address_state" class="text-sm font-medium text-red-600">
                        {{ form.errors.address_street || form.errors.address_neighborhood || form.errors.address_city || form.errors.address_state }}
                    </p>
                </template>
            </div>

            <p v-if="form.errors.product_id" class="text-sm font-medium text-red-600">{{ form.errors.product_id }}</p>
            <p v-if="form.errors.payment_method" class="mb-2 text-sm font-medium text-red-600" role="alert">
                {{ form.errors.payment_method }}
            </p>
            <div v-if="turnstileActive" class="mb-3">
                <CheckoutTurnstile
                    ref="turnstileRef"
                    :site-key="turnstile?.site_key || ''"
                    v-model="turnstileToken"
                />
            </div>
            <div v-if="$slots['before-submit']" class="lg:hidden" data-checkout="form-purchase-summary-slot">
                <slot name="before-submit" />
            </div>
            <button
                v-if="(!isCardPaymentFamily || !isCardGatewayMercadopago) && !hidePrimarySubmitForCajupayWallet && !hidePrimarySubmitForStripeWallet && !hidePrimarySubmitForPaypal"
                type="submit"
                data-checkout="form-submit"
                class="flex w-full items-center justify-center gap-2 rounded-xl px-6 py-4 text-base font-semibold text-white shadow-lg shadow-black/10 transition hover:opacity-95 focus:outline-none focus:ring-2 focus:ring-offset-2 disabled:opacity-70"
                :class="{ '!mt-2': isCajuPaySdkFlow && form.payment_method === 'card' }"
                :style="{ backgroundColor: primaryColor }"
                :disabled="form.processing || cardTokenizing || cardApproved"
            >
                <Loader2 v-if="form.processing || cardTokenizing" class="h-5 w-5 animate-spin" />
                <Check v-else-if="cardApproved" class="h-5 w-5" />
                <ScanQrCode v-else-if="form.payment_method === 'pix' || form.payment_method === 'pix_auto'" class="h-5 w-5" />
                <CreditCard v-else-if="form.payment_method === 'card'" class="h-5 w-5" />
                <img
                    v-else-if="form.payment_method === 'apple_pay'"
                    src="/images/gateways/apple.png"
                    alt=""
                    class="h-5 w-5 object-contain"
                />
                <img
                    v-else-if="form.payment_method === 'google_pay'"
                    src="/images/gateways/gpay.png"
                    alt=""
                    class="h-5 w-5 object-contain"
                />
                <FileText v-else-if="form.payment_method === 'boleto'" class="h-5 w-5" />
                <ShoppingBag v-else class="h-5 w-5" />
                {{ cardApproved ? 'Aprovado!' : (form.processing || cardTokenizing) ? t('checkout.processing') : primarySubmitButtonLabel }}
            </button>
            <PaypalButtons
                v-if="isPaypalMethodSelected"
                class="mt-2"
                :client-id="paypalClientId || ''"
                :locale="checkoutLocale || 'pt_BR'"
                :disabled="!paypalButtonsReady"
                :build-payload="buildPaypalPayload"
                :get-csrf-token="getCsrfToken"
                :fill-hint="t('checkout.paypal_fill_data')"
                :loading-hint="t('checkout.paypal_loading')"
                @approved="onPaypalApproved"
                @error="onPaypalError"
            />
        </form>
        <!-- Form vazio: tokenizecard.js; campos cartão Pagar.me associam-se via atributo HTML form="" -->
        <form
            v-if="isCardGatewayPagarme && cardPagarmePublicKey"
            :id="pagarmeTokenizeFormId"
            method="post"
            :action="PAGARME_TOKENIZE_FORM_ACTION"
            data-pagarmecheckout-form
            class="sr-only"
            aria-hidden="true"
            @submit.prevent
        >
            <input type="hidden" name="_token" :value="getCsrfToken()" />
            <span data-pagarmecheckout-element="brand" class="hidden" aria-hidden="true" />
        </form>
        <footer class="mt-8 hidden border-t border-gray-100 pt-6 lg:block" data-checkout="form-footer-desktop">
            <CheckoutLegalFooter
                :logo-url="platformLogoUrl"
                :app-name="appName"
                :notice="platformCheckoutNotice"
                :t="t"
                :secure-purchase-text="t('checkout.secure_purchase')"
            />
        </footer>

        <!-- Modal pagamento recusado (cartão) -->
        <Teleport to="body">
            <div
                v-show="showCardRefusedModal"
                data-checkout="modal-card-refused"
                class="fixed inset-0 z-[10000] flex items-center justify-center p-4"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="refused-title"
                >
                    <div
                        class="absolute inset-0 bg-black/50"
                        aria-hidden="true"
                        @click="closeRefusedModal"
                    />
                    <div
                        class="relative z-10 w-full max-w-md rounded-2xl border border-gray-200 bg-white p-6 shadow-xl"
                        @click.stop
                    >
                        <button
                            type="button"
                            class="absolute right-4 top-4 rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600"
                            aria-label="Fechar"
                            @click.prevent.stop="closeRefusedModal"
                        >
                            <X class="h-5 w-5" />
                        </button>
                        <div class="flex h-14 w-14 items-center justify-center rounded-full bg-red-100">
                            <AlertCircle class="h-8 w-8 text-red-600" />
                        </div>
                        <h2 id="refused-title" class="mt-4 text-lg font-semibold text-gray-900">Pagamento recusado</h2>
                        <p class="mt-2 whitespace-pre-line text-sm text-gray-600">{{ cardRefusedMessage }}</p>
                        <div class="mt-6 flex flex-col gap-3 sm:flex-row-reverse">
                            <button
                                type="button"
                                class="flex-1 rounded-xl px-4 py-3 text-sm font-semibold text-white transition hover:opacity-90 focus:outline-none focus:ring-2 focus:ring-offset-2"
                                :style="{ backgroundColor: primaryColor }"
                                @click.prevent.stop="onRefusedTryOtherCard($event)"
                            >
                                Tentar com outro cartão
                            </button>
                            <button
                                v-if="checkoutPaymentMethodsForDevice.some(m => m.id !== 'card')"
                                type="button"
                                class="flex-1 rounded-xl border-2 border-gray-200 bg-white px-4 py-3 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2"
                                @click.prevent.stop="onRefusedOtherPaymentMethod($event)"
                            >
                                Outra forma de pagamento
                            </button>
                        </div>
                    </div>
                </div>
        </Teleport>
    </section>
</template>
