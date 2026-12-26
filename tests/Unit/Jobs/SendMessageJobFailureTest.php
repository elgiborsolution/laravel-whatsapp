<?php

namespace ESolution\WhatsApp\Tests\Unit\Jobs;

use ESolution\WhatsApp\Jobs\SendMessageJob;
use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappMessage};
use ESolution\WhatsApp\Tests\TestCase;
use Illuminate\Support\Facades\Http;

class SendMessageJobFailureTest extends TestCase
{
    private function message(): WhatsappMessage
    {
        $acc = WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN1', 'access_token' => 't']);

        return WhatsappMessage::create(['whatsapp_account_id' => $acc->id, 'to' => '628', 'type' => 'text', 'payload' => ['body' => 'x'], 'status' => 'queued']);
    }

    public function test_provider_failure_is_recorded_and_rethrown_for_retry(): void
    {
        Http::fake(['*' => Http::response(['error' => ['message' => 'bad token', 'code' => 190]], 401)]);
        $msg = $this->message();

        try {
            app()->call([new SendMessageJob($msg->id), 'handle']);
            $this->fail('expected the failure to be rethrown so the queue retries');
        } catch (\RuntimeException) {
        }

        $msg->refresh();
        $this->assertSame('retrying', $msg->status);
        $this->assertSame('190', $msg->error_code);
        $this->assertSame('bad token', $msg->error_title);
        $this->assertStringContainsString('bad token', $msg->error_details);
    }

    public function test_account_resolution_failure_after_claim_does_not_strand_message_in_sending(): void
    {
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.R']]])]);
        $msg = WhatsappMessage::create(['whatsapp_account_id' => null, 'to' => '628', 'type' => 'text', 'payload' => ['body' => 'x'], 'status' => 'queued']);

        try {
            app()->call([new SendMessageJob($msg->id), 'handle']); // no account at all: resolve() throws
            $this->fail('expected rethrow');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }
        $this->assertSame('retrying', $msg->fresh()->status);
        Http::assertNothingSent();

        // The queue's retry can claim it again once an account exists.
        WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN1', 'access_token' => 't']);
        app()->call([new SendMessageJob($msg->id), 'handle']);
        $this->assertSame('sent', $msg->fresh()->status);
    }

    public function test_final_failure_marks_message_failed(): void
    {
        $msg = $this->message();
        (new SendMessageJob($msg->id))->failed(new \RuntimeException('boom'));

        $msg->refresh();
        $this->assertSame('failed', $msg->status);
        $this->assertSame('boom', $msg->error_details);
    }
}
