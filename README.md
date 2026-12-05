# Awan Solutions – Unified WhatsApp Inbox

Internal multi-number support inbox on the Meta WhatsApp Cloud API.
Core PHP 8.2 (MVC, PDO, cURL), MySQL 8 (InnoDB, utf8mb4), Bootstrap 5, Font Awesome 6, vanilla JS + AJAX polling.

## Setup

> **Deploying to a server (cPanel)?** Follow **[docs/INSTALL.md](docs/INSTALL.md)**: recommended layout with the app outside the web root, database, cron jobs, webhook setup, `php bin/preflight.php`, release packages (`php bin/build_release.php`). The steps below are the short local-development version.
0. `composer install` (PSR-4 autoload for `App\`; there are no third-party packages). Optional: `app/bootstrap.php`
   falls back to an equivalent built-in autoloader when `vendor/` is absent.
1. `copy .env.example .env`, then set `APP_KEY` (long random string), `DB_*`, `WHATSAPP_VERIFY_TOKEN`, and
   `WHATSAPP_APP_SECRET` (Meta App Dashboard → Settings → Basic). **Do not change `APP_KEY` later**: it encrypts the stored access tokens.
2. `php database/migrate.php` creates the database and runs migrations. **No default account or password exists.**
   With no Super Admin yet, it writes a one-time key to `storage/setup.key`.
3. Open `http://localhost/AwanSolutions/public/setup`, enter that key and create the Super Admin. The key file is
   deleted afterwards and `/setup` returns 404 from then on. (Upgrading from an older install: the first existing admin is
   promoted to Super Admin and must choose a new password at next sign-in.)
4. **Numbers** → *Connect number*: label, Phone Number ID, WABA ID, and a permanent system-user token.
   The token is verified against Meta before saving, stored AES-256-GCM encrypted, and never sent to the browser.
5. In Meta → WhatsApp → Configuration set the callback URL to `https://<public-host>/webhooks/whatsapp.php`
   (must be public HTTPS; use a tunnel such as ngrok locally), verify token = `WHATSAPP_VERIFY_TOKEN`,
   subscribe to the `messages` field. The 📡 button on a number subscribes the app to that WABA.
6. Schedule two cron jobs: `php cron/process_webhooks.php` every minute (safety net for pending/due events; `--retry` re-queues failed ones) and
   `php cron/maintenance.php` hourly (auto-closes idle chats, purges old logs). System Settings → Health check shows whether they run.
7. **Agents & Teams** → add users and tick the numbers each Manager/Agent may access. Super Admins and Admins see all numbers.
8. **Templates** → Sync per number, to message customers after the 24-hour window.

## Modules (sidebar)
Dashboard · Live Inbox · WhatsApp Channels · Contacts · Agents & Teams · Message Templates · Reports & Analytics ·
Automation Settings · API Logs · Audit Logs · System Settings · Logout.
Menu items appear according to the signed-in role (see *Roles & access*); the server re-checks every route.
- **Top bar:** global search (chats + messages), active-channel selector (scopes inbox, dashboard, reports), notifications bell,
  online status (Online / Away / Offline, heartbeat every 30s), profile menu.
- **Automation:** welcome message, away message (business hours), keyword rules, auto-assign to the least-busy online agent.
  Replies are real WhatsApp messages tagged "Automatic reply".
- **Logs:** API Logs record every Graph API call and webhook delivery (status, duration, error; never tokens or message text).
  Audit Logs record sign-ins and every configuration change.
- Brand colours: navy `#001C3E`, gold `#E7A410` (CSS variables at the top of `public/assets/css/app.css`).

## How it works
- One webhook for all numbers; each payload is routed by `metadata.phone_number_id` → `channels` row.
- Webhook (`public/webhooks/whatsapp.php`): GET = Meta verification (constant-time token check, 403 otherwise). POST = verify `X-Hub-Signature-256` (HMAC-SHA256 of the raw body with `WHATSAPP_APP_SECRET`; invalid → 401, nothing stored) → store the ORIGINAL payload in `webhook_events` → reply 200 → process after the response is flushed. If the database is down it answers 503 so Meta redelivers.
- Processing handles every entry / change / message / status in the payload: text, image, document, audio/voice, video, location, contacts, interactive replies, sent / delivered / read / failed statuses, and template approval updates (`message_template_status_update`). One failing message never blocks the others.
- Events are claimed atomically (webhook and cron can't double-process). Failures retry automatically with growing delays (5 attempts), then stay `failed`: retry them from API Logs → Webhook events or System Settings. Unknown `phone_number_id`s are stored as `ignored`. A delivery status that arrives before our own send has stored its message id is re-checked shortly instead of being lost.
- Duplicates: identical redeliveries are dropped by payload hash; the same message in a differently-formed payload is dropped by `messages.wa_message_id` (unique); one conversation per customer per channel (unique key). Status updates never downgrade (read stays read).
- `cron/maintenance.php` deletes processed events after the log-retention period (they contain customer data).
- Inbound media is downloaded to `storage/media` (outside the web root) and served only via `/media` after an access check.
- Free-text replies are blocked after 24h of customer silence; templates are the way back in.
- Replying to an unassigned chat assigns it to the sender. Internal notes are never sent to the customer.
- Inbox updates by AJAX polling (chat list 5s, open thread 3s, unread badge 5s; paused in hidden tabs).
- **WebSocket-ready:** the UI only talks to `App.realtime` (`public/assets/js/app.js`); swap the transport with
  `App.realtime.useTransport({subscribe})`. On the server, `RealtimePublisher::useDriver()` receives
  `conversation.{id}`, `inbox` and `message.status` events from the webhook and send paths. No inbox code changes needed.

## Layout
- `app/Controllers`, `app/Models`, `app/Services`, `app/Middleware`: MVC code
- `routes/web.php`: `[method, path, [Controller, action], middleware[]]`
- `public/`: web root (front controller, `assets/css|js`, `webhooks/whatsapp.php`)
- `resources/views`: PHP templates (`layout/header|footer` shared)
- `database/migrations` + `database/migrate.php`; `storage/` media, logs

## Roles & access

| Role | Can do |
|---|---|
| Super Admin | Everything: all numbers, users & permissions, API credentials, logs, reports, system settings |
| Admin | Manage channels (name/colour/status, not credentials), agents, conversations, templates, automation |
| Manager | View conversations on granted numbers, assign to agents, monitor agent performance, reports |
| Agent | See chats assigned to them (optionally unassigned ones: Automation → Routing), reply, attachments, internal notes, resolve |

- Super Admins can adjust Admin/Manager/Agent permissions under **Agents & Teams → Roles & permissions** (credentials, permissions and system settings stay Super-Admin-only). *Reset* restores defaults.
- Admins create/edit/deactivate Agents only; Super Admins manage every role. Nobody can disable or delete themselves, and the last Super Admin is protected.

## Security

- Passwords use `password_hash()`; minimum 10 characters, letters + digits, not common, not containing the email name. Passwords set by an administrator must be changed at first sign-in.
- Sessions: ID regenerated on login, HttpOnly/strict cookies, 2 h idle / 12 h absolute timeout, bound to the browser user-agent. Account status and role are re-checked on every request, so deactivation is immediate.
- CSRF token on every POST; permission checks on every route, and conversation queries are scoped per user.
- Login throttling in the database: 5 failures per email or 20 per IP in 15 minutes blocks sign-in for the window (old records purged by `cron/maintenance.php`).
- Last login time/IP and online/away/offline presence are tracked per user.
- Lost the only Super Admin? Change that user's role in the `users` table and run `php database/migrate.php` to get a new setup key.

## WhatsApp channels

- Fields per channel: name, business name, description, Phone Number ID (unique), WABA ID, Meta Business ID (optional), access token (write-only, shown masked as `••••••••1234`), colour, active/inactive, default.
- Saving verifies the token and Phone Number ID with Meta and checks that the number really belongs to the given WABA. **Validate credentials** (in the form) does the same without saving; **Test** on each row re-checks the stored credentials and the webhook subscription and records the result.
- Several channels may share one WABA, and several WABAs can be connected. The webhook subscription belongs to the WABA, so each distinct WABA is subscribed once (**Subscribe** / **Subscribe all WABAs**). Subscribing never sends an `override_callback_uri`, so the app-level webhook URL is never replaced.
- One webhook URL serves every number; messages are mapped to a channel via `metadata.phone_number_id`, verified with the global `WHATSAPP_APP_SECRET`. Graph version: `WHATSAPP_GRAPH_VERSION`. Optional `WHATSAPP_APP_ID` makes the subscription check match your app specifically.
- The default channel is preselected for new chats; an inactive channel cannot send (history is kept) and cannot be the default. Channels with conversations can only be deactivated, not deleted.
- The `credentials.manage` permission (add/delete channels, set credentials) is now on by default for Admins, as Admins add channels; a Super Admin can revoke it under Roles & permissions.

## WhatsApp Cloud API service (`app/Services/WhatsAppService.php`)

One instance per channel: it always uses that channel's Phone Number ID and (decrypted) token.

| Method | Purpose |
|---|---|
| `testConnection()`, `getPhoneNumbers()` | verify token / Phone Number ID / WABA association; list a WABA's numbers |
| `sendTextMessage()`, `sendImageMessage()`, `sendDocumentMessage()`, `sendAudioMessage()`, `sendVideoMessage()` | free-form messages — **only inside the 24-hour window** |
| `sendTemplateMessage()` | approved templates — the only option outside the window |
| `uploadMedia()`, `getMediaUrl()`, `downloadMedia()` | Meta media endpoints (downloads are checksum-verified) |
| `getMessageTemplates()`, `subscribeWabaWebhook()` | WABA templates / app subscription |

- Free-form methods require the conversation's last-inbound time and throw `WindowClosedException` **before any HTTP call** when the window is closed. Templates are validated first (name, language code, variable count, empty/too long values, new lines/tabs/4+ spaces).
- Transport is PHP cURL with a connect timeout (10 s), total timeout (30 s; 120 s for media), HTTPS only. Tunables are in `config/whatsapp.php`.
- Meta errors become `MetaApiException` with a plain-language message (e.g. #131047 → window closed, #190 → token expired, #132xxx template problems) plus the Meta code. Failed-delivery webhooks use the same wording.
- Retries (max 3 attempts, exponential backoff, `Retry-After` honoured): connection failures and rate limits (HTTP 429 / Meta 4, 17, 32, 613, 80007, 130429, 131056) for every call; 5xx / timeouts only for GET requests. A send is never retried after a timeout, so customers cannot receive duplicates.
- Every call writes one `api_logs` row (method, endpoint without query string, HTTP status, duration, error summary). Tokens and message bodies are never logged.
- The returned `wamid` is stored on the message; webhook statuses (sent → delivered → read, or failed) update it without ever downgrading.

## Database design

Migrations live in `database/migrations/` and run in order with `php database/migrate.php` (tracked in the `migrations` table; `database/schema.sql` is the complete schema + seed data for phpMyAdmin imports, regenerate it with `php bin/dump_schema.php`).
`001–006` are SQL; `007_normalized_schema.php` is PHP so it can inspect the live schema: it is **idempotent** (re-running changes nothing), upgrades an existing install in place (data, grants, notes and media are preserved) and creates the same schema on an empty database. Engine InnoDB, charset utf8mb4. Developed against MariaDB 10.4 (XAMPP); only portable syntax is used, so it also runs on MySQL 8.

| Table | Purpose / key constraints |
|---|---|
| `users`, `roles`, `permissions`, `role_permissions` | accounts → `role_id` (FK); `users.email` unique; `permissions.permission_key` unique; `role_permissions` PK `(role_id, permission_id)`, cascades |
| `whatsapp_channels` | one row per number; `phone_number_id` **unique**; `encrypted_access_token` (AES-256-GCM, never sent to the browser); `is_active`, `api_status`, `webhook_status` |
| `contacts` | `wa_id` **unique** |
| `conversations` | **unique `(channel_id, contact_id)`** (one thread per customer per number); `assigned_agent_id` (SET NULL when the user is deleted); `priority`, `unread_count`, `last_message_at`, `last_inbound_at` (24-hour window) |
| `messages` | `wamid` **unique** (de-duplicates Meta retries; NULL while a send is in flight); `direction`, `message_type`, `message_body`, `status`, `error_message`, `sent_by_user_id`, `timestamp` |
| `message_media` | 0..1 row per message (`UNIQUE message_id`): file name, MIME type, size, private `storage_path`, Meta `media_id` |
| `message_status_logs` | history of sent / delivered / read / failed; **unique `(wamid, status)`** so replayed webhooks never duplicate it |
| `conversation_assignments` | who assigned the chat to whom, and when (auto-assign records `assigned_by = NULL`) |
| `internal_notes` | staff-only notes (never mixed into `messages`, so they can never reach a customer); the inbox merges them into the thread by time |
| `message_templates` | per channel; **unique `(channel_id, template_name, language)`**; `components_json` keeps Meta's full definition |
| `webhook_events` | original payload (`payload_json`, MEDIUMTEXT, byte-exact); **`event_hash` unique** (SHA-256 of the raw body); `processing_status`, `retry_count`, `error_message` |
| `api_logs`, `audit_logs` | Graph/webhook call metadata (no tokens) and the who-did-what trail |

Beyond the requested tables the app keeps `settings`, `teams`/`team_members`, `agent_channels` (which numbers a user may open), `automation_rules`, `login_attempts`, `rate_limits` and `migrations`.

**Efficient conversation queries.** Inbox lists use `(status, last_message_at)`, `(channel_id, status, last_message_at)` and `(assigned_agent_id, status, last_message_at)`; unread badges use `(channel_id, unread_count)`; a thread is read through `messages (conversation_id, id)` / `(conversation_id, timestamp)`; reports use `(direction, timestamp)`, `(channel_id, timestamp)` and `(sent_by_user_id, timestamp)`.

**Transactions.** `db_transaction(callable)` (in `app/helpers.php`) wraps multi-step writes so they are all-or-nothing: an inbound message with its media row and conversation counters, a status update with its history row, a send result with its status log and assignment, user create/update with number grants, role-matrix saves, and the auto-close job. No transaction is held open during an HTTP call to Meta (the outgoing message is stored first, then updated with the result).

**Foreign keys.** `messages → conversations/whatsapp_channels/contacts` restrict deletion (history is never lost by accident; channels with conversations can only be deactivated); `message_media`, `message_status_logs`, `internal_notes`, `conversation_assignments` cascade with their parent; user references (`sent_by_user_id`, `assigned_agent_id`, note authors, `audit_logs.user_id`) become NULL if the user is deleted.

## Live inbox (`/inbox`)

Three columns, all updated by AJAX without page reloads (conversation list every 5 s, open thread every 3 s; both pause while the tab is hidden):
- **Left – filters:** All conversations, Unread, Assigned to me, Unassigned, My teams, Resolved (with live counts), a per-number filter with unread badges, and search by name or phone number. On narrow screens these become compact dropdowns above the list.
- **Middle – list:** name, phone, last-message preview and time, unread badge, number chip, assigned agent (green dot = agent online), status, and a green dot on the avatar while the customer's 24-hour window is open (WhatsApp does not expose customer presence, so "active" means "wrote in the last 24 h").
- **Right – chat:** header with number, 24-hour window state, assign / team / status, **Transfer** (agent + optional internal note), **Resolve / Reopen**; message history with times and sent ✓ / delivered ✓✓ / read (blue) / failed ticks; composer with emoji picker, attachment (image, document, audio, video — detected from the file), template selector and **internal note** button.
- Internal notes are stored in their own table and shown as yellow centre notes; they are never sent to WhatsApp. Opening a chat clears its unread count and sends the read receipt. Every action is permission-checked on the server, not just hidden in the UI.

## Contacts (`/contacts`)

- **One contact per WhatsApp ID** (`contacts.wa_id` is unique, digits only). A customer who writes to two of your numbers is one contact with **two separate conversations** (unique per number + contact), each with its own history, agent and status. Adding a number that already exists opens the existing contact instead of duplicating it.
- List: customer, WhatsApp number, WhatsApp ID, first contact date, last interaction, total conversations, channel chips (click to open that chat). Search by name, number or email; filter by WhatsApp number; sort by last interaction, newest or name.
- **Add contact** (optionally starting a conversation on a number), **edit** (name, display phone, email, notes — the WhatsApp ID is the identity and is read-only), and a **detail page** with per-number conversation history and one-click "message from another number".
- Visibility follows the inbox rules: users only see contacts with a conversation on numbers (and, for agents, chats) they may access, and the counts/dates shown are limited to those conversations. A restricted user must pick a number when adding a contact, and the new chat is assigned to them.
- Limitation: WhatsApp can report a different ID than the dialled number in a few countries; matching is by WhatsApp ID, so such a customer may appear once under each form until you edit/merge them manually (no automatic merge).

## Message status synchronisation

Lifecycle of an outgoing message: **Pending** (stored in the inbox, not yet accepted by WhatsApp) → **Sent** → **Delivered** → **Read**, or **Failed**.
- When the send API returns success, the message only gets its `wamid` and is marked **Sent** (accepted by WhatsApp). **Delivered** and **Read** are set *only* by webhook status events, matched by `wamid`.
- Webhooks can arrive out of order: a status never moves backwards (read is not replaced by a late delivered), and a late `failed` cannot overwrite a delivered/read message. A status that arrives before our own send bookkeeping is retried automatically.
- Every status change is kept in `message_status_logs` with Meta's own timestamp (hover a tick in the chat to see it). Failures store a plain-language reason (e.g. 24-hour window closed) plus Meta's error code.
- Chat indicators: clock = pending, ✓ sent, ✓✓ delivered, blue ✓✓ read, red ! failed (with the reason under the message). The open thread refreshes statuses every 3 s.
- `cron/maintenance.php` marks messages still *pending* with no `wamid` after 15 minutes as failed (the request died before WhatsApp accepted them), so nothing stays pending forever.
- If the database fails right after WhatsApp accepted a message, it is never shown as failed: the `wamid` is saved on a best-effort basis so webhooks can still update it.

## Media (send & receive)

Supported: JPG, PNG, PDF, DOC/DOCX, XLS/XLSX, MP3, OGG (voice notes) and MP4, plus what WhatsApp itself allows (PPT/PPTX, TXT, AAC/M4A/AMR audio, 3GP video, WebP stickers when received).
- **Receiving:** the webhook stores the message first, then downloads the file with Meta's media API (token stays server-side; SHA-256 from Meta is verified). If the download fails (network/expired), the message is kept and the download is retried when someone opens it.
- **Validation (both directions):** the real type is detected from the file's **content** (finfo, plus container checks for DOCX/XLSX/DOC/XLS/OGG/MP3) — the client's file name, extension or declared type is never trusted. Files that are not an allowed type, don't match the kind they arrived as (e.g. a PHP/HTML file renamed `.jpg`), are empty or exceed the limit are refused. Limits follow WhatsApp: image 5 MB, audio/video 16 MB, document 100 MB, sticker 1 MB (`config/whatsapp.php` → `media_limits_mb`; also bounded by PHP's `upload_max_filesize` / `post_max_size`). A refused inbound file is not stored; the agent sees "⚠ Attachment not stored: reason" under the message.
- **Private storage:** `storage/media/<channel>/<yyyymm>/<random 32 hex>.<ext>` — the stored name is random and the extension comes from the verified type, so a customer-supplied name can never reach the file system. The original name is kept (sanitised) only as display metadata. `storage/` is outside `public/`, blocked by the root `.htaccess`, and `storage/media/.htaccess` (re-created automatically if missing) denies all access and switches PHP off as a second layer. On nginx, add an equivalent `deny all` for `/storage`.
- **Authenticated downloads:** files are only served by `GET /media?id=<message id>` — login required and the conversation must be within the user's numbers/assignments. Only verified types are sent with their own content type; everything else is `application/octet-stream` + `attachment`. Headers: `X-Content-Type-Options: nosniff`, a restrictive CSP (sandbox) and `Accept-Ranges` so audio/video can be scrubbed. `?download=1` forces a download.
- **Metadata** (`message_media`): `media_id`, display `file_name`, verified `mime_type`, `file_size`, `storage_path`, linked to the message (cascade delete).
- **Previews in the chat:** images (click to open), video and audio players, PDF card with Preview + Download, other documents as a file card (icon, name, size, Download). Audio messages cannot carry a caption (WhatsApp rule); captions are limited to 1024 characters.
- Not included: virus scanning (consider ClamAV in front of `storeInbound`), automatic deletion of old media files, and `ext-zip` is optional (a built-in fallback verifies DOCX/XLSX structure without it).

## Templates

- **Fetch from Meta** (per number, or all active numbers): downloads every template of the number's WABA with all pages, stores name, language, category, approval status, body and the full component definition. Templates that no longer exist at Meta are marked *Deleted* and can't be sent. Meta also pushes status changes (approved / rejected / paused…) through the webhook, which updates them live.
- The page lists name, language, category, **approval status**, number of variables and when it was fetched, with filters for number, status, language, category and text search, plus a preview (header, body, footer, buttons).
- **Sending:** only *Approved* templates on *active* numbers. From a chat use the template button; from the Templates page use **Send** (customer number + variables, with a live preview) — it opens/creates the conversation on that number and goes through the same checks as the inbox (variable count, empty/overlong values, 24-hour rule not required for templates).
- **Parameters:** BODY variables `{{1}}…` are supported. Templates that need a media header (image/video/document), a header variable or a dynamic URL / copy-code / flow button are shown but flagged *Not sendable here*, because Meta would reject them without those extra values.

## Reports (`/reports`, permission `reports.view`)

Daily or monthly view for any date range (presets: today, 7/30 days, this/last month, last 12 months), optionally for one number, with CSV export. Everything respects the user's numbers/chat scope.
- Cards: total conversations (now), new conversations, incoming, outgoing (automatic replies shown separately; failed sends excluded), unread conversations (now), resolved conversations, open conversations (now), first response time, response time, failed sends.
- Charts/tables: activity per day or month (incoming, outgoing, new, resolved), **channel-wise** activity, and **agent-wise** performance (messages sent, chats handled, resolved, assigned open, average response time; needs `agents.monitor`).
- **Response time** = from a customer message to the next reply by a human agent, counted once per customer turn (a follow-up sent before we answered doesn't start a new turn); automatic replies don't count and unanswered messages are excluded. **First response** = a conversation's first customer message → first human reply. Averages are plain means, so one reply the next morning raises them.
- "Resolved" uses `conversations.resolved_at` / `resolved_by_user_id` (migration 008): set when an agent resolves a chat, cleared when it is reopened or the customer writes again. Conversations resolved before this feature existed use their last-activity time.

## HTTPS behind Cloudflare Tunnel / reverse proxies

Apache may only see plain HTTP while visitors use HTTPS (Cloudflare Tunnel, load balancer). The app (`is_https()`, `public_url()` in `app/helpers.php`) then reads
`CF-Visitor` (`{"scheme":"https"}`) or `X-Forwarded-Proto`, but **only when the TCP peer is trusted**: loopback (cloudflared), Cloudflare's published edge ranges, or
addresses in `TRUSTED_PROXIES`. Headers from anyone else are ignored, contradicting headers are not believed, and the forwarded host is validated.
The System page shows `HTTPS enabled`, session cookies get the `Secure` flag, and the Channels page shows the webhook URL built from the public host
(falls back to `APP_URL` when no trusted proxy is involved). Nothing about the tunnel hostname is hard-coded.

## Automation & queue processing (part 14)

**Queue (no Redis).** Every verified webhook is stored first in `webhook_events` (deduplicated by payload hash) and processed from there. The worker
`cron/process_webhooks.php` takes due `pending` events (plus ones abandoned by a crashed worker after 5 min), claims each atomically in the database (so one
event can never be processed twice, even by parallel workers), marks it `processed` / `ignored`, or on a temporary error retries with growing delays
(1, 4, 9, 16 min); after 5 attempts it is `failed` with the error kept (Logs → Webhooks, retry button, or `--retry`).

cPanel cron (every minute): `* * * * * /usr/local/bin/php /home/USER/app/cron/process_webhooks.php`
Options: `--retry` (requeue failed events first), `--limit=500` (events per run, default 200). CLI only; a lock file prevents overlapping runs (exit 2 = previous run
still going); exit 1 = the worker itself failed (see `storage/logs`). Keep `cron/maintenance.php` hourly as before.

**Automation module** (Automation Settings, permission `automation.manage`): a master **Automation enabled** switch, welcome message, business-hours (away) reply,
keyword rules, auto-assign to the online agent with the fewest open chats, and **follow-up marking**: agents flag a chat with the flag button, and with
"Flag for follow-up after N hours" the worker flags chats whose customer has waited N hours without a human reply (automatic replies don't count). Flagged chats show a
badge and appear under *Follow-up* in the inbox; the flag clears when the chat is resolved or an agent clears it. Migration `009_follow_up.php` adds
`conversations.follow_up_at` / `follow_up_reason`. Automatic replies are real WhatsApp sends (marked "Automatic reply"); a failed send is recorded on the message and never blocks the event.

## Security (part 15)

| Area | How |
|---|---|
| SQL injection | PDO prepared statements everywhere |
| CSRF | token on every POST (`_csrf` field or `X-CSRF-Token` header) |
| XSS | all output escaped with `e()`; CSP `frame-ancestors/base-uri/form-action/object-src`; media served with a sandboxing CSP + `nosniff` |
| Sessions | HttpOnly, SameSite=Lax, `Secure` over HTTPS (also behind a trusted proxy), strict mode, ID regenerated at login, idle + absolute timeouts, user-agent binding |
| Passwords | `password_hash` (bcrypt/argon, auto-rehash) |
| Permissions | database-backed roles; every route has a permission gate; conversations scoped to allowed numbers/assignments |
| API tokens | per-channel tokens AES-256-GCM encrypted at rest with a key derived from `APP_KEY`; never sent to the browser; encryption refuses a missing/weak/placeholder key |
| Uploads | content-sniffed MIME allow-list, per-kind size limits, random names, stored outside the web root |
| Webhook | `X-Hub-Signature-256` HMAC check on the raw body with `META_APP_SECRET`; verify-token handshake; bad-signature attempts are throttled |
| Rate limiting | database-backed (no Redis): `/api/*` 900 req/min per user (or IP), sending endpoints 60/min per user, webhook failures 30/min per IP → HTTP 429 + `Retry-After` |
| Login throttling | failed attempts per IP and per email, with lockout (uses the real client IP behind Cloudflare/proxies) |
| Audit log | logins, settings, assignments, status, templates… with user, IP and time |
| HTTPS | enforced automatically when `APP_URL` is `https://` (or `FORCE_HTTPS=true`): GET → 301 to https, other methods refused; HSTS sent; forwarded headers trusted only from `TRUSTED_PROXIES`/Cloudflare/loopback |
| Secrets | environment only: `APP_KEY`, `META_APP_ID`, `META_APP_SECRET`, `WEBHOOK_VERIFY_TOKEN`, `META_GRAPH_API_VERSION`, `DB_*`. Real server environment variables override `.env`; the old `WHATSAPP_*` names still work |
| Logs | `redact_secrets()` strips tokens, bearer headers, passwords and the configured secrets from error logs, API logs and debug output |

Setup: `php database/generate_key.php` prints a strong `APP_KEY` (changing it later makes stored channel tokens unreadable). `.env` is in `.gitignore` — never commit it; `.env.example` lists every variable. `.htaccess` also denies web access to `.env*`.

## System settings (part 16)

System Settings (permission `system.manage`) is one page with a section per topic; everything is stored in the `settings` table and validated on save.

| Setting | Notes |
|---|---|
| Company name / support email | name appears in the sidebar, page titles and the sign-in page |
| Company logo | PNG/JPG/WebP/GIF ≤ 1 MB, content-checked and **re-encoded to a small PNG** (strips metadata; SVG refused); stored in `storage/branding`, served by `/branding/logo` (public, so the sign-in page can show it) |
| Time zone | default `Asia/Karachi`; applied to PHP and the MySQL session on every request/cron run (`apply_timezone()`), and used for dates in the browser |
| Date / time format | e.g. `04 Dec 2026` / `2026-12-04` and 24-hour / 12-hour; helpers `fmt_date()`, `fmt_time()`, `fmt_datetime()` (PHP) and `App.fmt` (JS) |
| Message refresh interval | 2–60 s (default 3): open chat; chat list, bell and unread badge refresh slightly slower |
| Default WhatsApp channel | an active number; pre-selected when starting a chat (same flag as Channels → “Make default”) |
| Upload limits | per kind (image/sticker/audio/video/document) in MB, can be lowered but never above WhatsApp's maximum; a warning shows when PHP's `upload_max_filesize` / `post_max_size` is lower |
| Business hours | opens/closes/working days — the single source for the Automation away message (the Automation page shows them read-only) |
| Notifications | company switches for sound, desktop alerts and the unread count in the tab title; each person opts in/out of sound and desktop alerts from the bell menu (stored in their browser). Email notifications are not included (the app sends no email). |

Changing the time zone changes how times are shown and when business hours apply; timestamps already stored are not rewritten.

## Acceptance tests

`php tests/acceptance.php` runs the acceptance criteria against a throw-away database and Graph API/n8n test doubles. Live-Meta checks are in `docs/ACCEPTANCE.md`. Configure `N8N_WEBHOOK_URL` and `N8N_WEBHOOK_SECRET` on the PHP server; the secret must match the n8n Header Auth credential using `X-Awan-Signature`. See `docs/N8N.md` for the event contract and deployment steps.
