<?php

namespace ESolution\WhatsApp\Exceptions;

use RuntimeException;

/** A non-2xx Graph API answer. Same message as before ("WA send failed: <body>"), plus the HTTP status. */
class WhatsAppApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message, $status);
    }

    /** 4xx except 429: the request itself is wrong (number, template, permissions); retrying cannot help. */
    public function isPermanent(): bool
    {
        return $this->status >= 400 && $this->status < 500 && $this->status !== 429;
    }
}
