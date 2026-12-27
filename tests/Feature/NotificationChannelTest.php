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
        // Constant per send (account lookup, row insert, SendMessageJob claim/load/account/save), no N+1.
        $this->assertLessThanOrEqual(7, count(\DB::getQueryLog()));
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
        return ['undeliverable 400' => [400, 131026], 'template not approved' => [400, 132001], 'invalid parameter 400' => [400, 100], 'not found 404' => [404, 100]];
    }

    /** Transient failures (5xx, 429, timeouts) throw so the queued notification is retried. */
    #[\PHPUnit\Framework\Attributes\DataProvider('transientFailures')]
    public function test_transient_failure_marks_failed_raises_notification_failed_and_rethrows(int|array|\Throwable $failure, string $code): void
    {
        $fake = is_array($failure)
            ? WhatsAppFake::fake()->failNext('send', $failure[0], WhatsAppFake::error($failure[0], $failure[1], 'temporary'))
            : WhatsAppFake::fake()->failNext('send', $failure);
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
            // Meta answers throttling and token errors with HTTP 400: classified by error.code.
            'throttled 400+130429' => [[400, 130429], '130429'],
            'pair rate limit 400+131056' => [[400, 131056], '131056'],
            'temporary 400+131000' => [[400, 131000], '131000'],
            'bad token 401+190' => [[401, 190], '190'],
            'expired token 400+190' => [[400, 190], '190'],
            'forbidden 403' => [[403, 200], '200'],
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

    /** B1: a worker has no request tenant; the queued job must not fall back to another tenant's account. */
    public function test_serialized_queued_job_without_a_tenant_never_uses_a_tenants_account(): void
    {
        $fake = WhatsAppFake::fake();
        $t1 = WhatsappAccount::factory()->default()->forTenant('t1')->create(['phone_number_id' => 'PN-T1']);
        WhatsappAccount::factory()->default()->forTenant('t2')->create(['phone_number_id' => 'PN-T2']);
        Event::fake([NotificationFailed::class]);
        Queue::fake();

        app(TenantResolver::class)->runAs('t1', fn () => NotificationFacade::send(new WaCustomer('081234567890'), new QueuedReminder()));
        app(TenantResolver::class)->runAs('t1', fn () => NotificationFacade::send(new WaCustomer('081234567890'), new QueuedReminder(tenant: 't1')));

        // The worker: unserialize and run outside any runAs().
        $jobs = Queue::pushed(SendQueuedNotifications::class)->map(fn ($job) => unserialize(serialize($job)));
        $this->assertCount(2, $jobs);
        $jobs->each(fn (SendQueuedNotifications $job) => $job->handle(app(\Illuminate\Notifications\ChannelManager::class)));

        // Without a tenant on the message: no tenant -> unowned accounts only -> none -> refused.
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === 'WHATSAPP_NO_ACCOUNT');
        // With ->tenant('t1'): t1's account, never t2's.
        $fake->assertSentCount(1);
        $this->assertSame([$t1->id], MessageRecord::pluck('whatsapp_account_id')->all());
    }

    public function test_notifiable_user_tenant_and_explicit_account_rules(): void
    {
        $fake = WhatsAppFake::fake();
        WhatsappAccount::factory()->default()->forTenant('t1')->create(['phone_number_id' => 'PN-T1']);
        $t2 = WhatsappAccount::factory()->default()->forTenant('t2')->create(['phone_number_id' => 'PN-T2']);
        $central = WhatsappAccount::factory()->create(['tenant_id' => null, 'phone_number_id' => 'PN-C']);
        Event::fake([NotificationFailed::class]);

        // forUser(): the notifiable user's tenant attribute.
        NotificationFacade::send(new WaUser(['id' => 9, 'tenant_id' => 't2', 'phone' => '081234567890']), new OrderShipped());
        $this->assertSame($t2->id, MessageRecord::latest('id')->first()->whatsapp_account_id);

        // No tenant: an explicit account must be unowned; a tenant's account is refused.
        NotificationFacade::send(new WaCustomer('081234567890'), new OrderShipped(account: $t2->id));
        NotificationFacade::send(new WaCustomer('081234567890'), new OrderShipped(account: $central->id));
        // No tenant, no explicit account: the unowned account.
        NotificationFacade::send(new WaCustomer('081234567890'), new OrderShipped());

        $this->assertSame([$t2->id, $central->id, $central->id], MessageRecord::orderBy('id')->pluck('whatsapp_account_id')->all());
        Event::assertDispatchedTimes(NotificationFailed::class, 1);
        $fake->assertSentCount(3);
    }

    /** B2: `.env` single-account mode has no row (id 0): the message row must reference no account. */
    public function test_env_single_account_mode_sends_with_a_null_account_id(): void
    {
        if (\DB::getDriverName() === 'sqlite') {
            \DB::statement('PRAGMA foreign_keys = ON'); // enforce the FK like MySQL/PostgreSQL
        }
        config(['whatsapp.single_account' => ['enabled' => true, 'name' => 'env', 'phone_number_id' => 'PN-ENV', 'access_token' => 'tok', 'waba_id' => null]]);
        $fake = WhatsAppFake::fake();

        NotificationFacade::send(new WaCustomer('081234567890'), new OrderShipped());

        $fake->assertSentCount(1)->assertNotificationSent(OrderShipped::class);
        $this->assertSame(['sent', null], [MessageRecord::sole()->status, MessageRecord::sole()->whatsapp_account_id]);
    }

    /** `.env` single account is used for any tenant, as resolveFor() does. */
    public function test_env_single_account_mode_sends_for_a_tenant_notifiable(): void
    {
        config(['whatsapp.single_account' => ['enabled' => true, 'name' => 'env', 'phone_number_id' => 'PN-ENV', 'access_token' => 'tok', 'waba_id' => null]]);
        $fake = WhatsAppFake::fake();

        NotificationFacade::send(new WaUser(['id' => 9, 'tenant_id' => 't1', 'phone' => '081234567890']), new OrderShipped());

        $fake->assertSentCount(1)->assertNotificationSent(OrderShipped::class, '6281234567890');
        $this->assertSame(['sent', null], [MessageRecord::sole()->status, MessageRecord::sole()->whatsapp_account_id]);
    }

    public function test_array_route_sends_to_each_valid_number(): void
    {
        $fake = WhatsAppFake::fake();
        WhatsappAccount::factory()->default()->create();
        Event::fake([NotificationFailed::class]);

        NotificationFacade::route('whatsapp', ['081111111111', 'nope', '+6582345678'])->notify(new OrderShipped());

        $fake->assertSentCount(2)->assertNotificationSent(OrderShipped::class, '6281111111111')->assertNotificationSent(OrderShipped::class, '6582345678');
        Event::assertDispatchedTimes(NotificationFailed::class, 1);
    }

    public function test_invalid_message_from_to_whatsapp_is_a_permanent_failure(): void
    {
        $fake = WhatsAppFake::fake();
        WhatsappAccount::factory()->default()->create();
        Event::fake([NotificationFailed::class]);

        NotificationFacade::send(new WaCustomer('081234567890'), new TooLong());

        $fake->assertNothingSent();
        Event::assertDispatched(NotificationFailed::class, fn (NotificationFailed $e) => ($e->data['code'] ?? null) === 'WHATSAPP_INVALID_MESSAGE'
            && ($e->data['transient'] ?? null) === false);
    }

    public function test_template_language_defaults_to_id(): void
    {
        $this->assertSame('id', WhatsAppMessage::template('payment_due')->payload['language']);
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

    public function __construct(public ?string $tenant = null) {}

    public function via(object $notifiable): array
    {
        return ['whatsapp'];
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        return WhatsAppMessage::text('Pengingat')->tenant($this->tenant);
    }
}

class WaUser extends \Illuminate\Foundation\Auth\User
{
    use Notifiable;

    protected $guarded = [];

    public function routeNotificationForWhatsApp(): ?string
    {
        return $this->phone;
    }
}

class TooLong extends Notification
{
    public function via(object $notifiable): array
    {
        return ['whatsapp'];
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        return WhatsAppMessage::text(str_repeat('x', 4097));
    }
}
