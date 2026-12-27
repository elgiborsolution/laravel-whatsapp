<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Models\WhatsappToken;
use ESolution\WhatsApp\Testing\WhatsAppWebhook;
use ESolution\WhatsApp\Tests\TestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Golden responses of every endpoint, recorded from 2.4.0 (before the envelope existed).
 * With the envelope off the package must answer byte-identically (status + raw body).
 * Re-record only on purpose: RECORD_LEGACY=1 vendor/bin/phpunit --filter LegacyResponsesTest
 */
class LegacyResponsesTest extends TestCase
{
    public const FIXTURE = __DIR__.'/../Fixtures/legacy/responses.json';

    /** Provider-format routes: never enveloped, raw body identical in both modes. */
    private const WEBHOOK_CASES = ['webhook_verify_200', 'webhook_verify_403', 'webhook_post_200', 'webhook_post_401'];

    protected bool $actAsAdmin = false;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 10:00:00');
        config(['app.debug' => false]);
        // Every ability, except for the user named "no-perms".
        Gate::before(fn ($user) => $user->name === 'no-perms' ? null : true);
        Queue::fake();
        Http::fake(function (HttpRequest $request) {
            $url = $request->url();

            return match (true) {
                str_contains($url, '/broken/') => Http::response(['error' => ['message' => 'boom']], 500),
                str_contains($url, 'fields=whatsapp_business_account') => Http::response(['id' => 'FLOW1', 'whatsapp_business_account' => ['id' => 'WABA1']]),
                str_contains($url, 'oauth/access_token') => Http::response(['access_token' => 'long-lived', 'token_type' => 'bearer', 'expires_in' => 5183944]),
                str_contains($url, 'debug_token') => Http::response(['data' => ['granular_scopes' => [['scope' => 'whatsapp_business_management', 'target_ids' => ['WABA1']]]]]),
                str_contains($url, '/flows') && $request->method() === 'POST' => Http::response(['id' => 'FLOW1']),
                str_contains($url, '/flows') => Http::response(['data' => [['id' => 'FLOW1', 'name' => 'Survey', 'status' => 'DRAFT']]]),
                str_contains($url, '/phone_numbers') => Http::response(['data' => [['id' => 'PN1', 'display_phone_number' => '+62 811']]]),
                str_contains($url, 'whatsapp_business_profile') && $request->method() === 'GET' => Http::response(['data' => [['about' => 'Hi', 'vertical' => 'RETAIL']]]),
                str_contains($url, '/media') => Http::response(['id' => 'MEDIA1']),
                str_contains($url, 'MEDIA1') && $request->method() === 'GET' => Http::response(['id' => 'MEDIA1', 'url' => 'https://lookaside.example/x', 'mime_type' => 'image/png']),
                str_contains($url, 'MISSING') => Http::response(['error' => ['message' => 'nope']], 404),
                str_contains($url, 'analytics') => Http::response(['analytics' => ['granularity' => 'DAY', 'data_points' => []], 'id' => 'WABA1']),
                default => Http::response(['success' => true, 'id' => 'PN1', 'quality_rating' => 'GREEN']),
            };
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The fixtures were recorded on SQLite; MySQL/PostgreSQL json columns return object keys in their own order. */
    private function skipUnlessSqlite(): void
    {
        if (\Illuminate\Support\Facades\DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('golden fixtures are byte-exact SQLite recordings (json key order differs on '.\Illuminate\Support\Facades\DB::getDriverName().')');
        }
    }

    public function test_off_mode_answers_byte_identically_to_the_legacy_release(): void
    {
        $this->skipUnlessSqlite();
        $actual = $this->scenario();

        if (env('RECORD_LEGACY')) {
            // The fixture is the 2.x contract: never overwrite it in CI, and never let a recording run pass.
            $this->assertEmpty(env('CI'), 'RECORD_LEGACY must not be set in CI');
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestIncomplete('Recorded '.self::FIXTURE.'; review the diff, then rerun without RECORD_LEGACY.');
        }

        $expected = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(array_keys($expected), array_keys($actual), 'same cases');
        foreach ($expected as $case => $response) {
            $this->assertSame($response, $actual[$case], "legacy response changed: {$case}");
        }
    }

    /**
     * Same scenario with ELGIBOR_RESPONSE_ENVELOPE on: every response is the legacy one converted by the
     * design's mechanical rule (old body -> data, paginator -> data + meta, error -> message); webhooks unchanged.
     */
    public function test_on_mode_converts_every_legacy_response_by_the_mechanical_rule(): void
    {
        $this->skipUnlessSqlite();
        config(['elgibor.responses.envelope' => true]);
        $legacy = json_decode(file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        foreach ($this->scenario() as $case => $response) {
            $this->assertSame($legacy[$case]['status'], $response['status'], "status unchanged: {$case}");
            if (in_array($case, self::WEBHOOK_CASES, true)) {
                $this->assertSame($legacy[$case]['body'], $response['body'], "webhook body unchanged: {$case}");

                continue;
            }
            $this->assertSame(self::envelopeOf($legacy[$case]), json_decode($response['body'], true), "envelope: {$case}");
        }
    }

    /** @param  array{status: int, body: string}  $legacy */
    private static function envelopeOf(array $legacy): array
    {
        $status = $legacy['status'];
        $old = json_decode($legacy['body'], true);
        $reason = Response::$statusTexts[$status];

        if ($status < 300) {
            return match (true) {
                isset($old['current_page'], $old['total']) => ['status' => 200, 'message' => 'OK', 'data' => $old['data'], 'errors' => null,
                    'meta' => ['current_page' => $old['current_page'], 'per_page' => $old['per_page'], 'total' => $old['total'], 'last_page' => $old['last_page']]],
                // A bare message stays the message (template sync).
                array_keys($old) === ['message'] => ['status' => $status, 'message' => $old['message'], 'data' => null, 'errors' => null],
                default => ['status' => $status, 'message' => $reason, 'data' => $old, 'errors' => null],
            };
        }

        $message = match (true) {
            $status === 500 => 'Server error.',
            $status === 401 => 'Unauthenticated.',
            $status === 404 && ($old['message'] === '' || str_starts_with($old['message'], 'No query results')) => 'Not found.', // never names the model
            default => $old['message'] ?: $reason,
        };

        return ['status' => $status, 'message' => $message, 'data' => null, 'errors' => $old['errors'] ?? null];
    }

    public function test_on_mode_keeps_host_routes_unchanged(): void
    {
        config(['elgibor.responses.envelope' => true]);
        Route::middleware('api')->get('host/missing', fn () => abort(404, 'gone'));

        $this->getJson('/host/missing')->assertStatus(404)->assertExactJson(['message' => 'gone']);
    }

    /**
     * Calls every endpoint (success and error shapes) in a fixed order with fixed ids and clock.
     *
     * @return array<string, array{status: int, body: string}>
     */
    protected function scenario(): array
    {
        $out = [];
        $rec = function (string $case, TestResponse $r) use (&$out): TestResponse {
            $out[$case] = ['status' => $r->getStatusCode(), 'body' => (string) $r->getContent()];

            return $r;
        };
        $id = fn (TestResponse $r) => $r->json('data.id') ?? $r->json('id'); // both modes

        $account = WhatsappAccount::create(['name' => 'main', 'phone_number_id' => 'PN1', 'waba_id' => 'WABA1', 'access_token' => 't', 'is_default' => true, 'tenant_id' => 't1']);
        $broken = WhatsappAccount::create(['name' => 'broken', 'phone_number_id' => 'PN2', 'waba_id' => 'broken', 'access_token' => 't', 'tenant_id' => 't1']);
        $foreign = WhatsappAccount::create(['name' => 'foreign', 'phone_number_id' => 'PN3', 'waba_id' => 'WABA3', 'access_token' => 't', 'tenant_id' => 't2']);
        $a = $account->id;

        // Webhooks (provider format)
        $rec('webhook_verify_200', $this->get('/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=test-token&hub.challenge=CH42'));
        $rec('webhook_verify_403', $this->get('/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=CH42'));
        $rec('webhook_post_200', WhatsAppWebhook::inboundText('6281200000001', 'hello', $account)->send($this));
        $rec('webhook_post_401', WhatsAppWebhook::inboundText('6281200000001', 'hello', $account)->withSecret('wrong')->send($this));

        // Middleware errors
        $rec('unauthenticated_401', $this->getJson('/whatsapp/templates'));
        $this->actingAs((new User)->forceFill(['id' => 2, 'name' => 'no-perms', 'tenant_id' => 't1']), 'api');
        $rec('forbidden_403', $this->getJson('/whatsapp/templates'));

        $this->actingAs((new User)->forceFill(['id' => 1, 'name' => 'admin', 'tenant_id' => 't1']), 'api');

        // Templates
        $rec('template_store_422', $this->postJson('/whatsapp/templates', []));
        $tpl = $id($rec('template_store_201', $this->postJson('/whatsapp/templates', [
            'name' => 'welcome', 'language' => 'id', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi']],
        ])));
        $rec('templates_index_200', $this->getJson('/whatsapp/templates?per_page=10'));
        $rec('template_show_200', $this->getJson("/whatsapp/templates/{$tpl}"));
        $rec('template_show_404', $this->getJson('/whatsapp/templates/999'));
        $rec('template_update_200', $this->putJson("/whatsapp/templates/{$tpl}", ['name' => 'welcome2']));
        $rec('template_sync_200', $this->postJson("/whatsapp/templates/{$tpl}/sync"));
        $rec('template_destroy_200', $this->deleteJson("/whatsapp/templates/{$tpl}"));

        // Messages
        $rec('message_send_200', $this->postJson('/whatsapp/messages/send', ['to' => '628111', 'type' => 'text', 'payload' => ['body' => 'x']]));
        $rec('message_send_422', $this->postJson('/whatsapp/messages/send', ['to' => '628111']));
        $rec('message_send_404_foreign_account', $this->postJson('/whatsapp/messages/send', ['whatsapp_account_id' => $foreign->id, 'to' => '628111', 'type' => 'text', 'payload' => ['body' => 'x']]));

        // Broadcasts
        $b = $id($rec('broadcast_store_200', $this->postJson('/whatsapp/broadcasts', ['name' => 'promo', 'type' => 'text', 'payload' => ['body' => 'x'], 'recipients' => ['628111', '628222']])));
        $rec('broadcasts_index_200', $this->getJson('/whatsapp/broadcasts'));
        $rec('broadcast_schedule_422', $this->postJson("/whatsapp/broadcasts/{$b}/schedule", []));
        $rec('broadcast_schedule_200', $this->postJson("/whatsapp/broadcasts/{$b}/schedule", ['scheduled_at' => '2026-12-02 08:00:00']));
        $rec('broadcast_schedule_404', $this->postJson('/whatsapp/broadcasts/999/schedule', ['scheduled_at' => '2026-12-02 08:00:00']));
        $rec('broadcast_pause_200', $this->postJson("/whatsapp/broadcasts/{$b}/pause"));
        $rec('broadcast_resume_200', $this->postJson("/whatsapp/broadcasts/{$b}/resume"));

        // Tech provider: assets
        $rec('phone_numbers_200', $this->getJson("/whatsapp/accounts/{$a}/phone-numbers"));
        $rec('phone_numbers_404_foreign_account', $this->getJson("/whatsapp/accounts/{$foreign->id}/phone-numbers"));
        $rec('phone_numbers_500_graph_error', $this->getJson("/whatsapp/accounts/{$broken->id}/phone-numbers"));
        $rec('phone_number_show_200', $this->getJson("/whatsapp/accounts/{$a}/phone-numbers/PN1"));
        $rec('phone_number_show_404_not_owned', $this->getJson("/whatsapp/accounts/{$a}/phone-numbers/PN9"));
        $rec('phone_number_register_200', $this->postJson("/whatsapp/accounts/{$a}/phone-numbers/PN1/register", ['pin' => '123456']));
        $rec('phone_number_register_422', $this->postJson("/whatsapp/accounts/{$a}/phone-numbers/PN1/register", ['pin' => '1']));
        $rec('phone_number_verify_200', $this->postJson("/whatsapp/accounts/{$a}/phone-numbers/PN1/verify", ['code' => '111']));

        // Flows
        $rec('flows_index_200', $this->getJson("/whatsapp/accounts/{$a}/flows"));
        $rec('flow_store_200', $this->postJson("/whatsapp/accounts/{$a}/flows", ['name' => 'Survey', 'categories' => ['SURVEY']]));
        $rec('flow_store_422', $this->postJson("/whatsapp/accounts/{$a}/flows", []));
        $rec('flow_asset_200', $this->post("/whatsapp/accounts/{$a}/flows/FLOW1/assets", ['file' => UploadedFile::fake()->createWithContent('flow.json', '{}')], ['Accept' => 'application/json']));
        $rec('flow_publish_200', $this->postJson("/whatsapp/accounts/{$a}/flows/FLOW1/publish"));

        // Media
        $rec('media_store_200', $this->post("/whatsapp/accounts/{$a}/media", ['file' => UploadedFile::fake()->createWithContent('a.png', 'png'), 'type' => 'image'], ['Accept' => 'application/json']));
        $rec('media_show_200', $this->getJson("/whatsapp/accounts/{$a}/media/MEDIA1"));
        $rec('media_show_404', $this->getJson("/whatsapp/accounts/{$a}/media/MISSING"));
        $rec('media_destroy_200', $this->deleteJson("/whatsapp/accounts/{$a}/media/MEDIA1"));
        $rec('media_destroy_404', $this->deleteJson("/whatsapp/accounts/{$a}/media/MISSING"));

        // Onboarding
        $rec('onboarding_exchange_200', $this->postJson('/whatsapp/onboarding/exchange-token', ['short_lived_token' => 'short']));
        $rec('onboarding_exchange_422', $this->postJson('/whatsapp/onboarding/exchange-token', []));
        $rec('onboarding_debug_200', $this->postJson('/whatsapp/onboarding/debug-token', ['access_token' => 'tok']));

        // Profile + analytics
        $rec('profile_show_200', $this->getJson("/whatsapp/accounts/{$a}/profile/PN1"));
        $rec('profile_update_200', $this->postJson("/whatsapp/accounts/{$a}/profile/PN1", ['about' => 'Hello']));
        $rec('profile_update_422', $this->postJson("/whatsapp/accounts/{$a}/profile/PN1", ['email' => 'nope']));
        $rec('analytics_200', $this->getJson("/whatsapp/accounts/{$a}/analytics?granularity=DAY"));
        $rec('analytics_422', $this->getJson("/whatsapp/accounts/{$a}/analytics?granularity=YEAR"));
        $rec('phone_health_200', $this->getJson("/whatsapp/accounts/{$a}/phone-numbers/PN1/health"));

        // Tokens
        $rec('token_store_201', $this->postJson('/whatsapp/tokens', ['phone' => '628333', 'type' => 'otp']));
        $rec('token_store_422', $this->postJson('/whatsapp/tokens', []));
        WhatsappToken::create(['phone' => '628444', 'token' => WhatsappToken::hashCode('ABC123'), 'type' => 'otp', 'expires_at' => now()->addMinutes(10), 'tenant_id' => 't1']);
        $rec('token_consume_200', $this->postJson('/whatsapp/tokens/consume', ['phone' => '628444', 'text' => 'code ABC123']));
        $rec('token_consume_404', $this->postJson('/whatsapp/tokens/consume', ['phone' => '628444', 'text' => 'code ABC123']));
        $rec('token_consume_422', $this->postJson('/whatsapp/tokens/consume', []));

        return $out;
    }
}
