/*
 * Ponte da página de vendas externa para o checkout desta instalação.
 * Só altera links cujo host e caminho /c/{slug} estão autorizados.
 * Não envia dados, não lê formulários e não dispara eventos de compra.
 */
(function (root) {
    var CHECKOUT_HOST = __STACKER_CHECKOUT_HOST__;
    var CHECKOUT_PROTOCOL = __STACKER_CHECKOUT_PROTOCOL__;
    var TRACKING_KEYS = __STACKER_TRACKING_KEYS__;
    var state = root.__stackerCheckoutBridge || (root.__stackerCheckoutBridge = {
        slugs: {},
        capture: {},
        doc: null,
        watching: false,
    });

    function cleanValue(key, value) {
        if (typeof value !== 'string') {
            return '';
        }
        var trimmed = value.replace(/^\s+|\s+$/g, '');
        if (!trimmed || /[\u0000-\u001F\u007F]/.test(trimmed)) {
            return '';
        }
        if (key === 'ref') {
            return /^[A-Za-z0-9_-]{1,32}$/.test(trimmed) ? trimmed : '';
        }
        return trimmed.length > 200 ? '' : trimmed;
    }

    function captureFromObject(source) {
        var out = {};
        if (!source) {
            return out;
        }
        for (var i = 0; i < TRACKING_KEYS.length; i++) {
            var key = TRACKING_KEYS[i];
            var clean = cleanValue(key, source[key]);
            if (clean) {
                out[key] = clean;
            }
        }
        return out;
    }

    function captureFromSearch(search) {
        var raw = typeof search === 'string' ? search : '';
        if (raw.charAt(0) === '?') {
            raw = raw.slice(1);
        }
        var params;
        try {
            params = new URLSearchParams(raw);
        } catch (error) {
            return {};
        }
        var bag = {};
        for (var i = 0; i < TRACKING_KEYS.length; i++) {
            var key = TRACKING_KEYS[i];
            if (typeof params.get === 'function') {
                bag[key] = params.get(key) || '';
            }
        }
        return captureFromObject(bag);
    }

    function mergeCapture(fromUrl, stored) {
        var out = {};
        for (var i = 0; i < TRACKING_KEYS.length; i++) {
            var key = TRACKING_KEYS[i];
            if (fromUrl && fromUrl[key]) {
                out[key] = fromUrl[key];
            } else if (stored && stored[key]) {
                out[key] = stored[key];
            }
        }
        return out;
    }

    function storageKey(slugs) {
        return 'stacker_checkout_bridge_v1:' + slugs.slice().sort().join(',');
    }

    function browserStorage() {
        try {
            if (typeof sessionStorage !== 'undefined' && sessionStorage && typeof sessionStorage.getItem === 'function') {
                return sessionStorage;
            }
        } catch (error) {
            return null;
        }
        return null;
    }

    function readStored(key) {
        var store = browserStorage();
        if (!store) {
            return {};
        }
        try {
            var raw = store.getItem(key);
            if (!raw) {
                return {};
            }
            var parsed = JSON.parse(raw);
            return captureFromObject(parsed);
        } catch (error) {
            return {};
        }
    }

    function writeStored(key, capture) {
        var store = browserStorage();
        if (!store) {
            return;
        }
        try {
            store.setItem(key, JSON.stringify(captureFromObject(capture)));
        } catch (error) {
            /* armazenamento indisponível na página do cliente */
        }
    }

    function parseSlugList(value) {
        var parts = String(value || '').split(',');
        var slugs = [];
        for (var i = 0; i < parts.length; i++) {
            var slug = parts[i].replace(/^\s+|\s+$/g, '').toLowerCase();
            if (/^[a-z0-9]{6,16}$/.test(slug) && slugs.indexOf(slug) === -1) {
                slugs.push(slug);
            }
        }
        return slugs;
    }

    function scriptIsOurs(el) {
        var src = '';
        if (el && typeof el.getAttribute === 'function') {
            src = el.getAttribute('src') || '';
        }
        if (!src && el && el.src) {
            src = el.src;
        }
        try {
            var parsed = new URL(src, 'https://landing.invalid/');
            return /\/js\/checkout-tracking\.js$/.test(parsed.pathname);
        } catch (error) {
            return false;
        }
    }

    function collectSlugs(doc) {
        var found = [];
        var nodes = doc.querySelectorAll('script[data-checkout]');
        for (var i = 0; i < nodes.length; i++) {
            if (!scriptIsOurs(nodes[i])) {
                continue;
            }
            var list = parseSlugList(nodes[i].getAttribute('data-checkout'));
            for (var j = 0; j < list.length; j++) {
                if (found.indexOf(list[j]) === -1) {
                    found.push(list[j]);
                }
            }
        }
        return found;
    }

    function pageSearch(doc) {
        try {
            if (doc.location && typeof doc.location.search === 'string') {
                return doc.location.search;
            }
        } catch (error) {
            /* location indisponível */
        }
        try {
            if (typeof location !== 'undefined' && location && typeof location.search === 'string') {
                return location.search;
            }
        } catch (error) {
            return '';
        }
        return '';
    }

    function decorateHref(href, capture, allowedHost, allowedProtocol, allowedSlugs) {
        if (!href || typeof href !== 'string') {
            return null;
        }
        var url;
        try {
            url = new URL(href);
        } catch (error) {
            try {
                var base = 'https://landing.invalid/';
                if (typeof location !== 'undefined' && location && location.href) {
                    base = location.href;
                }
                url = new URL(href, base);
            } catch (nested) {
                return null;
            }
        }

        if (url.username || url.password) {
            return null;
        }
        if (url.protocol !== allowedProtocol) {
            return null;
        }
        var host = String(url.host || '').replace(/\.$/, '').toLowerCase();
        if (!allowedHost || host !== String(allowedHost).toLowerCase()) {
            return null;
        }

        var path = url.pathname || '';
        if (path.length > 1 && path.charAt(path.length - 1) === '/') {
            path = path.slice(0, -1);
        }
        var matched = /^\/c\/([a-z0-9]{6,16})$/.exec(path);
        if (!matched || allowedSlugs.indexOf(matched[1]) === -1) {
            return null;
        }

        var rest = new URLSearchParams();
        var existing = {};
        url.searchParams.forEach(function (value, key) {
            if (TRACKING_KEYS.indexOf(key) !== -1) {
                if (!Object.prototype.hasOwnProperty.call(existing, key)) {
                    existing[key] = value;
                }
                return;
            }
            rest.append(key, value);
        });

        var safeCapture = captureFromObject(capture);
        for (var i = 0; i < TRACKING_KEYS.length; i++) {
            var key = TRACKING_KEYS[i];
            var next = '';
            if (key === 'ref') {
                if (safeCapture.ref) {
                    next = safeCapture.ref;
                } else {
                    next = cleanValue('ref', existing.ref || '');
                }
            } else if (safeCapture[key]) {
                next = safeCapture[key];
            } else {
                next = cleanValue(key, existing[key] || '');
            }
            if (next) {
                rest.append(key, next);
            }
        }

        url.pathname = path;
        url.search = rest.toString();
        return url.toString();
    }

    function scan(doc, capture, slugs) {
        if (!doc || typeof doc.querySelectorAll !== 'function' || !slugs || !slugs.length) {
            return;
        }
        var nodes = doc.querySelectorAll('a[href]');
        for (var i = 0; i < nodes.length; i++) {
            var node = nodes[i];
            if (!node || typeof node.getAttribute !== 'function' || typeof node.setAttribute !== 'function') {
                continue;
            }
            var href = node.getAttribute('href');
            var next = decorateHref(href, capture, CHECKOUT_HOST, CHECKOUT_PROTOCOL, slugs);
            if (next && next !== href) {
                node.setAttribute('href', next);
            }
        }
    }

    function slugList() {
        var list = [];
        for (var slug in state.slugs) {
            if (Object.prototype.hasOwnProperty.call(state.slugs, slug)) {
                list.push(slug);
            }
        }
        return list;
    }

    function watch(doc) {
        if (state.watching || typeof MutationObserver === 'undefined' || !doc.documentElement) {
            return;
        }
        state.watching = true;
        var queued = false;
        var observer = new MutationObserver(function () {
            if (queued) {
                return;
            }
            queued = true;
            var later = typeof requestAnimationFrame === 'function'
                ? requestAnimationFrame
                : function (fn) {
                    return setTimeout(fn, 16);
                };
            later(function () {
                queued = false;
                if (state.doc) {
                    scan(state.doc, state.capture, slugList());
                }
            });
        });
        observer.observe(doc.documentElement, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['href'],
        });
    }

    function start(doc) {
        if (!doc || typeof doc.querySelectorAll !== 'function') {
            return;
        }
        var found = collectSlugs(doc);
        for (var i = 0; i < found.length; i++) {
            state.slugs[found[i]] = true;
        }
        var slugs = slugList();
        if (!slugs.length) {
            return;
        }
        var fromUrl = captureFromSearch(pageSearch(doc));
        var stored = readStored(storageKey(slugs));
        state.capture = mergeCapture(fromUrl, stored);
        state.doc = doc;
        writeStored(storageKey(slugs), state.capture);
        scan(doc, state.capture, slugs);
        watch(doc);
    }

    root.StackerCheckoutTracking = {
        decorateHref: function (href, capture, slugs) {
            return decorateHref(href, capture, CHECKOUT_HOST, CHECKOUT_PROTOCOL, slugs || []);
        },
        captureFromSearch: captureFromSearch,
        mergeCapture: mergeCapture,
        storageKey: storageKey,
        start: start,
        trackingKeys: TRACKING_KEYS.slice(),
    };

    if (typeof document !== 'undefined' && document && typeof document.querySelectorAll === 'function') {
        start(document);
    }
})(typeof globalThis !== 'undefined' ? globalThis : this);
