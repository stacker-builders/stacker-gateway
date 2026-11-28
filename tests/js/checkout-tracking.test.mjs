import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { createContext, runInContext } from 'node:vm';

const sourcePath = join(dirname(fileURLToPath(import.meta.url)), '../../resources/checkout-tracking/checkout-tracking.js');
const source = readFileSync(sourcePath, 'utf8')
    .replaceAll('__STACKER_CHECKOUT_HOST__', JSON.stringify('example.test'))
    .replaceAll('__STACKER_CHECKOUT_PROTOCOL__', JSON.stringify('https:'))
    .replaceAll('__STACKER_TRACKING_KEYS__', JSON.stringify([
        'ref', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'sck', 'src',
    ]));

function memoryStorage(initial = {}) {
    const data = { ...initial };
    return {
        getItem(key) {
            return Object.prototype.hasOwnProperty.call(data, key) ? data[key] : null;
        },
        setItem(key, value) {
            data[key] = String(value);
        },
        dump: data,
    };
}

function load(extra = {}) {
    const sandbox = {
        URL,
        URLSearchParams,
        console,
        ...extra,
    };
    runInContext(source, createContext(sandbox));
    return { api: sandbox.StackerCheckoutTracking, sandbox };
}

function anchor(href) {
    return {
        href,
        getAttribute(name) {
            return name === 'href' ? this.href : null;
        },
        setAttribute(name, value) {
            if (name === 'href') {
                this.href = value;
            }
        },
    };
}

function page({ search = '', slugs = ['aaaaaaa'], hrefs = [], storage = memoryStorage() }) {
    const anchors = hrefs.map(anchor);
    const scripts = [{
        src: 'https://example.test/js/checkout-tracking.js?v=1',
        getAttribute(name) {
            if (name === 'src') return this.src;
            if (name === 'data-checkout') return slugs.join(',');
            return null;
        },
    }];
    const doc = {
        location: { search, href: `https://landing.example/oferta${search}` },
        documentElement: {},
        querySelectorAll(selector) {
            if (selector === 'a[href]') return anchors;
            if (selector === 'script[data-checkout]') return scripts;
            return [];
        },
    };
    return { doc, anchors, scripts, storage };
}

test('o arquivo público não dispara compra nem envia dados', () => {
    const raw = readFileSync(sourcePath, 'utf8');
    assert.equal(raw.includes('fetch('), false);
    assert.equal(raw.includes('sendBeacon'), false);
    assert.equal(raw.includes('Purchase'), false);
    assert.equal(raw.includes('fbclid'), false);
    assert.equal(raw.includes('asgard'), false);
});

test('propaga ref e utm e preserva parâmetro e fragmento', () => {
    const { api } = load();
    const href = 'https://example.test/c/aaaaaaa?offer_id=3#pagamento';
    const next = api.decorateHref(href, { ref: 'promo11111', utm_source: 'ig' }, ['aaaaaaa']);
    assert.equal(next, 'https://example.test/c/aaaaaaa?offer_id=3&ref=promo11111&utm_source=ig#pagamento');
});

test('é idempotente e não duplica parâmetros', () => {
    const { api } = load();
    const href = 'https://example.test/c/aaaaaaa?utm_source=one&utm_source=two&offer_id=9';
    const once = api.decorateHref(href, { utm_source: 'ads' }, ['aaaaaaa']);
    const twice = api.decorateHref(once, { utm_source: 'ads' }, ['aaaaaaa']);
    assert.equal(once, 'https://example.test/c/aaaaaaa?offer_id=9&utm_source=ads');
    assert.equal(twice, once);
});

test('o ref da visita substitui um ref fixo diferente no botão', () => {
    const { api } = load();
    const next = api.decorateHref(
        'https://example.test/c/aaaaaaa?ref=fixed11111&offer_id=4',
        { ref: 'promo22222' },
        ['aaaaaaa'],
    );
    assert.equal(next, 'https://example.test/c/aaaaaaa?offer_id=4&ref=promo22222');
});

test('sem ref na visita, o ref que já está no botão permanece', () => {
    const { api } = load();
    const next = api.decorateHref(
        'https://example.test/c/aaaaaaa?ref=fixed11111',
        { utm_source: 'ig' },
        ['aaaaaaa'],
    );
    assert.equal(next, 'https://example.test/c/aaaaaaa?ref=fixed11111&utm_source=ig');
});

test('não altera checkout de outro produto, outro host ou outro protocolo', () => {
    const { api } = load();
    const cases = [
        'https://example.test/c/bbbbbbb?ref=keepme01',
        'https://example.test.evil.com/c/aaaaaaa',
        'https://notexample.test/c/aaaaaaa',
        'https://evil.com/example.test/c/aaaaaaa',
        'https://example.test/prefix/c/aaaaaaa',
        'http://example.test/c/aaaaaaa',
        'https://user:secret@example.test/c/aaaaaaa',
        'https://outro.example/pagina',
    ];
    for (const href of cases) {
        assert.equal(api.decorateHref(href, { ref: 'promo11111', utm_source: 'ig' }, ['aaaaaaa']), null);
    }
});

test('na mesma página só o checkout declarado no script recebe o ref', () => {
    const storage = memoryStorage();
    const view = page({
        search: '?ref=promo11111&utm_source=ig',
        slugs: ['aaaaaaa'],
        hrefs: [
            'https://example.test/c/aaaaaaa',
            'https://example.test/c/aaaaaaa?offer_id=2#fim',
            'https://example.test/c/bbbbbbb?ref=keepme01',
        ],
        storage,
    });
    const { api } = load({ sessionStorage: storage });
    api.start(view.doc);

    assert.equal(view.anchors[0].href, 'https://example.test/c/aaaaaaa?ref=promo11111&utm_source=ig');
    assert.equal(view.anchors[1].href, 'https://example.test/c/aaaaaaa?offer_id=2&ref=promo11111&utm_source=ig#fim');
    assert.equal(view.anchors[2].href, 'https://example.test/c/bbbbbbb?ref=keepme01');
});

test('links inseridos depois também são atualizados', () => {
    const storage = memoryStorage();
    const view = page({
        search: '?ref=promo11111',
        hrefs: ['https://example.test/c/aaaaaaa'],
        storage,
    });
    let observer = null;
    const { api } = load({
        sessionStorage: storage,
        requestAnimationFrame(fn) {
            fn();
        },
        MutationObserver: class {
            constructor(callback) {
                observer = callback;
            }
            observe() {}
            disconnect() {}
        },
    });
    api.start(view.doc);
    view.anchors.push(anchor('https://example.test/c/aaaaaaa?cupom=10'));
    observer();
    assert.equal(view.anchors[1].href, 'https://example.test/c/aaaaaaa?cupom=10&ref=promo11111');
});

test('a segunda passagem não reescreve o que já foi aplicado', () => {
    const storage = memoryStorage();
    const view = page({
        search: '?ref=promo11111',
        hrefs: ['https://example.test/c/aaaaaaa?x=1'],
        storage,
    });
    const { api } = load({ sessionStorage: storage });
    api.start(view.doc);
    const first = view.anchors[0].href;
    api.start(view.doc);
    assert.equal(view.anchors[0].href, first);
    assert.equal(first, 'https://example.test/c/aaaaaaa?x=1&ref=promo11111');
});

test('guarda o ref na navegação da landing e não mistura outro produto', () => {
    const storage = memoryStorage();
    const view = page({
        search: '?ref=promo11111&sck=campanha',
        hrefs: ['https://example.test/c/aaaaaaa'],
        storage,
    });
    const { api } = load({ sessionStorage: storage });
    api.start(view.doc);

    view.location = view.doc.location;
    view.doc.location.search = '';
    view.anchors.push(anchor('https://example.test/c/aaaaaaa?plan_id=8'));
    api.start(view.doc);
    assert.equal(view.anchors[1].href, 'https://example.test/c/aaaaaaa?plan_id=8&ref=promo11111&sck=campanha');

    const otherStorage = memoryStorage();
    otherStorage.setItem(api.storageKey(['aaaaaaa']), JSON.stringify({ ref: 'promo11111' }));
    const other = page({
        search: '',
        slugs: ['bbbbbbb'],
        hrefs: ['https://example.test/c/bbbbbbb'],
        storage: otherStorage,
    });
    const otherApi = load({ sessionStorage: otherStorage }).api;
    otherApi.start(other.doc);
    assert.equal(other.anchors[0].href, 'https://example.test/c/bbbbbbb');
});
