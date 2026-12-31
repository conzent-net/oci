# Conzent embed snippet — canonical source

This file is the **source of truth** for the Conzent install snippet. Every
integration (in-app snippet generators, CMS plugins, docs, test fixtures) must
mirror it. When it changes here, update the mirrors listed at the bottom.

## The snippet

```html
<script>(function(n){function g(){for(var i=0;i<n.length;i++)(window[n[i]]=window[n[i]]||[]).push(arguments)}g("consent","default",{ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500})})(["dataLayer"]);</script>
<script src="{SERVER}/c/consent.js" data-key="{KEY}"></script>
```

Two tags, in this order. The first sets Google's "denied" default for the page
view where the loader cannot be fetched ("The inline default" below). The second
is the loader and does everything else. Replace `{SERVER}` with the Conzent server URL (e.g.
`https://app.getconzent.com`, or your own domain on OCI self-hosted) and `{KEY}`
with the site's website key.

Place it **as early as possible in `<head>`** — before any Google tag, ad tag,
analytics snippet, or other third-party script.

The loader tag alone, the form shown until December 2026, is still a correct
install.

## What the loader does, in order

All of this runs synchronously, before the browser reaches the next tag:

1. **Installs the IAB TCF stub** (`__tcfapi`) and queues vendor calls until the
   real CMP takes over.
2. **Registers the Google Consent Mode defaults** (everything `denied` except
   `security_storage`, with `wait_for_update: 500`).
3. **Starts the pre-consent blocker** — the cookie-name interceptor, the
   MutationObserver that neutralises third-party scripts and iframes, and the
   creation hold that keeps the address of a script or iframe page code makes.

Then asynchronously: fetches `version.json`, and loads the site's `script.js`,
which replaces the TCF stub with the full CMP.

## What the blocker stops, and what it cannot

The blocker sees an element the moment it is added to the page. For some
elements that is too late to stop the browser from contacting the third party,
even though nothing from it ever runs or shows:

| In the page | Before consent |
|---|---|
| A third-party `<script src>` written in the HTML | **Fetched**, never run. The browser requests it before any script can see the tag (in Chrome and Firefox alike); the blocker then keeps it from running. |
| A third-party `<iframe src>` written in the HTML, or added through `innerHTML` | **Can be contacted, in Chrome and Firefox alike.** The browser can start the frame before the blocker cancels it: the provider then gets the connection and often the request itself (the visitor's IP and the page address). In our tests Firefox held back a single iframe, but with four in a row requests went out on every visit. |
| An iframe or script that page code makes with `document.createElement` and an address | **Not contacted.** The loader keeps the address before the browser has it (the creation hold). |
| An iframe in the consent-safe form below | **Not contacted.** It has no address until consent. |
| A third-party `<img>` | Not blocked. |

So "blocked" means the third party's code does not run and its frame does not
show; for a script or an iframe written in the HTML it does not mean the third
party was never contacted. To make sure an embed sends nothing before consent,
write it in the consent-safe form.

### When the loader is missing

All of the blocking is done by the loader. Once it has run, blocking fails
closed: if `version.json`, `script.js` or the API is down, what is held stays
held. One setting changes that: on a geo-targeted site with "Show banner when
location is unknown" turned off (it is on by default), a failed location lookup
releases everything, consent-safe embeds included.

If `/c/consent.js` itself cannot be fetched (server or network down, or blocked
by the visitor) and the browser has no cached copy, nothing is held:

| In the page | Loader missing |
|---|---|
| Third-party scripts, in the HTML or made by page code | **Run**, and can set their cookies |
| An iframe with `src` | **Loads** |
| An iframe in the consent-safe form below | Stays off: it has no address, and nothing gives it one |
| Google Consent Mode default, with the inline default (the snippet above, or a current CMS plugin) | **In place** (denied) |
| Google Consent Mode default, loader tag alone | **Missing.** Google tags start with no consent state and can set cookies |
| TCF stub, in both | **Missing** |
| Google Consent Mode default and TCF stub, async install | In place: they are in the inline snippet |

There is no banner and no Conzent warning in the console. With the async
install, the same holds until the loader arrives.

### Consent-safe embeds: `data-cnz-src`

Put the embed's address in `data-cnz-src` instead of `src`, and name the
cookie category it needs in `data-consent`:

```html
<iframe data-cnz-src="https://www.youtube.com/embed/VIDEO_ID"
        data-consent="marketing"
        width="560" height="315" title="Video"
        allow="autoplay; encrypted-media" allowfullscreen></iframe>
```

- **Before consent** the iframe is held: hidden, with the blocked-content
  placeholder in its place. The browser has no address, so nothing is requested.
- **When the visitor accepts that category** the address goes into `src`, on
  the same page without a reload, and the iframe gets back its own `style`
  and every other attribute.
- **When the visitor withdraws it** the iframe is held again.
- `data-consent` takes the category's slug (`functional`, `analytics`,
  `marketing`, …). Without it the embed waits for `marketing`.
- It works for iframes in the HTML and for ones page code adds later, on the
  pasted install and the GTM install alike. An iframe that still has a `src`
  is handled as before.
- The pageview kill switch and the script whitelist release it like any other
  held iframe.
- **Iframes only.** Do not mark a script this way: a
  `<script type="text/plain">` with `data-cnz-src` or `src` is not released
  when the visitor accepts, so it never runs. Write third-party scripts as
  normal `<script src>` tags after the loader.

## The inline default

It is there for one case: the loader cannot be fetched, so nothing else on the
page sets a Google Consent Mode default. It covers Google's tags only. Other
third-party scripts and embeds are held by the loader.

**When the loader arrives** it sets the same values again, which changes nothing.
The loader is parser-blocking, so its own push (`_g("consent","default",…)` in
`public/c/consent.js`) runs before any Google tag below it, with or without the
inline default.

**Next to a site's own defaults** Google's rule applies, the same as for the
loader's push: a later general default replaces an earlier one, and a default for
a named region wins over a general one in either order. When the banner grants
consent, also for a visitor outside the region the site asks in, it does so with
an `update`, which works after any default.

**What it costs:** while the loader cannot be fetched, no `update` comes. Visitors
the site normally measures without asking stay denied until it is back.

**When it cannot run** the site is where it was with the loader tag alone:

- Some hosted platforms damage pasted code. Blogger, for one, HTML-escapes quotes
  inside its gadget editor, which makes the script a syntax error. (Until August
  2026 the snippet's inline default was the only one that could run in time,
  because the loader was `async`. A damaged one then left the site with no
  default at all. That is no longer so.)
- A theme that is XML refuses it: the `<` in the loop is not allowed there, nor are
  an attribute without a value or a bare `&`. Blogger's theme editor holds XML. The
  Blogger article has a version without them; `BloggerSnippetTest` parses it strictly
  and compares its default with this one.
- A strict Content-Security-Policy stops it unless it carries the page's nonce or
  its hash is allowed. See [csp.md](csp.md).

**The WordPress plugin** prints it from 2.2.5
(`plugins/getconzent_wp/includes/consent-default.php`). A site with a renamed
dataLayer names it with the plugin's `getconzent_cmp_data_layer` filter, which
also sets `data-dl` on the loader tag.

The loader deliberately does **not** define a global `gtag` function. Google's own
snippet does, but defining it risks clobbering a tag helper the site defines
itself. Pushing the `arguments` object onto `dataLayer` is all Consent Mode needs.

## Why the loader is not `async`

The loader carries the IAB TCF stub on its first line. Vendors — GPT, Prebid, ad
exchanges — probe for `__tcfapi` the moment they initialise and do not retry: GPT
logs *"An IAB TCF signal was not received"* and drops to non-personalised ads. The
stub has to be in place before any ad tag runs.

`async` makes that a race between two third-party downloads — exactly the kind of
intermittent failure that fails a CMP certification audit. A blocking tag in
`<head>` makes the ordering deterministic, and is what certified CMPs do.

Do not add `async` or `defer` back. Both reorder the loader behind the ad tags and
reintroduce the failure. The inline default does not cover that: it sets Google's
default, not the TCF stub, and it blocks nothing.

## Async install (advanced)

The blocking install above is the recommended default — do not
switch without a reason. For sites whose performance budget genuinely
cannot carry a parser-blocking tag (measured, not assumed), there is a
supported async variant: a ~1&nbsp;KB synchronous inline snippet keeps the
two guarantees that must not race (the Consent Mode denied-before-load
default and `__tcfapi` presence for ad tags), and the loader itself gets
`async`:

```html
<script>
(function(){var l="dataLayer";window[l]=window[l]||[];function g(){window[l].push(arguments)}
g("consent","default",{ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500});
if(typeof window.fbq==="function")fbq("consent","revoke");
var T="__tcfapiLocator",f=0,w=window;for(;w;){try{if(w.frames[T]){f=1;break}}catch(e){}if(w===window.top)break;w=w.parent}
if(typeof window.__tcfapi!=="function"&&!f){var q=[],ga;
window.__tcfapi=function(){var a=arguments;if(!a.length)return q;
if(a[0]==="setGdprApplies"){if(a.length>3&&parseInt(a[1],10)===2&&typeof a[3]==="boolean"){ga=a[3];if(typeof a[2]==="function")a[2]("set",true)}}
else if(a[0]==="ping"){if(typeof a[2]==="function")a[2]({gdprApplies:ga,cmpLoaded:false,cmpStatus:"stub"})}
else q.push(a)};
window.__tcfapi.cnzStub=1;
(function m(){var d=document;if(window.frames[T])return;if(d.body){var i=d.createElement("iframe");i.style.cssText="display:none";i.name=T;d.body.appendChild(i)}else setTimeout(m,5)})();
window.addEventListener("message",function(e){var s=typeof e.data==="string",p={};if(s){try{p=JSON.parse(e.data)}catch(x){}}else p=e.data;
var c=p&&p.__tcfapiCall;if(!c)return;if(typeof window.__tcfapi!=="function")return;
window.__tcfapi(c.command,c.version,function(v,ok){var r={__tcfapiReturn:{returnValue:v,success:ok,callId:c.callId}};if(e.source&&e.source.postMessage)e.source.postMessage(s?JSON.stringify(r):r,"*")},c.parameter)},false)}})();
</script>
<script async src="{SERVER}/c/consent.js" data-key="{KEY}"></script>
```

How it works: the inline stub marks itself `cnzStub=1`; the loader
recognises the marker and **adopts** it — same live call queue, same
teardown on non-TCF sites — instead of installing a second stub. The GCM
default push is duplicated when the loader arrives; Google ignores the
redundant one.

The honest tradeoff you accept with `async`: the **pre-consent
script/iframe blocker starts only when the loader executes**, so a
third-party tag that both appears above the loader in the document AND
executes before the async loader lands can slip through un-blocked. The
blocking install closes that window completely; the async install shrinks
it to the loader's fetch time. Sites using `data-dl` must also change the
`l="dataLayer"` variable in the inline snippet to their dataLayer name —
the static snippet cannot read the attribute.

Every certified-CMP ordering caveat in the sections above still applies;
this variant exists because naming the tradeoff honestly beats pretending
`async` is free.

## Custom dataLayer names

Sites that renamed their GTM dataLayer (the `gtm_data_layer` setting in banner
settings, which maps to GTM's `&l=` parameter) name it in both tags: in the list
at the end of the inline default, and as `data-dl` on the loader:

```html
<script>(function(n){function g(){for(var i=0;i<n.length;i++)(window[n[i]]=window[n[i]]||[]).push(arguments)}g("consent","default",{ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500})})(["MY_DL","dataLayer"]);</script>
<script src="{SERVER}/c/consent.js" data-key="{KEY}" data-dl="MY_DL"></script>
```

Both push the defaults to `MY_DL` and to the standard `dataLayer`. The in-app
snippet does this automatically when `gtm_data_layer` is set.

## TCF vendor selection

On a TCF site the banner discloses every vendor on the IAB Global Vendor List and
every Google ad tech provider unless the site chooses fewer (TCF Policies,
Chapter IV, 21(3)). The selection is normally made in the dashboard (banner
settings, "Vendors shown in the banner") or through the settings API
(`general_setting.allowed_vendors` / `allowed_google_vendors`). It can also be
given on the tag:

```html
<script src="{SERVER}/c/consent.js" data-key="{KEY}"
    data-tcf-vendors="12,34" data-tcf-google-vendors="56"></script>
```

The loader turns the attributes into `window.iabConfig = { allowedVendors,
allowedGoogleVendors }`, the config the banner reads. IDs are comma- or
space-separated; anything that is not a positive number is dropped. Each list
stands on its own, and an empty or missing one means every vendor. A selection
saved in the dashboard wins, list by list, over the tag's. A page may still set
`window.iabConfig` itself before the tag; an attribute overrides only its own key.

## Caching

`/c/consent.js` has a fixed URL with no version hash, so the browser copy cannot
be busted by rotating the URL the way `/sites_data/{key}/script.js?v={hash}` is.
It is served with a short `max-age` plus 7 days of `stale-while-revalidate` — see
the `location /c/` block in `docker/nginx/production.conf` for the reasoning.

After 5 minutes the browser starts the page with its copy and fetches a fresh one
in the background. That also helps a returning visitor when the loader's address
cannot be reached, but not equally in every browser. Tested: Firefox kept using
the copy, Chrome only for about a minute after the first refresh that failed.
After that minute, and for a first visit, "When the loader is missing" applies.

Any deploy that changes the loader **must** purge it from the edge.
`bin/regenerate-all-scripts.php` (which `deploy.sh` runs) calls `purgeLoader()`
for this reason; `php bin/oci cache:purge-loader` does it on demand.

## Mirrors to keep in sync

| Location | Notes |
|---|---|
| `templates/components/install-snippet.html.twig` | The app's one copy; shown and copied on the banner page, the dashboard and in the preview |
| `plugins/getconzent_wp/conzent.php` | `wp_head` priority 0; inline default in `includes/consent-default.php` |
| `plugins/getconzent_joomla/conzent.php` | `addCustomTag()` |
| `plugins/getconzent_drupal/conzent_drupal.module` | `html_head` entry |
| `plugins/getconzent_typo3/conzent_typo3.php` | + `Classes/Middleware/ConzentBannerMiddleware.php` |
| `plugins/getconzent_umbraco/Conzent.Umbraco/ConzentScriptTagHelper.cs` | `SetHtmlContent` |
| `plugins/getconzent_wix/conzent_wix.js` | Two endpoints; injects the tag from JS |
| `README.md`, `docs/custom-domain.md` | Install docs |
| `knowledge-base/articles/20-sites/install-script.md` | End-user help |
| `knowledge-base/articles/90-plugins/blogger.md` | The same default written without `<`, so that it is valid XML |
| `www/templates/help-installation.html.twig`, `www/templates/base.html.twig` | Marketing site |
| `www/content/pages*/integrations/index.md`, `www/content/pages*/docs/custom-domain.md` | + localized copies |
| `docker/testsite/*.html` | Local E2E fixtures. Loader tag alone, on purpose: they test what the loader does by itself |
| `docs/js-api.md` | Developer API doc references the embed |
| `docs/csp.md` | CSP variant of the snippet (nonce attributes) |
| `sdk/src/index.ts` | `loadConzent()` injects the loader tag programmatically, without the inline default |
