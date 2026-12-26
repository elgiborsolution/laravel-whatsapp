<?php

namespace ESolution\WhatsApp\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;

/** A contact answered a call-permission request (interactive `call_permission_reply`). */
class CallPermissionUpdated
{
    use Dispatchable;

    /**
     * @param  string  $status  approved|declined
     * @param  array<string, mixed>  $raw  the inbound Meta message
     * @param  string|null  $tenantId  tenant of the receiving account (wrap queued work in TenantResolver::runAs())
     */
    public function __construct(
        public readonly string $from,
        public readonly string $status,
        public readonly ?CarbonInterface $expiresAt,
        public readonly ?string $responseSource,
        public readonly ?string $phoneNumberId,
        public readonly ?string $contextMessageId,
        public readonly ?string $templateName,
        public readonly array $raw,
        public readonly ?string $tenantId = null,
    ) {}
}
