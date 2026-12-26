<?php

namespace ESolution\WhatsApp\Database\Factories;

use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappMessage};
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<WhatsappMessage> */
class WhatsappMessageFactory extends Factory
{
    protected $model = WhatsappMessage::class;

    public function definition(): array
    {
        return [
            'whatsapp_account_id' => WhatsappAccount::factory(),
            'to' => '62812' . random_int(10000000, 99999999),
            'type' => 'text',
            'payload' => ['body' => 'Hello from tests'],
            'status' => 'queued',
        ];
    }

    /** Already accepted by Meta (has a wamid), so status webhooks can target it. */
    public function sent(): static
    {
        return $this->state(fn () => ['status' => 'sent', 'wa_message_id' => 'wamid.' . Str::random(48), 'sent_at' => now()]);
    }
}
