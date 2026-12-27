<?php

namespace ESolution\WhatsApp\Notifications;

/**
 * What a notification's toWhatsApp($notifiable) returns: a text or an approved template.
 * Note: PHP class names are case-insensitive, so alias it when you also import the
 * ESolution\WhatsApp\Models\WhatsappMessage model.
 */
final class WhatsAppMessage
{
    /** @param  array<string, mixed>  $payload  SendMessageJob payload for $type */
    private function __construct(
        public readonly string $type,
        public readonly array $payload,
        public ?int $accountId = null,
        public ?string $tenant = null,
    ) {}

    public static function text(string $body, bool $previewUrl = false): self
    {
        if (trim($body) === '' || mb_strlen($body) > 4096) {
            throw new \InvalidArgumentException('WhatsApp text body must be 1..4096 characters.');
        }

        return new self('text', ['body' => $body, 'preview_url' => $previewUrl]);
    }

    /** @param  array<int, array<string, mixed>>  $components  Meta template components (header/body/button parameters) */
    public static function template(string $name, string $language = 'id', array $components = []): self
    {
        if (! preg_match('/^[a-z0-9_]{1,512}$/', $name) || ! preg_match('/^[A-Za-z]{2,3}(_[A-Za-z]{2,4})?$/', $language)) {
            throw new \InvalidArgumentException('Invalid WhatsApp template name or language code.');
        }

        return new self('template', ['name' => $name, 'language' => $language, 'components' => array_values($components)]);
    }

    /** Send for this tenant (wins over TenantResolver::current() and the notifiable's own tenant). */
    public function tenant(?string $tenant): self
    {
        $this->tenant = $tenant;

        return $this;
    }

    /** Send from this whatsapp_accounts id (must belong to the resolved tenant; without a tenant: an unowned account). */
    public function account(?int $id): self
    {
        $this->accountId = $id;

        return $this;
    }
}
