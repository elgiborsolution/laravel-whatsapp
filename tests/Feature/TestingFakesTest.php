<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ESolution\WhatsApp\Jobs\SendMessageJob;
use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappMessage, WhatsappToken};
use ESolution\WhatsApp\Services\WhatsAppService;
use ESolution\WhatsApp\Testing\{WhatsAppFake, WhatsAppWebhook};
use ESolution\WhatsApp\Tests\TestCase;
use ESolution\WhatsApp\Events\{CallPermissionUpdated, TokenVerified};
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

class TestingFakesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'sync']);
    }

    public function test_send_then_delivery_status_happy_path(): void
    {
        $fake = WhatsAppFake::fake();
        $acc = WhatsappAccount::factory()->default()->create();

        $id = $this->postJson('/whatsapp/messages/send', ['to' => '0812-3456-7890', 'type' => 'text', 'payload' => ['body' => 'Halo']])
            ->assertOk()->json('message_id');

        $fake->assertMessageSent('081234567890', fn (array $body) => $body['text']['body'] === 'Halo')->assertSentCount(1);
        $msg = WhatsappMessage::find($id);
        $this->assertSame('sent', $msg->status);
        $this->assertStringStartsWith('wamid.', $msg->wa_message_id);
        $this->assertSame($acc->id, $msg->whatsapp_account_id);

        WhatsAppWebhook::delivered($msg)->send($this)->assertOk();
        $this->assertSame('delivered', $msg->fresh()->status);

        WhatsAppWebhook::failed($msg, 131049, 'Meta chose not to deliver', 'Ecosystem engagement')->send($this)->assertOk();
        $msg->refresh();
        $this->assertSame('failed', $msg->status);
        $this->assertSame('131049', $msg->error_code);
        $this->assertSame('Ecosystem engagement', $msg->error_details);
    }

    public function test_meta_rejection_is_recorded_then_retry_succeeds(): void
    {
        $fake = WhatsAppFake::fake()->failNext('send', 401);
        $msg = WhatsappMessage::factory()->create(['to' => '628111']);

        try {
            app()->call([new SendMessageJob($msg->id), 'handle']);
            $this->fail('expected rethrow for queue retry');
        } catch (\RuntimeException) {
        }
        $msg->refresh();
        $this->assertSame('retrying', $msg->status);
        $this->assertSame('190', $msg->error_code);
        $fake->assertSentCount(0);

        app()->call([new SendMessageJob($msg->id), 'handle']);
        $this->assertSame('sent', $msg->fresh()->status);
        $fake->assertMessageSent('628111')->assertSentCount(1);
    }

    public function test_transport_exception_is_recorded(): void
    {
        WhatsAppFake::fake()->failNext('send', new \Illuminate\Http\Client\ConnectionException('timeout'));
        $msg = WhatsappMessage::factory()->create();

        $this->expectException(\Illuminate\Http\Client\ConnectionException::class);
        try {
            app()->call([new SendMessageJob($msg->id), 'handle']);
        } finally {
            $this->assertSame('retrying', $msg->fresh()->status);
        }
    }

    public function test_bad_or_missing_signature_is_rejected_without_side_effects(): void
    {
        WhatsAppFake::fake();
        $msg = WhatsappMessage::factory()->sent()->create();

        WhatsAppWebhook::delivered($msg)->unsigned()->send($this)->assertStatus(401);
        WhatsAppWebhook::delivered($msg)->withSecret('wrong')->send($this)->assertStatus(401);
        WhatsAppWebhook::inboundText('628555', 'hi')->withSecret('wrong')->send($this)->assertStatus(401);

        $this->assertSame('sent', $msg->fresh()->status);
        $this->assertSame(0, WhatsappMessage::where('type', 'like', 'inbound:%')->count());
    }

    public function test_inbound_text_is_stored_and_consumes_token(): void
    {
        WhatsAppFake::fake();
        $acc = WhatsappAccount::factory()->create();
        $token = app(WhatsAppService::class)->createToken('0812000111', 'otp', [], ['format' => 'numeric']);

        Event::fake([TokenVerified::class]);
        WhatsAppWebhook::inboundText('62812000111', "kode {$token->plainToken}", $acc)->send($this)->assertOk();
        Event::assertDispatched(TokenVerified::class, fn (TokenVerified $e) => $e->token->id === $token->id && $e->token->type === 'otp');

        $this->assertNotNull(WhatsappToken::find($token->id)->verified_at);
        $this->assertDatabaseHas('whatsapp_messages', ['type' => 'inbound:text', 'whatsapp_account_id' => $acc->id, 'to' => '62812000111']);
    }

    public function test_call_permission_reply_dispatches_the_class_event(): void
    {
        Event::fake([CallPermissionUpdated::class]);
        $acc = WhatsappAccount::factory()->create(['tenant_id' => 't9']);

        WhatsAppWebhook::callPermissionReply('62812000111', true, $acc, 1798000000)->send($this)->assertOk();
        WhatsAppWebhook::callPermissionReply('62812000222', false, $acc)->send($this)->assertOk();

        Event::assertDispatched(CallPermissionUpdated::class, fn (CallPermissionUpdated $e) => $e->from === '62812000111'
            && $e->status === 'approved' && $e->expiresAt?->getTimestamp() === 1798000000 && $e->responseSource === 'user_action'
            && $e->phoneNumberId === (string) $acc->phone_number_id && $e->tenantId === 't9'
            && $e->raw['interactive']['type'] === 'call_permission_reply');
        Event::assertDispatched(CallPermissionUpdated::class, fn (CallPermissionUpdated $e) => $e->from === '62812000222' && $e->status === 'declined' && $e->expiresAt === null);
        Event::assertNotDispatched('whatsapp.call_permission.updated');
    }

    public function test_template_operations_and_overrides(): void
    {
        $fake = WhatsAppFake::fake(['listTemplates' => ['data' => [['name' => 'promo', 'status' => 'APPROVED']]]]);
        $acc = WhatsappAccount::factory()->create();
        $svc = app(WhatsAppService::class);

        $this->assertSame('PENDING', $svc->createTemplate($acc, ['name' => 'promo', 'category' => 'MARKETING'])['status']);
        $fake->assertTemplateCreated(fn (array $b) => $b['name'] === 'promo');
        $this->assertSame('promo', $svc->listTemplates($acc)['data'][0]['name']);
        $this->assertSame(['success' => true], $svc->markAsRead($acc, 'wamid.X'));
        $fake->assertMarkedRead('wamid.X')->assertSentCount(0);
    }

    public function test_only_graph_host_is_stubbed_and_unknown_calls_fail_loudly(): void
    {
        Http::fake(['example.test/*' => Http::response(['app' => true])]);
        $fake = WhatsAppFake::fake();

        $this->assertTrue(Http::get('https://example.test/x')->json('app'));
        $res = Http::get(config('whatsapp.base_url') . '/123/subscribed_apps');
        $this->assertSame(400, $res->status());
        $this->assertStringContainsString('not faked', $res->json('error.message'));
        $this->assertSame(['success' => true], app(WhatsAppService::class)->markAsRead(WhatsappAccount::factory()->create(), 'wamid.Y'));
    }

    public function test_fake_refuses_to_run_outside_tests(): void
    {
        $this->app['env'] = 'production';
        $this->app->instance('env', 'production');
        $secret = config('whatsapp.app_secret');

        try {
            WhatsAppFake::fake();
            $this->fail('expected LogicException');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('only be used in tests', $e->getMessage());
        } finally {
            // teardown's migration rollback (MySQL/PostgreSQL) would ask for confirmation in production
            $this->app->instance('env', 'testing');
        }
        $this->assertSame($secret, config('whatsapp.app_secret'));
    }

    public function test_nothing_sent_and_to_request_shape(): void
    {
        $fake = WhatsAppFake::fake(['app_secret' => 's3cret']);
        $fake->assertNothingSent();

        $req = WhatsAppWebhook::read('wamid.Z')->toRequest();
        $this->assertSame(['POST', '/whatsapp/webhook'], [$req['method'], $req['uri']]);
        config(['whatsapp.routes.prefix' => '/hooks/wa/']);
        $this->assertSame('/hooks/wa/webhook', WhatsAppWebhook::read('wamid.Z')->toRequest()['uri']);
        $this->assertSame('sha256=' . hash_hmac('sha256', $req['body'], 's3cret'), $req['headers']['X-Hub-Signature-256']);
        $this->assertSame('read', json_decode($req['body'], true)['entry'][0]['changes'][0]['value']['statuses'][0]['status']);
    }
}
