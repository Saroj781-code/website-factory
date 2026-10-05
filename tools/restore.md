# Backup and restore

> **Password config.php ke bahar bhi safe jagah rakho, warna backup nahi khulega.**
> The backups are AES-256 encrypted with `BACKUP_PASSWORD` from `config.php`. `config.php` is
> **not** inside the backup. If the computer is lost and the password was only there, every
> backup is useless. Write it down somewhere else (password manager, paper in a safe place).

## What a backup is

`tools/backup.php` makes one ZIP per run: `wf-YYYYMMDD-HHMM.zip`

| In the ZIP | What |
|---|---|
| `database.sql` | the whole `website_factory` database (mysqldump) |
| `uploads/` | every uploaded file (photos, logos, favicons, share images) |
| `manifest.json` | date, row count of every table, number of files, git commit of the code |

**Not in a backup:** `config.php` (passwords), `exports/` (can be exported again), `cache/`,
`vendor/` (`composer install`), and the code itself (it is in git / GitHub).

Settings in `config.php` (all optional):

```php
define('BACKUP_DIR', 'G:/My Drive/website-factory-backups'); // default: backups/ in the project
define('BACKUP_KEEP', 14);                                    // newest 14 are kept
define('BACKUP_PASSWORD', 'a-long-password');                 // empty = not encrypted
```

The dashboard shows the last backup and warns when: the last run failed, the newest backup is
older than 2 days, there is no password, or the destination is inside the project folder
("Backup sirf isi computer pe hai").

## Run it

By hand:

```bat
C:\xampp\php\php.exe C:\xampp\htdocs\website-factory\tools\backup.php
```

or the **Backup now** button on the dashboard. Exit code 0 = made, 1 = failed.

### Every night (Windows Task Scheduler)

`tools\backup.bat` runs the backup and appends one line per run to `cache\backup.log`.

1. Start → **Task Scheduler** → **Create Task…** (not "Basic Task").
2. **General:** Name `Website Factory backup`. Choose **Run only when user is logged on**
   (the Google Drive folder only exists while you are logged in).
3. **Triggers → New:** Daily, e.g. 11:30 PM (a time the computer is usually on). Tick *Enabled*.
4. **Actions → New:** Start a program
   - Program/script: `C:\xampp\htdocs\website-factory\tools\backup.bat`
   - Start in: `C:\xampp\htdocs\website-factory`
5. **Conditions:** untick *Start the task only if the computer is on AC power* (laptop).
6. **Settings:** tick *Run task as soon as possible after a scheduled start is missed*.
7. OK. Right-click the task → **Run** once, then look at `cache\backup.log` and the dashboard.

The same from a command prompt:

```bat
schtasks /Create /TN "Website Factory backup" /SC DAILY /ST 23:30 /TR "C:\xampp\htdocs\website-factory\tools\backup.bat"
```

MySQL must be running in XAMPP at that time (Apache does not have to be).

## Restore

You need: the ZIP, its password, and 7-Zip or WinRAR (Windows Explorer cannot open AES ZIPs).

### 1. Open the ZIP

Right-click → 7-Zip → *Extract to "wf-…\\"* → type the password. You get `database.sql`,
`uploads\` and `manifest.json`.

### 2. Code and config (new computer only)

```bat
cd C:\xampp\htdocs
git clone https://github.com/Saroj781-code/website-factory.git
cd website-factory
composer install
copy config.sample.php config.php
```

Fill in `config.php` (database user / password, `BASE_URL`, backup settings). `manifest.json`
names the git commit the backup was made with (`git checkout <commit>` if the newest code does
not fit the old database).

### 3. Database

Start MySQL in XAMPP, then in a command prompt:

```bat
cd C:\xampp\mysql\bin
mysql -u root -p -e "CREATE DATABASE website_factory CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p --default-character-set=utf8mb4 website_factory < "C:\path\to\wf-…\database.sql"
```

To put an old backup over an existing database, drop it first (this deletes what is there now —
make a fresh backup before):

```bat
mysql -u root -p -e "DROP DATABASE website_factory"
```

phpMyAdmin works too: create the database, open it, **Import**, choose `database.sql`.
No migrations are needed after a restore: the dump already has every table as it was.

### 4. Uploads

Copy the extracted `uploads\` folder over `C:\xampp\htdocs\website-factory\uploads\`
(replace existing files). Keep the `.htaccess` that is already in that folder.

### 5. Check

- Log in → dashboard → open a site → **Preview**: photos and logo show.
- Compare with `manifest.json`: the number of sites / items, and
  `SELECT COUNT(*) FROM items;` against `"items"` in the manifest.
- Media → *Make large sizes* is not needed: every image size is in the backup.
- Exports are not in the backup: Publish → **Export now** makes them again.

## Test restore (proof)

Done on 5 October 2026 with an encrypted backup (`wf-20261005-2346.zip`, 81.9 MB), restored
into a separate database `website_factory_restore_test` — the live database was only read:

| Check | Live | Restored |
|---|---|---|
| Opens without / with a wrong password | — | no |
| Tables | 24 | 24 |
| Rows (all tables) | 588 | 588 |
| Row count per table | — | no differences |
| `CHECKSUM TABLE` of sites, items, media, sections | — | same |
| Uploaded files (md5 of each) | 541 | 541, none missing or different |

The test database was dropped afterwards. Repeat it now and then: a backup that was never
restored is only a hope.
