<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Models\WhatsappMessage as MessageRecord; // class names are case-insensitive: WhatsappMessage == WhatsAppMessage
use ESolution\WhatsApp\Notifications\{WhatsAppChannel, WhatsAppMessage};
use ESolution\WhatsApp\Testing\{WhatsAppFake, WhatsAppWebhook};
use ESolution\WhatsApp\Tests\TestCase;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Notification as NotificationFacade;

class NotificationChannelTest extends TestCase
{
    public function test_text_notification_goes_through_the_package_sender_and_tracks_status(): void
    {
        $fake = WhatsAppFake::fake();
        $acc = WhatsappAccount::factory()->default()->create();

        \DB::enableQueryLog();
        NotificationFacade::send(new WaCustomer('0812-3456-7890'), new OrderShipped());
        // Constant per send (account lookup, row insert, SendMessageJob claim/load/account/save/broadcast-link), no N+1.
        $this->assertLessThanOrEqual(8, count(\DB::getQueryLog()));
        \DB::disableQueryLog();

        $fake->assertMessageSent('6281234567890', fn (array $b) => $b['type'] === 'text' && $b['text']['body'] === 'Pesanan INV-1 dikirim')
            ->assertSentCount(1)
            ->assertNotificationSent(OrderShipped::class, '6281234567890');

        // Same bookkeeping as the HTTP send endpoint: a whatsapp_messages row, then webhook status updates.
        $msg = MessageRecord::sole();
        $this->assertSame(['sent', '6281234567890', 'text', $acc->id], [$msg->status, $msg->to, $msg->type, $msg->whatsapp_account_id]);
        $this->assertStringStartsWith('wamid.', $msg->wa_message_id);
        WhatsAppWebhook::delivered($msg)->send($this)->assertOk();
        $this->assertSame('delivered', $msg->fresh()->status);
    }

    public function test_template_notification_and_channel_name_or_class_both_work(): void
    {
        $fake = WhatsAppFake::fake();
        WhatsappAccount::factory()->default()->create();

        NotificationFacade::route('whatsapp', '+62 811-222-333')->notify(new PaymentDue(via: WhatsAppChannel::class));

        $fake->assertMessageSent('62811222333', fn (array $b) => $b['type'] === 'template'
            && $b['template']['name'] === 'payment_due' && $b['template']['language']['code'] === 'id'
            && $b['template']['components'][0]['parameters'][0]['text'] === 'Rp 150.000');
        $fake->assertNotificationSent(PaymentDue::class);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidNumbers')]
    public function test_invalid_numbers_are_rejected_without_a_request(string $number): void
    {
        $fake = WhatsAppFake::fake();
        WhatsappAccount::factory()->default()->create();
        Event::fake([NotificationFailed::class]);

        NotificationFacade::send(new WaCustomer($number), new OrderShipped());

        $fake->assertNothingSent()->assertNotificationNotSent(OrderShipped::class);
        $this->assertSame(0, MessageRecord::count());
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => $e->channel === 'whatsapp'
            && ($e->data['code'] ?? null) === 'WHATSAPP_INVALID_NUMBER');
    }

    public static function invalidNumbers(): array
    {
        return ['letters' => ['0812abc456'], 'too short' => ['0812'], 'too long' => ['+1234567890123456'], 'leading zero cc' => ['+0812345678']];
    }

    public function test_a_notifiable_without_a_number_is_skipped(): void
    {
        $fake = WhatsAppFake::fake();
        NotificationFacade::send(new WaCustomer(null), new OrderShipped());
        $fake->assertNothingSent()->assertNotificationNotSent(OrderShipped::class);
    }

    /** Permanent Meta rejections (4xx except 429: bad number, template not approved, ...) never retry. */
    #[\PHPUnit\Framework\Attributes\DataProvider('permanentFailures')]
    public function test_permanent_meta_rejection_marks_failed_and_does_not_throw(int $status, int $code): void
    {
        $fake = WhatsAppFake::fake()->failNext('send', $status, WhatsAppFake::error($status, $code, 'rejected'));
        WhatsappAccount::factory()->default()->create();
        Event::fake([NotificationFailed::class]);

        NotificationFacade::send(new WaCustomer('081234567890'), new OrderShipped());

        $this->assertSame(['failed', (string) $code], [MessageRecord::sole()->status, MessageRecord::sole()->error_code]);
        Event::assertDispatchedTimes(NotificationFailed::class, 1);
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === (string) $code
            && ($e->data['message_id'] ?? null) === MessageRecord::sole()->id && ($e->data['transient'] ?? null) === false);
        $fake->assertNotificationNotSent(OrderShipped::class);
    }

    public static function permanentFailures(): array
    {
        return ['undeliverable 400' => [400, 131026], 'template not approved' => [400, 132001], 'bad token 401' => [401, 190], 'not found 404' => [404, 100]];
    }

    /** Transient failures (5xx, 429, timeouts) throw so the queued notification is retried. */
    #[\PHPUnit\Framework\Attributes\DataProvider('transientFailures')]
    public function test_transient_failure_marks_failed_raises_notification_failed_and_rethrows(int|\Throwable $failure, string $code): void
    {
        $fake = WhatsAppFake::fake()->failNext('send', $failure);
        WhatsappAccount::factory()->default()->create();
        Event::fake([NotificationFailed::class]);

        try {
            NotificationFacade::send(new WaCustomer('081234567890'), new OrderShipped());
            $this->fail('expected the transient failure to propagate (queue retry)');
        } catch (\Exception $e) {
            $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
        }

        $this->assertSame('failed', MessageRecord::sole()->status);
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === $code
            && ($e->data['transient'] ?? null) === true);
        $fake->assertNotificationNotSent(OrderShipped::class);
    }

    public static function transientFailures(): array
    {
        return [
            'server 500' => [500, '131026'],
            'rate limit 429' => [429, '130429'],
            'timeout' => [new \Illuminate\Http\Client\ConnectionException('cURL error 28: timed out'), 'WHATSAPP_SEND_FAILED'],
        ];
    }

    public function test_tenant_context_picks_that_tenants_account_and_never_another_tenants(): void
    {
        $fake = WhatsAppFake::fake();
        WhatsappAccount::factory()->default()->create(['tenant_id' => 't1', 'phone_number_id' => 'PN-T1']);
        $t2 = WhatsappAccount::factory()->create(['tenant_id' => 't2', 'phone_number_id' => 'PN-T2']);
        WhatsappAccount::factory()->create(['tenant_id' => null, 'phone_number_id' => 'PN-CENTRAL']);
        Event::fake([NotificationFailed::class]);
        $resolver = app(TenantResolver::class);

        $resolver->runAs('t2', fn () => NotificationFacade::send(new WaCustomer('0811111111'), new OrderShipped()));
        $this->assertSame($t2->id, MessageRecord::sole()->whatsapp_account_id);

        // Explicit account of another tenant: refused.
        $resolver->runAs('t1', fn () => NotificationFacade::send(new WaCustomer('0811111111'), new OrderShipped(account: $t2->id)));
        // Tenant without an account: refused (no fallback to a central or foreign account).
        $resolver->runAs('t3', fn () => NotificationFacade::send(new WaCustomer('0811111111'), new OrderShipped()));

        $fake->assertSentCount(1);
        Event::assertDispatchedTimes(NotificationFailed::class, 2);
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === 'WHATSAPP_NO_ACCOUNT');
    }

    public function test_queued_notifications_send_nothing_until_the_worker_runs(): void
    {
        $fake = WhatsAppFake::fake();
        WhatsappAccount::factory()->default()->create();
        Queue::fake();

        NotificationFacade::send(new WaCustomer('081234567890'), new QueuedReminder());

        $fake->assertNothingSent();
        Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job) {
            $job->handle(app(\Illuminate\Notifications\ChannelManager::class));

            return true;
        });
        $fake->assertSentCount(1)->assertNotificationSent(QueuedReminder::class);
    }

    public function test_the_package_fake_for_notifications_does_not_block_notification_fake(): void
    {
        NotificationFacade::fake();
        NotificationFacade::send($c = new WaCustomer('081234567890'), new OrderShipped());
        NotificationFacade::assertSentTo($c, OrderShipped::class, fn ($n, array $channels) => $channels === ['whatsapp']);
    }
}

class WaCustomer
{
    use Notifiable;

    public function __construct(public ?string $phone) {}

    public function routeNotificationForWhatsApp(): ?string
    {
        return $this->phone;
    }

    public function getKey(): string
    {
        return 'c1';
    }
}

class OrderShipped extends Notification
{
    public function __construct(public ?int $account = null) {}

    public function via(object $notifiable): array
    {
        return ['whatsapp'];
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        return WhatsAppMessage::text('Pesanan INV-1 dikirim')->account($this->account);
    }
}

class PaymentDue extends Notification
{
    public function __construct(public string $via = 'whatsapp') {}

    public function via(object $notifiable): array
    {
        return [$this->via];
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        return WhatsAppMessage::template('payment_due', 'id', [
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Rp 150.000']]],
        ]);
    }
}

class QueuedReminder extends Notification implements ShouldQueue
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['whatsapp'];
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        return WhatsAppMessage::text('Pengingat');
    }
}
