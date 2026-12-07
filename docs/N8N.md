# n8n integration

The PHP inbox publishes eligible WhatsApp messages to the n8n Production Webhook and accepts AI replies at
`POST /api/n8n/reply`. The webhook body contract is versioned (`contract_version: 1`); the same `event_id` and body
are used on every outbox retry.

## Credentials and environment

Set these on the PHP server (not in source control or browser-visible configuration):

```ini
N8N_WEBHOOK_URL=https://your-n8n-host/webhook/your-production-id
N8N_WEBHOOK_SECRET=<the value configured in n8n Header Auth>
```

In n8n, use a Header Auth credential with the header name `X-Awan-Signature` and the same secret value. Use that
credential on the Production Webhook and on the HTTP Request node that calls the PHP reply endpoint. PHP compares
the header value in constant time. Serve both endpoints over HTTPS; the shared secret is never included in the
event JSON or application logs. Do not copy a production secret into `.env.example`.

## Event contract

The `message.received` event is queued for non-empty inbound text messages when the channel is in AI mode, active,
not paused (assigning an agent is routing only and does not pause the AI; an explicit **Take over**, or an agent's own reply, does). Human agent messages may be forwarded as `message.sent_by_agent`.

Common fields:

```json
{
  "contract_version": 1,
  "event_id": "stable UUID for this event",
  "event_type": "message.received",
  "occurred_at": "ISO-8601 timestamp",
  "conversation_id": 12,
  "contact_id": 34,
  "channel_id": 2,
  "phone": "923001234567",
  "memory_key": "cust-v2-923001234567",
  "contact_name": "Customer",
  "message": {
    "id": 56,
    "wamid": "wamid...",
    "type": "text",
    "text": "Customer message",
    "timestamp": "ISO-8601 timestamp"
  }
}
```

`message.sent_by_agent` additionally includes `agent: { "id": 5, "name": "Agent" }`.

## Sending a reply

After producing an answer, n8n POSTs JSON to the public application URL plus `/api/n8n/reply`, using the Header Auth
credential above:

```json
{
  "reply_id": "stable-id-for-this-answer",
  "conversation_id": 12,
  "contact_id": 34,
  "channel_id": 2,
  "phone": "923001234567",
  "text": "The answer to send"
}
```

Keep the same `reply_id` when retrying the same request. Successful duplicates return the original result without
sending again; reusing the ID with different data is rejected. A failed send is not repeated with the same ID because
its outcome may be ambiguous; investigate before submitting a genuinely new reply ID. Replies are subject to the
WhatsApp 24-hour window and are refused while the AI is paused (Take over / agent reply) or the channel is not in AI mode. Assignment alone never blocks them (`assigned_to_human` is no longer returned). **Resume AI** releases a takeover.

**Global AI switch.** Automation Settings has an "AI auto-reply" card (setting `ai_auto_reply_enabled`, default on). Turning it off stops AI auto-replies for every chat: inbound events are not queued for n8n, queued ones are skipped, and `/api/n8n/reply` answers 409 with reason `ai_switched_off`. Turning it on resumes AI for all chats in AI mode, except chats where an agent clicked Take over (those stay paused until Resume AI). Messages received while the switch was off are not replayed. Rules mode (keyword, welcome, away) is unaffected. Both changes are audit-logged (`automation.ai_switch`).

## Local test and deployment

The acceptance suite includes an n8n test double and checks both event types, delivery/retry identity, reply
authentication, and duplicate protection:

```powershell
php tests/acceptance.php --only=20,21,22
```

For deployment, back up the database, set both environment variables, apply the new `012_n8n_integration.php` schema
migration through the normal deployment process, then deploy the PHP code. Schedule
`php cron/process_webhooks.php` at least once per minute to retry outbox failures. Confirm that the Production
Webhook is active, then switch only the intended WhatsApp channel to **AI (n8n)** in Channels. Keep other channels
on their existing mode unless you intend to change their behavior.

This implementation does not execute migrations or alter production configuration; apply the migration explicitly as a
separate deployment step.

## Channels page: n8n connection (optional)

Set `N8N_API_URL` (https) and `N8N_API_KEY` (n8n → Settings → n8n API) on the PHP server. The Channels page then lists the n8n workflows that
contain WhatsApp nodes, the Phone Number ID each uses and the credential name (n8n never reveals a token), and marks whether each ID matches an
inbox channel. **Update n8n** replaces the chosen old ID with the channel's Phone Number ID in the ticked workflows and can push the channel's access
token to the n8n WhatsApp credential (`PATCH /credentials/{id}`; if your n8n version has no such endpoint, update the token in n8n by hand).
Safeguards: every workflow is backed up to `storage/n8n-backups/` first; a workflow that is **active and has an enabled WhatsApp Trigger** is refused
(saving it would make n8n re-register itself as the Meta callback); n8n rejecting a change leaves it untouched; the sync is audit-logged without secrets.
Requires the `credentials.manage` permission.

## Additive `lead` field (EduPortal leads)

For contacts that were imported as an EduPortal lead, the `message.received` body also contains `lead`: `{source, source_label, external_lead_id, lead_status, agent_profile, knowledge_key, knowledge, language, languages, details, automation}`. It is omitted for every other contact, so existing workflows are unaffected. See docs/EDUPORTAL.md (Phase 8).

## Optional event: `lead.created` (EduPortal leads)

Off by default (AI automation page → "Also send a lead.created event to n8n", setting `lead_ai_forward_n8n`). When on, and only when the number runs in **AI mode**, a genuinely new EduPortal lead queues ONE `lead.created` event through the normal outbox (same URL, headers, signature, retries) right after the lead's first approved template message opened the conversation. Historical leads, imports, syncs and updates never produce it; the event id is deterministic per lead, so it can never be sent twice.

Body = the usual envelope (`contract_version`, `event_id`, `event_type`, `occurred_at`) + `conversation_id`, `contact_id`, `channel_id`, `phone`, `memory_key`, `contact_name`, and `lead` (same object as on `message.received`: `agent_profile`, `knowledge_key`, `knowledge`, `language`, `details`, …).

Your n8n workflow must handle `lead.created` (e.g. store the lead context under `memory_key`; do not reply to it — the customer has only received the template). A workflow that does not know the event may fail on it, which is why it is opt-in.
