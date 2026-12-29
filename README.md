# Website Factory

Internal admin panel to configure, preview and export static websites for local businesses.
Single-user tool, runs locally on XAMPP.

- PHP 8.2 (plain PHP, PDO), MySQL 8 / MariaDB, Composer
- Rendering: Twig 3 (autoescape on); richtext sanitized with HTMLPurifier
- Admin UI: Bootstrap 5.3.3, Bootstrap Icons 1.11.3, SortableJS 1.15.6 (local copies in `assets/vendor/`)

## Setup

1. Copy `config.sample.php` to `config.php` and set DB credentials and `BASE_URL`.
2. Run `composer install` in the project folder (creates `vendor/`).
3. In phpMyAdmin, run the migrations in `database/migrations/` in order. `001_initial.sql` creates the `website_factory` database and all tables.
4. Open `http://localhost/website-factory/admin/setup.php` and create the first admin.
   After that, setup switches itself off (returns 404).
5. Log in at `http://localhost/website-factory/admin/`.

Enable `extension=intl` in `php.ini` so Hindi/Odia names get readable Latin slugs
(गणेश किराना → `ganesh-kirana`). Without it, accented Latin still works and other scripts fall back to `site`.

## Folder structure

| Folder | Purpose |
|---|---|
| `admin/` | Admin pages. One page file per module (`clients.php`, `sites.php`, `pages.php`, `editor.php` ...). |
| `admin/partials/` | Layout fragments: header/sidebar, footer, flash, site tabs, editor list/form. |
| `includes/` | Core: `bootstrap.php`, `db.php`, `helpers.php`, `csrf.php`, `auth.php`, `validator.php`, `options.php`, `ui.php`, repositories. |
| `engine/` | Rendering engine (namespace `Engine\`, autoloaded by Composer): SectionRegistry, SchemaForm, ThemeCompiler, Renderer ... |
| `sections/` | Section packages, one folder per section type (see below). `_shared/` holds partials used by several sections. |
| `layouts/` | Page shell: `page.twig`, `partials/header.twig`, `partials/footer.twig`, `base.css`. |
| `themes/` | Theme presets: `themes/{name}/tokens.json` (colours, fonts, sizes). |
| `blueprints/` | Defaults, e.g. `default-pages.json` (pages created per website type). |
| `assets/` | Admin CSS/JS, vendor libraries, self-hosted fonts (`assets/fonts/`). |
| `tools/` | CLI scripts, e.g. `fetch-fonts.php` (not web-accessible). |
| `stock/` | Stock images. |
| `uploads/` | User uploads (script execution disabled). |
| `exports/` | Generated site exports. |
| `cache/` | Twig and HTMLPurifier caches (safe to delete). |
| `api/` | Upcoming: public endpoints (lead forms, click tracking). |
| `database/migrations/` | Numbered SQL migrations, run manually in phpMyAdmin. |

## Engine

Rendering a page works like this:

```
site + page + sections + Business info + theme
        │
        ├─ SectionRegistry   finds sections/*/ packages and validates each schema.json
        ├─ SchemaForm        admin form ⇄ clean, typed content_json (+ defaults)
        ├─ Placeholders      {business} {phone} {whatsapp} {email} {address} {city} {tagline}
        ├─ ThemeCompiler     theme_json + themes/modern/tokens.json → :root { --primary: … }
        └─ Renderer          Twig: layouts/page.twig + sections/{type}/{variant}.twig → HTML
```

- **Renderer is pure:** it takes loaded rows and touches no database.
- **`UrlStrategy`:** decides how links are built. `PreviewUrls` is used for the admin preview; an export strategy comes in a later phase.
- **Preview:** `admin/preview.php?site=ID&page=slug` works only for a logged-in admin, and can be framed only by the admin itself.

### Design system (themes)

- **Presets:** `themes/{name}/tokens.json` holds each preset's Basic `choices`, brand `colors`, token `overrides` and default header/footer variants. An optional `themes/{name}/base.css` adds the preset's flourishes. There are 9 presets: modern, minimal, premium, corporate, bold, warm, creative, glass, dark. `themes/palettes.json` has the 12 ready palettes.
- **`sites.theme_json`:** `{preset, choices, colors, overrides, custom_css, custom_fonts}`. Only values that differ from the preset are stored.
- **Resolution order:** defaults → preset → Basic choices → palette derived from the 3 brand colours + background mode → preset overrides → site overrides.
  - `ThemeCompiler` emits about 90 CSS variables: colours with 50–900 shades, fonts, a type scale that computes H1–H6, radius per element, shadows, button metrics and animation.
  - It also emits `<body>` classes: `btn-style-*`, `icons-*`, `images-*`, `layout-*`, `anim-*`.
  - Sections and layouts use only these variables.
- **`ColorEngine`:** shades, hover/light/dark colours, and WCAG contrast. Auto-fix keeps the hue and only changes lightness.
- **Fonts:**
  - Self-hosted in `assets/fonts/{family}/` (woff2 + LICENSE). The manifest is `assets/fonts/fonts.json`, written by `php tools/fetch-fonts.php`.
  - A page loads only its heading/body fonts in the weights it uses.
  - Mukta / Noto Sans Devanagari and Noto Sans Oriya load (through `unicode-range`) only when the page has Hindi/Odia text.
- **Design tab (`admin/design.php`):**
  - Edits go to a session draft that the preview shows live (`preview.php?draft=1`); the theme CSS is swapped in place without a reload.
  - "Save design" writes `theme_json`.
- **Logo colours:** `LogoColors` uses GD, and reads colours from SVG text. Remote logos are fetched with `SafeFetcher`:
  - http/https only, standard ports only
  - public IPs only; the connection is pinned to the checked IP, and each redirect is checked again
  - `image/*` only, 2 MB and 5 s limits

### Header, footer & site elements

- **Packages:** `layouts/headers/`, `layouts/footers/` and `layouts/elements/` use the same package format as sections (`schema.json` + `{variant}.twig` + `style.css`). Files starting with `_` are shared partials, e.g. `_nav.twig`.
  - Headers: v1 logo + menu + button, v2 phone + WhatsApp, v3 top bar, v4 transparent over a hero, v5 centered logo, v6 split menu.
  - Footers: v1 simple, v2 four columns, v3 map + contact, v4 CTA banner + columns.
- **`sites.settings_json`:** `{header: {variant, settings}, footer: {…}, elements: {settings}}`. An empty variant means the preset's default (`header` / `footer` in the preset's `tokens.json`).
- **Header & footer tab (`admin/site-elements.php`):** uses a session draft plus a preview reload, like the Design tab.
- **Menu:** comes from pages with `in_menu`. A single-page site gets a menu of its own sections (`#about`, `#services` …).
  - Each section shows under its menu label (Section Style tab), else the type's short `menu_title` from `schema.json` (pricing "Plans", testimonials "Reviews" …). Types with `"in_menu": false` (hero, call-to-action, map, branches, custom HTML, legal text) are listed only when they have their own menu label. A title that is already in the menu is not repeated.
  - **"More" on desktop:** the menu stays on one line, labels never break and the brand keeps its room (a long name takes two lines). `site.js` moves the items that do not fit, in their order, into a "More" dropdown (keyboard: ↓ opens it, ↑/↓ move, Esc closes). It runs again on width change, after fonts load and on `load`. On a split menu (v6) with no room on the right, "More" ends the left half. Phones keep the full menu. Without JS (`html.js` is set in the head) the items wrap instead.
- **Mobile menu styles:** slide / fullscreen / dropdown.
- **Site elements:** floating WhatsApp/Call button, mobile bottom bar, announcement bar, back-to-top, and the visitor light/dark toggle.
  - The announcement bar's dates are checked at render time and again in the visitor's browser, because exported sites are static.
  - The light/dark toggle uses `ThemeCompiler::altCss()`: the other palette is built from the same brand colours, and the choice is kept in `localStorage`.
- **`layouts/site.js`:** the site runtime, inlined into every page (menu, sticky/shrink header, back-to-top, light/dark toggle, announcement, scroll reveal). Plain ES5, and nothing is hidden when JS is off.
- **New SchemaForm field types:** `color`, `date`, and `heading` (a form subheading that holds no data).

### Section Style tab & saved presets

- **Section editor tabs:** every section now has **Content | Style**. The Style tab saves to three places:
  - `sections.style_json`: background (colour, gradient, image + overlay, CSS pattern), padding, content width, alignment, top/bottom shape dividers (wave, curve, angle, zig-zag), heading/text/accent colours, menu label / hide from menu, and extra CSS classes.
  - `sections.visibility`: which devices show the section (all / desktop / mobile).
  - `sections.custom_css`: extra CSS for this section only.
- **Scoping:** `Engine\SectionStyle` compiles the style to CSS scoped to `[data-section-id="N"]`, mostly as section-level variables (`--text`, `--primary` …). Custom CSS is scoped with `CssSanitizer::scope()`.
- **Automatic contrast:** on a dark colour, gradient or image background, headings and text switch to a readable colour unless set by hand. Cards keep the theme's colours.
- **Dividers:** each divider is filled with its own section's colour (`--s-bg` / `--s-divider-*`) and reaches into the neighbouring section, so edges join without a seam. The first section on a page never gets a top divider.
- **Saved presets:** "Save current as preset" in the Design tab stores the resolved look in `theme_presets` (migration 002):
  - what it stores: choices, colours, overrides, custom CSS and fonts, plus the site's header/footer variants
  - how sites use it: they refer to it as `preset: "custom-N"`
  - where it shows up: under "My presets" in every Design tab and in the New site form
  - deleting: a preset can't be deleted while a site uses it
- **SchemaForm `show_if`:** `"show_if": {"bg_type": ["gradient"]}` shows a field only for those values of a sibling field.

### Media library & Business info (Phase 4A)

- **Media tab (`admin/media.php`):** per-site library in `uploads/site-{id}/YYYY/MM/`.
  - Upload: several files at once, drag & drop, per-file progress.
  - Duplicates: the browser hashes each file (SHA-1) first, and asks before uploading an image that is already in the library.
  - Organise: folders, search, alt text, "Unused only" filter.
  - Edit: crop (1:1, 4:3, 16:9, free) and replace.
  - Delete: blocked while the image is used; the page lists where it is used.
- **`Engine\MediaProcessor` (upload pipeline):**
  - size ≤ 10 MB; real MIME via `finfo`, and the extension must match it
  - `getimagesize` plus a pixel limit
  - EXIF orientation applied, longest side ≤ 2560 px
  - GD re-encode, which drops EXIF/GPS and hidden payloads; the raw upload is never kept
  - WebP variants at 400 / 800 / 1600 px
  - GIF → static PNG
  - SVG sanitized with `enshrined/svg-sanitize` (GPL-2.0-or-later, used server-side only, not shipped with sites)
- **`uploads/.htaccess`:** blocks scripts, and sends `nosniff` and a strict CSP for SVG files.
- **References:** fields store `media:ID`, so crop and replace never break the places that use an image.
  - `MediaUsage` scans sections, Business info, header/footer settings and items to find where each image is used.
  - SchemaForm `image` fields have a "Choose" button (the media picker, `admin/partials/media_picker.php`); the new `gallery` field stores several images and can be reordered by dragging.
- **Rendering:** the `image()` Twig helper outputs `srcset`/`sizes`, `width`/`height` and `loading="lazy"`; the first section's images are eager with `fetchpriority="high"`.
- **Business info:**
  - light and dark logos
  - favicons generated at 32/180/192/512 px
  - phones with labels
  - Indian phone validation (`Engine\PhoneRules`); a landline in the WhatsApp field is only a warning
  - city (used for `{city}`, falling back to the client's city) and PIN code
  - lat/lng, taken from the map embed URL when empty
- **Opening hours:** up to 2 slots per day plus "Closed". `Engine\BusinessHours` works in India time.
- **Holiday mode:** a banner at the top of the site and a note in the footer. The end date is checked in India time on the server and in the browser.
- **Social links** now live in Business info (migration 003 copied the footer's old list), and so do **branches**.

### Items / Content tab (Phase 4B)

- **Item types** are JSON files in `blueprints/item-types/` (service, product, menu, plan, team, testimonial, property, brand, faq). A new type is one new file:
  - `uses`: which common fields apply (category, short, long, price, discount, images, sku, cta, featured)
  - `names`: label overrides (`"name": "Dish name"`)
  - `cta_default`: the button new items get (`whatsapp` order, `enquire`, `call`, `link`, `none`)
  - `extra`: SchemaForm fields stored in `items.extra_json` (e.g. veg/non-veg, spicy level, speed, BHK)
- **Content tab (`admin/items.php`):** one tab per type with counts.
  - List: search, category and status filters, drag to reorder (a filtered list swaps only the shown items).
  - Bulk: change prices by % (rounded to ₹1/₹5/₹10 or not at all), set status, move to category, copy to another site, delete.
  - Edit: common + type fields, several images, "Save & add next", Duplicate (the copy starts hidden).
  - Categories per site and type: add, rename, drag to order, delete (items become Uncategorized).
  - Status: Active, Hidden (never shown on the website), Out of stock (shown faded; the WhatsApp order button is disabled).
- **Copy to another site:** categories are matched by name (created when missing), library images are copied into the target library — or the target's image with the same hash is reused. Slugs are made unique.
- **CSV export:** UTF-8 with BOM (Hindi shows correctly in Excel), `extra_*` columns for type fields, cells starting with `= + - @` are neutralised. The same columns import back.
- **Import (`admin/items-import.php`):** CSV (UTF-8 / BOM / UTF-16, comma, semicolon, tab or pipe) or `.xlsx` (openspout 4.x, MIT — licence in `vendor/openspout/openspout/LICENSE`; 5.x needs PHP 8.4), max 5 MB / 5000 rows.
  1. Upload → rows are kept in `cache/imports/{token}.json` (removed after a day).
  2. Match columns (guessed from names like naam, rate, mrp, offer price, and the type's field labels).
  3. Dry run: every row is checked with the same rules as the edit form. Shows new / update / skip / error per row, the categories that will be created, and offers the error rows as a CSV (original columns + the reason).
  4. Import valid rows in one transaction. Duplicates (same SKU, or same name in the same category) are skipped or updated — your choice; an update changes only the mapped columns.
- **Money:** `Engine\Money::inr()` formats the Indian way (₹1,00,000); Twig filter `{{ price|inr }}`. Discount % is rounded down.
- **Sections:** new SchemaForm field type `items` (`"item_type": "service"`) stores `{source: all|featured|category, category, limit, sort}`; `Engine\ItemPresenter` turns it into `{items, categories}` for templates (price labels, strike price, % off, images, option labels in `extra_text`, ready WhatsApp order/enquiry links). The Services section can take its list from the Content tab ("Services come from"), optionally grouped by category.
- **Migration 004:** item status `active/hidden/out_of_stock` (old inactive/draft → hidden), `short_description`, `images_json`, and an index for lists.

### Section library, part 1 (Phase 4C-1)

- **Hero v3–v8:** photo collage, slider (scroll-snap, autoplay with pause, reduced-motion aware), big type + trust badges (no photo), photo + frosted "Open now" card, offer banner with sticker, arched photo with floating badges. All share one schema; new fields carry `variants` hints.
- **New sections:** menu (classic dotted menu / photo cards, veg marks, category jump bar), products (grid / filter + list), pricing (plan cards / comparison table), gallery (grid / masonry + lightbox), testimonials, faq (accordion on `<details>` + FAQPage JSON-LD), cta, offers (coupon copy, countdown, auto-hide after the last day), timings, map (click-to-load), team.
  - Testimonials, faq and team: typed in the section **or** from the Content tab (`source` select). Menu, products and pricing always use the Content tab.
- **Package additions** (all optional, in `schema.json`):
  - `script.js` — inlined once per page, only when the section type is used (no `</script` allowed).
  - `"hide_if_empty": ["library"]` — left out of the real site while that items list / repeater is empty; the admin preview shows a hint (`_shared/empty.twig`).
  - `"requires_info": ["map_embed"]` — left out when that Business info value is empty.
  - `"expire": {"list": "offers", "date": "ends"}` — entries past their date (India time) are dropped; `site.js` repeats the check for exported pages.
  - `previews/{variant}.png` — thumbnails for the "Add section" dialog (with search), served by `admin/section-preview.php`. Regenerate: `php tools/section-previews.php <sample-site-id> [type]`.
- **Open now:** `BusinessHours::status()` on the server; `site.js` re-checks in India time (badge, today's row, "Today" hours) so a static page never shows a stale status.
- **Performance:**
  - Icons are inline SVG from a per-page `<symbol>` sprite (`icon()` → `<use>`), built from the vendored Bootstrap Icons font by `php tools/build-icons.php` → `assets/vendor/bootstrap-icons/icons.json`. No icon font or icon CSS on sites.
  - The heading and body fonts (latin) are preloaded.
  - Exported pages keep only the CSS of the variants they use (`Engine\CssPrune`).
  - Below-the-fold sections use `content-visibility: auto` (not those with shape dividers). The first section is never scroll-revealed.
  - Maps load only on click (`data-embed-src` facade, handled by `site.js`).
- **Static copy for checks:** `php tools/render-static.php <site-id>` writes `cache/static/{slug}/` (pages + used files). Serve it like normal hosting (gzip, cache headers) with `php -S localhost:8099 -t cache/static/{slug} tools/static-server.php`, then run Lighthouse. This is the start of the Phase 5 exporter.
- **Stock photos:** `stock/{business-type}/`, sources and licences in `stock/CREDITS.md` (Pexels License; no recognisable faces or brand logos).

### Section library, part 2 (Phase 4C-2)

- **New sections:** features (icon grid / photo + list), stats (count-up, final value always ends up on screen), before-after (drag compare; the real control is an `<input type=range>`), branches (from Business info → Branches, click-to-load map each), brands (logo grid / marquee that pauses on hover and stops for reduced motion), coverage areas (chips + "check your area" search + WhatsApp fallback), video (YouTube / Vimeo click-to-play facade, `youtube-nocookie`), instagram (posts you pick — no API or login), newsletter (WhatsApp "join" button until leads arrive in Phase 6), custom HTML.
- **Custom HTML:** new SchemaForm field type `html`, cleaned on save by `Sanitizer::customHtml()` (HTMLPurifier): no scripts, event handlers, forms or `javascript:` links; limited inline styles; iframes only from YouTube and Google Maps (`Sanitizer::IFRAME_PATTERN`).
- **Video links:** `UrlRules::video()` / Twig `video()` understands youtube.com/watch, youtu.be, /shorts, /embed and vimeo.com links.
- **No third-party loads before a click:** the footer v3 map and the contact v2 map are now click-to-load too (`_shared/map_facade.twig`). No template contains an `<iframe>` any more.
- **Dark-mode-safe tints:** `--tint`, `--tint-2`, `--tint-accent` (in `base.css`) mix the brand colour with the current background; use them instead of the fixed `--primary-50…` scale for soft backgrounds.
- **Opening hours text:** a slot ("11:00 AM – 3:30 PM") never wraps inside; lines break only between slots (no-break spaces + a word joiner after the dash).
- `image()` takes `loading: 'eager'` for images that must not be lazy (before/after pair) without a priority boost.

### Export & versions (Phase 5A)

- **Publish tab (`admin/publish.php`):** settings (primary domain, base path, detail pages per item type + URL folder), "Export now", export history (download ZIP, LIVE pin, delete, check report) and versions.
- **`Engine\Exporter`** renders with `Renderer` only (mode `export`, `Engine\ExportUrls`):
  - `index.html`, `about/index.html`, detail pages `products/{slug}/index.html`, and `404.html`.
  - All links are **relative** to the page (`../`, `../../`), so one ZIP works at a domain root and in a subfolder. Only `404.html` uses the absolute **base path** (it can be served at any depth).
  - It copies **exactly the files the HTML refers to** (`src`, `srcset`, `href`, CSS `url()`) from `uploads/`, `assets/`, `stock/` — never PHP, `.htaccess` or config. No `.htaccess` is needed (clean-URL folders).
  - Images: WebP variants only (400/800/1600). The original is used only when no variant covers its size. A **wide** WebP (≤2400px) is made on upload for images wider than 1800px and is offered only to full-width heroes (`image(…, {wide: true})`) and section backgrounds (large screens). Media tab → "Make large sizes" adds it to older images.
- **`Engine\ExportChecker`** checks the finished folder:
  - errors: broken internal links / missing files, leftover `media:` or `{placeholder}`, missing `<title>`, duplicate ids, `javascript:` links, forbidden files
  - warnings: not exactly one `<h1>`, images without alt, pages over 500 KB, HTML parser complaints
- **Files:** `exports/{slug}/{stamp}/site/` (the site), `…/report.json`, `exports/{slug}/{slug}-{stamp}.zip` (files at the ZIP root). History in the `exports` table (migration 005). The newest 10 are kept; the one marked **LIVE** is never removed automatically (one per site).
- **Detail pages:** `layouts/detail.twig` (photos + lightbox, price / MRP / % off, stock, facts from the type's fields, order / call buttons, description, related items). Item names in lists link to them when the type is switched on. Preview: `preview.php?site=5&item=12`; 404: `preview.php?site=5&notfound=1`.
- **Forms:** until the Phase 6 endpoint exists (`data-form-endpoint`), the contact form opens WhatsApp with the filled-in fields.
- **Versions (`site_versions`):** a JSON snapshot of site theme/settings/domain, `site_info`, pages, sections, items and categories (media stays referenced). Saved on every export and by hand. Preview any version (`preview.php?…&version=ID`, nothing is changed). Restore saves the current state first, then puts the rows back with their original ids; images missing from the library are listed.
- **Local checks:** `php tools/render-static.php <site-id>` builds a copy into `cache/static/{slug}/` with the same exporter and prints the check report (no version / export record). `tools/static-server.php` serves it like hosting (gzip, cache headers, nearest `404.html`).

### SEO (Phase 5B-1)

- **SEO tab (`admin/seo.php`)**, stored in `sites.settings_json → seo` (`Engine\Seo`):
  - title pattern + home title with a whitelist of placeholders (`{page}` `{site}` `{city}` `{tagline}`, filled by `str_replace`), default description, price range, cuisine
  - share image: own image, or an automatic one (`Engine\OgImage`, GD, 1200×630 JPEG in `uploads/site-{id}/og/`) from the home page photo + logo + brand colour (+ business name when a TTF font is in `assets/og-fonts/`)
  - Google Analytics 4 / Tag Manager / Meta Pixel IDs (validated; the snippet is built from the ID), Google + Bing verification, custom code for `<head>` and before `</body>` — **only in exports**, never in the preview
  - SEO of every page (`pages.seo_json`): title, description, share image, noindex — with counters and a Google-style preview (`assets/admin/seo.js`)
- **Items:** detail pages have their own SEO card in the Content tab (`items.seo_json`, migration 006). Their share image is the item's first photo.
- **In every page `<head>`:** canonical, robots (noindex), Open Graph + Twitter card, verification (home), JSON-LD (`Engine\JsonLd`): the business with its schema.org type per business type, address, geo, opening hours, social links and branches (home); `BreadcrumbList` (other pages); `Product` / `MenuItem` with an `Offer` (detail pages with a price). URLs are absolute from **domain + base path**; without a domain those tags are left out.
- **Export adds** `sitemap.xml` (pages and detail pages that are not noindex; needs the domain), `robots.txt`, and a forwarding page (meta refresh + canonical + noindex) at every old address from the `redirects` table. The checker also follows absolute links to the site's own domain (canonical, share image) and every sitemap address.
- **Redirects** (migration 006): recorded automatically when a page or item slug changes (they always point to the current address); manual ones (old path → site path or full URL) in the SEO tab. A redirect is skipped when a real page is at that address or its target is gone.
- **Fonts:** the rupee sign is taken out of the Hindi/Odia font ranges, and the detail page's "related" block is `content-visibility: auto`, so Hindi fonts are not downloaded for the first screen.

### Legal pages, publish checklist, demo mode (Phase 5B-2)

- **Delay tracking scripts** (SEO tab, on by default): GA4 / Tag Manager / Meta Pixel load on the visitor's first tap, scroll, key press or mouse move, or 3 s after the page has loaded — the page itself stays at full speed. New sites start with the title pattern `{page} | {site}, {city}`.
- **Legal pages** (Pages tab → Legal pages): Privacy policy, Terms and conditions, Refund and cancellation policy from `Engine\LegalTemplates` (refund ticked by default for shops and restaurants). Each is a page of type `legal` (not in the menu) with one `legal` section (title, last-updated date, text). The text uses placeholders (`{business}`, `{email}` …) so it follows Business info; contact lines are only added for details that exist. Published legal pages are linked in every footer. On single-page sites their menu links to the home page's sections.
- **Publish checklist** (`PublishChecklist`, Publish tab): builds a throw-away copy into `exports/{slug}/_check/` and checks contact details, address, hours, logo, favicon, domain, descriptions and title lengths, share image, legal pages, stock photos, demo mode, plus everything `ExportChecker` finds. Score = 100 − 20 per error − 5 per warning; every item has a **Fix** link. With errors, "Export now" asks first; such an export is stored with status `errors` and **cannot be marked LIVE** (button disabled, refused by the server too).
- **Demo mode** (site status "Demo"): "Demo website" badge, `noindex, nofollow` on every page, no tracking, `robots.txt` with `Disallow: /` and no sitemap, and "Sample images — for demonstration only." in the footer when stock photos are shown. Stock photos are recognised by `Engine\StockPhotos`: library images whose `media.hash` is the sha1 of a file in `stock/`.

### Regions and second-language names

- **Region** (Details tab, `sites.settings_json → region`, default India): `Engine\Region` holds what differs per country — currency and price format (`₹1,00,000` / `SAR 5`, `SAR 1.50`), phone rules and the WhatsApp country code, time zone (offer dates, open-now), postal code format, country / currency in structured data, `og:locale`, the WhatsApp order text, and the wording of the legal templates. India and Saudi Arabia exist; add a country in `Region::REGIONS`.
- The Renderer and the admin pages of a site call `Region::set()`, so `Money::format()` / `Money::inr()` (same thing), `PhoneRules`, `UrlRules::whatsappNumber()` and `BusinessHours::now()` follow the site without extra parameters. Pages carry `<html data-tz data-tz-offset>` for `site.js`.
- **Menu items** have three more fields: *Name in second language* (shown under the dish name with `dir="auto"` and the right `lang`), *Calories (kcal)* and *Note* (chips). "Veg / non-veg" has a *Not specified* option (no mark). Fields may list other import headers in `import_as` (`"Arabic name"`, `"kcal"`); `Price (SAR)`-style headers map to the price.
- **Arabic** text uses Tajawal (`assets/fonts/tajawal/`, loaded only on pages that contain Arabic).
- **Menu section:** "Group by category" can be switched off for a short selection without category headings (e.g. "Popular dishes" = featured items, photo cards); dish names are then `h3` instead of `h4`.
- **Menu category tabs:** "Show one category at a time" turns the category buttons into tabs (`sections/menu/script.js`): every category stays in the HTML, the others are `hidden` (shown without JavaScript). The first photo of a page (first eager image with size variants) is preloaded from `<head>`.
- **Item photos in menus:** "Show item photos" puts a 60px thumbnail beside each dish in the classic menu — the item's own photo (tap to enlarge, gallery lightbox), else its **category photo** (`item_categories.image`, migration 008; set in Content → Categories → photo button; no zoom), else nothing. Photo cards (v2) use the category photo the same way. Hidden categories' thumbnails are lazy and load only when their tab opens.
- **Images:** variants are 200 (thumbnails) / 400 / 600 / 800 / 1600. Besides those, every raster image gets a WebP at its own width when that is not one of those sizes (a 1254px PNG, a 206px logo), so pages never load the original. Media → "Make large sizes" adds it to images uploaded earlier. Gallery links without alt text get an `aria-label`.

### Backups

- `php tools/backup.php` (or **Backup now** on the dashboard, or `tools\backup.bat` from Windows Task Scheduler) writes `wf-YYYYMMDD-HHMM.zip` with `database.sql` (mysqldump), `uploads/` and `manifest.json` into `BACKUP_DIR` (default `backups/`, git-ignored and blocked from the web). Not included: `config.php`, `exports/`, `cache/`, `vendor/`, the code.
- `config.php` (optional): `BACKUP_DIR` (use a synced folder), `BACKUP_KEEP` (default 14, older ZIPs are deleted), `BACKUP_PASSWORD` (AES-256), `MYSQLDUMP_PATH`.
- The dashboard shows the last backup and warns about a failed run, a backup older than 2 days, a missing password and a destination inside the project.
- Restore steps, Task Scheduler set-up and the record of the test restore: `tools/restore.md`.

### Blueprints, duplicate site (Phase 7A-1)

- A blueprint is one JSON document: website type, region, theme, header/footer settings, pages with their sections (type, variant, style, sample content), item categories and a few sample items. Built-in ones live in `blueprints/sites/*.json` (read-only); saved ones in the `presets` table. **Blueprints** in the menu: preview, rename, delete, export / import JSON.
- **New site → Start from a blueprint** fills the site: stock photos are imported into its Media library, sample texts and items are remembered (`settings.blueprint`), and the publish checklist warns while they are still there ("Sample text abhi bhi hai…").
- **Site → Details → Save as blueprint** (`Blueprint::fromSite`). Client data never goes in:
  - name, city, address parts → `{business}`, `{city}`, `{address}`; phones, e-mails, links, social handles removed; team and reviewer names → "Team member" / "Customer name" (and "the team" where other texts mention them); coverage areas → "Area 1…"; map landmark and reviewer location emptied; custom-HTML sections left out.
  - photos: one that is already a stock photo (same file hash as a file in `stock/`) stays; an own photo in a section or on a category is replaced by a photo from `stock/{business-type}/` (by file name when it fits); own photos of sample items are dropped, never replaced.
  - sample items: at most 8 categories × 4 items per item type, items with photos first.
  - then the final check (`Blueprint::audit`) reads the whole blueprint again; any own media, phone number, e-mail, link, handle, name, address or city left **blocks the save** and is listed. An imported JSON goes through the same cleaning as the editor (`Blueprint::validate`) and the same check.
  - what no check can know (a description that only fits that business) stays: read the preview once.
- **Duplicate site** (`SiteDuplicator`): a full copy as a new Draft for the same or another client — Business info, pages, items, design, media files (by hash, no double files). Not copied: exports, versions, redirects, domain, tracking IDs.
- Stock photos: `stock/{business-type}/`, credits in `stock/CREDITS.md`. `stock/dental/` is kept for a future Dental blueprint.

### Saved blocks, global blocks, copy to another site (Phase 7A-2)

Three ways to reuse a section (migration `009_blocks.sql`):

- **Saved block** (`saved_blocks`, any site) — section menu → *Save as block*. Cleaned and checked exactly like a blueprint (`Blueprint::blockFromSection`): client data left blocks the save and is listed; free-HTML sections cannot be saved. *Add section → Saved blocks* adds one to a page (stock photos are imported, its texts count as sample content). **Saved blocks** in the menu: preview, rename, delete.
- **Global block** (`global_blocks`, one site) — section menu → *Make global*, then *Add section → Global blocks* on other pages. Every placement is an ordinary `sections` row with `global_block_id` and a full copy of the content; saving one placement (or changing its variant) writes content, style, variant and CSS to the block and all other placements (`GlobalBlockRepository::syncFrom`). Position, shown/hidden and device visibility stay per page. *Detach* / deleting the block (Pages tab) leaves ordinary sections. Version restore and Duplicate site keep the links; a blueprint gets ordinary sections.
- **Copy to another site** (`SectionCopier`) — a section (section menu) or a whole page (Pages tab). Same client: texts as they are, every photo used is copied into the target's Media library. Another client: needs a confirmation; the source business's own name, phone, WhatsApp, e-mail, address and city become `{business}` `{phone}` … placeholders (`Blueprint::guardText`), what cannot be replaced (staff / reviewer names, local places, other numbers and links) is listed to check by hand; only stock photos are copied, the source client's own photos are left out and listed. Prices and descriptions are copied as they are. Item lists lose their category.

### Client onboarding links (Phase 7B-1)

- The form a client fills in lives in the separate **`api/`** app (its own database, config and README — `api/README.md`); the admin shares only one secret with it. `config.php`: `ONBOARDING_URL`, `ONBOARDING_SECRET` (see `config.sample.php`); migration `010_onboarding.sql`.
- Site → Details → **Client onboarding link**: choose the parts to ask (details, hours, social, logo, photos, price list, questions for the business type) and how many days it works. The link is a signed token (`Onboarding::token`, read by `api/lib/token.php`), so making one needs no connection to the hosting. Cancel takes a link back.
- The form: mobile first, one step at a time, saved as a draft after every step, English + Hindi (`api/lib/lang.php`), locked after **Send**. Files are checked by their real content and kept in a folder the web server refuses to serve.
- The price-list step offers an Excel sheet per business type (`php tools/build-onboarding-templates.php` → `api/onboarding/templates/`); a filled sheet maps itself in the items import.
- **Check for answers** asks the api app which links were sent. **Sync** (`OnboardingSync::sync`, `api/sync.php`, every request signed) copies the answers and files to `uploads/_onboarding/<link id>/` (never served, in the backup), checks each file's SHA-256, and only then asks the api app to delete its copy — sending the hashes; the api app checks them again and deletes nothing when one is missing or wrong. An incomplete sync leaves everything on the server and the link "Filled in". A purged link stays locked for the client.
- **Review and apply** (`admin/onboarding.php`): each answer next to what the site has now, ticked rows replace it (validated with the site's own phone / postal / e-mail rules; an answer that fails is shown but cannot be applied). Logo and photos go through the normal media processing into the folder "From client". A price-list sheet opens in the items import with its columns matched; a PDF or photo is kept for typing in. Answers without a Business info field are listed as notes.
- Cancelling a link also deletes what the client had entered on the server.
- **Hours past midnight**: a slot whose closing time is earlier than its opening time (18:00 – 02:00) runs into the next morning and belongs to the day it starts on — in Business info, the onboarding form, Apply, the timetables, JSON-LD and "Open now" (`BusinessHours::status` and the same rules in `layouts/site.js`, in the site's country time). Only the last slot of a day can do that.
- **Directions link**: Business info → Location takes the place's Google Maps share link (`UrlRules::directionsLink`: maps.app.goo.gl, google.*/maps, goo.gl/maps, https only; stored in the site settings as `directions_url`). Every "Get directions" button uses it; without it they search for the address. The embed link for the map stays a separate field. Apply fills it from the client's answer.

### Prospecting (Phase 6A-1)

Businesses to pitch to live in `prospects` (migration `011_prospects.sql`) — separate from `clients` (a client row is made only when a prospect is Won) and from `leads` (enquiries from a site's own forms).

- **Import** (`admin/prospects-import.php`, `ProspectImport`): CSV / Excel → match columns → preview → import. The headers of the scraper tool's export map themselves (`name, category, phone, whatsapp, address, city, rating, reviews_count, website, maps_url, place_id, lat, lng, lead_notes, social_links, extra_phones`). A default country is chosen for rows without one. No website but a Facebook / Instagram page in `social_links` → that page is kept as the website; `extra_phones` go into the notes.
- **Dedupe**: same place id, else same phone (digits without country code), else same name in the same city — against saved prospects and inside the file. A duplicate is skipped or updated; an update never changes stage, notes or "Do not contact", and an empty cell never wipes a value.
- **Score** (`ProspectRules::score`, 0–100): no website +40, only a social page / listing +30, rating ≥ 4.0 +15, reviews ≥ 30 +10, a blueprint fits +15; Hot 70+, Warm 40+. No phone → "No contact"; permanently closed → "Excluded" (hidden unless filtered for). Every prospect keeps how its score was reached.
- **Category → blueprint** (`ProspectRules::blueprintFor`): keyword rules per blueprint, whole words, first match wins; restaurants in SA / AE / QA / OM / KW / BH get the Gulf blueprint; lodge, resort, guest house … and anything unmatched → "No blueprint" until one is chosen by hand.
- **Settings** (`admin/settings.php`, table `app_settings`): weights, limits, the list of social / listing sites, the keyword rules, auto-delete of Lost / Do-not-contact after N months. Saving re-scores every prospect.
- **Pipeline** (`admin/prospects.php`, `admin/prospect.php`): table with filters, search and bulk actions; board with one column per stage (drag to move); a prospect's page with details, score, blueprint, stage, notes, follow-up date and timeline.
- **Do not contact** is remembered: the stage stores SHA-256 hashes of the phone and place id in `prospect_suppressions`, so the business stays "Do not contact" when it is deleted and imported again. No demo or pitch is made for it (Phase 6A-2 checks this on the server).
- Sample files: `tools/samples/prospects-sample.csv`, `prospects-sample-scraper-style.csv`.
### Demos, pitch messages and sending (Phase 6A-2)

Migration `012_prospect_demo.sql` (demo code, expiry, first-sent time, count on `prospects`).

- **Create demos** (`ProspectDemo::create`, `admin/prospect-demos.php?do=create`): tick prospects → "Create demos". One request per demo, with progress. A demo is the prospect's blueprint filled with its name, phone, WhatsApp (a mobile number), address, PIN, directions link and region, status Demo, domain and `/{slug}/` base path from Settings, legal pages, 30 days. Demo sites belong to the holding client "Demo prospects" until the prospect is Won.
- **Not made, with the reason shown** (`ProspectDemo::blocker`, checked on the server): Do not contact, Won / Lost, permanently closed, no phone, no blueprint, a country without a region (only India and Saudi Arabia have one), a demo that exists.
- Stock photos are resized once: `Blueprint::importStock` copies the finished files from any site that already has the same photo (`MediaRepository::findAnyByHash`).
- **Export demos** (`?do=export`): every demo is built into its own `{slug}/` folder (no export history), then one ZIP in `exports/_demos/` — extract it once in the web root of the demo domain. The newest five ZIPs are kept. Expired demos are listed with the folders to delete on the server; nothing is deleted automatically.
- **Pitch** (`Pitch`): English / Hindi / Odia × short / detailed / offer, editable in Settings with your name, phone, a price text per region, the daily limit and an opt-out line per language. Fields `{business} {city} {rating} {reviews} {demo_link} {price} {my_name} {my_phone}`; a part in `[[double brackets]]` is dropped when a field in it is empty.
- **Send** — always by hand (`admin/prospect-send.php`, the prospect's page and the send queue): edit the message → **Open in WhatsApp** (a `wa.me` link with the text; only for a number WhatsApp can use) or **Copy**. Either marks the prospect "Sent" (when it was New / Demo ready), counts it and writes the message into its timeline. A pitch needs a live demo and is refused for Do not contact. After the daily limit of *new* contacts (default 25) a confirmation is required.
- Category rules: a category that is exactly "Hotel" gets no blueprint (looked at by hand); pharmacy / chemist / medical store → Shop.
- A prospect in a Gulf country gets its message in English first (`Pitch::languageFor`); elsewhere the language chosen in Settings.
- `tel:` links are always international (`Region::telNumber`: +91…, +966…, landlines with their area code); the number shown stays as typed. Toll-free numbers stay national.

### Demo views, follow-ups, Won → client (Phase 6A-3)

Migration `013_prospect_views.sql` (view counters and `followups_sent` on `prospects`) and, in the **api** database, `api/schema-002-tracking.sql` (`demo_events`).

- **The link** a prospect gets is `https://…/{slug}/?r=<code>-<tag>` (`ProspectDemo::query`): the demo code plus a 6-character HMAC of it with `ONBOARDING_SECRET`, so views cannot be reported for codes that were never issued.
- **The beacon** (`layouts/site.js`, only in an exported **Demo** site — `Renderer::trackDemoViews`, `data-track` on `<html>`): a visitor who came through such a link sends "opened" after 2.5 s on a visible page, and "pressed" for WhatsApp, Call, Directions and menu tabs, to `api/t.php`. No cookie; the code lives in `sessionStorage` for the visit. Your own visits: open the demo once with `?notrack=1` and that browser is never counted.
- **Nothing personal is stored**: an event is a demo code, a kind, a page and a time. The rate limit keeps a daily salted hash of the address, never the address.
- **Sync** (`ProspectViews::sync`): the "Sync views" button on Prospects, and by itself when Prospects or the dashboard opens (at most every 15 minutes, 5 s timeout, a failure only leaves a note). Events are added to the prospect (`views_json`, per day: views, pages, buttons) and then deleted on the server. The first view moves New / Demo ready / Sent → **Viewed**; the timeline gets one line per day.
- **Shown**: "Demo views" column and badge in the list and on the board, a "Demo views" card on the prospect's page, dashboard cards "Aaj kisne demo dekha", "Aaj ke follow-ups", "Decide".
- **Follow-ups** (`ProspectFollowups`, send queue → Follow-ups): Day 3 and Day 7 after the first pitch while the prospect is Sent or Viewed, and any follow-up date set by hand. Templates `day3` / `day7` in three languages (Settings); `[[{if_seen}…]]` is kept only when the demo was opened, `[[{if_unseen}…]]` only when it was not. A follow-up does not count against the daily limit of new contacts. After Day 7 the stage stays as it is.
- **Decide** (send queue → Decide): the demo's time is over and there was no reply → Mark Lost, one more follow-up (keeps the demo 15 more days) or keep the demo 15 more days. Nothing becomes Lost by itself.
- **Convert to client** (`ProspectConvert::run`, the prospect's page): a `clients` row from the prospect; the demo site moves to it with status Draft, the chosen package, no domain, base path `/`, no expiry; an onboarding link (Phase 7B) is made; the stage becomes Won. The page then shows the client, the link and a **welcome message** (template `welcome`, field `{onboarding_link}`). Refused for Do not contact and for a prospect without a phone number.

### Quick add and opening the panel from a phone (Phase 6A-4)

Migration `014_prospect_photos.sql` (`photos_json` on `prospects`).

- **Quick add** (`admin/prospect-add.php`, Prospects → "Quick add"): one prospect typed in on the phone — name, category (the category rules of Settings, or free text), phone, area, city, country, notes, source **Field visit / Referral / Social media** (`ProspectRepository::QUICK_SOURCES`; a referral can name who told you, a social prospect can carry its page link, which scores as "social only"). Cleaning, score, blueprint, the duplicate check (phone, name + city) and the "Do not contact" memory are the ones of the import. A duplicate is not saved; the existing prospect is shown.
- **Photos** (`ProspectPhotos`): up to 3 per prospect (shop front, visiting card, board / rate list), from the form or the prospect's page. Each upload is decoded by its real bytes, turned upright, shrunk to 1600 px and written again as a JPEG. The files are in `uploads/_prospects/{id}/`, which the web server refuses; the panel shows them through `prospect.php?action=photo` (login required). They are deleted with the prospect and are part of the backup.
- **From a phone** (`base_url()` in `includes/helpers.php`): links are normally built from `BASE_URL`. A request whose `Host` is listed in `ALLOWED_HOSTS` (config.php — e.g. the computer's Tailscale name) gets its links for that host instead; any other host keeps getting `BASE_URL`, so an invented Host header never ends up in a link or redirect. Login, its rate limit, CSRF and the session are unchanged. Exports never use this address.
- Not built: finding businesses through OpenStreetMap (almost no phone numbers for small Indian towns).

### Find businesses with Google Places (Phase 6A-5)

Migration `015_places.sql` (`places_searches`, `places_usage`; `google_fetched_at`, `own_fields`, `website_status`, `website_checked_at` on `prospects`). Key: `GOOGLE_PLACES_KEY` in config.php — it is only ever sent in the header of a request to `places.googleapis.com`, never shown, logged or put into an error.

**Google's terms restrict what may be kept from Places (the place id; coordinates for 30 days) and how the data may be used. Using this feature for prospecting is the owner's decision and at the owner's risk; the expiry below is this panel's own discipline, not a licence.**

- **Search** (`admin/prospects-find.php`, `Places`): country, state, city or "near" (latitude,longitude pasted from Maps + radius up to 50 km — no Geocoding API), a kind of business (the category rules, or free text), 20 / 40 / 60 results. Text Search (New), 20 per page, `nextPageToken`. Field mask: id, name, address, address components, location, types, business status, Maps link, national and international phone, website, rating, number of ratings — **never reviews or photos**. The searched word becomes the prospect's category.
- **Cost first**: "Check the cost" shows the API calls (one per 20 results), this month's calls and today's searches; only "Search now" sends anything. Limits in Settings (default 5 searches a day, 300 calls a month); every request is counted before it is sent, and at a limit nothing more goes out.
- **Preview and import**: the import preview of Phase 6A-1 (`ProspectImport::analyze`) — New / Duplicate (place id, phone, name + city), score, blueprint, "Do not contact" memory. Ticked new ones are imported with source `places`.
- **Cache**: the same search within 24 hours opens from `places_searches` (0 calls, not a search of the day). After 24 hours the stored results are emptied; the row stays as a log line.
- **Expiry** (`ProspectGoogle`): a prospect shows when its Google data came. After 30 days it gets an "Expired" badge (filter "Expiring / expired" in the list). Nothing changes by itself: **Refresh** (Place Details, 1 call) or **Clear Google fields** (address, PIN, coordinates, rating, reviews, website, Maps link and the phone; the name and the place id stay).
- **Own data** (`own_fields`): a field changed in "Business", or ticked as "Confirmed by me", is the user's own — never overwritten by a Refresh, never cleared. Name, phone and WhatsApp become own by themselves when the prospect reaches Replied, Meeting or Won.
- **Website check** (`WebsiteCheck`; the prospect's page, or "Check their websites" for up to 15 ticked prospects with a site of their own): `ok` / `no_https` / `broken`; broken +25, no https +10 (Settings). Guarded against SSRF: only http/https and ports 80/443, the host is resolved first and every address must be public IPv4 (private, loopback, link-local, carrier-NAT / Tailscale and reserved ranges are refused), the request is pinned to the checked address, redirects are not followed by curl — each of at most 3 hops goes through the same checks — 5 s per request, 16 KB of body at most.
- "Google Maps" is named as the source on the preview and on the prospect's page.

### Hospital blueprint

`blueprints/sites/hospital.json` (built-in, business type `hospital`, Corporate preset, single page), photos in `stock/hospital/`. No migration.

- **Emergency bar** (site element, `layouts/elements/_emergency.twig`): two large tap-to-call numbers above the header — "24×7 Emergency" and "Ambulance"; on phones the bar stays at the top and the sticky header sits below it. A number left empty comes from Business info (first / second phone).
- **Doctors** (Team section): new fields Department and OPD days/time, and an optional "Book with this doctor" WhatsApp button whose message carries the doctor's name (`{name}`, `{department}`). A person without a photo gets initials; "Dr." and a bracketed note are not part of them.
- **Insurance / TPA / schemes** (Brands section, variant "Text chips"): names as text, never logos. The section has a tick "Empanelment confirmed by hospital"; until it is ticked the publish checklist shows an **error**, so the site can be exported as a demo but not marked live.
- **Publish checklist for hospitals and clinics** (`PublishChecklist::medicalClaims`): a warning for words that read like a medical promise (best, guaranteed, cure, 100%, painless, No. 1, world-class …) outside the legal pages, and for a Before / after section. Sample doctors, figures, packages and feedback are caught by the "sample text still there" check of every blueprint.
- **Sample content rules** of this blueprint: figures are labelled "sample figure", doctors and packages "(Sample)", feedback starts with "Sample:" and is about service only (no treatment results), no star average, no Google badge. Photos show buildings, rooms and equipment — no people.
- **Category rules**: a new rule "Hospital" (hospital, nursing home, multispeciality, medical college) stands before "Clinic" (clinic, doctor, dentist, diagnostic …). Rules saved before a rule existed get it added at its place (`ProspectRules::withNewRules`).
- **Pitch**: a price per blueprint (Settings → Price by blueprint; Hospital: ₹4,999) replaces the region’s price for that blueprint’s prospects. A price is the amount only — the templates say "Starting from {price}" in their own language, and an older text such as "₹999 se shuru" is read as "₹999" (`Pitch::amountOnly`). Prospects with a hospital blueprint get the **formal templates** (`Pitch::formalDefaults`, English and Odia: short, detailed, day 3, day 7); Hindi shows the English text, and there is no "offer" message.

### Play School, School and College / Institute blueprints

`blueprints/sites/{playschool,school,college}.json`, business types `playschool`, `school`, `college`; photos in `stock/playschool/`, `stock/school/`, `stock/college/` (no children, students or teachers). Single page; Creative, Minimal and Corporate presets.

- **Play School**: "Admissions open {year}", programmes with age and timing (Content tab, category Programmes), why parents choose us, a day at school, fees "from", parents' feedback, FAQ (age, timings, pickup), timings, map, contact.
- **School**: an "Admissions open" announcement bar (dates editable in Header & footer), principal's message, board affiliation chips, academics, facilities, **Notice board**, achievements, admission steps, **Mandatory Public Disclosure**, FAQ, timings, map, contact.
- **College / Institute**: courses (duration, eligibility, seats), departments, faculty (initials), approval chips, placements and results, campus, admission steps, notices, FAQ, map, contact.
- Every sample name says "(Sample)", every figure "(sample figure)", feedback starts with "Sample:".
- **`{year}`** placeholder (the current year) in any text.
- **Notice board** section (`sections/notices`): dated notices, newest first, the newest N shown; a notice can link to a page or one of the site's PDFs.
- **PDF documents** (site → **Documents** tab, `SiteDocuments`): PDF only (checked by its bytes), up to 10 MB, stored under a random name in `uploads/site-{id}/docs/`, copied into an export when a page links to it. Sections pick a document in a `document` field.
- **Public disclosure** section (`sections/disclosure`): titles with a PDF each; on the real site it is hidden until at least one entry has a PDF (`hide_if_empty` "items.document").
- **Text chips** have a kind — insurers / board affiliation / approvals — and the publish checklist shows an **error** until "Confirmed by the client" is ticked, worded for that kind.
- **Checklist for education** (`PublishChecklist::educationClaims`): a warning for "100% placement / results", "guaranteed job / admission", "rank 1", "No. 1", "best". For schools and play schools, `childrenContent()` warns when the client's own photos (gallery, achievements, reviews, team) or achievement texts that may name a child are on the site, until "Parents' permission taken" is ticked on the Publish page.
- **Category rules**: Play School (play school, preschool, kindergarten, montessori, day care, creche) and College / Institute (college, university, institute, coaching, tuition, training centre, nursing college, ITI) come before School (school, vidyalaya, convent …). "Dance / music / cricket / sports academy" get no blueprint.
- **Pitch**: template sets by blueprint type (`Pitch::formalSet`): hospital, education (school and college — with "Fee, attendance and admission software is also available."), play school (friendly). English and Odia; Hindi shows English; no offer. Prices: Play School ₹2,999, School ₹4,999, College ₹6,999 (a blueprint added after the last Settings save gets its default).

### Showcase demos

`admin/showcase.php` (Blueprints → "Showcase demos"), `includes/Showcase.php`. One public sample site per blueprint for social-media posts, under the client "Saroj Digital Showcase": `hospital-demo`, `clinic-demo`, `gym-demo`, `restaurant-demo`, `salon-demo`, `shop-demo`, `isp-demo`, `playschool-demo`, `school-demo`, `college-demo`, `services-demo` — made-up names, city Brahmapur. Dressing also replaces “Area 1 …” coverage lists with Brahmapur localities and items still called “Sample product N” with real-looking products; the export check refuses either.

- **Only your own number**: phone and WhatsApp are "Your phone" of Settings → Pitch, so the emergency bar, the booking buttons and the bottom bar use it too. Nothing is made while that setting is empty or still a test number.
- **Dressing** (`Showcase::dress`, also "Refresh numbers"): status Demo, the demo domain and `/{slug}/`, sample opening hours, a banner at the top and a call-to-action above the footer that open your WhatsApp with "Mujhe {category} jaisi website chahiye", the footer credit. Text chips (insurance, affiliation, approvals) and the texts that point at them are removed — a sample claim is not shown in public.
- **Export all into one ZIP**: every site is built into its own `{slug}/` folder and searched for phone numbers (`Showcase::leaks`: call and WhatsApp links, structured data, numbers in the text). Any number that is not yours, or a view beacon, marks the site in red and no ZIP is made. The ZIP is `exports/_showcase/showcase-<time>.zip` (the newest three are kept) — extract it once in the web root of the demo domain.
- **Placeholder people** (`includes/SamplePeople.php`): “Trainer name 1”, “Doctor name 2”, “Customer name”, a bare “Team member” never go public. The dressing replaces them with marked samples (“A. Das (Sample)”, “Dr. R. Sharma (Sample)”, “Coach R. Nayak (Sample)”, reviews “Customer (Sample)” with “Sample:” in front), and the export check refuses the ZIP if one is left. The publish checklist warns about them on every site, and the Blueprints page offers a one-time “use sample names” for your own blueprints that still have them.
- **View beacon**: only the export of a site that is a prospect's demo carries it (`ExportRepository::beaconFor`); showcase sites and any other Demo-status site do not.

### Design styles

A design style is a layout family, separate from the theme preset: the preset gives colours, the style gives structure — which variant each section type uses, the header and footer, spacing, type scale, decoration and photo treatment. Content is never changed (every variant reads the same fields).

- `design_styles/{key}/style.json` — `name`, `description`, `sort`, `fonts` (recommended font pair), `header`, `footer`, `sections` (`{"hero": "v9", …}`; a type it does not name keeps its variant). `design_styles/{key}/style.css` — rules under `body.ds-{key}`, added whole to a page whose settings have `design_style` (`Engine\DesignStyles`, hook in `Renderer::assemble`).
- **Editorial** (DM Serif Display + DM Sans, header v5, footer v1): hero v9, services v3 (numbered), about v3 (long-read, drop cap), stats v3, gallery v3 (captions from the photo description), testimonials v3 (pull quotes), cta v3 (big type), contact v3 (split). Rules instead of boxes, square photos, sections left aligned.
- **Bento** (Outfit + DM Sans, header v1, footer v2): hero v10, services v4, about v4, stats v4, gallery v4 (mosaic), testimonials v4 (masonry). Rounded tiles on a tight grid, flat, pill buttons. On phones only services and testimonials scroll sideways.
- **Bold Type** (Oswald + Roboto, header v2, footer v4): hero v11 (giant capitals + photo strip), services v5 (big list), stats v5 (giant numbers on the brand colour), testimonials v2, cta v3. Heavy rules, square corners, the label as an accent block.
- **Split Story** (Playfair Display + Lato, header v1, footer v3): hero v12 and about v5 (photo to the edge on one half, words on the other), services v6 (alternating rows), cta v2, contact v3. Italic serif labels, soft tinted panels.
- **Photo First** (Montserrat + Lato, header v4 over the photo, footer v2): hero v13 (full-screen photo, words low on a shade; header v4 floats over it like over v2), gallery v5 (large photos, wide and narrow), services v2. No frames on photos.
- **Swiss Minimal** (DM Sans + DM Sans, header v1, footer v1): hero v14 (labels over a rule, large headline, column grid), services v7 (index table), features v3 (numbered points), stats v3. No shadows or rounded corners, hairlines between sections.
- **Playful** (Nunito, header v1, footer v4): hero v15 (blob photo with sticker badges), services v8 (colourful tiles), testimonials v5 (speech bubbles), gallery v6 (tilted instant photos). Pill buttons, wavy label underline; motion only when the visitor has not asked for less.
- Font pairs added for the styles: Outfit + DM Sans, Montserrat + Lato, DM Sans + DM Sans (light latin-ext files: the ₹ sign loads the latin-ext file of the body font).
- **Style Gallery** (`admin/styles.php`, Blueprints → "Style Gallery"): each style on the Restaurant, Hospital, Gym, Play School or Salon blueprint, desktop and phone frames, rendered in memory with the recommended fonts — nothing is saved.
- **Applying to a site** (`SiteStyle::apply`): saves a version first, then changes the section variants, header, footer and `design_style`, and the font pair when asked. **Design tab → Style**: dropdown (★ = suits the business type), "Recommended fonts bhi lagao" (on by default), Apply; "None" removes the style's CSS layer and keeps the layouts. Unsaved Design-tab edits stay (only the font pair follows).
- **Suitable styles** (`includes/StylePlan.php`): a blueprint's `styles` list (first = default) — in the built-in JSON files; your own blueprints use the list of their business type until "Set styles" (Blueprints page) writes it in. Import/export and "Save as blueprint" carry the list. New site from a blueprint: its default style is pre-chosen (Design style field), with its fonts.
- **Hero options**: each style has two (`heroes` in `style.json`, e.g. Bento v10 / v3).
- **Style shuffle** (Prospects → Create demos, on by default): each demo gets a style from its blueprint's list — never the same as the last demo of that city and blueprint, the least used one there — and the hero option not used last / least used. Off: the blueprint's default style. The prospect log names the style and hero.
- **Showcase**: a new showcase site gets its category's default look; "Apply default looks" sets it on the existing ones (a version first).

### Category looks

A look = palette + font pair + the design style it suits. `themes/palettes.json` entries with an `id` and a `category` (`background` light/tint, `fonts`, `style`) are category palettes, three per business type, the first the default; the 12 general palettes stay the Design tab's quick swatches. `includes/CategoryLook.php`:
- `forBlueprint()`: the blueprint's own `palettes` list (built-in JSON files), else those of its business type. Import/export and "Save as blueprint" carry it.
- `defaultFor()`: keywords in the business name or category pick an alternate — barber / gents / men's salon / hair cut → Unisex Premium; ayurveda / homeopathy / physiotherapy → Ayurveda Green.
- `apply()`: the palette's style (layouts, header, footer — not its fonts), then its colours, background and font pair; a version first. The look's fonts are final; a style's recommended fonts apply only to sites without a look.
- Contrast: in style CSS, muted text is a darker mix of the text colour and tinted panels get darker accent labels and outline buttons, so every look stays at 4.5:1 (sites without a style are unchanged).
- Suggested section order: built into the built-in blueprints; your own Salon blueprint gets it once with "Use suggested layout" (`includes/BlueprintLayout.php`).

### Local services

Business type `services` (plumber, electrician, AC / mobile / appliance repair), schema.org `HomeAndConstructionBusiness`, a category rule before Shop (so "Mobile Repair" is a service, "Mobile Store" a shop), the blueprint `blueprints/sites/services.json` (hero with Call + WhatsApp › services "from ₹…" › why us › areas › work photos › reviews › FAQ › timings › map › contact), stock photos in `stock/services/` (hands and tools only, see CREDITS), looks Workshop / Trade Blue / Eco Green.

### Adding a section type

Create a folder in `sections/`. No admin code changes are needed:

```
sections/gallery/
  schema.json   label, description, variants, fields
  v1.twig       one template per variant
  v2.twig
  style.css     scoped to .s-gallery / .s-gallery--v1 …, colours only via var(--…)
  preview.png   thumbnail for the "Add section" dialog (optional)
```

```json
{
  "label": "Gallery",
  "description": "Photo grid",
  "variants": { "v1": "Grid", "v2": "Carousel" },
  "fields": [
    { "name": "heading", "type": "text", "label": "Heading", "required": true, "default": "Gallery" },
    { "name": "photos", "type": "repeater", "label": "Photos", "max_items": 24, "fields": [
        { "name": "image", "type": "image", "label": "Image", "required": true },
        { "name": "caption", "type": "text", "label": "Caption" }
    ] }
  ]
}
```

**Field types:**

| Type | Stored as | Notes |
|---|---|---|
| `text` | string | Plain text. |
| `textarea` | string | Plain text with line breaks. |
| `richtext` | sanitized HTML | Allowed tags: `p`, `br`, `strong`, `em`, `u`, `a[href\|target]`, `ul`, `ol`, `li`, `h3`, `h4`, `span`. Every link gets `rel="noopener"`. |
| `number` | number | Optional `min` / `max`. |
| `select` | string | Choices in `options`. |
| `toggle` | boolean | |
| `image` | URL or local path | https URL, or a path under `uploads/`, `stock/` or `assets/`. |
| `cta` | `{label, type, value}` | `type` is `whatsapp`, `call`, `link` or `scroll`. An empty number uses Business info. An empty label hides the button. |
| `repeater` | list of items | Has its own `fields`, one level deep. Optional `min_items` / `max_items`. |
| `items` | `{source, category, limit, sort}` | A list from the Content tab. Needs `"item_type"`. Templates get `{items, categories}` (see Phase 4B). |

**Common field options:**
- `required`, `default`, `help`, `placeholder`, `max`.
- `"variants": ["v2"]` marks a field as used by only some variants. This is only a hint in the admin form; the value is saved for every variant.

**Rules for a section package:**
- All variants share one schema, so switching variant never loses content.
- **Inside templates:**
  - `c` = the section content: placeholders already filled, image URLs resolved, CTAs turned into `{label, href, enabled, external}`.
  - `info` = Business info.
  - `s` = the section row.
- **Template helpers:** `icon('name')` (Bootstrap Icons) and `cta_attrs(cta)`. Shared partials are in `sections/_shared/`.
- **Anchors:** the first section of a type gets `id="{type}"` (so `#contact` works), later ones get `{type}-2` and so on.
- **Broken packages:** a package with an invalid schema is skipped and reported in the editor.
- **Removed packages:** a section whose package was removed shows as "Not installed" and is left out of the page.

## Conventions

- **Database changes:** only through a new migration file `database/migrations/NNN_name.sql`.
- **Every page:** starts with `require __DIR__ . '/../includes/bootstrap.php';` and `require_login();`.
- **Queries:** use `DB::one/all/value/run/insert/update/delete`. Always prepared statements.
- **Output:** escape everything with `e()` in PHP. Twig autoescape handles templates.
- **User content is never compiled as a Twig template.** Placeholders are a plain whitelist replace.
- **Forms:** every POST form includes `<?= csrf_field() ?>`, and every POST handler calls `csrf_verify()` first. JSON endpoints read the same `_csrf` field.
- **Destructive actions:** POST only, with a confirm dialog.
- **Delete vs archive:**
  - A client with sites or financial records can't be deleted. Archive it instead.
  - A site with payments, invoices, quotations or renewals can't be deleted. Archive it instead.
  - Deleting a site cascades its pages, sections, items, media rows, forms, leads, etc.
- **Pages:**
  - The page with slug `home` is the home page (exported as `index.html`). It can be renamed, but its slug is fixed and it can't be deleted.
  - New sites get default pages for their website type (`blueprints/default-pages.json`).
- **Archived records:** hidden by default. Use the "Show" filter to see them, and unarchive to restore.
- **Dashboard counts:** exclude archived records. Archived totals are shown separately.

## Security

- **Passwords:** `password_hash` / `password_verify` with rehash on login.
- **Sessions:** strict mode, HttpOnly + SameSite=Lax cookie, ID regenerated on login, idle timeout of 2 hours — 8 hours where `APP_ENV` is `local` (`session_idle_seconds()`). Session files are kept in `cache/sessions/` (not served, not in git) with a matching lifetime, so PHP’s 24-minute default clean-up of a shared folder cannot end a login early.
- **Login rate limit:** 5 failed attempts per IP or email within 15 minutes locks login for 15 minutes.
- **CSRF:** token on every form, including logout and the editor's JSON calls.
- **Theme tokens:** every value is validated, so `theme_json` can't inject CSS.
- **Links and images:** URLs are checked, and `javascript:` / `data:` are rejected.
- **Blocked from the browser via `.htaccess`:** `config.php`, `composer.*`, `vendor/`, `cache/`, `includes/`, `engine/`, `database/`, `exports/`, `sections/`, `layouts/`, `themes/`, `blueprints/`, `tools/`, `admin/partials/`.

## License

[MIT](LICENSE). Third-party files keep their own licenses: fonts in `assets/fonts/` and `assets/og-fonts/`,
libraries in `assets/vendor/` (see the `LICENSE` file in each folder), and the Pexels photos in `stock/`
(see [`stock/CREDITS.md`](stock/CREDITS.md)).
