<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ESolution\WhatsApp\Jobs\SendMessageJob;
use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappBroadcast, WhatsappBroadcastRecipient, WhatsappMessage};
use ESolution\WhatsApp\Testing\WhatsAppFake;
use ESolution\WhatsApp\Tests\TestCase;
use Illuminate\Support\Facades\Queue;

class StuckBroadcastSweepTest extends TestCase
{
    private WhatsappBroadcast $broadcast;

    protected function setUp(): void
    {
        parent::setUp();
        $acc = WhatsappAccount::factory()->create();
        $this->broadcast = WhatsappBroadcast::create(['whatsapp_account_id' => $acc->id, 'name' => 'b', 'type' => 'text', 'payload' => ['body' => 'promo'], 'status' => 'finished', 'chunk_size' => 10, 'rate_per_min' => 60]);
    }

    /** The state a worker crash between claim commit and dispatch leaves behind. */
    private function stuck(string $to = '628100', int $minutesAgo = 31, ?int $broadcastId = null): WhatsappMessage
    {
        $bid = $broadcastId ?? $this->broadcast->id;
        WhatsappBroadcastRecipient::create(['whatsapp_broadcast_id' => $bid, 'to' => $to, 'status' => 'queued']);
        $msg = WhatsappMessage::create(['whatsapp_account_id' => $this->broadcast->whatsapp_account_id, 'to' => $to, 'type' => 'text', 'payload' => ['body' => 'promo', 'broadcast_id' => $bid], 'status' => 'queued']);
        WhatsappMessage::whereKey($msg->id)->toBase()->update(['updated_at' => now()->subMinutes($minutesAgo)]);

        return $msg->fresh();
    }

    public function test_stuck_broadcast_message_is_redispatched_once_per_threshold(): void
    {
        Queue::fake();
        $msg = $this->stuck();

        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        Queue::assertPushed(SendMessageJob::class, fn ($job) => $job->messageId === $msg->id);

        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        Queue::assertPushed(SendMessageJob::class, 1); // claim moved updated_at: not picked again yet
    }

    public function test_fresh_non_broadcast_and_disabled_are_left_alone(): void
    {
        Queue::fake();
        $this->stuck('628200', 5);
        $old = WhatsappMessage::create(['to' => '628300', 'type' => 'text', 'payload' => ['body' => 'direct'], 'status' => 'queued']);
        WhatsappMessage::whereKey($old->id)->toBase()->update(['updated_at' => now()->subHour()]);

        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        Queue::assertNotPushed(SendMessageJob::class);

        $this->stuck('628400', 30);
        config(['whatsapp.broadcast.stuck_after_minutes' => 0]);
        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        Queue::assertNotPushed(SendMessageJob::class);
    }

    public function test_concurrent_sweeper_that_claimed_first_wins(): void
    {
        Queue::fake();
        $this->stuck();
        // Another broadcast-run claims the row right after this one read it.
        WhatsappMessage::retrieved(fn ($m) => WhatsappMessage::whereKey($m->id)->toBase()->update(['updated_at' => now()->addSecond()]));

        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        Queue::assertNotPushed(SendMessageJob::class);
    }

    public function test_no_double_send_when_original_job_eventually_runs(): void
    {
        $fake = WhatsAppFake::fake();
        Queue::fake();
        $msg = $this->stuck('628500');

        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        $redispatched = Queue::pushed(SendMessageJob::class)->first();

        // The original (delayed, not lost) job runs first, then the sweeper's copy.
        app()->call([new SendMessageJob($msg->id), 'handle']);
        app()->call([$redispatched, 'handle']);

        $fake->assertSentCount(1)->assertMessageSent('628500');
        $this->assertSame('sent', $msg->fresh()->status);
        $this->assertSame('sent', WhatsappBroadcastRecipient::where('to', '628500')->value('status'));
    }

    public function test_id_option_limits_sweep_to_that_broadcast(): void
    {
        Queue::fake();
        $other = WhatsappBroadcast::create(['whatsapp_account_id' => $this->broadcast->whatsapp_account_id, 'name' => 'o', 'type' => 'text', 'payload' => ['body' => 'x'], 'status' => 'finished', 'chunk_size' => 10, 'rate_per_min' => 60]);
        $mine = $this->stuck('628600', 40);
        $this->stuck('628700', 40, $other->id);

        $this->artisan('whatsapp:broadcast-run', ['--id' => (string) $this->broadcast->id])->assertSuccessful();

        Queue::assertPushed(SendMessageJob::class, 1);
        Queue::assertPushed(SendMessageJob::class, fn ($job) => $job->messageId === $mine->id);
    }

    public function test_default_threshold_is_30_minutes(): void
    {
        Queue::fake();
        $this->stuck('628800', 20);
        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        Queue::assertNotPushed(SendMessageJob::class);

        $this->stuck('628900', 31);
        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        Queue::assertPushed(SendMessageJob::class, 1);
    }

    public function test_send_job_skips_messages_not_in_a_sendable_status(): void
    {
        $fake = WhatsAppFake::fake();
        foreach (['sending', 'sent', 'delivered', 'failed'] as $status) {
            $msg = WhatsappMessage::factory()->create(['status' => $status]);
            app()->call([new SendMessageJob($msg->id), 'handle']);
            $this->assertSame($status, $msg->fresh()->status);
        }
        $fake->assertNothingSent();
    }
}
