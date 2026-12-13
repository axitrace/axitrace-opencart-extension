// Storefront script tests: node --test tests/js/*.test.mjs (no npm dependency).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const source = readFileSync(fileURLToPath(new URL('../../assets/axitrace-storefront.js', import.meta.url)), 'utf8');
const denyFixture = readFileSync(fileURLToPath(new URL('../fixtures/sdk_deny_values.txt', import.meta.url)), 'utf8').trim();

/** The exported helpers, loaded the way a bundler or Node would (no window, no boot). */
function loadApi() {
    const module = { exports: {} };
    vm.runInNewContext(source, { module });
    return module.exports;
}

const STATUS_URL = 'https://shop.example.com/index.php?route=extension/axitrace/status';

/** A minimal browser: manual timers, a scripted status endpoint, an SDK that records events. */
function browser(config, { statusAnswers = [], cookie = '' } = {}) {
    let now = 0;
    let timerId = 0;
    const timers = new Map();
    const appended = [];
    const tracked = [];
    const fetches = [];
    const storage = new Map();
    const answers = statusAnswers.slice();

    function XMLHttpRequest() { this.listeners = {}; }
    XMLHttpRequest.prototype.open = function (method, url) { this.url = url; };
    XMLHttpRequest.prototype.send = function () { };
    XMLHttpRequest.prototype.addEventListener = function (name, fn) { this.listeners[name] = fn; };

    const warnings = [];
    const window = {
        location: { origin: 'https://shop.example.com' },
        console: { warn: (...args) => warnings.push(args.join(' ')), debug() {} },
        XMLHttpRequest,
        sessionStorage: { getItem: (k) => (storage.has(k) ? storage.get(k) : null), setItem: (k, v) => storage.set(k, String(v)) },
        setTimeout(fn, ms) { const id = ++timerId; timers.set(id, { fn, at: now + ms, repeat: 0 }); return id; },
        clearTimeout(id) { timers.delete(id); },
        setInterval(fn, ms) { const id = ++timerId; timers.set(id, { fn, at: now + ms, repeat: ms }); return id; },
        clearInterval(id) { timers.delete(id); },
        fetch(url) {
            fetches.push(String(url));
            if (url === STATUS_URL) {
                const body = answers.length ? answers.shift() : { tracked: true, events: [] };
                return Promise.resolve({ ok: true, json: () => Promise.resolve(body) });
            }
            return Promise.resolve({ ok: true, json: () => Promise.resolve({}) });
        },
        document: {
            cookie,
            listeners: [],
            addEventListener(name, fn) { this.listeners.push([name, fn]); },
            click(target) { for (const [name, fn] of this.listeners) { if (name === 'click') fn({ target }); } },
            head: { appendChild(el) { appended.push(el); } },
            documentElement: {},
            getElementById(id) {
                return id === 'axitrace-opencart-config' && config ? { textContent: JSON.stringify(config) } : null;
            },
            querySelector() { return null; },
            createElement() { return { setAttribute(name, value) { this[name] = value; } }; },
        },
    };
    window.Axitrace = {
        init(options) {
            window.sdkOptions = options;
            return { track(name, data) { if (window.trackThrows) { throw new Error('blocked'); } tracked.push([name, data]); } };
        },
        grant() { window.sdkGranted = true; },
    };

    return {
        window,
        warnings,
        storage,
        appended,
        tracked,
        fetches,
        run() { vm.runInNewContext(source, { window, document: window.document }); },
        async advance(ms) {
            const until = now + ms;
            for (;;) {
                await flush();
                const due = [...timers.entries()].filter(([, t]) => t.at <= until).sort((a, b) => a[1].at - b[1].at)[0];
                if (!due) { break; }
                const [id, t] = due;
                now = t.at;
                if (t.repeat) { t.at = now + t.repeat; } else { timers.delete(id); }
                t.fn();
            }
            now = until;
            await flush();
        },
    };
}

async function flush() {
    for (let i = 0; i < 10; i++) { await Promise.resolve(); }
}

function config(extra = {}) {
    return {
        publicKey: 'pk_live_0123456789abcdef0123456789abcdef',
        sdkUrl: 'https://stat.axitrace.com/axitrack.js',
        apiUrl: 'https://stat.axitrace.com',
        consentMode: 'off',
        consentCookie: '',
        nativeCookieGate: false,
        statusUrl: STATUS_URL,
        pageType: 'home',
        context: { pageType: 'home', currency: 'USD' },
        debug: false,
        ...extra,
    };
}

const purchase = { event: 'transaction.charge', eventSalt: '2430b75b-79f6-5b8a-b1c4-5057ff678cac', data: { orderId: '7', value: { amount: 10, currency: 'USD' } } };

test('DENY_VALUES is byte-identical to the SDK fixture', () => {
    assert.ok(source.includes('var DENY_VALUES = ' + denyFixture + ';'));
});

test('mode off on OpenCart 3: status asked and SDK loaded at once', async () => {
    const b = browser(config());
    b.run();
    await b.advance(0);
    assert.deepEqual(b.fetches, [STATUS_URL]);
    assert.equal(b.appended.length, 1);
    assert.equal(b.appended[0]['data-axitrace-opencart'], '1');
});

test('double init is ignored', async () => {
    const b = browser(config());
    b.run();
    b.run();
    await b.advance(0);
    assert.equal(b.fetches.length, 1);
});

test('product page sends product.view, outbox events are each emitted once', async () => {
    const add = { event: 'product.addToCart', eventSalt: 'a1', data: { productId: '42', quantity: 1 } };
    const b = browser(config({ context: { pageType: 'product', currency: 'USD', product: { productId: '42', name: 'Chair', price: 19.99 } } }), {
        statusAnswers: [{ tracked: true, events: [add, purchase] }, { tracked: true, events: [add, purchase] }],
    });
    b.run();
    await b.advance(0);
    b.window.__axitraceOpenCart.poll();
    await b.advance(0);
    assert.deepEqual(b.tracked.map(([name]) => name), ['product.view', 'product.addToCart', 'transaction.charge']);
    assert.equal(b.tracked[2][1].eventSalt, purchase.eventSalt);
    assert.equal(b.tracked[0][1].source, 'opencart');
});

test('tracked:false loads no SDK and sends nothing', async () => {
    const b = browser(config(), { statusAnswers: [{ tracked: false, events: [purchase] }] });
    b.run();
    await b.advance(0);
    assert.equal(b.appended.length, 0);
    assert.equal(b.tracked.length, 0);
});

test('re-poll 300 ms after a same-origin checkout fetch, not for other requests', async () => {
    const b = browser(config(), {
        statusAnswers: [{ tracked: true, events: [] }, { tracked: true, events: [{ event: 'product.addToCart', eventSalt: 'b2', data: { productId: '40' } }] }],
    });
    b.run();
    await b.advance(0);
    b.window.fetch('index.php?route=common/cart.info');
    b.window.fetch('https://cdn.example.net/route=checkout/x');
    await b.advance(400);
    assert.equal(b.fetches.filter((u) => u === STATUS_URL).length, 1);

    b.window.fetch('index.php?route=checkout/cart.add');
    await b.advance(299);
    assert.equal(b.fetches.filter((u) => u === STATUS_URL).length, 1);
    await b.advance(2);
    assert.equal(b.fetches.filter((u) => u === STATUS_URL).length, 2);
    assert.deepEqual(b.tracked.map(([name]) => name), ['product.addToCart']);
});

test('re-poll after a checkout XHR (OpenCart 3 jQuery ajax)', async () => {
    const b = browser(config());
    b.run();
    await b.advance(0);
    const xhr = new b.window.XMLHttpRequest();
    xhr.open('POST', 'index.php?route=checkout/cart/add');
    xhr.send('product_id=40');
    xhr.listeners.loadend();
    await b.advance(301);
    assert.equal(b.fetches.filter((u) => u === STATUS_URL).length, 2);
});

test('re-poll after a theme add to cart route (SmartAddons so_theme, quick checkout modules)', async () => {
    const b = browser(config());
    b.run();
    await b.advance(0);
    const xhr = new b.window.XMLHttpRequest();
    xhr.open('POST', 'index.php?route=extension/so_theme/soconfig/cart.add');
    xhr.send('product_id=40&quantity=1');
    xhr.listeners.loadend();
    await b.advance(301);
    assert.equal(b.fetches.filter((u) => u === STATUS_URL).length, 2);
});

test('which requests count as a cart or checkout change', () => {
    const api = loadApi();
    const win = { location: { origin: 'https://shop.example.com' } };
    for (const url of [
        'index.php?route=checkout/cart.add',
        'index.php?route=checkout/cart/add',
        'https://shop.example.com/index.php?route=extension/so_theme/soconfig/cart.add',
        'index.php?route=extension/so_theme/soconfig/cart%7Cadd',
        'index.php?route=extension/ajax_quick_checkout/checkout/update',
        'index.php?route=checkout/payment_method.save',
    ]) {
        assert.equal(api.isCheckoutRequest(win, url), true, url);
    }
    for (const url of [
        'index.php?route=common/cart.info',
        'index.php?route=extension/so_theme/soconfig/cart|info',
        'index.php?route=common/cart/info',
        'index.php?route=extension/axitrace/status',
        'index.php?route=product/product&product_id=40',
        'https://cdn.example.net/index.php?route=checkout/cart.add',
        '/catalog/view/javascript/cart.js',
    ]) {
        assert.equal(api.isCheckoutRequest(win, url), false, url);
    }
});

test('OpenCart 4 cookie policy: nothing before agree, starts within 600 ms of policy=1', async () => {
    const b = browser(config({ nativeCookieGate: true }));
    b.run();
    await b.advance(2000);
    assert.equal(b.fetches.length, 0, 'no status request before the policy is agreed');
    assert.equal(b.appended.length, 0);
    b.window.document.cookie = 'policy=1';
    await b.advance(600);
    assert.equal(b.fetches.length, 1);
    assert.equal(b.appended.length, 1);
});

// OpenCart sets `policy` httpOnly: the page never sees it. The core cookie bar's agree button is the grant.
const cookieBar = () => ({ id: 'cookie', parentNode: null });
const barButton = (value, bar = cookieBar()) => ({ tagName: 'BUTTON', value, parentNode: { tagName: 'DIV', parentNode: bar } });

test('OpenCart 4 cookie policy: the agree click in the core cookie bar starts it without a reload', async () => {
    const b = browser(config({ nativeCookieGate: true }));
    b.run();
    await b.advance(70000); // past the 60 s cookie poll: the click alone must start it
    assert.equal(b.fetches.length, 0);
    b.window.document.click({ tagName: 'I', parentNode: barButton('https://shop.example.com/index.php?route=common/cookie.confirm&language=en-gb&agree=1') });
    await b.advance(0);
    assert.equal(b.fetches.length, 1, 'status request after agree');
    assert.equal(b.appended.length, 1, 'SDK after agree');
});

test('OpenCart 4 cookie policy: disagree or a button outside the cookie bar starts nothing', async () => {
    const b = browser(config({ nativeCookieGate: true }));
    b.run();
    b.window.document.click(barButton('https://shop.example.com/index.php?route=common/cookie.confirm&agree=0'));
    b.window.document.click({ tagName: 'BUTTON', value: 'index.php?agree=1', parentNode: { id: 'content', parentNode: null } });
    await b.advance(61000);
    assert.equal(b.fetches.length, 0);
    assert.equal(b.appended.length, 0);
});

test('OpenCart 4 cookie policy declined: never starts', async () => {
    const b = browser(config({ nativeCookieGate: true }), { cookie: 'policy=0' });
    b.run();
    await b.advance(61000);
    assert.equal(b.fetches.length, 0);
    assert.equal(b.appended.length, 0);
});

test('mode browser waits for the consent cookie or grant()', async () => {
    const b = browser(config({ consentMode: 'browser', consentCookie: 'cookie_consent' }));
    b.run();
    await b.advance(1000);
    assert.equal(b.fetches.length, 0);
    b.window.axitraceConsent.grant();
    await b.advance(0);
    assert.equal(b.fetches.length, 1);
    assert.equal(b.window.sdkOptions.requireConsent, true);
    assert.equal(b.window.sdkGranted, true);
});

test('the native gate stays a floor even after grant()', async () => {
    const b = browser(config({ consentMode: 'all', consentCookie: 'policy', nativeCookieGate: true }));
    b.run();
    b.window.axitraceConsent.grant();
    await b.advance(1000);
    assert.equal(b.fetches.length, 0);
});

test('no config block: nothing happens', async () => {
    const b = browser(null);
    b.run();
    await b.advance(1000);
    assert.equal(b.fetches.length, 0);
});

test('a purchase whose track() threw is not marked sent and goes out at the next poll', async () => {
    const b = browser(config(), { statusAnswers: [{ tracked: true, events: [purchase] }, { tracked: true, events: [purchase] }] });
    b.window.trackThrows = true;
    b.run();
    await b.advance(0);
    assert.equal(b.tracked.length, 0);
    assert.equal(b.storage.size, 0, 'no dedupe flag for an event that did not leave');
    assert.ok(b.warnings.some((w) => w.includes('sending transaction.charge failed')));

    b.window.trackThrows = false;
    b.window.__axitraceOpenCart.poll();
    await b.advance(0);
    assert.deepEqual(b.tracked.map(([name]) => name), ['transaction.charge']);
});

test('an SDK that never loads is reported in the console', async () => {
    const b = browser(config());
    delete b.window.Axitrace;
    b.run();
    await b.advance(11000);
    assert.ok(b.warnings.some((w) => w.includes('did not load')));
});

test('an overflowing queue is reported in the console', async () => {
    const many = [];
    for (let i = 0; i < 60; i++) { many.push({ event: 'product.addToCart', eventSalt: 's' + i, data: { n: i } }); }
    const b = browser(config(), { statusAnswers: [{ tracked: true, events: many }] });
    delete b.window.Axitrace;
    b.run();
    await b.advance(0);
    assert.ok(b.warnings.some((w) => w.includes('too many events')));
});

test('a status answer without "tracked" starts nothing and is asked again', async () => {
    const b = browser(config(), { statusAnswers: [{ events: [] }, { tracked: true, events: [purchase] }] });
    b.run();
    await b.advance(0);
    assert.equal(b.appended.length, 0, 'no SDK on an answer that does not say the visitor is tracked');
    assert.equal(b.tracked.length, 0);

    await b.advance(2000);
    assert.equal(b.fetches.filter((u) => u === STATUS_URL).length, 2);
    assert.equal(b.appended.length, 1);
    assert.deepEqual(b.tracked.map(([name]) => name), ['transaction.charge']);
});

test('a status that never answers stops after three retries with a console warning', async () => {
    const b = browser(config(), { statusAnswers: [{}, {}, {}, {}, {}] });
    b.run();
    await b.advance(20000);
    assert.equal(b.fetches.filter((u) => u === STATUS_URL).length, 4);
    assert.equal(b.appended.length, 0);
    assert.ok(b.warnings.some((w) => w.includes('status could not be read')));
});
