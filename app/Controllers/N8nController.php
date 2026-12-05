<?php
namespace App\Controllers;

use App\Services\{ApiLogService, N8nService};

/**
 * Machine endpoint for n8n:  POST /api/n8n/reply
 * Authenticated by the shared X-Awan-Signature Header Auth credential, not by a browser session or CSRF token.
 * The reply is validated and sent by N8nService::processReply() through the normal WhatsApp sender.
 */
class N8nController
{
    private const MAX_BODY = 65536;

    public function reply(): void
    {
        if (strlen(N8nService::secret()) < 16) {
            json_out(['ok' => false, 'error' => 'n8n integration is not configured on this server'], 503);
        }

        $raw = (string)file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($raw) > self::MAX_BODY) json_out(['ok' => false, 'error' => 'Payload too large'], 413);

        $sig = $_SERVER['HTTP_X_AWAN_SIGNATURE'] ?? null;
        if (!N8nService::verify($sig)) {
            if (!rate_limit('n8n-bad:' . client_ip(), 30, 60, $wait)) too_many_requests($wait); // hammering with bad signatures
            log_error('n8n reply rejected: invalid or missing X-Awan-Signature');
            ApiLogService::record('in', 'POST', 'api/n8n/reply', 401, null, 'Rejected: invalid or missing X-Awan-Signature');
            json_out(['ok' => false, 'error' => 'Invalid signature'], 401);
        }

        $in = json_decode($raw, true);
        if (!is_array($in)) json_out(['ok' => false, 'error' => 'Body must be a JSON object'], 400);

        [$code, $body] = N8nService::processReply($in);
        ApiLogService::record('in', 'POST', 'api/n8n/reply', $code, null, $code >= 400 ? (string)($body['error'] ?? '') : null);
        json_out($body, $code);
    }
}
