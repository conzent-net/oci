# Conzent JavaScript API

`window.Conzent` is the supported integration surface for reading consent
state and reacting to consent changes from your own code. It is a frozen
object, available as soon as the consent bundle has loaded.

The lowercase `window.conzent` namespace is **internal** — do not touch it.

## Waiting for the API

The bundle loads asynchronously behind the embed snippet. Either use the
`@getconzent/consent` npm package (`loadConzent()` resolves when the API is
ready), or listen for the load event:

```js
if (window.Conzent) {
  ready(window.Conzent);
} else {
  document.addEventListener('conzentck_cookie_banner_load', function () {
    ready(window.Conzent);
  });
}
```

## Methods

| Method | Returns | Description |
|---|---|---|
| `Conzent.isAccepted()` | `boolean` | Whether the visitor has made a consent choice. |
| `Conzent.getPreferences()` | `string[] \| null` | Granted category slugs (e.g. `["necessary","analytics"]`), `null` before a choice. |
| `Conzent.isPreferenceAccepted(slug)` | `boolean` | Whether one category is granted. |
| `Conzent.getConsent()` | `object` | Full consent payload — see below. |
| `Conzent.getStorageStatus()` | `string \| null` | Whether the latest consent choice is in the consent log: `"pending"`, `"stored"`, `"not_stored"`, or `null` before any choice on this browser. See [Storage acknowledgement](#storage-acknowledgement). |
| `Conzent.reinit()` | — | Reopens the consent banner. |
| `Conzent.on(event, cb)` | — | Subscribe to a consent event. `cb(detail, event)`. |
| `Conzent.off(event, cb)` | — | Unsubscribe the exact callback passed to `on`. |
| `Conzent.version` | `string` | Bundle version. |

`window.revisitCnzConsent()` (long-standing global) reopens the preference
center and remains supported.

### getConsent()

```js
{
  necessary: true,
  functional: false,
  analytics: true,
  marketing: false,       // documented name
  advertisement: false,   // deprecated alias of marketing — kept for
                          // deployed integrations, always identical
  preferences: false,
  performance: false,
  unclassified: false,
  meta: "revoke"          // Meta pixel state: "grant" | "revoke"
}
```

## Events

Subscribe via `Conzent.on(name, cb)` or
`document.addEventListener('conzent:' + name, e => e.detail)`.

| Event | Detail | Fires when |
|---|---|---|
| `banner_shown` | `{}` | The consent banner becomes visible. |
| `consent_saved` | `{action, categories}` | The visitor saves a choice. `action` is `accept_all`, `reject_all` or `save_preferences`; `categories` is the granted slug array. |
| `consent_stored` | `{id, occurred_at}` | The server confirms the latest consent choice is in the consent log. `id` is the client event id, `occurred_at` the Unix time (seconds) of the choice. Fires at most once per choice, possibly on a later page if the visitor was offline. |
| `preference_center_opened` | `{}` | The preference center opens. |
| `preference_center_closed` | `{}` | The preference center closes. |

Legacy events keep firing and stay supported:

| Event | Detail |
|---|---|
| `conzentck_cookie_banner_load` | `getConsent()` payload, on load when consent exists |
| `conzentck_consent_update` | `getConsent()` payload, on every consent save. With `gpc: true` it comes once per page without a click: the visitor is opted out by their browser's Global Privacy Control signal (sites with `us_opt_out` on). That signal stores no choice, so the cookies below stay unset; on your server, read the `Sec-GPC: 1` request header. |

## Storage acknowledgement

`consent_saved` fires the moment the visitor chooses; it says nothing about
the server. `consent_stored` and `getStorageStatus()` say whether that choice
reached the consent log:

| Status | Meaning |
|---|---|
| `null` | No consent choice recorded on this browser yet. |
| `"pending"` | The choice is queued and has no answer yet (sending, offline, or a temporary error: 404, 408, 425, 429 or 5xx, which includes a failed database write). The queue sends it again, for up to 30 days. |
| `"stored"` | The server answered `stored: true`: the record was written, or was already written (a replay of the same event). `consent_stored` fired. |
| `"not_stored"` | The server answered, but did not store it: the site key was unknown or inactive, the site has consent logging turned off, or the request was refused with another 4xx. No event fires. |

The answer comes from `POST /api/v1/consent`, which returns
`{"status": "ok" | "ignored", "stored": true | false}` with status 200, or
`{"status": "error", "stored": false}` with status 503 when the record could
not be written.
Only the latest choice is tracked; a newer choice resets the status to
`"pending"`. The status is kept in `localStorage` under `cnzConsentStorage`
(in memory where storage is blocked).

```js
Conzent.on('consent_stored', function (detail) {
  // e.g. let your own analytics start only once consent is on record
});
```

## Cookie contract — STABLE

These two first-party cookies are a stable, documented contract. Server-side
code (and the `@getconzent/consent` SDK) may read them; changes follow a
deprecation policy, never a silent break.

| Cookie | Value | Lifetime |
|---|---|---|
| `conzentConsent` | the string `"true"` once any consent choice exists | consent expiration setting (default 12 months) |
| `conzentConsentPrefs` | `encodeURIComponent(JSON.stringify([...slugs]))` — the granted category slugs | same |

A choice made on a US banner can also carry the word `us_choice`. It is not a
category; test for the slugs you need and ignore the rest.

Example server-side read (PHP):

```php
$granted = isset($_COOKIE['conzentConsentPrefs'])
    ? json_decode(urldecode($_COOKIE['conzentConsentPrefs']), true)
    : [];
$analyticsAllowed = in_array('analytics', $granted ?? [], true);
```

## IAB TCF

On TCF-enabled sites the standard `__tcfapi` command surface is available
per the IAB spec — use it for vendor-level signals; `window.Conzent` covers
the category level.

## See also

- `docs/embed-snippet.md` — the install snippet (canonical source)
- `docs/csp.md` — running under a strict Content-Security-Policy
- `@getconzent/consent` on npm — typed loader + React/Next.js bindings
