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
not paused, and not assigned to a human. Human agent messages may be forwarded as `message.sent_by_agent`.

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
WhatsApp 24-hour window and are refused while a human is assigned or AI is paused.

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
