# Installation & deployment guide

Awan Solutions – Unified WhatsApp Inbox · PHP 8.2+ · MySQL/MariaDB · Apache (cPanel) · no Redis, no Node, no queue daemon.

Worked example used throughout: **`https://inbox.maliksolution.com`** (replace with your own domain).
Webhook URL for Meta: **`https://inbox.maliksolution.com/webhooks/whatsapp.php`**

---

## 1. Requirements

| | |
|---|---|
| PHP | 8.2 or newer (cPanel → **MultiPHP Manager**) with `pdo_mysql`, `curl`, `openssl`, `mbstring`, `fileinfo`, `json` (+ `gd` for the logo upload) |
| Database | MySQL 5.7+/8 or MariaDB 10.4+ (InnoDB, utf8mb4) |
| Web server | Apache with `mod_rewrite` (cPanel default) |
| HTTPS | A valid certificate (cPanel **AutoSSL / Let's Encrypt** is enough). **Meta only delivers webhooks to HTTPS.** |
| Meta | A Meta developer app with the WhatsApp product, the **App Secret**, and per number: Phone Number ID, WhatsApp Business Account (WABA) ID and a permanent **system-user access token** |

Run `php bin/preflight.php` at any time to check all of the above (§9).

## 2. Recommended layout (app outside the web root)

```
/home/USER/
├── awan-inbox/                  PRIVATE – never served by the web server
│   ├── app/ config/ database/ resources/ routes/ cron/ bin/ docs/
│   ├── storage/                 logs, uploaded media, logo, setup key
│   ├── composer.json
│   └── .env                     secrets (chmod 600)
└── inbox.maliksolution.com/     DOCUMENT ROOT of the domain – PUBLIC files only
    ├── index.php  .htaccess  _app_root.php
    ├── assets/
    └── webhooks/whatsapp.php
```

The public `index.php` finds the app by itself: it looks for the sibling folder **`awan-inbox`**. If you chose another
folder name, add this line to the public `.htaccess`: `SetEnv APP_ROOT /home/USER/your-folder`.

Only the files in the document root are reachable from the internet; code, `.env`, logs, uploaded media and the setup key are not.

### Build the packages (on your development PC)

```
php bin/build_release.php --domain=inbox.maliksolution.com
```

creates in `release/`:

| File | Upload to |
|---|---|
| `awan-inbox.zip` | extract in `/home/USER/` → creates `awan-inbox/` |
| `inbox.maliksolution.com.zip` | extract in `/home/USER/` → creates `inbox.maliksolution.com/` (the document root) |
| `awan-inbox-single.zip` | only for the fallback in §3 |

They never contain `.env`, logs, uploaded media or setup keys. (No build step? Upload the project folders by hand: everything except
`public/` goes into `awan-inbox/`, the *contents* of `public/` go into the document root.)

## 3. If your host cannot place files outside the web root (fallback)

Some shared hosts only give you one folder. Then extract **`awan-inbox-single.zip`** (the whole project) into the document root.
The root `.htaccess` then does the protecting — it refuses with HTTP 403 every private folder (`app config database resources routes
storage cron bin docs vendor`), every dotfile and every `.env/.sql/.md/.json/.lock/.log/.key/.zip` file, and serves the site from `public/`.
Each private folder also carries its own `Require all denied` `.htaccess`.

**Verify it** — this is not optional in the fallback layout:

```
php bin/preflight.php --url=https://inbox.maliksolution.com
```

Every line under *Live checks* must say `private: … HTTP 403/404`. Any `EXPOSED` line means the restrictions do not work on your host
(e.g. `AllowOverride None`): ask the host to enable `.htaccess` overrides, or use the recommended layout. Also add
`FORCE_HTTPS=true` and keep `.env` at permission 600.

## 4. Create the domain and the database (cPanel)

1. **Domains** → create `inbox.maliksolution.com` with **document root** `inbox.maliksolution.com` (relative to the home folder).
2. **SSL/TLS Status** → run **AutoSSL** for the domain and wait until it shows a valid certificate.
3. **MySQL® Database Wizard** → create database (e.g. `cpuser_inbox`), a user (e.g. `cpuser_inbox`) with a strong password, and grant **ALL PRIVILEGES**.
   cPanel prefixes names with your account name; use the full prefixed names below.
4. **MultiPHP Manager** → set PHP **8.2 or newer** for the domain; **Select PHP Version → Extensions** → tick the extensions in §1.
5. **MultiPHP INI Editor** → `upload_max_filesize` and `post_max_size` ≥ the largest upload you allow (System Settings; WhatsApp documents up to 100 MB).

## 5. Upload and configure

1. **File Manager** → upload the zips to `/home/USER/` and **Extract** (§2).
2. Create `/home/USER/awan-inbox/.env` from `.env.production.example`:

   ```
   APP_URL=https://inbox.maliksolution.com
   APP_DEBUG=false
   FORCE_HTTPS=true
   APP_KEY=…                      # next step
   DB_HOST=localhost
   DB_NAME=cpuser_inbox
   DB_USER=cpuser_inbox
   DB_PASS=…
   META_APP_ID=…
   META_APP_SECRET=…              # Meta app → Settings → Basic → App secret
   META_GRAPH_API_VERSION=v21.0
   WEBHOOK_VERIFY_TOKEN=…         # any long random string you invent
   ```
3. **APP_KEY** — a cryptographically secure key that encrypts the stored WhatsApp tokens. With a terminal:
   `php database/generate_key.php` and paste the output. Without one, generate 48+ random characters with a password manager.
   **Keep a safe copy.** If it changes, stored channel tokens become unreadable and must be re-entered.
4. Permissions: `.env` → `600`; `storage/` and its sub-folders → `755` (or `775`) and owned by your account.
5. Secrets can alternatively be real server environment variables (they override `.env`). Never commit `.env` (it is in `.gitignore`).

## 6. Create the tables (choose one)

**A. Migration runner (recommended)** — cPanel **Terminal** (or SSH):

```
cd ~/awan-inbox
php database/migrate.php
```

It applies `database/migrations/*` in order and records them; re-running is safe. (On cPanel it cannot create the database — you did that in §4.)
Use the same command after every update to apply new migrations.

**B. Import the complete schema** — no terminal needed: cPanel → **phpMyAdmin** → select the (empty) database → **Import** →
`awan-inbox/database/schema.sql`. It contains every table, index, foreign key, the default roles/permissions and the migration records,
so `migrate.php` later applies only newer migrations. (Regenerate it after adding a migration: `php bin/dump_schema.php`.)

## 7. Create the Super Admin (first run)

No account or password ships with the app. The one-time setup page is protected by a setup key:

* After option A the key is in `awan-inbox/storage/setup.key` (File Manager → view the file).
* After option B (or when you have no terminal) add `SETUP_KEY=` followed by 16+ random characters to `.env` and use that as the key.

Then open **`https://inbox.maliksolution.com/setup`**, enter the key, your name, email and a strong password (12+ characters, not guessable).
`/setup` returns 404 once a Super Admin exists and the key file is deleted. **Remove `SETUP_KEY` from `.env` afterwards.**

## 8. Cron jobs (cPanel → Cron Jobs)

The webhook endpoint answers Meta immediately and stores the event; the queue worker processes pending/retrying events, runs the
time-based automation and records its heartbeat (shown on System Settings → Health check). It uses the database as the queue — no Redis.

| Schedule | Command |
|---|---|
| **Every minute** `* * * * *` | `/usr/local/bin/php /home/USER/awan-inbox/cron/process_webhooks.php >/dev/null 2>&1` |
| **Hourly** `0 * * * *` | `/usr/local/bin/php /home/USER/awan-inbox/cron/maintenance.php >/dev/null 2>&1` |

* The PHP path differs per host. Typical: `/usr/local/bin/php`, or `/opt/cpanel/ea-php82/root/usr/bin/php` — check cPanel → MultiPHP Manager, or run `which php` in Terminal. It must be PHP 8.2+.
* Overlapping runs are prevented by a lock file; running the worker twice is harmless.
* `php cron/process_webhooks.php --retry` re-queues events that failed permanently (after fixing e.g. a token). `--limit=500` raises the batch size.
* `maintenance.php` closes idle chats (System Settings), purges old logs and marks messages that never reached WhatsApp as failed.

## 9. Check the installation

```
cd ~/awan-inbox
php bin/preflight.php --url=https://inbox.maliksolution.com
```

It verifies PHP version/extensions, `.env` values (`APP_KEY` strength, `APP_URL` https, secrets present), database and migrations, the Super Admin,
storage permissions, the cron heartbeat and — through real HTTP requests — that `/.env`, `/storage/…`, `/app/…`, `/config/…`, `/database/schema.sql`
and similar are **not** reachable, that http redirects to https, and that the webhook rejects a wrong verify token.
`[FAIL]` must be fixed; `[WARN]` are advice. It never prints secrets.

## 10. Connect WhatsApp

### 10.1 Add each number in the app
Sign in → **Channels → Connect number**: label, **Phone Number ID**, **WABA ID**, and the system-user access token. The token is verified against Meta,
stored AES-256-GCM encrypted and never sent to the browser. Press the 📡 button on a number to subscribe the app to that WABA.

### 10.2 Configure the webhook in Meta
Meta for Developers → your app → **WhatsApp → Configuration → Webhook → Edit**:

| Field | Value |
|---|---|
| Callback URL | `https://inbox.maliksolution.com/webhooks/whatsapp.php` |
| Verify token | exactly the `WEBHOOK_VERIFY_TOKEN` from `.env` |

Click **Verify and save** (the app answers Meta's `hub.challenge` only when the token matches), then **Manage** → subscribe to the **`messages`** field.
Check: Channels shows the number as *Subscribed* and **API Logs / Webhooks** lists the deliveries. The webhook is rejected (HTTP 401) unless the
`X-Hub-Signature-256` signature matches `META_APP_SECRET` — a wrong or missing secret is the most common reason nothing arrives.

### 10.3 First message
Send a WhatsApp message to the number: it appears in the **Live Inbox** within the refresh interval. Reply from the inbox (free-form replies work for 24 h after the
customer's last message; use **Templates** afterwards — sync them per number first).

## 11. Updating

1. Back up the database (phpMyAdmin → Export) and `.env`.
2. Upload the new `awan-inbox.zip` over `awan-inbox/` **without deleting `.env` or `storage/`**, and the public zip over the document root.
3. `php database/migrate.php` · `php bin/preflight.php`.

### cPanel Git deployment

The current cPanel layout places the Git checkout and live single-folder application together at `/home/maliksol/inbox.maliksolution.com`. The root `.cpanel.yml` intentionally fails closed after checking that the checkout, `.env`, storage directory, protection files, and reviewed n8n file allowlist exist. It performs no copies and runs no migrations.

This is not an automated deployment: cPanel updates the Git checkout **before** it runs `.cpanel.yml`. Therefore the task cannot prevent that earlier checkout from overwriting or deleting tracked files, including `.htaccess` files or tracked files in `storage/`; failing afterward cannot roll those changes back. `.env` is ignored by Git, but that does not make the rest of the live tree safe. Keep automated cPanel deployment disabled unless this limitation is accepted or the deployment topology changes. Apply migration 012 separately, after a database backup and review; never add it as a cPanel deployment task.

## 12. Troubleshooting

| Symptom | Check |
|---|---|
| 500 error / blank page | `awan-inbox/storage/logs/app-YYYY-MM-DD.log`; PHP 8.2? extensions? `.env` readable? (`APP_DEBUG` stays `false` in production) |
| “Application folder not found” | the folder beside the web root must be named `awan-inbox`, or set `SetEnv APP_ROOT /home/USER/<folder>` in the public `.htaccess` |
| Meta says “callback URL or verify token couldn't be validated” | URL must be `https://…/webhooks/whatsapp.php` (no `/public`), `WEBHOOK_VERIFY_TOKEN` identical on both sides, valid certificate |
| Messages never arrive | System Settings → Health check; `META_APP_SECRET` set? field `messages` subscribed? API Logs show 401 = signature mismatch |
| Messages arrive late | the every-minute cron is missing (Health check shows “queue worker” age) |
| Redirect loop on https | behind a proxy/CDN other than Cloudflare: add its IPs to `TRUSTED_PROXIES`; Cloudflare works out of the box |
| “Cannot decrypt access token” | `APP_KEY` differs from the one used when the channel was saved — restore it or re-enter the token |
| Uploads fail | PHP `upload_max_filesize`/`post_max_size` (preflight and System Settings warn about it) |
| `403` on every page in the fallback layout | `.htaccess` overrides disabled — ask the host to allow them, or use the recommended layout |

## 13. Security checklist before go-live

- [ ] HTTPS certificate valid; `FORCE_HTTPS=true`; `APP_DEBUG=false`
- [ ] App folder outside the web root (or §3 verified with `--url`)
- [ ] `.env` mode 600, not in any backup that leaves the server unencrypted; `SETUP_KEY` removed
- [ ] `APP_KEY` random and backed up; `META_APP_SECRET` set
- [ ] Super Admin has a strong password; agents created with only the roles/numbers they need
- [ ] Cron jobs running (Health check green), database backups scheduled
- [ ] `php bin/preflight.php --url=…` shows no `[FAIL]` and no `EXPOSED`
