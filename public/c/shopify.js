/**
 * Conzent → Shopify Customer Privacy bridge
 *
 * Forwards the visitor's Conzent consent choices into Shopify's Customer
 * Privacy API (setTrackingConsent), so Shopify's own tracking, checkout and
 * pixels honour the banner. Without it a Shopify store shows the banner but
 * Shopify never learns the outcome.
 *
 * Stores installed through the Conzent app for Shopify get this code inside
 * their site bundle (ScriptGenerationService::withShopifyBridge), so the app
 * embed loads one tag. A hand install puts it in theme.liquid, in <head>,
 * AFTER the Conzent loader tag:
 *   <script src="https://…/c/consent.js" data-key="YOUR-KEY"></script>
 *   <script src="https://…/c/shopify.js"></script>
 * Either way it runs once per page.
 *
 * Only a real visitor choice is ever forwarded: Shopify says consent "should
 * only be done on a visitor interaction ... and never done automatically on
 * behalf of the visitor" [shopify.dev, Customer Privacy API, read
 * 2026-12-10]. The runtime fires `conzentck_consent_update` when the visitor
 * clicks, and `conzentck_cookie_banner_load` only when a choice from an
 * earlier visit is stored. Every framework maps the visitor's own choices;
 * nothing is granted that the visitor did not grant. One update comes without
 * a click: with `gpc: true`, when the visitor's browser sends an opt-out
 * signal. It only ever refuses, and is not sent again when Shopify holds it.
 *
 * Mapping (the site's framework, _bannerConfig.default_laws):
 *   gdpr, or none : analytics → analytics, advertisement → marketing,
 *                   preferences OR functional → preferences
 *   ccpa          : sale_of_data granted only when every category is accepted
 *   gdpr_ccpa     : both of the above
 *
 * Shopify loads the Customer Privacy API on request and asynchronously
 * (`consent-tracking-api`, version 1.0). The runtime can announce consent
 * before it exists, so the latest choice is held until the API is there,
 * and nothing here may throw into the page. When Shopify already holds the
 * same choice (it reports it through currentVisitorConsent() and the
 * `visitorConsentCollected` event), it is not sent again.
 *
 * Ported from the legacy platform (legacy/app/js/shopify.js). The consent
 * events and _Store internals it relies on are produced by
 * resources/consent/js/conzent.script.js.
 */
(function () {
    "use strict";

    if (window.__cnzShopifyBridge) return;
    window.__cnzShopifyBridge = true;

    // Categories the runtime reports as true/false. The payload also carries
    // `meta` ("grant"/"revoke"), which is not a category.
    var CATEGORIES = [
        "necessary", "analytics", "advertisement", "functional",
        "preferences", "performance", "unclassified"
    ];

    var API_VERSION = "1.0";

    var pending = null;
    var apiRequested = false;
    var pollsLeft = 0;
    // What Shopify last reported through visitorConsentCollected.
    var collected = null;

    function noop() {}

    function privacyApi() {
        var shopify = window.Shopify;
        var api = shopify && shopify.customerPrivacy;
        return api && typeof api.setTrackingConsent === "function" ? api : null;
    }

    function currentLaw() {
        try {
            var config = window.conzent && window.conzent._Store && window.conzent._Store._bannerConfig;
            return config ? config.default_laws : undefined;
        } catch (e) {
            return undefined;
        }
    }

    function purposesFor(consent) {
        return {
            analytics: consent.analytics === true,
            marketing: consent.advertisement === true,
            preferences: consent.preferences === true || consent.functional === true
        };
    }

    function saleOfDataFor(consent) {
        var reported = CATEGORIES.filter(function (name) {
            return typeof consent[name] === "boolean";
        });
        return reported.length > 0 && reported.every(function (name) {
            return consent[name] === true;
        });
    }

    function trackingConsentFor(law, consent) {
        if (!consent || typeof consent !== "object" || typeof law !== "string") return null;

        if (law === "ccpa") {
            return { sale_of_data: saleOfDataFor(consent) };
        }
        var purposes = purposesFor(consent);
        if (law === "gdpr_ccpa") {
            purposes.sale_of_data = saleOfDataFor(consent);
        }
        return purposes;
    }

    // Shopify's view of the visitor, as {analytics: true|false|undefined, ...}.
    function shopifyHolds(api) {
        var state = {};
        try {
            var current = typeof api.currentVisitorConsent === "function" ? api.currentVisitorConsent() : null;
            if (current && typeof current === "object") {
                ["analytics", "marketing", "preferences", "sale_of_data"].forEach(function (name) {
                    if (current[name] === "yes") state[name] = true;
                    else if (current[name] === "no") state[name] = false;
                });
            }
        } catch (e) {}
        if (collected) {
            if (typeof collected.analyticsAllowed === "boolean") state.analytics = collected.analyticsAllowed;
            if (typeof collected.marketingAllowed === "boolean") state.marketing = collected.marketingAllowed;
            if (typeof collected.preferencesAllowed === "boolean") state.preferences = collected.preferencesAllowed;
            if (typeof collected.saleOfDataAllowed === "boolean") state.sale_of_data = collected.saleOfDataAllowed;
        }
        return state;
    }

    function alreadyHeld(api, consent) {
        var held = shopifyHolds(api);
        return Object.keys(consent).every(function (name) {
            return held[name] === consent[name];
        });
    }

    function deliver() {
        var api = privacyApi();
        if (!api || !pending) return false;

        var item = pending;
        pending = null;
        // A stored choice Shopify already holds is not sent again; a click
        // always is.
        if (item.stored && alreadyHeld(api, item.consent)) return true;
        try {
            api.setTrackingConsent(item.consent, noop);
        } catch (e) {
            // Shopify refused the call; the banner's own choice still stands.
        }
        return true;
    }

    function waitForApi() {
        if (deliver() || !pending) return;

        if (!apiRequested && window.Shopify && typeof window.Shopify.loadFeatures === "function") {
            apiRequested = true;
            try {
                window.Shopify.loadFeatures([{ name: "consent-tracking-api", version: API_VERSION }], function (error) {
                    if (!error) deliver();
                });
            } catch (e) {}
        }

        // In case the callback never comes (the theme loaded the API itself,
        // or Shopify answered with an error): look again for about ten seconds.
        if (pollsLeft === 0) {
            pollsLeft = 40;
            var poll = function () {
                if (deliver() || !pending || --pollsLeft <= 0) {
                    pollsLeft = 0;
                    return;
                }
                setTimeout(poll, 250);
            };
            setTimeout(poll, 250);
        }
    }

    function forward(stored) {
        return function (event) {
            var consent = trackingConsentFor(currentLaw(), event && event.detail);
            if (!consent) return;

            pending = { consent: consent, stored: stored || event.detail.gpc === true };
            waitForApi();
        };
    }

    document.addEventListener("conzentck_consent_update", forward(false));
    document.addEventListener("conzentck_cookie_banner_load", forward(true));
    document.addEventListener("visitorConsentCollected", function (event) {
        if (event && event.detail && typeof event.detail === "object") collected = event.detail;
    });
})();
