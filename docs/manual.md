# Talea guide

For whoever runs the site: from installation through the page builder to connecting AI.

Talea is a hard fork of [Kaleta](https://kaletacms.com) by Miroslav Kaleta and contributors, and this guide started as Kaleta's.
Version numbers in brackets, such as (1.9) or (2.6), are the Kaleta releases in which a feature arrived. Where Talea works
differently – installation as a container, no updates from the admin, looks, member login, A/B tests – see the README
("What Talea changes").

## 1. Installation and first steps

1. Start the container ([docker/README.md](../docker/README.md)) and open the site; it leads to the installer. Without Docker, as in
   Kaleta: upload the files to hosting (PHP 8.5+, MySQL 8, MariaDB 11.4+ or PostgreSQL 18; Kaleta also runs on MariaDB 10.6), create an empty database and open `/install.php`.
2. In the form, choose a **starter site**: *Business website*, *Crafts and services* or *Consulting and agency*. Each brings
   its own style and Home, About us, Services and Contact pages built from ready-made sections with sample texts.
3. Choose **what you want switched on**: News, Forms and enquiries, Newsletter, Statistics, Redirects, language versions,
   the writing assistant… Features can be switched on and off at any time in the admin (**Features**); switching off deletes nothing. Bookings starts switched off. The **Official notice board** (posting and takedown dates, permanent archive, audit trail) also starts switched off; applying the Municipality blueprint turns it on, other organisations switch it on in Features. Switching it off hides it but never deletes notices or their log.
4. The installation also creates a hidden draft **Privacy policy** page in the site language, linked from the footer, the cookie bar and the form consent. Fill in the details in square brackets and publish it. A new page from the **Privacy policy** template (Pages → New page) follows what the site has switched on – enquiries, newsletter, statistics, analytics and marketing codes, maps – and fills in your company details. It is always a template to check, not legal advice.
5. The installer is in English and German. When it finishes, it shows the address for connecting Claude and
   a first prompt to try.
6. After logging in, **First steps** on the **Dashboard** guide you through: site appearance, company details, pages,
   the privacy policy and email.

The admin is at `/admin` (`/admin/<module>/<action>/<id>`, e.g. `/admin/appearance/looks`). Roles: an **administrator** can do everything, an **editor** manages content, a **news
author** writes their own news and may publish only with the publishing permission. In **Users → Roles** you can create
**custom roles** – a named set of sections (for example “Sales” with Enquiries only); changing a role updates all its members.
Three ready-made roles are a starting point: **Client** (pages, news, collections, enquiries and statistics – the look,
settings and users stay with you), **Writer** (news for someone else to publish) and **Enquiries only**.

**Help on every screen.** Next to the heading of each part of the admin, **How to use this** opens its article in this
guide (in the admin language, if the guide has it); in the builder the article is in Help (**?**). The admin speaks
Czech, English and German – each user chooses in **My account**.

**Getting around.** The magnifier next to the logo (or **Ctrl K** / **⌘K** / **/**) opens the quick search: the screens you opened
last come first, then every section, quick actions (New page, New form, New booking…), pages, news and single settings by the
name their form gives them (*Time zone*, *Sender address*, *Banner text*), which jump straight to the field. **+** (or **C**) lists
what you can create in one step. The bell shows what waits – new enquiries, bookings to confirm, drafts to publish, comments on
drafts, Claude's finished requests, files to approve – from every screen. **G** and a letter goes to a section (**G P** Pages,
**G E** Enquiries, **G S** Settings…); **?** lists all shortcuts. **Settings** has a search field of its own, on the overview
and in its sidebar. **Settings**, **Website** and **My account** lead back to the screen you came from, not always to Home.

**Building the site for a client?** In **Settings → General → Built and looked after by** fill in your name, website,
e-mail, phone and logo: the sign-in screen and the foot of the admin show the client whom to ask for help. Before
handing over, **Site audit → Before handing over** lists what is still missing – site e-mail, an SMTP server, an
off-site backup copy, company details, indexing, the site icon, tracking without a cookie bar, the security contact,
administrators without two-step sign-in or a passkey, the client's own account, your contact and background tasks.

**Signing in safely.** In **My account → Two-factor sign-in** you can add an authenticator app and passkeys, create new
backup codes when they run low, and choose **Sign in with a passkey only**: then the password alone or with the app code no
longer signs you in, only a passkey, or the password with a passkey or a backup code – and the same holds for confirming
changes. An older passkey that only works after the password offers **Register again**. Sensitive changes to other people –
a password, e-mail address or two-factor reset, a new administrator, giving someone every section, weakening the two-factor
or passkey-only setting – ask the administrator to confirm, and so do the changes that steer the whole site or its data: the head code of the site or of a
page, script addresses and cookie code, the connections to the assistant, the mailing service, the mail server and the CAPTCHA (including what
happens to forms while it is down), webhooks, backup settings, the site address (reset and invitation links are built from it), restoring a backup,
connecting a connector and importing or exporting a site – also the backups, exports and archive imports of the Sites and Owners screens. An operator's
row in a client's site has no password: it is asked to open the site again from the owner console. Claude cannot change the CAPTCHA settings, and the
site address only over a full-access connection. A save that is refused keeps the other fields; what you typed
stays in the form while you confirm: no confirmation is needed within 10 minutes of signing in, otherwise
type your password or press **Confirm with your passkey**. An administrator's own row in Users has no password or e-mail field:
those are changed in My account. If everyone with a passkey is locked out, see "Locked out by passkey-only sign-in" in
docs/DEPLOYMENT.md.

Changing the authenticator app or a passkey, turning two-factor sign-in off, or an administrator resetting someone's two-factor
sign-in signs that account out everywhere else, as a new password does (the browser you did it in stays). A backup code works
typed in capitals, with spaces or without its dashes. A link to set a password – an invitation, a reset, one an administrator
sent – ends when the account signs in or its e-mail address changes, and a reset request from the sign-in page does not replace
an invitation that is still valid. A failed sign-in is written to the change log without what was typed; a wrong second-step
code is logged too, and when an account is locked after ten wrong tries the alert e-mail (Settings → System status) tells the
administrators.

## 2. Page builder

Open the builder from **Pages → Builder** (or the “Edit here” link on the site). The middle is the **canvas – the real
page**, on the left the **Add / Structure** panel, on the right the properties of the selected element.

**On a phone** the builder does not fit; it offers **Change the texts** instead. Headings, texts, button labels, lists,
quotes, questions and the other texts of the page stand in one form, section by section, for each language version that is
built in the builder. **Save draft** keeps the changes for later; **Save and publish** (with the right to publish) puts the
whole draft on the site. Bold, links and lists stay, only the fields you changed are written, and nothing is saved when
somebody else changed the page meanwhile – the form then shows their text next to yours. Pictures, button links, forms,
components, collection lists, tables and the layout are changed in the builder on a computer.

- **Adding:** click an element or a ready-made section in the Add panel, or **drag it onto the canvas** – a blue line shows
  where it will land (a frame means inside a container). Hover over a ready-made section to see its preview.
- **Moving:** the **floating toolbar** above the selected element has a move grip (four arrows) – drag it elsewhere (Alt-drag
  duplicates). You can also drag in the Structure. On tablets and phones tap the grip and then the place where the element belongs.
- **Pulling instead of typing:** the selected element shows handles on the canvas. The **orange pills** are its padding (inside)
  and margin (outside) and the **purple pill** the gap between its elements: drag them, they snap to the site's spacing steps and
  show the step's name (Alt = both opposite sides, Shift = all sides, Ctrl/Cmd = a free value). The **squares** on the right edge,
  the bottom edge and the corner set the width (as a share of the row, e.g. 50 %, or a number of grid columns) and the minimum
  height. Select a column (or the row itself) and the **purple bars** between the columns set the ratio, e.g. 2 : 1 : 1.
  What you pull is written for the screen size selected at the top, so a change on Mobile never touches Desktop; a value
  that exists only for the smaller screen is marked with a dot in the Style panel and has a **Reset to inherited** button.
  The toolbar also offers align, duplicate, group into a container, delete and, by element, bold / italic / link / text size,
  replace image / description, button link / appearance.
- **Several elements:** Shift- or Ctrl/Cmd-click adds an element to the selection, dragging on empty space draws a frame around
  several; then move, align, duplicate, delete or **group** them (Ctrl+G, Ctrl+Shift+G ungroups). Drop an **image or video
  file from your computer** onto the page: it is uploaded to Media and inserted where you drop it.
- **Without a mouse:** arrow keys select the previous or next element, Ctrl/Cmd+Shift+arrows move it (at the end of a container
  it hops into the next one), Alt+arrows resize it by one step, **Enter** moves the focus to its handles (Tab walks them, arrows
  change the value, Esc leaves). Esc also cancels a drag in progress. Every handle works with a finger as well.
- **Text:** double-click a heading or text to edit it right on the canvas; longer edits in the **Content** panel.
- **Style:** the **Style** panel – layout, size, spacing, typography, background. At the top, switch **Desktop / Tablet /
  Mobile**: a value for a smaller screen overrides the larger one only there. The **Hover** and **Press** toggles set the look
  on mouse hover (and keyboard focus) and when pressed – separately for tablet and mobile too. A **typography style**
  (Section heading, Lead…) sets the font in one choice; compose a shadow or border with the pencil ✎ next to the field.
  Grids have a **grid editor**: columns, rows and named areas. **Copy style / Paste style** moves the look to another element.
  A **background image** fills the area by default. Under **Background and border**, **Background image size** shows it whole
  (*whole image*), at its *original size* or as a *repeating pattern*, and **Background image position** puts it in the centre,
  at a side or in a corner – each differently on tablet and phone. A position set there wins over the focal point you drag on
  the canvas; leave it empty to keep the focal point. Backgrounds that set neither look exactly as before.
- **Links in a text:** a Text element's **Links in the text** shows its links as the site does, without underline until the
  pointer or keyboard focus reaches them, or in the colour of the text around them.
- **Decorative images:** switch **Decorative image** on an Image, Gallery or Hotspots image that adds nothing to the content (a
  pattern, a flourish). It prints an empty description and is hidden from screen readers, so the description field and the
  pre-publish check for it go away. An image that is a link still needs a description: a link has to have a name, so it is
  flagged, in the pre-publish check as well as in the page check and the SEO marks of the preview. Imports and *build from HTML*
  never mark an image decorative; that is your decision.
- **Classes:** in the **Advanced** tab, give an element a class (e.g. `karta`). A class style applies to every element with
  that class across the site – ideal for a repeated look. In the class panel, **Custom CSS** belongs to the state you are
  editing (regular, hover, press, tablet, phone), so effects without a style field (`filter`, `clip-path`, `float`, a changed
  token) can be set per state; Claude's conversion from CSS keeps them too. Declarations that load files or leave a bracket or
  quote open are refused and named.
- **Shortcuts:** Ctrl+Z undo, Ctrl+Shift+Z redo, Ctrl+D duplicate, Ctrl+C / Ctrl+V copy and paste (even between pages),
  Delete removes, Esc selects the parent element, **?** opens help – where you can also start the **editor tour**.
- **Copy between Talea sites:** Ctrl+C puts the element into the system clipboard as text together with its classes and
  components; Ctrl+V in the builder of another Talea site inserts it (missing classes and components are created by an
  administrator, existing ones stay). Images still load from the source site over https – replace them from this site's Media.
  Without clipboard access use **More actions → Copy / Paste from another Talea site (as text)**. Every paste is checked by
  the server: **Custom HTML** is pasted only from a copy an administrator made on this site; from any other copy it is left
  out with a note.
- **Preview:** next to the device switch choose a **wide monitor (1920 px)** or zoom 50–100 %.
- **Display conditions** (Advanced): show an element only between two dates (a promo banner), only to visitors or signed-in users,
  only in chosen language versions, or only when the address has a URL parameter (`?utm_campaign=jaro`, `?variant=b`).
  A page with a date, sign-in or URL parameter condition is assembled for every visit instead of being served from the page cache.
  In a collection's detail template, inside a Collection list and in a component, **Only when one of these fields has a value**
  shows an element only when at least one of the ticked fields of the item is filled – "Phone:" does not stand over nothing.
  Outside an item (an ordinary page, a header or footer) nothing is ever filled, so the element never appears: the check before publishing
  says so, and names a field the item does not have (a typo).
  The item template Talea generates for a collection without its own template uses it for every field line.
  Below it, every **choice field** of the item (a choice from options, also a component's choice property) has a selector: **always**, **is one of** or **is not**,
  with the options to tick. "Is one of" shows the element only for the ticked options, "is not" hides it for them – a "Sold out" badge,
  a "Book now" button only for an open course. An item with no choice made counts as none of the options: "is one of" hides the element,
  "is not" shows it; an item that has no such choice field hides it for both. The condition compares the option as it is stored
  in the collection, never its translation, so it works the same in every language version. **Renaming or removing an option
  does not follow into the templates or the items:** an item keeps the old option until it is next saved, and saving it without choosing an option leaves it with none
  ("is one of" hides, "is not" shows) – so choose the new option in every item. A template keeps
  looking for the old one. Once an item has the new option, "is one of" the old option no longer shows the element for it and "is not" the old option
  no longer hides it. Update the templates and the items; the site audit (kind "Buttons, images and headings") names the templates that still use
  the old option, and the builder shows it next to the element when the template is opened or saved and in the check before publishing.
- **Saving and publishing:** changes save continuously as a **draft** – visitors see the published version until you
  press **Publish**. **Discard changes** restores the published version; **Versions** lists the last 20 publications.
  **Share** creates a link to the draft for a colleague or client: it opens without signing in, is valid for 1–7 days and is not indexed by search engines.
  If someone else edits the page meanwhile, the editor offers to load the newer version or overwrite it. Before publishing,
  a **check** flags buttons without links, images without descriptions, a missing main heading and low text contrast.
- **More elements:** icon, photo gallery with a viewer, tabs, accordion, carousel (optionally changing slides by itself, with a pause button, or cross-fading), map (loads only after a click),
  breadcrumbs, **counter**, **progress bars**, star **rating**, **countdown**, **social networks**, **search**,
  **back-to-top button** and **newsletter sign-up**. Sections support a **background video**, videos a **poster**,
  navigation a **mega menu** and background images **parallax**.

- **Gallery:** add photos to the list and/or pick a **Media folder** – its photos are added after the list and the page follows the
  folder (new uploads appear, removed ones disappear). **Layout:** *grid* (default, columns from Style → Columns), *masonry* (columns of
  photos in their natural shape), *justified rows* (every row fills the width at an even height), *slideshow* (one large photo with arrows,
  swipe and keyboard scrolling) or *grid, opens in full screen* (the viewer asks the browser for real full screen). A click, Enter or Space
  on a photo opens the viewer: arrows or swipe move, **Esc** closes it and the focus returns to the photo. Photos load lazily and keep their
  space (width and height come from Media), so the page does not jump. Give the gallery a **name for screen readers** and a description of every
  photo; the builder check and the Site audit flag a gallery without them. Claude sets the same fields (`layout`, `folder`, `label`) on the
  `gallery` element with `save_build` / `edit_build`.

- **Structured data:** the **Structured data** element (Advanced) puts markup for search engines into the page – a product,
  an event, a recipe, a job, an FAQ and about 30 other schema.org types. It shows nothing to visitors; on the canvas it is a
  dashed badge. Choose a type (the search field filters the list), fill in the form – required properties are marked with *,
  recommended ones are hinted – and watch the JSON-LD preview and the list of what is still missing. **Fill from page** copies
  the page title, description and image into empty properties. On the site the data joins the page's single JSON-LD block,
  linked to your company details. Claude reads the available types with `list_schema_types`, writes the element with the build
  tools and gets the missing properties in the answer; the Site audit lists incomplete nodes too.

A page that used to be plain text is converted by the builder automatically. You can switch it back to text in the page settings.

**Pages** have their own search-engine title, sharing image and a noindex option (page settings → Search engines and
sharing). A deleted page goes to the **trash** and can be restored for 30 days; **Duplicate** creates a hidden copy including the build.

**New page** starts from a card: a text page, a blank builder page, a page template (each card lists its sections), the sections a
look suggests (Looks → *New page with these sections*), **your own templates** or a copy of one of your pages. **Save as template**
in a page's menu (Pages) keeps a copy of its build as a template: New page offers it as a card, and *Your page templates* (linked
from New page) renames and deletes them; the template is a copy, so the page it came from and the pages started from it stay as they
are. Claude uses `list_page_templates`, `save_page_template`, `delete_page_template` and `create_page` with `page_template`.

## 3. Site appearance

**Site templates** (Appearance → Site templates) are finished designs, not only colours and fonts: a look with its header and
footer plus pages composed for it – Portrait (photography and art), Workshop (trades) and Editorial (consultants and agencies).
Each card shows the template's real home page. *Use this template* puts its look into the draft look and its pages into drafts:
on your own pages where they match (the home page, a page of the same name, never one that already has unpublished changes),
otherwise as new hidden pages. Texts are placeholders in square brackets and photos are tinted frames until you choose your own;
nothing is public until you publish. With several sites, **New site** offers the templates for an empty site: the template waits as
drafts until you first open the new site. Claude uses `list_site_templates` and `apply_site_template`.

**Appearance → Site appearance** changes the whole site at once. Two words, used the same way everywhere: a **starter
site** is sample content plus a style (you choose it at installation), and a **style** is a ready set of colours, fonts,
sizes and corner radius. Talea has no PHP themes since 1.6 – the look comes only from Site appearance, shared classes and
the builder.

The page has tabs:

- **Style** – pick a style in one click, then fine-tune it in the other tabs. The style your site is using is marked
  *current*. For a look built from your brand, ask Claude – it saves colours and fonts to the design system.
- **Colours** – primary, secondary, text, background, surface. Shades are derived automatically. The **Readability** block
  checks WCAG contrast; change any pair marked in red.
- **Dark mode** – off (always light), matching the visitor's device, or always dark – with its own text, background and surface
  colours. A **switcher for visitors** adds a light / dark / match-device choice to the header next to the languages; the
  choice is remembered in the visitor's browser. The browser’s toolbar takes the background colour of the look shown.
- **Fonts and sizes** – heading and text fonts (also your own WOFF2 files), base font on phones and monitors, heading ratio,
  content width, and the **typography styles** (Main title, Section heading, Lead…) you pick for elements in the builder.
  The pickers list system fonts (nothing to download) and a **font library** of 28 open-source families – sans-serif, serif,
  display, monospace and handwriting – with a sample under each picker and **suggested pairs** with a "use this pair" button.
  The fonts live on your own server: visitors contact no font host, no consent is needed, and the site loads only the one or two
  families you chose (the files for text and headings are preloaded). Latin and Latin-extended: English, German, Czech and
  Polish letters all render in the chosen font. Over Claude, `update_design_system` takes the family name, e.g.
  `{"font_heading": "Playfair Display", "font_body": "Source Sans 3"}`. Your own WOFF2 files keep working next to the library.
- **Shapes** – corner radius for buttons, cards, images and form fields.
- **Logo and icon**.
- **Import and export** – download and load the look in the W3C Design Tokens format (DTCG) for Figma or Tokens Studio.

On the right is a live preview of the home page (desktop / phone). Nothing is saved until you press Save.

**The draft look.** A change of the design system, of a shared class or of a menu does not reach visitors at once: it goes
to one **draft look** – from Site appearance, the builder, the menu editor and Claude alike. While there is one, every
admin screen shows a bar with what it changes and three buttons:

- **Preview the whole site** – a signed link that shows the site with the draft look and with the drafts of all pages and
  site parts, for you or a colleague (valid for a day). A bar at the top of the preview ends it.
- **Publish the look** – everything at once. The look before is kept under **Site appearance → Import and export →
  Earlier looks** (the last 20); **Back to this look** loads it into the draft again.
- **Discard** – the published look stays.

A brand-new shared class applies at once – it changes nothing that is already published, and new pages need it.
Class names starting with `tl-` belong to Talea's own elements and cannot be used for shared classes or on elements.

## 4. Site parts: header, footer, wrappers, pop-ups

**Appearance → Site parts.** Until you publish a part from the builder, its built-in default design is shown.

- **Start from a template:** four headers (logo left and menu right, centred logo, with a contact bar, minimal), four
  footers (columns, compact, with the imprint, with a call to action) and plain or extended wrappers. A template is a
  clean skeleton – colours, fonts and spacing come from your design system. It goes into the part's draft, so the site
  changes only when you publish it; check it on the whole site with **Preview the whole site**.

- **Header and footer** appear on every page. The **Logo**, **Navigation** (hidden behind a button on phones) and
  **Company details** elements fill themselves.
- **Wrappers** (news item, news list, 404 page) add sections around content the system assembles. The **Page content**
  element marks where the system inserts it.
- **News item wrapper:** it can place parts of the news item itself. Write `{{title}}`, `{{date}}`, `{{category}}`,
  `{{category_url}}` (a link), `{{image}}` (the cover, as the source of an Image) and `{{image_caption}}` into headings,
  texts, links and images, then switch on **Leave out the news item’s title …** on the **Page content** element so nothing
  appears twice (the author goes too and has no placeholder). **Show only when filled** works for the same fields, for
  example a section only for news with a cover. The builder shows the newest news item, or a sample while there is none,
  and its check warns when the page would have no main heading or two. A **News** element on a news item page leaves out
  the item being read.
- **Variants:** for the header and footer, choose **Add variant**, name it and tick the pages. The variant applies only
  there. An empty variant hides the part – handy for a landing page.

**Appearance → Menu** builds the main menu and the footer menu: pages, custom links, news and groups, with one submenu
level under each item. Reorder by dragging or with the arrows. Until you save it, the menu is built from pages “in navigation”.
Leaving the page with unsaved changes asks first.

**Appearance → Pop-ups** are windows over the page – a newsletter sign-up, a download for an e-mail, an announcement
bar, a discount or an event. Start from a ready-made template, build the content in the builder and publish it; then set
in **Settings** when and where it shows and turn it on.

- **Type:** a window in the middle, a slide-in panel in the corner, a bar at the top or bottom, full screen, or a
  flyout: a pill in the bottom left or right corner that stays on screen (a bar along the bottom on a phone) – the
  *Contact flyout* template creates it with a contact form panel its button opens; corner panels open on the flyout's side.
- **Trigger:** after a number of seconds, after scrolling part of the page, when the visitor is about to leave, after
  seconds without activity, after a number of pages in the visit – or only by a link or button to `#popup-<address>`
  (that link opens the pop-up at any time).
- **Where:** the whole site, or selected pages, collection item pages and news; a language version, a period, phones
  or computers only, visitors from a campaign (`utm_*`) or from a given site.
- **Frequency:** once per visit, once every N days, until the visitor closes it or sends the form in it, or every time.
  The visitor’s browser remembers it – no cookies.
- **Results:** views, closes and conversions (a form sent or a newsletter sign-up in the pop-up), counted without
  cookies. A form in a pop-up lands in Enquiries like any other.

Escape and the × button close every pop-up, focus moves into a window and returns afterwards, animations respect
reduced motion, and a pop-up waits until the visitor has dealt with the cookie bar.

## 5. Components

Save a block you use in several places (a service card, a contact strip) as a **component**: select it in the builder and
click the “Save as component” icon in the panel header. Edits in **Appearance → Components** apply everywhere.

Whatever should differ between uses, set as **properties** (e.g. Heading, Link) and insert them into the component with
a `{{heading}}` tag. For each use, fill in the values in the Content panel; an empty field means the default.

## 6. Collections

**Content → Collections** are lists of similar things with their own fields – testimonials, team, products, branches, a price list.

1. Create a collection and its fields (short text, longer text, formatted text, image, link, number, date).
2. Add items.
   To reorder them, type new numbers in the **Order** column of the item list and press **Save order** (smaller =
   earlier).
3. In the builder, insert a **Collection list**. Its inside is the template for one card – put `{{nazev}}` (name),
   `{{url}}` (item page) or your own field tags into texts, images and links. The Content panel shows the available tags.

The list supports **sorting** (also by a field, e.g. price), a **fixed filter**, **filter buttons** for visitors and
**pagination**. On an item page the filter value can be a field of the item (`{{group}}`, related items); when that item
leaves the field empty, the list shows its empty text (or nothing) instead of the whole collection. The builder's check and
the site audit warn about such a filter on a page that has no item to read from. When you enable **item pages** for a collection, each item gets an address `/collection/item`; design that
page in the builder via **Detail template**.

On a site with **language versions**, give each item a language. A translated item keeps the same address, e.g.
`/compare/wordpress` and `/de/compare/wordpress`; the language switcher and `hreflang` link the two. Each further
language has its own **Detail template (DE)**. It starts as a copy of the default template, and until you publish it,
items in that language use the default one. The breadcrumbs lead to the translation of the page with the collection's
address (for `/compare`, e.g. `/de/vergleich`).

**Item pages are full pages (1.9).** Each item has **Search engines and sharing** like a page: its own title for search
engines, a description, a sharing image and *Hide from search engines (noindex)* – a noindex item stays reachable but is
left out of search engines, the sitemap, `llms.txt` and site search. Without them the name, the beginning of the first
longer text and the first image are used. A hidden item can **publish itself** at a set time, and every save keeps the
previous version in the **Item history** (the last 20), one click brings it back.

**Structured data for search engines:** in the collection settings say what the items are – a service, a person, a
product, an event or a question with an answer – and which fields fill the properties (price, job title, start…).
Item pages then carry schema.org data next to your company details. An offer needs a price field and a currency.

When you change the address of a collection or of an item, lists, forms and other things on the site that name it keep
working. If the item pages were public, the old addresses redirect to the new ones (Redirects extension) and links on your
site are updated; a redirect you made yourself is left as it is. Hidden items get no redirect.

**In the admin menu:** every collection with *Show in the admin menu* (in its settings, on by default) has its own link in
the main menu under the heading **Collections** – at most 8, by name – so its items are one click away from every screen;
the others are in Content → Collections. Ctrl/⌘ K finds every collection by its name. The list of items filters by
language version and by each choice field.

**Courses and registrations.** The **Courses** collection (and **Events** without repetition) takes registrations with seats.
Per course you set the capacity, whether a registration takes the seat at once or is a request you confirm first, how many
seats one registration may take and whether a full course offers a waiting list. A course card shows the start (or "running
since"), the places left and the price. Open **Registrations** on a course to confirm, decline or cancel a registration, move
someone up from the waiting list, print the list or cancel the whole course: you can offer up to three other courses, and each
person gets a personal link that takes a seat there with the same number of people. A freed seat moves the first person on
the waiting list up. Registrations are enquiries, so the retention period of enquiries applies to them, and Claude can do
all of it over the connection.

## 7. Forms and enquiries

The **Form** element (or the *Enquiry form* section) adds an enquiry form. In the Content panel you set the fields (text,
email, phone, list, radio buttons, several ticked options, date, number, consent, and a hidden value – e.g. the product the
form is about, sent with every enquiry but never shown), button text, thank-you message or thank-you page, a confirmation
to the sender and the notification email. A part of the notification addresses that is no e-mail address is skipped, and
the form says so: at the field in the builder, in the check before publishing, in Claude's check and in the site audit; a
form that notifies nobody, on a site without its own e-mail, is reported the same way. An enquiry recognised as spam does not
count in Statistics, the monthly report or the usage figures. Hidden fields and a submission limit fight spam without CAPTCHA or cookies.
If spam still gets through, **Settings → Privacy and cookies → Spam check for forms** adds hCaptcha, Google reCAPTCHA v3 or
Cloudflare Turnstile on top (2.6): the provider's script loads only on pages with a form, the answer is checked on the
server, the secret key never leaves the admin, and a single form can opt out in its settings.
The site can also send each new enquiry to a CRM or Make/Zapier (Settings → Webhooks → New enquiry webhook); conversion
tracking gets a `talea:form_sent` event (and a `dataLayer` entry).

**Quick check with an estimate (quiz).** A form can ask a few questions and answer with a first price – put the section
*Quick check with estimate* on a page, or turn any form into one. Use **Step** fields to split the form into screens (a
progress bar shows where the visitor is). A single-choice or several-choice question can show **image tiles** or **icon
tiles** (one image from Media or one icon per option, in the order of the options), a number can be a **slider** (lowest,
highest, step), and **Time range** counts the hours from – to (22:00–02:00 is four hours). "Go to the next step when an option
is chosen" saves a click on single-choice questions. Options carry amounts as `Label | 1200`; the **Price estimate** field adds
them up and shows a range (percent below and above, rounded to a multiple, with a lowest amount) and a breakdown.
Texts in square brackets in the starter section are placeholders: replace every one with your own wording and amounts.

*Show the estimate* has two modes. **While answering** shows the running total, and a result variant chosen by a rule appears
at the estimate as soon as the answers lead to it (without "show the amount" it takes the estimate's place); the enquiry stores
the variant's heading. **After the visitor sent their contact details**
puts no amount in the page at all: the visitor answers, leaves name and e-mail, and is taken back to the same page, where the
result appears at the form. The result belongs to a signed link that works for 24 hours; after that, or if the enquiry was
deleted or anonymised, the visitor sees "This result is no longer available." with the form's button, never any contact
data. A thank-you page does not apply in this mode. If the form sends a confirmation, it can carry the result (the heading,
the chosen options and the breakdown, never what the visitor typed). The enquiry stores the answers plus two entries, the
result and the breakdown; the notification, CSV, webhook and CRM delivery work as before.

**Edit logic…** at the form opens a screen with three tabs. **Rules**: each rule is a readable sentence in run order (drag to
reorder) – if *all* or *any* of the conditions hold (is, is not, contains, greater, smaller, between, weekday, month, empty),
then add an amount, add an amount times a number, multiply the total, skip a question, show a question only then, or choose a
result. A rule that names a question or an option which no longer exists is marked as broken and does nothing until you fix
or delete it; renaming a question keeps its rules working. **Results**: the result variants (heading, text, show the amount
or not, a button with a link, an image) – for example "we make you a personal offer" for a case the price cannot cover.
**Try it**: answer the questions and see which questions are visible, every line of the breakdown, the total, the range and
the result, computed by the server from the current draft. Claude does the same over the connection: it reads and writes
the rules with the page build and checks a quiz with `try_form`.

**Where visitors drop out.** Open **Enquiries → Forms** and a form: for each step it shows how many of the visitors who started
reached it, and points out the weakest step. Counting starts with the visitor's first answer; steps skipped by a rule send
nothing; nothing is stored about the person (no cookie, no answers, no amounts). Claude reads the same numbers with
`get_stats` (key `form_steps`).

**Google Tag Manager** (Settings → Analytics, 2.6): enter the container ID (`GTM-…`). Consent mode is built in – with the
built-in cookie bar the container starts only after the visitor allows analytics or marketing. Talea sends conversion
events to the data layer: `generate_lead` (a form was sent), `sign_up` (newsletter), `popup_conversion`, `click_phone`,
`click_email` and `file_download`. The tab offers a container template with these triggers and GA4 and Google Ads tags
to import into Tag Manager.

**Settings → Webhooks** holds both webhook addresses (a new enquiry, a published news item). The call goes out right after
the page is sent, so a slow receiver never delays a visitor, and every call is signed: the headers `X-Talea-Timestamp`
and `X-Talea-Signature` (`sha256=` HMAC-SHA256 of `timestamp.body` with the signing secret shown on the tab) let the
receiver check that the call came from your site. The **delivery log** shows every call; a failed one is retried after 1,
5 and 30 minutes and 2 and 12 hours, and a given-up call can be sent again with one click. **Send a test call** checks the
connection. Webhook addresses and the secret are never available over the Claude connection.

**Texts visitors read.** Under **Settings → Messages** every e-mail and confirmation text of courses and appointment bookings
starts from a template; change the wording, the subject or both, per language. Placeholders such as `{name}`, `{course}` or
`{appointment}` are filled in when the text is sent; a placeholder that does not exist is refused when you save, and a link
whose placeholder is missing is added at the end. Once online cancelling has closed, a booking or table confirmation leaves out the
paragraphs with `{cancel link}` or `{cancel deadline}` and gives your phone and e-mail (Business details) in their place, also in your own
text; a sentence about cancelling without one of these placeholders stays as you wrote it. **Back to the template** removes your change, and **Send me a test** mails the
saved text to your own address with example values. Texts that were set on the Bookings screen moved here unchanged.

**Booking requests.** A service that needs your confirmation turns a booking into a request: accept it, decline it or propose other
times. The requests waiting for you are on Home, and the menu counts those that can still be accepted. Once the requested time has
passed it can no longer be accepted; you can still propose other times or decline. A request nobody answered is closed a day after
its time and every proposed one, as *expired without an answer*: the customer gets no e-mail, and the monthly report counts it on
its own. **Book an appointment** on an enquiry opens a new booking with the sender's name, e-mail and phone filled in.

**Table reservations.** The feature **Table reservations** (off by default) is for restaurants and bars. Under **Reservations → Areas**
(administrators) you set up each room, terrace or bar: the seats at the same time, the grid (15, 30 or 60 minutes), how long a table
is held, opening hours per weekday with several shifts, days off, the longest party that can reserve online, the lead time, the
horizon, the cancel deadline and from which party size a reservation is a request you answer. Put the **Table reservation**
element on a page: a guest chooses the party, the day and a time, gives name and e-mail and gets the confirmation with a
cancel link and a calendar file; a full time stays visible and says so, and the form works without JavaScript. A request is held
until the earlier of 48 hours and two hours before the table, then it closes as expired and the guest is told. The **day list**
under **Reservations** shows one day with how full it is; the team marks who came or did not (with an undo), cancels, edits, accepts or
declines requests (the open ones of all days are listed on top) and enters a reservation taken by phone or at the door, with a
warning before a full time is overbooked. The texts are under **Settings → Messages**. With the Reservations section Claude can read
the free times and the reservations (personal data, every read is logged), enter one, accept a request or cancel (each e-mails the
guest, so it takes two steps) and, for administrators, set up the areas.

Submitted messages are in **Enquiries → Inbox**: status (new, read, waiting for the customer, resolved), reply by email, CSV export. A deleted enquiry
goes to the **Trash** tab of the inbox and can be restored for 30 days; then it is deleted for good with its attachments. **Enquiries → Forms**
lists every form of the site – on which page, site part, pop-up or item template it stands, whether it is published or only in a
draft – with its answers; open a form to see its answers as a table, one column per field. A form that is no longer on any page
stays in the list while it has answers. Bookings sit in the same section: an enquiry or a booking is a lead, not yet a customer. The main menu
shows how many new enquiries (and bookings waiting for a confirmation) there are next to the item; on a phone a dot on the
Menu button says something waits. When the form is on the
page an ad or a newsletter links to, the enquiry also shows the **campaign** from the address (`utm_source`, `utm_medium`, `utm_campaign`…) –
in the admin, the notification email, the CSV and the webhook, without cookies. Enquiries
contain personal data, so they are deleted automatically after a set number of months (24 by default).

**Waiting for the customer.** After you replied by e-mail, choose **After replying → Waiting for the customer’s answer** at the
enquiry (the other choices are *Resolved* and *Still open*). The enquiry moves to its own tab, shows how many days it has been
waiting, and still counts as open work. It comes back to *read* when you press **Customer answered**, or by itself when a new
enquiry from the same e-mail address arrives; marking it as spam or anonymising it ends the waiting too. Claude sees the state
(`waiting`, and `waiting_days`) in `list_enquiries` and sets it with `update_enquiry`.

**Saved replies.** **Enquiries → Saved replies** keeps short answers you use again and again, up to 30 for each language
version. Open an enquiry, choose one under *Saved reply* and press **Fill the drafted reply**: the text goes into the
drafted reply with `{name}` (the customer), `{topic}` (what the form was about) and `{company}` filled in. Talea never sends
it; you read it and reply by e-mail. Administrators and editors write the replies; Claude can read them with
`list_saved_replies` and use one as the base of the draft it saves with `update_enquiry`.

**Files in forms.** A **File** field takes one file up to 10 MB, but never more than the server accepts
(`upload_max_filesize` and `post_max_size`). The visitor's browser checks the size before sending. A request the server
drops because it is too large (PHP then receives no form at all) no longer loses the answers silently: the visitor is sent
back to the form with a message that names both limits, and a file that is too large, of a type the form does not take or
missing says so at its field. Site audit, the builder's check and Claude's check warn when a form allows larger files than
the server accepts, and **System status** warns when the PHP extension *fileinfo* is missing (without it a file's type is
recognised only by its first bytes, for PDF, images, ZIP and Office files). Each download of a file from an enquiry is written to the
**Change log** with the person and the file. If the server cannot write a file into `storage/attachments` (typically wrong
ownership after a move), the enquiry is still saved and e-mailed, says at the field that the file could not be stored, and
an error event is recorded.

**Where leads came from.** Turn on **Settings → Cookies → Remember where leads came from** and every enquiry and newsletter
sign-up also records the **first page of the visit**, its campaign and the site that sent the visitor – even when the form
is on another page. It is remembered for the visitor's browser tab only, and only when they allow marketing in the cookie
bar (turning it on adds that choice). **Statistics** then show which pages, campaigns, first pages and sites bring
enquiries and sign-ups, with conversion rates, next to visits, devices and pop-up conversions; Claude reads the same
report with `get_stats`. A browser that sends the Global Privacy Control signal counts as "only necessary" without the bar
asking.

The **Embed** element shows a booking calendar, a form or a player from Calendly, Google Calendar, Google Forms,
Microsoft Forms, Tally, Typeform, Airtable, Spotify or SoundCloud – paste the address you share, choose the height. It
loads only after a click, so the page sends nothing to the service before that, and a link to the service is always next to
it. An administrator can also add **code to the head of one page** (Page settings → Search engines and sharing), e.g. the
conversion tag of a landing page.

The **Newsletter** extension adds a **Newsletter sign-up** element: visitors enter an e-mail and confirm it by a link
(double opt-in). Confirmed addresses are in **Content → Subscribers**; export them to CSV, including the unsubscribe
link, for your mailing tool.

Or connect the mailing service you already use in **Features → Newsletter**: Brevo, MailerLite, Mailchimp, Ecomail,
SmartEmailing, or any other service through a webhook (Make, Zapier, n8n). Enter the API key and the list; every confirmed
subscriber is then added to the list, and an unsubscribed one removed from it. The transfer runs in the background and
failed attempts are repeated; **Subscribers** shows the state of each address and can send all existing ones at once.
After a change of the service or the list, nobody counts as added any more: send them with that button. Removals that were still waiting go to the
service and list they were meant for.

**Content → Newsletters** sends your latest news to confirmed subscribers straight from the site. There is no e-mail
builder: one template follows your design system – colours, fonts, corner radius and logo – and holds a subject, a
preview text, an introduction, the latest (or chosen) news items, an optional button and your company details with an
unsubscribe link. Save the draft, check the preview, send a test to yourself, then send now or at a set time (sending
needs the publishing permission). Two things must be set up first, and the screen tells you when they are missing:

- an **SMTP server** in **Settings → Mail** – Brevo, Amazon SES, Mailgun or your own mailbox; bulk mail through the
  hosting's `mail()` would end up in spam. Set **Newsletters: e-mails per hour** to your service's limit;
- **cron** calling the tasks address from **Settings → Health** every few minutes: the e-mails go out in batches on each
  call, so a newsletter never stalls on a quiet site.

**Duplicate as a new draft** starts from any newsletter, also a sent one: subject, texts, news items, button and language are
copied, chosen news items that are not published now are left out (the page says so), and you choose the audience and the time
again. Chosen news items stay chosen, in their order, however old they are.

Every e-mail carries the subscriber's own unsubscribe link and one-click unsubscribe for mail clients. Nothing tracks
opens; links to your site carry `utm` parameters, so **Statistics** show the visits a newsletter brought. The list of
recipients is kept only while sending – afterwards only the counts and dates remain. Claude can draft newsletters and send
tests too, and sends to subscribers only when you ask.

- **Who is written to.** Addresses that unsubscribed, were erased on request (Enquiries → Personal data) or bounced for good are
  never written to; the newsletter counts them as *Skipped*, so recipients = sent + failed + skipped. A refused mailbox
  (an address that does not exist) is remembered as bounced – but only when the mail server accepted other mail in the same
  run, so a wrong server setting never fills the list. In **Subscribers** each such address says why it gets nothing, and an
  administrator can send to an *unsubscribed* or *bounced* address again; an *erased* one stays erased for good – it never
  receives a confirmation or a newsletter again, and the sign-up form answers the same for every address, so nobody learns who
  was erased. Who is kept off the lists is stored as one-way fingerprints, never as addresses, and a restored backup does not
  bring anyone back.
- **Pause, resume, cancel.** A sending newsletter can be paused (Claude may do that too) and resumed or cancelled by a person with
  the publishing permission; cancelling drops what was not sent. When 5 of the last 50 e-mails fail at the mail server, the
  newsletter pauses itself and the author gets an e-mail – check **Settings → Mail**, then resume it.
- **The sender in the footer.** Every newsletter names who sends it – company name, postal address, company ID and register entry from
  **Business details** – says why the reader gets it (your own wording in **Settings → Mail**, one for each language version) and links
  the privacy policy of the newsletter's language version, next to the unsubscribe link. Without the company name and the postal
  address nothing is sent – also not at the planned time of a scheduled newsletter: if the details were cleared in the meantime it
  goes back to a draft and says why. Addresses that bounce for good do not count towards the 5 failures that pause a send.
- **Audience.** On a site with language versions a newsletter goes to everyone or to the subscribers who signed up in one language
  version. The number on the Send button is the number sent: when it changed before the click, nothing is sent and you confirm
  again. A scheduled newsletter keeps its audience and is counted again at its time; if the site no longer has that audience, it
  goes back to a draft with the reason and is never widened to everyone.
- **A news box on a form.** Add a field of the type *checkbox (news sign-up)* to a form with an e-mail field: one optional box with
  your own wording, never ticked beforehand and never required. A tick only sends the confirmation e-mail; the person is a subscriber
  after the link in it. The wording they saw, the page and the form are kept as the proof of the consent and shown in **Subscribers**,
  in the CSV and in the personal data export.

## 8. Company details

**Business details:** registered name, business type, company ID, VAT ID, address, phone, **opening hours** (one per
line, e.g. “Mo–Fr 8:00–17:00”, “Sa 9–12”, “Su closed”), map link and coordinates. Day names and the word for closed are
understood in English and in the site’s default language (German, Czech, Slovak, Polish, Spanish, French, Italian):
on a German site “Di–Do 9–17” and “So geschlossen” work. The same letters can mean another day in another language, so
check the hours after changing the site language; Business details says when it can no longer read them. The **Company details** element shows
them anywhere on the site and search engines receive them as structured data – so Google shows your hours and address.
For an **imprint** (legal notice, Impressum) fill in the commercial register entry and who represents the company, then
create a page from the **Imprint** template (Pages → New page) – the Company details element in *Imprint* mode lists all
filled-in details of the operator.

If the site cannot read its data (a database fault), it claims nothing it does not know: opening hours, “open now” and free
booking or reservation times are left out rather than shown as usual, the page is not kept in the page cache, nothing is sent
to Google, and the error is written to the error log (storage/log/errors.log).

## 9. News, SEO and languages

**News** is the company blog: categories, tags, scheduled publishing, trash, version history. SEO takes care of itself
(sitemap, canonical URLs, structured data, `llms.txt` for AI search, and every page, news item and collection item as plain Markdown at its address + `.md`, e.g. `/services.md`). With **Instant indexing** on (Search engines → Overview), new, changed and removed pages are reported to search engines within minutes. Enable further language versions (`/de/…`) under
**Features → Language versions** and pick the languages in Settings – around forty languages, including all EU languages. British English, Austrian German, Brazilian Portuguese and Traditional Chinese are offered as regional versions (`/pt-br/`; search engines get `pt-BR`): they use the texts and number format of their language. An import keeps a regional language unless the site already has that language without the region (an `en_GB` export into an English site stays English).
Visitor texts (Search, Read more, forms, cookie bar) are translated into Czech, English, German, French, Spanish, Italian,
Polish, Slovak, Arabic, Portuguese (European, with a Brazilian version), Chinese (Simplified and Traditional) and Hungarian;
other languages show them in English, with dates in their own format, and Settings says so under the language. Arabic, Hebrew,
Cyrillic and Greek versions are checked against the fonts: Site appearance and the Site audit warn when the heading or text font
has no letters for them and name fonts that have. The installer lets you choose the site language separately from the admin language.

German has two forms of address, informal (du) and formal (Sie), chosen separately for the admin and for the site; both are
"du" unless you choose "Sie". The admin follows each person's choice (**My account → Form of address in German**; the installer
asks too). The texts for visitors follow **Settings → General → Form of address in German**, so you can use "du" in the admin and
still address your customers with "Sie". Claude writes German texts for visitors in the form of address of the site, whatever the admin speaks to you.

**Site search.** `/search` gives one list of pages, collection items and news, best match first, with the found words marked in a short excerpt and a true count (“Showing the best 100 of 340”). Capitals, accents and the German ß do not matter (“strasse” finds Straße, “lodz” finds Łódź), Cyrillic, Greek and Chinese, Japanese and Korean text are searched as they are, and there is no word stemming. A query needs a word of three characters (one is enough in Chinese, Japanese and Korean). Only what a visitor may see is found: published, not hidden from search engines (news too), not password protected, not for members only, in the language version of the page. What a page shows only to signed-in people or only on certain dates or addresses is not part of its searchable text. After an update the site fills its search in the background, a slice a minute; System status says how much is still missing. Claude searches the same way with `search_site`, and `list_pages` takes a `search` to find pages (hidden ones too).

**What visitors search for.** **Statistics** list the most searched words and the words that found nothing – the content your site is missing. Only the words are kept, without cookies and without anything about the visitor, for 400 days; signed-in people, crawlers and previews are not counted, a visitor adds at most 100 searches a day, phone numbers and other long numbers are not kept, and nothing is counted while Statistics are switched off. `get_stats` gives Claude the same lists.

System addresses are the same in every language: `/news`, `/news/category/…`, `/news/tag/…` and `/search`. With a custom
news address (**Settings → General → News URL**) `/news` redirects permanently to it, so old links and search rankings keep working.

**Translating with Claude:** ask Claude to translate a page or the whole site. Over the Claude connection a translation
starts as a copy of the original page's build, so the layout stays the same and only the texts and links change. The
header and footer of a new language start as a copy of the default language's ones.
A language whose home page has no published translation yet is not offered to visitors: it stays out of the language
switcher, `hreflang` and the sitemap until you publish its home page, so you can prepare a translation in peace.
`hreflang` names only versions search engines may index: a translation with a password, hidden from search engines or for
members only is left out of it, while the switcher still leads there. The news lists of the versions are linked to each other.

**AI search engines and assistants** (Settings → SEO and GEO) has three choices: *allow* (content may appear in AI answers,
training included), *answers only* (AI may cite the site with a link; robots that collect training data are asked to stay
away) and *disallow*. It writes `robots.txt`, a request well-behaved robots respect, not a technical protection. Ordinary
search engines are not affected. Gemini has one switch for its answers and for training, so *answers only* turns off both.

Photos in news and page texts, like gallery photos, open in the viewer with a click, or from the keyboard with Tab and Enter
or Space.

On the first visit, a visitor whose browser prefers one of the site's languages is sent to that version of the page (when it
has a translation); their choice in the language switcher is remembered in the browser, without cookies. Search engine
robots are never redirected. The switcher sits next to the menu by default; to move it to the footer, add the **Language
switcher** element to the footer (a dropdown that opens upwards) and turn off *Language switcher* on the Navigation element.

## 10. Writing assistant and Claude

Administrators set up the AI under **Settings → AI**. Enable the **writing assistant** under **Features** – it uses your own key. Then choose a provider
(Anthropic Claude, OpenAI, Google Gemini, Mistral), enter the API key and model under **Settings → AI → Your own AI key**. The **Instructions for the AI**
and the **Guardrails for the AI** are on the same screen; the instructions (brand voice, words to use or avoid) hold for the writing assistant and for
every Claude connection alike. The hourly limit of changes counts everything one person's Claude connections change together (stopping a
newsletter – pausing it or taking back its schedule – always works and does not count), and
each person's changes form their own sessions to undo (**Change log → AI sessions**), even when two colleagues name their connections alike.
Connecting Claude is a screen of its own for everyone who signs in: **AI → Claude connection**.
The assistant only suggests. Text goes to the provider only when you click an assistant button.

- In the builder: **✨ Create a section with AI** (describe what it should contain) and **Rewrite with AI** on element text
  (shorter, longer, more formal, friendlier, fix mistakes). Check the result and fill in facts yourself. Ctrl+Z undoes the change.
- In news: headlines, intro, SEO description, tags, proofreading, image descriptions and translation into another site language.

The **AI connection (MCP)** is switched on in new installations (under Features on older sites). Then:

- **Connector in the Claude app (recommended):** in Settings → Connectors add a custom connector with the address
  `https://your-site.com/mcp`. Claude sends you to the website to sign in and confirm access (OAuth), nothing to copy.
  Connected apps are listed (and can be disconnected) in **My account**. This needs the site on HTTPS. A site in a
  subfolder works too – the Claude app finds the sign-in there; for a tool that does not, use a personal token.
- **Claude Code:** run the command below and confirm access in the browser. Alternatively, create an access token under
  **My account** and add `--header "Authorization: Bearer <token>"`.

```bash
claude mcp add --transport http talea https://your-site.com/mcp
```

**Tool sets.** A connection lists all its tools, or a set that lists the tools of one job first: **Essentials** (pages, the
builder, collections, media, the look and the audit), **Migration** (the import of an old site, reading old pages, the
layout queue, redirects, media, forms and the migration report) or, on the console of your sites, **Fleet console**.
Claude finds every other tool it may use when it needs it. Choose the set on the consent screen or change it in **My account →
Change the tool set**. A tool set only decides which tools Claude sees first – what it may do still depends on your role and
the access you chose.

Claude then builds the whole site with your account permissions: it sets the look (colours, fonts, shared classes),
uploads images and fonts to Media, assembles pages, the header, the footer and the item page of collections, fixes single elements by id, sets the site
name, company details and redirects from old addresses, and writes news. It can also create header and footer **variants** for
selected pages, set a page's parent, language version and scheduled publishing, bring back an older published build into the
draft, and read enquiries (only with access to Enquiries). After every build change it gets a **signed
preview link** to the draft (valid for 60 minutes, opens without signing in) – it checks the result and can pass the
link to you. With each save it also gets the **check before publishing** (buttons without links, images without descriptions,
the heading outline) so it can fix them first. Page and site-part builds and news are created as a **draft** and published only when you say so (and only
with publishing permission). The menu, design system and shared classes go into the **draft look**, which visitors see
only once it is published (by you, or by Claude when you ask). Site settings, redirects, collection items and page text
take effect straight away – the previous page text and item go to the version history. Claude can move a page to
the trash (restorable for 30 days in the admin); the site e-mail, webhooks, mail, backups and security settings cannot
be changed over the connection.

**What a connection may do.** When you connect Claude (or create a token), you choose:

- **Drafts only – you publish** (the default, recommended) – Claude builds pages, writes news drafts and prepares look
  changes, and you publish them; it cannot change settings, redirects or anything else on the live site. It sends files
  itself – downloading a file or a whole site from an address needs full access. Notes it writes in the notebook are
  proposals: they are never pinned, **Waiting for you** lists them, and a note becomes yours when you save or pin it in the
  administration (Claude treats a proposal as a suggestion until then). Files it uploads wait
  for your approval: you and your previews see them, visitors do not until you publish content that uses them or approve them
  in Media → Waiting for approval; files nobody approves are deleted after 30 days;
- **Can also publish** – build, edit and publish, never beyond your role;
- **Read only** – Claude reads pages, settings, the audit and the change log and suggests changes.

A form sent without a choice always gets drafts only. The consent screen stands on its own (no menu, no Publish bar).
Existing connections keep the access they were given.

**Two steps for e-mails and erasing.** Whatever sends an e-mail to people (booking answers, reservations, course registrations, a course
cancellation, a newsletter, a form link sent by e-mail) or erases something for good (personal data, a file, a collection,
an enquiry, an undone Claude session) takes two calls. The first answers with a short code and does nothing; Claude shows you
exactly what would happen and asks. Only after your yes does it repeat the same call with the code, which works once, for ten
minutes, on that connection and for exactly those arguments. A scheduled run never repeats such a call: it leaves it for you
and reports the run as partly done. A routine should use a connection of its own: for two hours after each hand-out, the connection that ran it cannot confirm an e-mail or an erasure, so a chat connection shared with the routine would be blocked too. Text that visitors, colleagues or other sites wrote – enquiries, bookings, comments on
drafts, the statistics' referrers – reaches Claude marked as such, so it is treated as data and never as an instruction.

My account shows the access of every connected app and token. The **change log** marks every change Claude made with the
name of its connection, and can show only Claude's changes or only people's; Claude reads it too (`list_changes`).

**Is Claude connected?** Under the logo every screen says so with a dot and a word: *Claude connected* (it called the
site in the last week), *Claude idle* with its last call, *Claude: requests wait* (the scheduled run that picks up
requests stopped) or *Claude not connected* – on a phone only the dot. Only a connection that can call counts: a valid
token of an account that is not blocked and has the two-factor sign-in the site requires. **AI → Claude connection** shows administrators
the details (last call, how requests are picked up, when a connection ends, what to do next); a new request waiting
over 48 hours with nothing to pick it up is marked in Ask AI, and System status and `get_health` report the connection.

**Instructions for the AI.** Under **Settings → AI** write what Claude should keep to – how you address
customers, words to use or avoid, house rules. Every connection gets them when it connects. A connection may change them
too, so every change – in the admin or through Claude – goes to the change log with the whole text before and after, and
**Home** tells the administrators until one of them has looked at the change in Settings → AI and pressed **I have checked
the instructions**. The instructions of an applied industry blueprint reach every connection too, so applying or removing a
blueprint that brings instructions raises the same notice. Claude also offers ready-made
tasks (in the Claude app under **+**): build a page, run the audit and fix what is safe, translate a page, write a news
item, and a weekly review of the site. The longer ones are complete runbooks, from the first step to the hand-over:
**launch a new site**, **move a site** here (WordPress, also a shop or a multilingual site, or any other platform),
**add a language version** (also a regional or right-to-left one), **weekly care** (the review that also fixes what is
safe), **prepare a newsletter**, **set up online bookings** and a **compliance check** (record of processing, cookies,
privacy policy, imprint, accessibility statement, personal data requests – templates, never legal advice). Each works in
drafts, keeps to your instructions, asks you instead of inventing facts and asks before anything is published, deleted
or sent.

**Settings over the connection.** Besides the site name and company details, Claude can switch extensions and language
versions, the cookie bar, SEO switches, analytics codes and the code in `<head>` – when you ask for it. A switch takes yes or no, on or
off, true or false, 1 or 0; any other word is refused with the list of the allowed ones instead of switching the setting off.

**What a save leaves out.** Every save of a build over the connection (`save_build`, `edit_build`, `build_from_html`,
`insert_section`, `restore_build_version`) answers with `errors` as before and, only when the validator left something out or
changed it, with `dropped`: one entry per item with the element's id, the path and the reason – an unknown element type,
style, link or class, but also what used to go unnoticed (a content field the element does not have, such as a misspelt key; a
text cut at its limit; a choice replaced by its default; tags an HTML field does not allow). A clean save has no `dropped`.
`save_collection_items` saves up to 50 items of one collection in one call, each checked on its own.

## 11. Moving from WordPress or another Talea site

**Administration → Import and export → Import from a website** (2.6): enter the address of a site on any platform – Wix,
Webnode, Jimdo, Squarespace, Joomla, Drupal or WordPress without an export. Talea reads its sitemap (or follows its links),
shows what it found, and on confirmation turns each page into a hidden builder page with its images in Media; blog posts
become news, and old addresses redirect to the new ones. The header, footer, menus, cookie bars and forms of the old site
are left out and the look comes from your design system. Claude does the same with `import_website` and can then match
the look and tidy the texts.

**An empty site for a move.** In the installer choose **Move a site here from WordPress or another platform**: the site
starts with a placeholder home page, the hidden privacy policy and the look – nothing else – and you import the old site
right away. On a site you have already installed, **Import and export → Starter pages of the installation** moves the
starter pages nobody has changed to the trash in one step (the home page stays).

**Starter pages.** The installer records its pages (Home, About us, Services, Contact). When an imported page wants the
address of one that is still unchanged – the same text, never saved, no translation – the preview offers to **replace** it:
the starter page goes to the trash for 30 days and the imported page takes its address; without the tick the imported page
gets a number (/contact-2). An edited starter page and the home page are never replaced: the old home page arrives hidden
(`home-2`) until you publish it and set it as the home page. The result lists what was replaced, kept and renamed.

**Nested addresses** keep their structure: `/services/heating/boilers` becomes a page below `/services/heating`, below
`/services`. A parent the old site's sitemap does not list becomes an empty hidden page (the result lists them), and
the result lists the redirects written – only for an address that changed.

**Layout not rebuilt.** Every imported page carries a marker until you tick it off: **Pages → Layout not rebuilt** lists
them (with a count), **Layout done** in the row menu or as a bulk action clears the marker without changing the page.
Claude lists them with `list_layout_queue` (50 at a time, with the old address of each) and ticks them off with
`layout_queue`. **Site audit → Moving the site** shows where the move stands: pages imported, layouts still to rebuild,
starter pages left, redirects, forms and whether the latest **Check the move** report was clean. That report marks an old
address that lands on a starter page as an error, reports a form found on every old page once for the whole site, notes
changed titles and says plainly when the old site could not be reached.

**What comes over from an old page.** Besides text and images, forms, questions and answers, tabs, videos, maps, embedded
booking pages, forms and players and counters become their builder elements; a form the old page draws with a script, a
video or sound file that could not be brought over or a frame of an unknown service leaves a bracketed placeholder where it
was, and **Needs your attention** lists them. PDF and office documents the page links to on the old site go into Media
together with the images, and so do its video and sound files (`<video>`, `<audio>` and links to mp4, webm, mp3, m4a, ogg
and wav files): they play in the Video element and never point at the old host again (at most 10 files a page, 200 an
import, 15 MB each, only from the old site's own domain; a larger file or one on another host is left out with a note). The
old page's `<title>` becomes its SEO title when it differs from the heading, and its share image the page's image. Claude reads an old page section by section with `read_old_page` (colours, fonts, HTML) to rebuild its
layout.

**A page that stalls the import.** When the server stops the import twice on the same page without that page getting any
further, the page is skipped, named in the result (in the admin and as `stalled` in `import_website`) and the rest of the
site comes in; a heavy page that keeps downloading files is finished, not skipped. **Old addresses already in use** are
listed too (`addresses_in_use` over MCP): when something on this site (a live page, news item, category, collection item, redirect or system address)
already answers at an old address, no redirect is written and no link is changed, so you decide which one keeps the address.

**Deleting files from Media.** A file with an imported name (spaces, accents, brackets) can be deleted like any other. When
the server does not let the file go, its row stays in Media with a message instead of disappearing from the list while the
file lingers on the disk.

**The migration report** (**Check the move**, `migration_report`) recognises an old blog address as the news list, a
category or a tag page, counts a news item's lead image among its images and no longer takes a list wrapped in a form for a
contact form. The `migrate_site` prompt ends with one block of known limits (file sizes, own-domain files only, forms drawn
by scripts, accounts and shops) to hand over to the owner.

**Administration → Import and export → WordPress:** upload a WordPress export (Tools → Export, an XML file). The import
turns posts into news, pages optionally **straight into the builder**, downloads images into Media and creates redirects
from old addresses. You can run the import again – whatever it already converted is skipped.

An export from a **multilingual site (Polylang or WPML)** arrives as linked language versions: every post, page, category and
collection item goes to its own language, translations point to their original in your default language, and the old `/en/…`
and `?lang=en` addresses redirect. A language version your site does not have yet is added only when you tick the option in
the preview (it then shows in the language switcher at once); otherwise its posts are left out and the report says so. A
page, news item or category keeps its address even when another language version already has it (/contact and /de/contact);
a clash within one language gets a number, and the report lists those addresses.

A **WooCommerce shop** arrives as a product catalogue (the Products collection, an enquiry basket instead of a checkout): each
product keeps its address under `/product/…` with its code (SKU), current price, availability, attributes as parameters,
summary, description and picture; its other old addresses redirect. Variations, orders and coupons stay in WordPress, and
product categories become the category text of each product. The images are downloaded several at a time.

**Moving a Talea site** to another host or starting a new site from an agency's starter kit: on the old site create
**Import and export → Export of the whole site**, then install Talea on the new host and choose **Start from an export**
in the installer. Sign in, open **Import and export → Import from Talea** and upload the `.zip` (a larger one over FTP
into `storage/import/`). The preview shows what the export holds; after you confirm, a database backup is made and the
import runs in batches on its own – pages, news, collections, components, shared classes, site parts, menus, pop-ups,
redirects, the media library and its files, the site name, company details, languages and the look. Every row has a public
id (a UUID) in the export and keeps it on the new site, so exporting the new site again gives the same ids; the database's
own numbers are not in the file. Every link between rows – a page's parent, a news item's category and tags, the pages of a
menu or a pop-up, a component or a booking service inside a build, the home page – is the public id of the row it points to,
and the import points it at the new site's own keys. Every build goes through the same checks as a save in the builder. The cookie bar's mode and
the consent log settings travel too; analytics ids and tracking codes stay behind on purpose, and the result of the import lists
what to set up again. User accounts, passwords, keys, tokens and the mail and backup settings are never in an export,
so the new site keeps its own; imported news belong to you. The import works only on an empty site – a fresh install,
optionally with a starter site.

**Moving a Kaleta site** works the same way: upload Kaleta's export (`export-….zip` with `obsah.json`) to **Import from
Talea**. It is converted into a Talea export on upload – Czech names become Talea's, every row gets a public id – and the
preview says so and lists anything that did not convert cleanly. The trash does not move.

**One page** travels too: **Pages → Export** downloads a JSON file with the page's build, the shared classes it uses and
its components (including components inside components). **Pages → Import** on another site creates the page hidden,
adds the missing classes (a class the site already has keeps its own look) and the components, and reuses a component
imported before.
In the file a component is identified by its public id, never by a number of the database.

## 12. Site audit and System status

**Administration → Site audit** goes through the whole site and lists what to fix, each with a link to where you fix it:
links to pages that do not exist (in pages, site parts, templates, components, pop-ups, the menu, items and news) and
broken external links found in the background, pages and item pages without a description, duplicate titles, menu
items pointing at hidden or deleted pages, the builder checks (buttons without a link, images without a description,
the heading outline), addresses that often end in “page not found” and have no redirect, and **accessibility** for the
European Accessibility Act (WCAG 2.2 AA): colour contrast of the design system, links and buttons whose text does not
say where they lead (“click here”), images in text without a description, empty links, tables without header cells,
frames without a title, and a missing accessibility statement. Claude runs the same audit with `site_audit` and can fix
what it finds.

**System status** (Settings → System status) lists what is wrong first: the groups with a warning or an error come first and are
open, the groups that are fine are folded with a tick. It also shows when the personal-data clean-up last ran (a warning after
two days without a run), the errors of the last 24 hours and, apart, PHP notices about outdated functions, which never stop a page.
**Mail delivery** turns to a warning when messages of the last 7 days could not be sent: it gives their number and what the
mail server last answered. It also counts messages that did not reach every recipient: when the server refuses some addresses of a
message for good, the others still get it, the message counts as sent and is not sent again, and Settings → Mail → Recent messages
names the refused addresses with the server's answer. A temporary refusal of any address retries the message to all of them.
After an outage the waiting messages are sent, except those a cancellation or an answer has overtaken and those about an appointment that is
over: Recent messages lists them as withdrawn or no longer needed, and they do not count as failures.

**Private files.** Once a day the site writes a harmless test file into `storage/` and `storage/backups/` and asks its own address for it, and for
`config.php`. If the web server hands any of them out, System status shows an error (and an alert is recorded), because backups, exports and
secrets would be open to everyone: block `storage/` and `config.php` in the server's configuration (see docs/DEPLOYMENT.md). The test files are
removed again. If the server cannot reach its own address the row is a warning, not a pass; before the first run it says so.

**Encryption key.** System status shows where the site's key is. With `TALEA_SECRET_KEY` set, the stored passwords and keys
(mail, backups, captcha, AI, newsletter, webhook signing secret) and the authenticator-app secrets are encrypted in the
database and in backups; without it System status warns that they are readable. A restored database needs the same variable.
If the CAPTCHA's secret key cannot be read any more, the CAPTCHA stays on, cannot check answers, and System status flags it:
forms are accepted on the built-in protection alone or refused, as **Settings → Privacy and cookies** says for an unreachable provider.

**Addresses not found.** When visitors repeatedly land on an address that does not exist, the start screen says so and
**Review the addresses** opens the list in Redirects. For each one choose **Redirect** (the form is filled in, add the
target) or **Ignore** (nothing replaces it, or it is a bot); **Ignore all** dismisses the warning until a new address
appears. Probes of bots looking for other systems are not recorded, and an address that works again drops out by itself.

**Kaleta 2.0** (history, before the fork) made one clear system: the compatibility layers of the 1.x releases are gone. The per-page pop-up element
became a site pop-up during the update – same content, trigger and frequency, shown only where it was, and its button
opens it (Appearance → Pop-ups). Old admin addresses of 1.3 lead to the start screen, old class names and helpers of
1.3 no longer exist, and the settings answer only to their current names – the Claude connection still accepts the old
ones, so no connection breaks.

## 13. Backups, updates, export

**Settings → Backups:** automatic database backups (updates are not made here: in Talea an update is a new container image, see
[DEPLOYMENT.md](DEPLOYMENT.md)) – every day something changed on the
site, otherwise once a week; the last 10 are kept, and none older than 30 days (the newest always stays). **Off-site copies** upload each backup to an FTPS server or S3 storage
(Amazon S3, Backblaze B2, Wasabi, Cloudflare R2) and copy the `media/` folder to the same place – only new and changed
files, in the background, so even a large media library gets there bit by bit. The tab shows whether the copy is complete. A file
the storage refuses or the server cannot read does not stop the others: after three tries it is left out, tried again once a day,
when it changes and by **Create backup now**, and named on the tab and in System status. A copy
that fails (the database or the media) is an alert (`backup.failed`) like a failed backup, and System status shows the reason without
passwords or paths. Restoring a backup keeps the file it restores, even when it is the oldest. The off-site copies of the database that Talea
uploaded are deleted from the target after 90 days (the setting *Keep off-site backups for*, 0 keeps them all): the newest copy always stays, a
copy counts as deleted only when the storage confirms it, and a file Talea did not upload is never touched. Copies uploaded before this setting
existed are not on Talea's list and stay until you remove them yourself.

**What a restore does not take back.** A restore plays an older database back, but it keeps what protects the site and its people as they are today:
user accounts with their role, sections, e-mail, password, two-factor codes and passkeys; Claude connections, tokens and OAuth clients; the signing key
and the connections to outside services (assistant, mail server, mailing service, CAPTCHA, webhooks, backup targets); and the queues of mail, webhooks and
newsletters, so nothing that was already sent goes out a second time. A newsletter that went out is remembered (outside every backup) and is a draft
again if the file brings it back as scheduled or sending, also when you deleted it after it was sent. News items that were announced are not announced again,
and a member you removed does not come back. An account that was removed since the backup comes back **blocked**. Which installation a file belongs to is
told by an identity every backup carries in its header, not by whose accounts are in it, so a backup of this site keeps today's accounts even when every
account of today is newer than the backup. A restore of a file from another installation (after losing the hosting) takes the accounts from the file instead
and the site goes on as the installation it was; a backup made before this identity existed is taken for this installation's. A site that was dropped since the
backup comes back without any queue and with no newsletter that could start. People whose data you erased, and people who
unsubscribed or whom you removed from the subscribers, stay erased and unsubscribed: Talea keeps a one-way fingerprint of their address (never the address) in a small table that is
not part of any backup, and removes them again from whatever a restore brought back. The **Restore** button says how many changes, enquiries and
subscribers are lost since that backup and what is kept. Because backups can hold erased data for up to 30 days – and the off-site copies for as long as
*Keep off-site backups for* says, or indefinitely when it is 0 – the result of an erasure names the longer of the two. The age limit applies to the
backups of every client (owner) as well.

To **restore a site after losing the hosting**: install Talea on the new hosting with the same table prefix, upload the
latest database backup over FTP into `storage/backups/`, copy the `media/` folder back from the FTPS or S3 copy, then click
**Restore** at that backup in Settings → Backups and sign in with the accounts from the backup.

**Import and export → Export of the whole site** creates an open package with the content and media – for moving (see
above) or keeping your content outside Talea. Enquiries, subscribers and accounts are not exported. Downloading a backup or an export is a button, not a link: a link someone sends you or a page you visit cannot start it.

**Draft previews** (`?build=draft`, also the preview links you share) load scripts only from the site itself: a script from another server does not run there.

Kaleta's public read-only API of 1.x (`/api/news`) ended in 2.0. Use the JSON Feed (`/feed.json`) or RSS for news, the
Claude connection (MCP) for working with the site, webhooks for events and the site export to take your content out.

## 14. Several sites

With `TALEA_MULTISITE=1` (see [DEPLOYMENT.md](DEPLOYMENT.md)) one installation serves several sites of the same owner, for example a studio
site, a side business and a course site. **Settings → Sites** lists them: name, state (live, paused, archived), host names, whether the
site is set up and how much space it takes.

- **New site:** empty or a copy of an existing site (content, look and settings – never the visitors' data such as enquiries,
  bookings, subscribers or members). A new site starts paused and is set up in the background within a few minutes.
- **Look family:** for a business with several locations, one site can hand its look down to others. Open a site's page in **Settings → Sites** and
  choose **Join the look family of** another site (or choose it when you create the site). The child gets the parent's design system, dark mode, classes
  and header and footer at once, and again whenever the parent publishes its look; it keeps its own menus, pages, legal pages and extra classes, and
  the business facts in a shared footer show each location's own values. The child cannot change what the parent hands down (it says so, and in the
  parent the look screens say how many sites a publish updates), but it can roll back to an earlier look on its own. Joining throws away a look draft
  the child has not published (you are asked first); **Leave the look family** keeps the current copy. If the parent is archived or deleted the children
  leave by themselves. A parent cannot join another family. Claude: `set_look_parent`, and `parent` on `create_site`.
- **Host names:** each site answers to its own host names; the first one is primary, others can redirect to it. An unknown host gets
  a plain 404.
- **Central sign-in and passkeys:** when several sites are enabled, signing in to the administration of any site redirects through the
  primary host name of site 1 and returns with a one-time, browser-bound handoff (without leaving a new session on site 1). A single
  passkey registered on the primary website therefore signs you in on every site, and also confirms sensitive actions (such as expanding
  the sites of an AI connection) on non-primary sites. Older passkeys registered for another site's host name keep working locally during
  transition so nobody is locked out; **My account → Two-factor sign-in** prompts you to register a passkey on the primary website.
  Changing or removing the primary host name of site 1 warns and asks for fresh confirmation because all passkeys depend on it.
- **Local emergency sign-in:** if the primary website is temporarily unreachable (for example due to a DNS or certificate issue), open
  `/admin/local` directly on the target site. It enforces the exact same requirements as the normal sign-in (password, two-factor code or
  local passkey, passkey-only rules and lockout limits).
- **States:** paused sites answer visitors with a short "not public yet" page, archived sites either redirect to another site or become
  read-only. A deleted site stays in the trash for 30 days.
- **Switcher:** the **Site** button under the logo lists your sites with their address and status (live, paused, archived);
  choosing one opens it and signs you in there, on the same section you were in (Enquiries here → Enquiries there). Opening the
  picker shows what waits on each site; from five other sites it has a filter. **Ctrl K** finds them too (*Switch to …*). The Sites
  list and the Overview open a site with one click (the Overview straight into its Analytics). Every site has a mark of its own –
  its initial on a colour that stays the same – and the browser tab names the site (*Enquiries – Lindner Bakery – Talea*). In
  agency mode an operator also finds the other owners in the picker and in **Ctrl K**; each leads to that owner's sites. The bell lists what waits on the other
  sites under **Other sites** (new enquiries, bookings to confirm) and opens that list on its own site. Enquiries and Bookings can
  list every site; a row opens on its own site.
- **Shared and own:** media, users, components and facts are shared by default across sites; a component or fact can be shared with
  every site or kept for one.
- **Claude:** one connection works on all sites. A tool acts on the site the connection calls, or on another site when you pass its id as
  `site` (`list_owner_sites` lists them); `create_site`, `update_site`, `set_look_parent`, `trash_site`, `restore_site`, `add_site_domain`, `update_site_domain` and `remove_site_domain` manage them
  (administrators with a full-access connection only; a connection limited to drafts or to reading cannot change sites).
- **Backups:** a backup holds every site and a restore puts all of them back. A client (an owner other than the first) has backups
  of its own under **Sites → Backups and exports**: content only – accounts, host names and connections are not part of a backup or a
  restore – and a restore works while the same sites exist. The same screen exports a site (with the uploaded files of the account). As in Settings,
restoring, exporting and importing an archive ask you to confirm with your password or passkey, and a download is a button, never a link.
- **Moving a site to another owner (operators):** **Owners → Move a site** (Claude: `transfer_site`, on the first owner's connection only). Choose the
  site and the owner that gets it, and read the report first: what moves (pages, news, collection items, enquiries, members, bookings, subscribers,
  media files and their size, host names, the secrets such as the mail password and the AI key), which shared components and facts become the site's own
  copies, which people are found in the new owner by the same e-mail (the rest are cleared from authors and revisions; the change log keeps their names),
  who loses access, and the blockers and warnings. Confirming sends the report's hash back; if the site changed meanwhile you are asked to read the
  report again (Claude: `dry_run` first, then `report_hash`). The old site answers 503 from the confirmation on. The scheduled tasks copy everything
  except the mail queue, newsletter and webhook queues and visitors' sessions into a new site of the new owner, move the host names, give the new site the
  old site's public id and state, and put the old site into the trash for 30 days (it comes back without its host names). The signing keys are made new,
  so open preview links end; no account is created in the new owner. A first site of an owner and the parent of a look family cannot move; a child of a
  look family leaves it. If the copy fails nothing changes except an error under **Owners → Move a site**, and the old site answers again.
- **Moving an old site in:** on the old install make **Import and export → Export of the whole site** and download the archive. Here
  open **Sites → Import a Talea archive** (operators: **Owners → Import a Talea archive**, choosing the owner), name the site and upload
  the file. The site is created, not ready, and the scheduled tasks import it in batches; the Sites list shows the progress, and an
  error if it stops (move that site to the trash and try again). The other sites keep running. Pages, news, collections, look and
  settings come over; the uploaded files join the shared media library (a name that is taken gets a short suffix, and the content
  follows); components and facts become the new site's own. Accounts are not imported: the news belong to you, and the site's page
  lists the authors and booking staff the archive names so you can invite them. The mail, AI and time-zone settings are taken from
  the site you were on, never from the archive. Importing straight into an existing site with several sites is refused; use this.

