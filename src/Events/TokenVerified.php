<?php

namespace ESolution\WhatsApp\Events;

use ESolution\WhatsApp\Models\WhatsappToken;
use Illuminate\Foundation\Events\Dispatchable;

/** An inbound WhatsApp message verified (consumed) a token. Filter by `$event->token->type` (otp, voucher, ...). */
class TokenVerified
{
    use Dispatchable;

    public function __construct(public readonly WhatsappToken $token) {}
}
