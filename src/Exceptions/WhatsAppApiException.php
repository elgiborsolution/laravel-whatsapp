<?php

namespace ESolution\WhatsApp\Exceptions;

use RuntimeException;

/** A non-2xx Graph API answer. Same message as before ("WA send failed: <body>"), plus the HTTP status and Meta's error.code. */
class WhatsAppApiException extends RuntimeException
{
    /**
     * Meta error codes worth retrying although Meta answers them with HTTP 400: throttling (4, 80007, 130429, 131048,
     * 131056), temporary errors (1, 2, 131000, 131016, 133004) and an invalid/expired token (190, a credentials outage
     * the app must fix; retrying with backoff keeps the messages instead of dropping them).
     */
    public const TRANSIENT_META_CODES = [1, 2, 4, 190, 80007, 130429, 131000, 131016, 131048, 131056, 133004];

    public function __construct(string $message, public readonly int $status, public readonly ?int $metaCode = null)
    {
        parent::__construct($message, $status);
    }

    /** 5xx, 429, 401/403 (credentials) and the Meta codes above: retry. Any other answer: the request itself is wrong. */
    public function isTransient(): bool
    {
        return $this->status >= 500 || in_array($this->status, [401, 403, 429], true)
            || in_array($this->metaCode, self::TRANSIENT_META_CODES, true);
    }
}
