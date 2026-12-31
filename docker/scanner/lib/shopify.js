/**
 * Ask a Shopify storefront what it knows about the visitor's consent, through
 * Shopify's Customer Privacy API. The API comes only on request
 * (`consent-tracking-api`, version 1.0), so it is asked for here when the page
 * has not done so yet, and waited for up to maxWaitMs.
 *
 * It only reads: setTrackingConsent is never called, because recording a
 * choice is for a visitor. Nothing is clicked.
 */
async function probeShopifyInPage(page, maxWaitMs) {
  return page.evaluate(async (maxWait) => {
    const start = performance.now();
    const shopify = window.Shopify && typeof window.Shopify === 'object' ? window.Shopify : null;
    const storefront = !!shopify && typeof shopify.shop === 'string' && shopify.shop !== '';
    const api = () => {
      const found = shopify && shopify.customerPrivacy;
      return found && typeof found.setTrackingConsent === 'function' ? found : null;
    };

    if (storefront && !api() && typeof shopify.loadFeatures === 'function') {
      try {
        shopify.loadFeatures([{ name: 'consent-tracking-api', version: '1.0' }], () => {});
      } catch { /* the wait below ends without it */ }
    }
    while (storefront && !api() && performance.now() - start < maxWait) {
      await new Promise((r) => setTimeout(r, 100));
    }

    const privacy = api();
    const ask = (name) => {
      try {
        return privacy && typeof privacy[name] === 'function' ? privacy[name]() : null;
      } catch {
        return null;
      }
    };

    // The page wrote the answers: only the values we expect go on.
    const yesNo = (value) => (typeof value === 'boolean' ? value : null);
    const held = ask('currentVisitorConsent');
    const answer = (name) => (held && typeof held === 'object' && ['yes', 'no', ''].includes(held[name]) ? held[name] : null);
    return {
      storefront,
      bridge_present: window.__cnzShopifyBridge === true,
      api_present: privacy !== null,
      consent: {
        analytics: answer('analytics'),
        marketing: answer('marketing'),
      },
      allowed: {
        analytics: yesNo(ask('analyticsProcessingAllowed')),
        marketing: yesNo(ask('marketingAllowed')),
      },
      wait_ms: Math.round(performance.now() - start),
    };
  }, maxWaitMs);
}

module.exports = { probeShopifyInPage };
