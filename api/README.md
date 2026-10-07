# Website Factory — API app

The small public side of Website Factory. It runs on the hosting; the admin panel stays on your
computer. Today it holds the **client onboarding form**; tracking and contact forms come later.

It shares nothing with the admin panel — no code, no config, no database — except one secret
that signs the links.

```
api/
  onboarding/          the form a client opens:  …/onboarding/?t=<signed link>
    index.php          the page            action.php   save / upload / remove / send (JSON)
    assets/            its CSS and JS      templates/   Excel sheets offered for the price list
  sync.php             the admin's Sync: fetch, then delete after a hash check
  lib/                 code (never served)
  uploads/             what clients upload (never served, PHP off)
  config.php           yours — copy config.sample.php
  schema.sql           run once in this app's own database
```

## Set up (hosting)

1. Make a database for this app only (not the admin's) and a user for it.
2. Run `schema.sql` in that database (phpMyAdmin → Import), then `schema-002-tracking.sql` (demo views, Phase 6A-3).
3. Upload the `api/` folder. The address it gets is `ONBOARDING_URL` in the admin's `config.php`
   (no trailing slash), e.g. `https://api.example.com`.
4. Copy `config.sample.php` to `config.php` and fill in the database and `secret`.
   `secret` = a long random text, the **same** as `ONBOARDING_SECRET` in the admin's `config.php`.
5. PHP: 8.1+, extensions `pdo_mysql`, `fileinfo`, `gd`, `zip`, `mbstring`. `upload_max_filesize`
   and `post_max_size` at least `12M` (one file per request, 10 MB each).
6. HTTPS only. Check in a browser that these give "Forbidden":
   `…/config.php` · `…/schema.sql` · `…/lib/token.php` · `…/uploads/`

## Set up (local test)

Same steps on XAMPP: database `website_factory_api`, `config.php` with `'env' => 'local'`, and in
the admin's `config.php`: `ONBOARDING_URL` = `http://localhost/website-factory/api`.

## How a link works

The admin makes `…/onboarding/?t=<payload>.<signature>`. The payload says which link it is, when
it expires, the business type and which parts of the form to ask; the signature is an HMAC of it
with the secret, so a link cannot be made or changed without the secret. Nothing is stored here
until the client opens the link.

- wrong or changed link → 404, expired → 410, both counted per IP (15 wrong tries in 10 minutes → blocked)
- every step is saved as a draft; after **Send** the form is locked (opening the link shows "thank you")
- files: the real content decides the type — JPG / PNG / WebP (logo, photos), plus PDF / CSV / XLSX
  for the price list; max 10 MB each, 20 photos, 3 price-list files; random file names
- limits per IP and per link on opening, saving and uploading
- texts: `lib/lang.php` — one file, English and Hindi; add a language there

## Sync (`sync.php`)

The admin panel's side door, POST only, every request signed with the secret (wrong signature → 403, 10 of them in 10 minutes → blocked).
It lists which links were sent, hands out the answers and the files, and deletes them (`purge`) **only** when the request proves the admin holds
every file: the SHA-256 of each file and of the answers must match. After that the link stays locked. `discard` deletes without proof — used
when the admin cancels a link.

## Demo views (`t.php`, Phase 6A-3)

An exported demo site posts here when a visitor came through a prospect's own link (`?r=<code>-<tag>`): `r` the code and tag, `e` = `view` | `click`,
`k` = `whatsapp` | `call` | `directions` | `menu` for a click, `p` the page. The tag is an HMAC of the code with the secret; anything else is ignored.
The answer is always `204` (also for refused requests), with `Access-Control-Allow-Origin: *` because the demo sites live on another domain.
Stored in `demo_events`: code, kind, target, page, time — **no IP address, no cookie, no user agent**. The rate limit (150 events per 10 minutes per
address, 400 per hour per code) keeps only a hash of the address salted with the secret and the date.
The admin pulls the rows with `sync.php` (`events`) and deletes what it stored (`events_purge`, up to the last id it received).

After an update of the admin panel that touches this app, upload `t.php`, `sync.php`, `lib/` and `.htaccess` again and run any new `schema-NNN-*.sql`.

## After the Excel columns change

On the admin computer: `php tools/build-onboarding-templates.php`, then upload `onboarding/templates/` again.
