# AI Employees dashboard: release report

This report covers the dashboard and CSR Agent monitoring. Architecture, tables and security are described in `AI_EMPLOYEES.md`; the planned Social Media department in `SOCIAL_MEDIA_DEPARTMENT.md`.

Status on 2026-12-09:

- Sections 1–8 are on GitHub `main` (commit `4ddbc6e` *Claude agents setup*).
- Section 9 (permissions) consists of 11 uncommitted files.
- Nothing has been deployed to production by this work, and no production migration has been run.

## Phase 1: Audit of the existing application

| Area | Found |
|---|---|
| Stack | Core PHP 8.2 MVC on cPanel. `routes/web.php` → `App\Controllers` → `view()`. PDO/MySQL. Bootstrap 5, Font Awesome, vanilla JS. No queue daemon (cron workers) |
| Auth / permissions | Session login. `roles` + `permissions` + `role_permissions`, checked by route middleware `$perm('a\|b')`. Global CSRF. Channel grants in `agent_channels` (`allowed_channel_ids()`, `conv_scope()`) |
| Roles | super_admin (all), admin (no `system.manage`, `logs.view`, `permissions.manage`), manager (`reports.view`, `conversations.view_all`, …), agent (reply/notes) |
| Dashboard layout | Sidebar in `layout/header.php`. `ep-*` / `int-*` page components. Navy/gold tokens in `app.css` |
| Migrations | `database/migrations/NNN_*.php/.sql`, tracked in `migrations`, run by `php database/migrate.php`. Rollback files in `database/rollback/` |
| n8n integration | Outbox `n8n_outbox` → `message.received` (contract v1, `X-Awan-Signature`). Replies on `/api/n8n/reply` (`n8n_replies`). Tools on `/api/n8n/action`. Optional n8n Public API (`N8nApiService`, Channels → "Update n8n") |
| n8n execution data available in the inbox | Outbox event id, attempts, HTTP status, error (`n8n_outbox`). `reply_id` + status (`n8n_replies`). AI messages (`messages.sender_type='ai'`, wamid). Takeover state (`conversations.ai_paused*`). n8n's own execution id / workflow id are **not** sent by n8n today: they are recorded only if a workflow reports them (`execution_id`, `workflow_id`) |
| Relevant existing files | `N8nService`, `N8nController`, `N8nActionService`, `N8nApiService`, `AutomationService`, `LeadAutomationService`, `ConversationService`, `ChatController`, `public/webhooks/whatsapp.php` (Meta receiver, not changed) |

## Phase 2: Implementation (database changes and files)

Database (additive only; the inbox's own tables are not altered):

| Migration | Adds |
|---|---|
| 017_ai_agents | `ai_agents`, `ai_agent_tasks`, `ai_agent_events`, with 3 built-in agents |
| 018_ai_agent_roster | `ai_agents.department`; `progress` becomes nullable (no invented %); `ai_agent_events.status`; CSR Agent; 7 planned roles |
| 019_social_media_department | `ai_departments`; `social_accounts` and `social_posts` (empty, future); 2 more planned social agents |
| 020_ai_agent_refs_and_secrets | `ai_agent_task_refs` (execution references); `ai_agents.callback_enc` (encrypted) |

Files:

- **New:**
  - `app/Controllers/AiAgentController.php`
  - `app/Services/AiAgentService.php`
  - `app/Services/SocialMediaService.php`
  - `resources/views/ai/` (`index`, `_live`, `_helpers`, `_shared`, `show`, `tasks`, `department`, `setup`)
  - `public/assets/js/ai.js`
  - migrations 017–020 with their rollbacks
  - `docs/AI_EMPLOYEES*.md`, `docs/SOCIAL_MEDIA_DEPARTMENT.md`
- **Changed:**
  - `routes/web.php` (AI routes)
  - `public/index.php` (CSRF exemption for `/api/n8n/agent-task`)
  - `layout/header.php` (menu item)
  - `public/assets/css/app.css`
  - `N8nService` (recording hooks; `pauseAi` reports escalations; the contract is unchanged)
  - `N8nController` (`agentTask`)
  - `N8nActionService` (`escalate` action)
  - `N8nApiService` (read-only by default; protected workflows)
  - `ChannelController` + `_n8n_connection.php` (read-only notice)
  - `AutomationService`, `LeadAutomationService` (recording hooks)
  - `helpers.php` (`redact_secrets`: Claude/OpenAI keys, JWT, api_key/secret/token)
  - `tests/acceptance.php`, `tests/mock_n8n.php`

## Phase 3: Approval

**This phase was not followed for sections 1–9.** The changes were made on the development copy as each section was requested. They have not been deployed, and no production migration has been run. The owner's approval is required before production deployment (Phase 6).

## Phase 4: What was implemented

- **Dashboard:** KPIs, departments, AI employee profile cards, the CSR Agent, planned roles, a live task board, an activity panel with filters, performance, and search/filter for agents and tasks.
- **Detail pages:** the Tasks page, agent detail pages with searchable history, and a task drawer with timeline and execution references.
- **CSR Agent monitoring from real inbox / n8n events:** received (queued for n8n) → started (n8n accepted, real HTTP status) → response (n8n reply) → completed (delivered on WhatsApp, incl. 24-hour template) | error | escalated (AI `escalate` action, customer asked for a person, human take-over).
- **Other agents:** report through `POST /api/n8n/agent-task`.
- **Safety:**
  - n8n workflows are read-only by default; the Master workflow, Workflow A, Workflow B and any active workflow are never saved;
  - approval callbacks are off by default and encrypted at rest;
  - secrets are redacted everywhere;
  - access is channel-scoped, and execution details require `automation.manage`.

## Phase 5: Checks run (development copy, 2026-12-09)

| Check | Result |
|---|---|
| PHP syntax (`php -l`) on every changed / new PHP file | No errors |
| JavaScript (`node --check` ai.js, app.js, inbox.js) | No errors |
| Migration test on a throw-away database: fresh apply, re-run (idempotent, owner edits kept), rollback 020→017, all 32 inbox tables untouched, new code before the migrations (hooks are silent no-ops, setup page shown), re-apply, encryption of an existing plain callback | 16 / 16 passed |
| Acceptance / regression suite (`php tests/acceptance.php`, throw-away DB, Meta and n8n test doubles, no real WhatsApp messages). Includes permission tests 16, 43 and 51, n8n protection test 49 and contract test 20 | **51 / 51 tests, 729 checks passed** |
| Manual tests 4, 9, 10, 13 (real Meta / phone) | Unchanged by this work; repeat once after go-live as usual |

## Phase 6: Deployment

Before you start:

1. **Back up the production database** (cPanel → phpMyAdmin → Export, or `mysqldump`). Note the current commit on the server: `git rev-parse --short HEAD`.
2. In the server `.env`:
   - `APP_KEY` must be 32+ random characters (needed for encrypted callbacks).
   - **Do not** add `N8N_WORKFLOW_WRITES` or `AI_N8N_CALLBACKS`. Leaving them out keeps everything read-only.
   - Note: once this is deployed, *Channels → Update n8n* stops changing n8n. That is intended.

Deploy:

3. Commit and push the remaining section-9 files (owner's approval).
4. On the server (cPanel Terminal, in the app folder): `git pull origin main`. Alternatively use cPanel → Git Version Control → *Update from Remote*.
5. Apply the database changes, either way:
   - `php database/migrate.php`, which applies any pending migration, including 017–020;
   - or sign in as **Super Admin** → AI Employees → *Set up AI Employees*.

Verify (this sends no WhatsApp messages and changes nothing in n8n):

6. As Super Admin, open **AI Employees**. Check the KPIs, the five departments, the CSR Agent card, *All tasks*, and *Departments → Social Media* (shown as planned).
7. As a manager, check that only their numbers' tasks appear, without input/result text.
8. In n8n, check that the Master workflow is still active and unchanged, and that its executions continue. On the inbox Dashboard, check that the n8n delivery status is still green.
9. When the next real customer message reaches a number in *AI (n8n)* mode, the CSR Agent should show *received → started → response → completed*.

Optional, later, each with approval:

- a new, separate n8n workflow that reports other agents through `/api/n8n/agent-task`;
- adding the `escalate` tool to the CSR AI.

Neither requires editing the Master workflow or Workflow A.

## Rollback

| Level | Steps | Effect |
|---|---|---|
| 1. Hide the feature, keep data | Remove the dashboard by reverting the code: locally run `git revert <section-9 commit> 4ddbc6e`, push, then `git pull` on the server | The old code ignores the AI tables; inbox, WhatsApp and n8n work as before (verified: migration test step 4) |
| 2. Remove the database objects too | After level 1 and a fresh backup, run the rollback files **in this order** in phpMyAdmin → SQL: `020_…_down.sql`, `019_…_down.sql`, `018_…_down.sql`, `017_ai_agents_down.sql` | AI Employees history is deleted; the 32 inbox tables are untouched (verified: migration test step 3) |
| 3. Full restore | Restore the backup from step 1 and `git checkout` the noted commit | Back to the exact pre-deployment state |
