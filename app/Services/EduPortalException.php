<?php
namespace App\Services;

/** An EduPortal API call failed. The message is safe to show to a user: it never contains the API key. */
class EduPortalException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,          // HTTP status; null = no HTTP answer (network failure)
        public readonly ?string $errorCode = null,    // EduPortal's error_code, e.g. INVALID_CREDENTIALS, RATE_LIMIT_EXCEEDED
        public readonly ?string $requestId = null,    // quote this to EduPortal support
        public readonly array $errors = [],           // field => reason (422)
        public readonly ?int $retryAfter = null,      // seconds, from Retry-After (429)
        public readonly bool $temporary = false,      // true = worth trying again later (network, 429, 5xx)
    ) { parent::__construct($message); }

    public function isAuth(): bool { return in_array($this->status, [401, 403], true); }
    public function isRateLimit(): bool { return $this->status === 429; }
}
