// SPDX-License-Identifier: GPL-3.0-or-later
/*
 * AxiTrace storefront bootstrap for OpenCart. Reads the JSON block
 * <script type="application/json" id="axitrace-opencart-config"> rendered by the extension and
 * loads the AxiTrace SDK. No jQuery, no theme selectors, no dataLayer, no direct calls to ad tags.
 */
(function (window, document) {
    'use strict';

    if (window.__axitraceOpenCartInit) {
        return;
    }
    window.__axitraceOpenCartInit = true;

    var node = document.getElementById('axitrace-opencart-config');
    if (!node) {
        return;
    }
})(window, document);
