<?php

declare(strict_types=1);

namespace Talea\Mcp;

/**
 * The text of the runbook migrate_site (Mcp\Prompts), kept apart because it is the longest one: the task, then Prompts::RULES, then the
 * steps of the move and one block of known limits at the end.
 */
final class MigratePrompt
{
    public const string HEAD = <<<'MD'
                Task: move the old site {old_url}{platform} to this Talea site. The goal: the old site's content, look and
                addresses here, every page a draft or hidden, every old address still working, and a clean migration report.
                The old site stays untouched. The user reviews and publishes. For a move connect with the Migration tool set
                (My account → Change the tool set): it lists the tools of this job first.

                MD;

    public const string BODY = <<<'MD'

                - The imports, collections, settings and redirects below need full access and an administrator.

                ## 1. Ask first

                Ask what the old site runs on (WordPress and its page builder, another platform, another Talea site), whether
                a WordPress export is available, which languages it has (Polylang, WPML) and whether it is a shop
                (WooCommerce). Ask whether the user has also connected the old site to an AI tool (for example its own WordPress
                or page builder connection): use it only to read pages and their element trees, global colours and fonts, the
                header, the footer, pop-ups, forms and form entries, SEO titles and redirects – never change the old site.

                If the old site looks compromised (spam pages in its sitemap, other content for search engines than for
                visitors), take only texts and images you checked and copy no code, embeds or scripts.

                ## 2. Before the import

                - **Time zone.** Dates arrive in the site's time zone. If the old site used another one, an administrator sets
                  it in Settings → General before the import.
                - **Languages.** A multilingual export fills only the language versions the site has. Switch the missing ones
                  on first – after asking – with `update_settings` (`additional_languages`, and `languages` in `extensions`;
                  the prompt add_language_version describes it), or the administrator lets the import add them in its
                  preview. Regional versions (en-gb, de-at, pt-br) and right-to-left Arabic are supported.
                - **The same address in every language.** A slug used in each language (/contact and /de/contact) is kept
                  as it is: a slug is unique only within its language version.
                - **An empty site for a move.** The installer's choice "Move a site here from WordPress or another platform"
                  makes a site with a placeholder home page, the hidden privacy policy and the look – no starter pages to
                  get in the way. On an installed site the unchanged starter pages can be moved to the trash in Import and
                  export (the home page stays).

                ## 3. Bring the content over

                **WordPress with an export (best).** The user exports Tools → Export → All content in WordPress (with WPML,
                its Export and Import add-on, so the languages and translation groups are in the file), and an administrator
                uploads it in Import and export → WordPress. The preview shows the counts, what will be skipped and why, the
                page builders found and the languages; nothing changes before the administrator confirms. Posts become news
                drafts, pages hidden builder pages, custom post types collections; categories, tags and the SEO titles and
                descriptions come over, old addresses get redirects. No accounts are created and menus are not imported.

                - **Polylang and WPML:** each page, post, category and collection item goes to its language version, linked to
                  its original in the default language (the language switcher and hreflang follow), and the old /en/… and
                  ?lang= addresses redirect.
                - **WooCommerce:** the products come over as a product catalogue (the products preset): code, price,
                  availability, parameters and the picture; a product's first category becomes its category field, and old
                  product addresses keep working. Variations, orders, coupons, customers, payments and the shop's settings
                  stay in WordPress – tell the user. Talea shows products as a catalogue with an enquiry basket, no checkout.

                **Any other platform, or WordPress without an export.** Call `import_website` with `url`, then again with
                `import_id`. In the phase "preview", show the user what was found and send `confirm` true only on their
                instruction. Keep calling until the phase is "done". Options: `images`, `redirects`, `news`, and `language`
                for a language version – for a multilingual site, import each language from its own address once the version
                exists. The header, footer, menus, cookie bars and forms of the old site are left out. Nested addresses
                (/services/heating/boilers) keep their structure: the pages are linked to their parents, and a parent
                the old sitemap does not list becomes an empty hidden page (the result lists them under `parents`, and the redirects
                written).

                The preview shows `starter_pages`: the installer's starter pages that an old address would take over. By
                default an untouched starter page at the same address goes to the trash for 30 days and the imported page
                takes its address; the home page is never replaced (the old home page arrives hidden beside it) and an edited
                starter page stays too. Keep one on the user's word with `keep_starter_pages` (old addresses, `["*"]` = all)
                or `replace_starter_pages` false. After the import the result says which starter pages were replaced, kept
                or renamed.

                Forms, questions and answers, tabs, videos, maps, embedded pages (booking, forms, players) and counters of
                the old pages arrive as their elements; what could not be read (a form a script draws, a video or sound file
                that could not be brought over, an unknown frame, a map without an address) is a bracketed placeholder on the
                page and a line under `attention` – go through those with the user. The documents an old page links (PDF and
                office files of the old site) and its video and sound files (`<video>`, `<audio>`, links to them) come into
                Media with the images, and an old page's title and share image become its SEO title and image.

                Read the rest of the result too: `addresses_in_use` lists old addresses that something on this site (a live page,
                news item, category, collection item, redirect or system address) already answers at – no redirect was written and no link changed, so decide with the user which
                one keeps the address (a redirect to the imported page is `save_redirect`, after you checked it is the right
                page). `stalled` lists pages that kept stopping the import and were skipped; the rest of the site came in –
                rebuild those by hand or import the site again later.

                **Another Talea site.** An administrator imports its export (the .zip archive of Export of the whole site) in
                Import and export. It replaces all content of this site; accounts and secrets never come over.

                ## 4. The look

                Read the old site's colours, fonts and corner radius and set them with `update_design_system` (`preset` or
                `design`; the keys are in `builder_schema`), or start from a finished look (`list_looks`, `apply_look`). Save
                repeated looks as shared classes with `save_classes` – check `list_classes` first. Show the user
                `preview_link` with `site` true. The look and the menus go live with `publish_look` only when the user asks.

                ## 5. Rebuild the pages

                An export carries only the text of a page made with a page builder, and an imported page from another platform
                takes this site's look. Rebuild each page, page by page (`list_pages` shows the imported ones, and
                `list_layout_queue` lists the imported pages whose layout is not rebuilt yet, 50 at a time, with the old
                address of each; tick a page off with `layout_queue` and `done` when its layout is rebuilt):

                1. Read the live old page with `read_old_page` (an administrator): without `format` you get its sections with
                   classes, inline styles, colours and fonts, with `format` "semantic" clean section HTML for `build_from_html`
                   (ask for one long section alone with `section`); the old site's connection can add the element tree. List
                   its sections: hero, benefits, services, references, call to action, contact.
                2. Call `builder_schema` once and reuse the site's classes, components and saved sections.
                3. Write semantic HTML (`section`, `h1`–`h3`, `p`, `ul`, `a`, `img`, `figure`, `blockquote`) and one `<style>`
                   block with rules of one class each and the tokens `var(--tl-…)`; breakpoints `@media (max-width: 1023px)`
                   and `@media (max-width: 767px)`. Keep the texts, images, buttons and links; leave out the builder's
                   wrappers, class names, scripts and shortcodes.
                4. Call `build_from_html` with the `id` of the imported page (tabs, counters, maps and embeds are read from
                   the HTML as its definition describes), fix single elements with `edit_build` and tick the page off with
                   `layout_queue` when it is done.
                5. The header and the footer: start with `apply_part_template` (`part` header or footer, `language` for each
                   version), then `edit_build` or `save_build` with `part`. The menus: `save_menu` (`location` main or footer,
                   `language`).
                6. Forms: `create_form` with the same fields and the same recipient, placed with the Form element (a form
                   element written inside the page becomes a form when the page is published). Pop-ups: `save_popup` (a new one is
                   inactive).
                7. Compare `preview_link` with the old page and fix the differences. The page stays a draft.

                ## 6. Products, references, people

                Content with many similar items belongs in a collection: `list_collection_presets`, then `create_collection`
                (a preset or your own fields), then `save_collection_item` for each item – it stays hidden; upload its images
                with `upload_file` first. On a multilingual site a translated item has the original's `slug` and its
                `language`. Build the item page template with the build tools and `collection`.

                ## 7. Old form entries

                Form entries hold personal data. Import them only when the user asks: read them on the old site and bring
                them over with `import_enquiries`.

                ## 8. Every old address keeps working

                The imports create redirects for what they brought over. Keep the same paths where you can and add
                `save_redirect` for the rest, including the redirects of the old site's SEO or redirect plugin.
                `list_redirects` shows addresses that ended in 404, each with a suggested target.

                ## 9. Check the move

                Call `migration_report` with the old `url`, then again with `report_id` until it is done. An old address that
                lands on a starter page is an error: once the imported home page is published, set it with `update_settings`
                (`home_page`), then the starter home page can go (`trash_page`). A form on every old page is reported once
                for the site, and a summary that says the old site was not reachable means none of its pages could be read. An
                old blog address that redirects to the news (`/news`), a category or a tag page is found; a news item's lead
                image counts as one of its images. Fix
                what it finds as drafts and run it again until no errors are left. Then run `site_audit` (sample content included), and
                `list_media_without_alt` with `update_media` for missing image descriptions.

                ## 10. Hand over

                Give the user: what was moved, what was not and why (variations, orders, accounts, scripts), the remaining
                warnings of the report, preview links of the main pages and `list_pending_review`. List what only an
                administrator can do in the administration: mail, the time zone, analytics and code for the page head,
                off-site backups and pointing the domain at the site. The site address (`site_url`, read-only) follows from the
                primary host name in Settings → Address and visibility (or `add_site_domain` / `update_site_domain` in multisite)
                once the domain answers, unless the server sets it (TALEA_SITE_URL).

                Publishing is the user's call. On their explicit instruction, with full access and the publishing permission:
                `publish_build` per page, `update_page` with `visible` true, `publish_look` for the look and the menus, and
                the home page with `update_settings` (`home_page`, a visible page). Record decisions and what is left with
                `write_notebook`.

                ## Known limits

                Tell the user these in the hand-over; none of them is a failure of the move.

                - A site import reads at most 300 pages, 40 images and 10 documents or media files per page, and a file up to
                  15 MB; a video or sound file larger than that, on another host or in another type (m4v, aac) stays in the old
                  site and leaves a placeholder.
                - Only files of the old site's own domain come over as documents, videos and sound; images may come from its
                  CDN. Nothing is ever linked from the old host after the move.
                - Pages behind a login, shop orders, accounts, comments, forms drawn by a script and anything a script builds
                  after the page loads are not read. Tag, category, author and search pages of the old site are not imported;
                  this site draws its own news, category and tag pages.
                - The layout of an imported page is not copied: the pages take this site's look and wait in the layout queue
                  until they are rebuilt.
                - A page that stopped the import twice is skipped, and an old address a live page already answers at gets no
                  redirect: both are listed in the result for a decision.
                - `migration_report` compares addresses, titles, descriptions, forms and the number of images; it does not
                  compare how a page looks, its scripts, or what the old site's search engine ranking will do.
                MD;
}
