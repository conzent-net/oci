---
id: selfhost.configuration
title: Configuration reference (.env)
area: Self-hosting
knowledgebase: Self-Hosting
url: /
menu_path: (server) — not in the app UI
edition: [self-hosted]
audience: [admin]
plan: any
tags: [env, configuration, settings, smtp, mail, cmp-id, google-oauth, cloudflare, redis, database, openrouter, cache, consent-ip-key, retention, pseudonymization]
related: [selfhost.install, selfhost.cli, selfhost.scanner, compliance.tcf, platform.editions]
source_files:
  - .env.example
  - README.md
  - src/Shared/Service/EditionService.php
questions:
  - How do I configure SMTP for Conzent?
  - Password reset emails are not sending
  - How do I enable Sign in with Google?
  - Where do I set my CMP ID?
  - How do I enable the Auto Translate button?
  - How do I set up Cloudflare cache purging?
  - How do I disable caching for testing?
  - What environment variables does Conzent use?
  - How do I set the consent log retention period?
  - What is CONSENT_IP_KEY?
  - How do I update to v2.10.0?
  - How do I turn the US opt-out off on a self-hosted install?
---

# Configuration reference (.env)

## Where to find it

`.env` in your installation directory. Start from `.env.example`, which carries inline notes for
every setting. Restart the containers after changing it.

## What it does

Everything not configurable through the UI. This is where the edition, mail, OAuth, TCF
registration and caching behaviour are decided.

## Application

| Variable | Purpose | Notes |
|---|---|---|
| `APP_ENV` | `dev` or `production` | `production` on every server others can reach |
| `APP_DEBUG` | Verbose errors | Never `true` in production |
| `APP_SECRET` | Encryption secret | A random 64-char string. Changing it invalidates sessions |
| `APP_URL` | Your public URL | **Baked into every generated consent script.** Run `php bin/oci scripts:regenerate` after changing it |

## Database and Redis

| Variable | Purpose |
|---|---|
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | MariaDB / MySQL connection |
| `DATABASE_URL` | Full DSN alternative |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_URL` | Cache, sessions and job queue |

## Email — required for password resets

| Variable | Purpose |
|---|---|
| `MAIL_HOST` | SMTP host. **Leave it empty and outbound mail is silently skipped — password reset will not work** |
| `MAIL_PORT` | Usually 587 |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | SMTP credentials |
| `MAIL_ENCRYPTION` | `tls` typically |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | Sender identity |

Examples from `.env.example`:

| Provider | Host | Port | Encryption |
|---|---|---|---|
| Amazon SES | `email-smtp.us-east-1.amazonaws.com` | 587 | tls |
| Postmark | `smtp.postmarkapp.com` | 587 | tls |
| Local dev | `mailpit` | 1025 | *(empty)* |

Test with `php bin/oci test:email`.

## Consent log privacy

| Variable | Default | Purpose |
|---|---|---|
| `CONSENT_IP_KEY` | *(empty)* | HMAC key for pseudonymizing visitor IPs in the consent log. Generate with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Without it, IPs are truncated (v4 /24, v6 /48) instead — weaker correlation between records. Set it once and never rotate casually: a new key breaks correlation with older records |
| `CONSENT_LOG_RETENTION_DAYS` | `1095` | Days to keep consent records; older rows are purged nightly. `0` keeps them forever. Note the default **starts purging records older than 3 years** on existing installs |

## IAB TCF

| Variable | Purpose |
|---|---|
| `CMP_ID` | **Your** registered IAB CMP ID. Setting it to a valid ID enables TCF *and* switches the install into Cloud Edition behaviour. Empty or `0` = Community Edition |
| `CMP_VERSION` | Bump when you materially change your consent UI (default 3) |
| `CMP_ID_CANADA` | **Your** CMP ID from IAB Canada (2 to 4095), a separate registration. Self-hosted only. Gives visitors from Canada IAB Canada's section of the GPP string on sites with IAB TCF and GPP on. Empty = off |

The ID is encoded into every TC string you issue — it must be your own registration.

### Global Vendor List

| Variable | Default | Purpose |
|---|---|---|
| `GVL_AUTO_UPDATE` | `true` | Daily refresh between 06:00 and 08:00. `false` pins the shipped list (air-gapped) |
| `GVL_SOURCE_URL` | `https://vendor-list.consensu.org/v3/` | Must end with a slash. Change only for a mirror |
| `GVL_LANGUAGES` | *(empty = all 36)* | Comma-separated TCF language codes. All is ~1 MB per refresh |
| `GVL_UPDATE_ATP` | `true` | Also refresh Google's Additional Consent provider list |
| `GVL_ARCHIVE_KEEP` | `10` | Historical vendor-list versions to retain |

## Google OAuth

Powers "Sign in with Google" and the GTM Wizard. Create credentials in Google Cloud Console and
enable the **Tag Manager API**.

| Variable | Purpose |
|---|---|
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | OAuth client |

Authorised redirect URIs:

- `{APP_URL}/auth/google/callback` — user login
- `{APP_URL}/gtm/callback` — GTM wizard
- `{APP_URL}/app/integrations/google-ads/callback` — Revenue Impact Tier 3

## AI translation

| Variable | Purpose |
|---|---|
| `OPENROUTER_API_KEY` | Enables the **Auto Translate** button in banner content. Empty hides it |

## Cache and CDN

| Variable | Purpose |
|---|---|
| `CDN_URL` | Optional CDN prefix for consent scripts. Empty serves locally |
| `CLOUDFLARE_ZONE_ID`, `CLOUDFLARE_API_TOKEN` | Edge cache purge on script regeneration. Token needs the Cache Purge permission |
| `DISABLE_CACHE` | `true` disables every caching layer — browser, Redis, Cloudflare, minification. Useful for development, never in production |

## Scanning

| Variable | Purpose |
|---|---|
| `SCAN_QUEUE_NAME`, `SCAN_TIMEOUT` | Queue name and per-scan timeout |
| `SCANNER_API_KEY` | Shared secret between app and scanner. Must match what the scanner runs with |
| `SCANNER_URL` | Internal URL for the scanner (Docker DNS name), default `http://scanner:8300` |
| `SCANNER_CALLBACK_URL` | Where the scanner POSTs results. Defaults to `APP_URL`. For the bundled scanner use `http://nginx` to keep the round trip inside the Compose network — the default fails behind split-horizon DNS, hairpin NAT, or a proxy that blocks the loopback |
| `SCANNER_ALERT_EMAIL` | Where downtime/recovery alerts go. Falls back to `MAIL_FROM_ADDRESS` |
| `SCANNER_ALERT_FAILURES` | Consecutive failed health checks before alerting. Scheduler polls every 5 minutes |

## GeoIP

A visitor's country, and the state of a visitor in the US, come from a free city-level database file in
`var/geoip/`: `GeoLite2-City.mmdb` (MaxMind) or `dbip-city-lite.mmdb` (DB-IP City Lite). No outside
service is asked. Conzent ships neither file; each has its own licence terms. A file in
`storage/geoip/`, the earlier place, is still read, but that folder does not survive a redeploy in
Docker.

Without the file, with a broken one, or with one built more than 30 days ago, the country and the state
are unknown. So they are for the few addresses the file does not know. A banner with geo targeting then
follows its setting for a location that cannot be found, which shows the banner unless you turned that
off. A site with both the EU and the US banner shows the US banner to a visitor whose country is unknown,
EU visitors included. A US visitor whose state alone is unknown gets the strictest US law the site has
chosen. Only the two-letter codes of the country and the state, and whether the visitor is in the EU region, are sent to
the browser.

| Variable | Purpose |
|---|---|
| `MAXMIND_ACCOUNT_ID` | Account ID of your free MaxMind account |
| `MAXMIND_LICENSE_KEY` | A license key of that account |

With both set, the scheduler looks for a new GeoLite2 City file once a day, checks it and swaps it
in. After 10 days without a new file it emails `SCANNER_ALERT_EMAIL` (or `MAIL_FROM_ADDRESS`).
`php bin/oci geoip:update` does the same at once. In Docker, run it in the `scheduler` container:
only that one has the two values.

To place a file by hand in Docker, copy it into the `app` container. Its `var/` folder survives an update:

```bash
docker compose exec -u www-data app mkdir -p var/geoip
docker compose cp dbip-city-lite.mmdb app:/var/www/html/var/geoip/dbip-city-lite.mmdb
```

This product includes GeoLite Data created by MaxMind, available from
[https://www.maxmind.com](https://www.maxmind.com).

**With DB-IP City Lite** you replace the file by hand every month. Its licence (Creative Commons
Attribution 4.0) asks for a credit with a link to DB-IP.com on pages that show or use results from it.
Conzent does not add that line, so add it yourself:

```html
<a href='https://db-ip.com'>IP Geolocation by DB-IP</a>
```

IAB GPP needs the file too: while the country is unknown, `__gpp` answers "not ready" and ad tags get no
string. When only the state is unknown, a US visitor gets California's section.

## US opt-out

"Do Not Sell" and Global Privacy Control for US visitors are on by default. The setting is not in `.env`
but in the database: the row `us_opt_out` in `oci_configuration`, `1` for on and `0` for off, with scope
`global` for all sites or `site` for one. Run `php bin/oci scripts:regenerate` after a change. See
Knowledgebase: Sites - Document: frameworks.md.

## Updating to v2.10.0

The full steps are in `CHANGELOG.md`, under v2.10.0. In short, in this order:

1. Make a backup.
2. Put `MAXMIND_ACCOUNT_ID` and `MAXMIND_LICENSE_KEY` in `.env` before the update, or place a location
   file yourself. `IPREGISTRY_API_KEY` is no longer read. Without a file, a banner with geo targeting is
   shown to everyone, unless you turned that off.
3. With a Redis of your own and a named user in `REDIS_URL`: allow its `HELLO` command.
4. Run `bash scripts/update.sh`, then check that `php bin/oci migrations:status` answers
   `0 pending migrations.`
5. Fetch the location file: `docker compose exec scheduler php bin/oci geoip:update`.
6. With your own IAB Canada registration: set `CMP_ID_CANADA`, restart, and run
   `php bin/oci iab:update-vendor-list`.
7. The US opt-out is on by default from this version. To keep it off, set `us_opt_out` to `0` now.
8. Run `docker compose exec app php bin/oci scripts:regenerate`.
9. With a cache in front of Conzent, purge `/c/consent.js` there.

## Logging

| Variable | Purpose |
|---|---|
| `LOG_LEVEL` | `debug`, `info`, `warning`, `error` |
| `LOG_CHANNEL` | `stderr` for container logs |

## Legacy migration

| Variable | Purpose |
|---|---|
| `LEGACY_DATABASE_URL` | Remote legacy database for self-service account migration |
| `LEGACY_EXCLUDE_USER_IDS` | Comma-separated user IDs to exclude |
| `LEGACY_SYNC_TOKEN` | Shared token the legacy server presents when it pulls the list of migrated website keys for its redirect (Conzent Cloud only) |

## Cloud-only settings

Present in `.env.example` but only meaningful when the corresponding commercial module is
installed: `MONETIZATION_MODEL`, `PAYMENT_GATEWAY`, the `STRIPE_*` keys, `TOKEN_ENCRYPTION_KEY`,
`GOOGLE_ADS_DEVELOPER_TOKEN`, `META_APP_ID` / `META_APP_SECRET`, the `AUTOSEO_*` keys, the
`SENDMAIL_*` keys and the `ENDPOINTR_*` keys.

## Common questions

**Password reset emails are not sending.**
`MAIL_HOST` is empty — outbound mail is skipped entirely, without an error. Set SMTP and test
with `php bin/oci test:email`. Meanwhile reset passwords with `php bin/oci user:password`.

**I changed `APP_URL` and banners broke.**
`APP_URL` is baked into generated scripts. Run `php bin/oci scripts:regenerate`.

**Changes are not appearing on my sites.**
Set `DISABLE_CACHE=true` while debugging, or use **Banners → Advanced Settings → Purge &
Regenerate** per site. Remember to turn it back off.

**How do I enable TCF?**
Register with IAB Europe, then set `CMP_ID` to your assigned ID. Note this also switches the
install into Cloud Edition behaviour, which enables plan limits and billing hooks — see
Knowledgebase: Platform - Document: editions.md.

**Where is the Auto Translate button?**
It needs `OPENROUTER_API_KEY`. Without it the button is hidden.

**Do I need Cloudflare settings?**
Only if Cloudflare fronts your Conzent server and you want script regeneration to purge the edge
cache automatically.

## Related

- Knowledgebase: Self-Hosting - Document: install.md — getting it running
- Knowledgebase: Self-Hosting - Document: cli.md — the commands referenced above
- Knowledgebase: Self-Hosting - Document: scanner.md — scanner configuration in depth
- Knowledgebase: Compliance - Document: iab-tcf.md — CMP registration
