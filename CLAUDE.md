# Talea

A self-hosted website builder for small businesses and freelancers: pages, news/blog, a visual page
builder, collections, forms, bookings and a connection to language models (MCP). Plain PHP 8.5+ with its own PSR-4 autoloader
(`system/bootstrap.php`), MySQL 8 through PDO, server-rendered HTML and a little vanilla JS. Composer is used for infrastructure only
(Phinx migrations, PHPUnit); application code stays framework-free. GPL v2 or later; this is a hard fork of the Czech project Kaleta
(see `NOTICE` and `docs/DECISIONS.md`): no upstream merges, no installed base, no compatibility layers.

## Principles

- **Simplicity over abstraction.** A reasonably experienced reader must be able to follow the code. No DI containers, no ORM, no build
  step, no npm in the product. A new dependency needs a strong reason.
- **Web standards of 2026/2027, no old browsers.** CSS layers, `clamp()`, container queries, `color-mix()`/OKLCH, `:has()`, Popover API,
  `<dialog>`, `<details>`, View Transitions. Interaction without JavaScript where possible. No polyfills, no CDN, no foreign fonts
  (fonts are self-hosted).
- **What nothing emits has no style and no script.** A selector in `image/web.css` or the template CSS that no markup produces, and a
  script that looks for a `[data-…]` element nobody renders, are bugs (`tests/Unit/ScriptsTest.php` guards the scripts).
- **English everywhere.** Code, identifiers, comments, tests, docs, workflows and file names are English. Czech exists only as a
  site translation (`system/languages/cs.php`; the administration and the installer are English or German only) and in the WordPress import fixtures.
  `php tools/check-english.php` must exit 0 (a developer tool: run it locally before you commit, CI does not); a line that must keep Czech on purpose says `check-english: allow`.
- **UI text through `t('English text')`** (`Core\Language`); the English text is the dictionary key. Dictionaries: site
  `system/languages/<code>.php`, admin `admin-<code>.php`, installer `install-<code>.php`, admin scripts `image/languages/admin-<code>.js`
  (`T()`). Languages: English (source), Czech, German (formal, plus an informal `-du` overlay), Spanish, French, Italian, Polish, Slovak.
  Add translations with `tools/add-translations.py`. Form values are not translated. Default texts shown to visitors:
  `Settings::TRANSLATED_DEFAULTS`.
- **No `window.confirm()`** in the admin: use the attribute `data-confirm="text"`. **Admin CSP is `script-src 'self'`:** no inline scripts,
  no `on*=` attributes; behaviour goes into `image/admin.js` via `data-` attributes.
- **URL query parameters are English** (`preview_key`, `build`, `page`, `search`, `status`, `item` …) in links, GET forms,
  `Request::get*()`, JS and tests.
- **Time:** the zone is the setting `time_zone` (`App::applyTimezone()`); write with `date()`, compare with `NOW()`.

## Data model and database

- Tables are English with the prefix `tl_` (written `{pages}` in code, never with the prefix); columns are English; every row that is
  addressed from outside carries a UUID v4 `public_id` (`Db::PUBLIC_ID_TABLES`, filled by `Db::insert`, looked up by
  `Db::byPublicId`); the integer key stays inside the database layer. Admin URLs, MCP arguments and results, previews, webhooks and
  exports use the public id, never a row number.
- **Schema changes are Phinx migrations** in `system/database/migrations/` (timestamped, table DSL, no raw SQL unless unavoidable, no
  `COLLATE`/`CHARSET`: the collation `utf8mb4_0900_ai_ci` is set once on the database). `bin/migrate` applies them (installer, Docker
  entrypoint, tests); no migration runs on a page request. Engine: MySQL 8 (also MariaDB 11.4+, driver `mysql`), PostgreSQL 18 or SQLite (`TALEA_DB_DRIVER`). MariaDB has no row
  alias in upserts: `Db::pdo()` detects it from the server version and `Dialect\MySql(mariaDb: true)` writes `VALUES(col)` instead of `new_row.col`.
- **SQL is written portably (HF-14): the same code runs on MySQL 8 and PostgreSQL 18.** Not in product SQL: `INSERT IGNORE` / `ON DUPLICATE KEY`
  (`Db::insertIgnore()`, `insertIgnoreSelect()`, `upsert()` with `{old.col}`/`{new.col}` expressions), `IF()` / `IFNULL()` / `FIELD()` (`CASE`, `COALESCE`,
  `Dialect::listPosition()`), `GROUP_CONCAT`, `JSON_EXTRACT`, `MATCH … AGAINST` (`Dialect::groupConcat()`, `jsonExtract()`, `fulltextMatch()`), `CURDATE()`
  (`CURRENT_DATE`), `SHOW …` or `information_schema` with `DATABASE()` (`Db::columns()`, `uniqueKeys()`, `tableExists()`), `GET_LOCK` (`Db::lock()`, which scopes the name by the database: add the table prefix for a per-site lock), `"text"` for strings.
  Boolean columns: `= TRUE` / `= FALSE`, `SUM(CASE WHEN … THEN 1 ELSE 0 END)`, and `TRUE`/`FALSE` or a parameter in `INSERT`s; fetched booleans are 1/0 on both
  engines (`Core\PgStatement`). `INTERVAL 5 DAY` and `INTERVAL ? HOUR` are fine (`Postgres::rewrite()` turns them into PostgreSQL syntax). User-facing `LIKE` goes through
  `Dialect::likeInsensitive()`; NULL ordering that shows is made explicit (`col IS NULL, col`). Schema differences live in `Core\MigrationSupport`.
  `php tools/sql-dialect-scan.php` lists MySQL-only SQL outside `Core\Dialect`; it must report 0 lines (run it locally before you commit, CI does not). SQL that a site test writes
  (`Site::value/rows/exec`) is translated for PostgreSQL by `tests/Site/Support/TestSql.php`. Run the site suite on both: `TALEA_TEST_DB_DRIVER=pgsql
  vendor/bin/paratest --testsuite site`; `composer test:pg` runs the integration suite on PostgreSQL. Design, decisions and differences met: `docs/specs/postgres.md`.
- **SQLite** (`TALEA_DB_DRIVER=sqlite`, installer "SQLite"; one file `storage/database/talea.sqlite`, no server, one writer: small sites, demos) runs the same SQL through
  `Core\Dialect\Sqlite`: `rewrite()` turns `NOW() - INTERVAL 5 DAY` into `datetime()`, adds `ESCAPE '\'` to `LIKE`, drops `FOR UPDATE`; `connect()` registers PHP functions
  (`NOW()` in PHP's zone, `CONCAT`, folding for `likeInsensitive()`, the full-text match, an ordered `GROUP_CONCAT`). The image's SQLite is 3.40: nothing newer in SQL.
  An `UPDATE`/`DELETE` alias takes `AS`. Lookup columns are `COLLATE NOCASE` (A–Z only). `composer test:sqlite` runs the integration and site suites; `docs/specs/sqlite.md`.
- Settings: a new option = a key in `Settings::DEFAULTS` + a type in `Settings::FIELDS` + a row in `views/admin/settings/<tab>.php`.
- Extensions (`Core\Extensions::CATALOG`) are built-in features that an administrator switches on and off; `Module::EXTENSION` and
  `Element::EXTENSION` tie modules and builder elements to them (off: the module disappears, the element is not offered or rendered, the
  routes answer 404). **Add-ons** by other developers live in `extensions/<slug>/` and talk to the core only through
  `Talea\Extension\Api` (`docs/EXTENSIONS.md`, contract `tools/contracts/extension-api.json`); code is never uploaded from the admin
  or downloaded from the internet.
- Roles: administrator (2), editor (1: all content, publishes), news author (0: own news, cannot publish) – `Auth::canPublish()`,
  `Auth::managedAuthors()`, `Auth::articleScope()`; per-section permissions in `user_permissions`; custom roles (`Roles` module).

## The public site (`Front\Kernel`)

- `/` is the home page (setting `home_page`, in a language version its counterpart `translation_of`); the home page on its own address
  redirects 301 to `/`. News at `/news`, `/news/<slug>` (+ `.md`), `/news/category/<slug>`, `/news/tag/<slug>`. Pages at `/<slug>`;
  reserved addresses: `Kernel::reservedSlugs()` (the route table + the addresses outside it). `GET /health` is the orchestrator probe.
- **Routing:** `Kernel::handle()` runs the guards in a fixed order (add-on early hook, redirects, demo, import, OAuth, maintenance, old
  WordPress links, waiting media, the page cache), then the route table `Kernel::routes()` (`Front\Router`: method, pattern with
  `{placeholders}`, a named condition, a `[class, method]` handler; the first route that answers wins, `null` lets the next one try). The
  order is behaviour; `tools/contracts/routes.json` records it. Handlers: `Front\NewsPages`, `Front\CollectionPages`, `Front\FormLinkPages` (personal form links), `Front\Endpoints`
  (addresses without the page frame) and `Kernel` (home, pages, previews, members); every page goes through `Front\PageFrame::page()`.
  Add-on routes run after every core route, before pages and collections, and cannot take a reserved prefix.
- **Themeless:** the page frame is `system/views/front/base.php` + `image/template.css`; the views cannot be overridden and PHP layouts
  are not used. The look comes from the design system, shared classes, components and site parts. `base.php` prints the head and foot
  blocks (SEO, structured data, measurement, cookie bar: `Front\Seo`). Take colours, fonts, scale and sizes from the design-system
  tokens (`--tl-color-*`, `--tl-step-*`, `--tl-space-*`, `--tl-width` …) with a default value of your own. Cascade layers of the
  site: `@layer tokens, shared, template, builder, classes, elements;` (`DesignSystem::LAYERS`): write into `template`, never unlayered,
  never `!important`.
- Dark mode: `<html data-dark>` by the setting `dark_mode`; CSS `@media (prefers-color-scheme: dark) { :root[data-dark] { … } }`.
- The answer to a sent form (`?result=`, `?subscription=`) is brought into view below a sticky header and a refusal takes the focus by
  `image/answer.js`, which also sets `--tl-sticky-top` for `scroll-padding-top`; `PageFrame` keeps it on the same pages as `image/web.js`.
- Shared interactive pieces (gallery, photo viewer, video, outline, share, FAQ, edit-in-place) have style and script in
  `image/web.css` / `image/web.js` (added by `Seo::head()`); rules are in `:where()` so that a template overrides them. Sliders (carousel, gallery slideshow; arrows, dots, the carousel's optional
  automatic change with its pause button, fade) have `image/slider.js`, kept by `PageFrame` only on a page with `data-carousel` / `data-slideshow`; its texts are `Seo::SLIDER_SCRIPT_TEXTS`. Collection lists
  (filters and pages swapped without a reload) have `image/lists.js`, kept by `PageFrame` only on a page with a list. A script that
  fetches markup and puts it into the page fetches only its own page (`ownPage` in `image/lists.js`: same origin and path, an HTML answer from there).
- **Right to left** (Arabic, `ar`): `Language::isRtl()/dir()/dirAttribute()` give `<html dir>` per page language; site CSS uses logical properties, rules they cannot say
  live in `Element::rtlCss()` (added by `Renderer::css` only on RTL pages); `image/web.js` follows `document.documentElement.dir`; the admin stays LTR (`bdi()` isolates typed
  values in lists, content fields get `dir`); split lines with `\R/u`, never byte-wise. `slugify()` transliterates Arabic; a title with nothing to transliterate gets `Slug::fromId` (`page-12`).
- Language versions: the column `language` ('' = default) on pages, categories and news; every public query filters by
  `Language::siteColumn()`; `App::url()` adds `/en/` only to addresses without an extension.
  **Regional versions** (`en-gb`, `de-at`, `pt-br`, `zh-hant`) are ordinary codes in `Language::AVAILABLE`, stored and addressed in lowercase
  (`/pt-br/`); the shape of a code is `Language::TAG` (use it in every regex, never `[a-z]{2}`). `Language::tag()` prints the canonical case
  (`pt-BR`) for `<html lang>`, `hreflang`, feeds and structured data; `Language::base()` is the language (`pt`): a regional version uses the
  dictionary, number format and German register of its base; its own file (`pt-br.php`) holds only what differs and goes over the base one. Imports fold a regional code into the base language the
  site already has (`Language::forSite()`, `Language::column()`); `Language::fromForeign()` maps locales and foreign tags (`pt_BR`, `zh-TW`).
- **Slugs are unique per language version**: a page, news item or category may share its address with the version in another language (`/contact`, `/de/contact`).
  Language columns are `VARCHAR(35)`; pages, news and categories have only the unique key `(language, slug)`. Every "slug taken?" check asks `Slug::taken()` / `Slug::scope()`;
  redirects of a version carry its prefix (`Slug::redirectPath`).
- **Internal links have the form of `url_slash` wherever they were written** (`Routes::normalizeLink`, `App::normalizeLink`): `PageFrame::page()` runs every `<a href>` of the finished page through it (rich text, builder parts, a collection's link field in a template, old builds, a stored `/page/` or `/page.html`), and `Kernel::followRule` runs a redirect's target through it, so a link and an old address cost no 301. Left as written: external addresses, files (an extension other than `.html`), anchors, `mailto:`/`tel:`, the home page and a language's home page, system addresses and the administration; query and fragment stay. A new place that prints an internal address by hand needs nothing; one that prints a page address outside `PageFrame::page()` (a feed, a `.md`) goes through `App::url()` or `App::normalizeLink()`.
- Page cache (`Front\Cache`): anonymous visitors only; `?page=N` makes a file of its own only for a page that says it reads it (`PageFrame::$paged`); a page that prints a signed form (`Antispam::fields()` calls `Cache::limitLifetime()`) is served from it for at most `Antispam::CACHED_AT_MOST` (a quarter of `MAX_SECONDS`, stored in the file's header; a 304 is answered only within it); every admin POST calls `Cache::clear()` before and after the action; `Auth::user()` must not start a session
  for an anonymous visitor. What the public site reads goes through `Cache::readable()` (a database error gives a value that claims
  nothing, `Cache::incomplete()` logs it and the request is not stored); a read never turns a failure into "empty" by itself; a `catch (\Throwable)` that leaves part of
  a page out asks `Cache::lostRead()` first.
- The site address is the setting `site_url`, not the Host header; absolute addresses come from `$app->request->origin()`.
- Images: variants and WebP in `Core\Images::save()`, `srcset` in `Front\NewsRepository::prepare()`, dimensions in `Front\ImageHtml::complete()`.
  News lists do not load long texts (`Front\NewsRepository::LIST_COLUMNS`; a new column is added there too).
- **Browser copy of unsaved news and pages** (`image/editor.js`, 14 days): localStorage key `talea-draft:<account public id>|<record>`, the account from `<html data-account>` as in `image/admin-account.js`, which also removes copies without an account and old ones, keeps another account's younger copy for its owner, and deletes the account's copies (every tab, event `talea:signed-out`) when it signs out on purpose. A copy is offered only to the account that wrote it.
- Edit in place (`PageFrame::editInPlace()`): "Edit here" for signed-in people with the right; saves go through `save_text` in `Modules\News` and `Modules\Pages`.

## Builder and design system

- **Design system** (`Builder\DesignSystem`, setting `design_system`): a few decisions produce the tokens in `@layer tokens`; fluid scales by
  `clamp()`, tints by `color-mix(in oklch)`, WCAG contrast computed in PHP (`contrasts()`). The live preview and presets are computed by
  PHP only (action `preview`): never duplicate the token maths in JS.
- **A build** is `pages.build` (published) and `build_draft` (editor, MCP): `{"v":1,"children":[{id,type,tag,content,style,classes,anchor,label,children}]}`.
  One element = one tag. **One validator** `Build::sanitize()` (editor, MCP, import: never store a build without it) and **one renderer**
  `Build::render()`; the page CSS comes only from used types, classes and element styles. A broken element is skipped on the web, never
  an exception.
- **Element** = a class in `Builder\Elements\` (extends `Element`, listed in `Build::ELEMENTS`): content fields (`properties()`),
  allowed tags, base CSS in layer `builder` through `:where()`. **Style** (`Builder\Style::PROPERTIES`) has the states
  `base`/`tablet` (≤1023 px)/`mobile` (≤767 px)/`hover`; values are tokens or safe free values. A class's own CSS goes through
  `Style::customCss()` (no `url()`, blocks or `@`). A background image's `background_size`/`background_position` (per state, only with a
  `background_image`) change nothing for a style that sets neither: the output of existing builds stays byte-identical. A **decorative** Image,
  Gallery or Hotspots (`content.decorative`) prints `Element::altAttributes()` (empty alt + `aria-hidden`), drops its alt check (a decorative
  image that is a link is still flagged) and is never set by an import or `build_from_html`. Class names starting with `tl-` are Talea's own (the elements' markup, the hooks of
  the site's scripts): `Build::CLASS_PATTERN` refuses them as user classes (editor, class manager, MCP, imports, with
  `Build::RESERVED_CLASS_NOTE`), `Renderer` drops them from a stored build (`Build::userClasses`) and `Html::safe` from rich text
  (`Html::textClasses`).
- **Publishing** (`Builder\Publisher`, also from MCP): the previous version goes to `build_revisions` (20 per page or part), the content
  without layout (`Build::asText`) is stored in `text` for search, llms.txt, the API and the return to text. The draft preview is
  `?build=draft` (needs the Pages right), `&editor=1` adds `data-tl-id`. A signed preview link (`Core\Preview`, HMAC, one target,
  limited time) is returned by every write.
- **Editor** `image/builder/` (native ES modules, no build step; `builder.php` loads only `main.js?v=…`, the imports carry no version, so
  the servers send `image/builder/` with `Cache-Control: no-cache`) + `builder.css`: `core.js` (state, tree, history, saving, selection, keys),
  `canvas.js`, `panels.js` (top bar, Add, Structure), `inspector.js`; what `core.js` calls in the others goes through its `ui` registration
  (filled by `main.js`), never a circular import. The canvas is the real page in an iframe, autosave of the draft, the section library
  `Builder\Library`, versions. Site parts (`Builder\SiteParts`: header, footer, wrappers), pop-ups (`Builder\Popups`), components
  (`Builder\Components`), collections (`Builder\Collections`) and the schema.org element (`Builder\StructuredData`, vocabulary in
  `system/data/schemaorg.json`, generated by `tools/schemaorg-vocabulary.php`) share the builder actions (`Admin\BuilderActions`).
  **Direct manipulation on the canvas** (`docs/specs/visual-compose.md`, phase A): `overlay.js` (overlay layer inside the iframe,
  floating toolbar, move gesture, marquee, file drop), `handles.js` (spacing, resize, column dividers), `keys.js`; they import what they need
  from `core.js`/`canvas.js` and share `overlay.js`'s `C`; `window.taleaBuilder` is only a handle for `tools/test-browser.mjs`. Gestures are
  pointer events; they write the normal `Style` of the current breakpoint in one `applyChange` (one undo step), snap to tokens measured on
  the canvas (never recomputed in JS) and add no style property, so MCP is unchanged.
  **Compose section** (phase B): the Section content field `layout` = `stack` | `compose` (+ `stack_from`): a fixed 12-column grid, rows of
  `--tl-space-l` (`Elements\Section::composeCss`, only on pages that use it, `Context::$compose`). The direct children are placed by the style
  properties `grid_column_start/end` (lines 1–13), `grid_row_start/end` (1–40) and `layer` (below|base|above|top); `Build::sanitize` drops them
  (reported) anywhere else, so overlap exists only there. Tablet and phone stack the children in source order (CSS). Editor: `compose.js`
  (column overlay, move grip and eight resize handles snapping to grid lines, Stack ⇄ Compose conversion, tidy up, layers).
- **No invented content** (#54): starter sections, elements' defaults and templates carry bracketed placeholders (`[Customer’s name]`, `[number]`, `[price]`), never realistic reviews, people, figures or prices. `Builder\SampleContent` finds them (and the demo texts of older starters) in a build, a text, news or a collection item; it warns in the MCP pre-publish `check`, the builder's check, the content check and `site_audit` (kind `sample`), and Claude's guide says to ask the owner. It never blocks publishing. New starter text: use a placeholder, not an invented value.
- **Looks gallery** (`Builder\Looks`, data in `system/looks/<key>.json`): 14 finished looks = design system (colours with a dark mode incl. optional
  `colors_dark.primary/secondary`, library fonts) + header/footer template (`PartTemplates`) + recommended library sections. Applied with
  `Looks::apply` (admin Appearance → Looks, MCP `list_looks`/`apply_look`, installer field `look`) as a draft look; the part drafts are marked in
  `look_draft.parts`, published/discarded with the look. Each file carries `source` and `"assets": "none-third-party"` (`tests/Unit/Builder/LooksTest.php`).
- **Look draft** (`Core\Look`): design system, class changes and menus go into one draft (`look_draft`), published with
  `Look::publish` (previous looks in `look_versions`, 20); drafts render only with `Look::activate()` (whole-site preview cookie or the
  builder for administrators).
- **Forms** are records (`forms`, `Builder\FormRecords`, `docs/specs/form-builder.md`): the form's own build holds one element `form`
  (fields, logic, e-mails), edited in the form builder (Enquiries → Forms); a page places it with `form_embed` (form, thank-you page, button
  text, field widths), resolved by `FormRecords::resolve`. A `form` written inside another build (starter, MCP, import) becomes a record when
  it is published (`FormRecords::adopt`). `Front\Forms`, `POST /form`: fields and recipient are read from the PUBLISHED build by `source` + element id,
  never from the request; `Core\Antispam` (signed time, honeypot, per-IP limit; every public limit counts by `Antispam::limitKey()`, never `Request::ip()`) without cookies; the result is only a code in the URL. The same submission (same content with a contact, a file, a personal link or 30 typed characters, same visitor) within 10 minutes gets the first answer and does nothing else (a lock and a `form_sent` row in `ip_checks`).
  The script of forms (steps, rules, the live estimate, the step beacon `POST /form-step`) is `image/forms.js`, only on pages with a form; its delayed send goes through `requestSubmit()`, never `form.submit()`.
  A CAPTCHA widget (Turnstile, hCaptcha: `Captcha::widget` prints an empty box) is loaded and rendered by `image/captcha.js` when its form comes near the screen or gets focus, one widget and token per form; a send before the token is held ("Checking …"), goes once when it comes, and after 20 seconds (or a blocked script) says what to do with the entries kept; `image/reservation.js` asks `window.taleaCaptcha.ready(form)`. The same script puts back what a send refused by the bot protection had typed, ticked and chosen into that very form (once, from sessionStorage `tl-refused-<form>`; a booking's day and time through the event `talea:booking-slot` to `image/web.js`, which says so when the time was taken; two forms with one key keep nothing); every copy goes on the next page (`image/captcha.js` at start, `image/web.js` after a send, also on a `?sent=` thank-you page). reCAPTCHA v3 stays in `image/web.js`. Tests: `tests/Fixtures/captcha` (fake widget, fake verification);
  rules and results are edited in the builder's logic overlay (`image/builder/form-logic.js`, logic in `Builder\FormLogic`).
- **HTML to build** (`Builder\HtmlConverter`): semantic HTML + a `<style>` with single-class rules become elements and classes; ARIA tabs, `<figure><data>` counters, map and service frames become Tabs, Counter, Map and Embed. `Builder\HtmlWidgets` finds an old page's widgets by structure (never by a builder's name) before the import sanitizes it.

## Content and services

- News (`Modules\News`): draft/published (also scheduled), trash for 30 days, revisions (20), broken-link check, AI assistant and
  translation. A changed address of a published item, page or category writes a redirect (`Redirects::add`).
- **Site search** (`/search`, `Front\SiteSearch`, MCP `search_site` and `list_pages` with `search`): one ranked list of pages, collection items and news over
  the stored column `search_text` (`news`, `pages`, `collection_items`; written by `Core\Search::index/indexPage/indexItem`, text in components, the HTML
  element, tabs and gallery captions included: `Builder\SearchText`). `Db::update` sets it to NULL when the text of a page or item changes (and `Core\SearchStale` when a component's build or a collection's fields change or a component is deleted: the pages that use it, the items of that collection), and the job
  `search_index` (a slice a minute, also on visits without cron, shown in System status) and `Search::complete` fill what is NULL, so a path that forgets
  to index is only late, never wrong. **One folding** for index and query: `Search::normalize` (`remove_diacritics`: Latin accents, ß, Polish ę ą ł, Turkish ğ ş ı …;
  Cyrillic, Greek, CJK and Arabic stay; no stemming); a query needs one word of 3 characters (after normalising) or one letter in a script without spaces; a search fills only 10 missing rows, under a lock (`SiteSearch::FILL`). The query is `Search::condition()` (full text
  for words of 3+ characters, a word prefix for shorter ones); a kind brings its best 100 rows, PHP ranks them (title weighs most), `SearchSnippet` marks the words
  in an escaped snippet and the list says "Showing the best N of M" with the true M. Only what a visitor may find (visible, not noindex – news too, no password, not trashed,
  not gated, the language version); the per-IP limit of 30 a minute stays. Text a display condition hides (`signed_in = yes`, `url_parameter`, `from`, `to`) is left out of `Build::asText`
  (`Build::hidesText`), so of `pages.text`, the search, `.md`, llms.txt and the API. `Core\SearchStats` (table `stats_searches`, terms only: day, folded term, searches, searches
  without a result; no IP, no address, no e-mail or long number) counts a first page of a search like the other statistics (no cookies, not signed-in people, crawlers
  or prefetch/prerender requests – never by the fetch metadata of a navigation, which every browser sends for the search form –, at most `SearchStats::DAILY_CAP` searches a visitor a day through `Antispam::tally`, only while the Statistics feature is on), is kept 400 days (`cleanup` job) and shows in Statistics and `get_stats` (`site_searches`, untrusted).
- Release announcements of a news item (webhook) only through `Core\Notifications::process()`. Webhooks (`Core\Webhook`) are queued in
  `webhook_deliveries` and sent after the response; signature `X-Talea-Signature: sha256=HMAC(timestamp.body, webhook_secret)`.
- **Instant indexing** (`Core\IndexNow`, setting `indexnow`, `docs/specs/indexnow.md`): no call sits in a save. The job `indexnow` (300 s) compares `Front\Seo::sitemapEntries()` (what the sitemap lists, with change dates; home pages included) with the table `indexnow_urls` (sent state: `Backup::NEVER_RESTORED`, `Sites::NOT_CLONED`, `TRANSFER_SKIP`) and sends the difference in one request: new, changed, and gone addresses of this host; an empty table is the baseline (recorded, nothing sent); the same address at most every 10 minutes, 10,000 a request; the table changes only after a 200/202; failures wait 15 min, 1 h, 6 h, 24 h (429: `Retry-After`) and the third in a row records `indexnow.failed`. `IndexNow::refusal()` (demo, `indexing` off, `site_url` unset or not the origin, preview, maintenance, paused/archived – read from the multisite registry, as the CLI cron has no `App::$site` –, local host) stops it; a domain move's old rows are deleted only with the successful report of the new host; the state is the setting `indexnow_state` (card in Search engines → Overview, System status). Tests point it at `tools/fake/indexnow.php` with the database-only setting `indexnow_test_url`.
- Mail always through `Core\Mail::send()` (queue). A message that can be overtaken says so in `queue:` (`ref`, `expires`, `late`, kept in the JSON of `mail.body`): `Mail::withdraw()` takes back what waits about a booking or reservation that was cancelled or answered, an expired one is dropped, neither is a failure; `Messages::send(queue: ['cancel_until' => …])` swaps the cancel paragraph for the contact once the deadline passed, also in the owner's own text. The e-mails of bookings are in `Core\BookingMails`, those of tables in `Core\ReservationMails`. Newsletters (`Core\Mailing`): one template `views/email/newsletter.php`, SMTP and cron
  only, frozen at start, per-recipient unsubscribe with `List-Unsubscribe-Post`; skips `Core\Suppression` addresses (counted as skipped), remembers hard bounces, pauses itself on 5 failures in 50 (`Core\MailingControl`), names the sender in the footer, audience by language (`Core\MailingAudience`), the news box of a form (`Builder\FormNews`) keeps its consent proof on `subscribers`. Mailing services: `Core\Newsletter` (the marks `subscribers.sync` belong to one target = service with list or webhook address: a save that changes it clears them, only `NewsletterSettings::actionSave` calls `connectionChanged()`, after a refused save is undone; waiting removals keep their old connection as `remove:N` + the sealed `newsletter_previous`; a run claims a task before the call, so nothing is sent twice). The unsubscribe link is in `subscribers.language`, and `/<code>/subscribe` with a token answers also after that language version is gone.
- Stats without cookies (`Front\Stats`, `Core\Report`): a visit is counted only when the browser confirms the page (`image/vitals.js` → `POST /_view`, signed path, `Stats::view`); the request itself counts nothing, so the page cache cannot skew it; prefetch/prerender/cross-site, previews and signed-in people are skipped, 300 views a visitor a day, 10 views in 10 seconds = machine; the setting `stats_counting_since` marks the break in the figures; web vitals histogram (`Core\WebVitals`, `image/vitals.js`).
- **Short links** (`Core\ShortLinks`, extension `short_links`, `docs/superpowers/specs/2026-10-31-short-links-design.md`): `/<name>` or `/s/<code>` leads to a page, news item, collection item or URL with UTM fields kept off the paper; the target is resolved when followed (302, `no-store`, never cached), the routes run before add-on routes, the name is lower-cased on lookup and reserved against pages, collections, news and redirects (`ShortLinks::nameError`, `takesName` in `Slug::taken` and the collection checks); an unreachable target goes to the home page and `site_audit` flags it (kind `short_link`); all writes go through `ShortLinks::save`/`clean` (admin, MCP, import). A site may name a second host (setting `short_link_domain`): `ShortLinks::domain()` says whether it is in force and `domainError()` why not; `Front\ShortLinkHost` answers on it before the redirect of other hosts and the page cache (short links in one hop with absolute addresses, everything else 302 to `site_url`; the administration and machine addresses such as `/health` and `/mcp` answer as on any host), and printed addresses, QR codes and MCP `url` use it. A link may expire (`expires_at`, `ShortLinks::isExpired`): it then leads home without campaign fields and `site_audit` reports it.
- **Stored secrets** (`Core\Vault`): connector credentials are always sealed; the settings in `Vault::SETTINGS` and `users.totp_secret` are sealed (prefix `sealed:`) only while the key comes from `TALEA_SECRET_KEY`; `Settings::get/set` open and seal them; plain values are sealed on an administrator's admin page, by the daily `security` job and before every backup; an unreadable value reads `''` and System status (Encryption key) flags it. A new secret setting goes into `Vault::SETTINGS` (`tests/Unit/VaultTest.php` guards it).
- **Draft previews and private files:** a `?build=draft` page answers with a Content-Security-Policy (`Front\Kernel::PREVIEW_POLICY`: scripts only from the site itself); downloads of backups and exports are POST buttons (a link downloads nothing); the daily job `exposure` (`Core\Exposure`) writes a probe file into `storage/` and `storage/backups/`, fetches it over the site's own address (and `config.php`), and System status "Private files" and the event `security.exposed` report a server that serves them.
- **A restore keeps today's security** (`Core\RestoreGuard`, called by `Backup::apply`, #360): the file is played back, then today's accounts (`users`: role, sections, e-mail, password, 2FA, `session_epoch`; passkeys, tokens, OAuth clients, remember tokens) are put over it, an account that is not among today's comes back blocked, the settings in `RestoreGuard::SETTINGS` (every sealed secret, the signing key, `suppression_key`, `SensitiveSettings` connections/webhooks/backups) stay today's, and the queues (`mail`, `webhook_deliveries`, newsletters) are today's, so nothing goes out twice; `news.announced_at` and the member set (`keepMembers`) are today's. **Which installation a file is of is `Core\InstallIdentity`** (the setting `install_id`, a UUID made once, written into every backup's header as `-- install: <id>`, kept over a restore), never whose accounts are in the file: a file of this installation (or a header-less file from before the identity) always keeps today's accounts and blocks the file's; a file with another id (the old site's backup on a fresh installation: the disaster recovery) takes its own accounts and its id. Newsletters that went out are recorded by public id in `newsletter_starts` (`Core\NewsletterStarts`, written by `Mailing::start` and by `capture`, never in a backup or clone: `Backup::NEVER_RESTORED`): `RestoreGuard::apply` drafts a file's scheduled/sending/paused newsletter that is in it and empties its queue; a site returned from the file (not registered today) gets `RestoreGuard::quiet()` (no queue, no startable newsletter); if the guard throws on MySQL (no transaction) `RestoreGuard::lockDown()` blocks the accounts that are not today's. `Backup::restore(..., false)` plays a file back as it is (the demo's reset, the revert of a failed restore). A new table that holds credentials or sent state goes into `RestoreGuard` (`tests/Unit/RestoreGuardTest.php` guards the settings).
- **Suppression list** (`Core\Suppression`, table `suppressions`, never in a backup, export or clone, never touched by a restore: `Backup::NEVER_RESTORED`, `Sites::NOT_CLONED`): one-way fingerprints (HMAC-SHA256 with the install's `suppression_key`, a sealed setting that survives a restore; per site prefix like the other settings) of the normalised address with the reason `erased` | `unsubscribed` | `bounced` and a date; never the address. `PersonalData::erase` writes `erased` – an erased address is never subscribed again and nothing lifts it (`Subscription::register` drops it silently, the sign-up answer stays the same for every address) –, `Front\Subscription` writes `unsubscribed` (a confirmed new subscription lifts it), and after every restore `RestoreGuard::forgetPeople` erases again (`PersonalData::eraseAgain`, only data older than the erasure) or removes (`unsubscribeAgain`) whoever the table lists and is found in the restored data. A subscriber removed in the admin is remembered as `unsubscribed` too; a stored key that cannot be opened is never replaced (`SuppressionKeyUnreadable`: the fingerprint step is skipped and logged, System status flags it). Backups live at most `Backup::MAX_AGE_DAYS` (30) days next to the count of 10 (the newest never goes for its age; `Backup::pruneOwners` applies it to every owner's folder in the daily job), the erasure result names the longer of that and the off-site retention (`PersonalData::keptDays`, 0 = indefinitely); off-site copies this site uploaded (`storage/backups/offsite-copies.json`, only those names) are deleted after `remote_backup_keep_days` (90, 0 = keep) when the target confirms (`RemoteBackup::prune`).
- Audit (`Core\Audit`, MCP `site_audit`), company data (`Front\Company`, structured data from it in `Front\Seo`), site backups to FTPS/S3
  (`Core\RemoteBackup`), uploads (`Core\Images`, `Core\Files`).
- **Fleet console** (`Fleet\*`, extension `fleet`): heartbeat keys are additive (`Console::HEARTBEAT_KEYS`, a missing key is null); Today items and accepted states live in `Fleet\Today`, certificate and domain dates and their reminders in `Fleet\Expiry`, the inventory in `Fleet\Inventory`; the console never holds access to a site (MCP `fleet_plan` points to each site's own connector).
- **Course registrations** are enquiries with a `seat_state` (confirmed|waiting|waitlisted|declined|cancelled); `Core\Registrations` is the only writer of seat states (lock with `Registrations::lockFor`, never mail under the lock) and sends the mails after it. Cancelling a course offers other courses through a take-over link `/_course/<token>/<n>`. Visitor texts of courses and bookings go through `Core\Messages` (templates composed from `t()` sentences; overrides are settings `message_<id>_<part>[_<lang>]`, edited in Settings → Messages, over MCP through `update_settings`).
- **Enquiry state** (0 new, 1 read, 2 resolved, 3 waiting for the customer) is written only through `Core\EnquiryStatus::set()` (waiting keeps `waiting_since`, any other state clears it; "open" is `status <> 2`). Saved replies (`Core\SavedReplies`, table `saved_replies`, per language version, max 30) are written by people only; MCP reads them (`list_saved_replies`). A public form with a file field names itself in its action (`/form?form=<id>`) because PHP drops a body over `post_max_size` (`Files::bodyTooLarge`): `Front\Forms` answers with the result code `too_large`, and `file_large`/`file_type`/`file_required` (+ `&field=<n>`) come from `Core\FormUploads`; the text never comes from the URL.
- AI assistant (`Core\Assistant`): providers anthropic | openai | google | mistral; the key is a `secret` setting; model output is untrusted input.
- **In-admin AI flow** (#31, the owner's own key only): the first-run wizard (`Modules\Wizard`, `Core\SiteWizard`: questions → plan to review → blueprint + draft look + hidden draft pages) and the builder's Ask box (`BuilderActions::actionBuildAsk`, `Builder\AskBox`: a request becomes `Builder\Edits` operations on the draft). Nothing is sent before a click, nothing publishes, model output goes through `Build::sanitize` (no code), `Guardrails::assistantRefusal` applies, every run is one `AgentJournal` session (undo in Change log → Claude sessions) and a `change_log` row `assistant`/`ask|wizard`. Tests use `tools/fake/ai.php` (`TALEA_AI_URL`).
- **MCP** (`Mcp\Server`, `Mcp\Tools`, `/mcp`) is the main way sites are built by AI: whatever the editor can do must be possible there
  (pages and builder, classes, design system, media, settings, redirects, trash, news, collections …). The interface and the code are
  English; the recorded contract is `tools/contracts/mcp-tools.json`, the prompts (runbooks in `Mcp\Prompts`) `mcp-prompts.json` (`php tools/contracts.php`). Nothing over MCP may write outside
  content or run code or queries; PHP templates are never created or changed through MCP. A connection lists all tools or the **Essentials**, **Migration** or (on a fleet console) **Fleet** set (`tool_set` on `api_tokens`/`oauth_codes`, `Catalog::SETS`, offered by `Catalog::offered()`; chosen on the consent screen, kept by a refresh; personal tokens and existing connections default to all): the rest is reached through `find_tools` and three runners `run_read_tool` / `run_tool` / `run_destructive_tool` (`Mcp\Discovery::runner()` classifies every tool by `Catalog::access()`, `Catalog::SENDS` and `Catalog::OPEN_WORLD`; the inner call is a normal `tools/call`). Every admin action is in the `$parity` map of
  `tests/Unit/Mcp/ParityTest.php`: read-only, an MCP tool, or "admin: reason".
- **MCP safety (#334):** text people outside the team wrote (visitors, preview-link commenters, other sites) is marked with
  `Mcp\Untrusted::mark(keys)` – the result object gets `untrusted: [keys]`; every new tool that returns such text uses it
  (read_old_page too). `Catalog::OPEN_WORLD` is the one list of tools that make the site fetch from outside (an add-on tool
  declares `openWorld` in `Api::mcpTool`); `Catalog::fetchesUrl($name, $arguments)` says whether a call does (upload_* only with
  a `url`, `Catalog::FETCH_ARGUMENTS`) and only full-access connections may (`Catalog::fetchRefusal`; `Catalog::allows` hides
  the always-fetching ones). Tools that e-mail people or erase for good are in `Mcp\Confirmation::TOOLS`: `Mcp\Server` answers
  the first acting call with `confirmation_required` and a code (HMAC of the site key over tool, user, connection, the canonical
  arguments and 10 minutes), the same call with `confirmation` acts once (`ip_checks` type `mcp_confirm`); a connection that was handed a
  scheduled run never gets one for `HANDOUT_HOURS`, also after it reported and with `site` (`AgentSchedules::withhold`; the marker
  `api_tokens.routine_until` is keyed by user and token or OAuth client, not by name; an open run becomes partial). A notebook note from a drafts-only
  connection is a proposal (`notebook.proposal`) until a person saves it in the admin. The hourly change limit (`Guardrails::refusal`) and the undo sessions (`agent_sessions.user_id`) are per person across all their connections, never per connection name. The instructions notice watches
  `ClaudeInstructions::watched()` – the owner's text and the applied blueprints' instructions.
- **Files waiting for approval** (`Core\MediaStaging`): what a drafts-only Claude connection uploads waits outside the web root in
  `storage/staging/` (`media.staged_at`; the row keeps the public `media/…` path). A missing `/media/…` file reaches `index.php`, which
  shows a waiting file to signed-in users and draft previews only. It goes public once published content uses it (`promotePublished`
  after admin POSTs, write calls of connections that may publish, the `media_staging` job, the first anonymous request) or when a
  person approves it in Media; the job deletes it after 30 days. A new kind of published content goes into `MediaStaging::PUBLISHED`.
- **Member login** (`Core\Members`, extension `members`, off by default; public pages `Front\MemberArea` at `/member`; admin `Modules\Members`): visitor accounts
  with e-mailed one-time links only (token stored as sha256, single use, claimed atomically; the GET only shows a button), own session cookie `tl_member`
  (sha256 in `member_sessions`, never a PHP session, never created for anonymous visitors; the cookie bypasses `Front\Cache`). Pages, collection items and news are
  restricted to groups through `content_groups` (no row = public). **Every query that lists or exports content leaves gated rows out with
  `Members::notGated(type, idColumn)`** (lists, sitemap, llms.txt, feeds, search, newsletters, announcements); a gated page answers
  `private, no-store` + noindex and is never cached (`Kernel::gate()`). A group that still gates content cannot be deleted. Limits through `Antispam::tally`.
- Login: by user name or e-mail (an address two accounts share signs neither in; `Auth::emailTaken` refuses a new duplicate in My account and Users, a password reset by a shared address mails each account its own link), `password_hash`, TOTP, passkeys (`Core\Passkey`; a passkey is a second factor of its own: two-factor sign-in is on when `totp_secret` is set OR the account has a passkey – `Auth::hasTwoStep()`; the first passkey of an account without TOTP creates the backup codes, the last one removed clears them; `Totp::step` never accepts a code for an empty secret; instead of the code after the password, or alone on the first step when the device verified its owner – UV flag, no account named in the challenge), password reset `Admin\PasswordReset`.
  **Fresh proof** (`Auth::requireFresh` for changes to other people and the site – another person's password, e-mail or 2FA reset, making an administrator, every section, weakening `require_2fa`/`passkey_only`, and what steers the site or its data: the site's and a page's head code, script hosts and cookie code, connections (assistant, mailing service, mail server, CAPTCHA), webhooks, backup settings, the site address (`site_url`, `redirect_to_site_url`: reset and invitation links are built from it) and `captcha_fail_open`, restoring or downloading a backup, downloading an export or the media ZIP, renewing the webhook secret, connecting a connector, importing and exporting a site, also on the multisite screens (`Modules\Sites` backups and exports (downloads included) and archive import, `Modules\Owners` import; their downloads are POST buttons) – the watched settings are `Admin\SensitiveSettings`, a save collects its values and decides the proof before it writes any (`Settings::storeFields`): a refused value is never stored, the other fields are, and what was typed stays in the form; MCP `update_settings` takes neither the CAPTCHA settings nor code; the row of an operator in a client site (`users.operator_user_id`) has no password and is told to open the site again (`admin/fresh_proof`); `Auth::confirmOwn` for the own account and Claude connections; code in the trait `Core\AuthProof`): a proof recorded in the session (a credential sign-in, a passkey confirmation at `admin.php?action=proof`, a backup code) younger than 10 minutes, or the password now (`Auth::confirmPassword` counts wrong ones like the sign-in: ten in a row lock confirming for 15 minutes, the person stays signed in). The own row in Users has no password, e-mail or 2FA reset (My account). **Passkey only** (`users.passkey_only`, setting `passkey_only`; `Auth::passkeyOnly`): in force only with a passkey whose `user_passkeys.rp_id` is this site's host (`Auth::workingKeys`); then no app code at sign-in and no password for confirmations (a passkey or a backup code); `TALEA_PASSKEY_ONLY_OFF` (environment or `define()` in config.php) switches it off and lets an administrator without app or backup codes in with the password.
  "Stay signed in" (`Auth::REMEMBER_COOKIE` `tl_remember`, 30 days from the sign-in, set only after the second step): its sha256 and the password fingerprint in `user_remember_tokens`; `Auth::user()` trades it for a new session once the old one ended; sign-out or a new password ends it; turning two-factor sign-in on or off, removing a passkey or an administrator's 2FA reset (clears the app, the backup codes and the passkeys) end it on the account's other devices (`Auth::forgetOtherDevices`), and My account can end them too; the cookie bypasses `Front\Cache`. **Session epoch:** the session fingerprint is the password hash plus `users.session_epoch` (`Auth::passwordHash($hash, $epoch)`; 0 = as before); `forgetOtherDevices` raises it, so a second-factor change ends the account's other live sessions too, and the browser that did it keeps its own (an administrator's reset ends all). A completed sign-in, a new password (My account, an administrator) and a changed e-mail address clear the account's reset/invitation link (`PasswordReset::clearLink`), and a request from the sign-in page never replaces a link that is valid for days (`longLinkPending`). The sign-in log never holds typed text; the tenth wrong password or code locks the account and records the event `security.account_locked` (an alert warning).

- **Added with #391–#400** (the Kaleta 4.0 port):
  - Enquiries in category `spam` are left out of every figure. A form's invalid notification address is reported by `Check::formRecipients` (JavaScript twin `recipientProblems`); an attachment that cannot be stored never loses the enquiry.
  - A refused media file never stops the off-site copy. `SiteExport::NOT_CARRIED` lists what an export leaves behind.
  - A booking request whose time has passed cannot be accepted; `Core\BookingRequests::WAITING` is the one condition for badge, list and Home, and `closeExpired()` sets the status `expired` (never through `decline()`).
  - News item wrapper (`Builder\NewsWrapper`): `{{title}}`, `{{date}}`, `{{category}}`, `{{category_url}}`, `{{image}}`, `{{image_caption}}` are filled only there; Page content `without_header` drops the item's own header.
  - `hreflang` names only indexable translations; `ai_crawlers` is `allow|search_only|block` (robot lists in `Front\Seo`); the first-visit language redirect is `image/language.js`.
  - Opening hours take day names and "closed" of the site's default language: pass `Language::defaults()` to `Company::parseOpeningHours` / `Hours::specification`.
  - Shared classes may carry own CSS per state (`style.<state>.css`); stored CSS goes out through `Style::storedCss()` / `stateCss()`.
  - "Change the texts" (`Builder\PageTexts`, `Admin\PageTextsActions`): an element with visible text goes into `PageTexts::TEXTS`, and its `RICH_TAGS` match `BEYOND_TEXT` in `image/editor.js`.

## Multisite (`TALEA_MULTISITE`, off by default; `docs/specs/multisite.md`)

One install serves several sites of one owner: the owner is the database, a site is a table prefix (`Db::OWNER_TABLES` use the owner prefix and are shared:
users, media, components/facts with `site_id`, tokens, the agent journal, `sites`/`site_domains`). `App::boot()` routes the host through `Core\Sites::resolve()`
(unknown host = 404, `App::$site`); the lifecycle (paused, archived) is in `Front\Kernel`; new sites are provisioned in a process of their own (`Sites::provision`, started right after the row with
`Background::start('provision')`, the next cron run where that is not possible), never inside a request; admin area `Modules\Sites` with the sign-in handoff between hosts. Signing keys are per site (`Antispam::key()`). MCP: every tool takes an optional
`site` (public id; added like `reason`, not in the contract file; `Server::onSite()` runs the call on an `App` of that site and switches the static state),
the site tools are `Mcp\Handlers\SiteTools` (administrators, flag on). `agent_journal.site_prefix` makes undo write back on the right site. A Talea archive
import is refused with several sites (`SiteImport::refusal()`). Flag off = nothing here is consulted. Never fall back to site 1 when a prefix or a
site id is unknown (`Sites::currentId()` throws). The key of stored secrets is the install's (`TALEA_SECRET_KEY`, no per-site suffix); sealed values live per site prefix (settings) and per owner (users); a passkey belongs to one host, so to one site (`user_passkeys.rp_id`).
Look families (`Core\LookFamily`, `sites.look_parent_id`, docs/specs/multisite.md): a child site takes the parent's published design system, `dark_mode`, classes (merged by name) and header/footer parts, pushed on every publish of the parent (`Look::publish`, `Publisher::part`, a new class) under `Db::lock`, with the child's earlier look kept in its `look_versions`; the child is locked in admin and MCP (`LookFamily::refusal()` and siblings) and detaches when the parent is archived or trashed. One level, same owner.
Agency tools (`TALEA_OWNERS`, docs/specs/multisite.md): several owners are table-prefix groups (`Core\Owners`, install table `owners`, operators = administrators of owner 1,
media folder per owner, `Core\OwnerClone`). **Roles per site:** owner table `user_sites` (no rows = every site; administrators always have every site);
`Sites::allows/limitedTo/allowsHere` is asked by `Auth::user()` (a person who may not work here is signed out), `Auth::login`, `Mcp\Server::user()` and `onSite()`, the handoff
and the switcher/inbox/overview lists. `TALEA_MAX_SITES` / `TALEA_MAX_OWNERS` limit the install (`Sites::limitRefusal`, `Owners::limitRefusal`, admin and MCP).
Transfer between owners (`Core\SiteTransfer`, Owners → Move a site, MCP `transfer_site`, operators): dry-run `report()` with a hash that `start()` must get back, then cron (`Sites::provision` → `SiteTransfer::provision`) clones the site into a new site of the target owner in transfer mode (`OwnerClone::copy` with a user map by e-mail, `Sites::TRANSFER_SKIP`), moves the host names, swaps the public ids and trashes the source; `sites.transfer_to` makes the source answer 503 and refuse MCP `site`, handoff and cron (`Sites::transferRefusal`). `Core\SiteHealth` gives the health columns and the usage CSV; only the Owners area (operators) walks several owners.

## Import and export

`Modules\Transfer` + `Core\WpFile` (streamed WXR), `Core\WpContent` (cleaning, Gutenberg blocks), `Core\WpImport`, `Core\ImageDownloader`;
`Core\SiteExport` writes an open archive (`content.json`), `Core\SiteImport` reads it into an EMPTY site (rows keep their public ids, every
row goes through the sanitizers, settings only from the allow-list `SiteExport::SETTINGS`). Never relax: XML with DOCTYPE/entities is
refused, content passes an allow-list of tags, the image downloader only fetches public addresses of the old site with pinned connections
and size/time limits, never SVG.
**Site moves** (#340, #339): linked documents of an old page (the old site's own domain only, `ImageDownloader` + `Files::saveFile`, `Core\WebImportFiles`), `read_old_page` (`Core\OldPage`, `Core\SemanticHtml`) and the placeholders for what cannot be brought over (`Core\WebImportWidgets`).  `Core\StarterPages` – the installer records its pages in the setting `starter_pages` ({public id: fingerprint}); an import (`WebImport`, `WpImport`) trashes an *untouched* starter page (fingerprint equal, `updated_at` NULL, no draft, no translation) that sits at an imported address, never the home page; the installer's choice `move` makes an empty site (`Starter::createForMove`). `pages.import_source` / `layout_pending` (`Core\LayoutQueue`, Pages tab, MCP `list_layout_queue`/`layout_queue`) mark imported pages whose layout is not rebuilt; ticking off touches nothing else. `WebImport` keeps nested addresses (`parent_id`, hidden empty parent pages, shallow addresses first). `Core\MoveStatus` is the block of Site audit and `site_audit.move`. A page that stops the host twice without progress is skipped and listed (`Core\WebImportStalls`: marker `working` in the saved state, `stalled`); video and sound of the old domain come into Media with the documents (`WebImportFiles`, the existing Video element, a placeholder + attention note when they cannot); live old addresses are listed in `in_use` (no redirect); `Files::remove` keeps a Media row whose file cannot be deleted; the text of the `migrate_site` runbook is `Mcp\MigratePrompt`.

## Running and testing

- Development: `docker compose -f docker-compose-dev.yaml up -d` (PHP + Xdebug, MySQL 8.4, Mailpit, Adminer, a throw-away test database;
  see `docker/README.md`), or `php -S 127.0.0.1:8095 system/dev-router.php` with a local MySQL; `config.php` is not in git.
- **Tests: `composer test`** (PHPUnit with ParaTest): unit tests, integration tests against MySQL 8, and the site tests that install a whole
  site per test class (`tests/Site/Support/Site`) and drive it over HTTP; `composer test:browser` walks the admin and the builder in Chrome
  (needs Node and Chrome); `composer test:unit` is the unit suite alone (no database, seconds). Needs a MySQL (`TALEA_TEST_DB_*`; the dev stack's
  `db-test` service); every class creates and drops its own database.
- `php tools/check-english.php` (English everywhere), `php tools/contracts.php` (MCP, design tokens and element contracts),
  `tools/screenshots.sh` (screenshots for docs after admin changes), Lighthouse `tools/test-lighthouse.sh`.
- Releases: `docs/RELEASING.md` (a published GitHub release builds the container image: tags, build cache), `docs/DEPLOYMENT.md` (update, rollback, health, replicas).
  There is no in-app updater and no update check: a site is updated only by pulling a new image.

<!-- claude-reflect: learned rules (saved from the band; edit freely) -->
## Learned rules
- Run CI tests against a single database engine instead of both MariaDB and MySQL, since they are considered equivalent.
- In this project's German UI text, use the term 'AI' instead of 'KI' for the AI assistant.
- Use prebuilt images instead of build context in the Coolify compose file and all other compose files.
- Name branches `<type>/<short-topic>` in kebab-case (feat/, fix/, refactor/, perf/, docs/, test/, ci/, chore/), never `claude/<random>`; rename an app-created `claude/<slug>-<hash>` worktree branch with `git branch -m` before the first commit or push.
- Use the English site dictionary as the master when checking translation key parity, not the Czech one.
<!-- end claude-reflect -->

## PRs, commits and release notes

PRs, commits and release notes say only what changes in the code and why. No steps or questions for people, no tasks, no backup, merge or deploy instructions, no open tests. Those belong in the thread's final answer.
