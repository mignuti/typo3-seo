# Changelog – Mignuti SEO (TYPO3)

## 1.4.1 – 2026-12-06

- Licence card: keys without expiry date (unlimited licences) show „Pro active – without expiry date“ instead of an empty date.
- LICENSE contains the full text of the GNU GPL v2 (was a short notice with a link).

## 1.4.0 – 2026-12-04

Free and Pro (WORD-167, epic WORD-166). One licence key „Mignuti SEO + GEO Pro“ for Mignuti SEO and Mignuti GEO,
checked offline (Ed25519 signature, needs PHP ext-sodium) – nothing is sent anywhere.

- **Free** without a key: the SEO traffic light with all checks, snippet preview, focus keyword and up to four more
  keyphrases (now free), page module, overview of all pages, step check, CSV export, console command.
- **Pro** with a key: detail pages of records, list editing + CSV import, redirect assistant, orphaned pages / linking
  suggestions / competing pages. Without a key these functions are switched off; data and settings stay.
- **Licence card** at the end of the module: status, licensee, domains, „valid until“; system maintainers enter or
  remove the key there (written to the extension configuration of both extensions). Also possible: extension setting
  `licenseKey` or environment variable `MIGNUTI_LICENSE_KEY`.
- Development/Testing context and staging/local hosts need no key. A key covers its domains and their subdomains; the
  request host and the base hosts of all sites are checked.
- Expiry: every licence falls back to the free version when it ends; Pro switches on again with a renewed key. Data and
  settings stay.
- Release tooling: `typo3/tools/build-ter.py` (TER ZIP with checks), `typo3/tools/publish-github.sh` (Packagist mirror).

## 1.3.0 – 2026-12-04

Three Pro functions of the epic WORD-166 (unlocking follows with WORD-167, until then on; central switches in
`Mignuti\Seo\Feature`). Run „Analyze database structure“ after the update (new tables `tx_mignutiseo_redirect_hint`,
`tx_mignutiseo_linkgraph`, new field `pages.tx_mignutiseo_keyphrases`). Rules version 1.3.0: all pages are checked
once more and get their link data.

- **Edit meta data in the list** (WORD-169, `listEditingEnabled()`): in the module „SEO-Ampel“ „Edit“ opens a row with
  SEO title, meta description, focus keyword, noindex and – with EXT:seo – Open Graph title/description, with live
  width meters (same pixel table as the page properties, including the site name affix). Saved through the DataHandler
  (page, language and field permissions, edit lock, history, caches); the page is checked again right away. Fields
  taken from the default language (noindex of translations) or without permission are read-only with a hint; detail
  pages of records stay read-only.
- **CSV import of meta data** (WORD-169): edit the CSV export (new columns at the end: SEO title, meta description,
  noindex, Open Graph title/description) and upload it again. Matched by page uid and language; a preview shows every
  change (before → new) and refused rows with the reason before anything is written. Afterwards: backup of the old
  values as CSV and „Undo import“. Only pages of the current list, only permitted fields, never overwrites values
  changed in the meantime; max. 2 MB / 5000 rows; UTF-8 or Windows-1252, separator ; , or tab.
- The module is now available in workspaces: changes are saved as workspace versions; traffic light and checks still
  show the live pages.
- **Redirect assistant** (WORD-170, `redirectAssistantEnabled()`): when a page is deleted, hidden or moved to another
  site, its public addresses are remembered beforehand (all languages, subpages too when deleting, max. 200) and a
  redirect is suggested – with a target (nearest visible parent page, the page itself when moved) and the number of
  internal links pointing to it. Shown as a notification after the action, a line in the overview and a notice in the
  page module of the hidden page. *Web → SEO-Ampel → Redirects*: one click creates a core redirect (sys_redirect, 301
  by default, 302/307/308, other page or path/URL) or dismisses the suggestion. Suggestions disappear when the page is
  reachable again or a redirect exists. Slug changes stay with the core (EXT:redirects).
- **Check of existing redirects** per site (WORD-170): chains, loops, deleted or hidden target pages and paths without
  a page – database only, no requests. Requires the core extension *redirects* (`typo3/cms-redirects`, suggest);
  without it everything stays off and the view says what is missing. Live workspace only. Editors need tables (modify)
  `sys_redirect` and the excludefield `sys_redirect:target_statuscode`; without the field no status code is offered
  (the core would otherwise silently store its default 307 instead of the chosen 301).
- **More keyphrases** (WORD-171, `keyphrases()`): up to four synonyms or related search terms per page (field „More
  keyphrases / synonyms“ in the SEO tab, one per line), each checked in title, description, H1, introduction, URL and
  text – a recommendation, never a problem. **Most frequent terms** of the page in the SEO tab.
- **Internal linking** (WORD-171, `linking()`): in the SEO tab the number of incoming links („orphaned page“ notice),
  suggestions „pages that could link here“ and „link from this page to“, with „copy link“ (`t3://page?uid=…`). In the
  module lists „Orphaned pages“, „Detail pages without a link“ and „Competing pages (cannibalisation)“. Only links from
  the content count (content elements and the rendered content area of checked pages and detail pages); menus, header,
  footer, hidden pages and hidden content elements do not – also for „Detail pages without a link“. Rule based, no AI,
  no external requests.

## 1.2.0 – 2026-12-04

- **Detail pages of records** (WORD-165, Pro – unlocking follows with WORD-167, until then on): pages that one plugin
  renders for many records (study programmes, news, events) are checked one by one. Sources per site in the site
  settings (`mignutiRecordPages`): URLs from the XML sitemap (sitemap index, filters) or built from records with the
  site router (any number of arguments, also from fields of the record; preset for EXT:news). Own section in the
  backend module (group per source, filter, step check, CSV), console command, results in the new table
  `tx_mignutiseo_record` (run „Analyze database structure“ after the update). Central switch
  `Mignuti\Seo\Feature::recordPagesEnabled()`.
- Title length when only the content elements could be read and the rendered title was never seen: the site name
  (`websiteTitle`, TYPO3 default „Site: Page“) now counts.
- Rules version 1.2.0: all pages are checked once more.

## 1.1.1 – 2026-12-04

- Backend module: section „Quick start & help“ (three steps, help and support links) and a footer line „Mignuti SEO 1.1.1 · a
  product of Mignuti Media · Help & contact“ with a small logo (WORD-162). The logo is a file of the extension, links are
  plain links with UTM parameters – nothing is loaded from or sent to third parties.

## 1.1.0 – 2026-12-04

Audit for bugs, performance and SEO rules (WORD-152). All pages are checked again once (rules version in the page
state).

- Page module: never waits for a check any more. An outdated traffic light is shown as „checking again“ and renewed
  in the background (AJAX route `mignuti_seo_box`); pages that are not rated get no box and no check.
- Overview module: page states of all listed pages with one query instead of two per page (612 pages: 1.05 s → 0.5 s).
- Fix: titles and descriptions with „&amp;“ or other entities were decoded twice – the site name suffix of the
  rendered title was then not found and the title length too short.
- Fix: site base without host (`base: /`) – the page is fetched from the backend host instead of always falling back
  to the content elements; base paths (`/en/`) are no longer doubled.
- Fix: workspace drafts no longer count as duplicate titles / descriptions / keywords and draft content no longer counts
  in the fallback, the overview or the console command.
- Preview header valid one to two minutes instead of 10–20 (replay), scheduled pages (start time in the future) are
  rendered as well.
- Overview: the selected page must be inside the editor's web mounts (in addition to the core module check).
- SEO rules:
  - Title width 600 px (Google desktop, as Yoast); too many characters but within the width is only a point to improve.
  - No own SEO title is only a note when the page title already fits; otherwise editors copied the page title.
  - Focus keyword: umlaut / ß variants match (Füße = Fuesse), function words of a keyphrase need not appear (also in
    the URL).
  - Passive voice: future tense with ge- infinitives („wird gehen“) and adjectives („wird berühmt“) no longer count;
    participles with prefixes („eingereicht“, „verändert“) and „worden“ do.
  - Pages with noindex are no duplicates.
  - Only the content elements could be read: a missing H1 is a note (the template may output it), not a problem.
  - Emoji and other wide characters count one em in the pixel width (preview and check).

## 1.0.0 – 2026-12-03

First release (WORD-152).

- SEO traffic light with score, grouped checks and hints in the page properties (tab SEO), live Google snippet preview
  (desktop / mobile, pixel widths) with re-check while typing.
- Box in the page module, module Web → SEO-Ampel (filter, step-wise check, CSV export), console command
  `mignuti-seo:analyze` (schedulable).
- Analysis of the rendered page (signed preview fetch, also hidden pages), fallback to content element records.
- Checks: title / description length (characters and pixels) and uniqueness, focus keyword (title, description, URL,
  H1, introduction, density, uniqueness), H1, heading levels, text length, image alternative texts, internal /
  external links, link texts, URL (length, characters, filler words), noindex / nofollow / canonical, Open Graph,
  readability (Flesch-Amstad, long sentences, passive voice).
- Thresholds via site settings `mignutiSeo.*`, TypoScript constants `plugin.tx_mignutiseo.*` (also from a site package
  via `@import`) or the site set `mignuti/seo` (TYPO3 13+). German and English labels.
- Tested on TYPO3 12.4 (classic), 13.4 and 14.3 (composer).
