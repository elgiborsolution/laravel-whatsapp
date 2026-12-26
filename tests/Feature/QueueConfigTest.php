<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ESolution\WhatsApp\Jobs\{ForwardWebhookJob, SendBroadcastChunkJob, SendMessageJob};
use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappBroadcast, WhatsappBroadcastRecipient};
use ESolution\WhatsApp\Tests\TestCase;
use Illuminate\Support\Facades\Queue;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class QueueConfigTest extends TestCase
{
    protected function queueNameOnly($app): void
    {
        $app['config']->set('whatsapp.queue', 'whatsapp');
    }

    protected function legacyConnectionName($app): void
    {
        $app['config']->set('queue.connections.redis', ['driver' => 'redis']);
        $app['config']->set('whatsapp.queue', 'redis');
    }

    protected function connectionAndQueue($app): void
    {
        $app['config']->set('queue.connections.redis', ['driver' => 'redis']);
        $app['config']->set('whatsapp.queue_connection', 'redis');
        $app['config']->set('whatsapp.queue', 'wa');
    }

    protected function customRetryConfig($app): void
    {
        $app['config']->set('whatsapp.broadcast.max_retries', 5);
        $app['config']->set('whatsapp.broadcast.retry_delay_seconds', 7);
    }

    /** Trigger every package dispatch site; return [class => [connection, queue]] of the pushed jobs. */
    private function dispatchAll(): array
    {
        Queue::fake();
        $acc = WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN', 'access_token' => 't', 'webhook_forward_url' => 'https://example.com/f']);

        $this->postJson('/whatsapp/messages/send', ['whatsapp_account_id' => $acc->id, 'to' => '628', 'type' => 'text', 'payload' => ['body' => 'x']])->assertOk();

        $b = WhatsappBroadcast::create(['whatsapp_account_id' => $acc->id, 'name' => 'b', 'type' => 'text', 'payload' => ['body' => 'x'], 'status' => 'scheduled', 'chunk_size' => 10, 'rate_per_min' => 60]);
        $r = WhatsappBroadcastRecipient::create(['whatsapp_broadcast_id' => $b->id, 'to' => '629', 'status' => 'pending']);
        $this->artisan('whatsapp:broadcast-run')->assertSuccessful();
        (new SendBroadcastChunkJob($b->id, [$r->id]))->handle();

        $this->postWebhook(['entry' => [['changes' => [['value' => ['metadata' => ['phone_number_id' => 'PN']]]]]]])->assertOk();

        $seen = [];
        foreach ([SendMessageJob::class, SendBroadcastChunkJob::class, ForwardWebhookJob::class] as $class) {
            Queue::assertPushed($class);
            foreach (Queue::pushed($class) as $job) {
                $seen[$class][] = [$job->connection, $job->queue];
            }
        }

        return $seen;
    }

    #[DefineEnvironment('queueNameOnly')]
    public function test_whatsapp_queue_is_a_queue_name_on_the_default_connection(): void
    {
        $this->assertSame([
            SendMessageJob::class => [[null, 'whatsapp'], [null, 'whatsapp']],
            SendBroadcastChunkJob::class => [[null, 'whatsapp']],
            ForwardWebhookJob::class => [[null, 'whatsapp']],
        ], $this->dispatchAll());
    }

    #[DefineEnvironment('legacyConnectionName')]
    public function test_whatsapp_queue_is_only_a_queue_name_even_when_it_names_a_connection(): void
    {
        // 3.0 removed the pre-2.2 fallback that used it as the connection.
        $this->assertSame([
            SendMessageJob::class => [[null, 'redis'], [null, 'redis']],
            SendBroadcastChunkJob::class => [[null, 'redis']],
            ForwardWebhookJob::class => [[null, 'redis']],
        ], $this->dispatchAll());
    }

    #[DefineEnvironment('connectionAndQueue')]
    public function test_queue_connection_and_queue_name_are_applied_separately(): void
    {
        $this->assertSame([
            SendMessageJob::class => [['redis', 'wa'], ['redis', 'wa']],
            SendBroadcastChunkJob::class => [['redis', 'wa']],
            ForwardWebhookJob::class => [['redis', 'wa']],
        ], $this->dispatchAll());
    }

    #[DefineEnvironment('customRetryConfig')]
    public function test_broadcast_chunk_job_retries_follow_broadcast_config(): void
    {
        $job = new SendBroadcastChunkJob(1, []);

        $this->assertSame(6, $job->tries()); // first attempt + max_retries
        $this->assertSame(7, $job->backoff());
    }

    public function test_retried_broadcast_chunk_does_not_requeue_recipients_already_queued(): void
    {
        Queue::fake();
        $acc = WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN', 'access_token' => 't']);
        $b = WhatsappBroadcast::create(['whatsapp_account_id' => $acc->id, 'name' => 'b', 'type' => 'text', 'payload' => ['body' => 'x'], 'status' => 'running', 'chunk_size' => 10, 'rate_per_min' => 60]);
        $done = WhatsappBroadcastRecipient::create(['whatsapp_broadcast_id' => $b->id, 'to' => '628', 'status' => 'queued']);
        $todo = WhatsappBroadcastRecipient::create(['whatsapp_broadcast_id' => $b->id, 'to' => '629', 'status' => 'pending']);

        (new SendBroadcastChunkJob($b->id, [$done->id, $todo->id]))->handle();

        Queue::assertPushed(SendMessageJob::class, 1);
    }

    public function test_recipient_claimed_by_a_concurrent_chunk_job_is_not_sent_again(): void
    {
        Queue::fake();
        $acc = WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN', 'access_token' => 't']);
        $b = WhatsappBroadcast::create(['whatsapp_account_id' => $acc->id, 'name' => 'b', 'type' => 'text', 'payload' => ['body' => 'x'], 'status' => 'running', 'chunk_size' => 10, 'rate_per_min' => 60]);
        $rec = WhatsappBroadcastRecipient::create(['whatsapp_broadcast_id' => $b->id, 'to' => '628', 'status' => 'pending']);

        // Another worker claims the row after this job read it as pending.
        WhatsappBroadcastRecipient::retrieved(fn ($r) => WhatsappBroadcastRecipient::whereKey($r->id)->update(['status' => 'queued']));

        (new SendBroadcastChunkJob($b->id, [$rec->id]))->handle();

        Queue::assertNotPushed(SendMessageJob::class);
        $this->assertSame(0, \ESolution\WhatsApp\Models\WhatsappMessage::count());
    }

    public function test_claimed_recipient_returns_to_pending_when_queueing_fails(): void
    {
        Queue::fake();
        $acc = WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN', 'access_token' => 't']);
        $b = WhatsappBroadcast::create(['whatsapp_account_id' => $acc->id, 'name' => 'b', 'type' => 'text', 'payload' => ['body' => 'x'], 'status' => 'running', 'chunk_size' => 10, 'rate_per_min' => 60]);
        $rec = WhatsappBroadcastRecipient::create(['whatsapp_broadcast_id' => $b->id, 'to' => '628', 'status' => 'pending']);
        \ESolution\WhatsApp\Models\WhatsappMessage::creating(fn () => throw new \RuntimeException('db down'));

        try {
            (new SendBroadcastChunkJob($b->id, [$rec->id]))->handle();
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }

        $this->assertSame('pending', $rec->fresh()->status);
        Queue::assertNotPushed(SendMessageJob::class);
    }
}
