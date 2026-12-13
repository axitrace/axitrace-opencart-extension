// SPDX-License-Identifier: GPL-3.0-or-later
/*
 * AxiTrace for OpenCart - storefront script.
 *
 * Reads the store configuration (#axitrace-opencart-config) rendered by the extension, asks the
 * uncached status endpoint whether the visitor is tracked and which storefront events are waiting
 * in the session outbox, loads the AxiTrace SDK from the tracking domain and hands it the events:
 *   - product.view       product page, from the non-personal page context
 *   - outbox events      product.addToCart, begin_checkout, add_payment_info and the browser
 *                        purchase (transaction.charge with the server purchase's eventSalt), pushed
 *                        by the extension on the server (OpenCart's own controllers and models, and
 *                        the session cart compared between requests, so a theme's own add to cart
 *                        route counts too), never read from theme markup
 * After every same-origin XHR or fetch whose route names a cart or a checkout (OpenCart's
 * checkout/cart.add, a theme's extension/so_theme/soconfig/cart.add, a quick-checkout module's
 * steps), except read-only "info" routes, the status endpoint is asked again (300 ms debounce).
 *
 * No jQuery, no theme selectors, no dataLayer, no direct calls to gtag, fbq or any ad tag.
 *
 * Consent: only the POLICY is rendered into the page; the DECISION is made here, in the visitor's
 * browser, because page caches share the HTML between visitors.
 *   - OpenCart 4 cookie policy (nativeCookieGate): a floor in every mode. Nothing starts (no status
 *     request, no SDK, no cookie) until the "policy" cookie is a grant; the script then starts
 *     without a reload.
 *   - mode "off": start at once; modes "browser" and "all": wait for the consent cookie or
 *     window.axitraceConsent.grant(). The cookie is polled every 500 ms for 60 s.
 */
(function (root, factory) {
    'use strict';
    var api = factory();
    if (root && root.document) {
        api.boot(root, root.document);
    }
    if (typeof module === 'object' && module && module.exports) {
        module.exports = api;
    }
}(typeof window !== 'undefined' ? window : this, function () {
    'use strict';

    var CONFIG_ID = 'axitrace-opencart-config';
    var SOURCE = 'opencart';
    var NATIVE_COOKIE = 'policy';

    // Cookie values that are PRESENT but do not mean consent. Must stay character-for-character
    // identical to CONSENT_DENY_VALUES in web-sdk/velitrack-sdk.js and ConsentGate::DENY_VALUES
    // (core/src/Consent/ConsentGate.php); tests/fixtures/sdk_deny_values.txt pins all three.
    var DENY_VALUES = ["", "0", "false", "no", "deny", "denied", "opt-out"];

    var SDK_POLL_INTERVAL_MS = 250;
    var SDK_POLL_MAX_ATTEMPTS = 40;
    var CONSENT_POLL_INTERVAL_MS = 500;
    var CONSENT_POLL_MAX_TICKS = 120;
    var REPOLL_DEBOUNCE_MS = 300;
    var STATUS_RETRY_BASE_MS = 2000;
    var STATUS_RETRY_MAX = 3;
    var MAX_PENDING_EVENTS = 50;
    var PURCHASE_GUARD_PREFIX = 'axitrace_oc_purchase_';
    var SALT_GUARD_PREFIX = 'axitrace_oc_event_';

    function isGrantSignal(raw) {
        if (raw === null || raw === undefined) {
            return false;
        }
        return DENY_VALUES.indexOf(String(raw).trim().toLowerCase()) === -1;
    }

    function readCookie(doc, name) {
        if (!name) {
            return null;
        }
        try {
            var parts = ('; ' + (doc.cookie || '')).split('; ' + name + '=');
            if (parts.length < 2) {
                return null;
            }
            return decodeURIComponent(parts.pop().split(';').shift() || '');
        } catch (e) {
            return null;
        }
    }

    function readJson(doc, id) {
        var el = doc.getElementById(id);
        if (!el) {
            return null;
        }
        try {
            var parsed = JSON.parse(el.textContent || '');
            return parsed && typeof parsed === 'object' ? parsed : null;
        } catch (e) {
            return null;
        }
    }

    function copy(source, extra) {
        var target = {};
        var key;
        for (key in source) {
            if (Object.prototype.hasOwnProperty.call(source, key)) {
                target[key] = source[key];
            }
        }
        for (key in extra) {
            if (Object.prototype.hasOwnProperty.call(extra, key)) {
                target[key] = extra[key];
            }
        }
        return target;
    }

    function sessionFlag(win, key) {
        try {
            return !!(win.sessionStorage && win.sessionStorage.getItem(key) === '1');
        } catch (e) {
            return false;
        }
    }

    function setSessionFlag(win, key) {
        try {
            if (win.sessionStorage) {
                win.sessionStorage.setItem(key, '1');
            }
        } catch (e) {
            // Storage unavailable: a resend is deduplicated by its eventSalt in AxiTrace.
        }
    }

    function sameOrigin(win, url) {
        if (typeof url !== 'string' || url === '') {
            return false;
        }
        if (url.indexOf('//') === -1) {
            return true;
        }
        try {
            var origin = win.location && win.location.origin ? win.location.origin : '';
            return origin !== '' && url.indexOf(origin + '/') === 0;
        } catch (e) {
            return false;
        }
    }

    // The route parameter of a same-origin URL that names a cart or a checkout, minus the mini-cart
    // refreshes (common/cart.info, soconfig/cart|info) that only read the cart.
    function isCheckoutRequest(win, url) {
        if (!sameOrigin(win, url)) {
            return false;
        }
        var match = /[?&]route=([^&#]*)/.exec(url);
        if (!match) {
            return false;
        }
        var route;
        try {
            route = decodeURIComponent(match[1]).toLowerCase();
        } catch (e) {
            route = match[1].toLowerCase();
        }
        if (route.indexOf('extension/axitrace/') === 0) {
            return false;
        }
        return /cart|checkout/.test(route) && !/[.|\/]info$/.test(route);
    }

    function boot(win, doc) {
        if (win.__axitraceOpenCartInit) {
            return null;
        }
        win.__axitraceOpenCartInit = true;

        var config = readJson(doc, CONFIG_ID);
        if (!config || !config.publicKey || !config.statusUrl) {
            return null;
        }

        var context = config.context && typeof config.context === 'object' ? config.context : {};
        var gated = config.consentMode === 'browser' || config.consentMode === 'all';
        var nativeGate = config.nativeCookieGate === true;

        var tracker = null;
        var pending = [];
        var started = false;
        var sdkRequested = false;
        var tracked = null;
        var revoked = false;
        var apiGranted = false;
        var consentTimer = null;
        var repollTimer = null;
        var polling = false;
        var pollAgain = false;
        var productViewSent = false;
        var statusRetries = 0;

        function debug(message, detail) {
            if (config.debug && win.console && win.console.debug) {
                win.console.debug('[AxiTrace] ' + message, detail === undefined ? '' : detail);
            }
        }

        // Always shown: tracking that silently stops is the failure this script must never hide.
        function warn(message, detail) {
            if (win.console && win.console.warn) {
                win.console.warn('[AxiTrace] ' + message, detail === undefined ? '' : detail);
            }
        }

        // ---------------------------------------------------------------- sending

        // guardKey (optional): a sessionStorage flag that prevents a second send of the same event.
        // It is set only after track() returned, so an event that failed is not marked as sent.
        function send(eventName, data, guardKey) {
            if (tracker) {
                if (guardKey && sessionFlag(win, guardKey)) {
                    return;
                }
                try {
                    tracker.track(eventName, data);
                } catch (e) {
                    warn('sending ' + eventName + ' failed', e);
                    return;
                }
                if (guardKey) {
                    setSessionFlag(win, guardKey);
                }
                debug('track ' + eventName, data);
                return;
            }
            if (pending.length < MAX_PENDING_EVENTS) {
                pending.push([eventName, data, guardKey]);
            } else {
                warn('too many events are waiting for the SDK; ' + eventName + ' was dropped');
            }
        }

        function flush() {
            var queued = pending;
            pending = [];
            for (var i = 0; i < queued.length; i++) {
                send(queued[i][0], queued[i][1], queued[i][2]);
            }
        }

        function emitOutbox(events) {
            if (!events || !events.length) {
                return;
            }
            for (var i = 0; i < events.length; i++) {
                emitItem(events[i]);
            }
        }

        function emitItem(item) {
            if (!item || typeof item.event !== 'string' || typeof item.eventSalt !== 'string' || !item.data) {
                return;
            }
            var data = copy(item.data, { eventSalt: item.eventSalt, source: SOURCE });
            var guard = item.event === 'transaction.charge' && data.orderId
                ? PURCHASE_GUARD_PREFIX + String(data.orderId)
                : SALT_GUARD_PREFIX + item.eventSalt;
            send(item.event, data, guard);
        }

        function trackPage() {
            if (productViewSent || context.pageType !== 'product' || !context.product) {
                return;
            }
            productViewSent = true;
            var line = context.product;
            send('product.view', copy(line, {
                value: line.price,
                products: [line],
                source: SOURCE
            }));
        }

        // ---------------------------------------------------------------- SDK loading

        function initSdk() {
            var options = { publicKey: config.publicKey, apiUrl: config.apiUrl, debug: !!config.debug };
            if (gated) {
                options.requireConsent = true;
                if (config.consentCookie) {
                    options.consentCookie = config.consentCookie;
                }
            }
            try {
                var instance = win.Axitrace.init(options);
                if (gated && typeof win.Axitrace.grant === 'function') {
                    win.Axitrace.grant();
                }
                tracker = instance && typeof instance.track === 'function' ? instance
                    : (typeof win.Axitrace.track === 'function' ? win.Axitrace : null);
            } catch (e) {
                warn('the AxiTrace SDK could not start; nothing is tracked on this page', e);
                return;
            }
            if (tracker) {
                flush();
            } else {
                warn('the AxiTrace SDK started without a track() function; nothing is tracked on this page');
            }
        }

        function waitForSdk(attempt) {
            if (win.Axitrace && typeof win.Axitrace.init === 'function') {
                initSdk();
                return;
            }
            if (attempt >= SDK_POLL_MAX_ATTEMPTS) {
                warn('the AxiTrace SDK did not load from ' + config.sdkUrl + '; ' + pending.length + ' events were not sent');
                return;
            }
            win.setTimeout(function () { waitForSdk(attempt + 1); }, SDK_POLL_INTERVAL_MS);
        }

        function loadSdk() {
            if (sdkRequested) {
                return;
            }
            sdkRequested = true;
            try {
                if (!doc.querySelector('script[data-axitrace-sdk]') && config.sdkUrl) {
                    var script = doc.createElement('script');
                    script.src = config.sdkUrl;
                    script.async = true;
                    script.setAttribute('data-axitrace-sdk', '1');
                    script.setAttribute('data-axitrace-opencart', '1');
                    (doc.head || doc.documentElement).appendChild(script);
                }
            } catch (e) {
                warn('the AxiTrace SDK script could not be added to the page', e);
            }
            waitForSdk(0);
        }

        // ---------------------------------------------------------------- status endpoint

        function poll() {
            if (typeof win.fetch !== 'function') {
                return;
            }
            if (polling) {
                pollAgain = true;
                return;
            }
            polling = true;
            var done = function () {
                polling = false;
                if (pollAgain) {
                    pollAgain = false;
                    poll();
                }
            };
            try {
                win.fetch(config.statusUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { Accept: 'application/json' }
                }).then(function (response) {
                    return response && response.ok ? response.json() : null;
                }).then(function (status) {
                    handleStatus(status);
                    done();
                }, function () {
                    handleStatus(null);
                    done();
                });
            } catch (e) {
                done();
            }
        }

        function handleStatus(status) {
            if (status && status.tracked === false) {
                tracked = false;
                pending = [];
                debug('not tracked for this visitor');
                return;
            }
            if (tracked === false) {
                return;
            }
            if (!status || typeof status.tracked !== 'boolean') {
                // No answer (network error, server failure): nothing starts on this poll; the
                // events stay in the session outbox and the status is asked again.
                retryStatus();
                return;
            }
            statusRetries = 0;
            tracked = true;
            trackPage();
            emitOutbox(status && status.events);
            loadSdk();
        }

        function retryStatus() {
            if (statusRetries >= STATUS_RETRY_MAX) {
                warn('the AxiTrace status could not be read; tracking does not start on this page');
                return;
            }
            var delay = STATUS_RETRY_BASE_MS * Math.pow(2, statusRetries);
            statusRetries += 1;
            win.setTimeout(poll, delay);
        }

        function schedulePoll() {
            if (!started || tracked === false) {
                return;
            }
            if (repollTimer !== null) {
                win.clearTimeout(repollTimer);
            }
            repollTimer = win.setTimeout(function () {
                repollTimer = null;
                poll();
            }, REPOLL_DEBOUNCE_MS);
        }

        function wrapRequests() {
            var xhr = win.XMLHttpRequest && win.XMLHttpRequest.prototype;
            if (xhr && typeof xhr.open === 'function' && typeof xhr.send === 'function' && !xhr.__axitraceOpenCart) {
                var open = xhr.open;
                var sendXhr = xhr.send;
                xhr.open = function (method, url) {
                    this.__axitraceCheckout = isCheckoutRequest(win, String(url));
                    return open.apply(this, arguments);
                };
                xhr.send = function () {
                    if (this.__axitraceCheckout && typeof this.addEventListener === 'function') {
                        this.addEventListener('loadend', schedulePoll);
                    }
                    return sendXhr.apply(this, arguments);
                };
                xhr.__axitraceOpenCart = true;
            }
            if (typeof win.fetch === 'function' && !win.fetch.__axitraceOpenCart) {
                var originalFetch = win.fetch;
                var wrapped = function (input) {
                    var url = typeof input === 'string' ? input : (input && input.url ? String(input.url) : '');
                    var result = originalFetch.apply(this, arguments);
                    if (url !== config.statusUrl && isCheckoutRequest(win, url) && result && typeof result.then === 'function') {
                        result.then(schedulePoll, schedulePoll);
                    }
                    return result;
                };
                wrapped.__axitraceOpenCart = true;
                win.fetch = wrapped;
            }
        }

        // ---------------------------------------------------------------- consent

        // OpenCart 4 sets the `policy` cookie httpOnly (common/cookie.confirm), so it is never readable here:
        // the server opens the gate on later pages (nativeCookieGate false), and on the page where the shopper
        // clicks "agree" in the core cookie bar the click itself is the grant (its value is the confirm URL).
        var nativeAgreed = false;

        function nativeGranted() {
            return !nativeGate || nativeAgreed || isGrantSignal(readCookie(doc, NATIVE_COOKIE));
        }

        function isCookieBarAgree(el) {
            for (var depth = 0; el && depth < 6; depth++, el = el.parentNode) {
                if (el.tagName && String(el.tagName).toUpperCase() === 'BUTTON') {
                    var inBar = false;
                    for (var up = el.parentNode, d = 0; up && d < 8; d++, up = up.parentNode) {
                        if (up.id === 'cookie') {
                            inBar = true;
                            break;
                        }
                    }
                    return inBar && /[?&]agree=1(&|$)/.test(String(el.value || el.getAttribute && el.getAttribute('value') || ''));
                }
            }
            return false;
        }

        function watchCookieBar() {
            if (!nativeGate || typeof doc.addEventListener !== 'function') {
                return;
            }
            doc.addEventListener('click', function (event) {
                if (!started && isCookieBarAgree(event && event.target)) {
                    nativeAgreed = true;
                    start();
                }
            }, true);
        }

        function modeGranted() {
            return !gated || apiGranted || isGrantSignal(readCookie(doc, config.consentCookie));
        }

        function start() {
            if (started || revoked) {
                return;
            }
            if (!nativeGranted() || !modeGranted()) {
                return;
            }
            started = true;
            stopWaiting();
            poll();
        }

        function stopWaiting() {
            if (consentTimer !== null) {
                win.clearInterval(consentTimer);
                consentTimer = null;
            }
        }

        function installConsentApi() {
            var stub = win.axitraceConsent;
            win.axitraceConsent = {
                grant: function () {
                    revoked = false;
                    apiGranted = true;
                    if (!started) {
                        start();
                    } else if (win.Axitrace && typeof win.Axitrace.grant === 'function') {
                        win.Axitrace.grant();
                    }
                },
                revoke: function () {
                    revoked = true;
                    apiGranted = false;
                    if (started && win.Axitrace && typeof win.Axitrace.revoke === 'function') {
                        win.Axitrace.revoke();
                    }
                },
                isGranted: function () { return started && !revoked && tracked !== false; }
            };
            var queued = stub && stub._queue && stub._queue.length ? stub._queue.slice() : [];
            for (var i = 0; i < queued.length; i++) {
                if (queued[i] === 'grant') {
                    win.axitraceConsent.grant();
                } else if (queued[i] === 'revoke') {
                    win.axitraceConsent.revoke();
                }
            }
        }

        // ---------------------------------------------------------------- start

        installConsentApi();
        wrapRequests();
        watchCookieBar();
        start();
        if (!started) {
            var ticks = 0;
            consentTimer = win.setInterval(function () {
                ticks += 1;
                start();
                if (ticks >= CONSENT_POLL_MAX_TICKS) {
                    stopWaiting();
                }
            }, CONSENT_POLL_INTERVAL_MS);
        }

        var controller = {
            config: config,
            isStarted: function () { return started; },
            isTracked: function () { return tracked; },
            pendingCount: function () { return pending.length; },
            poll: poll
        };
        win.__axitraceOpenCart = controller;
        return controller;
    }

    return {
        boot: boot,
        isGrantSignal: isGrantSignal,
        isCheckoutRequest: isCheckoutRequest,
        DENY_VALUES: DENY_VALUES
    };
}));
