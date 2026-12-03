<?php
namespace App\Services;

use RuntimeException;

/**
 * An error returned by (or while talking to) the WhatsApp Cloud / Graph API.
 * getMessage() is already a human-readable, actionable sentence suitable for showing to an agent.
 */
class MetaApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $metaCode = null,
        public readonly ?int $subcode = null,
        public readonly ?int $httpStatus = null,
        public readonly ?string $traceId = null,
        public readonly bool $temporary = false,
    ) {
        parent::__construct($message, (int)($metaCode ?? 0));
    }

    /** Meta error codes that mean "slow down / try again shortly" and are safe to retry. */
    public const RATE_LIMIT_CODES = [4, 17, 32, 613, 80007, 130429, 131056];
    /** Temporary server-side problems. */
    public const TEMPORARY_CODES = [1, 2];

    /** Translate Meta's error into plain language. $metaMessage / $details are Meta's own words, kept as a fallback. */
    public static function explain(?int $code, string $metaMessage, string $details = ''): string
    {
        $map = [
            0      => 'Your WhatsApp access token is invalid or has expired. Ask a Super Admin to replace it under WhatsApp Channels.',
            190    => 'The access token has expired or was revoked. Generate a new system-user token in Meta Business Manager and update the channel.',
            10     => 'The access token lacks permission for this action (needs whatsapp_business_messaging / whatsapp_business_management).',
            200    => 'The access token lacks permission for this action. Check the system user has access to this WhatsApp Business Account.',
            100    => 'Meta rejected a parameter of the request.',
            33     => 'The Phone Number ID or object does not exist, or the token cannot access it.',
            368    => 'WhatsApp has temporarily blocked this account for policy violations.',
            130429 => 'Sending too fast for this number (throughput limit). Wait a moment and try again.',
            131056 => 'Too many messages to this same customer in a short time. Wait a moment and try again.',
            80007  => 'The WhatsApp Business Account hit its API rate limit. Try again in a few minutes.',
            131000 => 'WhatsApp had an internal problem. Please try again.',
            131005 => 'The access token is not allowed to send from this number.',
            131008 => 'The request is missing a required parameter.',
            131009 => 'A parameter has an invalid value.',
            131016 => 'WhatsApp service is temporarily unavailable. Try again shortly.',
            131021 => 'The recipient cannot be the same as the sending number.',
            131026 => 'The message could not be delivered: the customer may not have WhatsApp, may have not accepted the latest terms, or is using an unsupported app version.',
            131030 => 'The recipient number is not in the allowed list. While the app is in test mode, add the customer number under API Setup → recipients.',
            131031 => 'This WhatsApp Business account is locked. Check the account in Meta Business Manager.',
            131042 => 'Message failed because of a billing/payment problem on the WhatsApp Business Account.',
            131045 => 'This phone number is not registered with the Cloud API (or its certificate is missing). Register the number in Meta Business Manager.',
            131047 => 'The 24-hour customer service window is closed. Send an approved message template instead.',
            131048 => 'Spam rate limit hit: too many recent messages from this number were blocked or reported.',
            131049 => 'WhatsApp did not deliver this marketing message to keep the customer experience healthy (per-user marketing limit). Try again later.',
            131051 => 'This message type is not supported by WhatsApp.',
            131052 => 'The customer’s media could not be downloaded.',
            131053 => 'The media could not be uploaded or has an unsupported format/size.',
            131057 => 'The WhatsApp Business account is in maintenance mode. Try again later.',
            132000 => 'The number of template variables does not match the template.',
            132001 => 'This template does not exist in this language (check name and language, and that it is approved).',
            132005 => 'The translated template text is too long.',
            132007 => 'The template content violates a WhatsApp policy.',
            132012 => 'A template variable has the wrong format (variables cannot contain new lines, tabs or 4+ spaces in a row).',
            132015 => 'This template is paused because of low quality. Choose another template or wait until it is reinstated.',
            132016 => 'This template has been disabled for low quality.',
            133004 => 'The phone number is temporarily unavailable on the Cloud API.',
            133010 => 'This phone number is not registered on WhatsApp Cloud API.',
            135000 => 'Meta rejected the request: invalid parameters.',
        ];
        $text = $map[$code ?? -1] ?? null;
        $detail = trim($details !== '' ? $details : $metaMessage);
        if ($text === null) return $detail !== '' ? $detail : 'WhatsApp rejected the request.';
        // For generic parameter errors Meta's own detail is the useful part.
        if (in_array($code, [100, 131008, 131009, 135000], true) && $detail !== '') return "$text $detail";
        return $text;
    }
}
