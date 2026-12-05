# Acceptance testing

## Automated suite

    php tests/acceptance.php            # all 22 tests
    php tests/acceptance.php --only=15  # selected tests; add -v to list every check
    php tests/acceptance.php --only=20,21,22 # n8n outbox and reply integration

It creates a throw-away database (`<DB_NAME>_acceptance`), runs the real migrations, starts the real app and a
rule-enforcing **test double of Meta's Graph API** (`tests/mock_graph.php`) on 127.0.0.1, drives the app over HTTP
(login, CSRF, signed webhooks, uploads) and removes everything afterwards. It never touches your real database, `.env`
or Meta. Development machines only (`APP_ENV=testing` is refused by `bin/preflight.php`).

The doubles enforce: token <-> phone-number binding (a channel mix-up is a 401), approved templates only,
media ids belong to the sending number, the 24-hour rule (error 131047), and n8n event delivery/reply authentication
and duplicate handling. See [N8N.md](./N8N.md) for the n8n event contract and deployment steps.

## What only a live check can prove (do these once on the real server)

| Test | Live check |
|------|-----------|
| 4  | Meta App > WhatsApp > Configuration > Webhook: Callback `https://inbox.maliksolution.com/webhooks/whatsapp.php` + your `WEBHOOK_VERIFY_TOKEN` > **Verify and save** succeeds. Subscribe to `messages`. |
| 5-7 | From two real phones, message Number 1 and Number 2; both appear in the inbox under the right number. |
| 9  | Reply from the inbox; the phone that wrote to Number 2 receives it from Number 2's display number. |
| 10 | Double/blue ticks in the inbox follow the handset (sent > delivered > read). |
| 13 | Send a photo and a PDF from the phone and from the inbox; both arrive and open. |
| 15 | Wait 24 h (or use an old chat): free text is blocked, an approved template sends. |

Record the date and result of each in your deployment notes.
