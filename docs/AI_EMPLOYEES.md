# AI Employees: architecture, database and security

This document explains how the AI Employees dashboard fits into the existing inbox. It reuses the inbox's own conventions; there is no new framework.

## 1. How it fits the existing architecture

| Area | Existing convention | How AI Employees uses it |
|---|---|---|
| MVC | `routes/web.php` → `App\Controllers\*` → `view()` (extract + require) | `AiAgentController`, views in `resources/views/ai/` |
| Data | PDO through `db()`, prepared statements only | `AiAgentService` owns employee/task SQL |
| Migrations | `database/migrations/NNN_*.php` returns `function (PDO $pdo)`, tracked in `migrations`, idempotent (`IF NOT EXISTS`, `INSERT IGNORE`, column checks) | 017–020 below. Each has a rollback file in `database/rollback/`. There is also a browser installer (*Set up AI Employees*) for cPanel without a terminal |
| Auth | Session login; `role_permissions` table; route middleware `$perm('a\|b')` (any-of) | Existing keys only: viewing needs `reports.view\|automation.manage`, changing needs `automation.manage`, the installer needs `automation.manage\|system.manage` |
| CSRF | Global for every POST; machine endpoints are exempt and use Header Auth instead | `/api/n8n/agent-task` is added to that exemption list, next to `/api/n8n/reply` and `/api/n8n/action` |
| Layout | Sidebar in `layout/header.php`; `ep-*` / `int-*` page components | *Workspace → AI Employees*; same hero, KPI cards and card styles |
| n8n | Outbox (`n8n_outbox`) → `message.received`; n8n answers on `/api/n8n/reply`; tools on `/api/n8n/action`; `X-Awan-Signature` = `N8N_WEBHOOK_SECRET` (`hash_equals`), 1 MB body limit, rate limit on bad signatures, `api_logs` record | The inbox's own steps (enqueue, deliver, reply, escalate) are recorded as hooks. Other n8n agents report through `POST /api/n8n/agent-task` with the same Header Auth |
| Encryption | `EncryptionService`: AES-256-GCM with a key derived from `APP_KEY` | Approval callback URLs (`ai_agents.callback_enc`) |

Hooks never throw. They do nothing until the tables exist, so deploying the code before running the migrations is safe.

## 2. Database (minimal tables)

| Table | Purpose | Key columns |
|---|---|---|
| `ai_agents` (017, 018, 020) | The AI employees | `slug` (agent ID used by n8n, unique) · `name, role, department, responsibilities, icon, color` · `model, platform` · `source` (binds the built-in agents `n8n_reply`, `rules` and `lead_followup`) · `status` (`active / paused / planned`) · `workflow_url` · `callback_enc` (encrypted) · `last_seen_at` |
| `ai_agent_tasks` (017, 018) | Agent tasks | `agent_id` · `external_id` (unique per agent, so repeat reports update the same task) · `parent_task_id` (delegation) · `status` (`queued, running, needs_approval, completed, failed, cancelled`) · `progress` (NULL = none reported) · `conversation_id` · `input_summary, output, error` (redacted) · decision fields · `created/started/finished_at, duration_ms` |
| `ai_agent_events` (017, 018) | Agent activity log | `agent_id, task_id, to_agent_id` · `kind` (`received, started, response, approval_requested, completed, escalated, error, cancelled, handoff, approval, log, status`) · `status` (execution status at that moment) · `message` (redacted) · `created_at` |
| `ai_agent_task_refs` (020) | Agent execution references | `task_id` · `system` (`n8n_execution, n8n_workflow, n8n_event, n8n_reply, inbox_message, whatsapp_message, lead_followup, external`) · `ref` · unique `(task_id, system, ref)` |
| `ai_departments` (019) | Departments | `slug, name, requires` (an integration that must exist before its agents can be activated) |
| `social_accounts`, `social_posts` (019) | The future Social Media department | Empty in this phase; see `SOCIAL_MEDIA_DEPARTMENT.md` |

Relations: tasks, events and refs belong to an agent or a task and are deleted with it (`ON DELETE CASCADE`). Built-in agents cannot be deleted.

### Phase 1 Command Center limitation

The Command Center is a browser-side Phase 1 draft interface. It stores the
latest text or voice-input draft metadata in this browser's `localStorage`.
Voice audio remains a local preview only and is not uploaded or persisted by
the application.

The existing `ai_agent_tasks` table is an execution-task store for agents that
already report through n8n or built-in automation. It is not reused for
Command Center drafts because a draft has no real agent, execution, status
transition or result. No API endpoint is added in this phase. A future AI Task
Orchestrator must define and implement the server-side submission contract
before drafts can become real tasks.

## 3. Secrets: where they live and where they never go

| Secret | Stored | Never appears in |
|---|---|---|
| `N8N_WEBHOOK_SECRET` (Header Auth) | `.env` only | HTML, JS, API responses, logs. The page shows the placeholder `<N8N_WEBHOOK_SECRET>`; a Super Admin can reveal it on the n8n page only on request |
| Claude, OpenAI or other model API keys | **In n8n's own credentials.** The inbox never needs them: the model runs inside n8n. If one is ever put in `.env` (`ANTHROPIC_API_KEY`, `CLAUDE_API_KEY`, `OPENAI_API_KEY`, `N8N_API_KEY`), its value is redacted automatically | Anywhere in the inbox |
| Approval callback URL (n8n webhook; anyone with it can trigger the workflow) | `ai_agents.callback_enc`, AES-256-GCM. The plain `callback_url` column is always NULL | HTML, JS and JSON: the edit form only knows *saved / not saved*. It is decrypted server-side only to send the decision, and only to the n8n host |
| Meta tokens, App secret, EduPortal keys | Existing encrypted credentials / `.env` | Unchanged |

Defence in depth: `redact_secrets()` runs on everything AI Employees stores or logs. That covers task title, input, output and error, every activity message, execution references, `log_error()` and `api_logs`. It removes:

- the configured secret values listed above;
- `key=value` / `"key": value` forms of `token`, `secret`, `password`, `authorization`, `api_key`, `x-api-key` and `x-awan-signature`;
- Bearer tokens;
- Claude `sk-ant-…` keys;
- OpenAI `sk-…` keys;
- JWTs;
- Meta `EA…` tokens;
- EduPortal keys.

API responses return ids, statuses and validation errors only, never configuration. `api_logs` stores the endpoint without its query string, plus the redacted error.

## 4. n8n contract for AI agents

`POST /api/n8n/agent-task` with header `X-Awan-Signature: <N8N_WEBHOOK_SECRET>`:

```json
{ "agent": "content-planner", "external_id": "{{$execution.id}}", "execution_id": "{{$execution.id}}", "workflow_id": "{{$workflow.id}}",
  "title": "Plan next week", "status": "running", "progress": 40 }
```

- Send `status` updates with the same `external_id`.
- `"output"` records the result. `"status": "needs_approval"` waits for a person.
- `"parent": {"agent", "external_id"}` records delegation.
- `"action": "get"` reads the decision. `"action": "log"` adds activity (`"event": "response" | "escalated" | "error"`, and `"to_agent"` for a hand-off).
- `"action": "heartbeat"` marks the agent as alive.
- A paused agent gets 409 `paused`; a planned agent gets 409 `planned`.

`POST /api/n8n/action` with `{"action": "escalate", "params": {"conversation_id", "reason"}}` hands a WhatsApp chat to a human.

## 5. Existing n8n workflows are protected (read-only by default)

| Rule | How it is enforced |
|---|---|
| Never edit, re-save, deactivate, reactivate or rename the active **Master** workflow; never edit **Workflow A**; never reactivate **Workflow B** | `N8nApiService::protection()` refuses every ACTIVE workflow and every workflow named in `N8N_PROTECTED_WORKFLOWS`. Defaults: *Master AI Automation*, *Awan Solutions - WhatsApp Automation*, *Unified Inbox CSR Integration*. The app has no code that activates, deactivates, renames or creates workflows. The protection is checked again right before saving, and the save is refused if the workflow changed in n8n in the meantime |
| Dashboard read-only towards n8n | Workflow and credential writes are **off** unless the server's `.env` sets `N8N_WORKFLOW_WRITES=true`. Even then protected and active workflows are refused, and a credential used by any of them is never updated. Reading workflows (the Channels → n8n overview) stays available |
| No unexpected workflow runs | AI Employees approval callbacks are **off** unless `AI_N8N_CALLBACKS=true`. A callback can never point at the inbox's main Inbox → n8n webhook. Decisions are always stored, and n8n can read them with `"action": "get"` |
| Meta webhook configuration, WhatsApp media code | Unchanged (`public/webhooks/whatsapp.php` is the only Meta receiver) |
| Inbox → n8n event contract | Unchanged. `message.received` still carries the contract v1 fields only; AI Employees only *records* what happens |
| No duplicate receivers | `/api/n8n/agent-task` is a new inbound endpoint for agent *reports*; it does not receive Meta or customer messages |
| No WhatsApp messages from the dashboard | Viewing, approving, pausing and editing send nothing. Test 49 checks the Graph API mock, the n8n webhook, the n8n API and the outbox |
| Production data | Migrations 017–020 only create or alter the AI Employees tables. Nothing in the inbox's own tables is modified |

## 6. Permissions

Everything goes through the existing session login, the `role_permissions` middleware (`$perm(...)` on each route) and the global CSRF check. No new permission keys are added.

| Who (default roles) | Can |
|---|---|
| Agent | Nothing. AI Employees is not in their menu, and its pages and JSON return 403 |
| Manager (`reports.view`) | View the dashboard, departments, task list, agent pages and task status/timeline, **only for the WhatsApp numbers granted to them** (same rule as the inbox, `allowed_channel_ids`). A task on another number returns "not found". They do not see input, result, error text, execution references, decision notes or raw activity messages (they see the event type and task title instead), and they do not see the n8n wiring (agent API, callback) or the manage buttons |
| Admin (`automation.manage`) | Everything above with full execution details, plus hire, edit, pause, delete and approve/reject (audit-logged) |
| Super Admin (`system.manage`) | Also the database installer (*Set up AI Employees*, migrations 017–020) |
| n8n (machine) | Only `/api/n8n/agent-task` and `/api/n8n/action` with `X-Awan-Signature` |

There is no n8n management from the dashboard. The Channels → n8n overview needs `credentials.manage` and is read-only by default (section 5).

## 7. Verified by

`php tests/acceptance.php` uses a throw-away database. Tests 46–51 cover AI Employees, the Social Media department, execution references, secret handling, n8n workflow protection, the search/filter UI and permissions. Test 17 already guards the inbox's general credential exposure.
