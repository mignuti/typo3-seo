# Mignuti SEO (TYPO3 extension `mignuti_seo`)

SEO traffic light for editors, TYPO3 12.4 – 14.3 (PHP 8.1+). Complements the core extension `seo` and uses its fields
(`seo_title`, `description`, `no_index`, `no_follow`, `canonical_link`, `og_*`) – nothing is duplicated.

- **Page properties, tab SEO:** traffic light (red / yellow / green, always with symbol and text, score 0–100), Google
  snippet preview for desktop and mobile that updates while typing (title and description cut off at the pixel width
  of Google's result page, Arial metrics), width meters, and all checks grouped with a concrete hint per open point.
  Field changes are re-checked on the fly (AJAX, ~0.7 s after the last keystroke).
- **Page module:** a box above the content with the traffic light, the most important open points and links to the
  page properties and the overview. Renewed automatically when the page or its content changed.
- **Module Web → SEO-Ampel:** all pages (and translations) below the selected page with traffic light, score, open
  points, focus keyword, words / Flesch; filter by status, language and text; check new and changed pages or all pages
  (in steps of ~20 s); CSV export (no formulas).
- **Console / scheduler:** `typo3 mignuti-seo:analyze [site] [--page=uid] [--all] [--details]`.
- **Field:** „Fokus-Keyword“ (optional) and „Seite nicht bewerten“ (imprint, privacy, thank-you pages).

## What is checked

The rendered page as visitors see it: the extension fetches the page from its own TYPO3 (signed header, HMAC with the
encryption key, bound to the URL path and valid one to two minutes). With that header hidden and scheduled pages and
content are rendered like a backend preview, outside the page cache – an editor can check a page before publishing it.
Workspace drafts are not checked (live version only). With a site base without host (`base: /`) the page is fetched
from the host the backend is called with; on the console set `frontendBaseUrl`. Headings,
text, images and links count only inside the content area (`contentSelector`, default `<main>`); the number of H1 is
counted on the whole page. If the frontend cannot be reached (Basic Auth, access restriction, error), the content
elements are read from the database instead (note in the form).

| Group | Checks |
|---|---|
| Title and description | own SEO title, title length in characters **and** pixels (incl. site name suffix taken from the rendered `<title>`), unique in the site, description present / length / pixels / unique, automatic description |
| Focus keyword | in title, description, URL, H1, first 100 words, density, used on another page |
| Content and structure | exactly one H1, heading levels not skipped, empty headings, subheadings in long texts, text length |
| Images and links | alternative texts, internal links, external links, meaningless link texts („hier“, „mehr“) |
| URL, indexing, social | URL length, umlauts / capitals / special characters, filler words, noindex (field and rendered), nofollow, canonical (other page, conflict with noindex, rendered canonical differs), Open Graph image and title |
| Readability | Flesch reading ease (German: Amstad; English: Flesch), share of long sentences, share of passive sentences |

Traffic light: weighted score (good = 1, improvement = 0.5, problem = 0; notes do not count). Green from `scoreGood`,
yellow from `scoreOk` – but green only without problems and red with three or more problems.

No external requests: the analysis runs on the server, the preview in the browser. Nothing is sent to Mignuti or
Google. Results are stored in `tx_mignutiseo_result` (one row per page record), extracted page content in the cache
`mignuti_seo` (file backend, group `pages`).

## Installation

```bash
composer require mignuti/typo3-seo
vendor/bin/typo3 extension:setup        # tables / fields
```

Classic mode: copy to `typo3conf/ext/mignuti_seo`, activate in the extension manager, run the database compare.
Editors need the fields `pages:tx_mignutiseo_keyword` / `tx_mignutiseo_skip` (exclude fields) and the module
`web_mignutiseo` in their backend group. The traffic light itself is shown to everyone who can edit the page.

## Settings (thresholds)

Order: defaults ← site settings `mignutiSeo.*` ← TypoScript constants `plugin.tx_mignutiseo.*` (constants of the root
page, also from a site package via `@import` and with conditions – computed without HTTP). TYPO3 13+: the site set
`mignuti/seo` adds the values to the site settings editor (optional, not required).

```yaml
# config/sites/<site>/settings.yaml
mignutiSeo:
  minWords: 250
  contentSelector: 'main, #content'
```

```typoscript
# constants
plugin.tx_mignutiseo.titleMaxChars = 65
```

| Setting | Default | Meaning |
|---|---|---|
| `titleMinChars` | 30 | Title: minimum characters |
| `titleMaxChars` | 60 | Title: maximum characters |
| `titleMaxPixels` | 600 | Title: maximum width in pixels |
| `descriptionMinChars` | 120 | Description: minimum characters |
| `descriptionMaxChars` | 160 | Description: maximum characters |
| `descriptionMaxPixels` | 920 | Description: maximum pixels (desktop) |
| `descriptionMaxPixelsMobile` | 680 | Description: maximum pixels (mobile preview) |
| `requireKeyword` | 0 | Focus keyword required (1 = missing keyword is a problem) |
| `keywordDensityMin` / `Max` | 0.5 / 3.0 | Keyword density in percent |
| `introWords` | 100 | "Introduction" = first N words |
| `minWords` | 300 | Minimum words |
| `contentSelector` | `main` | Content area: `main`, `#id`, `.class`, `tag.class`, `[role=main]`, several comma-separated |
| `minInternalLinks` | 1 | Minimum internal links |
| `minExternalLinks` | 0 | Minimum external links (0 = note only) |
| `requireOgImage` | 1 | Open Graph image expected |
| `slugMaxChars` | 75 | Maximum URL length |
| `stopwords` | der,die,das,… | Filler words in the URL |
| `fleschGood` / `fleschOk` | 50 / 30 | Flesch thresholds |
| `maxSentenceWords` | 20 | Long sentence = more than N words |
| `longSentenceShare` | 25 | Maximum share of long sentences (%) |
| `passiveShare` | 15 | Maximum share of passive sentences (%) |
| `scoreGood` / `scoreOk` | 75 / 50 | Traffic light thresholds |
| `doktypes` | 1 | Rated page types |

Extension configuration (Admin Tools → Settings → Extension Configuration): `frontendBaseUrl` (internal address for
fetching pages, e.g. `http://localhost` behind a proxy; the site host is sent as `Host`), `httpAuth` (`user:password`
for staging servers behind Basic Auth), `fetchTimeout`, `verifyTls`.

## Detail pages of records (Pro)

Plugin pages with a route enhancer (study programmes, news, events …) are one page record but many URLs. Configure
them per site and the module lists them below the pages – one group per source, with traffic light, open points,
filter, step check and CSV export; `mignuti-seo:analyze` checks them too (`--no-records` skips them). Everything comes
from the rendered detail page (title, description, headings, text, links, robots, canonical); there is no fallback to
content elements and no focus keyword. Duplicate titles / descriptions are compared among the detail pages of the site.
Title, description and text are maintained in the record or the plugin template – the module says so and links the
record (records source) or the page.

```yaml
# config/sites/<site>/settings.yaml (TYPO3 12–14; in TYPO3 12 also possible under "settings:" in config.yaml)
mignutiRecordPages:
  # a) URLs from the XML sitemap – robust for routes with several arguments (city + course + focus …)
  - key: courses
    label: Study programmes
    source: sitemap
    sitemap: /sitemap.xml                # optional; default /sitemap.xml, then /?type=1533906435
    sitemapFilter: university_courses    # only child sitemaps whose URL contains this (list allowed)
    include: /studienfinder/             # optional: URL must contain this (list allowed); exclude: likewise
    detailPage: 8                        # optional: the plugin page – rows then also appear there in the module
  # b) URLs built from records with the site router
  - key: news
    preset: news                         # EXT:news: table, arguments, title/teaser fields
    detailPage: 12
    storagePid: 7
  - key: events
    source: records
    table: tx_myext_domain_model_event
    detailPage: 40
    arguments: { 'tx_myext_pi1[event]': '{uid}', 'tx_myext_pi1[city]': '{city}' }   # {field} of the record; {uid} = default-language uid
    titleField: title
    descriptionField: teaser
    storagePid: 41
    limit: 1000                          # per language, default 1000
```
Each URL is listed once (the first source that has it wins). `seo: false` / `geo: false` leaves a source out of one
extension; `mignutiSeo.recordPages` / `mignutiGeo.recordPages` replace the list for one extension. Records sources
respect hidden / start / end time / access groups / workspaces; translations get their language (`{uid}` is the uid of
the default-language record, `{_localizedUid}` the translation's own uid).

Pro function: switched in one place, `Mignuti\Seo\Feature::recordPagesEnabled()` – the licence
check follows with WORD-167; until then it is on.

## Licence: Free and Pro

**Free** (TER / Packagist, no key): the SEO traffic light with all checks, Google snippet preview, focus keyword and up to four more keyphrases, page module summary, overview of all pages with step check and CSV export, console command.

**Mignuti SEO + GEO Pro** (one key for both extensions): detail pages of records (SEO + GEO), list editing of meta data
with CSV import, redirect assistant, orphaned pages / linking suggestions / competing pages, GEO traffic light per page,
statistics of AI crawlers and AI assistant visits. Prices (net plus VAT): 119 € per website and year (all domains of that one website, e.g. one per language),
agency 499 € per year for up to 25 instances.

- **Key:** *Admin Tools/System → Settings → Extension Configuration → mignuti_seo or mignuti_geo → licenseKey* (one is
  enough, both extensions read either), the licence card at the end of the modules (system maintainers), or the
  environment variable `MIGNUTI_LICENSE_KEY` (wins; useful for deployments).
- **Offline check:** the key `MIGP1-<payload>.<signature>` is an Ed25519-signed JSON (customer, type site / agency /
  customer / trial, domains, expiry). Nothing is sent to Mignuti Media; PHP `ext-sodium` is needed (standard in PHP).
- **Domains:** a key for `example.org` covers `www.example.org` and all subdomains. Checked are the current request
  host and the base hosts of all sites – the backend may run on another host. Agency keys are not bound to a domain.
- **Free without a key:** Application Context Development/Testing and local/staging hosts (`localhost`, `*.local`,
  `*.test`, `*.ddev.site`, `staging.*`, `stage.*`, `dev.*`, `*.qat.*`, `*.uat.*`, `preview.*` …). Private IP addresses
  are not treated as staging.
- **Expiry:** when a licence (site, agency, customer or 30-day trial) ends, the extensions fall back to the free
  version – they keep running, only the Pro functions switch off until the key is renewed. Data and settings are
  never deleted.
- Central switches: `Classes/Feature.php`; licence logic `Classes/License/License.php` (source in EXT:mignuti_seo,
  copied to EXT:mignuti_geo by `python typo3/tools/sync-license.py`).
- Issuing keys (Mignuti Media only): `php typo3/tools/license/mignuti-license.php issue …` – private key and register
  outside the repository.

## Pro functions

Switched in one place, `Classes/Feature.php` (`recordPagesEnabled()`, `listEditingEnabled()`,
`redirectAssistantEnabled()`, `linking()`; `keyphrases()` is free).

- **Edit meta data in the list + CSV import** (module „SEO-Ampel“, column „Meta data“): SEO title, description, focus
  keyword, noindex, Open Graph title/description; CSV export → edit → import with preview, backup and undo. Editors
  need what they need in the page properties: the module, page edit permission, the language and the fields as allowed
  excludefields (pages: seo_title, description, tx_mignutiseo_keyword, no_index, og_title, og_description); what is
  missing is shown read-only. AJAX route `ajax_mignuti_seo_meta` (token `mignuti_seo/list_edit`, header
  `X-Mignuti-Seo-Token`), classes `Backend\MetaEditor` and `Backend\MetaCsv`. In workspaces changes become workspace
  versions.
- **Redirect assistant** (needs `typo3/cms-redirects`): suggestions when a page is deleted, hidden or moved to another
  site (*Web → SEO-Ampel → Redirects*), one click creates a `sys_redirect`; check of existing redirects (chains, loops,
  dead targets). Suggestions are visible to everyone who may use the module; creating one needs write access to
  `sys_redirect` (admins, or groups with „Tables (modify)“ sys_redirect – see „Editor permissions“ below). Source host =
  host of the site language including a non-standard port (the core middleware compares that); sites without a host →
  `*`. Prepared for detail pages of records: `HintRepository::add(…, $recordTable, $recordUid)`.
- **More keyphrases and internal linking**: field `pages.tx_mignutiseo_keyphrases` (up to four, one per line), linking
  box in the SEO tab, lists „Orphaned pages“, „Detail pages without a link“, „Competing pages“ in the module. Link data
  is collected when pages are checked (module or `mignuti-seo:analyze`) and stored in `tx_mignutiseo_linkgraph`
  (normalised text, max. 60 000 characters); links of content elements are always read from `tt_content`. Links in
  records outside `tt_content` (e.g. news text) only count via the rendered page.

### Editor permissions

| Function | Backend group needs |
|---|---|
| Module „SEO-Ampel“ | module `web_mignutiseo`, web mount of the pages |
| SEO tab, list editing, CSV import | pages: modify; allowed excludefields `pages:seo_title`, `pages:description`, `pages:tx_mignutiseo_keyword`, `pages:tx_mignutiseo_keyphrases`, `pages:no_index`, `pages:og_title`, `pages:og_description` (what is missing is read-only) |
| Create redirects (assistant) | tables (modify) `sys_redirect` **and** allowed excludefield `sys_redirect:target_statuscode` – without the field the DataHandler drops the status code, so the view then offers no choice and says the installation default applies (core: 307); for removed pages 301 is right. `sys_redirect` lives on the root level (`ignoreRootLevelRestriction`), no web mount needed. Editing / deleting redirects afterwards: core module „Redirects“ (`site_redirects`). |

Tested with a non-admin group on TYPO3 12/13/14 (`redirects.sh editor <m> code|nocode`, `check-redirects-editor.cjs`).
Workspaces: list editing writes workspace versions (tested on TYPO3 12 with EXT:workspaces, `check-listedit-ws.cjs`);
the redirect assistant works in the live workspace only.

## Security

- AJAX route only for logged-in backend users who may see the page and its language, with a CSRF token of the
  backend session (header `X-Mignuti-Seo-Token`); module actions and CSV export with form tokens.
- The preview header only works with the encryption key; visitors never see hidden pages, preview renders are not
  cached and are sent with `X-Robots-Tag: noindex` and `Cache-Control: no-store`.
- Page module and overview list only pages inside the editor's web mounts; restricted editors get 403 for other pages.
- Only the own site is fetched (URL from the site configuration), no redirects followed, 3 MB limit.
- No inline scripts or styles (backend CSP).

## License

GPL-2.0-or-later · Mignuti Media, Eduard Ditler, Lahnstein · media@mignuti.com
