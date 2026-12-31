---
id: account.billing
title: Billing and subscription
area: Account
knowledgebase: Account
url: /billing
menu_path: Account > Billing
edition: [cloud]
audience: [customer, agency]
plan: any
tags: [billing, subscription, plan, upgrade, invoice, stripe, cancel, trial, pricing, vat]
related: [platform.editions, sites.list, account.profile, agency.customers]
source_files:
  - src/Modules/Billing/templates/billing.html.twig
  - src/Modules/Billing/config/routes.php
  - config/pricing.json
  - templates/components/pricing_table.html.twig
questions:
  - How do I upgrade my plan?
  - How much does Conzent cost?
  - How do I cancel my subscription?
  - Where do I download my invoices?
  - Why are my sites suspended?
  - Is there a pageview limit?
  - Is there a free trial?
  - Is there a free plan?
  - What happens to my banner if my subscription ends?
  - What happens to my consent logs on the free plan?
  - How do I add my VAT number to invoices?
  - What is the difference between the two plans?
---

# Billing and subscription

## Where to find it

**Account → Billing** in the sidebar, or the account menu in the top bar. URL: `/billing`.

> **Cloud only.** Self-hosted installs have no billing — the page is not registered and the
> menu entry is hidden. See Knowledgebase: Platform - Document: editions.md.

## What it does

Shows your current plan, lets you subscribe or change plan through Stripe Checkout, opens the
Stripe customer portal for payment methods, and lists your invoices and payment history.

## Page sections

| Section | What it shows |
|---|---|
| Current Plan | Plan name and billing cycle, or **Free** (one domain) when there is no subscription |
| Actions | **Manage Payment / Billing Portal** (opens Stripe), **Cancel Subscription** |
| Pricing table | The free tier, then plan cards with the site-count slider, monthly/yearly toggle, and Subscribe buttons |
| Invoices | Invoice number, Date, Amount, Status, plus links to view online and download the PDF |
| Payment history | Date, Description, Type |
| Migrate | Shown when a legacy subscription can be moved across (`/billing/migrate`) |

## The free plan

Every account without a paid subscription is on the free plan. It is limited by domains, never by
visitors: **one domain, no page view limit, no time limit.** A second domain needs a paid plan.

| | Free | Paid |
|---|---|---|
| Domains | 1 | as many as you pay for |
| Page views | no limit | no limit |
| Banner, blocking until consent, GDPR / ePrivacy, geolocation | yes | yes |
| CCPA/CPRA and the other privacy laws | no | yes |
| Google Consent Mode v2 | basic mode (Google tags wait for consent) | basic and advanced mode |
| IAB TCF v2.4 | no | yes |
| IAB GPP for 16 US states | no | yes |
| Banner languages | 2 | 86 |
| Cookie scan | 50 pages | full site |
| Consent logs | last 30 days | 12 months, CSV export, audit log |
| "Powered by Conzent" line | shown | removable, with full design control |
| Revenue impact | consent rate and EU share | the full view |
| Agency dashboard | no | yes |

**Your banner never stops because of billing.** If a subscription is cancelled, a payment fails
or a trial ends, the account moves to the free plan: your first domain keeps its banner, with the
free plan's features. Any further domains are paused (shown as **Plan limit**) until you choose a
paid plan again. Settings you made on a paid plan are kept: advanced mode, TCF and extra languages
are simply not served on the free plan, and come back when you upgrade.

**Consent logs on the free plan.** The free plan shows the last 30 days. Older logs are locked,
not deleted: choose a paid plan within 90 days and they all come back. After 90 days on the free
plan, logs that have been locked for 90 days are removed, once a day. The 90 days count from the
day the site was first seen on the free plan, and start again if you upgrade and later return to
the free plan. Consent log export (CSV) needs a paid plan.

## Plans

Two plans, both priced **per site per month**, with the per-site price falling as the site count
rises. Paid plans start with a **14-day trial**. It begins at checkout and needs a card. The free
plan needs no card and has no end date.

| | Small Businesses | Agencies and E-commerce |
|---|---|---|
| From | €7 / site / month | €30 / site / month |
| At 200+ sites | €2 / site / month | €5 / site / month |
| Pageviews per month | Unlimited | Unlimited |
| Banner languages | 2 | Unlimited |
| Banner layouts | 2 | Unlimited |
| Privacy frameworks | 2 | Unlimited |
| Custom layouts | No | Unlimited |
| Remove "Powered by Conzent" | No | Yes |

Both plans include: GDPR / ePrivacy / CCPA-CPRA compliance, LGPD / POPIA and other global
frameworks, compliance checklist, audit logging, consent logging and renewal, the revenue impact
dashboard, Google Consent Mode v2, IAB TCF 2.4, IAB GPP for 16 US states,
Microsoft Clarity and Amazon consent signals,
cookie blocking before consent, automatic monthly scans, YouTube and embed blocking, 52
pre-translated languages with geo targeting, subdomain consent management, Global Privacy Control
(GPC) and "Do Not Sell" for US visitors, agency dashboard, EU server location, and 24/7 support.

IAB GPP is off until you turn it on for a site. It passes a visitor's choice on to ad tags; it does
not make a site compliant by itself. See Knowledgebase: Banner - Document: banner-advanced.md.

Yearly billing is charged at the yearly rate shown in the pricing table (a discount on monthly).

## Why sites get suspended

The **Status** column on `/sites` shows a reason under any suspended site:

| Reason | Meaning | Fix |
|---|---|---|
| No subscription | Imported from the old platform without a plan | Enable one domain on the free plan, or subscribe |
| Plan limit | More sites than the plan covers (on the free plan: more than one) | Upgrade, or disable/delete a site to free a slot |
| Subscription ended | A previous subscription lapsed (before the free plan existed) | Enable one domain on the free plan, or resubscribe |

Suspended sites stop serving a banner. Configuration and consent history are kept.

## No pageview limit

No plan has a pageview limit, and there is no charge per visitor. The banner keeps running
however much traffic a domain gets.

The Small Businesses plan used to include 100,000 pageviews per domain per month, with larger
steps for sale. That limit is gone for everyone on the plan, at the same price. There is nothing
to switch on.

## How to change plan

1. Open **Account → Billing**.
2. Set the site-count slider to the number of sites you need, and pick monthly or yearly.
3. Click **Subscribe** on the plan you want — this opens Stripe Checkout.
4. Complete payment. Suspended sites reactivate automatically once the subscription is active.

## Existing customers keep their price

If you already have a subscription, your plan and price stay as they are for as long as you
stay subscribed. That includes plans moved over from the old platform, the per-site plans,
lifetime and comped accounts. Domains you add are priced on your own plan.

The new price table is for new signups and for accounts with no subscription (an expired trial
included). If you are subscribed, a change is possible only if it costs at least what you pay a
month now. More domains or more features are fine. A change that would cost less is not offered.
If you ask for one anyway, the page says: *Your current plan is already the better price for
your domains.*

If you cancel and the subscription ends, the account has no subscription. A new subscription
after that is on the new price table.

## How to cancel

1. **Account → Billing** → **Cancel Subscription**.
2. Confirm in the modal (**Keep Subscription** backs out).

Cancellation runs to the end of the paid period. After that the account moves to the free plan:
the first domain keeps its banner, further domains move to **Suspended — plan limit**. Data is
retained.

## Common questions

**Where are my invoices?**
The Invoices table on this page — view online or download the PDF. Both open Stripe-hosted
documents.

**How do I get my VAT number on the invoice?**
Set it on **Account → Profile** under Company Information before the next invoice is issued.

**I upgraded but my sites are still suspended.**
Reload `/sites`. If a site is still suspended, check it is not a second reason — for example
enough sites exist to still exceed the new limit. Reactivating is per site via the **Enable**
button.

**Is there a free plan?**
Yes: one domain with no page view limit, for as long as you like (see **The free plan** above).
Paid plans start with a 14-day trial. It begins at checkout and needs a card. The free plan needs
no card and has no end date. For unlimited free use on your own servers, self-host:
Conzent OCI is Apache 2.0.

**Can I change my payment card?**
**Manage Payment / Billing Portal** opens Stripe's portal, where cards, addresses and receipts
are managed.

**I am an agency — how does customer billing work?**
Agency plans cover the sites you manage. Customer accounts you create do not need their own
subscription. See Knowledgebase: Growth - Document: agency.md.

## Related

- Knowledgebase: Platform - Document: editions.md — what plan limits gate
- Knowledgebase: Sites - Document: sites-list.md — suspended-site statuses
- Knowledgebase: Account - Document: profile.md — VAT and billing address
