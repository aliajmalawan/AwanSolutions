# EduPortal integration (Integrations → EduPortal)

Pulls EduPortal leads into the existing **Contacts** (no second contact system, no chats started, no messages sent).

## Set up
1. In EduPortal: Admin → Integrations · API → *Generate API key → Unified Inbox preset* (Leads read/create/update, Reports read).
2. In the Inbox: **Integrations → EduPortal**. Enter the name, the API Base URL (`https://eduportal.pk/api/v1`) and the key → **Save Configuration** → **Test Connection**.
3. **Sync Existing Leads** imports every lead once. Turn on **Auto Sync** for a check about every 5 minutes (done by `cron/process_webhooks.php`, which must run every minute).

## How leads map (Phase 4: lead import)
* **Link table `external_leads`** (migration `013_external_leads.php`): one row per imported lead — `source` (`eduportal`), `external_id` (the EduPortal lead id), `contact_id`, integration name, lead status, content hash, timestamps — with **UNIQUE(source, external_id)**. Run the migration BEFORE uploading the code (`php database/migrate.php`); rollback: `database/rollback/013_external_leads_down.sql`.
* **Matching** (only for a lead with no link yet): normalised phone against `contacts.wa_id` and `contacts.phone_number` (national `03…` numbers are completed with the lead's country code), then normalised e-mail if the payload carries one (EduPortal v1 leads have no e-mail field). One match → linked; no match → new contact; several different contacts → **conflict**, nothing is changed.
* **Never blind:** an existing contact's name, e-mail and phone are only filled in when empty; conversations, messages and assignments are never touched; only the marked notes block is refreshed.
* **Idempotent:** a content hash per lead — an unchanged lead causes no writes; re-running any sync is safe. **Fetch one lead** (Integrations page) calls `GET /leads/{id}` and goes through the same path.
* Contact identity = WhatsApp number (`contacts.wa_id`, digits only, from the lead's `whatsapp_full`). An existing contact is reused, never duplicated.
* Lead details (institute, contact, designation, students, status, source) are written into a marked block in `contacts.notes`
  (`--- EduPortal lead #ID --- … --- end EduPortal lead #ID ---`). Text the team wrote in the notes is left untouched; the block is replaced in place on later syncs.
* Archived leads and leads without a valid WhatsApp number are skipped.
* Sync Now is incremental (stops at the last seen `updated_at`); Sync Existing Leads reads everything (up to 5,000 per run — run again to continue).

## Security
* The API key is stored only in the `settings` table, encrypted with `APP_KEY` (AES-256-GCM via EncryptionService). It is never shown again, logged, put in a URL or included in page source; only its last 4 characters are kept as a hint.
* Base URL must be `https://` and must not resolve to a private/loopback address. Calls never follow redirects.
* Logs (Integrations page and API Logs → `?endpoint=eduportal`) hold method, path and status only. `redact_secrets()` also masks `ep_…` keys.
* Requires the `credentials.manage` permission. **Disconnect** deletes the saved key and turns Auto Sync off; imported contacts stay.

## Initial synchronization (Phase 5)
Integrations → EduPortal → **Initial import** brings every lead in, safely and resumably.

* **Paginated, memory-bounded** — leads are read 100 per request (`GET /leads?page=N&per_page=100&sort=created_at&order=asc`). Only one page is in memory at a time.
* **Resumable** — after every page the page pointer and all counters are saved (`external_sync_runs`). Close the browser, lose the connection or restart the server: **Resume** continues at the saved page. (Oldest-created-first ordering means editing a lead never moves it to another page.) Re-reading a page is harmless: the import is idempotent, so those leads just come back *unchanged*.
* **Driven in short steps** — the page calls `POST /integrations/eduportal/import/step` repeatedly (about 15 s of work each); with Auto Sync on, the cron worker also continues an unfinished import. A DB lock guarantees one step at a time.
* **Progress and counters** — fetched / total, page n of N, percent; Imported (= new contacts + matched to existing), Updated, Unchanged, Skipped (invalid number / archived), Conflicts, Failed; cursor and timestamps.
* **Outages** — a temporary EduPortal/network problem (timeout, 429, 5xx after retries) *pauses* the run; nothing is lost. A permanent error stops it with the message shown; fix the cause and press Resume.
* **Failed records** — a lead that cannot be saved never stops the import. It is stored in `external_sync_failures` (lead ID, page, error, attempts). **Retry failed** re-fetches exactly those leads (`GET /leads/{id}`); successes are resolved, still-failing ones keep counting attempts, leads deleted in EduPortal are resolved as gone.
* **Sync history** — every initial / incremental (*Sync Now*, Auto Sync) / retry run is listed with its counters.
* **Cursor** — when an import completes, the sync cursor is set to the older of “newest lead change seen” and “run start − 2 min”, so *Sync Now* / Auto Sync then pick up whatever changed during the import.
* **Start over** begins again at page 1 (already-imported leads are matched, not duplicated).

**Deploy order (live):** run migration `014_external_sync.php` (new tables `external_sync_runs`, `external_sync_failures`; after `013_external_leads.php`) **before** uploading the code. Rollback: `database/rollback/014_external_sync_down.sql`.

## Real-time webhooks (Phase 6)
Receiver: **`POST /api/webhooks/eduportal.php`** (`public/api/webhooks/eduportal.php`). Setup: EduPortal → Webhooks → add that URL (shown, with a Copy button, on Integrations → EduPortal), subscribe the events, then paste the webhook's **signing secret** into *Webhook Signing Secret* and Save (stored encrypted, shown only as its last 4 characters; Disconnect deletes it).

| Check | Behaviour |
|---|---|
| Method / type / size | POST only (405); `Content-Type: application/json` (415); max 256 KB (413) |
| Signature | `X-EduPortal-Signature: t=<unix>,v1=<hex HMAC-SHA256(secret, "<t>.<raw body>")>`, constant-time compare over the raw body; several `v1=` accepted (secret rotation); bad/missing → 401 |
| Timestamp | `t` within ±5 minutes, else 401 (a captured request cannot be replayed later) |
| Payload | JSON object with `id` (`evt_…`), `type`, `data`; `X-EduPortal-Event(-Id)` headers must match the body, else 400 |
| Duplicates | the event id is UNIQUE (`external_webhook_events`): a repeated or replayed event is answered `200 duplicate` and never processed twice |
| Not configured / DB down | 503 — EduPortal keeps the same event id and retries, so nothing is lost |

**Background queue** — the receiver only verifies and stores (status `pending`), then answers 200. `cron/process_webhooks.php` (already scheduled every minute) processes due events; with PHP-FPM the one new event is also handled right after the response is sent. Failures retry with back-off (1, 4, 9, 16 min), then stay `failed` until **Retry failed events** (Integrations page). **Nothing is ever sent to a customer or to the AI from a webhook** — a lead event only creates/updates a contact.

| Event | Action |
|---|---|
| `lead.created` / `lead.updated` | same duplicate-safe import as the sync (phone/e-mail match, fill-in only, notes block). An older `updated_at` than the one already held is ignored (out-of-order delivery) |
| `lead.deleted` (archived) | link flagged archived; contact kept |
| `blog.*`, `job.*`, `job_application.*` (created / updated) | accepted and recorded; Malik Solution has no such module, so nothing else changes |
| `*.deleted` of other kinds, unknown types | acknowledged (200, `ignored`) |

Rejections and accepted events are listed in API Logs (`?endpoint=webhooks`) without secrets or signatures. Processed events are purged by `cron/maintenance.php` after the log-retention period.

**Deploy order (live):** migrations 013, 014, then `015_external_webhook_events.php` **before** uploading the code (the worker tolerates a missing table, the receiver does not). Rollback: `database/rollback/015_external_webhook_events_down.sql`.

## Unified Inbox integration (Phase 7)
* **One contact system** — a lead reuses the existing contact (matched by normalised WhatsApp number / e-mail); only a lead with no match creates a contact. The EduPortal lead id and source are stored in `external_leads` (UNIQUE source + lead id).
* **No conversation, no message from an import.** A conversation is created the way it always is: when the customer writes (or an agent starts a chat). Importing a *historical* lead therefore never opens a chat, sends a template, welcome or AI message. Existing conversations, message history and assignments of a matched contact are never touched.
* **Assignment** — unchanged rules apply when the conversation exists: auto-assign (Automation Settings) gives a new chat to the online user with the fewest open chats; an existing assignment is never changed by an import or webhook. (EduPortal's own `assigned_to` is an EduPortal admin and is not mapped to inbox agents.)
* **Source shown** — Contacts list and Inbox list/chat header show an **EduPortal** badge for lead contacts; the contact page shows the lead panel.
* **Source filter** — Contacts: *All sources / EduPortal / Direct (WhatsApp)*. Inbox: *Lead source* in the left column (select on mobile), `GET /api/conversations?source=eduportal|direct`. Offered only once a lead has been imported. Unknown values are ignored. The Integrations page links to both.
* Visibility follows the existing scope: contacts with no conversation are visible to roles that see all contacts; restricted agents see the conversations they are allowed to see.

## Not included yet
Blog / job / application features driven by webhooks (Malik Solution has no such modules). A secret-rotation screen (the receiver already accepts several `v1=` signatures).

## API connector (`App\Services\EduPortalClient`)
A reusable, dependency-free cURL client written against EduPortal's OpenAPI document (`/api/v1/openapi.json`): envelope `{success,message,data,meta}`,
errors `{success:false,message,error_code,errors?,request_id}`, `X-RateLimit-*` / `Retry-After` headers, `meta.total_pages`, `Idempotency-Key` on POST.

```php
$c = new EduPortalClient('https://eduportal.pk/api/v1', $key, ['timeout' => 20, 'connect_timeout' => 8, 'max_attempts' => 3]);
$c->me();                                           // key name, status, expiry, rate limit, permissions.leads.{read,create,update,delete}
foreach ($c->eachLead(['sort' => 'updated_at', 'order' => 'desc']) as $lead) { … }   // lazy pagination
$c->createLead([...], 'my-unique-key-123');          // retry-safe thanks to the Idempotency-Key
$c->updateLead(57, ['status' => 'contacted']); $c->assignLead(57, 'agent@example.com'); $c->archiveLead(57); $c->restoreLead(57); $c->leadHistory(57);
```
* **Retries** (exponential back-off + jitter): connection failures, timeouts and 5xx for GET — and for POST only with an Idempotency-Key. A 429 is retried after `Retry-After` when ≤ `max_wait` (15 s), otherwise `EduPortalException::$retryAfter` is returned for the caller to schedule.
* **Rate limit:** after an answer with `X-RateLimit-Remaining: 0` the next call waits for the window to reset (if short).
* **Errors:** `EduPortalException` carries `status`, `errorCode`, `requestId`, `errors`, `retryAfter`, `temporary`; messages never contain the key.
* **Security:** HTTPS only (no redirects), private/loopback hosts refused, key only in the `Authorization` header (never the query string), hidden from dumps, scrubbed from messages and log lines.
* `EduPortalService` (settings, encryption, sync) is built on top of it via `EduPortalService::client()`.

## Phase 8 — AI agent automation for new leads

Off by default. Configure at **Integrations → EduPortal → AI automation** (permission `automation.manage`).

**What it does.** When a *new* lead arrives through the webhook or the incremental sync, up to 4 follow-up steps are scheduled (`lead_followups`). Each step is sent by the existing cron worker (`cron/process_webhooks.php`) as an **approved WhatsApp template** on the chosen number — never free text, so it is valid outside the 24-hour window. When the customer replies, the normal inbox/n8n flow takes over: the n8n `message.received` event now carries an additive `lead` object (`agent_profile`, `knowledge_key`, `knowledge`, `language`, lead details, automation counters), so the AI agent can use the right profile and product knowledge. Contract v1 is unchanged for non-lead contacts.

**Safety rules (all enforced in `LeadAutomationService::verdict()` immediately before each send)**
* Needs: enabled switch + opt-in confirmation + an active number + ≥ 1 step; global Automation and AI switches on; business hours (optional; the step waits).
* Never historical: leads from the initial import, manual sync, retries or `lead.updated` never schedule anything. A lead is only eligible if it is `new`, not archived, younger than *max age* (default 24 h, max 168) and created after automation was enabled (`lead_ai_since`, reset every time it is switched on).
* Existing customers (any prior message) and opted-out contacts are skipped; every skip is recorded with its reason.
* One send per `(source, external_id, step)` (UNIQUE) + atomic claim, so duplicate events, repeated workers and overlapping cron runs cannot double-send. A row stuck in `sending` is failed (not retried) after 15 min.
* Stops (cancels what is still scheduled) when: the customer replies, writes an opt-out keyword (also recorded in `contact_optouts`, AI paused), asks for a person (AI paused, chat flagged for follow-up), an agent writes or the conversation's AI is paused/closed, the lead status leaves `new`, a person uses **Stop automation & hand over** on the contact page, or automation is disabled / the number changes.
* A step more than 20 h late is skipped, minimum 12 h between automated messages, template removed/unapproved → step skipped.
* Languages: English / Urdu / Roman Urdu template variants per step; the default language picks the variant.

**Deploy order.** Apply migrations 013 → 016 (016 adds `lead_followups`, `contact_optouts`), then deploy code. Nothing sends until an admin enables the feature. n8n workflows are not changed by this release; to use the new `lead` field, update the AI workflow yourself (read `lead.agent_profile` / `lead.knowledge`). The admin must make sure the lead form shows opt-in wording — the consent checkbox is that confirmation.

## Phase 9 — Dashboard and logs

* **Dashboard:** Integrations → EduPortal → *Dashboard* (`/integrations/eduportal/dashboard`, permission `credentials.manage`). Shows connection status, imported leads, new leads today, updated leads today (leads that changed today after the day they were first imported), open failed imports, last successful synchronization, webhook events received / failed / queued, and the AI automation status (active, or the reason it is off) with today's automated messages. Each number is read straight from `external_leads`, `external_sync_*`, `external_webhook_events`, `lead_followups`; a table from a migration not yet applied just shows 0.
* **Logs:** `/integrations/eduportal/logs` merges API calls (`api_logs`), webhook events, failed imports and AI follow-ups, newest first, filterable by type and "errors only", paginated. Recent problems are also listed on the dashboard.
* **Privacy:** no credentials, signatures or raw webhook payloads are ever displayed. Diagnostics shown or stored for webhook events, failed imports and follow-ups go through `redact_secrets()` and the new `mask_pii()` (e-mail addresses → `[email]`, phone numbers → `[phone …NN]`), both when written and again when displayed.
* No schema change; nothing to migrate for this phase.

## Phase 10 — Test coverage (staging = throw-away DB + doubles)

Run `php tests/acceptance.php` (creates `awan_solutions_acceptance`, a Graph/EduPortal/n8n test double and a private app server; never touches the real database or real services). Last run: **40 of 40 tests, 548 checks**. Tests 4, 9, 10, 13 still need a real Meta number / phone (see docs/ACCEPTANCE.md).

| Required check | Test(s) |
|---|---|
| Successful API connection | 33, 34 |
| Invalid API key | 33 (format refused, 401 → "Connection problem"), 34 (Bearer auth, secure errors) |
| Permission rejection | 33, 36, 37, 39, 40 (agents get 403 on every integration page/action) |
| Lead import | 35, 36 |
| Existing contact matching | 35, 38 |
| Duplicate prevention | 35 (UNIQUE source+external id), 37 (event ids), 38, 39 |
| Updated leads | 35, 36 (incremental), 37 (`lead.updated`), 38, 40 |
| Webhook signature verification | 37 |
| Replay protection | 37 (stale/future timestamps, repeated event ids) |
| Webhook retries | 37 (back-off, "Retry failed events") |
| Interrupted synchronization | 36 (resume, API outage, failed-record retry) |
| AI trigger | 39 |
| AI duplicate prevention | 39 (UNIQUE step, repeated workers, duplicate events) |
| Human handover | 39 (keyword, button, agent reply, takeover) |
| Existing inbox functionality | 1–32 plus 38 (source filter, assignment rules unchanged) |

## Dry run (preview before the first import)

Integrations → EduPortal → **Dry run** (`POST /integrations/eduportal/dryrun`, permission `credentials.manage`). It reads every lead page by page (read-only `GET /leads`) and reports what the real initial import would do: new contacts, matches with existing contacts (by normalised phone / e-mail, including two leads with the same number), updates, unchanged, skipped (no WhatsApp number), conflicts (more than one matching contact) and errors, plus a few masked examples (lead id, status, last 3 digits).

* Writes nothing: no contacts, `external_leads`, conversations, messages, sync runs, cursor, notes or follow-ups; sends no WhatsApp message; AI automation is not involved. Progress is kept in `storage/queue/eduportal_dryrun.json` (private); the last finished summary is stored in the setting `eduportal_dryrun` so the page can show it again.
* It uses the same mapping (`EduPortalService::mapLead`) and matching rules as the real import, and test 41 checks that the real import afterwards creates exactly the number of contacts the preview announced.
* EduPortal does not list archived leads unless asked, so they do not appear in the dry-run counts.
* Needs migration 013 (reads `external_leads`) like the rest of the integration.

## Automatic new leads → n8n

Webhook `lead.created` → stored, verified, queued → cron worker imports/updates the contact → (if AI automation is on and the lead is genuinely new) the intro template is sent → optionally a `lead.created` event is queued for n8n (docs/N8N.md). When the customer replies, `message.received` carries the same `lead` context. Duplicates are impossible at every step (event id, `lead_followups` UNIQUE, deterministic outbox id). Initial imports, syncs and `lead.updated` never start AI.
