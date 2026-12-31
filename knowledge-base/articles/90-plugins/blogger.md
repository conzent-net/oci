---
id: plugins.blogger
title: Blogger — install in the theme
area: Plugins
knowledgebase: Plugins
url: /sites
menu_path: (Blogger) Theme > Edit HTML
edition: [cloud, self-hosted]
audience: [customer, agency, admin]
plan: any
tags: [blogger, blogspot, theme, edit-html, xml, snippet, google-tag, gtag, tag-manager, website-key, install]
related: [sites.install-script, plugins.overview, compliance.google-consent-mode, compliance.diagnostics]
source_files:
  - docs/embed-snippet.md
questions:
  - How do I install Conzent on Blogger?
  - Can I use Conzent on a blogspot.com blog?
  - Why does Blogger refuse the Conzent snippet?
  - Can I paste the snippet in a Blogger gadget?
  - Where do I put the Google tag in a Blogger theme?
---

# Blogger — install in the theme

> Download a backup of your theme before you change it.

## Where to find it

**Blogger → Theme → the arrow next to Customize → Edit HTML.**

There is no Conzent plugin for Blogger. You paste two tags in the theme, once, and they run on every
page of the blog.

## Why Blogger needs its own version

A Blogger theme is XML, which is stricter than HTML. Three things that are normal on a web page can
be refused when you save the theme:

| In the code | In an XML theme |
|---|---|
| `<` inside a script | Refused. The snippet from the Conzent dashboard has one |
| An attribute without a value, such as `async` | Refused. Google's own tag has one |
| A bare `&` | Refused. Google Tag Manager's code has one |

The version below has none of them. It does the same as the snippet on the dashboard: the first tag
starts Google's tags as denied, also when Conzent cannot be reached, and the second loads Conzent.

## The code

```html
<script>(function(n){function g(){var a=arguments;n.forEach(function(d){(window[d]=window[d]||[]).push(a)})}g("consent","default",{ad_storage:"denied",ad_user_data:"denied",ad_personalization:"denied",analytics_storage:"denied",functionality_storage:"denied",personalization_storage:"denied",security_storage:"granted",wait_for_update:500})})(["dataLayer"]);</script>
<script src="https://app.getconzent.com/c/consent.js" data-key="YOUR_WEBSITE_KEY"></script>
```

Replace `YOUR_WEBSITE_KEY` with the key from **General → Sites** in Conzent. On a self-hosted
installation, also replace `https://app.getconzent.com` with your own address.

## How to install it

1. In Blogger, open **Theme**. Choose **Backup** in the menu next to **Customize** and save the file.
2. In the same menu, choose **Edit HTML**.
3. Find `<head>` near the top. It can have more text inside the tag, such as `<head expr:dir='…'>`.
4. Paste the two Conzent tags on a new line directly after it, before everything else in the head.
5. If the theme has a Google tag, it must stand **below** the Conzent tags. See the next section.
6. Save the theme.
7. Open the blog in a private window. The banner shows, and in Conzent **Compliance → Diagnostics**
   says that Conzent loads before Google's tags.

Use the theme editor, **not** an HTML/JavaScript gadget. The gadget editor changes the quotes in
pasted code, which breaks the script, and a gadget sits in the page body, after Google's tags.

## The Google tag below it

Google's tag as Google gives it has `async` without a value. Write `async="async"`:

```html
<script async="async" src="https://www.googletagmanager.com/gtag/js?id=G-XXXXXXXXXX"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
  gtag('config', 'G-XXXXXXXXXX');
</script>
```

For Google Tag Manager, put `//<![CDATA[` on its own line after `<script>` and `//]]>` on its own
line before `</script>`. The code between them stays as Google gives it.

If you gave Blogger your Analytics ID under **Settings**, Blogger adds the Google tag itself, where the
theme says so. Look for `all-head-content` and `google-analytics` in the theme: the Conzent tags must
stand above those lines too.

## Common questions

**Blogger says there is an error when I save the theme.**
Most likely the snippet from the Conzent dashboard was pasted instead of the one above, or the
Google tag still has `async` without a value. The message usually names the line.

**Can I leave out the first tag?**
Yes. The Conzent tag alone is a correct install and sets the same default itself. The first tag is
for the page view where Conzent cannot be reached.

**Does it work on a blogspot.com address?**
The code is the same as on your own domain. Add the address of the blog as the site's domain in
Conzent.

**The banner does not show.**
Check that the key is right and that both tags are in the theme that is in use, then test in a
private window. See Knowledgebase: Sites - Document: install-script.md.

## Related

- Knowledgebase: Sites - Document: install-script.md — the snippet for every other platform
- Knowledgebase: Compliance - Document: google-consent-mode.md — what the consent default does
- Knowledgebase: Compliance - Document: diagnostics.md — checking the load order
- Knowledgebase: Plugins - Document: overview.md — all platforms
