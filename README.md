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
| `assets/` | Admin CSS/JS, vendor libraries, fonts. |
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
- **Sessions:** strict mode, HttpOnly + SameSite=Lax cookie, ID regenerated on login, 2-hour idle timeout.
- **Login rate limit:** 5 failed attempts per IP or email within 15 minutes locks login for 15 minutes.
- **CSRF:** token on every form, including logout and the editor's JSON calls.
- **Theme tokens:** every value is validated, so `theme_json` can't inject CSS.
- **Links and images:** URLs are checked, and `javascript:` / `data:` are rejected.
- **Blocked from the browser via `.htaccess`:** `config.php`, `composer.*`, `vendor/`, `cache/`, `includes/`, `engine/`, `database/`, `exports/`, `sections/`, `layouts/`, `themes/`, `blueprints/`, `admin/partials/`.
