window._cnzVersion = "13.11";

/* These helpers live ABOVE the early-blocker guard on purpose. The guard is
   skipped whenever the loader ran first, because the loader sets
   is_consent_loaded itself, and the main script below the guard calls these
   on every page. Defining them inside the guard meant that on every
   loader-based site they did not exist, and the first third-party script to
   set its src threw "window.cnzRememberType is not a function". */

/**
 * Blocking a script overwrites its `type`, and that attribute is the only
 * record that it was a module. Replayed as a classic script, a module
 * throws on its first `import`, `export` or `import.meta` and never runs,
 * which is how a third-party widget shipped as a module stopped working.
 * So the original is kept in `data-cnz-type` before anything overwrites it,
 * written once so a second pass over an already-blocked tag cannot record
 * our own placeholder as the original.
 */
window.cnzRememberType = function (el) {
  try {
    if (!el || el.hasAttribute("data-cnz-type")) return;
    el.setAttribute("data-cnz-type", el.getAttribute("type") || "");
  } catch (e) {}
};

/**
 * What a blocked tag's `type` must be when it runs. An empty string is a
 * real answer, not a missing one: it is what a plain <script> carries, and
 * assigning "" leaves the browser's default (classic) in place.
 */
window.cnzOriginalType = function (el) {
  try {
    if (!el) return "";
    if (el.hasAttribute("data-cnz-type")) {
      return el.getAttribute("data-cnz-type") || "";
    }
    var current = el.getAttribute("type") || "";
    // Never hand back one of our own placeholders as if it were the page's.
    if (
      current === "text/plain" ||
      current === "javascript/blocked"
    ) {
      return "";
    }

    return current;
  } catch (e) {
    return "";
  }
};

/**
 * Copy the page's own attributes onto the replacement tag. Only the ones we
 * set ourselves are skipped, plus `id` (a duplicate id in the document is
 * worse than a missing one) and the three we assign explicitly. Everything
 * else belongs to the third party: `crossorigin` and `integrity` decide
 * whether the file is allowed to run at all, `nomodule` and
 * `referrerpolicy` change how it loads, and most widgets read their own
 * `data-*` attributes for configuration. The old list named six attributes
 * to keep and silently dropped every other one.
 */
window.cnzCopyScriptAttrs = function (from, to) {
  try {
    var names = from.getAttributeNames ? from.getAttributeNames() : [];
    for (var i = 0; i < names.length; i++) {
      var name = names[i];
      if (
        name === "id" ||
        name === "src" ||
        name === "type" ||
        name === "data-cnz-type"
      ) {
        continue;
      }
      if (to.hasAttribute(name)) continue;
      to.setAttribute(name, from.getAttribute(name));
    }
  } catch (e) {}
};

/**
 * Cookies a site cannot work without, which the runtime must never delete.
 *
 * A basket, a login, a checkout, a CSRF token or a bot-protection pass is
 * strictly necessary and needs no consent, so removing one is never a
 * privacy win and is always a broken site. Deleting them is how a visitor
 * who rejected cookies had a shop's `cart` cookie removed on the next page
 * load, so the basket emptied itself moments after the first item went in.
 *
 * Checked inside Conzent_Cookie.erase(), so every deletion path is covered,
 * including ones added later. Three sources count as protected: this list
 * of platform cookies (scans never add anything to a basket, so `cart` is
 * rarely in a site's own cookie list), the site's own necessary category,
 * and the site's allowed-cookie list. Conzent's own cookies are never
 * protected, because consent renewal has to be able to erase them.
 *
 * @param {string} name
 * @param {string[]} necessaryNames  cookie names the site files as necessary
 * @param {string[]} allowedNames    the site's allowed-cookie list
 */
window.cnzIsProtectedCookie = function (name, necessaryNames, allowedNames) {
  try {
    name = String(name || "").trim();
    if (name === "") return false;

    if (window.cnzIsOwnCookie(name)) return false;

    if ((necessaryNames || []).indexOf(name) !== -1) return true;
    if ((allowedNames || []).indexOf(name) !== -1) return true;

    var exact = [
      // Shopify: basket, checkout, customer session, locale, bot checks
      "cart", "cart_sig", "cart_ts", "cart_ver", "cart_currency",
      "checkout", "checkout_token", "checkout_session_lookup",
      "secure_customer_sig", "_secure_session_id", "customer_account_new_login",
      "customer_auth_provider", "customer_auth_session_created_at",
      "localization", "keep_alive", "_shopify_essential", "_tracking_consent",
      "_cmp_a", "storefront_digest", "shopify_pay_redirect", "_pay_session",
      "master_device_id", "previous_step", "discount_code", "_identity_session",
      // WooCommerce and WordPress
      "woocommerce_cart_hash", "woocommerce_items_in_cart",
      "wordpress_test_cookie",
      // Magento
      "form_key", "mage-cache-sessid", "private_content_version",
      "section_data_ids", "store", "X-Magento-Vary",
      // Server sessions and CSRF
      "PHPSESSID", "JSESSIONID", "ASP.NET_SessionId", "laravel_session",
      "XSRF-TOKEN", "csrftoken", "sessionid", "svSession",
      // Bot protection and load balancing
      "__cf_bm", "cf_clearance", "_cfuvid", "__cflb", "ak_bmsc", "bm_sv",
    ];
    if (exact.indexOf(name) !== -1) return true;

    var prefixes = [
      "checkout_session_token", "identity-state",
      "wp_woocommerce_session_", "wc_cart_hash_", "wc_fragments_",
      "wordpress_logged_in_", "wordpress_sec_", "wp-settings-",
      "mage-cache-storage", "PrestaShop-", "__Host-",
    ];
    for (var i = 0; i < prefixes.length; i++) {
      if (name.indexOf(prefixes[i]) === 0) return true;
    }

    return false;
  } catch (e) {
    // Unsure means keep it: deleting a cookie that mattered costs a sale.
    return true;
  }
};

/**
 * Conzent's own cookies: the visitor's choice, its TCF string and the ids
 * that log it. Consent renewal may erase them. Removing a category the
 * visitor refused never does, whatever category a site's cookie list happens
 * to file them under; a list that files the TCF string as functional would
 * otherwise delete the record of the refusal itself.
 */
window.cnzIsOwnCookie = function (name) {
  return (
    [
      "conzentConsent",
      "conzentConsentPrefs",
      "conzent_id",
      "lastRenewedDate",
      "conzent_variant",
      "euconsent-v2",
      "euconsent",
      "conzent_tcfca",
    ].indexOf(String(name || "").trim()) !== -1
  );
};

/**
 * True when a document.cookie write removes the cookie instead of storing
 * it: a Max-Age of zero or less or, without a usable Max-Age, an Expires
 * date already past. Max-Age wins over Expires, as it does in the browser.
 *
 * The cookie interceptors let these through whatever the visitor chose.
 * Removing a tracking cookie never needs consent, and holding the removal
 * like a new write kept the very cookie the visitor had just refused, both
 * our own clean-up and the one an analytics tag runs when consent is
 * withdrawn.
 */
window.cnzIsCookieDeletion = function (value) {
  try {
    var attrs = String(value).split(";").slice(1);
    var expires = null;
    for (var i = 0; i < attrs.length; i++) {
      var eq = attrs[i].indexOf("=");
      if (eq === -1) continue;
      var key = attrs[i].slice(0, eq).trim().toLowerCase();
      var val = attrs[i].slice(eq + 1).trim();
      if (key === "max-age") {
        var seconds = parseInt(val, 10);
        if (!isNaN(seconds)) return seconds <= 0;
      } else if (key === "expires") {
        expires = Date.parse(val);
      }
    }
    return expires !== null && !isNaN(expires) && expires <= Date.now();
  } catch (e) {
    return false;
  }
};

/**
 * Run `fn` once the page has a <body>, and never more than once.
 *
 * Everything the runtime does after load (show the banner, apply a returning
 * visitor's saved choices, release the scripts the loader held) runs in one
 * delayed callback, and its first line inserts the banner into <body>. On a
 * script-heavy page the delay ran out while the parser was still in <head>:
 * that insert threw "Cannot read properties of null (reading
 * 'insertAdjacentHTML')" and the rest of the callback never ran. A first-time
 * visitor got no banner and so no way to consent; a visitor who had consented
 * kept every held script blocked. A longer delay is no cure: a slow enough
 * <head> outlasts any fixed delay.
 *
 * @param {Function} fn
 * @param {Document} [doc] the document to wait on; tests pass their own
 */
window.cnzWhenBody = function (fn, doc) {
  doc = doc || document;
  var done = false;
  var run = function () {
    if (done || !doc.body) return false;
    done = true;
    fn();
    return true;
  };

  if (run()) return;

  if (doc.readyState === "loading") {
    doc.addEventListener("DOMContentLoaded", run);
    return;
  }

  // Parsing is over and there is still no <body> (a page that builds its own
  // with script). Keep looking for a while rather than giving up the banner.
  var tries = 0;
  var poll = function () {
    if (run() || ++tries > 200) return;
    setTimeout(poll, 50);
  };
  setTimeout(poll, 50);
};

/**
 * Whether this document is one the bundle cannot work in, decided before
 * anything below runs.
 *
 * A host can lock document.cookie. Shopify's custom pixel sandbox does: it
 * swaps in a non-configurable accessor that proxies to the parent page, and a
 * tag manager container running in that sandbox can inject this bundle. The
 * cookie interceptor then threw "Cannot redefine property: cookie" on every
 * page load. Such a frame has no page to show a banner on, and running the
 * runtime there would log pageviews and write cookies from an invisible
 * document, so the bundle stands down without a word.
 *
 * Only when the bundle would install the interceptor itself: once the loader
 * has installed its own, the descriptor is not ours to judge.
 */
window._cnzStandDown = (function () {
  try {
    if (typeof window._cnzCookieBlockerLoaded !== "undefined") return false;
    var own = Object.getOwnPropertyDescriptor(document, "cookie");
    return !!own && own.configurable === false;
  } catch (e) {
    return false;
  }
})();

/**
 * A WordPress admin page, login page or page builder is not a visitor's page.
 *
 * The bundle holds scripts until the visitor has chosen. A page builder is a
 * bundle of scripts that edits on the public address (?et_fb=1 and friends),
 * so with the runtime present the builder never starts. The loader makes the
 * same decision by the same rule; this copy is for installs where the loader
 * never runs, such as a tag manager that injects the bundle directly.
 *
 * A builder address only counts for someone WordPress has logged in (the
 * wp-settings cookie, the one login trace a script can read). Anyone can
 * append ?et_fb=1 to a link, and a parameter alone must never switch consent
 * management off for a visitor. An admin or login page needs no such proof.
 *
 * Returns the reason, or "" for a visitor's page.
 */
window._cnzEditorContext = function (W) {
  try {
    var L = W.location;
    var p = String(L.pathname || "").toLowerCase();
    if ((p + "/").indexOf("/wp-admin/") !== -1) return "admin";
    if (/\/wp-(login|signup|activate)\.php$/.test(p)) return "login";
    try {
      if (
        W.parent &&
        W.parent !== W &&
        (String(W.parent.location.pathname || "").toLowerCase() + "/").indexOf("/wp-admin/") !== -1
      ) {
        return "admin-frame";
      }
    } catch (e) {
      // A parent on another origin cannot be read, and is not our admin.
    }
    if (!/(?:^|;\s*)wp-settings-(?:time-)?\d+=/.test(String(W.document.cookie || ""))) return "";
    var keys = (
      "et_fb et_bfb et_tb et_pb_preview et_block_layout_preview " +
      "elementor-preview elementor_library fl_builder bricks ct_builder oxygen_iframe " +
      "breakdance breakdance_iframe vc_editable vc_action vcv-editable " +
      "brizy-edit brizy-edit-iframe tve fb-edit zionbuilder-preview " +
      "siteorigin_panels_live_editor customize_changeset_uuid customize_theme"
    ).split(" ");
    var q = String(L.search || "").replace(/^\?/, "").split("&");
    for (var i = 0; i < q.length; i++) {
      var n = q[i].split("=")[0];
      try {
        n = decodeURIComponent(n);
      } catch (e) {
        // A malformed escape is not one of our keys.
      }
      if (n && keys.indexOf(n) !== -1) return "builder";
    }
  } catch (e) {
    // No location or no document: nothing to decide from.
  }
  return "";
};

(function () {
  // A value the loader or the check above already set is kept.
  if (window._cnzStandDown) return;
  var ctx = window._cnzEditorContext(window);
  if (ctx) window._cnzStandDown = "wordpress-" + ctx;
})();

// Advanced Consent Mode's Google tag hosts, set on every load. The early
// blocker below is skipped when the loader (/c/consent.js) already ran, which
// is every normal install, so the list cannot live only inside it: the later
// checks (cnzIsAdvancedGoogleTag) read it from here. Empty in Basic mode.
window._cnzGoogleTagHosts = "__GOOGLE_HOSTS__";

if (!window._cnzStandDown && typeof window.is_consent_loaded === "undefined") {
  /**
   * -- Early Iframe/Script Blocker --------------------------------------
   * Runs immediately during HTML parsing (before <body> is fully parsed).
   * Intercepts iframes and third-party scripts as the parser adds them to
   * the DOM, BEFORE the browser fetches their src. No HTML changes needed.
   *
   * Flow:
   *   1. MutationObserver catches elements as parser adds them
   *   2. iframe src -> saved to data-cnz-src, src set to about:blank, hidden
   *   3. third-party scripts -> type changed to text/plain (prevents execution)
   *   4. After consent, Conzent_Blocker.runScripts() restores them
   */
  window._cnzBlockedEls = [];
  window._cnzConsentGiven = false;


  (function () {
    var ownOrigin = location.hostname;
    var ownScript = document.currentScript ? document.currentScript.src : "";

    // In Advanced Consent Mode (allow_tag_fire=1), Google tag scripts are
    // whitelisted — they load immediately with consent defaults set to
    // 'denied' and send cookieless pings until consent is granted.
    // In Basic mode (allow_tag_fire=0), Google scripts are blocked like
    // any other third-party script until consent is given.
    var _cnzGoogleHosts = window._cnzGoogleTagHosts || [];

    // User-defined script whitelist — populated from version.json by loader
    window._cnzAllowedScripts = window._cnzAllowedScripts || [];

    function _cnzIsAllowed(src) {
      for (var i = 0; i < window._cnzAllowedScripts.length; i++) {
        if (src.indexOf(window._cnzAllowedScripts[i]) !== -1) return true;
      }
      return false;
    }

    function isThirdParty(src) {
      if (!src || src === "" || src === "about:blank") return false;
      try {
        var url = new URL(src, location.href);
        // Same origin = not third-party
        if (url.hostname === ownOrigin || url.hostname === "") return false;
        // Don't block the OCI script itself
        if (ownScript && src.indexOf(ownScript) !== -1) return false;
        // Allow Google tag scripts -- GCM consent state controls their behavior
        for (var g = 0; g < _cnzGoogleHosts.length; g++) {
          if (url.hostname === _cnzGoogleHosts[g]) return false;
        }
        // Allow user-defined whitelisted scripts
        if (_cnzIsAllowed(src)) return false;
        return true;
      } catch (e) {
        return false;
      }
    }

    var observer = new MutationObserver(function (mutations) {
      if (window._cnzConsentGiven) return;
      for (var i = 0; i < mutations.length; i++) {
        var nodes = mutations[i].addedNodes;
        for (var j = 0; j < nodes.length; j++) {
          var el = nodes[j];
          if (!el.tagName) continue;
          var tag = el.tagName.toLowerCase();

          // Block iframes with third-party src
          if (tag === "iframe") {
            var src = el.getAttribute("src") || "";
            if (src && src !== "about:blank" && isThirdParty(src)) {
              // Capture dimensions from HTML attributes or inline style before hiding
              var iw = el.getAttribute("width") || el.style.width || "";
              var ih = el.getAttribute("height") || el.style.height || "";
              el.setAttribute("data-cnz-src", src);
              el.setAttribute("data-cnz-blocked", "pre-consent");
              el.setAttribute("data-blocked", "yes");
              if (iw) el.setAttribute("data-cnz-width", iw);
              if (ih) el.setAttribute("data-cnz-height", ih);
              if (!el.hasAttribute("data-consent")) {
                el.setAttribute("data-consent", "marketing");
              }
              el.removeAttribute("src");
              el.style.display = "none";
              window._cnzBlockedEls.push(el);
            } else if (
              (!src || src === "about:blank") &&
              el.getAttribute("data-cnz-src") &&
              !el.hasAttribute("data-cnz-blocked")
            ) {
              // Consent-safe markup: data-cnz-src and no src, so the browser
              // has nothing to fetch. Held like the rest, with the page's own
              // style kept for the release (the same as the loader does).
              var mw = el.getAttribute("width") || el.style.width || "";
              var mh = el.getAttribute("height") || el.style.height || "";
              el.setAttribute("data-cnz-markup", "yes");
              el.setAttribute("data-cnz-style", el.getAttribute("style") || "");
              el.setAttribute("data-cnz-blocked", "pre-consent");
              el.setAttribute("data-blocked", "yes");
              if (mw) el.setAttribute("data-cnz-width", mw);
              if (mh) el.setAttribute("data-cnz-height", mh);
              if (!el.hasAttribute("data-consent")) {
                el.setAttribute("data-consent", "marketing");
              }
              el.style.display = "none";
              if (window._cnzBlockedEls.indexOf(el) === -1) {
                window._cnzBlockedEls.push(el);
              }
            }
          }

          // Block third-party scripts (not type=application/json, not oci script)
          if (tag === "script") {
            var scriptSrc = el.getAttribute("src") || "";
            if (scriptSrc && isThirdParty(scriptSrc)) {
              var scriptType = (el.getAttribute("type") || "").toLowerCase();
              if (
                scriptType !== "application/json" &&
                scriptType !== "application/ld+json" &&
                scriptType !== "text/plain" &&
                scriptType !== "javascript/blocked"
              ) {
                el.setAttribute("data-cnz-src", scriptSrc);
                el.setAttribute("data-cnz-blocked", "pre-consent");
                el.setAttribute("data-blocked", "yes");
                if (!el.hasAttribute("data-consent")) {
                  el.setAttribute("data-consent", "marketing");
                }
                // Remember what this tag was before we neutralise it. Setting
                // type to text/plain overwrites the only record of type
                // "module", and a module replayed as a classic script throws
                // on its first import or export.
                window.cnzRememberType(el);
                el.type = "text/plain";
                window._cnzBlockedEls.push(el);
              }
            }
          }
        }
      }
    });

    // Start observing immediately -- catches elements as the HTML parser adds them
    observer.observe(document.documentElement, {
      childList: true,
      subtree: true,
    });

    // Store observer reference so it can be disconnected after consent
    window._cnzEarlyObserver = observer;
  })();
}

// -- Cookie-name blocker --------------------------------------------
// Intercepts document.cookie writes to prevent known tracking cookies
// (e.g. _fbp, _ga) from being set by inline scripts before consent.
// Blocked writes are queued and replayed after consent if the category
// was granted.

// Known tracking cookie names, each with the category that must be granted
// before one may be stored. Outside the guard because the runtime also reads
// it to remove these cookies from a category the visitor refused, and on
// loader-based sites the loader's own interceptor runs instead of this one.
//
// On a loader install the loader's interceptor is the one that holds writes,
// and it reads the array the loader exposed here. The site's list goes into
// that same array, so its own rules hold from this moment; assigning a new
// array left the loader blocking by its built-in list alone. An empty list
// changes nothing, so a table with nothing enabled cannot switch
// name-blocking off.
(function () {
  var siteList = [BLOCKED_COOKIE_PATTERNS];
  var live = window._cnzTrackerCookiePatterns;
  if (Object.prototype.toString.call(live) === "[object Array]") {
    if (siteList.length > 0) {
      live.length = 0;
      for (var i = 0; i < siteList.length; i++) live.push(siteList[i]);
    }
  } else {
    window._cnzTrackerCookiePatterns = siteList;
  }
})();

if (!window._cnzStandDown && typeof window._cnzCookieBlockerLoaded === "undefined") {
  window._cnzCookieBlockerLoaded = true;
  window._cnzBlockedCookies = [];

  var _cnzBlockedCookiePatterns = window._cnzTrackerCookiePatterns;

  if (_cnzBlockedCookiePatterns.length > 0) {
    var _cnzOrigCookieDesc =
      Object.getOwnPropertyDescriptor(Document.prototype, "cookie") ||
      Object.getOwnPropertyDescriptor(HTMLDocument.prototype, "cookie");

    if (_cnzOrigCookieDesc && _cnzOrigCookieDesc.set) {
      Object.defineProperty(document, "cookie", {
        get: function () {
          return _cnzOrigCookieDesc.get.call(this);
        },
        set: function (val) {
          // _cnzConsentGiven is only set when blocking stands down entirely
          // (the pageview-limit kill switch). Otherwise each cookie waits for
          // its own category: a visitor who has not chosen, or who refused
          // marketing, must not get _fbp because analytics was accepted.
          // A write that removes a cookie is never held.
          if (
            !window._cnzConsentGiven &&
            !window.cnzIsCookieDeletion(val)
          ) {
            var name = val.split("=")[0].trim();
            for (var i = 0; i < _cnzBlockedCookiePatterns.length; i++) {
              try {
                if (new RegExp(_cnzBlockedCookiePatterns[i].p).test(name)) {
                  if (
                    typeof window._cnzCategoryGranted === "function" &&
                    window._cnzCategoryGranted(_cnzBlockedCookiePatterns[i].c)
                  ) {
                    break;
                  }
                  window._cnzBlockedCookies.push({
                    v: val,
                    c: _cnzBlockedCookiePatterns[i].c,
                  });
                  return; // silently block
                }
              } catch (e) {
                // invalid regex -- skip
              }
            }
          }
          _cnzOrigCookieDesc.set.call(this, val);
        },
        configurable: true,
      });

      // Replay blocked cookies after consent -- called from cnz._AcceptAll / cnz._Accept
      window._cnzReplayBlockedCookies = function (grantedCategories) {
        if (!window._cnzBlockedCookies.length) return;
        var remaining = [];
        for (var i = 0; i < window._cnzBlockedCookies.length; i++) {
          var entry = window._cnzBlockedCookies[i];
          if (grantedCategories.indexOf(entry.c) !== -1) {
            _cnzOrigCookieDesc.set.call(document, entry.v);
          } else {
            remaining.push(entry);
          }
        }
        window._cnzBlockedCookies = remaining;
      };
    }
  }
}
// -- End cookie-name blocker ----------------------------------------

// -- End early blocker guard --------------------------------------
// Main consent script runs regardless of whether the early blocker ran
// (the CMP loader sets is_consent_loaded before this script loads)

if (!window._cnzStandDown && typeof window._cnzMainLoaded === "undefined") {
  window._cnzMainLoaded = true;

  [IAB2_STUB](() => {
    [IAB2_SCRIPT];

    window.is_consent_loaded = true;

    const CNZ_config = {
      settings: [SETTINGS],

      displayBanner: "[DISPLAY_BANNER]",

      currentLang: (function () {
        // 1. hreflang: most specific for multi-language sites (html lang is often hardcoded)
        var hreflangs = document.querySelectorAll(
          'link[rel="alternate"][hreflang]',
        );
        if (hreflangs.length > 0) {
          var loc = window.location.href
            .replace(/[#?].*$/, "")
            .replace(/\/+$/, "");
          for (var i = 0; i < hreflangs.length; i++) {
            var href = (hreflangs[i].getAttribute("href") || "")
              .replace(/[#?].*$/, "")
              .replace(/\/+$/, "");
            if (href && loc === href && hreflangs[i].hreflang !== "x-default") {
              return hreflangs[i].hreflang;
            }
          }
        }

        // 2. HTML lang attribute
        var htmlLang = document.documentElement.lang;
        if (htmlLang) return htmlLang;

        // 3. Content-Language meta tag
        var metaLang = document.querySelector(
          'meta[http-equiv="content-language"]',
        );
        if (metaLang && metaLang.content) return metaLang.content;

        // 4. Browser language
        return navigator.language || "";
      })(),

      gpcStatus: !!navigator.globalPrivacyControl,

      user_site: [USER_SITE],

      currentTarget: "[GEO_TARGET]",

      in_eu: false,

      // Two-letter code of a US visitor's state, "" when unknown
      us_state: "",

      allowed_domains: [ALLOWED_DOMAINS],

      providers_to_block: [PROVIDERS_BLOCKED],

      cookiesCategories: [COOKIES_CATEGORIES],

      cookies: [SITE_COOKIES_LIST],

      publisherCountry: "[PUBLISHER_COUNTRY]",

      placeholder_trans: [PLACEHOLDER_TRANS],

      placeholderText: "[PLACEHOLDER_TEXT]",

      prefered_langs: [PREFERED_LANGS],

      default_lang: "[DEFAULT_LANG]",

      main_lang: "[MAIN_LANG]",

      ccpa_setting: [CCPA_SETTINGS],
      debug_mode: [DEBUG_MODE],
      blockall_iframe: [BLOCK_IFRAMES],
      cross_domain: [CROSS_DOMAINS],
      // 1: conzent_id and lastRenewedDate are created when the visitor
      // chooses, not on the first page view (see CONSENT-ID-START).
      id_on_choice: [ID_ON_CHOICE],
      // 1: a US visitor's opt-out decides every signal (see US-OPT-OUT-START).
      us_opt_out: [US_OPT_OUT],
    };

    // Guard: ensure settings is always an object with required arrays/defaults
    if (!CNZ_config.settings || Array.isArray(CNZ_config.settings)) {
      CNZ_config.settings = {};
    }
    var _sd = CNZ_config.settings;
    if (!_sd.allowed_scripts) _sd.allowed_scripts = [];
    if (!_sd.allowed_categories) _sd.allowed_categories = ["necessary"];
    if (!_sd.allowed_cookies) _sd.allowed_cookies = [];
    if (!_sd.cookieTypes) _sd.cookieTypes = [];
    if (!_sd.beaconsList) _sd.beaconsList = [];
    if (!_sd.cookiesList) _sd.cookiesList = [];
    if (!_sd.geo_target_selected) _sd.geo_target_selected = [];
    if (!_sd.allowedVendors) _sd.allowedVendors = [];
    if (!_sd.allowedGoogleVendors) _sd.allowedGoogleVendors = [];

    // Feed the merged whitelist (built-in defaults + user entries) to the
    // early blocker. On loader installs version.json already populated
    // _cnzAllowedScripts; on GTM installs this settings block is the only
    // source, so without this bridge the early blocker never honours the
    // whitelist there.
    if (_sd.allowed_scripts.length) {
      var _wl = window._cnzAllowedScripts || [];
      for (var _wi = 0; _wi < _sd.allowed_scripts.length; _wi++) {
        if (_wl.indexOf(_sd.allowed_scripts[_wi]) === -1) {
          _wl.push(_sd.allowed_scripts[_wi]);
        }
      }
      window._cnzAllowedScripts = _wl;

      // Retroactively restore whitelisted elements the early blocker caught
      // before this script ran. A blocked script tag never executes once its
      // type is text/plain, so it is recreated rather than mutated.
      if (window._cnzBlockedEls && window._cnzBlockedEls.length) {
        var _wlKept = [];
        for (var _wj = 0; _wj < window._cnzBlockedEls.length; _wj++) {
          var _wlEl = window._cnzBlockedEls[_wj];
          var _wlSrc =
            _wlEl.getAttribute("data-cnz-src") ||
            _wlEl.getAttribute("src") ||
            "";
          var _wlMatch = false;
          for (var _wk = 0; _wk < _wl.length; _wk++) {
            if (_wlSrc && _wlSrc.indexOf(_wl[_wk]) !== -1) {
              _wlMatch = true;
              break;
            }
          }
          if (_wlMatch) {
            if (_wlEl.tagName === "SCRIPT") {
              var _wlNs = cnzNonce(document.createElement("script"));
              // Everything the page put on the tag comes back with it: the
              // type first, because a module rebuilt as a classic script
              // throws instead of running, then the rest of its attributes.
              var _wlType = window.cnzOriginalType(_wlEl);
              if (_wlType) _wlNs.type = _wlType;
              window.cnzCopyScriptAttrs(_wlEl, _wlNs);
              _wlNs.src = _wlSrc;
              // A module is deferred by definition; forcing async on one
              // changes the order the page's own scripts run in.
              if (_wlType !== "module") _wlNs.async = true;
              if (_wlEl.parentNode) {
                _wlEl.parentNode.insertBefore(_wlNs, _wlEl);
                _wlEl.parentNode.removeChild(_wlEl);
              } else {
                (document.head || document.documentElement).appendChild(_wlNs);
              }
            } else if (_wlEl.tagName === "IFRAME") {
              _wlEl.src = _wlSrc;
              _wlEl.style.display = "";
              _wlEl.removeAttribute("data-cnz-blocked");
              _wlEl.removeAttribute("data-blocked");
            }
          } else {
            _wlKept.push(_wlEl);
          }
        }
        window._cnzBlockedEls = _wlKept;
      }
    }

    // Privacy framework rules map — geo-aware behaviour per visitor country
    var _cnzFrameworkRules = [FRAMEWORK_RULES];

    // ── CONSENT-ID-START ──────────────────────────────────────────────────
    // conzent_id ties a visitor's choices to their consent record. By default
    // it is created here, on the first page view. With id_on_choice it is
    // created together with the choice (cnzSaveConsent), so nothing that
    // identifies the visitor is stored before they choose.
    var _cnzCid =
      (document.cookie.match(/(?:^|;\s*)conzent_id=([^;]*)/) || [])[1] || "";
    if (!_cnzCid && CNZ_config.id_on_choice != 1) {
      _cnzCid =
        "cnz_" +
        Math.random().toString(36).substr(2, 9) +
        Date.now().toString(36);
      document.cookie =
        "conzent_id=" + _cnzCid + ";path=/;max-age=31536000;SameSite=Lax";
    }

    // A stored choice: accept, reject or a saved selection.
    function cnzHasStoredChoice() {
      return /(?:^|;\s*)conzentConsent(?:Prefs)?=[^;\s]/.test(document.cookie);
    }

    // A/B variant selection -- deterministic based on conzent_id hash
    var _cnzAbVariants = [AB_VARIANTS];
    // Position (from 1) of the variant this visitor sees; 0 without a test.
    var _cnzVariantPos = 0;
    window._cnzVariantId = "";

    // The variant at `point` on the line of all weights laid end to end.
    function cnzVariantAt(point) {
      var total = 0,
        acc = 0,
        i;
      for (i = 0; i < _cnzAbVariants.length; i++) total += _cnzAbVariants[i].w;
      for (i = 0; i < _cnzAbVariants.length; i++) {
        acc += _cnzAbVariants[i].w;
        if (point % total < acc) return i + 1;
      }
      return 0;
    }

    function cnzVariantOfId(id) {
      // djb2 hash
      var h = 5381;
      for (var i = 0; i < id.length; i++) {
        h = ((h << 5) + h + id.charCodeAt(i)) >>> 0;
      }
      return cnzVariantAt(h);
    }

    // Until the visitor chooses there is no id to pick a variant from, so a
    // session cookie holds the variant's number. Every visitor who sees that
    // variant has the same number, so it identifies nobody.
    function cnzKeepVariant() {
      if (!_cnzVariantPos) return;
      document.cookie =
        "conzent_variant=" +
        _cnzVariantPos +
        ";path=/;SameSite=Lax" +
        ("https:" === window.location.protocol ? ";secure" : "");
    }

    if (_cnzAbVariants.length > 1) {
      if (CNZ_config.id_on_choice != 1 || (_cnzCid && cnzHasStoredChoice())) {
        _cnzVariantPos = cnzVariantOfId(_cnzCid);
      } else {
        _cnzVariantPos = parseInt(
          (document.cookie.match(/(?:^|;\s*)conzent_variant=(\d+)/) || [])[1] ||
            0,
          10,
        );
        if (!_cnzAbVariants[_cnzVariantPos - 1]) {
          _cnzVariantPos = _cnzCid
            ? cnzVariantOfId(_cnzCid)
            : cnzVariantAt(Math.floor(Math.random() * 4294967296));
        }
        cnzKeepVariant();
      }
      var _v = _cnzAbVariants[_cnzVariantPos - 1];
      if (_v) {
        window._cnzVariantId = _v.id;
        // Merge pre-rendered variant config over defaults
        if (_v.cfg && typeof CNZ_config.settings === "object") {
          var _s = CNZ_config.settings;
          for (var _p in _v.cfg) {
            if (_v.cfg.hasOwnProperty(_p)) _s[_p] = _v.cfg[_p];
          }
        }
      }
    }

    // The id for a first choice. During an A/B test it is one that hashes to
    // the variant the visitor chose on, so they keep seeing that variant and
    // a later choice is credited to it.
    function cnzNewConsentId() {
      var id = conzentRandomKey();
      for (
        var n = 0;
        _cnzVariantPos && n < 2000 && cnzVariantOfId(id) !== _cnzVariantPos;
        n++
      ) {
        id = conzentRandomKey();
      }
      return id;
    }

    // id_on_choice: cookies left from before the switch, or from a choice
    // that has expired, go when there is no choice they belong to.
    function cnzDropUnusedId() {
      if (!cnzHasStoredChoice()) {
        if (accessCookie("conzent_id")) Conzent_Cookie.erase("conzent_id");
        if (accessCookie("lastRenewedDate")) {
          Conzent_Cookie.erase("lastRenewedDate");
        }
      }
      if (_cnzAbVariants.length < 2 && accessCookie("conzent_variant")) {
        Conzent_Cookie.erase("conzent_variant");
      }
    }
    // ── CONSENT-ID-END ────────────────────────────────────────────────────

    window.conzent = window.conzent || {};

    var cnz = window.conzent;

    cnz._Store = {
      _backupNodes: [],

      _providersToBlock: CNZ_config.providers_to_block,

      _categories: CNZ_config.cookiesCategories,

      _bannerConfig: CNZ_config.settings,
    };

    try {
      ((cnz._CreateElementBackup = document.createElement),
        (document.createElement = function () {
          for (var t, e = arguments.length, r = new Array(e), n = 0; n < e; n++)
            r[n] = arguments[n];

          var o = (t = cnz._CreateElementBackup).call.apply(
            t,
            [document].concat(r),
          );

          if ("script" !== o.nodeName.toLowerCase()) return o;

          var s = o.setAttribute.bind(o);

          return (
            Object.defineProperties(o, {
              src: {
                get: function () {
                  return o.getAttribute("src") || "";
                },

                set: function (t) {
                  if (c_cn(o, t)) {
                    window.cnzRememberType(o);
                    s("type", "javascript/blocked");
                  }

                  return s("src", t), !0;
                },

                configurable: !0,
              },

              type: {
                get: function () {
                  return o.getAttribute("type") || "";
                },

                set: function (t) {
                  if (c_cn(o)) {
                    // A blocked tag being told what it is. This is the only
                    // moment "module" is ever stated for a script the page
                    // builds in JavaScript, which is how app embeds inject
                    // their widgets, so it is recorded before the placeholder
                    // takes its place.
                    try {
                      if (!o.hasAttribute("data-cnz-type")) {
                        o.setAttribute("data-cnz-type", t || "");
                      }
                    } catch (e) {}
                    t = "javascript/blocked";
                  }

                  return s("type", t), !0;
                },

                configurable: !0,
              },
            }),
            (o.setAttribute = function (t, e) {
              if ("type" === t || "src" === t) return (o[t] = e);

              (s(t, e),
                "data-consent" !== t ||
                  c_cn(o) ||
                  s("type", "text/javascript"));
            }),
            o
          );
        }));
    } catch (t) {
      showConsoleError(t);
    }

    function c_cn(t, e) {
      if (cnzIsAdvancedGoogleTag(cnzHostOf(e || t.src), t)) return false;

      return (
        (t.hasAttribute("data-consent") &&
          cnz._categoryToBlocked(
            t.getAttribute("data-consent").replace("conzent-", ""),
          )) ||
        cnz._BlockProvider(e || t.src)
      );
    }

    function cnzEvent(t, e) {
      var r = new CustomEvent(t, {
        detail: e,
      });

      document.dispatchEvent(r);
    }

    ((cnz._EscapeRegex = function (t) {
      return t.replace(/[.*+?^${}()[\]\\]/g, "\\$&");
    }),
      (cnz._ReplaceAll = function (t, e, r) {
        return t.replace(new RegExp(cnz._EscapeRegex(e), "g"), r);
      }),
      (cnz._StartsWith = function (t, e) {
        return t.slice(0, e.length) === e;
      }),
      (cnz._categoryToBlocked = function (t) {
        // Check in-memory allowed_categories first (updated immediately on consent)
        if (CNZ_config.settings.allowed_categories.indexOf(t) !== -1) {
          return false; // Category is allowed, not blocked
        }
        var e = cnz._getSavedConsent(t);

        return (
          "" === e ||
          (!e &&
            cnz._Store._categories.some(function (e) {
              return e.slug === t && e.slug != "necessary";
            }))
        );
      }),
      (cnz._BlockProvider = function (t) {
        var e = cnz._Store._providersToBlock.find(function (e) {
          var r = e.url;

          return new RegExp(cnz._EscapeRegex(r)).test(t);
        });

        return (
          e &&
          e.categories.some(function (t) {
            return cnz._categoryToBlocked(t);
          })
        );
      }),
      (window._cnzCategoryGranted = function (category) {
        // Asked by the tracking-cookie interceptor (the loader's or the one
        // below the early-blocker guard) before it lets a known tracking
        // cookie through. Granted means the visitor chose it, on this page or
        // a previous one; anything unreadable counts as not granted.
        try {
          return !cnz._categoryToBlocked(category);
        } catch (e) {
          return false;
        }
      }),
      (cnz._getSavedConsent = function (field) {
        var preferences_val = accessCookie("conzentConsentPrefs"),
          preferences_item = preferences_val
            ? JSON.parse(preferences_val)
            : null;

        if (preferences_item) {
          return preferences_item.includes(field) ? field : "";
        }

        return "";
      }));

    const revisitCnzConsent = () => {
      var b_action = !cookieExists("conzentConsent");

      conzentOpenBox();
    };

    // Documented public API — the CCPA "Do Not Sell" snippet the dashboard
    // hands out calls this by name, so it must exist outside the IIFE.
    window.revisitCnzConsent = revisitCnzConsent;

    const cookieIcon = () => {
      if (CNZ_config.settings.logoType == 2) {
        if (CNZ_config.settings.logoEmbedded != "") {
          return (
            "<span id='cookieIcon'>" +
            CNZ_config.settings.logoEmbedded +
            "</span>"
          );
        } else {
          return (
            "<img id='cookieIcon' alt='' src='" +
            CNZ_config.settings.default_logo +
            "' width='40'>"
          );
        }
      } else {
        if (
          CNZ_config.settings.logoUrl == "" ||
          CNZ_config.settings.logoUrl == "#"
        ) {
          return (
            "<img id='cookieIcon' alt='' src='" +
            CNZ_config.settings.default_logo +
            "' width='40'>"
          );
        } else {
          return (
            "<img id='cookieIcon' alt='' src='" +
            CNZ_config.settings.logoUrl +
            "' width='40'>"
          );
        }
      }
    };

    const revisitcookieIcon = () => {
      if (
        CNZ_config.settings.revisit_logo == "" ||
        CNZ_config.settings.revisit_logo == "#"
      ) {
        return (
          "<img id='cookieIcon' alt='' src='" +
          CNZ_config.settings.default_logo +
          "' width='30'>"
        );
      } else {
        return (
          "<img id='cookieIcon' alt='' src='" +
          CNZ_config.settings.revisit_logo +
          "' width='30'>"
        );
      }
    };

    /**

			 * Check if cookie exists

			 * @param {string} cookieName

			 */

    const cookieExists = (cookieName) => {
      if (document.cookie.indexOf(cookieName) > -1) {
        return true;
      }

      return false;
    };

    /**

			 * Create the cookie and hide the banner

			 * @param {string} value

			 * @param {string} expiryDays

			 */

    const hideCookieBanner = (value, expiryDays) => {
      Conzent_Cookie.set("conzentConsent", value, expiryDays, 1);

      fadeOutEffect();
    };

    /**

			 * Set Cookie

			 * @param {string} name -  Cookie Name

			 * @param {string} value - Cookie Value

			 * @param {string} expiryDays - Expiry Date of cookie

			 */

    const createCookie = (name, value, options = {}) => {
      document.cookie = `${name}=${value}${Object.keys(options)

        .reduce((acc, key) => {
          return (
            acc +
            `;${key.replace(/([A-Z])/g, ($1) => "-" + $1.toLowerCase())}=${
              options[key]
            }`
          );
        }, "")}`;
    };

    /**

			 * Converts Days Into UTC String

			 * @param {number} days - Name of the cookie

			 * @return {string} UTC date string

			 */

    const daysToUTC = (days) => {
      const newDate = new Date();

      newDate.setTime(newDate.getTime() + days * 24 * 60 * 60 * 1000);

      return newDate.toUTCString();
    };

    /**

			 * Get Cookie By Name

			 * @param {string} name - Name of the cookie

			 * @return {string(number|Array)} Value of the cookie

			 */

    const accessCookie = (name) => {
      const cookies = document.cookie.split(";").reduce((acc, cookieString) => {
        // Same first-"=" split and decode guard as Conzent_Cookie.read — this
        // is a duplicate of that logic and drifted with the same two defects.
        const idx = cookieString.indexOf("=");

        if (idx === -1) {
          return acc;
        }

        const key = cookieString.slice(0, idx).trim();
        const raw = cookieString.slice(idx + 1).trim();

        if (key && raw) {
          try {
            acc[key] = decodeURIComponent(raw);
          } catch (e) {
            acc[key] = raw;
          }
        }

        return acc;
      }, {});

      return name ? cookies[name] || "" : cookies;
    };
    const _getThirdpartyUrls = function () {
      const elementsWithUrls = document.querySelectorAll(
        "script[src], iframe[src], iframe[data-cnz-src]",
      );
      const currentOrigin = window.location.origin;
      const thirdPartyUrls = [];
      elementsWithUrls.forEach((element) => {
        let url;
        // A held iframe's src is about:blank or absent; the provider is the
        // address it waits with (consent-safe markup has only that one).
        if (
          element.nodeName.toLowerCase() === "iframe" &&
          element.getAttribute("data-cnz-src")
        ) {
          url = element.getAttribute("data-cnz-src");
        } else if (element.hasAttribute("href")) {
          url = element.getAttribute("href");
        } else if (element.hasAttribute("src")) {
          url = element.getAttribute("src");
        }

        // Ensure the URL is not empty and is an absolute URL
        if (url && url.startsWith("http")) {
          try {
            const urlObject = new URL(url);
            if (urlObject.origin !== currentOrigin) {
              if (!thirdPartyUrls.includes(urlObject.hostname)) {
                thirdPartyUrls.push(urlObject.hostname);
              }
            }
          } catch (error) {
            // Handle invalid URLs if necessary
            //console.error("Invalid URL encountered:", url, error);
          }
        }
      });

      return thirdPartyUrls;
    };
    /* ── Offline event queue ────────────────────────────────────────────
       Write-ahead queue for the three server beacons (/consent, /log,
       /scan_data). Every event is persisted to localStorage FIRST, then sent
       with fetch(keepalive) so the outcome is observable — the entry is
       deleted only on a confirmed 2xx (or a 4xx that retrying cannot fix;
       404, 408, 425 and 429 are kept, a proxy answers those during a
       restart or under load).
       While the origin is unreachable events accumulate (cap 100, TTL 30
       days, log events evicted first, consent events last) and replay on
       boot, on the 'online' event, and on a 30s→300s backoff. The server
       dedupes on client_event_id, so the pagehide sendBeacon flush
       (fire-and-forget, no delete) can never double-count. */
    var cnzQueue = (function () {
      var PFX = "cnzq:";
      var CAP = 100;
      var TTL = 30 * 86400 * 1000;
      var backoff = 30000;
      var timer = null;
      var sending = false;
      // Entries with a request currently in the air, by storage key. send()
      // fires an attempt straight away and drain() runs on its own timers
      // (boot, backoff, the online event), so without this the two could
      // post the same entry twice while the first request was still
      // connecting. The server dedupes on client_event_id, but a queue that
      // promises "exactly once" should not lean on that.
      var inFlight = {};

      function qKeys() {
        var out = [];
        try {
          for (var i = 0; i < localStorage.length; i++) {
            var k = localStorage.key(i);
            if (k && k.indexOf(PFX) === 0) out.push(k);
          }
        } catch (e) {}
        return out.sort();
      }
      function qRead(k) {
        try {
          return JSON.parse(localStorage.getItem(k));
        } catch (e) {
          return null;
        }
      }
      function qDel(k) {
        try {
          localStorage.removeItem(k);
        } catch (e) {}
      }

      function evict() {
        var ks = qKeys();
        var now = Date.now();
        var live = [];
        for (var i = 0; i < ks.length; i++) {
          var e = qRead(ks[i]);
          if (!e || !e.t || now - e.t * 1000 > TTL) qDel(ks[i]);
          else live.push(ks[i]);
        }
        if (live.length < CAP) return;
        var order = ["log", "scan_data", "consent"];
        for (var o = 0; o < order.length && live.length >= CAP; o++) {
          for (var j = 0; j < live.length && live.length >= CAP; ) {
            var ev = qRead(live[j]);
            if (ev && ev.ep === order[o]) {
              qDel(live[j]);
              live.splice(j, 1);
            } else j++;
          }
        }
      }

      function toFields(data) {
        if (data && typeof data.forEach === "function" && typeof data.append === "function") {
          var f = {};
          data.forEach(function (v, k) {
            f[k] = "" + v;
          });
          return f;
        }
        return data || {};
      }

      /* Storage acknowledgement (docs/js-api.md). conzent:consent_saved
         means "applied in this browser"; whether the server has the record
         is told apart here. The latest consent record of this browser is
         remembered with its state: "pending" until the server answers,
         then "stored" when the answer says {stored: true} (the record is in
         the consent log), and conzent:consent_stored fires once; any other
         final answer (ignored, logging off, a 4xx that is not retried)
         makes it "not_stored", without the event. Kept in localStorage so a later
         page knows, with an in-memory copy where storage is blocked. */
      var SKEY = "cnzConsentStorage";
      var stMem = null;
      function stRead() {
        try {
          var s = JSON.parse(localStorage.getItem(SKEY));
          if (s && s.id) return s;
        } catch (e) {}
        return stMem;
      }
      function stWrite(s) {
        stMem = s;
        try {
          localStorage.setItem(SKEY, JSON.stringify(s));
        } catch (e) {}
      }
      function storageStatus() {
        var s = stRead();
        return s ? s.s : null;
      }
      function settled(entry, status) {
        if (!entry || entry.ep !== "consent") return;
        var s = stRead();
        // Only the latest record, and only its first answer.
        if (!s || s.id !== entry.id || s.s !== "pending") return;
        stWrite({ id: entry.id, t: entry.t, s: status });
        if (status !== "stored") return;
        try {
          document.dispatchEvent(
            new CustomEvent("conzent:consent_stored", {
              detail: { id: entry.id, occurred_at: entry.t },
            }),
          );
        } catch (e) {}
      }

      function put(ep, fields) {
        var entry = {
          id: "cnzq-" + Date.now() + "-" + Math.random().toString(36).slice(2, 10),
          t: Math.round(Date.now() / 1000),
          ep: ep,
          f: fields,
        };
        var key = PFX + entry.t + ":" + entry.id.slice(-8);
        try {
          evict();
          localStorage.setItem(key, JSON.stringify(entry));
        } catch (e) {}
        // A signal without a click is no choice: getStorageStatus() keeps
        // answering for the visitor's own choice.
        if (ep === "consent" && fields.opt_out_source !== "gpc") {
          stWrite({ id: entry.id, t: entry.t, s: "pending" });
        }
        return { key: key, entry: entry };
      }

      function toForm(entry) {
        var fd = new FormData();
        for (var k in entry.f) {
          if (Object.prototype.hasOwnProperty.call(entry.f, k)) fd.append(k, entry.f[k]);
        }
        fd.append("client_event_id", entry.id);
        fd.append("occurred_at", entry.t);
        return fd;
      }

      // An answer that may be different later: the entry stays queued.
      function isTemporary(status) {
        return status >= 500 || status === 404 || status === 408 || status === 425 || status === 429;
      }

      function sendEntry(key, entry) {
        inFlight[key] = true;
        return new Promise(function (resolve) {
          var settle = function (ok) {
            delete inFlight[key];
            resolve(!!ok);
          };
          var url = "[API_PATH]/" + entry.ep;
          if (typeof window.fetch !== "function") {
            var ok = false;
            try {
              ok = navigator.sendBeacon(url, toForm(entry));
            } catch (e) {}
            if (ok) qDel(key);
            settle(ok);
            return;
          }
          var ctrl = typeof AbortController === "function" ? new AbortController() : null;
          var to = setTimeout(function () {
            if (ctrl) ctrl.abort();
          }, 4000);
          fetch(url, {
            method: "POST",
            body: toForm(entry),
            keepalive: true,
            signal: ctrl ? ctrl.signal : undefined,
          })
            .then(function (res) {
              clearTimeout(to);
              if (!isTemporary(res.status)) {
                qDel(key);
                settle(true);
                if (entry.ep !== "consent") return;
                // Stored only when the server says so: it answers 200 also
                // when it wrote nothing (unknown site key, logging off),
                // and any other 4xx is a refusal.
                if (res.status < 200 || res.status >= 300 || typeof res.json !== "function") {
                  settled(entry, "not_stored");
                  return;
                }
                res
                  .json()
                  .then(function (b) {
                    settled(entry, b && b.stored === true ? "stored" : "not_stored");
                  })
                  .catch(function () {
                    settled(entry, "not_stored");
                  });
              } else {
                settle(false);
              }
            })
            .catch(function () {
              clearTimeout(to);
              settle(false);
            });
        });
      }

      function schedule() {
        if (timer) return;
        timer = setTimeout(function () {
          timer = null;
          drain();
        }, backoff);
        backoff = Math.min(backoff * 2, 300000);
      }

      function drain() {
        if (sending) return;
        sending = true;
        var ks = qKeys();
        var i = 0;
        var anyFail = false;
        (function next() {
          if (i >= ks.length) {
            sending = false;
            if (anyFail) schedule();
            else backoff = 30000;
            return;
          }
          var k = ks[i++];
          // Already on its way from send(): leave it to that attempt, which
          // schedules its own retry if it fails.
          if (inFlight[k]) {
            next();
            return;
          }
          var e = qRead(k);
          if (!e || !e.ep) {
            qDel(k);
            next();
            return;
          }
          sendEntry(k, e).then(function (ok) {
            if (!ok) anyFail = true;
            next();
          });
        })();
      }

      function send(ep, data) {
        var stored = put(ep, toFields(data));
        sendEntry(stored.key, stored.entry).then(function (ok) {
          if (!ok) schedule();
        });
      }

      function flush() {
        // Page is going away: best-effort beacon of everything still queued.
        // No delete — sendBeacon's outcome is unobservable; the server's
        // client_event_id dedupe absorbs the duplicate on the next replay.
        var ks = qKeys();
        for (var i = 0; i < ks.length; i++) {
          var e = qRead(ks[i]);
          if (!e || !e.ep) continue;
          try {
            navigator.sendBeacon("[API_PATH]/" + e.ep, toForm(e));
          } catch (err) {}
        }
      }

      window.addEventListener("pagehide", flush);
      window.addEventListener("online", function () {
        drain();
      });
      setTimeout(drain, 2500);

      return { send: send, drain: drain, storageStatus: storageStatus };
    })();

    const cnzPageViewLog = function (t) {
      // Looking at a banner is not a visit. Preview traffic used to count
      // against the customer's pageview allowance and land in their consent
      // log, so a few minutes of design work read as real visitors.
      if (window._cnzPreviewMode) return;

      var e =
        CNZ_config.settings.banner_id > 1 ? CNZ_config.settings.banner_id : "";
      const jsCookiesList = parseDocumentCookie(document.cookie || "");
      const th_urls = _getThirdpartyUrls();
      try {
        var r = {
            banner_id: e,
            url: window.location.href.split("?")[0],
            cookies: jsCookiesList,
            thirdparty: th_urls,
            consent_phase: accessCookie("conzentConsent")
              ? "post_consent"
              : "pre_consent",
          },
          n = new FormData();

        // The server does not store the id with a page view.
        if (CNZ_config.id_on_choice != 1) {
          r.consent_session_id = accessCookie("conzent_id") || _cnzCid;
        }

        (n.append("key", "[WEBSITE_KEY]"),
          n.append("request_type", t),
          n.append("log_time", Math.round(Date.now() / 1e3)),
          n.append("payload", JSON.stringify(r)),
          cnzQueue.send("log", n));
      } catch (t) {
        //console.error(t)
        showConsoleError(t);
      }
    };

    // ── PREVIEW-MODE-START ─────────────────────────────────────────────────
    // The preview in the app has to do three things a live page must never
    // do: render on a hostname the site does not own, show the banner to
    // someone who already answered it, and cost the customer nothing. Two
    // ways in, both deliberately narrow.
    //
    //   - Our own preview page sets window._cnzPreview. That only counts when
    //     the page is served from this installation, which is the one place
    //     we control the HTML.
    //   - The customer's real site, framed by the app, carries
    //     ?conzent_preview=<this bundle's own key>. That only counts inside a
    //     frame, so a stray link with the parameter on a live page cannot put
    //     the banner back in front of a visitor who already answered it, and
    //     cannot spend their pageview quota.
    //
    // Before this existed the parameter was appended by the app and read by
    // nobody, and the standalone preview page could not work at all: the
    // domain guard below stopped the bundle every time, because that page is
    // ours and the bundle belongs to the customer.

    var _cnzPreviewMode = (function () {
      try {
        if (window._cnzPreview === true) {
          var appOrigin = "";
          try {
            appOrigin = new URL("[WEB_PATH]", window.location.href).origin;
          } catch (e) {}
          if (appOrigin && appOrigin === window.location.origin) return true;
        }

        // window.top on a cross-origin parent is readable for identity alone,
        // which is all this compares.
        if (window.top === window.self) return false;

        var m = String(window.location.search).match(
          /[?&]conzent_preview=([0-9a-zA-Z]+)/,
        );

        return !!m && m[1] === "[WEBSITE_KEY]";
      } catch (e) {
        return false;
      }
    })();
    window._cnzPreviewMode = _cnzPreviewMode;
    // ── PREVIEW-MODE-END ───────────────────────────────────────────────────

    // ── DOMAIN-GUARD-START ─────────────────────────────────────────────────
    // Domain guard. This script is generated for one specific site, so running
    // on a hostname that site does not own is a misconfiguration — usually a
    // data-key copied from the wrong site, or a domain changed after install.
    //
    // This is a configuration problem, not an exception, so it is reported in
    // the console error box and initialisation stops. It used to `throw`, which
    // printed the box AND a bare "Uncaught Error" beside it — bare because the
    // thrown value was showConsoleError's return value, and that function
    // returns nothing.
    if (
      // window.* rather than the local: the guard is lifted out and run on its
      // own by tests/js/domain-guard.test.mjs, and a bare name it cannot see
      // is a ReferenceError that takes the whole guard down with it.
      !window._cnzPreviewMode &&
      !(function () {
        try {
          var domain_check = getRootDomain();

          for (
            var t = domain_check.replace(/^www\./, ""),
              e = window.location.hostname.replace(/^www\./, "").split("."),
              r = 0;
            r < e.length;
            r++
          ) {
            if (e.slice(r).join(".") === t) return !0;
          }

          return !1;
        } catch (t) {
          return !1;
        }
      })()
    ) {
      // Name both domains. Without them the only way to find the registered
      // one is to download and grep the generated bundle.
      var _cnzRegistered = (CNZ_config.allowed_domains || []).join(", ");
      showConsoleError(
        "This banner is registered to " +
          (_cnzRegistered || "a different domain") +
          ', but this page is on "' +
          window.location.hostname +
          '", so the banner will not load here.\n\n' +
          "To fix it, open your Conzent account and either change the site's domain, or add " +
          window.location.hostname +
          " as an associated domain. Save to regenerate the script, then reload this page.\n\n" +
          "If you meant a different site, check that data-key on the Conzent script tag belongs to the site you intended.\n\n" +
          "Installation guide: https://getconzent.com/installation-guide/",
      );

      // The CMP is never going to finish loading, so retract the IAB TCF stub
      // the loader installed on its first line. Left in place it answers every
      // `ping` with cmpStatus "stub" forever, and vendors sit waiting on a CMP
      // that is not coming. Dropping it puts the page back to having no CMP,
      // which is what a misconfigured install actually is.
      if (typeof window._cnzDropTcfStub === "function") {
        window._cnzDropTcfStub();
      }
      // The same for the IAB GPP stub, on a site with GPP on.
      if (typeof window._cnzDropGppStub === "function") {
        window._cnzDropGppStub();
      }

      return;
    }
    // ── DOMAIN-GUARD-END ───────────────────────────────────────────────────

    _getLang();

    CNZ_config.placeholderText = CNZ_config.placeholderText.replaceAll(
      "[conzent_alt_text_blocked_content]",
      CNZ_config.placeholder_trans[CNZ_config.currentLang],
    );

    // ── ADVANCED-GOOGLE-TAG-START ─────────────────────────────────────────
    // Advanced Consent Mode ("Allow Google tags to fire before consent"):
    // Google tag hosts load before consent, with the denied default in place,
    // and send cookieless pings until the visitor chooses. The early blocker
    // already honoured this; the two checks below only knew the provider
    // list, where googletagmanager.com is analytics, so a Google tag inserted
    // after load (by GTM itself, or Tag Assistant's debug copy) was held
    // until consent. The host list is empty in Basic mode, so there they
    // still wait.
    // A tag the site owner marked with data-consent keeps that category.
    function cnzIsAdvancedGoogleTag(host, elem) {
      if (elem && elem.hasAttribute && elem.hasAttribute("data-consent")) {
        return false;
      }
      var hosts = window._cnzGoogleTagHosts;
      return !!(
        host &&
        hosts &&
        typeof hosts !== "string" &&
        hosts.length &&
        hosts.indexOf(host) !== -1
      );
    }

    function cnzHostOf(src) {
      try {
        return new URL(src, location.href).hostname;
      } catch (e) {
        return "";
      }
    }
    // ── ADVANCED-GOOGLE-TAG-END ───────────────────────────────────────────

    cnz._observer = new MutationObserver((mutationList) =>
      mutationList
        .filter((m) => m.type === "childList")
        .forEach((m) => {
          // Skip blocking when consent has been given
          if (window._cnzConsentGiven) return;
          var nodes = m.addedNodes;

          if (nodes.length > 0) {
            var elem = nodes[0];

            // Consent-safe markup added after the first pass (a page builder,
            // a lazy embed, or an iframe the loader's creation hold kept from
            // page code), on its own or inside what was added.
            if (cnzMarkupAdded(elem)) return 0;

            if (
              !elem.src ||
              !elem.nodeName ||
              !["figure", "script", "iframe"].includes(
                elem.nodeName.toLowerCase(),
              )
            )
              return 0;

            // Never block scripts injected by Conzent itself (GTM auto-inject)
            if (elem.id && elem.id.indexOf("cnz-") === 0) return 0;

            var e = cnz._StartsWith(elem.src, "//")
                ? "".concat(window.location.protocol).concat(elem.src)
                : elem.src,
              r = new URL(e),
              n = r.hostname,
              s = r.pathname,
              a = "".concat(n).concat(s).replace(/^www./, "");

            if (cnzIsAdvancedGoogleTag(n, elem)) return 0;

            //if (checkProvider(elem,a),!cnz._BlockProvider(a)) return 0;

            if (a != "blank") {
              if ((checkProvider(elem, a), !cnz._BlockProvider(a))) return 0;
            } else {
              if (elem.nodeName.toLowerCase() === "iframe") {
                var n =
                  elem.hasAttribute("data-consent") &&
                  elem.getAttribute("data-consent");

                if (!n) {
                  elem.setAttribute("data-consent", "marketing");

                  n = "marketing";
                }

                var rt_val = cnz._Store._categories.some(function (e) {
                  if (e.slug === n && e.slug != "necessary") return 1;
                });

                if (rt_val == 1) {
                  return 0;
                } else {
                  if (cookieExists("conzentConsent") == true) {
                    if (_checkCookieCategory(n) == "yes") {
                      return 0;
                    }
                  }
                }
              }
            }

            var f = conzentUniqueKey(16);

            if (
              elem.nodeName.toLowerCase() === "figure" ||
              elem.nodeName.toLowerCase() === "iframe"
            ) {
              if (elem.innerHTML !== "undefined") {
                var htmlElemWidth = elem.offsetWidth;

                var htmlElemHeight = elem.offsetHeight;

                var vId = "";

                if (0 !== htmlElemWidth && 0 !== htmlElemHeight) {
                  let VID_REGEX =
                    /(?:youtube(?:-nocookie)?\.com\/(?:[^\/\n\s]+\/\S+\/|(?:v|e(?:mbed)?)\/|\S*?[?&]v=)|youtu\.be\/)([a-zA-Z0-9_-]{11})/;

                  if (elem.nodeName.toLowerCase() === "iframe") {
                    var img = "";

                    if (CNZ_config.settings.logoEmbedded != "") {
                      img =
                        "<span id='cookieIcon'>" +
                        CNZ_config.settings.logoEmbedded +
                        "</span>";
                    } else {
                      img =
                        "<img id='cookieIcon' alt='' src='" +
                        CNZ_config.settings.default_logo +
                        "' width='40'>";
                    }

                    //elem.remove();

                    var htmlElemType = CNZ_config.placeholderText;

                    var pixelPattern = /px/;

                    htmlElemWidth = pixelPattern.test(htmlElemWidth)
                      ? htmlElemWidth
                      : htmlElemWidth + "px";

                    htmlElemHeight = pixelPattern.test(htmlElemHeight)
                      ? htmlElemHeight
                      : htmlElemHeight + "px";

                    var addPlaceholder = "";

                    var show_placeholder = "";

                    if (elem.hasAttribute("src")) {
                      if (
                        elem.getAttribute("src") == "about:blank" ||
                        htmlElemWidth == "0px" ||
                        htmlElemHeight == "0px"
                      ) {
                        show_placeholder = " cnz-hide ";
                      } else {
                        if (elem.getAttribute("src") != "") {
                          if (elem.getAttribute("src").match(VID_REGEX)) {
                            vId = elem.getAttribute("src").match(VID_REGEX)[1];
                          }
                        } else {
                          show_placeholder = " cnz-hide ";
                        }
                      }

                      // A YouTube embed is held in either mode ("Only Youtube"
                      // or "All"), any other iframe only with "All". Each gets
                      // the same consent overlay (cnzPlaceholderFor below),
                      // with the site's blocked-content text. YouTube's own
                      // thumbnail used to be its background: a request to
                      // YouTube before the visitor had consented.
                      if (
                        vId === "" &&
                        !(
                          CNZ_config.blockall_iframe == 1 &&
                          elem.nodeName.toLowerCase() === "iframe"
                        )
                      ) {
                        return 0;
                      }

                      if (elem.getAttribute("src") != "null") {
                        //elem.setAttribute( 'data-cnz-src',elem.getAttribute('src') );
                      }
                    } else {
                      show_placeholder = " cnz-hide ";

                      if (htmlElemWidth == "0px" || htmlElemHeight == "0px") {
                        show_placeholder = " cnz-hide ";
                      }

                      addPlaceholder =
                        '<div id="' +
                        f +
                        '" style="width:' +
                        htmlElemWidth +
                        "; height:" +
                        htmlElemHeight +
                        ';" class="cnz-iframe-placeholder ' +
                        show_placeholder +
                        '"><div class="cnz-inner-text">' +
                        htmlElemType +
                        "</div></div>";
                    }

                    // Held in place, not removed (see cnzHoldIframe), so a
                    // grant later on this page puts back this same element.
                    if (cnzHoldIframe(elem) && show_placeholder === "") {
                      cnzPlaceholderFor(elem);
                    }
                  }
                }
              }
            } else {
              if (elem.src.includes("[WEBSITE_KEY]/script.js")) {
                return 0;
              }

              window.cnzRememberType(elem);
              elem.type = "javascript/blocked";

              elem.addEventListener("beforescriptexecute", function e(r) {
                (r.preventDefault(),
                  elem.removeEventListener("beforescriptexecute", e));
              });
            }

            // An iframe is held where it is, never removed and cloned.
            if (elem.nodeName.toLowerCase() === "iframe") {
              cnzHoldIframe(elem);
              return 0;
            }

            var l =
              document.head.compareDocumentPosition(elem) &
              Node.DOCUMENT_POSITION_CONTAINED_BY
                ? "head"
                : "body";

            (elem.remove(),
              cnz._Store._backupNodes.push({
                position: l,

                node: elem.cloneNode(),

                uniqueID: f,
              }));
          }
        }),
    );

    cnz._observer.observe(document, { childList: true, subtree: true });

    function blockItems(allnodes) {
      allnodes.forEach(function (script_tag) {
        var nodes = script_tag;

        if (nodes) {
          var elem = nodes;

          if (
            !elem.src ||
            !elem.nodeName ||
            !["figure", "script", "iframe"].includes(
              elem.nodeName.toLowerCase(),
            )
          )
            return 0;

          // Never block scripts injected by Conzent itself (GTM auto-inject)
          if (elem.id && elem.id.indexOf("cnz-") === 0) return 0;

          var e = cnz._StartsWith(elem.src, "//")
              ? "".concat(window.location.protocol).concat(elem.src)
              : elem.src,
            r = new URL(e),
            n = r.hostname,
            s = r.pathname,
            a = "".concat(n).concat(s).replace(/^www./, "");

          if (cnzIsAdvancedGoogleTag(n, elem)) return 0;

          //if (checkProvider(elem,a),!cnz._BlockProvider(a)) return 0;

          if (a != "blank") {
            if ((checkProvider(elem, a), !cnz._BlockProvider(a))) return 0;
          } else {
            if (elem.nodeName.toLowerCase() === "iframe") {
              var n =
                elem.hasAttribute("data-consent") &&
                elem.getAttribute("data-consent");

              if (!n) {
                elem.setAttribute("data-consent", "marketing");

                n = "marketing";
              }

              var rt_val = cnz._Store._categories.some(function (e) {
                if (e.slug === n && e.slug != "necessary") return 1;
              });

              if (rt_val == 1) {
                return 0;
              } else {
                if (cookieExists("conzentConsent") == true) {
                  if (_checkCookieCategory(n) == "yes") {
                    return 0;
                  }
                }
              }
            }
          }

          var f = conzentUniqueKey(16);

          if (elem.nodeName.toLowerCase() === "iframe") {
            // Held in place, as the early blocker holds it (cnzHoldIframe):
            // a visible iframe gets a placeholder, a zero-sized one (a
            // tracking frame) is only held. Conzent_Blocker.runScripts() puts
            // it back, the same element, when its category is granted.
            var cnzShown = elem.offsetWidth !== 0 && elem.offsetHeight !== 0;
            if (cnzHoldIframe(elem) && cnzShown) cnzPlaceholderFor(elem);
            return 0;
          }

          if (elem.nodeName.toLowerCase() !== "figure") {
            if (elem.src.includes("[WEBSITE_KEY]/script.js")) {
              return 0;
            }

            window.cnzRememberType(elem);
            elem.type = "javascript/blocked";

            elem.addEventListener("beforescriptexecute", function e(r) {
              (r.preventDefault(),
                elem.removeEventListener("beforescriptexecute", e));
            });
          }

          var l =
            document.head.compareDocumentPosition(elem) &
            Node.DOCUMENT_POSITION_CONTAINED_BY
              ? "head"
              : "body";

          (elem.remove(),
            cnz._Store._backupNodes.push({
              position: l,

              node: elem.cloneNode(),

              uniqueID: f,
            }));
        }
      });
    }

    function runCall() {
      if (1 !== navigator.doNotTrack) {
        var t = accessCookie("conzentConsent");

        ("gdpr" !== CNZ_config.displayBanner ||
          (t && "true" === t) ||
          !cnz._Store._categories.every(function (t) {
            return t.slug == "necessary" || "" === _checkCookieCategory(t.slug);
          })) &&
          (cnz._Store._backupNodes = cnz._Store._backupNodes.filter(
            function (t) {
              var e = t.position,
                r = t.node,
                n = t.uniqueID;

              try {
                if (cnz._BlockProvider(r.src)) return !0;

                if ("script" === r.nodeName.toLowerCase()) {
                  // Use _CreateElementBackup to bypass the blocking override
                  var o = cnzNonce(cnz._CreateElementBackup.call(document, "script"));

                  // Back as the page wrote it, module type and attributes
                  // included (see renderByElement).
                  var oType = window.cnzOriginalType(r);
                  if (oType) o.type = oType;
                  window.cnzCopyScriptAttrs(r, o);

                  (o.setAttribute("src", r.src),
                    o.setAttribute("data-blocked", "no"),
                    o.setAttribute("data-cnz-restored", "true"),
                    document[e].appendChild(o));
                } else {
                  // Iframes are held in place now (cnzHoldIframe) and never
                  // stored here; an entry from elsewhere is put back as the
                  // element it was, every attribute with it. Without its
                  // placeholder there is nowhere to put it: it stays stored
                  // rather than being dropped with its iframe.
                  var i = document.getElementById(n);

                  if (!i || !i.parentNode) return !0;

                  var c = r.cloneNode(!0);

                  (i.parentNode.insertBefore(c, i),
                    i.parentNode.removeChild(i));
                }

                return !1;
              } catch (t) {
                // Kept, placeholder and all, so the next consent change can
                // try again; dropping it here lost the element for the page.
                return (showConsoleError(t), !0);
              }
            },
          ));
      }
    }

    // ── IFRAME-HOLD-START ───────────────────────────────────────────────
    // One way to hold an iframe, whoever blocks it. The early blocker keeps
    // the iframe in the page (src saved in data-cnz-src, about:blank, hidden)
    // and lists it in window._cnzBlockedEls; Conzent_Blocker.runScripts()
    // puts it back in place, the same element with everything the page wrote
    // on it. The runtime blockers (blockItems on a consent change, cnz._observer
    // for iframes added later) used to remove the iframe instead and keep a
    // shallow clone in _backupNodes, and runCall() rebuilt a bare iframe from
    // it: src, width and height only, so allow, allowfullscreen, title, class,
    // referrerpolicy and the data-* attributes were lost, and an entry whose
    // placeholder could not be found was dropped with its iframe. Holding in
    // place keeps a single list for both, so neither can orphan the other.
    function cnzHoldIframe(elem) {
      var src = elem.getAttribute("src") || "";
      if (src && src !== "about:blank") {
        elem.setAttribute("data-cnz-src", src);
      }
      var saved = elem.getAttribute("data-cnz-src") || "";
      if (!saved) return false;

      if (!elem.hasAttribute("data-consent")) {
        elem.setAttribute("data-consent", cnzBlockingCategory(saved));
      }
      var w = elem.getAttribute("width") || elem.style.width || "";
      var h = elem.getAttribute("height") || elem.style.height || "";
      if (w && !elem.hasAttribute("data-cnz-width")) {
        elem.setAttribute("data-cnz-width", w);
      }
      if (h && !elem.hasAttribute("data-cnz-height")) {
        elem.setAttribute("data-cnz-height", h);
      }
      // The page's own style comes back with the iframe: hiding it below
      // would otherwise leave "display: none" or an emptied style behind.
      if (elem.getAttribute("data-cnz-blocked") !== "pre-consent") {
        elem.setAttribute("data-cnz-style", elem.getAttribute("style") || "");
      }
      elem.setAttribute("data-cnz-blocked", "pre-consent");
      elem.setAttribute("data-blocked", "yes");
      if (src !== "about:blank") elem.setAttribute("src", "about:blank");
      elem.style.display = "none";
      if (!window._cnzBlockedEls) window._cnzBlockedEls = [];
      if (window._cnzBlockedEls.indexOf(elem) === -1) {
        window._cnzBlockedEls.push(elem);
      }
      return true;
    }

    // The category an iframe waits for: the first blocked category of the
    // provider that matches its address, or marketing as the early blocker
    // assumes.
    function cnzBlockingCategory(src) {
      try {
        var p = cnz._Store._providersToBlock.find(function (e) {
          return new RegExp(cnz._EscapeRegex(e.url)).test(src);
        });
        if (p) {
          for (var i = 0; i < p.categories.length; i++) {
            if (cnz._categoryToBlocked(p.categories[i])) return p.categories[i];
          }
        }
      } catch (e) {}
      return "marketing";
    }

    // The placeholder shown in front of a held iframe, sized to it. Its
    // thumbnail, for a YouTube embed, is fetched over https.
    function cnzPlaceholderFor(el) {
      if (!el.parentNode) return;
      if (
        el.previousElementSibling &&
        el.previousElementSibling.classList.contains("cnz-iframe-placeholder")
      ) {
        return;
      }
      // Temporarily show iframe to measure CSS-applied dimensions
      el.style.display = "";
      el.style.visibility = "hidden";
      el.style.position = "absolute";
      var rect = el.getBoundingClientRect();
      var w =
        rect.width > 0
          ? rect.width + "px"
          : el.getAttribute("data-cnz-width") || "100%";
      var h =
        rect.height > 0
          ? rect.height + "px"
          : el.getAttribute("data-cnz-height") || "315";
      // Copy computed styles while visible
      var cs = window.getComputedStyle ? window.getComputedStyle(el) : null;
      var extraStyle = "";
      if (cs) {
        if (cs.borderRadius && cs.borderRadius !== "0px")
          extraStyle += "border-radius:" + cs.borderRadius + ";";
        if (cs.marginTop && cs.marginTop !== "0px")
          extraStyle += "margin-top:" + cs.marginTop + ";";
        if (cs.marginBottom && cs.marginBottom !== "0px")
          extraStyle += "margin-bottom:" + cs.marginBottom + ";";
        // Preserve CSS width/height if set (e.g. iframe { width:100% })
        if (cs.width && cs.width !== "0px" && cs.width !== "auto")
          w = cs.width;
        if (cs.height && cs.height !== "0px" && cs.height !== "auto")
          h = cs.height;
      }
      el.style.display = "none";
      el.style.visibility = "";
      el.style.position = "";

      var pxTest = /px|%|vw|vh|em|rem/;
      w = pxTest.test(w) ? w : w + "px";
      h = pxTest.test(h) ? h : h + "px";

      var origSrc = el.getAttribute("data-cnz-src") || "";
      // The same overlay for every embed, YouTube included: no thumbnail,
      // which would be a request to YouTube before consent.
      var bgStyle = "background-color:rgba(30,30,30,0.85);";

      var placeholder = document.createElement("div");
      placeholder.className = "cnz-iframe-placeholder";
      placeholder.setAttribute("data-cnz-for", origSrc);
      placeholder.style.cssText =
        "width:" +
        w +
        ";height:" +
        h +
        ";display:flex;align-items:center;justify-content:center;position:relative;box-sizing:border-box;overflow:hidden;" +
        bgStyle +
        extraStyle;
      placeholder.innerHTML =
        '<div class="cnz-inner-text" style="text-align:center;padding:16px;color:#fff;cursor:pointer;">' +
        (CNZ_config.placeholderText ||
          "This content requires cookies. Click to manage your preferences.") +
        "</div>";

      // Click on placeholder opens the preference center
      placeholder.addEventListener("click", function () {
        if (_QE(".conzent-modal")) {
          _QE(".conzent-modal").classList.add("cnz-modal-open");
        }
        if (_QE(".conzent-overlay")) {
          _QE(".conzent-overlay").classList.remove("cnz-hide");
        }
      });

      el.parentNode.insertBefore(placeholder, el);
    }

    // Puts a held iframe back: its address, the page's own style, no
    // placeholder. The caller takes it off window._cnzBlockedEls.
    function cnzReleaseIframe(el) {
      el.setAttribute("src", el.getAttribute("data-cnz-src"));
      if (el.hasAttribute("data-cnz-style")) {
        var cnzStyle = el.getAttribute("data-cnz-style");
        if (cnzStyle) el.setAttribute("style", cnzStyle);
        else el.removeAttribute("style");
        el.removeAttribute("data-cnz-style");
      } else {
        el.style.display = "";
      }
      // Released: a later withdrawal holds it again from here.
      el.removeAttribute("data-cnz-blocked");
      el.setAttribute("data-blocked", "no");
      if (
        el.previousElementSibling &&
        el.previousElementSibling.classList.contains("cnz-iframe-placeholder")
      ) {
        el.previousElementSibling.remove();
      }
    }

    // ── Consent-safe markup ─────────────────────────────────────────────
    // <iframe data-cnz-src="https://…" data-consent="marketing"> with no src
    // (docs/embed-snippet.md). An iframe with src in the HTML is requested by
    // Chromium before any script can stop it; one without has nothing to
    // request until it is released here. The loader's creation hold turns an
    // iframe that page code makes into the same form. Such an iframe is
    // marked data-cnz-markup: it waits for its own category (data-consent,
    // marketing when it names none), and is held again when that category is
    // withdrawn, whatever the site's provider list says.
    function cnzIsMarkupIframe(el) {
      if (!el || !el.getAttribute) return false;
      if (String(el.nodeName).toLowerCase() !== "iframe") return false;
      if (!el.getAttribute("data-cnz-src")) return false;
      if (el.getAttribute("data-cnz-markup") === "yes") return true;
      var src = el.getAttribute("src") || "";
      return src === "" || src === "about:blank";
    }

    function cnzMarkupGranted(el) {
      var cat = el.getAttribute("data-consent") || "marketing";
      return CNZ_config.settings.allowed_categories.indexOf(cat) !== -1;
    }

    // Every markup iframe in the page that nothing holds yet, and every one
    // released earlier whose category is no longer granted, goes on
    // window._cnzBlockedEls; the release (runScripts) then decides for each
    // one, as for every other held iframe.
    function cnzHoldMarkupIframes() {
      var all = document.querySelectorAll("iframe[data-cnz-src]");
      for (var i = 0; i < all.length; i++) {
        var el = all[i];
        if (!cnzIsMarkupIframe(el)) continue;
        if (
          window._cnzBlockedEls &&
          window._cnzBlockedEls.indexOf(el) !== -1
        ) {
          continue;
        }
        var src = el.getAttribute("src") || "";
        if (src && src !== "about:blank" && cnzMarkupGranted(el)) continue;
        el.setAttribute("data-cnz-markup", "yes");
        cnzHoldIframe(el);
      }
    }

    // A markup iframe added to the page after the first pass: released at
    // once when its category is granted, held behind a placeholder when not.
    // Returns true when `node` itself was one.
    function cnzMarkupAdded(node) {
      try {
        if (!node || !node.getAttribute) return false;
        var found = [];
        if (String(node.nodeName).toLowerCase() === "iframe") {
          found.push(node);
        } else if (node.querySelectorAll) {
          found = Array.prototype.slice.call(
            node.querySelectorAll("iframe[data-cnz-src]"),
          );
        }
        var self = false;
        for (var i = 0; i < found.length; i++) {
          var el = found[i];
          var src = el.getAttribute("src") || "";
          if (!cnzIsMarkupIframe(el) || (src && src !== "about:blank")) {
            continue;
          }
          if (el === node) self = true;
          el.setAttribute("data-cnz-markup", "yes");
          if (cnzMarkupGranted(el)) {
            cnzReleaseIframe(el);
            var at = (window._cnzBlockedEls || []).indexOf(el);
            if (at !== -1) window._cnzBlockedEls.splice(at, 1);
          } else if (cnzHoldIframe(el)) {
            cnzPlaceholderFor(el);
          }
        }
        return self;
      } catch (e) {
        showConsoleError(e);
        return false;
      }
    }
    // ── IFRAME-HOLD-END ─────────────────────────────────────────────────

    function checkProvider(e, r) {
      var n = e.hasAttribute("data-consent") && e.getAttribute("data-consent");

      if (n) {
        var o,
          s = n;

        cnz._Store._categories.some(function (e) {
          if (e.slug == "necessary" && e.slug === s) return;
        });

        var c = cnz._Store._providersToBlock.find(function (t) {
          return t.url === r;
        });

        c
          ? c.isOverriden
            ? c.categories.includes(s) || c.categories.push(s)
            : ((c.categories = [s]), (c.isOverriden = !0))
          : cnz._Store._providersToBlock.push({
              url: r,

              categories: [s],
            });
      }
    }

    function _QE(el) {
      return document.querySelector(el);
    }

    function _QEA(el) {
      return document.querySelectorAll(el);
    }

    // The information mode of an embedded cookie table (public issue 18):
    // <div class="cnz-cookie-table" data-cnz-mode="info"></div>. A policy page
    // lists what the site uses; it is not a place to give consent. The table
    // keeps the categories, their descriptions and every cookie's name,
    // description and retention, and loses the consent switches, whatever the
    // visitor chose. Removing them, not hiding them, also keeps them out of
    // the preference sync and the save, which read every gdprPrefItem box.
    // Every category is open: a list to read, not a form. A table without
    // the attribute keeps its switches, as before.
    function cnzTableMode(table) {
      if (!table || table.getAttribute("data-cnz-mode") !== "info") return;
      table
        .querySelectorAll(".conzent-switch, .conzent-accordion-arrow")
        .forEach(function (el) {
          el.remove();
        });
      table.querySelectorAll(".conzent-accordion").forEach(function (acc) {
        acc.classList.add("cnz-active");
      });
      table
        .querySelectorAll(".conzent-accordion-btn")
        .forEach(function (btn) {
          btn.setAttribute("aria-expanded", "true");
        });
    }

    // CSP: apply the page's nonce (relayed by the loader into
    // window._cnzNonce) to an element we are about to inject. The property
    // assignment is authoritative — under a nonce policy the content
    // attribute is not honoured on injected nodes.
    function cnzNonce(el) {
      if (window._cnzNonce) el.nonce = window._cnzNonce;
      return el;
    }

    /* ── Lazy translations ──────────────────────────────────────────────
       The bundle carries only the site's main language; every other
       language lives in a content-hashed side file (settings._i18n maps
       lang → URL). Hydration starts at parse time (parallel with geo/GVL)
       and render paths await it; if it can't load — offline first visit,
       timeout — _cnzEnsureLang aliases the main language onto the current
       one so every [currentLang] read keeps working. */
    function _cnzHydrateLang(settings, lang) {
      return new Promise(function (resolve) {
        try {
          if (!settings || !settings._i18n || !settings.shortCodes) return resolve();
          if (lang === CNZ_config.main_lang) return resolve();
          var url = settings._i18n[lang];
          if (!url) return resolve();
          var probe = Object.keys(settings.shortCodes)[0];
          if (probe && typeof settings.shortCodes[probe][lang] !== "undefined") {
            return resolve(); // already hydrated (or genuinely inline)
          }
          var xhr = new XMLHttpRequest();
          xhr.timeout = 2500;
          xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            if (xhr.status === 200) {
              try {
                var d = JSON.parse(xhr.responseText);
                if (d && d.sc) {
                  for (var k in d.sc) {
                    if (settings.shortCodes[k]) settings.shortCodes[k][lang] = d.sc[k];
                  }
                }
                if (d && d.ct && settings.cookieTypes) {
                  settings.cookieTypes.forEach(function (e) {
                    var t = d.ct[e.value];
                    if (!t) return;
                    ["type", "name", "description"].forEach(function (f) {
                      if (typeof t[f] !== "undefined" && e[f] && typeof e[f] === "object") {
                        e[f][lang] = t[f];
                      }
                    });
                  });
                }
              } catch (e) {}
            }
            resolve();
          };
          xhr.ontimeout = function () {
            resolve();
          };
          xhr.open("GET", url, true);
          xhr.send();
        } catch (e) {
          resolve();
        }
      });
    }

    function _cnzEnsureLang(settings, lang) {
      try {
        var main = CNZ_config.main_lang;
        if (!settings || !lang || lang === main) return;
        var sc = settings.shortCodes || {};
        for (var k in sc) {
          if (sc[k] && typeof sc[k] === "object" && typeof sc[k][lang] === "undefined" && typeof sc[k][main] !== "undefined") {
            sc[k][lang] = sc[k][main];
          }
        }
        (settings.cookieTypes || []).forEach(function (e) {
          ["type", "name", "description"].forEach(function (f) {
            if (e[f] && typeof e[f] === "object" && typeof e[f][lang] === "undefined" && typeof e[f][main] !== "undefined") {
              e[f][lang] = e[f][main];
            }
          });
        });
      } catch (e) {}
    }

    // Kick hydration off immediately — parallel with everything else the
    // boot does. Exposed on window so the injected IAB bundle can gate its
    // own render path on it.
    var _cnzI18nReady = (function () {
      try {
        var l = _getLang();
        return Promise.all([
          _cnzHydrateLang(CNZ_config.settings, l),
          CNZ_config.ccpa_setting && CNZ_config.ccpa_setting.shortCodes
            ? _cnzHydrateLang(CNZ_config.ccpa_setting, l)
            : Promise.resolve(),
        ]);
      } catch (e) {
        return Promise.resolve();
      }
    })();
    window._cnzI18nReady = _cnzI18nReady;

    /* ── Focus management (WCAG 2.1.1 / 2.1.2 / 2.4.3 / 2.4.7) ──────────
       One place owns keyboard behaviour for the banner and the preference
       modal. Every open/close path toggles the cnz-modal-open class, so a
       class observer centralizes trap + focus restoration without touching
       the many call sites. */
    var cnzFocus = (function () {
      var opener = null;
      var trapHandler = null;
      var trappedModal = null;
      var bannerFocused = false;

      // NOT offsetParent: it is null for every position:fixed element, and
      // both #Conzent and .conzent-modal are fixed. With that check the
      // banner was never seen as visible, so it never took initial focus and
      // never fired conzent:banner_shown, and focus never returned to it on
      // close — on every layout, for every customer, since the module
      // shipped. Rendered boxes plus computed visibility is what "visible"
      // means here.
      function visible(el) {
        if (!el || !el.getClientRects || el.getClientRects().length === 0) return false;
        try {
          return getComputedStyle(el).visibility !== "hidden";
        } catch (e) {
          return true;
        }
      }

      // Move focus, and keep trying briefly if it does not take. The modal
      // opens by a class flip that the observer reports before the element
      // is in a focusable state, so a single focus() call was silently lost
      // and keyboard users were left on <body> behind a dialog that had
      // "opened". Bounded: five attempts inside a second.
      function focusSoon(el, done) {
        var delays = [0, 50, 150, 400, 800];
        var i = 0;
        (function attempt() {
          try {
            el.focus({ preventScroll: true });
          } catch (e) {}
          if (document.activeElement === el || el.contains(document.activeElement)) {
            if (done) done(true);
            return;
          }
          if (i >= delays.length) {
            if (done) done(false);
            return;
          }
          setTimeout(attempt, delays[i++]);
        })();
      }

      function focusables(root) {
        var sel =
          'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
        return Array.prototype.filter.call(root.querySelectorAll(sel), visible);
      }

      function closeModal(modal) {
        var btn = _QE("#preCloseBtn");
        if (btn && visible(btn)) {
          btn.click(); // reuse the exact close path (state + overlay handling)
        } else {
          // No close control configured (the default — most sites, this one
          // included): closing on Escape used to drop the class and stop,
          // leaving the visitor with no banner and no dialog, consent
          // ungiven and blocking still on. Bring the banner back exactly as
          // the close button does.
          modal.classList.remove("cnz-modal-open");
          if (typeof conzentOpenBox === "function") conzentOpenBox();
        }
      }

      function release(modal) {
        if (trapHandler && modal) modal.removeEventListener("keydown", trapHandler);
        trapHandler = null;
        trappedModal = null;
        var back = opener && document.contains(opener) ? opener : _QE("#Conzent");
        opener = null;
        // Not gated on visible(): the banner fades back in a few hundred
        // milliseconds after the dialog goes, and focusSoon retries until it
        // can take focus. Gating here meant focus never returned.
        if (back) {
          focusSoon(back);
        }
        cnzEvent("conzent:preference_center_closed", {});
      }

      function trap(modal) {
        if (trappedModal === modal) return;
        opener = document.activeElement;
        trappedModal = modal;
        trapHandler = function (e) {
          if (e.key === "Escape" || e.key === "Esc") {
            e.preventDefault();
            closeModal(modal);
            return;
          }
          if (e.key !== "Tab") return;
          var f = focusables(modal);
          if (!f.length) return;
          var first = f[0];
          var last = f[f.length - 1];
          if (
            e.shiftKey &&
            (document.activeElement === first || !modal.contains(document.activeElement))
          ) {
            e.preventDefault();
            last.focus();
          } else if (!e.shiftKey && document.activeElement === last) {
            e.preventDefault();
            first.focus();
          }
        };
        modal.addEventListener("keydown", trapHandler);
        focusSoon(modal);
        cnzEvent("conzent:preference_center_opened", {});
      }

      function syncTabs() {
        _QEA('.cnz-tab [role="tab"]').forEach(function (tab) {
          var active = tab.classList.contains("tab-active");
          tab.setAttribute("aria-selected", active ? "true" : "false");
          tab.setAttribute("tabindex", active ? "0" : "-1");
        });
      }

      function focusBannerWhenVisible(banner) {
        // Initial focus goes to the CONTAINER: the screen reader announces
        // the dialog's name + description (the whole notice). Focusing
        // "Accept all" would announce only the affirmative option — a
        // consent-neutrality problem — and risks accidental activation.
        if (bannerFocused) return;
        if (visible(banner)) {
          bannerFocused = true;
          focusSoon(banner);
          cnzEvent("conzent:banner_shown", {});
          return;
        }
        var vo = new MutationObserver(function () {
          if (!bannerFocused && visible(banner)) {
            bannerFocused = true;
            vo.disconnect();
            focusSoon(banner);
            cnzEvent("conzent:banner_shown", {});
          }
        });
        vo.observe(banner, { attributes: true, attributeFilter: ["class", "style"] });
      }

      function attach(banner, modal) {
        if (banner) {
          focusBannerWhenVisible(banner);

          // Escape maps to the configured close control when one is enabled.
          // Dismissal leaves consent UNGIVEN (blocking stays active) and is
          // never recorded as consent. No close control → no-op: Tab leaves
          // the banner freely, so there is no keyboard trap to escape.
          banner.addEventListener("keydown", function (e) {
            if (e.key !== "Escape" && e.key !== "Esc") return;
            var closer = _QE("#Conzent #closeIcon") || _QE("#Conzent #cookieOptCancel");
            if (closer && visible(closer)) {
              e.preventDefault();
              closer.click();
            }
          });
        }

        if (modal) {
          var wasOpen = modal.classList.contains("cnz-modal-open");
          var mo = new MutationObserver(function () {
            var open = modal.classList.contains("cnz-modal-open");
            if (open && !wasOpen) trap(modal);
            else if (!open && wasOpen) release(modal);
            wasOpen = open;
          });
          mo.observe(modal, { attributes: true, attributeFilter: ["class"] });
          if (wasOpen) trap(modal);
        }

        // IAB tab strip: roving tabindex + arrow keys; click keeps
        // aria-selected in sync with the existing tab-active toggling.
        var list = _QE('.cnz-tab[role="tablist"]');
        if (list) {
          list.addEventListener("click", function () {
            setTimeout(syncTabs, 0);
          });
          list.addEventListener("keydown", function (e) {
            var tabs = Array.prototype.filter.call(_QEA('.cnz-tab [role="tab"]'), visible);
            if (!tabs.length) return;
            var i = tabs.indexOf(document.activeElement);
            var next = null;
            if (e.key === "ArrowRight" || e.key === "ArrowDown") next = tabs[(i + 1) % tabs.length];
            else if (e.key === "ArrowLeft" || e.key === "ArrowUp")
              next = tabs[(i - 1 + tabs.length) % tabs.length];
            else if (e.key === "Home") next = tabs[0];
            else if (e.key === "End") next = tabs[tabs.length - 1];
            else if (e.key === "Enter" || e.key === " " || e.key === "Spacebar") {
              if (i >= 0) {
                e.preventDefault();
                tabs[i].click();
                setTimeout(syncTabs, 0);
              }
              return;
            }
            if (next) {
              e.preventDefault();
              next.click();
              next.focus();
              setTimeout(syncTabs, 0);
            }
          });
        }
      }

      // Delegated listeners work regardless of when the banner renders.
      document.addEventListener("keydown", function (e) {
        var t = e.target && e.target.closest ? e.target.closest(".conzent-revisit") : null;
        if (!t) return;
        if (e.key === "Enter" || e.key === " " || e.key === "Spacebar") {
          e.preventDefault();
          t.click();
        }
      });

      document.addEventListener("click", function (e) {
        var btn =
          e.target && e.target.closest ? e.target.closest(".conzent-accordion-btn") : null;
        if (!btn) return;
        setTimeout(function () {
          var acc = btn.closest(".conzent-accordion");
          if (acc && btn.hasAttribute("aria-expanded")) {
            btn.setAttribute(
              "aria-expanded",
              acc.classList.contains("cnz-active") ? "true" : "false",
            );
          }
        }, 0);
      });

      (function watch() {
        var banner = _QE("#Conzent");
        var modal = _QE(".conzent-modal");
        if (banner || modal) {
          attach(banner, modal);
          return;
        }
        var bo = new MutationObserver(function () {
          var b = _QE("#Conzent");
          var m = _QE(".conzent-modal");
          if (b || m) {
            bo.disconnect();
            attach(b, m);
          }
        });
        if (document.body) {
          bo.observe(document.body, { childList: true });
        } else {
          document.addEventListener("DOMContentLoaded", function () {
            var b = _QE("#Conzent");
            var m = _QE(".conzent-modal");
            if (b || m) {
              attach(b, m);
            } else {
              bo.observe(document.body, { childList: true });
            }
          });
        }
      })();

      return { syncTabs: syncTabs };
    })();

    // Keep every copy of a category switch in step.
    //
    // Three layouts (dialog, tabcard, wall) show the category switches on the
    // first layer AND inherit the preference center that shows them again, so
    // a visitor sees two switches for the same category. They were entirely
    // independent, and saving collects every CHECKED box by value — so
    // turning Analytics off in the preference center left the banner's copy
    // on, and the category the visitor had just refused was recorded as
    // consented. A consent platform must never do that, so this is a
    // correctness fix, not a tidiness one.
    //
    // Delegated from the document because the banner and the preference
    // center are injected, re-rendered on language change, and on some
    // layouts rebuilt entirely.
    document.addEventListener("change", function (e) {
      var box = e.target;
      if (!box || box.name !== "gdprPrefItem" || box.type !== "checkbox") {
        return;
      }
      _QEA('input[name="gdprPrefItem"]').forEach(function (other) {
        if (other !== box && other.value === box.value) {
          other.checked = box.checked;
        }
      });
    });

    function _detectPageLang() {
      // 1. hreflang: most specific for multi-language sites
      var hreflangs = document.querySelectorAll(
        'link[rel="alternate"][hreflang]',
      );
      if (hreflangs.length > 0) {
        var loc = window.location.href
          .replace(/[#?].*$/, "")
          .replace(/\/+$/, "");
        for (var i = 0; i < hreflangs.length; i++) {
          var href = (hreflangs[i].getAttribute("href") || "")
            .replace(/[#?].*$/, "")
            .replace(/\/+$/, "");
          if (href && loc === href && hreflangs[i].hreflang !== "x-default") {
            return hreflangs[i].hreflang;
          }
        }
      }

      // 2. HTML lang attribute
      var htmlLang = document.documentElement.lang;
      if (htmlLang) return htmlLang;

      // 3. Content-Language meta tag
      var metaLang = document.querySelector(
        'meta[http-equiv="content-language"]',
      );
      if (metaLang && metaLang.content) return metaLang.content;

      // 4. Browser language
      return navigator.language || "";
    }

    function _getLang() {
      // Re-detect in case the page language changed (SPA, dynamic updates)
      var currentLang = _detectPageLang() || CNZ_config.currentLang;

      // "no" is the ISO macrolanguage; translations exist only as nb/nn.
      if ("no" === currentLang || 0 === String(currentLang).indexOf("no-")) {
        currentLang = "nb";
      }

      if (CNZ_config.prefered_langs.indexOf(currentLang) !== -1) {
        // Exact match — use as-is
      } else {
        var langPart = currentLang.split("_");

        langPart = langPart[0].split("-");

        if (CNZ_config.prefered_langs.indexOf(langPart[0]) !== -1) {
          currentLang = langPart[0];
        } else {
          currentLang = CNZ_config.default_lang;
        }
      }

      CNZ_config.currentLang = currentLang;

      return currentLang;
    }

    function getCnzConsent() {
      var e = {};

      e["necessary"] = true;

      e["analytics"] =
        checkAllowedCookie("analytics") == "granted" ? true : false;

      e["advertisement"] =
        checkAllowedCookie("marketing") == "granted" ? true : false;

      e["functional"] =
        checkAllowedCookie("functional") == "granted" ? true : false;

      e["preferences"] =
        checkAllowedCookie("preferences") == "granted" ? true : false;

      e["performance"] =
        checkAllowedCookie("performance") == "granted" ? true : false;

      e["unclassified"] =
        checkAllowedCookie("unclassified") == "granted" ? true : false;

      e["meta"] =
        typeof fbq === "function" &&
        checkAllowedCookie("marketing") == "granted"
          ? "grant"
          : "revoke";

      return e;
    }

    // ── COOKIE-MODULE-START ──────────────────────────────
    const Conzent_Cookie = {
      set: function (name, value, days) {
        var same_site = "";

        if (days) {
          var expires = "; expires=" + daysToUTC(days);
        } else {
          var expires = "";
        }

        /*if(opt == 1){

						same_site = ";domain="+CNZ_config.settings._root_domain+"; SameSite=Strict;secure";

					}

					*/

        //same_site = ";domain=;SameSite=Strict;secure";

        var n_domain =
            arguments.length > 4 && void 0 !== arguments[4]
              ? ""
              : CNZ_config.user_site.consent_sharing_enabled == 1
                ? "." + getRootDomain()
                : "",
          isHttps = "https:" === window.location.protocol,
          sameSiteMode = String(
            CNZ_config.settings.cookie_samesite || "lax",
          ).toLowerCase();

        // SameSite=None requires Secure; browsers reject it on plain HTTP.
        if ("none" === sameSiteMode && !isHttps) {
          sameSiteMode = "lax";
        }

        var secureAttribute =
          "none" === sameSiteMode
            ? ";SameSite=None;secure"
            : ";SameSite=" +
              ("strict" === sameSiteMode ? "Strict" : "Lax") +
              (isHttps ? ";secure" : "");

        same_site = ";domain=" + n_domain + "" + secureAttribute;

        if (n_domain != "") {
          // A pre-existing host-only cookie of the same name would shadow the
          // domain-wide one on this host — expire it before the domain write.
          document.cookie =
            name + "=; expires=" + daysToUTC(-365) + "; Max-Age=0; path=/";
        }

        document.cookie = name + "=" + value + expires + "; path=/" + same_site;
      },

      read: function (name) {
        const cookie_item = document.cookie
          .split(";")
          .reduce((acc, cookieString) => {
            // Split on the FIRST "=" only. The old destructure took [1] from a
            // full split, so any value containing "=" (base64 padding, a nested
            // key=value payload) was silently truncated at the first one.
            const idx = cookieString.indexOf("=");

            if (idx === -1) {
              return acc;
            }

            const key = cookieString.slice(0, idx).trim();
            const raw = cookieString.slice(idx + 1).trim();

            if (key && raw) {
              // set() writes values raw, with no encodeURIComponent, so this
              // decode is asymmetric: a stray "%" in ANY cookie on the domain
              // throws URIError and would otherwise take down every read.
              try {
                acc[key] = decodeURIComponent(raw);
              } catch (e) {
                acc[key] = raw;
              }
            }

            return acc;
          }, {});

        return name ? cookie_item[name] || "" : cookie_item;
      },

      exists: function (name) {
        return !!this.read(name);
      },

      getallcookies: function () {
        var pairs = document.cookie.split(";");

        var cookieslist = {};

        var pairs_length = pairs.length;

        for (var i = 0; i < pairs_length; i++) {
          var pair = pairs[i].split("=");

          cookieslist[(pair[0] + "").trim()] = unescape(pair[1]);
        }

        return cookieslist;
      },

      clearallCookies: function () {
        var conzentCookies = [
          "conzentConsent",
          "conzentConsentPrefs",
          "conzent_id",
          "lastRenewedDate",
          "conzent_variant",
          "euconsent-v2",
          "euconsent",
          "conzent_tcfca",
        ];

        let allcookies = this.getallcookies();

        for (var i = 0; i < Object.keys(allcookies).length; i++) {
          var cookie_name = Object.keys(allcookies)[i].split("=")[0];

          if (conzentCookies.indexOf(cookie_name) === -1) {
            this.erase(cookie_name);
          }
        }
      },

      blockMissedCookie: function () {
        let allcookies = this.getallcookies();

        var newt = allcookies;

        var fetched_cookie = CNZ_config.settings.cookiesList;

        for (var i = 0; i < Object.keys(allcookies).length; i++) {
          var cookie_name = Object.keys(allcookies)[i].split("=")[0],
            cookie_found = 2;

          if (Object.keys(fetched_cookie).length > 0) {
            for (var jk = 0; jk < Object.keys(fetched_cookie).length; jk++) {
              var cc_list = Object.keys(fetched_cookie)[jk];

              if (fetched_cookie[cc_list].length > 0) {
                for (var jm = 0; jm < fetched_cookie[cc_list].length; jm++) {
                  if (cookie_name == fetched_cookie[cc_list][jm].name) {
                    cookie_found = 1;
                  }
                }
              }
            }
          }

          if (cookie_found == 2) {
            if (
              CNZ_config.settings.allowed_cookies.indexOf(cookie_name) !== -1
            ) {
            } else {
              //this.erase(cookie_name);
            }
          }
        }
      },

      erase: function (name) {
        // Never delete a cookie the site needs to work. See
        // window.cnzIsProtectedCookie at the top of this file: this is the
        // one place every deletion passes through.
        if (typeof window.cnzIsProtectedCookie === "function") {
          var necessaryNames = [];
          try {
            var list = (CNZ_config.settings.cookiesList || {}).necessary || [];
            for (var ni = 0; ni < list.length; ni++) {
              if (list[ni] && list[ni].name) necessaryNames.push(list[ni].name);
            }
          } catch (e) {}
          if (
            window.cnzIsProtectedCookie(
              name,
              necessaryNames,
              CNZ_config.settings.allowed_cookies || [],
            )
          ) {
            return;
          }
        }

        var expires = "; expires=" + daysToUTC(-365) + "; Max-Age=-99999999",
          value = "",
          n =
            arguments.length > 1 && void 0 !== arguments[1]
              ? arguments[1]
              : CNZ_config.user_site.consent_sharing_enabled == 1
                ? getRootDomain()
                : "",
          SecureAttribute =
            "https:" === window.location.protocol ? "; secure" : "";

        // 1. Delete without domain (handles cookies set on exact hostname)
        document.cookie =
          name + "=" + value + expires + "; path=/" + SecureAttribute;

        // 2. Delete with explicit domain if provided
        if (n != "") {
          document.cookie =
            name +
            "=" +
            value +
            expires +
            "; path=/; domain=" +
            n +
            SecureAttribute;
        }

        // 3. Every parent domain of this host. Trackers store _ga, _fbp and
        // the like on the highest domain the browser accepts, which for
        // www.example.co.uk is example.co.uk. The last two labels alone
        // gave co.uk, which no browser accepts, so the cookie stayed. The
        // browser ignores the attempt on a public suffix.
        var i_dt = window.location.hostname.split(".");

        for (var di = 0; di <= i_dt.length - 2; di++) {
          document.cookie =
            name +
            "=" +
            value +
            expires +
            "; path=/; domain=" +
            i_dt.slice(di).join(".") +
            SecureAttribute;
        }

        var x_val = localStorage.getItem(name);
        x_val && localStorage.removeItem(name);

        var u_val = sessionStorage.getItem(name);
        u_val && sessionStorage.removeItem(name);
      },
    };
    // ── COOKIE-MODULE-END ────────────────────────────────

    const consentFun = {
      onConsentAccept: () => {
        // It will inject scripts in head if cookie preferences menu(showSettingsBtn) is enabled

        //CNZ_config.settings.showSettingsBtn? injectScripts() : null;

        injectScripts();
      },

      onConsentSaved: () => {
        // It will inject scripts in head if cookie preferences menu(showSettingsBtn) is enabled

        //CNZ_config.settings.showSettingsBtn? injectScripts() : null;

        injectScripts();

        // A saved choice can switch categories off.
        Conzent_Blocker.withdrawRefusedCookies();
      },

      onConsentReject: () => {
        // Rejecting stops tracking from here on and removes the cookies of
        // the categories refused, and nothing else. The wipe that used to sit
        // here deleted every cookie except Conzent's own, a shop's basket
        // included. Rule: never wipe the cookies already set at the moment
        // consent changes; remove by category only.
        injectScripts();

        Conzent_Blocker.withdrawRefusedCookies();
      },
    };

    const blockScriptIframe = {
      scripts: function () {
        //const allscript = _QEA('script[data-consent]');

        const allscript = _QEA("script");

        allscript.forEach(function (script_tag) {
          //			  	console.log(script_tag.getAttribute('src'));

          if (script_tag.getAttribute("type") == "") {
            script_tag.setAttribute("type", "text/javascript");
          }

          if (script_tag.getAttribute("src") != null) {
            for (
              var ij = 0;
              ij < CNZ_config.settings.allowed_scripts.length;
              ij++
            ) {
              var newsrc = script_tag.getAttribute("src");

              if (
                newsrc.indexOf(CNZ_config.settings.allowed_scripts[ij]) !== -1
              ) {
                script_tag.setAttribute("data-consent", "necessary");

                script_tag.setAttribute("data-blocked", "no");

                script_tag.setAttribute("type", "text/javascript");
              } else {
                script_tag.addEventListener(
                  "beforescriptexecute",
                  function e(r) {
                    (r.preventDefault(),
                      script_tag.removeEventListener("beforescriptexecute", e));
                  },
                );
              }
            }
          }

          CNZ_config.settings.beaconsList.forEach(function (script_src) {
            if (script_src.url.indexOf(script_tag.getAttribute("src")) !== -1) {
              if (script_src.category == "unclassified") {
                if (CNZ_config.settings.blockUnspecifiedBeacons == true) {
                  script_tag.setAttribute("data-consent", script_src.category);

                  //script_tag.setAttribute('data-blocked','yes');

                  //script_tag.setAttribute('type',"text/plain");
                } else {
                  script_tag.setAttribute("data-consent", script_src.category);
                }
              } else {
                if (script_src.category == "necessary") {
                  script_tag.setAttribute("data-blocked", "no");

                  script_tag.setAttribute("type", "text/javascript");
                }

                script_tag.setAttribute("data-consent", script_src.category);
              }
            }
          });

          if (
            CNZ_config.settings.allowed_categories.indexOf(
              script_tag.getAttribute("data-consent"),
            ) !== -1
          ) {
            script_tag.setAttribute("type", "text/javascript");
          } else {
            //console.log(script_tag.getAttribute('data-consent'));

            //script_tag.setAttribute('type',"text/plain");

            script_tag.setAttribute("data-consent", "unclassified");
          }

          if (!script_tag.hasOwnProperty("data-consent")) {
            for (
              var ij = 0;
              ij < CNZ_config.settings.allowed_scripts.length;
              ij++
            ) {
              var newsrc = script_tag.getAttribute("src");

              if (newsrc) {
                if (
                  newsrc.indexOf(CNZ_config.settings.allowed_scripts[ij]) !== -1
                ) {
                  script_tag.setAttribute("data-consent", "necessary");

                  script_tag.setAttribute("data-blocked", "no");

                  script_tag.setAttribute("type", "text/javascript");
                } else {
                  script_tag.setAttribute("data-consent", "unclassified");
                }
              } else {
                script_tag.setAttribute("data-consent", "unclassified");
              }
            }
          }

          if (script_tag.getAttribute("data-consent") !== "necessary") {
            if (
              script_tag.getAttribute("type") == "text/javascript" ||
              script_tag.getAttribute("type") == "application/javascript"
            ) {
              //script_tag.setAttribute('type',"text/plain");

              if (
                CNZ_config.settings.allowed_categories.indexOf(
                  script_tag.getAttribute("data-consent"),
                ) !== -1
              ) {
                //script_tag.setAttribute('type',"text/javascript");
              } else {
                //console.log(3);

                /*script_tag.setAttribute('type',"text/plain");*/

                script_tag.addEventListener(
                  "beforescriptexecute",
                  function e(r) {
                    (r.preventDefault(),
                      script_tag.removeEventListener("beforescriptexecute", e));
                  },
                );
              }
            }
          }

          if (script_tag.getAttribute("data-consent") == "necessary") {
            script_tag.setAttribute("type", "text/javascript");

            script_tag.setAttribute("data-blocked", "no");
          }
        });
      },

      iframes: function () {
        const alliframe = _QEA("iframe");

        alliframe.forEach(function (script_tag) {
          if (
            script_tag.getAttribute("data-consent") !== "necessary" ||
            !script_tag.hasOwnProperty("data-consent")
          ) {
            //script_tag.setAttribute('data-blocked',"yes");

            script_tag.setAttribute(
              "data-cnz-placeholder",
              CNZ_config.placeholderText,
            );

            script_tag.setAttribute("data-consent", "marketing");

            if (script_tag.hasAttribute("src")) {
              script_tag.setAttribute(
                "data-cnz-src",
                script_tag.getAttribute("src"),
              );
            }
          }
        });
      },
    };

    const ConzentFN = function (event) {
      var current_settings = CNZ_config.settings;

      _cnzDebug(
        "info",
        "ConzentFN called with event: " + (event || "(empty — initial load)"),
      );

      // No banner config loaded (e.g. framework/template mismatch) — nothing to render
      if (!current_settings.html) {
        _cnzDebug(
          "hide",
          "ConzentFN: settings.html is missing — banner HTML template not loaded. Cannot render banner.",
        );
        _showDebugState();
        if (
          typeof Conzent_Blocker !== "undefined" &&
          Conzent_Blocker.runScripts
        ) {
          Conzent_Blocker.runScripts();
        }
        return;
      }

      var domain_name = window.location.host;

      var url_param = window.location.href;

      var currentLang = _getLang();

      // Lazy-translation safety net: whatever happened to the hydration
      // fetch (or if the language changed after boot), alias the main
      // language onto currentLang so no [currentLang] read is undefined.
      _cnzEnsureLang(current_settings, currentLang);

      // CSP: build the banner stylesheet via createElement so the nonce
      // PROPERTY lands on it — an HTML-string <style> is dead under a
      // style-src nonce policy.
      (function () {
        var cssRaw = String(current_settings.css_content || "");
        var st = cnzNonce(document.createElement("style"));
        st.id = "conzentCss";
        st.textContent = cssRaw
          .replace(/^\s*<style[^>]*>/i, "")
          .replace(/<\/style>\s*$/i, "");
        _QE("head").appendChild(st);
      })();

      CNZ_config.placeholderText = CNZ_config.placeholder_trans[currentLang];
      //

      Conzent_Blocker.retriveCookies();

      changeRootVariables();

      // Before the stored choice is read: a renewal must end it first. A US
      // visitor's opt-out is not ended by a renewal.
      if (!cnzApplyUsOptOut()) cnzRenewConsentIfDue();

      let conzentConsentExists = cookieExists("conzentConsent");

      let cookiePrefsValue = accessCookie("conzentConsentPrefs");

      // If consent is not accepted

      var preferences = cookiePrefsValue ? JSON.parse(cookiePrefsValue) : null;

      if (url_param.includes("?cnz_preview=true")) {
      }

      let cookieTypes = '<ul class="cnz_banner_cookie_list">';

      current_settings.cookieTypes.forEach((field) => {
        // The first-layer list carries only real choices: necessary is
        // always-on (a disabled toggle says nothing) and unclassified is
        // noise. Both stay in the preference center, where the save logic
        // still reads them.
        if (field.value == "necessary" || field.value == "unclassified") {
          return;
        }

        if (field.type[currentLang] !== "" && field.value[currentLang] !== "") {
          let cookieTypeDescription = "";

          if (field.description[currentLang] !== false) {
            //cookieTypeDescription = ' title="' + field.description[currentLang] + '"';
          }

          cookieTypes +=
            '<li><div class="conzent-switch"><input type="checkbox" id="PrefItem' +
            field.value +
            '" name="gdprPrefItem" value="' +
            field.value +
            '" data-compulsory="off" class="sliding-switch"> <label for="PrefItem' +
            field.value +
            '"' +
            cookieTypeDescription +
            ">" +
            field.type[currentLang] +
            "</label></div></li>";
        }
      });

      cookieTypes += "</ul>";

      let cookieNotice = current_settings.html;

      let audit_html = current_settings.cookie_audit_table;

      [IAB_REPLACE_TAGS];

      for (var k in current_settings.shortCodes) {
        if (
          typeof current_settings.shortCodes[k][currentLang] === "undefined"
        ) {
          cookieNotice = cookieNotice.replaceAll(
            "[" + k + "]",
            current_settings.shortCodes[k][CNZ_config.main_lang],
          );

          audit_html = audit_html.replaceAll(
            "[" + k + "]",
            current_settings.shortCodes[k][CNZ_config.main_lang],
          );
        } else {
          cookieNotice = cookieNotice.replaceAll(
            "[" + k + "]",
            current_settings.shortCodes[k][currentLang],
          );

          audit_html = audit_html.replaceAll(
            "[" + k + "]",
            current_settings.shortCodes[k][currentLang],
          );
        }
      }

      [IAB_REPLACE_COUNT];

      //show_cookie_on_banner

      cookieNotice = cookieNotice.replaceAll(
        "[banner_cookie_list]",
        cookieTypes,
      );

      if (current_settings.close_button_status === 1) {
        cookieNotice = cookieNotice.replaceAll(
          "[conzent_close_button]",
          closeIcon,
        );
      } else {
        cookieNotice = cookieNotice.replaceAll("[conzent_close_button]", "");
      }

      cookieNotice = cookieNotice.replaceAll(
        "[conzent_revisit_icon]",
        revisitcookieIcon(),
      );

      cookieNotice = cookieNotice.replaceAll("[conzent_logo]", cookieIcon());

      cookieNotice = cookieNotice.replaceAll(
        "[banner_type]",
        current_settings.banner_type,
      );

      cookieNotice = cookieNotice.replaceAll(
        "[display_position]",
        current_settings.banner_position,
      );

      cookieNotice = cookieNotice.replaceAll(
        "[preference_type]",
        current_settings.preference_type,
      );

      cookieNotice = cookieNotice.replaceAll(
        "[preference_position]",
        current_settings.preference_position,
      );

      var overview_content = "";

      var txt_width = window.innerWidth < 376 ? 150 : 300;

      if (
        current_settings.default_laws == "gdpr" ||
        current_settings.default_laws == "gdpr_ccpa"
      ) {
        current_settings.show_more_button =
          current_settings.show_more_button.replaceAll(
            "[conzent_preference_center_show_more_button]",
            current_settings.shortCodes[
              "conzent_preference_center_show_more_button"
            ][currentLang],
          );

        current_settings.show_less_button =
          current_settings.show_less_button.replaceAll(
            "[conzent_preference_center_show_less_button]",
            current_settings.shortCodes[
              "conzent_preference_center_show_less_button"
            ][currentLang],
          );

        overview_content =
          current_settings.shortCodes["conzent_preference_center_overview"][
            currentLang
          ];
      }

      if (
        current_settings.default_laws == "ccpa" ||
        current_settings.default_laws == "gdpr_ccpa"
      ) {
        current_settings.show_more_button =
          current_settings.show_more_button.replaceAll(
            "[conzent_opt_out_center_show_more_button]",
            current_settings.shortCodes[
              "conzent_opt_out_center_show_more_button"
            ][currentLang],
          );

        current_settings.show_less_button =
          current_settings.show_less_button.replaceAll(
            "[conzent_opt_out_center_show_less_button]",
            current_settings.shortCodes[
              "conzent_opt_out_center_show_less_button"
            ][currentLang],
          );

        overview_content =
          current_settings.shortCodes["conzent_opt_out_center_overview"][
            currentLang
          ];
      }

      const cnzSaveConsent = function (b_action, law_type) {
        var log_vars = [];

        let cnzConsentExists = accessCookie("conzentConsent");

        let cnzPrefsValue = accessCookie("conzentConsentPrefs");

        var preferences_val = cnzPrefsValue ? JSON.parse(cnzPrefsValue) : null;

        var conzentConsentStatus = cnzConsentExists;

        if (conzentConsentStatus == true || b_action != "reject") {
          conzentConsentStatus = "yes";
        } else {
          conzentConsentStatus = "no";
        }

        CNZ_config.settings.cookieTypes.forEach((field) => {
          if (preferences_val && preferences_val.indexOf(field.value) !== -1) {
            log_vars.push(`${field.value}:yes`);
          } else {
            log_vars.push(`${field.value}:no`);
          }
        });

        [SAVE_TCF];

        log_vars.push(`conzentConsent:${conzentConsentStatus}`);

        var consent_time = cnzConsentTime();

        var params_form = new FormData();

        var conzent_id = accessCookie("conzent_id");
        if (CNZ_config.id_on_choice == 1) {
          // Created with the first choice, kept by later ones, and stored for
          // as long as the choice itself.
          if (!conzent_id || conzent_id === "false") {
            conzent_id = cnzNewConsentId();
          }
          Conzent_Cookie.set(
            "conzent_id",
            conzent_id,
            CNZ_config.settings.expires,
            1,
          );
          Conzent_Cookie.set(
            "lastRenewedDate",
            CNZ_config.settings.renew_consent,
            CNZ_config.settings.expires,
            1,
          );
          if (accessCookie("conzent_variant")) {
            Conzent_Cookie.erase("conzent_variant");
          }
        } else if (!conzent_id || conzent_id === "false") {
          conzent_id = conzentRandomKey();
          Conzent_Cookie.set(
            "conzent_id",
            conzent_id,
            CNZ_config.settings.expires,
            1,
          );
        }

        params_form.append("conzent_id", conzent_id);

        params_form.append("key", "[WEBSITE_KEY]");

        params_form.append("log", JSON.stringify(log_vars));

        params_form.append("consented_domain", window.location.host);

        params_form.append("cookie_list_version", "10");

        params_form.append("language", CNZ_config.currentLang);

        params_form.append("country", CNZ_config.currentTarget);

        params_form.append("consent_time", consent_time);

        [APPEND_FIELD_TCF];

        var opt_out_source = cnzUsSource();
        if (opt_out_source) {
          params_form.append("opt_out_source", opt_out_source);
        }
        if (CNZ_config._gppRecord) CNZ_config._gppRecord(params_form);

        if (window._cnzVariantId) {
          params_form.append("variant_id", window._cnzVariantId);
        }

        // Clicking Accept in a preview is a rehearsal, not a decision: it must
        // not be written into the customer's consent record.
        if (!window._cnzPreviewMode) {
          cnzQueue.send("consent", params_form);
        }

        // Re-observe cookies after consent to capture post-consent cookies (e.g. _ga, _fbp)
        setTimeout(function () {
          cnzPageViewLog("consent_cookies");
        }, 3000);

        setup_gcm();
        setup_meta_consent();
        setup_msconsent("update");
        setup_clarity_consent("update");
        setup_amazon_consent();
        // In Basic mode, GTM wasn't injected on load — inject now after consent
        setup_gtm_inject();
        syncConzentWithShoplift();
        cnzEvent("conzentck_consent_update", getCnzConsent());
        // Public API event — the legacy conzentck_* events keep firing
        cnzEvent("conzent:consent_saved", {
          action:
            b_action === "all"
              ? "accept_all"
              : b_action === "reject"
                ? "reject_all"
                : "save_preferences",
          categories: (function () {
            try {
              var p = accessCookie("conzentConsentPrefs");
              return p ? cnzWithoutUsWord(JSON.parse(p)) : [];
            } catch (e) {
              return [];
            }
          })(),
        });

        if (CNZ_config.settings.reload_on != 1) {
          const alliframe = _QEA("iframe");

          const allscripts = _QEA("script");

          blockItems(alliframe);

          blockItems(allscripts);

          // Show placeholders for early-blocked iframes
          if (window._cnzBlockedEls && window._cnzBlockedEls.length > 0) {
            window._cnzBlockedEls.forEach(function (el) {
              if (
                el.tagName.toLowerCase() === "iframe" &&
                el.getAttribute("data-cnz-blocked") === "pre-consent"
              ) {
                // One placeholder per held iframe (cnzPlaceholderFor skips
                // one that has its placeholder already, and one no longer in
                // the page, which used to throw here and stop the consent
                // change before anything was restored).
                cnzPlaceholderFor(el);
              }
            });
          }

          runCall();

          // Restore scripts/iframes blocked by the CMP loader's early observer
          Conzent_Blocker.runScripts();
        }
      };
      _cnzDebug(
        "info",
        "ConzentFN: Rendering banner HTML (delay: " +
          (current_settings.delay || 0) +
          "ms)",
      );
      // Runs through window.cnzWhenBody below: its first line needs <body>,
      // and everything after it (saved choices, releasing held scripts) was
      // skipped whenever the delay ran out before the parser got there.
      const cnzRenderAfterLoad = () => {
        _QE("body").insertAdjacentHTML("beforeend", cookieNotice);

        // Consent ID display -- small shield icon in banner footer
        (function () {
          var cid = accessCookie("conzent_id") || "";
          if (!cid || cid.length < 8) return;
          var short = (
            cid.substring(0, 4) +
            "-" +
            cid.substring(4, 8)
          ).toUpperCase();
          var el = document.createElement("div");
          el.className = "cnz-consent-id";
          el.setAttribute(
            "style",
            "position:fixed;bottom:8px;left:8px;z-index:2147483646;opacity:0.6;cursor:pointer;font-size:10px;font-family:monospace;color:#888;background:rgba(255,255,255,0.9);padding:2px 6px;border-radius:3px;border:1px solid #ddd;transition:opacity 0.2s;display:none;",
          );
          el.textContent = "\uD83D\uDEE1 " + short;
          el.title = "Your consent reference ID";
          el.addEventListener("mouseenter", function () {
            el.style.opacity = "1";
          });
          el.addEventListener("mouseleave", function () {
            el.style.opacity = "0.6";
          });
          el.addEventListener("click", function () {
            var tip = document.createElement("div");
            tip.setAttribute(
              "style",
              "position:fixed;bottom:32px;left:8px;z-index:2147483647;background:#fff;border:1px solid #ccc;border-radius:6px;padding:12px 16px;font-family:sans-serif;font-size:12px;color:#333;box-shadow:0 2px 8px rgba(0,0,0,0.15);max-width:280px;",
            );
            tip.innerHTML =
              '<div style="font-weight:600;margin-bottom:4px;">Consent ID: <span style="font-family:monospace;user-select:all;">' +
              short +
              '</span></div><div style="color:#666;font-size:11px;line-height:1.4;">This is your consent reference. You can use it to verify or withdraw your consent choice. <button style="margin-top:6px;padding:3px 10px;font-size:11px;cursor:pointer;border:1px solid #ccc;border-radius:3px;background:#f5f5f5;">Copy</button></div>';
            tip.querySelector("button").addEventListener("click", function () {
              if (navigator.clipboard) {
                navigator.clipboard.writeText(short);
                this.textContent = "Copied!";
              }
            });
            document.body.appendChild(tip);
            setTimeout(function () {
              if (tip.parentNode) tip.parentNode.removeChild(tip);
            }, 8000);
            tip.addEventListener("click", function (e) {
              e.stopPropagation();
            });
            document.addEventListener(
              "click",
              function rm() {
                if (tip.parentNode) tip.parentNode.removeChild(tip);
                document.removeEventListener("click", rm);
              },
              { once: true },
            );
          });
          document.body.appendChild(el);
        })();

        // Create placeholders for iframes blocked by the early CMP loader
        if (window._cnzBlockedEls && window._cnzBlockedEls.length > 0) {
          window._cnzBlockedEls.forEach(function (el) {
            if (el.tagName.toLowerCase() !== "iframe") return;
            if (
              !el.previousElementSibling ||
              !el.previousElementSibling.classList.contains(
                "cnz-iframe-placeholder",
              )
            ) {
              var w =
                el.getAttribute("data-cnz-width") ||
                el.getAttribute("width") ||
                "100%";
              var h =
                el.getAttribute("data-cnz-height") ||
                el.getAttribute("height") ||
                "300px";
              var pxTest = /px|%|vw|vh|em|rem/;
              w = pxTest.test(w) ? w : w + "px";
              h = pxTest.test(h) ? h : h + "px";
              var origSrc = el.getAttribute("data-cnz-src") || "";
              // No YouTube thumbnail: a request to YouTube before consent.
              var bgStyle = "background-color:rgba(30,30,30,0.85);";
              var placeholder = document.createElement("div");
              placeholder.className = "cnz-iframe-placeholder";
              placeholder.setAttribute("data-cnz-for", origSrc);
              placeholder.style.cssText =
                "width:" +
                w +
                ";height:" +
                h +
                ";display:flex;align-items:center;justify-content:center;position:relative;box-sizing:border-box;overflow:hidden;border-radius:6px;" +
                bgStyle;
              placeholder.innerHTML =
                '<div class="cnz-inner-text" style="text-align:center;padding:16px;color:#fff;cursor:pointer;">' +
                (CNZ_config.placeholderText ||
                  "This content requires cookies. Click to manage your preferences.") +
                "</div>";
              placeholder.addEventListener("click", function () {
                if (_QE(".conzent-modal")) {
                  _QE(".conzent-modal").classList.add("cnz-modal-open");
                }
                if (_QE(".conzent-overlay")) {
                  _QE(".conzent-overlay").classList.remove("cnz-hide");
                }
              });
              if (el.parentNode) {
                el.parentNode.insertBefore(placeholder, el);
              }
            }
          });
        }

        // Associated domains may carry their own privacy policy URL. The
        // generator keys policy_list by the www-stripped host, so look up the
        // same way or the entry can never be found.
        //
        // The guard is truthiness, not `!= ""`: an unknown host returns
        // undefined, and `undefined != ""` is true, which used to write the
        // literal string "undefined" into the policy link's href. A missing
        // entry must leave the template's own link alone.
        var current_domain = String(window.location.hostname).replace(
          /^www\./i,
          "",
        );

        if (current_domain !== "[SITE_DOMAIN]") {
          var domainPolicyUrl = (current_settings.policy_list || {})[
            current_domain
          ];

          if (domainPolicyUrl && _QE(".cnz-privacy-policy") != null) {
            _QE(".cnz-privacy-policy").setAttribute("href", domainPolicyUrl);
          }
        }

        [IAB_LOADELEMENT];

        if (current_settings.show_more_button != "") {
          var s = window.innerWidth < 376 ? 150 : 300,
            a = _QE(".overview_text");

          if (!(a.textContent.length < s)) {
            var u = a.innerHTML,
              l = new DOMParser()
                .parseFromString(u, "text/html")
                .querySelectorAll("body > p");

            if (!(l.length <= 1)) {
              for (var p = "", d = 0; d < l.length; d++) {
                if (d === l.length - 1) break;

                var v = l[d];

                if (
                  ("".concat(p).concat(v.outerHTML).length > s &&
                    v.insertAdjacentHTML(
                      "beforeend",
                      "...&nbsp;".concat(current_settings.show_more_button),
                    ),
                  (p = "".concat(p).concat(v.outerHTML)).length > s)
                )
                  break;
              }

              cnzShowMore();
            }
          }
        }

        _QEA(".cnz-tab li").forEach((ele) => {
          ele.addEventListener("click", function () {
            _QEA(".cnz-tabcontent").forEach((eleTab) => {
              eleTab.classList.add("hide-tab");
            });

            var selEle = this.getAttribute("id");

            _QEA(".cnz-tab li").forEach((eleLi) => {
              if (selEle == eleLi.getAttribute("id")) {
                eleLi.classList.add("tab-active");
              } else {
                eleLi.classList.remove("tab-active");
              }
            });

            if (_QE("#" + selEle + "Section")) {
              _QE("#" + selEle + "Section").classList.remove("hide-tab");
            }
          });
        });

        if (parseInt(current_settings.category_on_first_layer) == 1) {
          // The wrap ships with a duplicate accept/reject pair; the banner's
          // own btn-wrap already carries those, in every preference mode.
          if (_QE(".notice_button_wrap #cookieAccept")) {
            _QE(".notice_button_wrap #cookieAccept").remove();
          }

          if (_QE(".notice_button_wrap #cookieReject")) {
            _QE(".notice_button_wrap #cookieReject").remove();
          }

          if (current_settings.preference_type == "push_down") {
            // Push-down folds the preference center into the banner, so the
            // banner's save button replaces the preference center's copy.
            if (_QE(".conzent-prefrence-btn-wrapper #cookieSavePreferences")) {
              _QE(
                ".conzent-prefrence-btn-wrapper #cookieSavePreferences",
              ).remove();
            }
          }

          if (_QE(".notice_button_wrap")) {
            _QE(".notice_button_wrap").style.display = "flex";
          }

          // Align the banner's save button with the far-right button of the
          // row above (usually Accept All): button counts vary per config,
          // so measure the real button instead of guessing widths in CSS.
          // Retries cover the banner still being hidden at setup time.
          var cnzSyncSaveWidth = function () {
            var btnRow = _QE(".conzent-notice .btn-wrap");
            var saveBtn = _QE(".notice_button_wrap #cookieSavePreferences");
            if (!btnRow || !saveBtn) return false;
            var rowBtns = btnRow.querySelectorAll("button, .cnz-btn");
            var last = rowBtns.length ? rowBtns[rowBtns.length - 1] : null;
            if (!last || last.offsetWidth <= 0) return false;
            saveBtn.style.width = last.offsetWidth + "px";
            saveBtn.style.maxWidth = "none";
            saveBtn.style.flex = "0 0 auto";
            return true;
          };
          if (!cnzSyncSaveWidth()) {
            var cnzSyncTries = 0;
            var cnzSyncTimer = setInterval(function () {
              if (cnzSyncSaveWidth() || ++cnzSyncTries >= 20) {
                clearInterval(cnzSyncTimer);
              }
            }, 500);
          }
          window.addEventListener("resize", cnzSyncSaveWidth);
        } else {
          if (_QE(".notice_button_wrap")) {
            _QE(".notice_button_wrap").remove();
          }
        }

        if (current_settings.preference_type == "push_down") {
          var box_style = _QE(
            ".conzent-modal .conzent-preference-center",
          ).getAttribute("style");

          var newItem = document.createElement("div");

          newItem.className = "conzent-preference-center-wrapper";

          newItem.appendChild(
            _QE(".conzent-preference-center .conzent-preference-header"),
          );

          newItem.appendChild(
            _QE(".conzent-preference-center .conzent-preference-body-wrapper"),
          );

          newItem.innerHTML =
            "<div class='conzent-preference-center'><div class='conzent-preference'>" +
            newItem.innerHTML +
            "</div></div>";

          _QE("#Conzent").appendChild(newItem);

          _QE(".conzent-preference-center").appendChild(
            _QE(".conzent-footer-wrapper"),
          );

          if (_QE("#preCloseBtn")) _QE("#preCloseBtn").remove();

          if (_QE(".conzent-modal")) _QE(".conzent-modal").remove();

          if (_QE("#Conzent")) _QE("#Conzent").classList.add("push_down");

          if (_QE(".conzent-preference-center"))
            _QE(".conzent-preference-center").setAttribute("style", box_style);
        }

        var _cnzCookiesLoaded = false;
        var _cnzCookiesRequested = false;

        function _cnzRenderCookieTables(selector) {
          var prefix = selector || "";
          current_settings.cookieTypes.forEach(function (field) {
            // Every copy of the category, not the first one in the document.
            // Three layouts render the list twice (first layer + preference
            // center); this used to resolve by id through querySelector, so
            // the banner's table was filled and the preference center's was
            // left empty on every one of them.
            var els = _QEA(
              prefix +
                '[data-cnz-category="' +
                field.value +
                '"] .conzent-cookie-table',
            );
            if (!els.length) return;
            if (current_settings.cookiesList.hasOwnProperty(field.value)) {
              // Cookie names, descriptions and durations come from the
              // cookies API and are data: they only ever reach the page as
              // text. The labels are the site's own translations and keep
              // their markup.
              var tpl = document.createDocumentFragment();
              current_settings.cookiesList[field.value].forEach(
                function (item) {
                  var desc =
                    (item.description && item.description[currentLang]) || "";
                  var dur = (item.duration && item.duration[currentLang]) || "";
                  var ul = document.createElement("ul");
                  ul.className = "cookie-items";
                  ul.appendChild(
                    _cnzCookieRow("conzent_cookie_list_cookie", item.name),
                  );
                  ul.appendChild(
                    _cnzCookieRow("conzent_cookie_list_description", desc),
                  );
                  ul.appendChild(
                    _cnzCookieRow("conzent_cookie_list_duration", dur),
                  );
                  tpl.appendChild(ul);
                },
              );
              els.forEach(function (el) {
                el.textContent = "";
                el.appendChild(tpl.cloneNode(true));
              });
            } else {
              var markup =
                "<p class='no-cookie-display'>" +
                current_settings.shortCodes[
                  "conzent_cookie_list_no_cookie_to_display_text"
                ][currentLang] +
                "</p>";
              els.forEach(function (el) {
                el.innerHTML = markup;
              });
            }
          });
        }

        // <li><div class="item-name">label</div><div class="item-value">
        // value</div></li>, the value set as text only.
        function _cnzCookieRow(labelKey, value) {
          var label = (current_settings.shortCodes[labelKey] || {})[
            currentLang
          ];
          var li = document.createElement("li");
          var nameDiv = document.createElement("div");
          nameDiv.className = "item-name";
          nameDiv.innerHTML = label == null ? "" : String(label);
          var valueDiv = document.createElement("div");
          valueDiv.className = "item-value";
          valueDiv.textContent = value == null ? "" : String(value);
          li.appendChild(nameDiv);
          li.appendChild(valueDiv);
          return li;
        }

        // `force` is the policy page: a .cnz-cookie-table embed wants the
        // rows whether or not the banner itself lists cookies.
        function _cnzFetchCookies(force) {
          if (_cnzCookiesLoaded || _cnzCookiesRequested) return;
          if (!force && current_settings.show_cookie_on_banner !== 1) return;
          _cnzCookiesRequested = true;

          current_settings.cookieTypes.forEach(function (field) {
            _QEA(
              '[data-cnz-category="' +
                field.value +
                '"] .conzent-cookie-table',
            ).forEach(function (el) {
              el.innerHTML = "<p class='cnz-loading'>Loading...</p>";
            });
          });

          var xhr = new XMLHttpRequest();
          xhr.onreadystatechange = function () {
            if (xhr.readyState === 4) {
              if (xhr.status === 200) {
                try {
                  var resp = JSON.parse(xhr.responseText);
                  current_settings.cookiesList = resp.cookies || {};
                  _cnzRenderCookieTables("");
                  if (_QE(".cnz-cookie-table"))
                    _cnzRenderCookieTables(".cnz-cookie-table ");
                  _cnzCookiesLoaded = true;
                } catch (e) {
                  _cnzCookiesRequested = false;
                  _cnzRenderCookieTables("");
                }
              } else {
                _cnzCookiesRequested = false;
                _cnzRenderCookieTables("");
              }
            }
          };
          xhr.open(
            "GET",
            "[API_PATH]/cookies?website_id=[WEBSITE_KEY]&_=" + Date.now(),
            true,
          );
          xhr.send();
        }

        if (
          current_settings.cookiesList &&
          Object.keys(current_settings.cookiesList).length > 0
        ) {
          _cnzRenderCookieTables("");
          _cnzCookiesLoaded = true;
        } else if (current_settings.show_cookie_on_banner === 1) {
          var _cnzModal = _QE(".conzent-modal");
          if (_cnzModal) {
            var _cnzObs = new MutationObserver(function (mutations) {
              mutations.forEach(function (m) {
                if (m.type === "attributes" && m.attributeName === "class") {
                  if (_cnzModal.classList.contains("cnz-modal-open")) {
                    _cnzFetchCookies();
                  }
                }
              });
            });
            _cnzObs.observe(_cnzModal, { attributes: true });
          }
        }

        if (current_settings.show_cookie_on_banner !== 1) {
          if (_QE(".cnz-category-table .conzent-accordion-arrow")) {
            _QEA(".cnz-category-table .conzent-accordion-arrow").forEach(
              (ele) => {
                ele.remove();
              },
            );
          }

          if (_QEA(".cnz-category-table .conzent-cookie-table")) {
            _QEA(".cnz-category-table .conzent-cookie-table").forEach((ele) => {
              ele.remove();
            });
          }
        }

        // -- Policy content injection --
        // Every copy on the page, and the policy before the tables: a
        // generated policy can carry its own .cnz-cookie-table, which has
        // to exist before the tables are filled.
        _QEA(".cnz-cookie-policy").forEach(function (el) {
          el.innerHTML = current_settings.cookie_policy_html || "";
        });

        // -- Cookie table embeds --
        // Filling only the first .cnz-cookie-table left the page's own one
        // empty whenever the injected policy carried one too, and the cookie
        // rows were only ever fetched when the preference centre opened, so
        // a policy page showed category headings with nothing under them.
        // Every empty table is filled, and the rows are fetched at once.
        var _cnzTables = _QEA(".cnz-cookie-table");
        if (_cnzTables.length) {
          _cnzTables.forEach(function (el) {
            var cur = el.innerHTML.trim();
            if (cur === "" || cur === "&nbsp;") {
              el.innerHTML = audit_html;
            }
            cnzTableMode(el);
          });
          if (_cnzCookiesLoaded) {
            _cnzRenderCookieTables(".cnz-cookie-table ");
          } else {
            _cnzFetchCookies(true);
          }
        }
        if (_QE(".cnz-audit-privacy-policy")) {
          _QE(".cnz-audit-privacy-policy").innerHTML =
            current_settings.privacy_policy_html || "";
        }

        //_QE("#Conzent").style.opacity =0;

        //fadeInEffect();

        _QEA(".btn-cookieAccept").forEach((ele) => {
          ele.addEventListener("click", function () {
            hideCookieBanner(true, current_settings.expires);

            if (_QE(".conzent-modal")) {
              if (
                _QE(".conzent-modal").classList.contains("cnz-modal-open") ===
                true
              ) {
                _QE(".conzent-modal").classList.remove("cnz-modal-open");
              }
            } else {
              if (current_settings.preference_type == "push_down") {
                if (
                  _QE(
                    ".conzent-preference-center-wrapper .conzent-preference-center",
                  )
                ) {
                  var elm_box = _QE(
                    ".conzent-preference-center-wrapper .conzent-preference-center",
                  );

                  elm_box.style.display = "none";
                }

                if (_QE("#Conzent"))
                  _QE("#Conzent").classList.remove("expand-box");
              }
            }

            conzentCloseBox();

            let prefs = [];

            if (_QE('input[name="gdprPrefItem"]')) {
              _QEA('input[name="gdprPrefItem"]').forEach((field) => {
                field.checked = true;
              });

              _QEA('input[name="gdprPrefItem"]:checked').forEach((field) => {
                if (!prefs.includes(field.value)) {
                  prefs.push(field.value);
                }

                if (
                  !current_settings.allowed_categories.includes(field.value)
                ) {
                  current_settings.allowed_categories.push(field.value);
                }
              });
            } else {
              current_settings.cookieTypes.forEach((field) => {
                if (!prefs.includes(field.value)) {
                  prefs.push(field.value);
                }

                if (
                  !current_settings.allowed_categories.includes(field.value)
                ) {
                  current_settings.allowed_categories.push(field.value);
                }
              });
            }

            cnzUsMark(prefs);

            Conzent_Cookie.set(
              "conzentConsentPrefs",
              encodeURIComponent(JSON.stringify(prefs)),
              CNZ_config.settings.expires,
              1,
            );

            /*createCookie("conzentConsentPrefs", encodeURIComponent(JSON.stringify(prefs)), {

								expires: daysToUTC(CNZ_config.settings.expires),

								path: "/",

								domain: CNZ_config.user_site.domain,

								SameSite: "Strict",

								//secure : ""

								});*/

            cnzSaveConsent(
              cnzUsGpc() ? "reject" : "all",
              CNZ_config.settings.default_laws,
            );

            //Conzent_Cookie.clearallCookies();

            consentFun.onConsentAccept.call(this);

            if (current_settings.reload_on == 1) {
              window.location.reload();
            }
          });
        });

        if (_QE("#cookieOptSavePreferences")) {
          _QE("#cookieOptSavePreferences").addEventListener(
            "click",
            function () {
              hideCookieBanner(true, current_settings.expires);

              if (
                _QE(".conzent-modal") &&
                _QE(".conzent-modal").classList.contains("cnz-modal-open") ===
                  true
              ) {
                _QE(".conzent-modal").classList.remove("cnz-modal-open");
              }

              conzentCloseBox();

              let prefs = [];

              const cnzBoxTicked =
                cnzUsGpc() ||
                (!!_QE("#donotsell_checkbox") &&
                  _QE("#donotsell_checkbox").checked == true);

              if (!cnzBoxTicked) CNZ_config._usOptOut = false;

              if (cnzBoxTicked ? cnzUsBox() : cnzUsCounts()) {
                // Ticked: opted out, whoever sees the box. Not ticked: a US
                // visitor may be tracked until they object.
                prefs = cnzUsChoice(cnzBoxTicked, current_settings.cookieTypes);
                current_settings.allowed_categories = cnzWithoutUsWord(prefs);
                CNZ_config._usOptOut = cnzBoxTicked;
                if (cnzBoxTicked) CNZ_config._autoGranted = false;
              } else if (cnzBoxTicked) {
                current_settings.cookieTypes.forEach((field) => {
                  if (!prefs.includes(field.value)) {
                    prefs.push(field.value);
                  }

                  if (
                    !current_settings.allowed_categories.includes(field.value)
                  ) {
                    current_settings.allowed_categories.push(field.value);
                  }
                });
              }

              Conzent_Cookie.set(
                "conzentConsentPrefs",
                encodeURIComponent(JSON.stringify(prefs)),
                CNZ_config.settings.expires,
                1,
              );

              /*createCookie("conzentConsentPrefs", encodeURIComponent(JSON.stringify(prefs)), {

								expires: daysToUTC(CNZ_config.settings.expires),

								path: "/",

								domain: CNZ_config.user_site.domain,

								SameSite: "Strict",

								//secure : ""

								});*/

              cnzSaveConsent("custom", CNZ_config.settings.default_laws);

              consentFun.onConsentSaved.call(this);

              Conzent_Cookie.blockMissedCookie();

              if (current_settings.reload_on == 1) {
                window.location.reload();
              }
            },
          );
        }

        // With categories on the first layer, a second save button lives on the
        // banner itself — bind every instance, not just the first in the DOM.
        _QEA("#cookieSavePreferences").forEach((cnzSaveBtn) => {
          cnzSaveBtn.addEventListener("click", function () {
            if (_QE(".conzent-modal")) {
              hideCookieBanner(true, current_settings.expires);

              if (
                _QE(".conzent-modal").classList.contains("cnz-modal-open") ===
                true
              ) {
                _QE(".conzent-modal").classList.remove("cnz-modal-open");
              }

              conzentCloseBox();
            } else {
              if (current_settings.preference_type == "push_down") {
                if (
                  _QE(
                    ".conzent-preference-center-wrapper .conzent-preference-center",
                  )
                ) {
                  var elm_box = _QE(
                    ".conzent-preference-center-wrapper .conzent-preference-center",
                  );

                  elm_box.style.display = "none";
                }

                if (_QE("#Conzent"))
                  _QE("#Conzent").classList.remove("expand-box");
              } else {
                hideCookieBanner(true, current_settings.expires);

                conzentCloseBox();
              }
            }

            let prefs = [];

            // The boxes ticked now are the whole choice. Adding them to the
            // earlier list left a category the visitor had just switched off
            // granted for the rest of the page: its tracking cookies were
            // still stored, and none of them were removed.
            current_settings.allowed_categories = ["necessary"];

            if (_QE('input[name="gdprPrefItem"]')) {
              _QEA('input[name="gdprPrefItem"]:checked').forEach((field) => {
                if (!prefs.includes(field.value)) {
                  prefs.push(field.value);
                }

                if (
                  !current_settings.allowed_categories.includes(field.value)
                ) {
                  current_settings.allowed_categories.push(field.value);
                }
              });
            } else {
              current_settings.cookieTypes.forEach((field) => {
                if (!prefs.includes(field.value)) {
                  prefs.push(field.value);
                }

                if (
                  !current_settings.allowed_categories.includes(field.value)
                ) {
                  current_settings.allowed_categories.push(field.value);
                }
              });
            }

            cnzUsMark(prefs);

            Conzent_Cookie.set(
              "conzentConsentPrefs",
              encodeURIComponent(JSON.stringify(prefs)),
              CNZ_config.settings.expires,
              1,
            );

            /*createCookie("conzentConsentPrefs", encodeURIComponent(JSON.stringify(prefs)), {

								expires: daysToUTC(CNZ_config.settings.expires),

								path: "/",

								domain: CNZ_config.user_site.domain,

								SameSite: "Strict",

								//secure : ""

								});*/

            cnzSaveConsent(
              cnzUsGpc() ? "reject" : "custom",
              CNZ_config.settings.default_laws,
            );

            //Conzent_Cookie.clearallCookies();

            consentFun.onConsentSaved.call(this);

            if (current_settings.reload_on == 1) {
              window.location.reload();
            }
          });
        });

        if (_QE("#donotselllink")) {
          _QE("#donotselllink").addEventListener("click", function (event) {
            cnzShowUsChoice();

            if (_QE("#Conzent")) _QE("#Conzent").classList.add("cnz-hide");

            if (_QE(".conzent-modal"))
              _QE(".conzent-modal").classList.add("cnz-modal-open");
          });
        }

        // CCPA opt-out center: Cancel button closes modal and shows revisit icon
        if (_QE("#cookieOptCancel")) {
          _QE("#cookieOptCancel").addEventListener("click", function (event) {
            event.preventDefault();
            if (_QE(".conzent-modal"))
              _QE(".conzent-modal").classList.remove("cnz-modal-open");
            conzentCloseBox();
          });
        }

        if (_QE(".cnz_banner_cookie_list")) {
          _QEA(".cnz_banner_cookie_list .sliding-switch").forEach((ele) => {
            ele.addEventListener("click", function (event) {
              var selEle = this.getAttribute("id");

              if (_QE("#gdpr" + selEle)) {
                _QE("#gdpr" + selEle).checked = this.checked;
              }
            });
          });
        }

        if (_QE(".cnz-category-table .conzent-accordion-item")) {
          _QEA(
            ".cnz-category-table .conzent-accordion-item .sliding-switch",
          ).forEach((ele) => {
            ele.addEventListener("click", function (event) {
              var selEle = this.getAttribute("id").replace("gdpr", "");

              if (_QE("#" + selEle)) {
                _QE("#" + selEle).checked = this.checked;
              }
            });
          });
        }

        if (_QE("#cookieSettings")) {
          _QE("#cookieSettings").addEventListener("click", function (event) {
            if (current_settings.preference_type == "push_down") {
              if (_QE("#Conzent")) _QE("#Conzent").classList.add("expand-box");

              if (
                _QE(
                  ".conzent-preference-center-wrapper .conzent-preference-center",
                )
              ) {
                var elm_box = _QE(
                  ".conzent-preference-center-wrapper .conzent-preference-center",
                );

                if (elm_box.style.display == "block") {
                  elm_box.style.display = "none";
                } else {
                  elm_box.style.display = "block";
                }
              }
            } else {
              if (_QE("#Conzent")) _QE("#Conzent").classList.add("cnz-hide");

              if (_QE(".conzent-modal"))
                _QE(".conzent-modal").classList.add("cnz-modal-open");
            }

            if (event === "open") {
              const classbtns = _QEA(
                'input[name="gdprPrefItem"]:not(:disabled)',
              );

              classbtns.forEach(function (btn) {
                if (btn.getAttribute("data-compulsory") == "off") {
                  //btn.checked = false;
                }
              });

              //_QE('input[name="gdprPrefItem"]:not(:disabled)').getAttribute("data-compulsory", "off").checked = false;
            } else {
              const classbtns = _QEA(
                'input[name="gdprPrefItem"]:not(:disabled)',
              );

              classbtns.forEach(function (btn) {
                if (btn.getAttribute("data-compulsory") == "off") {
                  //btn.checked = current_settings.allCheckboxesChecked;
                }
              });

              //_QE('input[name="gdprPrefItem"]:not(:disabled)').getAttribute("data-compulsory", "off").checked = current_settings.allCheckboxesChecked;
            }
          });
        }

        if (_QE("#closeIcon")) {
          _QE("#closeIcon").addEventListener("click", function (event) {
            if (current_settings.preference_type == "push_down") {
              if (_QE("#Conzent")) _QE("#Conzent").classList.add("expand-box");

              if (
                _QE(
                  ".conzent-preference-center-wrapper .conzent-preference-center",
                )
              ) {
                _QE(
                  ".conzent-preference-center-wrapper .conzent-preference-center",
                ).style.display = "none";
              }
            }

            conzentCloseBox();
          });
        }

        if (_QE("#revisitBtn")) {
          _QE("#revisitBtn").addEventListener("click", function (event) {
            var b_action = !cookieExists("conzentConsent");

            [UPDATE_TCF];

            conzentOpenBox();
          });
        }

        // Handle ".conzent-revisit" links in policy pages (manage preferences)
        // Uses event delegation since these links may be injected after init
        document.addEventListener("click", function (event) {
          var target = event.target.closest(".conzent-revisit");
          if (target) {
            event.preventDefault();
            revisitCnzConsent();
          }
        });

        if (_QE("#preCloseBtn")) {
          if (current_settings.close_button_status !== 1) {
            _QE("#preCloseBtn").style.display = "none";
          } else {
            _QE("#preCloseBtn").addEventListener("click", function (event) {
              conzentOpenBox();

              if (_QE(".conzent-modal"))
                _QE(".conzent-modal").classList.remove("cnz-modal-open");
            });
          }
        }

        if (_QE(".conzent-accordion-btn")) {
          _QEA(".conzent-accordion-btn").forEach(cnzBindAccordionButton);
        }

        if (_QE("#cookieReject")) {
          _QEA(".btn-cookieReject").forEach((ele) => {
            ele.addEventListener("click", function (event) {
              if (_QE(".conzent-modal")) {
                if (
                  _QE(".conzent-modal").classList.contains("cnz-modal-open") ===
                  true
                ) {
                  _QE(".conzent-modal").classList.remove("cnz-modal-open");
                }
              }

              if (
                _QE(
                  ".conzent-preference-center-wrapper .conzent-preference-center",
                )
              ) {
                _QE(
                  ".conzent-preference-center-wrapper .conzent-preference-center",
                ).style.display = "none";
              }

              hideCookieBanner(false, current_settings.expires);

              conzentCloseBox();

              if (_QE('input[name="gdprPrefItem"]')) {
                _QEA('input[name="gdprPrefItem"]:checked').forEach((field) => {
                  if (field.value != "necessary") {
                    field.checked = false;
                  }
                });
              }

              current_settings.allowed_categories = ["necessary"];

              let prefs_new = cnzUsMark(["necessary"]);

              Conzent_Cookie.set(
                "conzentConsentPrefs",
                encodeURIComponent(JSON.stringify(prefs_new)),
                CNZ_config.settings.expires,
                1,
              );

              //current_settings.allowed_categories.push('necessary');

              // Delete prefs cookie from brower on reject

              //Conzent_Cookie.erase("conzentConsentPrefs");

              /*createCookie("conzentConsentPrefs", "", {

								expires: daysToUTC(-365),

								path: "/"

							});*/

              cnzSaveConsent("reject", CNZ_config.settings.default_laws);

              // Always set GCM so security_storage is granted even on reject
              setup_gcm();
              setup_meta_consent();
              setup_msconsent("update");
              setup_clarity_consent("update");
              setup_amazon_consent();

              consentFun.onConsentReject.call(this);

              if (current_settings.reload_on == 1) {
                window.location.reload(true);
              }
            });
          });
        }

        if (preferences) {
          preferences.forEach((field) => {
            if (field != "necessary") {
              if (!current_settings.allowed_categories.includes(field)) {
                current_settings.allowed_categories.push(field);
              }

              // Every copy: a returning visitor whose saved choices only
              // reached the first switch saw the other one sitting at off.
              // `field` comes out of the preferences cookie; escaped so a
              // damaged value cannot throw inside querySelectorAll and take
              // the consent-mode setup below down with it.
              var safeField =
                window.CSS && typeof CSS.escape === "function"
                  ? CSS.escape(String(field))
                  : String(field).replace(/["\\\]]/g, "");
              _QEA(
                'input[name="gdprPrefItem"][value="' + safeField + '"]',
              ).forEach(function (box) {
                box.checked = true;
              });

              if (_QE("input#PrefItem" + field)) {
                _QE("input#PrefItem" + field).checked = true;
              }
            }
          });

          setup_gcm();
          setup_meta_consent();
          setup_msconsent("update");
          setup_clarity_consent("update");
          setup_amazon_consent();
        }

        cnzShowUsChoice();

        Conzent_Blocker.runScripts();

        if (_QE(".cnz-inner-text")) {
          _QE(".cnz-inner-text").addEventListener("click", function (event) {
            if (current_settings.preference_type == "push_down") {
              if (_QE("#Conzent"))
                _QE("#Conzent").classList.remove("expand-box");

              if (
                _QE(
                  ".conzent-preference-center-wrapper .conzent-preference-center",
                )
              ) {
                _QE(
                  ".conzent-preference-center-wrapper .conzent-preference-center",
                ).style.display = "none";
              }
            }

            conzentOpenBox();
          });
        }

        // Opt-out frameworks (block_none): don't auto-show the banner on load.
        // Only show the revisit icon so users can open the opt-out center.
        // If the user explicitly clicks the revisit icon (event="open"), let them in.
        if (
          CNZ_config._fw &&
          CNZ_config._fw.bs === "block_none" &&
          event !== "open"
        ) {
          _cnzDebug(
            "hide",
            "ConzentFN: block_none framework — hiding banner, showing revisit icon for opt-out access",
          );
          if (_QE("#Conzent")) {
            _QE("#Conzent").classList.add("cnz-hide");
          }
          if (_QE(".cnz-btn-revisit-wrapper")) {
            _QE(".cnz-btn-revisit-wrapper").classList.remove(
              "cnz-revisit-hide",
            );
          }
          injectScripts();
        } else if (conzentConsentExists == true || event == "open") {
          if (conzentConsentExists == true) {
            _cnzDebug(
              "hide",
              "ConzentFN: conzentConsent cookie exists — hiding banner (user already consented)",
            );
            if (_QE("#Conzent")) {
              _QE("#Conzent").classList.add("cnz-hide");
            }

            if (_QE(".cnz-btn-revisit-wrapper")) {
              _QE(".cnz-btn-revisit-wrapper").classList.remove(
                "cnz-revisit-hide",
              );
            }
          } else {
            _cnzDebug(
              "show",
              "ConzentFN: event='open' and no consent cookie — opening banner",
            );
            conzentOpenBox();
          }
        }

        // If already consent is accepted, inject preferences
        else {
          if (preferences) {
            _cnzDebug(
              "hide",
              "ConzentFN: conzentConsentPrefs cookie exists (but no conzentConsent) — hiding banner, injecting scripts",
              preferences,
            );
            preferences.forEach((field) => {
              if (field != "necessary") {
                if (!current_settings.allowed_categories.includes(field)) {
                  current_settings.allowed_categories.push(field);
                }
              }
            });
          }

          if (preferences) {
            if (_QE("#Conzent")) {
              _QE("#Conzent").classList.add("cnz-hide");
            }

            if (_QE(".cnz-btn-revisit-wrapper")) {
              _QE(".cnz-btn-revisit-wrapper").classList.remove(
                "cnz-revisit-hide",
              );
            }
          }

          //setup_gcm();

          injectScripts({ noChoiceYet: !preferences });

          //conzentCloseBox();

          if (!preferences) {
            _cnzDebug(
              "show",
              "ConzentFN: First visit — no consent, no preferences — banner is visible",
            );
          }
        }

        cnzPageViewLog("banner_view");
        _QEA("a[href='javascript:void(0);']").forEach((ele) => {
          ele.removeAttribute("target");
          ele.addEventListener("click", function (ev) {
            ev.preventDefault();
          });
        });
      };
      setTimeout(function () {
        window.cnzWhenBody(cnzRenderAfterLoad);
      }, current_settings.delay);

      const cnzAuditTable = function () {
        var new_setting = CNZ_config.settings;
        var new_lang = _getLang();
        if (_QE(".cnz-cookie-table")) {
          if (
            _QE(".cnz-cookie-table").innerHTML.trim() === "" ||
            _QE(".cnz-cookie-table").innerHTML.trim() === "&nbsp;"
          ) {
            if (_QE(".cnz-category-table")) {
              _QE(".cnz-cookie-table").innerHTML = _QE(
                ".cnz-category-table",
              ).innerHTML;

              // Only the buttons inside the table just filled: binding every
              // accordion button on the page gave the banner's own buttons a
              // second handler, and two toggles are no toggle at all.
              _QE(".cnz-cookie-table")
                .querySelectorAll(".conzent-accordion-btn")
                .forEach((ele) => {
                  ele.addEventListener("click", function (event) {
                    var selCat = this.getAttribute("data-cookie-category");

                    if (selCat) {
                      // The accordion this button is inside — see the same
                      // fix on the primary handler above.
                      var cookieTable = this.closest(".conzent-accordion");

                      if (cookieTable)
                        cookieTable.classList.toggle("cnz-active");
                    } else {
                      var selCat = this.getAttribute("data-tab");

                      if (selCat) {
                        var cookieTable = _QE("#" + selCat);

                        if (cookieTable)
                          cookieTable.classList.toggle("cnz-active");
                      }
                    }
                  });
                });
              cnzTableMode(_QE(".cnz-cookie-table"));
            }
            setTimeout(function () {
              cnzAuditTable();
            }, 1000);
          }
        }
      };
      const targetNode = document.documentElement;
      const observer_new = new MutationObserver(function (
        mutationsList,
        observer,
      ) {
        for (const mutation of mutationsList) {
          if (mutation.type === "childList") {
            cnzAuditTable();
          }
        }
      });
      const config_new = {
        attributes: true,
        childList: true,
        subtree: true,
        characterData: true,
      };
      observer_new.observe(targetNode, config_new);
      cnzAuditTable();

      // -- Policy content injection (deferred) --
      if (
        _QE(".cnz-cookie-policy") &&
        _QE(".cnz-cookie-policy").innerHTML === ""
      ) {
        _QE(".cnz-cookie-policy").innerHTML =
          CNZ_config.settings.cookie_policy_html || "";
      }
      if (
        _QE(".cnz-audit-privacy-policy") &&
        _QE(".cnz-audit-privacy-policy").innerHTML === ""
      ) {
        _QE(".cnz-audit-privacy-policy").innerHTML =
          CNZ_config.settings.privacy_policy_html || "";
      }
    };

    const Conzent = {
      init: () => {
        ConzentFN("");

        //Conzent_Blocker.runScripts();
      },

      /**

					 * Reopens the cookie notice banner

					 */

      reinit: () => {
        ConzentFN("open");
      },

      /**

					 * Returns true if consent is given else false

					 */

      isAccepted: () => {
        let consent = accessCookie("conzentConsent");

        return consent ? JSON.parse(consent) : false;
      },

      /**

					 * Returns the value of the conzentConsentPrefs cookie

					 */

      getPreferences: () => {
        let preferences = accessCookie("conzentConsentPrefs");

        return preferences ? cnzWithoutUsWord(JSON.parse(preferences)) : null;
      },

      /**

					 * Check if a particular preference is accepted

					 * @param {string} cookieName

					 */

      isPreferenceAccepted: (cookieTypeValue) => {
        let consent = accessCookie("conzentConsent");

        let preferences = accessCookie("conzentConsentPrefs");

        preferences = preferences ? JSON.parse(preferences) : null;

        if (!consent) {
          return false;
        }

        if (
          preferences === false ||
          preferences.indexOf(cookieTypeValue) === -1
        ) {
          return false;
        }

        return true;
      },
    };

    /* ── Public JS API: window.Conzent ─────────────────────────────────
       The supported integration surface (docs/js-api.md). The lowercase
       window.conzent namespace stays private. The explicit frozen
       assignment permanently shadows the implicit named-element global
       that <div id="Conzent"> would otherwise create. Legacy conzentck_*
       events keep firing; new events use the conzent: prefix. */
    var _cnzApiCbs = new WeakMap();

    function _cnzEventName(name) {
      var n = String(name || "");
      if (n.indexOf(":") !== -1 || n.indexOf("conzentck_") === 0) return n;
      return "conzent:" + n;
    }

    var _cnzPublicApi = {
      version: window._cnzVersion || "",
      reinit: function () {
        return Conzent.reinit();
      },
      isAccepted: function () {
        return Conzent.isAccepted();
      },
      getPreferences: function () {
        return Conzent.getPreferences();
      },
      isPreferenceAccepted: function (slug) {
        return Conzent.isPreferenceAccepted(slug);
      },
      // Whether the server has this browser's latest consent record:
      // "pending", "stored", "not_stored", or null (no record known here).
      getStorageStatus: function () {
        return cnzQueue.storageStatus();
      },
      getConsent: function () {
        var c = getCnzConsent();
        // `advertisement` is the historical name for the marketing slug;
        // it stays for deployed integrations, `marketing` is the
        // documented key going forward.
        c.marketing = c.advertisement;
        return c;
      },
      on: function (name, cb) {
        if (typeof cb !== "function") return;
        var ev = _cnzEventName(name);
        var map = _cnzApiCbs.get(cb) || {};
        if (map[ev]) return;
        var wrapped = function (e) {
          cb(e.detail, e);
        };
        map[ev] = wrapped;
        _cnzApiCbs.set(cb, map);
        document.addEventListener(ev, wrapped);
      },
      off: function (name, cb) {
        var map = _cnzApiCbs.get(cb);
        if (!map) return;
        var ev = _cnzEventName(name);
        if (map[ev]) {
          document.removeEventListener(ev, map[ev]);
          delete map[ev];
        }
      },
    };

    try {
      Object.freeze(_cnzPublicApi);
    } catch (e) {}
    window.Conzent = _cnzPublicApi;

    const changeRootVariables = () => {
      _QE(":root").style["--ConzentLight"] =
        CNZ_config.settings.themeSettings.lightColor;

      _QE(":root").style["--ConzentDark"] =
        CNZ_config.settings.themeSettings.darkColor;
    };

    // IMPORTANT: If you are not showing cookie preferences selection menu,

    // then you can remove the below function

    // opts.noChoiceYet: a first visit, before the visitor has chosen. The
    // denied default is already in place, so no Consent Mode update is sent:
    // an update with nothing chosen read in Tag Assistant as consent changing
    // without the visitor doing anything.
    const injectScripts = (opts) => {
      // Example: Google Analytics

      if (Conzent.isPreferenceAccepted("analytics") === true) {
        // console.log("Analytics Scripts Running....");
      }

      // Example: Google Adwords cookie, DoubleClick, Remarketing pixels, Social Media cookies

      if (Conzent.isPreferenceAccepted("marketing") === true) {
        // console.log("Marketing Scripts Running....");
      }

      // Example: Remember password, language, etc

      if (Conzent.isPreferenceAccepted("preferences") === true) {
        //console.log("Preferences Scripts Running....");
      }

      if (Conzent.isPreferenceAccepted("unclassified") === true) {
        //console.log("Unclassified Scripts Running....");
      }

      if (!(opts && opts.noChoiceYet)) {
        setup_gcm();
      }
      setup_meta_consent();
      setup_msconsent("update");
      setup_clarity_consent("update");
      setup_amazon_consent();

      Conzent_Blocker.runScripts();
    };

    const settingsIcon =
      '<?xml version="1.0" ?><svg height="16px" version="1.1" viewBox="0 0 20 20" width="16px" xmlns="http://www.w3.org/2000/svg" xmlns:sketch="" xmlns:xlink="http://www.w3.org/1999/xlink"><title/><desc/><defs/><g fill="none" fill-rule="evenodd" id="Page-1" stroke="none" stroke-width="1"><g fill="#bfb9b9" id="Core" transform="translate(-464.000000, -380.000000)"><g id="settings" transform="translate(464.000000, 380.000000)"><path d="M17.4,11 C17.4,10.7 17.5,10.4 17.5,10 C17.5,9.6 17.5,9.3 17.4,9 L19.5,7.3 C19.7,7.1 19.7,6.9 19.6,6.7 L17.6,3.2 C17.5,3.1 17.3,3 17,3.1 L14.5,4.1 C14,3.7 13.4,3.4 12.8,3.1 L12.4,0.5 C12.5,0.2 12.2,0 12,0 L8,0 C7.8,0 7.5,0.2 7.5,0.4 L7.1,3.1 C6.5,3.3 6,3.7 5.4,4.1 L3,3.1 C2.7,3 2.5,3.1 2.3,3.3 L0.3,6.8 C0.2,6.9 0.3,7.2 0.5,7.4 L2.6,9 C2.6,9.3 2.5,9.6 2.5,10 C2.5,10.4 2.5,10.7 2.6,11 L0.5,12.7 C0.3,12.9 0.3,13.1 0.4,13.3 L2.4,16.8 C2.5,16.9 2.7,17 3,16.9 L5.5,15.9 C6,16.3 6.6,16.6 7.2,16.9 L7.6,19.5 C7.6,19.7 7.8,19.9 8.1,19.9 L12.1,19.9 C12.3,19.9 12.6,19.7 12.6,19.5 L13,16.9 C13.6,16.6 14.2,16.3 14.7,15.9 L17.2,16.9 C17.4,17 17.7,16.9 17.8,16.7 L19.8,13.2 C19.9,13 19.9,12.7 19.7,12.6 L17.4,11 L17.4,11 Z M10,13.5 C8.1,13.5 6.5,11.9 6.5,10 C6.5,8.1 8.1,6.5 10,6.5 C11.9,6.5 13.5,8.1 13.5,10 C13.5,11.9 11.9,13.5 10,13.5 L10,13.5 Z" id="Shape"/></g></g></g></svg>';

    //const defaultCookieIcon = "<img id='cookieIcon' src='"+CNZ_config.settings.default_logo+"' width='40'>";

    const closeIcon =
      '<?xml version="1.0" ?><svg viewBox="0 0 96 96" xmlns="http://www.w3.org/2000/svg"><title/><g fill="#bfb9b9"><path d="M48,0A48,48,0,1,0,96,48,48.0512,48.0512,0,0,0,48,0Zm0,84A36,36,0,1,1,84,48,36.0393,36.0393,0,0,1,48,84Z"/><path d="M64.2422,31.7578a5.9979,5.9979,0,0,0-8.4844,0L48,39.5156l-7.7578-7.7578a5.9994,5.9994,0,0,0-8.4844,8.4844L39.5156,48l-7.7578,7.7578a5.9994,5.9994,0,1,0,8.4844,8.4844L48,56.4844l7.7578,7.7578a5.9994,5.9994,0,0,0,8.4844-8.4844L56.4844,48l7.7578-7.7578A5.9979,5.9979,0,0,0,64.2422,31.7578Z"/></g></svg>';

    const Conzent_Blocker = {
      blockingStatus: true,

      scriptsLoaded: false,

      set: function (args) {
        if (typeof JSON.parse !== "function") {
          showConsoleLog(
            "ConzentCookieConsent requires JSON.parse but your browser doesn't support it",
          );

          return;
        }

        this.cookies = JSON.parse(JSON.stringify(args.cookies));
      },

      retriveCookies: function () {
        const allscript = _QEA("script");

        let consentExists = 1;

        if (Conzent_Cookie.read("conzentConsent") == "true") {
          consentExists = 2;
        }

        allscript.forEach(function (script_tag) {
          if (script_tag.getAttribute("type") == "") {
            script_tag.setAttribute("type", "text/javascript");
          }

          if (script_tag.getAttribute("src") !== "") {
            //script_tag.setAttribute('data-blocked',"yes");

            //script_tag.setAttribute('type',"text/plain");

            //

            if (!script_tag.hasOwnProperty("data-consent")) {
              //console.log(script_tag.getAttribute('data-consent'));

              if (script_tag.getAttribute("data-consent") == "") {
                script_tag.setAttribute("data-consent", "unclassified");
              }
            }

            if (script_tag.getAttribute("src") != null) {
              for (
                var ij = 0;
                ij < CNZ_config.settings.allowed_scripts.length;
                ij++
              ) {
                var newsrc = script_tag.getAttribute("src");

                if (
                  newsrc.indexOf(CNZ_config.settings.allowed_scripts[ij]) !== -1
                ) {
                  script_tag.setAttribute("data-consent", "necessary");

                  script_tag.setAttribute("data-blocked", "no");

                  script_tag.setAttribute("type", "text/javascript");
                } else {
                  /*if(script_tag.getAttribute('data-consent') == 'necessary'){

														script_tag.setAttribute('data-blocked',"no");

														script_tag.setAttribute('type',"text/javascript");

													}

													*/
                  //script_tag.setAttribute('data-consent','necessary');
                  //script_tag.setAttribute('data-blocked',"no");
                  //script_tag.setAttribute('type',"text/javascript");
                  /*if(consentExists == 1){

													if(script_tag.getAttribute('data-consent') == 'necessary'){

														script_tag.setAttribute('data-blocked',"no");

														script_tag.setAttribute('type',"text/javascript");

													}else{

													script_tag.setAttribute('data-blocked',"yes");

													script_tag.setAttribute('type',"text/plain");	

													}

													

												}*/
                }
              }
            }

            if (consentExists == 1) {
              if (
                script_tag.getAttribute("type") == "text/javascript" ||
                script_tag.getAttribute("type") == "application/javascript"
              ) {
                if (
                  script_tag.hasOwnProperty("data-consent") &&
                  script_tag.getAttribute("data-consent") == "necessary"
                ) {
                  script_tag.setAttribute("data-blocked", "no");

                  script_tag.setAttribute("type", "text/javascript");
                } else {
                  if (script_tag.getAttribute("data-blocked") == "yes") {
                    script_tag.setAttribute("data-blocked", "no");

                    script_tag.setAttribute("type", "text/javascript");
                  } else {
                    //script_tag.setAttribute('data-blocked',"yes");
                    //script_tag.setAttribute('type',"text/plain");
                  }
                }
              } else {
                if (script_tag.getAttribute("type") == "") {
                }
              }
            } else {
              script_tag.setAttribute("data-blocked", "no");

              //script_tag.setAttribute('type',"text/javascript");
            }
            CNZ_config.settings.beaconsList.forEach(function (script_src) {
              if (
                script_src.url.indexOf(script_tag.getAttribute("src")) !== -1
              ) {
                if (script_src.category == "unclassified") {
                  if (CNZ_config.settings.blockUnspecifiedBeacons == true) {
                    script_tag.setAttribute(
                      "data-consent",
                      script_src.category,
                    );

                    //script_tag.setAttribute('data-blocked','yes');

                    //script_tag.setAttribute('type',"text/plain");
                  } else {
                    script_tag.setAttribute(
                      "data-consent",
                      script_src.category,
                    );
                  }
                } else {
                  if (script_src.category == "necessary") {
                    script_tag.setAttribute("data-blocked", "no");

                    script_tag.setAttribute("type", "text/javascript");
                  }

                  script_tag.setAttribute("data-consent", script_src.category);
                }
              }
            });
          }
        });

        Conzent_Blocker.removeCookieByCategory();
      },

      removeCookieByCategory: function () {
        // If consent is not accepted
        let cookiePrefsValue_new = accessCookie("conzentConsentPrefs");
        var preferences_new = cookiePrefsValue_new
          ? JSON.parse(cookiePrefsValue_new)
          : null;
        if (preferences_new) {
          preferences_new.forEach((field) => {
            if (field != "necessary") {
              if (!CNZ_config.settings.allowed_categories.includes(field)) {
                CNZ_config.settings.allowed_categories.push(field);
              }
            }
          });
        }
        CNZ_config.settings.cookieTypes.forEach((field) => {
          if (
            CNZ_config.settings.allowed_categories.indexOf(field.value) !== -1
          ) {
            if (field.value != "necessary") {
              var clear_cookie = false;

              if (
                CNZ_config.settings.default_laws == "ccpa" ||
                1 == navigator.doNotTrack
              ) {
                if (
                  (CNZ_config.settings.allow_gpc == 1 &&
                    CNZ_config.gpcStatus == 1) ||
                  1 == navigator.doNotTrack
                ) {
                  clear_cookie = true;
                }
              }

              if (clear_cookie == true) {
                if (
                  CNZ_config.settings.cookiesList.hasOwnProperty(field.value)
                ) {
                  for (
                    var jk = 0;
                    jk < CNZ_config.settings.cookiesList[field.value].length;
                    jk++
                  ) {
                    var gk =
                      CNZ_config.settings.cookiesList[field.value][jk].name;

                    if (window.cnzIsOwnCookie(gk)) continue;

                    var ck_domain =
                      CNZ_config.settings.cookiesList[field.value][jk].domain;
                    if (ck_domain != "") {
                      Conzent_Cookie.erase(gk, ck_domain);
                    } else {
                      Conzent_Cookie.erase(gk, "");
                    }
                  }
                }

                Conzent_Cookie.blockMissedCookie();
              }
            }
          } else {
            if (CNZ_config.settings.cookiesList.hasOwnProperty(field.value)) {
              for (
                var jk = 0;
                jk < CNZ_config.settings.cookiesList[field.value].length;
                jk++
              ) {
                var gk = CNZ_config.settings.cookiesList[field.value][jk].name;

                if (window.cnzIsOwnCookie(gk)) continue;

                var ck_domain =
                  CNZ_config.settings.cookiesList[field.value][jk].domain;

                if (CNZ_config.settings.allowed_cookies.indexOf(gk) !== -1) {
                } else {
                  if (field.value == "unclassified") {
                    if (CNZ_config.settings.blockUnspecifiedCookies == true) {
                      if (ck_domain != "") {
                        Conzent_Cookie.erase(gk, ck_domain);
                      } else {
                        Conzent_Cookie.erase(gk, "");
                      }
                    }
                  } else {
                    if (ck_domain != "") {
                      Conzent_Cookie.erase(gk, ck_domain);
                    } else {
                      Conzent_Cookie.erase(gk, "");
                    }
                  }
                }
              }

              if (field.value == "unclassified") {
                if (CNZ_config.settings.blockUnspecifiedCookies == true) {
                  Conzent_Cookie.blockMissedCookie();
                }
              }
            }
          }
        });

        // No blanket wipe here. This ran on every page load for anyone who had
        // not accepted and erased every cookie but Conzent's own, which is how
        // a rejected visitor's shop basket emptied itself on the next page.
        // Cookies the site files under a rejected
        // category are still removed above; everything else the visitor
        // already has is left alone, and window.cnzIsProtectedCookie keeps
        // even the category removal away from baskets, logins and sessions.
      },

      // The categories this visitor has refused: switched off both in the
      // choice saved in the consent cookie and in the choice held for this
      // page. Nothing before a visitor has chosen, and nothing in a region
      // where every category is granted without asking.
      refusedCategories: function () {
        if (CNZ_config._autoGranted) return [];

        var saved = null;
        try {
          var raw = accessCookie("conzentConsentPrefs");
          saved = raw ? JSON.parse(raw) : null;
        } catch (e) {
          saved = null;
        }
        if (!Array.isArray(saved)) {
          // The browser's signal refuses without a stored choice.
          if (!CNZ_config._usOptOut) return [];
          saved = [];
        }

        var settings = CNZ_config.settings;
        var allowed = settings.allowed_categories || [];
        var refused = [];
        (settings.cookieTypes || []).forEach(function (type) {
          var category = type && type.value;
          if (!category || category === "necessary") return;
          if (
            category === "unclassified" &&
            settings.blockUnspecifiedCookies != true &&
            !CNZ_config._usOptOut
          ) {
            return;
          }
          if (allowed.indexOf(category) === -1 && saved.indexOf(category) === -1) {
            refused.push(category);
          }
        });

        return refused;
      },

      // Removes the cookies of every refused category that are on the page
      // now. A cookie's category comes from the tracking cookie names the
      // bundle knows, the same list the interceptors block by, so a cookie
      // is removed exactly when a new write of it would be held; the site's
      // cookie list, when loaded, places everything else. A cookie neither
      // of them places is left alone, as are Conzent's own;
      // Conzent_Cookie.erase() still refuses baskets, logins and sessions.
      // The cookie list is not in the bundle and is fetched only when a
      // visitor opens the preference centre or refuses something, so before
      // this, removal walked an empty list and deleted nothing.
      removeRefusedCookies: function () {
        var refused = Conzent_Blocker.refusedCategories();
        if (!refused.length) return;

        var declared = {};
        var list = CNZ_config.settings.cookiesList || {};
        Object.keys(list).forEach(function (category) {
          (list[category] || []).forEach(function (cookie) {
            if (cookie && cookie.name && !declared.hasOwnProperty(cookie.name)) {
              declared[cookie.name] = {
                category: category,
                domain: cookie.domain || "",
              };
            }
          });
        });

        var patterns = [];
        (window._cnzTrackerCookiePatterns || []).forEach(function (pattern) {
          try {
            patterns.push({ re: new RegExp(pattern.p), category: pattern.c });
          } catch (e) {}
        });

        document.cookie.split(";").forEach(function (pair) {
          var name = pair.split("=")[0].trim();
          if (!name || window.cnzIsOwnCookie(name)) return;

          var category = null;
          for (var i = 0; i < patterns.length; i++) {
            if (patterns[i].re.test(name)) {
              category = patterns[i].category;
              break;
            }
          }
          var domain = "";
          if (declared.hasOwnProperty(name)) {
            if (category === null) category = declared[name].category;
            domain = declared[name].domain;
          }

          if (category && refused.indexOf(category) !== -1) {
            Conzent_Cookie.erase(name, domain);
          }
        });
      },

      // Runs when a visitor rejects or saves a choice. Removes what the bundle
      // can place at once, then fetches the site's cookie list and removes
      // again. A session flag carries the second step over a reload or a
      // click away that cuts the request off; the next page finishes it.
      withdrawRefusedCookies: function () {
        try {
          if (!Conzent_Blocker.refusedCategories().length) return;
          try {
            sessionStorage.setItem("cnzRemoveRefused", "1");
          } catch (e) {}
          Conzent_Blocker.removeRefusedCookies();
          Conzent_Blocker.finishRefusedCookies();
        } catch (e) {}
      },

      finishRefusedCookies: function () {
        var done = function () {
          try {
            sessionStorage.removeItem("cnzRemoveRefused");
          } catch (e) {}
          Conzent_Blocker.removeRefusedCookies();
        };

        var list = CNZ_config.settings.cookiesList;
        if (list && Object.keys(list).length > 0) {
          done();
          return;
        }

        // Three tries per session at most, so an unreachable API does not
        // cost a request on every page.
        try {
          var tries = parseInt(sessionStorage.getItem("cnzRemoveRefused"), 10) || 1;
          if (tries > 3) {
            sessionStorage.removeItem("cnzRemoveRefused");
            return;
          }
          sessionStorage.setItem("cnzRemoveRefused", String(tries + 1));
        } catch (e) {}

        try {
          var xhr = new XMLHttpRequest();
          xhr.onreadystatechange = function () {
            // Status 0 is a request the page cut off: leave the flag for the
            // next page.
            if (xhr.readyState !== 4 || xhr.status === 0) return;
            if (xhr.status === 200) {
              try {
                var resp = JSON.parse(xhr.responseText);
                var current = CNZ_config.settings.cookiesList;
                if (
                  resp &&
                  resp.cookies &&
                  !(current && Object.keys(current).length > 0)
                ) {
                  CNZ_config.settings.cookiesList = resp.cookies;
                }
              } catch (e) {}
            }
            done();
          };
          xhr.open(
            "GET",
            "[API_PATH]/cookies?website_id=[WEBSITE_KEY]&_=" + Date.now(),
            true,
          );
          xhr.send();
        } catch (e) {}
      },

      runScripts: function () {
        var srcReplaceableElms = [
          "iframe",
          "IFRAME",
          "EMBED",
          "embed",
          "OBJECT",
          "object",
          "IMG",
          "img",
        ];

        var genericFuncs = {
          renderByElement: function (callback) {
            // Replay cookie writes held before consent, for the categories the
            // visitor has granted. Runs whether or not the loader held any
            // element: consented pages with nothing held used to lose them.
            if (typeof window._cnzReplayBlockedCookies === "function") {
              window._cnzReplayBlockedCookies(
                CNZ_config.settings.allowed_categories || [],
              );
            }
            // Consent-safe markup iframes join the held list first, so the
            // loop below releases or keeps them like every other held iframe.
            try {
              cnzHoldMarkupIframes();
            } catch (e) {
              showConsoleError(e);
            }
            // Restore early-blocked elements (iframes/scripts blocked before consent)
            if (window._cnzBlockedEls && window._cnzBlockedEls.length > 0) {
              // The runtime's own observer takes over from here, category by
              // category. This used to also set _cnzConsentGiven, on every
              // page including a first visit with no consent, which switched
              // off the cookie interceptor and cnz._observer for the rest of
              // the page: a tracker iframe added later loaded and _fbp was
              // stored before the visitor had chosen anything.
              if (window._cnzEarlyObserver) {
                window._cnzEarlyObserver.disconnect();
              }
              // A held script whose category is not granted yet stays on the
              // list, so the consent a visitor gives later on this page
              // releases it. Emptying the list here left it held until the
              // next page view. Iframes are unchanged.
              var _cnzStillHeld = [];
              var _cnzRestoreOne = function (el) {
                var tag = el.tagName.toLowerCase();
                var cat = el.getAttribute("data-consent") || "marketing";
                // Only restore if this category was accepted
                if (
                  CNZ_config.settings.allowed_categories.indexOf(cat) !== -1
                ) {
                  var origSrc = el.getAttribute("data-cnz-src");
                  if (origSrc) {
                    if (tag === "iframe") {
                      cnzReleaseIframe(el);
                    } else if (tag === "script") {
                      // Re-create script element to trigger execution
                      // MUST use _CreateElementBackup to bypass the blocking override
                      var newScript = cnzNonce(
                        cnz._CreateElementBackup.call(document, "script"),
                      );
                      // It comes back as the tag the page wrote: the type
                      // first, because a module re-created as a classic
                      // script throws on its first import, and modules
                      // loaded as classic scripts share one global scope and
                      // collide on their top-level names. Then everything
                      // else on the tag (crossorigin, integrity, data-*).
                      var restoredType = window.cnzOriginalType(el);
                      if (restoredType) newScript.type = restoredType;
                      window.cnzCopyScriptAttrs(el, newScript);
                      newScript.setAttribute("src", origSrc);
                      newScript.setAttribute("data-blocked", "no");
                      newScript.setAttribute("data-cnz-restored", "true");
                      if (el.parentNode) {
                        el.parentNode.insertBefore(newScript, el);
                        el.parentNode.removeChild(el);
                      } else {
                        // Element was blocked before being appended to DOM
                        document.head.appendChild(newScript);
                      }
                    }
                  }
                } else if (tag === "script") {
                  _cnzStillHeld.push(el);
                } else if (tag === "iframe" && el.parentNode) {
                  // Held as well, so a grant later on this page restores it
                  // (it used to wait for the next page view).
                  _cnzStillHeld.push(el);
                  // Category not accepted -- create placeholder for blocked iframe
                  if (
                    el.previousElementSibling &&
                    el.previousElementSibling.classList.contains(
                      "cnz-iframe-placeholder",
                    )
                  ) {
                    return; // Placeholder already exists
                  }
                  el.style.display = "";
                  el.style.visibility = "hidden";
                  el.style.position = "absolute";
                  var rect = el.getBoundingClientRect();
                  var pw =
                    rect.width > 0
                      ? rect.width + "px"
                      : el.getAttribute("data-cnz-width") || "100%";
                  var ph =
                    rect.height > 0
                      ? rect.height + "px"
                      : el.getAttribute("data-cnz-height") || "315";
                  var pcs = window.getComputedStyle
                    ? window.getComputedStyle(el)
                    : null;
                  var pExtra = "";
                  if (pcs) {
                    if (pcs.borderRadius && pcs.borderRadius !== "0px")
                      pExtra += "border-radius:" + pcs.borderRadius + ";";
                    if (pcs.marginTop && pcs.marginTop !== "0px")
                      pExtra += "margin-top:" + pcs.marginTop + ";";
                    if (pcs.marginBottom && pcs.marginBottom !== "0px")
                      pExtra += "margin-bottom:" + pcs.marginBottom + ";";
                    if (
                      pcs.width &&
                      pcs.width !== "0px" &&
                      pcs.width !== "auto"
                    )
                      pw = pcs.width;
                    if (
                      pcs.height &&
                      pcs.height !== "0px" &&
                      pcs.height !== "auto"
                    )
                      ph = pcs.height;
                  }
                  el.style.display = "none";
                  el.style.visibility = "";
                  el.style.position = "";
                  var pxRe = /px|%|vw|vh|em|rem/;
                  pw = pxRe.test(pw) ? pw : pw + "px";
                  ph = pxRe.test(ph) ? ph : ph + "px";
                  var pSrc = el.getAttribute("data-cnz-src") || "";
                  // No YouTube thumbnail: a request to YouTube before consent.
                  var pBg = "background-color:rgba(30,30,30,0.85);";
                  var phDiv = document.createElement("div");
                  phDiv.className = "cnz-iframe-placeholder";
                  phDiv.setAttribute("data-cnz-for", pSrc);
                  phDiv.style.cssText =
                    "width:" +
                    pw +
                    ";height:" +
                    ph +
                    ";display:flex;align-items:center;justify-content:center;position:relative;box-sizing:border-box;overflow:hidden;" +
                    pBg +
                    pExtra;
                  phDiv.innerHTML =
                    '<div class="cnz-inner-text" style="text-align:center;padding:16px;color:#fff;cursor:pointer;">' +
                    (CNZ_config.placeholderText ||
                      "Please accept cookies to access this content") +
                    "</div>";
                  phDiv.addEventListener("click", function () {
                    if (_QE(".conzent-modal")) {
                      _QE(".conzent-modal").classList.add("cnz-modal-open");
                    }
                    if (_QE(".conzent-overlay")) {
                      _QE(".conzent-overlay").classList.remove("cnz-hide");
                    }
                  });
                  el.parentNode.insertBefore(phDiv, el);
                }
              };
              window._cnzBlockedEls.forEach(function (el) {
                try {
                  _cnzRestoreOne(el);
                } catch (e) {
                  // Left held, placeholder and all, and reported: one element
                  // that cannot be put back must not cost the others theirs,
                  // nor disappear from the list a later grant restores from.
                  if (_cnzStillHeld.indexOf(el) === -1) _cnzStillHeld.push(el);
                  showConsoleError(e);
                }
              });
              window._cnzBlockedEls = _cnzStillHeld;
            }

            scriptFuncs.renderScripts();

            htmlElmFuncs.renderSrcElement();

            callback();

            Conzent_Blocker.scriptsLoaded = true;
          },

          reviewConsent: function () {},
        };

        var scriptFuncs = {
          scriptsDone: function () {
            var DOMContentLoadedEvent = document.createEvent("Event");

            DOMContentLoadedEvent.initEvent("DOMContentLoaded", true, true);

            window.document.dispatchEvent(DOMContentLoadedEvent);
          },

          seq: function (arr, callback, index2) {
            if (typeof index2 === "undefined") {
              index2 = 0;
            }

            arr[index2](function () {
              index2++;

              if (index2 === arr.length) {
                callback();
              } else {
                scriptFuncs.seq(arr, callback, index2);
              }
            });
          },

          insertScript: function ($script, callback) {
            // What the page asked this tag to be, before we neutralised it,
            // and what it must be to run now. "module" is the one that used
            // to be lost, and losing it does not degrade the script, it
            // breaks it outright on the first import or export.
            var origType = window.cnzOriginalType($script);
            var runnableType = origType || "text/javascript";

            var scriptType = $script.getAttribute("data-consent");

            var elementPosition = $script.parentNode.nodeName;

            var isBlock = $script.getAttribute("data-blocked");

            var s_script = cnzNonce(document.createElement("script"));

            if (
              $script.getAttribute("type") == "text/javascript" ||
              $script.getAttribute("type") == "application/javascript"
            ) {
              for (
                var ij = 0;
                ij < CNZ_config.settings.allowed_scripts.length;
                ij++
              ) {
                if (
                  $script.src.indexOf(
                    CNZ_config.settings.allowed_scripts[ij],
                  ) === -1
                ) {
                  /*s_script.type                = 'text/plain';

										s_script.setAttribute('data-blocked','yes' );*/

                  s_script.addEventListener(
                    "beforescriptexecute",
                    function e(r) {
                      (r.preventDefault(),
                        s_script.removeEventListener("beforescriptexecute", e));
                    },
                  );
                } else {
                  s_script.type = runnableType;

                  s_script.setAttribute("data-blocked", "no");

                  s_script.setAttribute("data-consent", "necessary");
                }
              }
            } else {
              s_script.type = $script.getAttribute("type");

              s_script.setAttribute("data-blocked", isBlock);

              if (isBlock) {
                s_script.addEventListener("beforescriptexecute", function e(r) {
                  (r.preventDefault(),
                    s_script.removeEventListener("beforescriptexecute", e));
                });
              }
            }

            if ($script.async) {
              s_script.async = $script.async;
            }

            if ($script.defer) {
              s_script.defer = $script.defer;
            }

            if ($script.src) {
              s_script.onload = callback;

              s_script.onerror = callback;

              s_script.src = $script.src;
            } else {
              s_script.textContent = $script.innerText;
            }

            // Carry over everything the page put on the tag. This used to be
            // an allowlist of six of our own data attributes, so crossorigin,
            // integrity, nomodule, referrerpolicy and every vendor data-*
            // that a widget reads for its configuration were dropped on the
            // floor each time a script came back from being blocked.
            window.cnzCopyScriptAttrs($script, s_script);

            if (Conzent_Blocker.blockingStatus === true) {
              if (
                CNZ_config.settings.allowed_categories.indexOf(scriptType) !==
                -1
              ) {
                s_script.setAttribute("data-cnz-consent", "accepted");

                // Consent covers this category, so the tag has to run, and it
                // has to run as what it was.
                s_script.type = runnableType;

                s_script.setAttribute("data-blocked", "no");
              }
            } else {
              if (scriptType == "necessary") {
                s_script.setAttribute("data-blocked", "no");
              }

              s_script.type = runnableType;
            }

            if ($script.type != s_script.type) {
              if (elementPosition === "head" || elementPosition === "HEAD") {
                document.head.appendChild(s_script);

                if (!$script.src) {
                  callback();
                }

                $script.parentNode.removeChild($script);
              } else {
                document.body.appendChild(s_script);

                if (!$script.src) {
                  callback();
                }

                $script.parentNode.removeChild($script);
              }
            }
          },

          renderScripts: function () {
            var $scripts = _QEA('script[data-blocked="yes"]');

            if ($scripts.length > 0) {
              var runList = [];

              var typeAttr = "";

              Array.prototype.forEach.call(
                $scripts,

                function ($script) {
                  typeAttr = $script.getAttribute("type");

                  var elmType = $script.tagName;

                  runList.push(function (callback) {
                    scriptFuncs.insertScript($script, callback);
                  });
                },
              );

              scriptFuncs.seq(runList, scriptFuncs.scriptsDone);
            }
          },
        };

        const htmlElmFuncs = {
          renderSrcElement: function () {
            //var blockingElms = _QEA( '[data-cnz-class="cnz-blocker-script"]' );

            const alliframe = _QEA("iframe");

            alliframe.forEach(function (script_tag) {
              if (script_tag.getAttribute("data-consent") !== "necessary") {
                //script_tag.setAttribute('data-blocked',"yes");

                script_tag.setAttribute(
                  "data-cnz-placeholder",
                  CNZ_config.placeholderText,
                );

                // The page's own category is kept; marketing only fills in
                // for an iframe that names none. Overwriting it moved an embed
                // the page had filed under another category to marketing.
                if (!script_tag.getAttribute("data-consent")) {
                  script_tag.setAttribute("data-consent", "marketing");
                }

                // Only a real address is saved. A held iframe's src is
                // about:blank, and copying that over the address the loader
                // saved left nothing to put back when consent came.
                var _cnzCurrentSrc = script_tag.getAttribute("src");
                if (
                  _cnzCurrentSrc &&
                  _cnzCurrentSrc !== "about:blank"
                ) {
                  script_tag.setAttribute("data-cnz-src", _cnzCurrentSrc);
                }
              }
            });

            var blockingElms = _QEA('[data-blocked="yes"]');

            var length = blockingElms.length;

            for (var i = 0; i < length; i++) {
              var currentElm = blockingElms[i];

              var elmType = currentElm.tagName;

              if (srcReplaceableElms.indexOf(elmType) !== -1) {
                var elmCategory = currentElm.getAttribute("data-consent");

                if (Conzent_Blocker.blockingStatus === true) {
                  if (
                    CNZ_config.settings.allowed_categories.indexOf(
                      elmCategory,
                    ) !== -1
                  ) {
                    currentElm.setAttribute("data-blocked", "no");

                    this.replaceSrc(currentElm);
                  } else {
                    this.addPlaceholder(currentElm);

                    //currentElm.setAttribute('data-blocked',"yes");
                  }
                } else {
                  this.replaceSrc(currentElm);
                }
              }
            }
          },

          addPlaceholder: function (htmlElm) {
            if (
              htmlElm.previousElementSibling == null ||
              (htmlElm.previousElementSibling != null &&
                htmlElm.previousElementSibling.classList.contains(
                  "cnz-iframe-placeholder",
                ) === false)
            ) {
              var htmlElemType = htmlElm.getAttribute("data-cnz-placeholder");

              var htmlElemWidth = htmlElm.getAttribute("width");

              var htmlElemHeight = htmlElm.getAttribute("height");

              if (htmlElemWidth == null) {
                htmlElemWidth = htmlElm.offsetWidth;
              }

              if (htmlElemHeight == null) {
                htmlElemHeight = htmlElm.offsetHeight;
              }

              var pixelPattern = /px/;

              htmlElemWidth = pixelPattern.test(htmlElemWidth)
                ? htmlElemWidth
                : htmlElemWidth + "px";

              htmlElemHeight = pixelPattern.test(htmlElemHeight)
                ? htmlElemHeight
                : htmlElemHeight + "px";

              var addPlaceholder = "";

              var show_placeholder = "";

              if (htmlElm.hasAttribute("src")) {
                if (
                  htmlElm.getAttribute("src") == "about:blank" ||
                  htmlElm.getAttribute("src") == "" ||
                  htmlElemWidth == "0px" ||
                  htmlElemHeight == "0px"
                ) {
                  show_placeholder = " cnz-hide ";
                }

                // The same consent overlay for a YouTube embed as for any
                // other: its thumbnail as background was a request to
                // YouTube before the visitor had consented.
                addPlaceholder =
                  '<div style="width:' +
                  htmlElemWidth +
                  "; height:" +
                  htmlElemHeight +
                  ';" class="cnz-iframe-placeholder ' +
                  show_placeholder +
                  '"><div class="cnz-inner-text">' +
                  htmlElemType +
                  "</div></div>";

                if (htmlElm.getAttribute("src") != "null") {
                  //htmlElm.setAttribute( 'data-cnz-src',htmlElm.getAttribute('src') );
                }
              } else {
                show_placeholder = " cnz-hide ";

                if (htmlElemWidth == "0px" || htmlElemHeight == "0px") {
                  show_placeholder = " cnz-hide ";
                }

                addPlaceholder =
                  '<div style="width:' +
                  htmlElemWidth +
                  "; height:" +
                  htmlElemHeight +
                  ';" class="cnz-iframe-placeholder ' +
                  show_placeholder +
                  '"><div class="cnz-inner-text">' +
                  htmlElemType +
                  "</div></div>";
              }

              if (htmlElm.tagName !== "IMG") {
                //if(show_placeholder == true){

                htmlElm.insertAdjacentHTML("beforebegin", addPlaceholder);

                //}
              }

              //if(show_placeholder == true){

              htmlElm.removeAttribute("src");

              //}

              htmlElm.style.display = "none";
            }
          },

          replaceSrc: function (htmlElm) {
            if (!htmlElm.hasAttribute("src")) {
              var htmlElemSrc = htmlElm.getAttribute("data-cnz-src");

              if (htmlElemSrc != null) {
                htmlElm.setAttribute("src", htmlElemSrc);

                if (
                  htmlElm.previousElementSibling &&
                  htmlElm.previousElementSibling.classList.contains(
                    "cnz-iframe-placeholder",
                  ) === true
                ) {
                  htmlElm.previousElementSibling.remove();
                }

                htmlElm.style.display = "block";
              }
            }
          },
        };

        //genericFuncs.reviewConsent();

        genericFuncs.renderByElement(Conzent_Blocker.removeCookieByCategory);
      },
    };

    function conzentOpenBox() {
      //let cookieNoticeOpen='<div id="Conzent" class="display-left reopenbox">'+cookieIcon()+'</div>';

      cnzShowUsChoice();

      setTimeout(function () {
        if (_QE("#Conzent")) {
          _QE("#Conzent").style.opacity = 0;
        }

        if (_QE(".cnz-btn-revisit-wrapper")) {
          _QE(".cnz-btn-revisit-wrapper").classList.add("cnz-revisit-hide");
        }

        fadeInEffect();
      }, 300);
    }

    function conzentCloseBox() {
      setTimeout(function () {
        if (_QE("#Conzent")) {
          _QE("#Conzent").style.opacity = 1;
        }

        if (_QE(".cnz-btn-revisit-wrapper")) {
          _QE(".cnz-btn-revisit-wrapper").classList.remove("cnz-revisit-hide");
        }

        fadeOutEffect();
      }, 300);
    }

    function fadeInEffect() {
      var fadeTarget = _QE("#Conzent");
      if (!fadeTarget) return;

      fadeTarget.classList.remove("cnz-hide");

      var opacity_val = 0;

      var fadeEffect = setInterval(function () {
        if (opacity_val > 0.9) {
          fadeTarget.style.opacity = 1;

          clearInterval(fadeEffect);
        } else {
          opacity_val += 0.1;

          fadeTarget.style.opacity = opacity_val;
        }
      }, 10);
    }

    function fadeOutEffect() {
      var fadeTarget = _QE("#Conzent");
      if (!fadeTarget) return;

      var fadeEffect = setInterval(function () {
        if (!fadeTarget.style.opacity) {
          fadeTarget.style.opacity = 1;
        }

        if (fadeTarget.style.opacity > 0) {
          fadeTarget.style.opacity -= 0.1;
        } else {
          clearInterval(fadeEffect);

          fadeTarget.classList.add("cnz-hide");

          //fadeTarget.remove();
        }
      }, 10);
    }

    function checkAllowedCookie(field) {
      return CNZ_config.settings.allowed_categories.includes(field)
        ? "granted"
        : "denied";
    }

    function _checkCookieCategory(field) {
      var preferences_val = accessCookie("conzentConsentPrefs"),
        preferences_item = preferences_val ? JSON.parse(preferences_val) : null;

      if (preferences_item) {
        return preferences_item.includes(field) ? "yes" : "";
      }

      return "";
    }
    function setup_msconsent(default_mode) {
      if (CNZ_config.settings.ms_consent == 1) {
        window.uetq = window.uetq || [];
        window.uetq.push("consent", default_mode, {
          ad_storage: checkAllowedCookie("marketing"),
        });
      }
    }
    function setup_clarity_consent(default_mode) {
      if (CNZ_config.settings.clarity_consent == 1) {
        if (typeof window.clarity === "function") {
          if (default_mode == "default") {
            window.clarity("consentv2", {
              ad_Storage: "denied",
              analytics_Storage: "denied",
            });
          } else {
            var marketing = checkAllowedCookie("marketing");
            var analytics = checkAllowedCookie("analytics");
            window.clarity("consentv2", {
              ad_Storage: marketing,
              analytics_Storage: analytics,
            });
          }
        }
      }
    }
    // Load the Amazon Consent Signal (ACS) library once.
    // The library defaults all consent to DENIED on load.
    // https://advertising.amazon.co.uk/help/GKJQ7E8SE9BRG73Q
    var _amznConsentLibLoaded = false;
    var _amznConsentPending = null;
    function _loadAmznConsentLib(onReady) {
      if (typeof window.amznConsent === "function") {
        if (onReady) onReady();
        return;
      }
      if (_amznConsentLibLoaded) {
        // Already loading — queue the callback
        if (onReady) _amznConsentPending = onReady;
        return;
      }
      _amznConsentLibLoaded = true;
      if (onReady) _amznConsentPending = onReady;
      var s = cnzNonce(document.createElement("script"));
      s.src = "https://c.amazon-adsystem.com/aat/amzn-consent.js";
      s.async = true;
      s.onload = function () {
        if (_amznConsentPending) {
          _amznConsentPending();
          _amznConsentPending = null;
        }
      };
      (document.head || document.documentElement).appendChild(s);
    }

    function _callAmznConsent(granted, country) {
      if (typeof window.amznConsent !== "function") return;
      var builder = window
        .amznConsent()
        .setEnableAdStorage(granted)
        .setEnableUserData(granted);
      if (country && country !== "ALL" && country.length === 2) {
        builder.setCountryCode(country);
      }
      builder.build();
    }

    function setup_amazon_consent() {
      if (CNZ_config.settings.amazon_consent == 1) {
        var marketing = checkAllowedCookie("marketing");
        var granted = marketing === "granted";
        var country = (CNZ_config.currentTarget || "").toUpperCase();

        // Amazon Consent Signal (ACS)
        _loadAmznConsentLib(function () {
          _callAmznConsent(granted, country);
        });

        // Amazon Publisher Services (APS) — legacy fallback
        if (typeof window.apstag !== "undefined") {
          window.apstag.setConsent({
            gdpr: {
              enabled: true,
              consent: granted ? "1" : "0",
            },
          });
        }

        // Amazon Ads Tag — legacy global
        window.amzn_assoc_ad_consent = granted ? "granted" : "denied";
      }
    }
    // ── Google Consent Mode ─────────────────────────────────────────
    // Split into init (safe on every load) and update (only after user
    // interaction or when restoring saved consent).

    // Resolve the dataLayer(s) consent signals must reach.
    //
    // A site may rename its GTM dataLayer (GTM's &l= parameter, exposed as the
    // gtm_data_layer setting). When it does, every consent command has to go to
    // that array or Google never sees it. We also keep writing to the default
    // `dataLayer`, which the loader does too (public/c/consent.js), because
    // other code on the page — a legacy install, a second Google tag, a theme
    // helper — may read the default array. Pushing to an array nobody reads is
    // harmless; missing the one that is read is not.
    function _cnzDataLayers() {
      var name =
        (CNZ_config.settings && CNZ_config.settings.gtm_dl) || "dataLayer";
      window[name] = window[name] || [];
      var layers = [window[name]];
      if (name !== "dataLayer") {
        window.dataLayer = window.dataLayer || [];
        layers.push(window.dataLayer);
      }
      return layers;
    }

    function _conzent_gtag() {
      var layers = _cnzDataLayers();
      for (var i = 0; i < layers.length; i++) {
        layers[i].push(arguments);
      }
    }

    function _cnzPushEvent(obj) {
      var layers = _cnzDataLayers();
      for (var i = 0; i < layers.length; i++) {
        layers[i].push(obj);
      }
    }

    // Have consent defaults already been registered by someone else?
    //
    // Google stores the resolved consent state on google_tag_data.ics. If a GTM
    // CMP template set region-specific defaults (e.g. EEA=denied, US=granted)
    // we must not overwrite them. If nothing is there, nobody set defaults and
    // we should — a GTM container without a CMP template would otherwise run
    // with no Consent Mode signals at all.
    function gcmDefaultsAlreadySet() {
      try {
        // A default already queued on the dataLayer counts, even before a
        // Google tag has processed it. The loader (public/c/consent.js) always
        // queues one; on a GTM site google_tag_data does not exist yet at this
        // point, so checking only that sent a second, identical default.
        var dl = window.dataLayer;
        if (dl && typeof dl.length === "number") {
          for (var i = 0; i < dl.length; i++) {
            var entry = dl[i];
            if (entry && entry[0] === "consent" && entry[1] === "default") {
              return true;
            }
          }
        }

        var ics = window.google_tag_data && window.google_tag_data.ics;
        if (!ics || !ics.entries) return false;
        for (var k in ics.entries) {
          if (
            Object.prototype.hasOwnProperty.call(ics.entries, k) &&
            ics.entries[k] &&
            typeof ics.entries[k].default !== "undefined"
          ) {
            return true;
          }
        }
        return false;
      } catch (e) {
        return false;
      }
    }

    // ── GCM-INIT-START ─────────────────────────────────────────────────────
    // developer_id and conzent_loaded announce the integration once per page.
    // setup_gcm_init runs on load and again after every choice, and repeating
    // them showed up in Tag Assistant as duplicate set commands and events.
    var gcmIntegrationAnnounced = false;
    // The last Consent Mode update this page sent (see setup_gcm_update).
    var gcmLastUpdate = null;

    function setup_gcm_init() {
      // GCM advanced signals — both only take effect while ad_storage is
      // denied: url_passthrough carries ad-click info (gclid & co) through
      // internal URLs, ads_data_redaction further strips ads data from
      // cookieless pings. Opt-in per site, idempotent to re-push.
      if (CNZ_config.settings.url_passthrough == 1) {
        _conzent_gtag("set", "url_passthrough", true);
      }
      if (CNZ_config.settings.ads_data_redaction == 1) {
        _conzent_gtag("set", "ads_data_redaction", true);
      }

      // The GCM *integration* extras stay opt-in — they only make sense for a
      // site that wants Conzent driving its Google tags.
      if (CNZ_config.settings.google_consent == 1 && !gcmIntegrationAnnounced) {
        gcmIntegrationAnnounced = true;
        _conzent_gtag("set", "developer_id.dOTMxNW", true);

        // Notify GTM that the Conzent CMP is loaded and ready
        _cnzPushEvent({ event: "conzent_loaded" });
      }

      // The consent signal itself is deliberately NOT gated — see the note in
      // setup_gcm_update. public/c/consent.js pushes a denied-by-default from
      // the loader before it can know any of this site's settings, so one is
      // already on the dataLayer regardless of what google_consent says.
      //
      // Set consent defaults unless something already did. A default that
      // arrives after a Google tag has initialised is discarded by Google, so
      // pushing a redundant one costs nothing — but skipping a needed one
      // leaves the site with no signals at all.
      if (!gcmDefaultsAlreadySet()) {
        _conzent_gtag("consent", "default", {
          ad_storage: "denied",
          ad_user_data: "denied",
          ad_personalization: "denied",
          analytics_storage: "denied",
          functionality_storage: "denied",
          personalization_storage: "denied",
          security_storage: "granted",
          wait_for_update: 500,
        });
      }
    }

    function setup_gcm_update() {
      // Deliberately NOT gated on google_consent.
      //
      // public/c/consent.js pushes `consent default: everything denied` on its
      // first line, before it has fetched anything and therefore before it can
      // know whether this site enabled Google Consent Mode. That default lands
      // on every install.
      //
      // This function used to return early when google_consent != 1. The result
      // on a site with the toggle off but a Google tag on the page: the denied
      // default was broadcast, the visitor accepted everything, and no update
      // ever followed — so Analytics and Ads stayed blocked permanently, with
      // no way for the visitor to unblock them.
      //
      // If we broadcast a denial we are obliged to broadcast the retraction.
      // On a site with no Google tag this is a harmless array push; on a site
      // with one it is the difference between working and silently broken.

      // See https://support.google.com/tagmanager/answer/10718549?hl=en
      // Map cookie categories to GCM consent parameters
      var st_ncl = checkAllowedCookie("functional"),
        ct_adv = checkAllowedCookie("marketing"),
        ct_ana = checkAllowedCookie("analytics"),
        st_prf = checkAllowedCookie("preferences");

      var consent_options = {
        ad_storage: ct_adv,
        ad_user_data: ct_adv,
        ad_personalization: ct_adv,
        analytics_storage: ct_ana,
        functionality_storage: st_ncl,
        personalization_storage: st_prf,
        security_storage: "granted",
      };

      // One choice reaches this function from more than one place (the click
      // handler and the script run after it), so the same update went out two
      // or three times in a row and Tag Assistant listed every copy. An update
      // identical to the last one this page sent changes nothing at Google and
      // is skipped, events included; any real change still goes out at once.
      var signature = JSON.stringify(consent_options);
      if (signature === gcmLastUpdate) {
        return;
      }
      gcmLastUpdate = signature;

      _conzent_gtag("consent", "update", consent_options);

      // No `gtag("consent", "consent_update", …)` alias: Google's consent
      // command only knows `default` and `update`, so the alias was an invalid
      // command on every page. GTM triggers listen to the two events below.
      _cnzPushEvent({ event: "conzent_consent_update" });
      _cnzPushEvent({ event: "cookie_consent_update" });
    }
    // ── GCM-INIT-END ───────────────────────────────────────────────────────

    // ── DEBUG-LOAD-ORDER-START ────────────────────────────────────────────
    // Debug mode's load check: did the Consent Mode default and the TCF stub
    // arrive before the first Google tag? Google's CMP Partner Program asks
    // for easily understood messages, and for a late consent to point first
    // to checking whether the tag uses Google tag gateway (GTG), then to our
    // GTG guide. The same two links are used by the diagnostics tool
    // (OCI\Modules\Diagnostics\Service\LateConsentAdvice).
    var CNZ_GTG_CHECK_URL =
      "https://getconzent.com/gtg/#how-to-check-if-your-tag-is-enrolled-in-gtg";
    var CNZ_GTG_LATE_URL =
      "https://getconzent.com/gtg/#what-to-do-if-your-tag-is-in-gtg-and-consent-arrives-late";

    function cnzLoadOrderReport(input) {
      var marks = input.marks || null;
      var dl = input.dataLayer || [];
      var lines = [];
      var late = false;

      var defaultIdx = -1;
      var tagIdx = -1;
      for (var i = 0; i < dl.length; i++) {
        var e = dl[i];
        var cmd = e && typeof e[0] === "string" ? e[0] : "";
        if (defaultIdx < 0 && cmd === "consent" && e[1] === "default") {
          defaultIdx = i;
        }
        if (
          tagIdx < 0 &&
          (cmd === "js" ||
            cmd === "config" ||
            (e && typeof e === "object" && e.event === "gtm.js"))
        ) {
          tagIdx = i;
        }
      }

      var before = (marks && marks.googleBefore) || [];
      var hasTag = tagIdx >= 0 || input.googleTagCount > 0 || before.length > 0;

      if (!hasTag) {
        lines.push(
          "ℹ No Google tag ran on this page, so there is no load order to check.",
        );
        return { late: false, lines: lines };
      }

      if (defaultIdx < 0) {
        late = true;
        lines.push(
          "✗ Google tags ran but no Consent Mode default was set. Google treats consent as granted until a default arrives.",
        );
      } else if (before.length > 0) {
        late = true;
        lines.push(
          "✗ A Google tag is placed before the Conzent script and runs before the consent default: " +
            before[0],
        );
      } else if (tagIdx >= 0 && defaultIdx > tagIdx) {
        late = true;
        lines.push(
          "✗ A Google tag started (dataLayer message #" +
            (tagIdx + 1) +
            ") before the consent default (message #" +
            (defaultIdx + 1) +
            ").",
        );
      } else if (input.wasSetLate) {
        late = true;
        lines.push(
          "✗ Google reports that a tag read consent before the default was set.",
        );
      } else {
        lines.push(
          "✓ The Consent Mode default was set before any Google tag ran" +
            (marks
              ? " (default at " + Math.round(marks.defaultAt) + " ms)."
              : "."),
        );
      }

      if (input.tcfRequired) {
        if (!marks || marks.tcfStubAt < 0) {
          lines.push(
            "✗ The TCF stub (__tcfapi) was not in place when the Conzent loader ran.",
          );
        } else if (before.length > 0) {
          lines.push(
            "✗ The TCF stub (__tcfapi) arrived after a Google tag placed before the Conzent script.",
          );
        } else {
          lines.push(
            "✓ The TCF stub (__tcfapi) was in place before any Google tag ran.",
          );
        }
      }

      if (late) {
        lines.push(
          "→ Step 1: check whether the Google tag that ran first is served through Google tag gateway (GTG): " +
            CNZ_GTG_CHECK_URL,
        );
        lines.push(
          "→ Step 2: if it is, follow: " + CNZ_GTG_LATE_URL,
        );
        lines.push(
          "→ If it is not, move the Conzent script above every Google tag at the top of <head>.",
        );
      }

      return { late: late, lines: lines };
    }
    // ── DEBUG-LOAD-ORDER-END ──────────────────────────────────────────────

    function cnzDebugLoadOrder() {
      try {
        var report = cnzLoadOrderReport({
          marks: window._cnzLoadMarks,
          dataLayer: window.dataLayer || [],
          googleTagCount: (performance.getEntriesByType
            ? performance.getEntriesByType("resource")
            : []
          ).filter(function (r) {
            return /googletagmanager\.com\/(gtag\/js|gtm\.js)/.test(r.name);
          }).length,
          wasSetLate: !!(
            window.google_tag_data &&
            google_tag_data.ics &&
            google_tag_data.ics.wasSetLate
          ),
          tcfRequired: CNZ_config.settings.iab_support == 1,
        });
        console.log(
          "%cConzent debug: Google Consent Mode load order",
          "font-weight:bold;color:" + (report.late ? "#c0392b" : "#27ae60"),
        );
        console.log(report.lines.join("\n"));
      } catch (e) {}
    }

    // Wrapper — used by post-interaction call sites (accept, reject, save prefs)
    function setup_gcm() {
      setup_gcm_init();
      setup_gcm_update();

      if (
        window.location.href.includes("?debug=true") ||
        CNZ_config.debug_mode == 1
      ) {
        if (
          (console.log("Debugging Google Consent Mode:\n"),
          window.google_tag_data &&
            google_tag_data.ics &&
            google_tag_data.ics.entries)
        ) {
          for (o in ((e = ""), (r = google_tag_data.ics.entries), (n = !1), r))
            ((i = r[o]),
              (c = _CK(i.default)),
              (a = _CK(i.update)),
              (e = ""
                .concat(e, "\n\t")
                .concat(o, ":\n\t\tDefault: ")
                .concat(c, "\n\t\tUpdate: ")
                .concat(a, "\n\n")),
              "missing" === c && (n = !0));

          e = n
            ? "".concat(
                e,
                "\n\tWarning: Some categories are missing a default value.\n",
              )
            : google_tag_data.ics.wasSetLate
              ? "".concat(
                  e,
                  "\n\tWarning: A tag read consent before a default was set.\n",
                )
              : "".concat(e, "\n\tConsent mode states were set correctly.");

          showConsoleLog(e);
        }
        if (typeof wp_set_consent === "function") {
          console.log("Debugging WordPress Consent API:\n");
          setTimeout(function () {
            var e_str = "\n";
            e_str +=
              "Functional : " +
              Conzent_Cookie.read("wp_consent_functional") +
              "\n";
            e_str +=
              "Marketing : " +
              Conzent_Cookie.read("wp_consent_marketing") +
              "\n";
            e_str +=
              "Preferences : " +
              Conzent_Cookie.read("wp_consent_preferences") +
              "\n";
            e_str +=
              "Statistics : " +
              Conzent_Cookie.read("wp_consent_statistics") +
              "\n";
            e_str +=
              "Statistics-anonymous : " +
              Conzent_Cookie.read("wp_consent_statistics-anonymous") +
              "\n";
            showConsoleLog(e_str);
          }, 1000);
        }
        if (
          window.Shopify &&
          (window.Shopify.trackingConsent || window.Shopify.customerPrivacy)
        ) {
          console.log("Debugging Shopify Customer Privacy API:\n");
          setTimeout(function () {
            var s_str = "\n";
            var consent_items =
              window.Shopify.customerPrivacy.currentVisitorConsent();
            s_str += "marketing : " + consent_items.marketing + "\n";
            s_str += "analytics : " + consent_items.analytics + "\n";
            s_str += "preferences : " + consent_items.preferences + "\n";
            s_str += "sale_of_data : " + consent_items.sale_of_data + "\n";
            showConsoleLog(s_str);
          }, 1000);
        }
      }
    }

    function setup_meta_consent() {
      if (CNZ_config.settings.meta_consent == 1) {
        if (typeof fbq === "function") {
          var marketing = checkAllowedCookie("marketing");
          fbq("consent", marketing === "granted" ? "grant" : "revoke");
        }
      }
    }

    function setup_gtm_inject() {
      try {
        var i = CNZ_config.settings.gtm_id;
        if (!i || document.getElementById("cnz-gtm-script")) return;
        var l = CNZ_config.settings.gtm_dl || "dataLayer";
        // Google Tag Manager -- matches Google's official snippet exactly
        window[l] = window[l] || [];
        window[l].push({ "gtm.start": new Date().getTime(), event: "gtm.js" });
        // Use the original createElement to bypass Conzent's own script blocker.
        // The monkey-patched createElement intercepts src/type setters on script elements.
        // Using the backed-up original returns a clean, unpatched element.
        var _create = cnz._CreateElementBackup || document.createElement;
        var j = cnzNonce(_create.call(document, "script"));
        var dln = l != "dataLayer" ? "&l=" + l : "";
        j.async = true;
        j.id = "cnz-gtm-script";
        // Set src directly via setAttribute to avoid any property descriptor interception
        j.setAttribute(
          "src",
          "https://www.googletagmanager.com/gtm.js?id=" + i + dln,
        );
        var f = document.getElementsByTagName("script")[0];
        if (f && f.parentNode) {
          f.parentNode.insertBefore(j, f);
        } else {
          (document.head || document.documentElement).appendChild(j);
        }
        showConsoleLog("GTM injected: " + i);
        // Google Tag Manager (noscript) -- injected into body for completeness
        if (document.body) {
          var ns = _create.call(document, "noscript");
          ns.innerHTML =
            '<iframe src="https://www.googletagmanager.com/ns.html?id=' +
            i +
            '" height="0" width="0" style="display:none;visibility:hidden"></iframe>';
          document.body.insertBefore(ns, document.body.firstChild);
        }
      } catch (e) {
        showConsoleError("GTM inject failed: " + e.message);
      }
    }

    function _CK(t) {
      return void 0 === t ? "missing" : t ? "granted" : "denied";
    }

    function conzentRandomKey() {
      let ans = "",
        len = 40,
        arr = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghiklmnopqrstuvwxyz";

      for (let i = len; i > 0; i--) {
        ans += arr[Math.floor(Math.random() * arr.length)];
      }

      return ans;
    }

    function conzentUniqueKey(t) {
      let ans = "",
        len = t,
        arr = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghiklmnopqrstuvwxyz";

      for (let i = len; i > 0; i--) {
        ans += arr[Math.floor(Math.random() * arr.length)];
      }

      return ans;
    }

    function loadJSON(path, success, error) {
      var xhr = new XMLHttpRequest();

      xhr.onreadystatechange = function () {
        if (xhr.readyState === 4) {
          if (xhr.status === 200) {
            success(JSON.parse(xhr.responseText));
          } else {
            //error(xhr);
            showConsoleError(xhr.responseText);
          }
        }
      };

      xhr.open("GET", path, true);

      xhr.send();
    }

    function c_t(e) {
      return (
        (t =
          "function" == typeof Symbol && "symbol" == typeof Symbol.iterator
            ? function (t) {
                return typeof t;
              }
            : function (t) {
                return t &&
                  "function" == typeof Symbol &&
                  t.constructor === Symbol &&
                  t !== Symbol.prototype
                  ? "symbol"
                  : typeof t;
              }),
        t(e)
      );
    }

    var c_e = function (t) {
        return "string" == typeof t;
      },
      c_r = function (t) {
        return t instanceof Blob;
      };

    function c_n(t, n) {
      var o = this.event && this.event.type,
        i = "unload" === o || "beforeunload" === o,
        s =
          "XMLHttpRequest" in this
            ? new XMLHttpRequest()
            : new ActiveXObject("Microsoft.XMLHTTP");

      // t is the URL — this used to pass the c_t typeof helper as the open()
      // target (and call an undefined r() for Blob bodies), so the polyfill
      // posted to a garbage URL in every browser old enough to need it.
      (s.open("POST", t, !i),
        (s.withCredentials = !0),
        s.setRequestHeader("Accept", "*/*"),
        c_e(n)
          ? (s.setRequestHeader("Content-Type", "text/plain;charset=UTF-8"),
            (s.responseType = "text"))
          : c_r(n) && n.type && s.setRequestHeader("Content-Type", n.type));

      try {
        s.send(n);
      } catch (c_t) {
        return !1;
      }

      return !0;
    }
    (function () {
      "navigator" in this || (this.navigator = {});

      "function" != typeof this.navigator.sendBeacon &&
        (this.navigator.sendBeacon = c_n.bind(this));
    }).call(
      "object" === ("undefined" == typeof window ? "undefined" : c_t(window))
        ? window
        : {},
    );

    function _applyGeo(country, inEu, usState) {
      // Looked up for cnzUsLookUp() only: any other country changes nothing.
      if (CNZ_config._usOnly && country !== "us") return;
      CNZ_config.currentTarget = country;
      CNZ_config.in_eu = inEu;
      CNZ_config.us_state = (country === "us" && usState) || "";
      CNZ_config._geoResolved = true;
      _resolveFrameworkRules();
    }

    function _geoCacheGet() {
      try {
        var r = localStorage.getItem("cnz_geo");
        if (!r) return null;
        var j = JSON.parse(r);
        return j && j.c ? j : null;
      } catch (e) {
        return null;
      }
    }

    function _geoCachePut(country, inEu, usState) {
      try {
        localStorage.setItem(
          "cnz_geo",
          JSON.stringify({
            c: country,
            eu: inEu,
            s: usState || "",
            t: Date.now(),
          }),
        );
      } catch (e) {}
    }

    function _geoFetch(background) {
      return new Promise(function (resolve) {
        var xhr = new XMLHttpRequest();
        // A hanging origin must never block Conzent.init() — the boot awaits
        // this promise, so the lookup gets a hard deadline.
        xhr.timeout = 2000;

        xhr.onreadystatechange = function () {
          if (xhr.readyState === 4) {
            if (xhr.status === 200) {
              try {
                var loc_res = JSON.parse(xhr.responseText);

                if (loc_res.hasOwnProperty("country")) {
                  var c = loc_res.country.toLowerCase();
                  _geoCachePut(c, loc_res.in_eu, loc_res.us_state);
                  if (!background) {
                    _applyGeo(c, loc_res.in_eu, loc_res.us_state);
                  }
                }
              } catch (e) {
                showConsoleError(e);
              }
            } else if (!background && xhr.status !== 0) {
              showConsoleError(xhr.responseText);
            }
            resolve();
          }
        };
        xhr.ontimeout = function () {
          resolve();
        };

        xhr.open("GET", "[API_PATH]/geo_ip", true);

        xhr.send();
      });
    }

    function _loadLocation() {
      if (CNZ_config.currentTarget != "all") {
        // Cache-first: a repeat visitor's country is applied instantly from
        // localStorage (24h TTL) and refreshed in the background; the lookup
        // leaves the boot's critical path entirely.
        var cached = _geoCacheGet();
        // An entry from before the state was stored does not answer for a US
        // visitor where the state decides.
        var noState =
          !!cached &&
          CNZ_config.us_opt_out == 1 &&
          cached.c === "us" &&
          cached.s === undefined;
        if (
          cached &&
          !noState &&
          Date.now() - (cached.t || 0) < 86400000
        ) {
          _applyGeo(cached.c, cached.eu, cached.s);
          _geoFetch(true);
          return Promise.resolve();
        }
        return _geoFetch(false).then(function () {
          // Lookup failed with a stale cache on hand: a country from last
          // week beats an unresolved one.
          if (!CNZ_config._geoResolved && cached) {
            _applyGeo(cached.c, cached.eu, cached.s);
          }
        });
      }
      return Promise.resolve();
    }

    // ── US-OPT-OUT-START ──────────────────────────────────────────────────
    // "Has this US visitor opted out?" is answered here and nowhere else. The
    // start-up, the Save button, the cookie removal and every consent signal
    // follow this answer. With us_opt_out off nothing below has any effect.
    //
    // The answer lives in the consent cookie: a choice made on the US banner
    // carries one extra word next to the category names. A choice without the
    // word is from before it existed and counts as an opt-out.
    var CNZ_US_WORD = "us_choice";
    // What stays on for a visitor who opted out. Everything else is off:
    // advertising, measurement, performance and unsorted cookies, and any
    // category the site added itself.
    var CNZ_US_KEPT = ["necessary", "functional", "preferences"];

    // "yes", "no", or "unknown" when no country was looked up.
    function cnzUsVisitor() {
      if (CNZ_config._geoResolved !== true) return "unknown";
      return String(CNZ_config.currentTarget || "").toLowerCase() === "us"
        ? "yes"
        : "no";
    }

    // The visitor sees the US banner, the one with the opt-out box: everyone
    // outside the EU. A tick counts for all of them. Works before and after
    // _resolveActiveConfig().
    function cnzUsBox() {
      if (CNZ_config.us_opt_out != 1) return false;
      var display = CNZ_config.displayBanner;
      if (display !== "ccpa" && display !== "gdpr_ccpa") return false;
      if (display === "gdpr_ccpa" && CNZ_config.in_eu == true) return false;
      var us = CNZ_config.ccpa_setting;
      if (!us || Object.keys(us).length === 0) us = CNZ_config.settings;
      return !!us && us.default_laws === "ccpa";
    }

    // Sees that banner and is, or may be, in the US.
    function cnzUsBanner() {
      return cnzUsVisitor() !== "no" && cnzUsBox();
    }

    // Counts as a US visitor on that banner. A site with only a US banner
    // does not look the country up, so there an unknown country counts too;
    // on a combined banner it could be an EU visitor.
    function cnzUsCounts() {
      return (
        cnzUsBanner() &&
        (cnzUsVisitor() === "yes" || CNZ_config.displayBanner === "ccpa")
      );
    }

    // The stored choice as a list; [] when there is one that cannot be read,
    // null when the visitor has not chosen.
    function cnzUsStored() {
      if (!cnzHasStoredChoice()) return null;
      try {
        var saved = JSON.parse(accessCookie("conzentConsentPrefs"));
        return Array.isArray(saved) ? saved : [];
      } catch (e) {
        return [];
      }
    }

    // A US law was chosen for the site, whatever banner it shows.
    function cnzUsLaw() {
      return Object.keys(_cnzFrameworkRules || {}).some(function (k) {
        return k === "US" || k.indexOf("US:") === 0;
      });
    }

    // The browser sends Global Privacy Control, and the visitor is one it is
    // honoured for: everyone who is or may be in the US on the US banner, and
    // a US visitor on a site with a US law and another banner. When the
    // country could not be looked up there, the signal still holds where a US
    // law is about to allow everything. It wins over any stored choice.
    function cnzUsGpc() {
      if (CNZ_config.us_opt_out != 1 || !CNZ_config.gpcStatus) return false;
      if (cnzUsBanner()) return true;
      var visitor = cnzUsVisitor();
      if (visitor === "no" || CNZ_config.in_eu == true || !cnzUsLaw()) {
        return false;
      }
      var fallback = _cnzFrameworkRules["_default"];
      return visitor === "yes" || (!!fallback && fallback.bs === "block_none");
    }

    // The rule for a visitor in the US: their state's, when the site chose that
    // law; California's for every other state. When the state is unknown, the
    // strictest US law the site chose ("US:_unknown", there only when one is
    // stricter than California's). null with us_opt_out off, and on a map that
    // has no rule per state.
    function cnzUsRule() {
      if (CNZ_config.us_opt_out != 1) return null;
      var own = CNZ_config.us_state || "_unknown";
      return (
        _cnzFrameworkRules["US:" + own] ||
        _cnzFrameworkRules["US:_default"] ||
        null
      );
    }

    // The chosen US laws do not all hold the same back before an answer, so
    // the visitor's state decides.
    function cnzUsStatesDiffer() {
      var rules = _cnzFrameworkRules || {};
      var first = rules["US:_default"];
      return (
        !!first &&
        Object.keys(rules).some(function (k) {
          return k.indexOf("US:") === 0 && rules[k].bs !== first.bs;
        })
      );
    }

    // Some sites look no country up, and two kinds of visitor need it there.
    // With a US law but no US banner: a visitor with the signal on. With only
    // a US banner: everyone, when the state decides the rule. _applyGeo() uses
    // the answer only when it is the US.
    function cnzUsNeedsCountry() {
      if (CNZ_config.us_opt_out != 1 || CNZ_config.currentTarget !== "all") {
        return false;
      }
      return CNZ_config.displayBanner === "ccpa"
        ? cnzUsStatesDiffer()
        : !!CNZ_config.gpcStatus && cnzUsLaw();
    }

    function cnzUsLookUp() {
      CNZ_config._usOnly = true;
      CNZ_config.currentTarget = "";
      return _loadLocation().then(function () {
        if (!CNZ_config._geoResolved) CNZ_config.currentTarget = "all";
      });
    }

    function cnzUsOptedOut() {
      if (cnzUsGpc()) return true;
      if (!cnzUsBox()) return false;
      var saved = cnzUsStored();
      if (saved === null) return false;
      if (saved.indexOf(CNZ_US_WORD) === -1) return cnzUsCounts();
      return saved.indexOf("marketing") === -1;
    }

    // May everything be allowed without asking? Not for a US visitor who
    // opted out, nor over a choice a US visitor made on another banner.
    function cnzMayAllowAll() {
      if (CNZ_config.us_opt_out != 1) return true;
      if (cnzUsOptedOut()) return false;
      if (cnzUsBanner()) return true;
      return !(cnzUsVisitor() === "yes" && cnzUsStored() !== null);
    }

    // What the consent cookie holds after Save on the US banner.
    function cnzUsChoice(optOut, cookieTypes) {
      var list = CNZ_US_KEPT.slice();
      if (!optOut) {
        list.push("analytics", "marketing", "performance", "unclassified");
        (cookieTypes || []).forEach(function (field) {
          if (list.indexOf(field.value) === -1) list.push(field.value);
        });
      }
      list.push(CNZ_US_WORD);
      return list;
    }

    // What an opt-out leaves on for this page. Where the site shows another
    // banner, the browser's signal only takes away: a category the visitor
    // refused there, or was not asked about yet, is not switched on by it.
    function cnzUsLeftOn() {
      if (cnzUsBox()) return CNZ_US_KEPT.slice();
      var saved = cnzUsStored();
      if (saved === null) {
        return CNZ_config._fw && CNZ_config._fw.bs === "block_none"
          ? CNZ_US_KEPT.slice()
          : ["necessary"];
      }
      return CNZ_US_KEPT.filter(function (c) {
        return c === "necessary" || saved.indexOf(c) !== -1;
      });
    }

    // A choice made with another button on the US banner gets the word too.
    // With the browser's signal on, no button allows more than an opt-out does.
    function cnzUsMark(prefs) {
      if (cnzUsGpc()) {
        [prefs, CNZ_config.settings.allowed_categories].forEach(function (list) {
          for (var i = list.length - 1; i >= 0; i--) {
            if (CNZ_US_KEPT.indexOf(list[i]) === -1) list.splice(i, 1);
          }
        });
        CNZ_config._usOptOut = true;
      }
      if (cnzUsBanner() && prefs.indexOf(CNZ_US_WORD) === -1) {
        prefs.push(CNZ_US_WORD);
      }
      return prefs;
    }

    function cnzWithoutUsWord(list) {
      return Array.isArray(list)
        ? list.filter(function (c) {
            return c !== CNZ_US_WORD;
          })
        : list;
    }

    // Holds this page to the opt-out. ConzentFN and loadInit both call it
    // before they read the stored choice. An older choice, or one the
    // browser's signal overrules, is written back as the opt-out it now is,
    // so everything that reads the cookie sees it. The signal alone stores
    // nothing. "Renew Now" asks for consent again; an opt-out is not a
    // consent, so it stays and only the renewal stamp moves.
    function cnzApplyUsOptOut() {
      if (!cnzUsOptedOut()) return false;
      var s = CNZ_config.settings;
      var saved = cnzUsStored();
      var left = cnzUsLeftOn();
      if (saved !== null) {
        var list = cnzUsBox() ? left.concat(CNZ_US_WORD) : left;
        if (
          (cnzUsBox() && saved.indexOf(CNZ_US_WORD) === -1) ||
          saved.some(function (c) {
            return list.indexOf(c) === -1;
          })
        ) {
          Conzent_Cookie.set(
            "conzentConsentPrefs",
            encodeURIComponent(JSON.stringify(list)),
            s.expires,
            1,
          );
        }
        if (
          parseInt(Conzent_Cookie.read("lastRenewedDate") || 0) <
          parseInt(s.renew_consent)
        ) {
          Conzent_Cookie.set("lastRenewedDate", s.renew_consent, s.expires, 1);
        }
      }
      s.allowed_categories = left;
      CNZ_config._autoGranted = false;
      CNZ_config._usOptOut = true;
      return true;
    }

    // No banner on this page (an excluded page, or a visitor it is not shown
    // to): what the opt-out leaves on is released here, as ConzentFN does
    // where the banner runs.
    function cnzUsRelease(show_banner) {
      if (show_banner || !CNZ_config._usOptOut) return;
      Conzent_Blocker.runScripts();
      if (document.readyState !== "complete") {
        window.addEventListener("load", function () {
          Conzent_Blocker.runScripts();
        });
      }
    }

    // The signal needs no click, so what listens for a choice (WordPress,
    // Shopify, the site's own code) is told once per page. `gpc` says why.
    function cnzUsTell() {
      if (!cnzUsGpc()) return;
      var tell = function () {
        var consent = getCnzConsent();
        consent.gpc = true;
        cnzEvent("conzentck_consent_update", consent);
      };
      if (document.readyState === "complete") tell();
      else window.addEventListener("load", tell);
    }

    // How the opt-out that is being saved came: "gpc_choice" while the browser
    // sends the signal, "box" for a tick, "" when it is not an opt-out.
    function cnzUsSource() {
      if (cnzUsGpc()) return "gpc_choice";
      var box = _QE("#donotsell_checkbox");
      return cnzUsBox() && box && box.checked && cnzUsOptedOut() ? "box" : "";
    }

    function cnzConsentTime() {
      var d = new Date();
      return (
        [d.getFullYear(), d.getMonth() + 1, d.getDate()].join("-") +
        " " +
        [d.getHours(), d.getMinutes(), d.getSeconds()].join(":")
      );
    }

    // The signal needs no click, so it gets a record of its own, once per
    // visit: a mark in sessionStorage lasts as long as the tab. Where that is
    // blocked nothing is recorded, or every page view would be. A visitor
    // without an id gets one for this record only, without a cookie.
    function cnzUsLogSignal() {
      if (!cnzUsGpc() || window._cnzPreviewMode) return;
      try {
        if (sessionStorage.getItem("cnzGpcLogged")) return;
        sessionStorage.setItem("cnzGpcLogged", "1");
      } catch (e) {
        return;
      }
      var s = CNZ_config.settings;
      var id = accessCookie("conzent_id");
      var form = new FormData();
      form.append("conzent_id", id && id !== "false" ? id : conzentRandomKey());
      form.append("key", "[WEBSITE_KEY]");
      form.append(
        "log",
        JSON.stringify(
          s.cookieTypes
            .map(function (field) {
              var on = s.allowed_categories.indexOf(field.value) !== -1;
              return field.value + (on ? ":yes" : ":no");
            })
            .concat("conzentConsent:no"),
        ),
      );
      form.append("consented_domain", window.location.host);
      form.append("language", CNZ_config.currentLang);
      form.append("country", CNZ_config.currentTarget);
      form.append("consent_time", cnzConsentTime());
      form.append("opt_out_source", "gpc");
      if (CNZ_config._gppRecord) CNZ_config._gppRecord(form);
      cnzQueue.send("consent", form);
    }

    // The box shows the answer that counts. With the browser's signal on it
    // is ticked and cannot be unticked, and a line says why.
    function cnzShowUsChoice() {
      var gpc = cnzUsGpc();
      var box = _QE("#donotsell_checkbox");
      if (box && cnzUsBox()) {
        box.checked = cnzUsOptedOut();
        box.disabled = gpc;
      }
      var text = _QE(".overview_text");
      if (gpc && text && !_QE(".cnz-gpc-honoured")) {
        text.insertAdjacentHTML(
          "afterend",
          '<p class="cnz-gpc-honoured" style="font-weight:bold">Opt-out signal honoured</p>',
        );
      }
    }
    // ── US-OPT-OUT-END ────────────────────────────────────────────────────

    /**
     * Resolve the active privacy framework rules for the current visitor's country.
     * Sets CNZ_config._fw with the matched framework rules from _cnzFrameworkRules.
     */
    function _resolveFrameworkRules() {
      if (!_cnzFrameworkRules || typeof _cnzFrameworkRules !== "object") return;
      if (Object.keys(_cnzFrameworkRules).length === 0) return;

      var country = (CNZ_config.currentTarget || "").toUpperCase();
      var rules = null;
      if (country) {
        // Known country: match explicitly, fall back to _default for uncovered countries
        rules =
          (country === "US" && cnzUsRule()) ||
          _cnzFrameworkRules[country] ||
          _cnzFrameworkRules["_default"] ||
          null;
      } else {
        // Geolocation failed: fall back to _default
        rules = _cnzFrameworkRules["_default"] || null;
      }

      if (rules) {
        CNZ_config._fw = rules;
        // Opt-out frameworks (block_none) should not pre-block scripts
        if (rules.bs === "block_none" && cnzMayAllowAll()) {
          CNZ_config._skipBlocking = true;
          // Immediately unblock anything the early blocker caught
          if (
            typeof Conzent_Blocker !== "undefined" &&
            Conzent_Blocker.runScripts
          ) {
            Conzent_Blocker.runScripts();
          }
          if (typeof window._cnzReplayBlockedCookies === "function") {
            window._cnzReplayBlockedCookies([
              "functional",
              "analytics",
              "marketing",
            ]);
          }
          // Auto-grant all categories for opt-out regions so GCM reflects "granted"
          var _allCats = [
            "functional",
            "analytics",
            "marketing",
            "preferences",
          ];
          for (var _ac = 0; _ac < _allCats.length; _ac++) {
            if (
              CNZ_config.settings &&
              CNZ_config.settings.allowed_categories &&
              !CNZ_config.settings.allowed_categories.includes(_allCats[_ac])
            ) {
              CNZ_config.settings.allowed_categories.push(_allCats[_ac]);
            }
          }
          CNZ_config._autoGranted = true;
        }
        // Flag for Do Not Sell link requirement
        if (rules.dns) {
          CNZ_config._showDoNotSell = true;
        }
        // Flag for GPC signal handling
        if (
          CNZ_config.us_opt_out == 1
            ? cnzUsGpc()
            : rules.gpc && CNZ_config.gpcStatus
        ) {
          CNZ_config._gpcOptOut = true;
        }
      }
    }

    // One accordion button's click handler. Named so markup added after the
    // banner was built (the TCF purpose and vendor sections, filled once the
    // vendor list arrives) can be bound with the same behaviour, button by
    // button, without giving the template's own buttons a second handler.
    function cnzBindAccordionButton(ele) {
      // Once per button: a second handler toggles it straight back, so the
      // accordion would never open. The banner build binds every button it
      // finds, and the TCF sections may have been filled (and bound) first.
      if (ele._cnzAccordionBound) return;
      ele._cnzAccordionBound = true;
      ele.addEventListener("click", function (event) {
        var selCat = this.getAttribute("data-cookie-category");

        if (selCat) {
          // The accordion this button is actually inside. Looking it up
          // by id opened the FIRST copy in the document, so on the
          // layouts that render the categories twice, clicking a
          // category in the preference center silently expanded the
          // banner's copy instead.
          var cookieTable = this.closest(".conzent-accordion");

          if (cookieTable) cookieTable.classList.toggle("cnz-active");
        } else {
          var selCat = this.getAttribute("data-tab");

          if (selCat) {
            var cookieTable = _QE("#" + selCat);

            if (cookieTable) cookieTable.classList.toggle("cnz-active");
          }
        }
      });
    }

    function _showBanner() {
      var show_banner = 1;
      _cnzDebugLog = [];

      _cnzDebug("info", "Banner type: " + CNZ_config.displayBanner);
      _cnzDebug(
        "info",
        "Visitor country: " + (CNZ_config.currentTarget || "(unknown)"),
      );
      if (CNZ_config.us_state) {
        _cnzDebug("info", "Visitor US state: " + CNZ_config.us_state);
      }

      // Geo targeting: user's explicit country selection is authoritative.
      // Fail-open: when the lookup could not resolve (origin down, timeout),
      // a geo-targeted banner SHOWS unless the site opted out — hiding it
      // would run tracking on possibly-covered visitors with no consent.
      var _geoExplicit = false;
      var _geoFailOpen =
        !CNZ_config._geoResolved && CNZ_config.settings.geo_fail_open != 0;
      if (CNZ_config.settings.geo_target == "selected") {
        _geoExplicit = true;
        if (_geoFailOpen) {
          show_banner = 1;
          _cnzDebug(
            "show",
            "Geo targeting: visitor location could not be resolved — fail-open shows the banner",
          );
        } else if (
          CNZ_config.settings.geo_target_selected.includes(
            CNZ_config.currentTarget,
          )
        ) {
          show_banner = 1;
          _cnzDebug(
            "show",
            "Geo targeting: visitor country '" +
              CNZ_config.currentTarget +
              "' is in selected list",
            CNZ_config.settings.geo_target_selected,
          );
        } else {
          show_banner = 0;
          _cnzDebug(
            "hide",
            "Geo targeting: visitor country '" +
              CNZ_config.currentTarget +
              "' is NOT in selected list",
            CNZ_config.settings.geo_target_selected,
          );
        }
      } else if (CNZ_config.settings.geo_target == "eu") {
        _geoExplicit = true;
        if (_geoFailOpen) {
          show_banner = 1;
          _cnzDebug(
            "show",
            "Geo targeting: visitor location could not be resolved — fail-open shows the banner",
          );
        } else if (CNZ_config.in_eu == true) {
          show_banner = 1;
          _cnzDebug(
            "show",
            "Geo targeting: visitor country '" +
              CNZ_config.currentTarget +
              "' is in EU/UK",
          );
        } else {
          show_banner = 0;
          _cnzDebug(
            "hide",
            "Geo targeting: visitor country '" +
              CNZ_config.currentTarget +
              "' is NOT in EU/UK",
          );
        }
      } else {
        _cnzDebug(
          "show",
          "Geo targeting: set to '" +
            (CNZ_config.settings.geo_target || "all") +
            "' — no restriction",
        );
      }

      // Framework rules check: only apply when user has NOT made an explicit geo selection.
      // Explicit geo targeting (selected/eu) is the user's hard choice — respect it.
      if (
        !_geoExplicit &&
        CNZ_config.currentTarget &&
        _cnzFrameworkRules &&
        Object.keys(_cnzFrameworkRules).length > 0
      ) {
        var _country = CNZ_config.currentTarget.toUpperCase();
        var _hasCoverage = _cnzFrameworkRules.hasOwnProperty(_country);
        // For US visitors, also check state-level entries (US:CA, US:CO, etc.)
        if (!_hasCoverage && _country === "US") {
          _hasCoverage = Object.keys(_cnzFrameworkRules).some(function (k) {
            return k.indexOf("US:") === 0;
          });
        }
        // Fall back to _default rules for uncovered countries
        if (!_hasCoverage) {
          _hasCoverage = _cnzFrameworkRules.hasOwnProperty("_default");
        }
        if (!_hasCoverage) {
          show_banner = 0;
          _cnzDebug(
            "hide",
            "Framework rules: country '" +
              _country +
              "' has no coverage and no _default rule",
            Object.keys(_cnzFrameworkRules),
          );
        } else {
          _cnzDebug(
            "show",
            "Framework rules: country '" +
              _country +
              "' is covered" +
              (_cnzFrameworkRules[_country]
                ? " (direct match)"
                : " (via _default)"),
          );
        }
      } else if (_geoExplicit) {
        _cnzDebug(
          "info",
          "Framework rules: skipped — explicit geo targeting overrides",
        );
      } else if (!CNZ_config.currentTarget) {
        _cnzDebug(
          "info",
          "Framework rules: geolocation not resolved — skipping framework check",
        );
      } else {
        _cnzDebug("info", "Framework rules: none configured — no restriction");
      }

      if (
        CNZ_config.user_site.disable_on_pages.includes(window.location.href)
      ) {
        show_banner = 0;
        _cnzDebug(
          "hide",
          "Page exclusion: current URL is in disable_on_pages list",
          window.location.href,
        );
      }
      if (CNZ_config.user_site.status != 1) {
        show_banner = 0;
        _cnzDebug(
          "hide",
          "Site status: site is not active (status=" +
            CNZ_config.user_site.status +
            ")",
        );
      } else {
        _cnzDebug("show", "Site status: active");
      }

      if (show_banner) {
        _cnzDebug("show", "RESULT: Banner WILL be shown (all checks passed)");
      } else {
        _cnzDebug(
          "hide",
          "RESULT: Banner will NOT be shown (blocked by one or more checks above)",
        );
      }

      return show_banner;
    }

    // ── ROOT-DOMAIN-START ────────────────────────────────
    // The value returned here becomes the consent cookie's domain, so it must
    // never carry a "www." prefix. Setting a cookie on ".www.example.com" from
    // the apex is rejected outright by the browser (www is a CHILD of the apex,
    // not a parent), which silently discards every consent decision and
    // re-shows the banner on each page load. Scoping to the apex is correct in
    // both directions: ".example.com" is sent to www.example.com too, and to
    // every other subdomain, which is what consent sharing wants anyway.
    //
    // Both sides of the comparison are normalised, matching what the domain
    // guard above already does — the guard was correct, this was not.
    function getRootDomain() {
      var host = String(window.location.hostname).replace(/^www\./i, "");

      for (var dm = 0; dm < CNZ_config.allowed_domains.length; dm++) {
        if (String(CNZ_config.allowed_domains[dm]).replace(/^www\./i, "") === host) {
          return host;
        }
      }

      return String("[SITE_DOMAIN]").replace(/^www\./i, "");
    }
    // ── ROOT-DOMAIN-END ──────────────────────────────────
    function showConsoleError(message) {
      const ec =
        "\n                display: inline-block;\n                font-size: 14px;\n                background: linear-gradient(to right,rgb(181, 34, 34),rgb(201, 26, 26),rgb(181, 34, 34));\n                color: white;\n                padding: 4px;\n                border-radius: 4px;\n            ";
      let ct = "\n\n";
      ((ct += "[i] An error has occured with the Conzent Script \n"),
        (ct += "[mail] Send the below error to support@getconzent.com\n"),
        (ct += "[x] Error:"),
        (ct += message),
        (ct += "\n\n"),
        (ct += "Learn more at: https://getconzent.com/\n\n"),
        console.groupCollapsed("%cConzent - Configuration error.", ec),
        console.log(`%c${ct}`, "font-size: 14px;"),
        console.groupEnd());
    }
    var _cnzDebugLog = [];
    function _cnzDebug(category, message, data) {
      _cnzDebugLog.push({ cat: category, msg: message, data: data || null });
    }

    function showConsoleLog(message) {
      if (
        !window.location.href.includes("?debug=true") &&
        CNZ_config.debug_mode != 1
      )
        return;
      const ec =
        "\n                display: inline-block;\n                font-size: 14px;\n                background: linear-gradient(to right, #22b573,rgb(15, 67, 43), #22b573);\n                color: white;\n                padding: 4px;\n                border-radius: 4px;\n            ";
      let ct = "\n\n";
      ((ct += "[i] Debugging for Conzent \n"),
        (ct += "[>] Log:"),
        (ct += message),
        (ct += "\n\n"),
        (ct += "Learn more at: https://getconzent.com/\n\n"),
        console.groupCollapsed("%cConzent - Debug Logging.", ec),
        console.log(`%c${ct}`, "font-size: 14px;"),
        console.groupEnd());
    }

    function _showDebugState() {
      if (
        !window.location.href.includes("?debug=true") &&
        CNZ_config.debug_mode != 1
      )
        return;

      var hdr =
        "display:inline-block;font-size:14px;background:linear-gradient(to right,#22b573,rgb(15,67,43),#22b573);color:white;padding:4px;border-radius:4px;";
      var sectionStyle = "font-weight:bold;font-size:13px;color:#22b573;";
      var labelStyle = "font-weight:bold;color:#666;";
      var valStyle = "color:#333;";
      var warnStyle = "font-weight:bold;color:#e67e22;";
      var errStyle = "font-weight:bold;color:#e74c3c;";
      var okStyle = "font-weight:bold;color:#27ae60;";

      console.group("%cConzent Debug State", hdr);

      // --- Config ---
      console.group("%c— Configuration", sectionStyle);
      console.log(
        "%cdisplayBanner:%c " + CNZ_config.displayBanner,
        labelStyle,
        valStyle,
      );
      console.log(
        "%cdebug_mode:%c " + CNZ_config.debug_mode,
        labelStyle,
        valStyle,
      );
      console.log(
        "%ccurrentLang:%c " + CNZ_config.currentLang,
        labelStyle,
        valStyle,
      );
      console.log(
        "%cdefault_lang:%c " + CNZ_config.default_lang,
        labelStyle,
        valStyle,
      );
      console.log(
        "%cmain_lang:%c " + CNZ_config.main_lang,
        labelStyle,
        valStyle,
      );
      console.log(
        "%ccurrentTarget (geo):%c " +
          (CNZ_config.currentTarget || "(not resolved)"),
        labelStyle,
        valStyle,
      );
      console.log(
        "%cgpcStatus:%c " + CNZ_config.gpcStatus,
        labelStyle,
        valStyle,
      );
      console.log(
        "%cpublisherCountry:%c " + CNZ_config.publisherCountry,
        labelStyle,
        valStyle,
      );
      console.log(
        "%callowed_domains:%c",
        labelStyle,
        valStyle,
        CNZ_config.allowed_domains,
      );
      console.log(
        "%cblockall_iframe:%c " + CNZ_config.blockall_iframe,
        labelStyle,
        valStyle,
      );
      console.log(
        "%ccross_domain:%c " + CNZ_config.cross_domain,
        labelStyle,
        valStyle,
      );
      console.groupEnd();

      // --- Site ---
      console.group("%c— Site", sectionStyle);
      if (CNZ_config.user_site) {
        console.log(
          "%cstatus:%c " +
            CNZ_config.user_site.status +
            (CNZ_config.user_site.status == 1 ? " (active)" : " (inactive)"),
          labelStyle,
          CNZ_config.user_site.status == 1 ? valStyle : errStyle,
        );
        console.log(
          "%cdisable_on_pages:%c",
          labelStyle,
          valStyle,
          CNZ_config.user_site.disable_on_pages || [],
        );
        var isDisabledPage =
          CNZ_config.user_site.disable_on_pages &&
          CNZ_config.user_site.disable_on_pages.includes(window.location.href);
        if (isDisabledPage) {
          console.log(
            "%c⚠ Current page is in disable_on_pages list",
            warnStyle,
          );
        }
      } else {
        console.log("%c✗ user_site is not set", errStyle);
      }
      console.groupEnd();

      // --- Settings ---
      console.group("%c— Banner Settings", sectionStyle);
      var s = CNZ_config.settings || {};
      console.log(
        "%cgeo_target:%c " + (s.geo_target || "all"),
        labelStyle,
        valStyle,
      );
      if (s.geo_target === "eu") {
        console.log("%cin_eu:%c " + CNZ_config.in_eu, labelStyle, valStyle);
      } else if (s.geo_target === "selected") {
        console.log(
          "%cgeo_target_selected:%c",
          labelStyle,
          valStyle,
          s.geo_target_selected || [],
        );
      }
      console.log(
        "%cexpires:%c " + (s.expires || "?") + " days",
        labelStyle,
        valStyle,
      );
      console.log(
        "%crenew_consent:%c " + (s.renew_consent || "?"),
        labelStyle,
        valStyle,
      );
      console.log(
        "%cgoogle_consent:%c " + (s.google_consent || 0),
        labelStyle,
        valStyle,
      );
      console.log(
        "%cgtm_id:%c " + (s.gtm_id || "(none)"),
        labelStyle,
        valStyle,
      );
      console.log(
        "%callow_tag_fire:%c " + (s.allow_tag_fire || 0),
        labelStyle,
        valStyle,
      );
      console.log(
        "%cmeta_consent:%c " + (s.meta_consent || 0),
        labelStyle,
        valStyle,
      );
      console.log(
        "%cdefault_laws:%c " + (s.default_laws || "gdpr"),
        labelStyle,
        valStyle,
      );
      console.log("%callow_gpc:%c " + (s.allow_gpc || 0), labelStyle, valStyle);
      console.log(
        "%callowed_categories:%c",
        labelStyle,
        valStyle,
        s.allowed_categories || [],
      );
      console.log(
        "%ccookieTypes:%c " + (s.cookieTypes || []).length + " categories",
        labelStyle,
        valStyle,
      );
      console.log(
        "%ccookiesList:%c " + (s.cookiesList || []).length + " cookies",
        labelStyle,
        valStyle,
      );
      console.log(
        "%cbeaconsList:%c " + (s.beaconsList || []).length + " beacons",
        labelStyle,
        valStyle,
      );
      console.groupEnd();

      // --- Framework Rules ---
      console.group("%c— Framework Rules", sectionStyle);
      if (_cnzFrameworkRules && Object.keys(_cnzFrameworkRules).length > 0) {
        console.log(
          "%cRules defined for:%c " +
            Object.keys(_cnzFrameworkRules).join(", "),
          labelStyle,
          valStyle,
        );
        if (CNZ_config._fw) {
          console.log(
            "%cResolved rules for visitor:%c",
            labelStyle,
            valStyle,
            CNZ_config._fw,
          );
        } else {
          console.log(
            "%c⚠ No framework rules matched for visitor country",
            warnStyle,
          );
        }
      } else {
        console.log("%c(no framework rules configured)", labelStyle);
      }
      if (CNZ_config._skipBlocking) {
        console.log(
          "%c→ Blocking is skipped (opt-out framework / block_none)",
          warnStyle,
        );
      }
      if (CNZ_config._showDoNotSell) {
        console.log("%c→ Do Not Sell link required", warnStyle);
      }
      if (CNZ_config._gpcOptOut) {
        console.log("%c→ GPC signal detected — opt-out active", warnStyle);
      }
      console.groupEnd();

      // --- Cookies (consent state) ---
      console.group("%c— Consent State", sectionStyle);
      var consentCookie = accessCookie("conzentConsent");
      var prefsCookie = accessCookie("conzentConsentPrefs");
      var conzentId = accessCookie("conzent_id");
      var lastRenewed =
        accessCookie("lastRenewedDate") ||
        Conzent_Cookie.read("lastRenewedDate");
      console.log(
        "%cconzentConsent:%c " + (consentCookie || "(not set)"),
        labelStyle,
        consentCookie === "true" ? okStyle : warnStyle,
      );
      console.log(
        "%cconzentConsentPrefs:%c " +
          (prefsCookie ? decodeURIComponent(prefsCookie) : "(not set)"),
        labelStyle,
        prefsCookie ? okStyle : warnStyle,
      );
      console.log(
        "%cconzent_id:%c " + (conzentId || "(not set)"),
        labelStyle,
        valStyle,
      );
      console.log(
        "%clastRenewedDate:%c " + (lastRenewed || "(not set)"),
        labelStyle,
        valStyle,
      );
      if (
        lastRenewed &&
        s.renew_consent &&
        parseInt(lastRenewed) < parseInt(s.renew_consent)
      ) {
        console.log(
          "%c⚠ Consent renewal triggered — lastRenewedDate < renew_consent",
          warnStyle,
        );
      }
      console.log(
        "%cdoNotTrack:%c " + navigator.doNotTrack,
        labelStyle,
        valStyle,
      );
      console.groupEnd();

      // --- Banner Visibility Decision ---
      console.group("%c— Banner Visibility Decision", sectionStyle);
      if (_cnzDebugLog.length === 0) {
        console.log("(no decision log entries)");
      }
      _cnzDebugLog.forEach(function (entry) {
        var icon =
          entry.cat === "show" ? "✓" : entry.cat === "hide" ? "✗" : "→";
        var style =
          entry.cat === "show"
            ? okStyle
            : entry.cat === "hide"
              ? errStyle
              : warnStyle;
        console.log("%c" + icon + " " + entry.msg, style);
        if (entry.data !== null) {
          console.log("  ", entry.data);
        }
      });
      console.groupEnd();

      console.log(
        "%cVersion:%c " + (window._cnzVersion || "unknown"),
        labelStyle,
        valStyle,
      );
      console.log("Learn more at: https://getconzent.com/");
      console.groupEnd();
    }
    function showInfo() {
      const ec =
        "\n                display: inline-block;\n                font-size: 14px;\n                background: linear-gradient(to right,#22b573,rgb(30, 102, 69), #22b573);\n                color: white;\n                padding: 4px;\n                border-radius: 4px;\n            ";
      let ct = "\n\n";
      ((ct += "[web] Google CMP Certified\n"),
        (ct += "[web] IAB Europe TCF 2.4 Certified\n"),
        (ct += "[web] Google GTM Integration for easy setup\n"),
        (ct += "[web] Template based configuration\n"),
        (ct += "[web] Advanced features for 100% design control\n"),
        (ct += "[web] Language detection: " + CNZ_config.currentLang + "\n"),
        (ct +=
          "[web] Google Consent Mode detected: " +
          (CNZ_config.settings.google_consent ? "Yes" : "No") +
          "\n"),
        (ct +=
          "[web] Google Tag Manager detected: " +
          (CNZ_config.settings.gtm_id ? "Yes" : "No") +
          "\n"),
        (ct +=
          "[web] Meta Pixel detected: " +
          (CNZ_config.settings.meta_consent ? "Yes" : "No") +
          "\n"),
        (ct +=
          "[web] Microsoft Consent detected: " +
          (CNZ_config.settings.ms_consent ? "Yes" : "No") +
          "\n"),
        (ct += "\n\n"),
        (ct +=
          "Learn more at: https://getconzent.com/\n\nVersion: " +
          window._cnzVersion +
          "\n\n"),
        console.group(
          "%cConzent - TCF 2.4 & Google CMP Certified Cookie Solution",
          ec,
        ),
        console.log(`%c${ct}`, "font-size: 14px;"),
        console.groupEnd());
    }


    var config_json = "gdpr";

    // Resolve which config (GDPR vs CCPA) to use based on visitor location.
    // Must run AFTER _loadLocation() so in_eu is set from the geo IP response.
    function _resolveActiveConfig() {
      if (CNZ_config.displayBanner == "ccpa") {
        config_json = "ccpa";
        if (Object.keys(CNZ_config.ccpa_setting).length > 0) {
          CNZ_config.settings = CNZ_config.ccpa_setting;
        }
        cnz._Store._bannerConfig = CNZ_config.settings;
      } else if (CNZ_config.displayBanner == "gdpr_ccpa") {
        if (CNZ_config.in_eu == true) {
          // EU visitors: use GDPR opt-in banner
          config_json = "gdpr";
        } else {
          // Non-EU visitors (e.g. US): use CCPA opt-out config
          config_json = "ccpa";
          if (Object.keys(CNZ_config.ccpa_setting).length > 0) {
            CNZ_config.settings = CNZ_config.ccpa_setting;
          }
          cnz._Store._bannerConfig = CNZ_config.settings;
        }
      }

    }

    function load_config(config_json) {
      var xhr = new XMLHttpRequest();

      xhr.onreadystatechange = function () {
        if (xhr.readyState === 4) {
          if (xhr.status === 200) {
            CNZ_config.settings = JSON.parse(xhr.responseText);

            cnz._Store._bannerConfig = JSON.parse(xhr.responseText);
          } else {
            //error(xhr);

            showConsoleError(xhr.responseText);
          }
        }
      };

      xhr.open(
        "GET",
        "[WEB_PATH]sites_data/[WEBSITE_KEY]/" + config_json + "_config.json",
        true,
      );

      xhr.send();
    }

    function waitforload(ms) {
      var start = new Date().getTime();

      var end = start;

      while (end < start + ms) {
        end = new Date().getTime();
      }
    }

    function checkCNZCookie() {
      //blockScriptIframe.iframes();

      //Conzent_Blocker.runScripts();

      // The blanket Conzent_Cookie.clearallCookies() that stood here ran on
      // window load for every visitor without accepted consent, first visit
      // or rejected, and deleted every cookie but Conzent's own. That emptied
      // shop baskets moments after the first item went in. Removed:
      // cookies already set are not wiped.

      Conzent_Cookie.blockMissedCookie();

      runCall();

      //cnz._observer.disconnect(), document.createElement = cnz._CreateElementBackup;
    }

    // Function to sync conzent consent with Shoplift
    function syncConzentWithShoplift() {
      if (window.shoplift) {
        // Check for statistics/analytics consent
        const hasAnalyticsConsent =
          checkAllowedCookie("analytics") == "granted" ? true : false;

        // Update Shoplift consent
        if (window.shoplift && window.shoplift.setAnalyticsConsent) {
          window.shoplift
            .setAnalyticsConsent(hasAnalyticsConsent)
            .then(() => {
              console.log(
                "Shoplift consent synchronized with conzent:",
                hasAnalyticsConsent,
              );
            })
            .catch((error) => {
              console.error("Failed to update Shoplift consent:", error);
            });
        } else {
          // Retry if Shoplift isn't ready
          setTimeout(syncConzentWithShoplift, 100);
        }
      }
    }

    /**
     * Consent renewal ("Renew Now" raises settings.renew_consent).
     *
     * Runs before anything reads the stored choice, so the choice it ends is
     * never applied: ConzentFN and loadInit both call it first, whichever of
     * the two runs first does the work, and the other finds nothing to do.
     * It used to run in loadInit after ConzentFN had already applied the old
     * choice (Consent Mode updated to granted, embeds released) on the first
     * page, and it wrote a preferences cookie of ["necessary"], which reads as
     * a choice, so from the second page on the banner never came back.
     * Reported by a self-hosting user.
     *
     * The visitor's consent records on the server are untouched: this only
     * ends the choice stored in the browser.
     *
     * @returns {boolean} true when this call renewed
     */
    function cnzRenewConsentIfDue() {
      var s = CNZ_config.settings;
      if (!s || Object.keys(s).length === 0) return false;

      // id_on_choice: without a choice there is nothing to renew, and nothing
      // is stored.
      var onChoice = CNZ_config.id_on_choice == 1;
      if (onChoice && !cnzHasStoredChoice()) return false;

      // First visit: no id yet, or no renewal stamp. Stamp the current
      // renewal so it does not fire for a visitor who never chose.
      if (!onChoice && cookieExists("conzent_id") === false) {
        Conzent_Cookie.set("conzent_id", conzentRandomKey(), s.expires, 1);
        Conzent_Cookie.set("lastRenewedDate", s.renew_consent, s.expires, 1);
        return false;
      }
      var lastRenewedDate = Conzent_Cookie.read("lastRenewedDate");
      if (!lastRenewedDate) {
        Conzent_Cookie.set("lastRenewedDate", s.renew_consent, s.expires, 1);
        return false;
      }
      if (
        (!onChoice && !Conzent_Cookie.read("conzent_id")) ||
        !(parseInt(lastRenewedDate || 0) < parseInt(s.renew_consent))
      ) {
        return false;
      }

      // The stored choice ends: consent, preferences and TC strings (the spec
      // name and the legacy one Conzent used to write), and the answer of a
      // visitor asked on IAB Canada's terms.
      Conzent_Cookie.erase("conzentConsent");
      Conzent_Cookie.erase("conzentConsentPrefs");
      Conzent_Cookie.erase("euconsent-v2");
      Conzent_Cookie.erase("euconsent");
      Conzent_Cookie.erase("conzent_tcfca");

      // A new consent id, so the next choice is a new record.
      Conzent_Cookie.erase("conzent_id");
      if (onChoice) {
        // Id and stamp come with that choice. The visitor keeps seeing the
        // same A/B variant until then.
        Conzent_Cookie.erase("lastRenewedDate");
        cnzKeepVariant();
      } else {
        Conzent_Cookie.set("conzent_id", conzentRandomKey(), s.expires, 1);

        // Stamped, so this renewal does not fire again.
        Conzent_Cookie.set("lastRenewedDate", s.renew_consent, s.expires, 1);
      }

      // Nothing optional is granted on this page any more.
      s.allowed_categories = (s.allowed_categories || []).filter(function (c) {
        return c === "necessary";
      });
      if (s.allowed_categories.indexOf("necessary") === -1) {
        s.allowed_categories.push("necessary");
      }

      return true;
    }

    function loadInit() {
      if (CNZ_config.id_on_choice == 1) cnzDropUnusedId();

      // Resolve framework rules if not already done by _loadLocation callback
      if (!CNZ_config._fw) {
        _resolveFrameworkRules();
      }

      // Before anything below grants a category or reads the stored choice.
      cnzApplyUsOptOut();

      // Re-apply auto-granted categories after _resolveActiveConfig() may have
      // swapped settings to a different config (e.g. GDPR → CCPA). The categories
      // were originally pushed into the old config object which is now replaced.
      if (
        CNZ_config._autoGranted &&
        CNZ_config._fw &&
        CNZ_config._fw.bs === "block_none"
      ) {
        var _reGrantCats = [
          "functional",
          "analytics",
          "marketing",
          "preferences",
        ];
        for (var _rg = 0; _rg < _reGrantCats.length; _rg++) {
          if (
            !CNZ_config.settings.allowed_categories.includes(_reGrantCats[_rg])
          ) {
            CNZ_config.settings.allowed_categories.push(_reGrantCats[_rg]);
          }
        }
      }

      var show_banner = _showBanner();

      // A renewal ends the stored choice before it is read below. On TCF
      // sites this runs before ConzentFN; elsewhere ConzentFN has done it and
      // this finds nothing to do. If the banner is already on the page, it is
      // opened again.
      if (show_banner && !cnzUsOptedOut() && cnzRenewConsentIfDue()) {
        conzentOpenBox();
      }

      // Initialize cookie consent banner

      let PrefsValue_new = accessCookie("conzentConsentPrefs");

      // If consent is not accepted

      var preferences_selected = PrefsValue_new
        ? JSON.parse(PrefsValue_new)
        : null;

      let ConsentExists = cookieExists("conzentConsent");

      // Debug: log consent state decisions
      if (ConsentExists) {
        _cnzDebug(
          "info",
          "Existing consent cookie found: conzentConsent=" +
            accessCookie("conzentConsent"),
        );
      } else {
        _cnzDebug(
          "info",
          "No existing consent cookie (first visit or expired)",
        );
      }
      if (preferences_selected) {
        _cnzDebug(
          "info",
          "Consent preferences found: " + JSON.stringify(preferences_selected),
        );
      } else {
        _cnzDebug("info", "No consent preferences cookie set");
      }
      if (!show_banner && Object.keys(CNZ_config.settings).length === 0) {
        _cnzDebug("hide", "Settings object is empty — banner cannot render");
      }

      // Debug state is fired after Conzent.init() completes (via setTimeout in ConzentFN),
      // so schedule it with a small delay to capture all decisions.
      setTimeout(function () {
        _showDebugState();
      }, 500);

      if (preferences_selected) {
        preferences_selected.forEach((field) => {
          if (field != "necessary") {
            if (!CNZ_config.settings.allowed_categories.includes(field)) {
              CNZ_config.settings.allowed_categories.push(field);
            }
          }
        });
      }

      if (show_banner && Object.keys(CNZ_config.settings).length > 0) {
        // IMPORTANT: This is monitoring all elemnenets on the page as they are created.

        // Blocks script tag be deleting it from the DOM, which is more safe than setting it to text/plain

        // Iframes are changed to image placeholders

        let hasConsent = false;

        let blockall = false;

        if (cookieExists("conzentConsent"))
          hasConsent = accessCookie("conzentConsent") == "true";

        // The whole point of a preview is to look at the banner, and the
        // person looking is the one most likely to have accepted it already.
        // window.* on purpose: the declaration is 5,000 lines up and not
        // provably in this scope. A bare reference that turns out to be one
        // is a ReferenceError in front of a customer.
        if (window._cnzPreviewMode) hasConsent = false;

        if (
          CNZ_config.settings.default_laws == "ccpa" ||
          1 == navigator.doNotTrack
        ) {
          if (CNZ_config.settings.allow_gpc == 1 && CNZ_config.gpcStatus == 1) {
            blockall = true;
          }
        }

        if (1 == navigator.doNotTrack) {
          blockall = true;
        }

        if (preferences_selected) {
          //[IAB2LOADTCF_old]
        } else {
          //Conzent_Cookie.blockMissedCookie();

          //Conzent_Cookie.clearallCookies();

          "complete" === document.readyState
            ? checkCNZCookie()
            : window.addEventListener("load", checkCNZCookie);
          //[IAB2LOADTCF_old2]
        }

        if (hasConsent !== true || blockall == true) {
          //blockScriptIframe.iframes();

          //blockScriptIframe.scripts();

          /*setTimeout(function(){

						checkCNZCookie();				

					},1000);*/

          "complete" === document.readyState
            ? checkCNZCookie()
            : window.addEventListener("load", checkCNZCookie);
        }
      }

      // GCM init MUST fire synchronously before GTM processes tags.
      // Sets developer ID, conzent_loaded event, and consent defaults (if no CMP template).
      setup_gcm_init();

      // Debug mode: report the load order once the page's tags have started.
      if (
        /[?&]debug=true(&|$)/.test(window.location.search) ||
        CNZ_config.debug_mode == 1
      ) {
        var _cnzDebugLater = function () {
          setTimeout(cnzDebugLoadOrder, 1500);
        };
        "complete" === document.readyState
          ? _cnzDebugLater()
          : window.addEventListener("load", _cnzDebugLater);
      }

      // Fire consent UPDATE only when we have a definitive consent state:
      // 1. Returning visitor with saved consent
      // 2. block_none framework auto-granted all categories
      // 3. Banner hidden (geo-targeted out) — auto-grant since no consent is needed
      // On first visit WITH banner: do NOT fire update — let the loader defaults
      // (all denied) or GTM CMP template region-specific defaults remain active.
      // The update fires only when the user interacts with the banner.
      if (preferences_selected || ConsentExists) {
        setup_gcm_update();
        cnzUsRelease(show_banner);
      } else if (CNZ_config._autoGranted) {
        setup_gcm_update();
      } else if (!cnzMayAllowAll()) {
        // Opted out: nothing is allowed for want of a banner.
        setup_gcm_update();
        cnzUsRelease(show_banner);
      } else if (!show_banner) {
        var _grantCats = [
          "functional",
          "analytics",
          "marketing",
          "preferences",
        ];
        for (var _gi = 0; _gi < _grantCats.length; _gi++) {
          if (
            !CNZ_config.settings.allowed_categories.includes(_grantCats[_gi])
          ) {
            CNZ_config.settings.allowed_categories.push(_grantCats[_gi]);
          }
        }
        setup_gcm_update();
        // Granted means released. With the banner not shown (a visitor
        // outside the targeted region, an excluded page) ConzentFN never
        // runs, and it was the only caller of runScripts on load: Consent
        // Mode said granted while every iframe and script the loader had
        // held stayed blank or text/plain for the whole visit. runScripts
        // also replays the cookie writes held for these categories.
        var _cnzReleaseAll = function () {
          try {
            Conzent_Blocker.runScripts();
          } catch (e) {
            showConsoleError(e);
          }
        };
        _cnzReleaseAll();
        // This can run before the parser reaches the embeds further down;
        // the loader holds those as they arrive, so release again once the
        // page has loaded.
        if (document.readyState !== "complete") {
          window.addEventListener("load", _cnzReleaseAll);
        }
      }

      setup_meta_consent();
      // In Advanced mode (allow_tag_fire=1), inject GTM immediately — tags
      // fire with denied defaults and send cookieless pings.
      // In Basic mode (allow_tag_fire=0), only inject GTM after consent exists.
      if (
        CNZ_config.settings.allow_tag_fire == 1 ||
        preferences_selected ||
        ConsentExists
      ) {
        setup_gtm_inject();
      }

      if (preferences_selected || ConsentExists) {
        setup_msconsent("update");
        setup_clarity_consent("update");
      } else {
        setup_msconsent("default");
        setup_clarity_consent("default");
      }
      setup_amazon_consent();

      // Cookies of a category this visitor refused, on an earlier page or
      // before refused cookies were removed at all, go now. A removal that a
      // reload or a click away cut short is finished here.
      try {
        Conzent_Blocker.removeRefusedCookies();
        if (sessionStorage.getItem("cnzRemoveRefused")) {
          Conzent_Blocker.finishRefusedCookies();
        }
      } catch (e) {}

      if (ConsentExists) {
        "complete" === document.readyState
          ? cnzEvent("conzentck_cookie_banner_load", getCnzConsent())
          : window.addEventListener("load", function () {
              // This used to CALL cnzEvent and register its undefined return
              // value as the listener — the event never fired on pages where
              // the script won the load race.
              cnzEvent("conzentck_cookie_banner_load", getCnzConsent());
            });
      }

      // On a site with GPP on: its section waits for a banner that opens.
      if (CNZ_config._gppPage) CNZ_config._gppPage(show_banner);

      cnzUsTell();
      cnzUsLogSignal();

      "complete" === document.readyState
        ? syncConzentWithShoplift()
        : window.addEventListener("load", syncConzentWithShoplift);

      cnzPageViewLog("banner_load");
    }

    function parseDocumentCookie(str) {
      const out = [];
      (str || "").split(/;\s*/).forEach((pair) => {
        if (!pair) return;
        const idx = pair.indexOf("=");
        const name = idx >= 0 ? pair.slice(0, idx) : pair;
        const val = idx >= 0 ? pair.slice(idx + 1) : "";
        if (name) out.push({ name, valueLen: (val || "").length });
      });
      return out;
    }
    function scanCookie() {
      if (window.location.href.includes("?scan=true")) {
        var url_link = window.location.search;
        var main_url = window.location.href.split("?");
        var scan_key = "scan_id";
        var scan_id = 0;
        scan_key = scan_key.replace(/[\[\]]/g, "\\$&");

        let regex = new RegExp("[?&]" + scan_key + "(=([^&#]*)|&|#|$)");
        let results = regex.exec(url_link);

        if (!results) {
          scan_id = 0;
        } else {
          if (!results[2]) {
            scan_id = 0;
          } else {
            scan_id = decodeURIComponent(results[2]);
          }
        }

        if (scan_id > 0) {
          const jsCookies = parseDocumentCookie(document.cookie || "");
          const localStorageData = {};
          for (let i = 0; i < localStorage.length; i++) {
            const key = localStorage.key(i);
            // Skip our own state (cnzq:* queue, cnzv_* loader cache,
            // cnz_geo, cnz_gvl) — it is not the site's storage footprint.
            if (key && key.indexOf("cnz") === 0) continue;
            localStorageData[key] = localStorage.getItem(key);
          }

          var r = {
              scan_id: scan_id,
              action: "runscan",
              scan_url: main_url[0],
              consent_phase: accessCookie("conzentConsent")
                ? "post_consent"
                : "pre_consent",
              data: { c: jsCookies, l: localStorageData },
            },
            n = new FormData();
          (n.append("payload", JSON.stringify(r)),
            n.append("key", "[WEBSITE_KEY]"),
            cnzQueue.send("scan_data", n));
        }
      }
    }
    // ── GEO-READY-START ───────────────────────────────────────────────────
    // The banner decision below must see the visitor's country. It used to
    // run synchronously while the location lookup was still in flight, so on
    // a first visit a geo-targeted banner never knew the country, failed
    // open and showed to everyone, and a visitor outside the region never got
    // the automatic grant. The decision now waits for the lookup when one is
    // made (first visit with geo targeting or TCF; ~0.1 s, hard limit 2 s)
    // and runs at once otherwise. Consent Mode defaults are unaffected: the
    // loader pushes them synchronously before any of this.
    var _cnzGeoSettled = false;
    var _cnzGeoSettle;
    var _cnzGeoReady = new Promise(function (resolve) {
      _cnzGeoSettle = function () {
        _cnzGeoSettled = true;
        resolve();
      };
    });
    function _cnzAfterGeo(fn) {
      if (_cnzGeoSettled) {
        fn();
      } else {
        _cnzGeoReady.then(fn);
      }
    }
    // ── GEO-READY-END ─────────────────────────────────────────────────────

    // The __gpp API (gpp-api.js), only on a site with GPP on.
    [GPP_API];

    !(async function () {
      /*if (window.location.href.indexOf("conzent.net/app") > -1) {

			   //nothing to do

			}

			else{

				[LOAD_LOCATION]

				[LOAD_CONFIG]

				

				[DIRECT_LOAD]	

			}*/

      try {
        [LOAD_LOCATION];
        if (cnzUsNeedsCountry()) await cnzUsLookUp();
      } finally {
        _cnzGeoSettle();
      }
      // Lazy translations must land before the first render decides what
      // text to bake in — instant for main-language visitors, hard 2.5s
      // ceiling for everyone else.
      await _cnzI18nReady;
      [LOAD_CONFIG][DIRECT_LOAD];
    })();

    if (window.location.href.indexOf("app.getconzent.com") > -1) {
      //nothing to do
    } else {
      _cnzAfterGeo(function () {
        var show_banner_iab = _showBanner();
        if (show_banner_iab) {
          [IAB2LOADTCF];
        }

        [READY_LOAD];
      });
    }
    [SHOW_ADS];
  })();
}
