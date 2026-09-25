# Website Factory

Internal admin panel to configure, preview and export static websites for local businesses.
Single-user tool, runs locally on XAMPP.

- PHP 8.2 (plain PHP, PDO), MySQL 8 / MariaDB
- Admin UI: Bootstrap 5.3.3 + Bootstrap Icons 1.11.3 (local copies in `assets/vendor/`)

## Setup

1. Copy `config.sample.php` to `config.php` and set DB credentials and `BASE_URL`.
2. In phpMyAdmin, run `database/migrations/001_initial.sql`. It creates the `website_factory` database and all tables.
3. Open `http://localhost/website-factory/admin/setup.php` and create the first admin.
   After that, setup switches itself off (returns 404).
4. Log in at `http://localhost/website-factory/admin/`.

Optional: enable `extension=intl` in `php.ini` so slugs can transliterate non-Latin names
(e.g. Hindi). Without it, accented Latin still works and other scripts fall back to `site`.

## Folder structure

| Folder | Purpose |
|---|---|
| `admin/` | Admin pages. Each module is one page file (`clients.php`, `sites.php`, ...) with an `action` param. |
| `admin/partials/` | Layout: header/sidebar, footer, flash, guest layout (not web-accessible) |
| `includes/` | Core: `bootstrap.php`, `db.php`, `helpers.php`, `csrf.php`, `auth.php`, `validator.php`, `options.php`, `ui.php`, repositories (not web-accessible) |
| `engine/` | Upcoming: SchemaForm, ThemeCompiler, Renderer, Exporter (not web-accessible) |
| `blueprints/`, `themes/`, `sections/`, `layouts/` | Upcoming: site templates |
| `assets/` | Admin CSS/JS, vendor libraries, fonts |
| `stock/` | Stock images |
| `uploads/` | User uploads (script execution disabled) |
| `exports/` | Generated site exports (not web-accessible) |
| `api/` | Upcoming: public endpoints (lead forms, click tracking) |
| `database/migrations/` | Numbered SQL migrations, run manually in phpMyAdmin |

## Conventions

- **Database changes:** only through a new migration file `database/migrations/NNN_name.sql`.
- **Every page:** starts with `require __DIR__ . '/../includes/bootstrap.php';` and `require_login();`.
- **Queries:** use `DB::one/all/value/run/insert/update/delete`. Always prepared statements.
- **Output:** escape everything with `e()`.
- **Forms:** every POST form includes `<?= csrf_field() ?>`, and every POST handler calls `csrf_verify()` first.
- **Destructive actions:** POST only, with `data-confirm` for the confirm dialog.
- **Delete vs archive:**
  - A client with sites or financial records can't be deleted. Archive it instead.
  - A site with payments, invoices, quotations or renewals can't be deleted. Archive it instead.
  - Deleting a site cascades its pages, sections, items, media rows, forms, leads, etc.
- **Archived records:** hidden by default. Use the "Show" filter to see them, and unarchive to restore.
- **Dashboard counts:** exclude archived records. Archived totals are shown separately.

## Security

- **Passwords:** `password_hash` / `password_verify` with rehash on login.
- **Sessions:** strict mode, HttpOnly + SameSite=Lax cookie, ID regenerated on login, 2-hour idle timeout.
- **Login rate limit:** 5 failed attempts per IP or email within 15 minutes locks login for 15 minutes.
- **CSRF:** token on every form, including logout.
- **Blocked from the browser via `.htaccess`:** `config.php`, `includes/`, `database/`, `engine/`, `exports/`, `admin/partials/`.
