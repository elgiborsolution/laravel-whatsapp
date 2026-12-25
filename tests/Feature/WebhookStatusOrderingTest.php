<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ESolution\WhatsApp\Tests\TestCase;
use ESolution\WhatsApp\Models\WhatsappMessage;

class WebhookStatusOrderingTest extends TestCase
{
    private function postStatus(string $waId, string $status, int $timestamp): void
    {
        $this->postWebhook([
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => 'WABA_ID',
                'changes' => [[
                    'value' => [
                        'messaging_product' => 'whatsapp',
                        'metadata' => ['display_phone_number' => '12345', 'phone_number_id' => '67890'],
                        'statuses' => [[
                            'id' => $waId,
                            'status' => $status,
                            'timestamp' => (string) $timestamp,
                            'recipient_id' => '628123456789',
                        ]],
                    ],
                    'field' => 'messages',
                ]],
            ]],
        ])->assertStatus(200);
    }

    public function test_late_sent_webhook_does_not_downgrade_delivered_status()
    {
        $waId = 'wamid.TESTORDER01';
        $deliveredAt = now()->subMinute();

        $m = WhatsappMessage::create([
            'to' => '628123456789',
            'type' => 'text',
            'payload' => [],
            'wa_message_id' => $waId,
            'status' => 'delivered',
            'sent_at' => now()->subMinutes(2),
            'delivered_at' => $deliveredAt,
        ]);

        // Meta replays an out-of-order "sent" after "delivered".
        $this->postStatus($waId, 'sent', now()->subMinutes(2)->timestamp);

        $m->refresh();
        $this->assertSame('delivered', $m->status, 'status must not downgrade to sent');
        $this->assertNotNull($m->delivered_at, 'delivered_at must be preserved');
    }

    public function test_status_still_advances_forward()
    {
        $waId = 'wamid.TESTORDER02';
        WhatsappMessage::create([
            'to' => '628123456789',
            'type' => 'text',
            'payload' => [],
            'wa_message_id' => $waId,
            'status' => 'sent',
            'sent_at' => now()->subMinutes(2),
        ]);

        $this->postStatus($waId, 'delivered', now()->subMinute()->timestamp);

        $m = WhatsappMessage::where('wa_message_id', $waId)->first();
        $this->assertSame('delivered', $m->status);
        $this->assertNotNull($m->delivered_at);
    }
}
