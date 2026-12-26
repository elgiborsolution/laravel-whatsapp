<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ESolution\WhatsApp\Facades\WhatsApp;
use ESolution\WhatsApp\Models\WhatsappMessage;
use ESolution\WhatsApp\Models\WhatsappToken;
use ESolution\WhatsApp\Tests\TestCase;
use ESolution\WhatsApp\Events\TokenVerified;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;

class SecurityTest extends TestCase
{
    protected bool $actAsAdmin = false;

    private function inbound(string $from, string $text, string $id = 'wamid.SEC1'): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['phone_number_id' => '67890'],
            'messages' => [['from' => $from, 'id' => $id, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]];
    }

    // --- webhook signature -------------------------------------------------

    public function test_unsigned_webhook_is_rejected_before_any_side_effect()
    {
        $this->postWebhook($this->inbound('628111', 'hi'), null)->assertStatus(401);
        $this->assertSame(0, WhatsappMessage::count());
    }

    public function test_forged_signature_is_rejected()
    {
        $this->postWebhook($this->inbound('628111', 'hi'), 'wrong-secret')->assertStatus(401);
        $this->assertSame(0, WhatsappMessage::count());
    }

    public function test_webhook_rejected_when_app_secret_not_configured()
    {
        config(['whatsapp.app_secret' => null]);
        $this->postWebhook($this->inbound('628111', 'hi'), '')->assertStatus(401);
    }

    public function test_signed_webhook_is_accepted()
    {
        $this->postWebhook($this->inbound('628111', 'hi'))->assertOk();
        $this->assertSame(1, WhatsappMessage::count());
    }

    public function test_verify_handshake_rejects_wrong_or_unconfigured_token()
    {
        $q = fn ($t) => '/whatsapp/webhook?' . http_build_query(['hub_mode' => 'subscribe', 'hub_verify_token' => $t, 'hub_challenge' => '42']);
        $this->get($q('nope'))->assertStatus(403);

        config(['whatsapp.webhook_verify_token' => null]);
        $this->get($q(''))->assertStatus(403);
    }

    public function test_duplicate_webhook_delivery_is_processed_once()
    {
        Event::fake();
        $token = WhatsApp::createToken('628111', 'otp', [], ['format' => 'numeric']);

        $this->postWebhook($this->inbound('628111', $token->plainToken, 'wamid.DUP'))->assertOk();
        $this->postWebhook($this->inbound('628111', $token->plainToken, 'wamid.DUP'))->assertOk();

        $this->assertSame(1, WhatsappMessage::where('wa_message_id', 'wamid.DUP')->count());
        Event::assertDispatchedTimes(TokenVerified::class, 1);
    }

    // --- route auth / permissions -------------------------------------------

    public function test_unauthenticated_send_is_401()
    {
        Queue::fake();
        $this->postJson('/whatsapp/messages/send', ['to' => '628111', 'type' => 'text', 'payload' => ['body' => 'x']])
            ->assertStatus(401);
        $this->assertSame(0, WhatsappMessage::count());
    }

    public function test_send_without_permission_is_403()
    {
        Queue::fake();
        $this->actingAs($this->makeUser(), 'api')
            ->postJson('/whatsapp/messages/send', ['to' => '628111', 'type' => 'text', 'payload' => ['body' => 'x']])
            ->assertStatus(403);
        $this->assertSame(0, WhatsappMessage::count());
    }

    public function test_every_management_route_requires_auth()
    {
        foreach (['tokens' => 'post', 'tokens/consume' => 'post', 'broadcasts' => 'post', 'templates' => 'get'] as $uri => $m) {
            $this->json($m, "/whatsapp/$uri")->assertStatus(401);
        }
    }

    public function test_permission_name_is_configurable_module_resource_action()
    {
        Gate::define('WhatsApp.Tokens.Create', fn () => true);
        $this->actingAs($this->makeUser(), 'api')
            ->postJson('/whatsapp/tokens', ['phone' => '628111'])->assertStatus(201);
        // Holding Tokens.Create does not grant Tokens.Verify.
        $this->actingAs($this->makeUser(), 'api')
            ->postJson('/whatsapp/tokens/consume', ['phone' => '628111', 'text' => 'x'])->assertStatus(403);
    }

    // --- tokens -------------------------------------------------------------

    public function test_token_value_is_never_returned_by_the_api()
    {
        Gate::before(fn () => true);
        $res = $this->actingAs($this->makeUser(), 'api')
            ->postJson('/whatsapp/tokens', ['phone' => '628111'])->assertStatus(201);

        $res->assertJsonMissingPath('token');
        $this->assertStringNotContainsString(WhatsappToken::first()->token, $res->getContent());
    }

    public function test_tokens_are_stored_hashed_and_always_expire()
    {
        $token = WhatsApp::createToken('628111', 'otp', [], ['expires_in' => 0]);
        $row = WhatsappToken::first();

        $this->assertNotSame($token->plainToken, $row->token);
        $this->assertSame(WhatsappToken::hashCode($token->plainToken), $row->token);
        $this->assertNotNull($row->expires_at);
    }

    public function test_message_containing_many_codes_does_not_verify()
    {
        $token = WhatsApp::createToken('628111', 'otp', [], ['format' => 'numeric', 'length' => 6]);
        $spray = implode(' ', array_map(fn ($i) => str_pad((string) $i, 6, '0', STR_PAD_LEFT), range(0, 300)));

        $this->assertNull(WhatsApp::consumeToken('628111', "$spray {$token->plainToken}"));
        $this->assertNull($token->fresh()->verified_at);
    }

    public function test_phone_locks_after_max_failed_attempts_even_with_a_new_token()
    {
        config(['whatsapp.tokens.max_attempts' => 3]);
        WhatsApp::createToken('628111', 'otp', [], ['format' => 'numeric']);

        foreach (range(1, 3) as $_) {
            $this->assertNull(WhatsApp::consumeToken('628111', 'A1B2C3D4Z'));
        }

        $fresh = WhatsApp::createToken('628111', 'otp', [], ['format' => 'numeric']);
        $this->assertNull(WhatsApp::consumeToken('628111', $fresh->plainToken));
        $this->assertNull($fresh->fresh()->verified_at);
    }

    public function test_new_token_expires_older_open_tokens_for_the_phone()
    {
        $old = WhatsApp::createToken('628111', 'otp');
        $new = WhatsApp::createToken('628111', 'voucher');

        $this->assertNull(WhatsApp::consumeToken('628111', $old->plainToken));
        $this->assertNotNull(WhatsApp::consumeToken('628111', $new->plainToken));
    }

    public function test_alphanumeric_codes_always_contain_a_digit()
    {
        foreach (range(1, 200) as $_) {
            $this->assertMatchesRegularExpression('/\d/', WhatsApp::createToken('628111', 'otp', [], ['length' => 6])->plainToken);
        }
    }

    public function test_consume_endpoint_caps_text_length()
    {
        Gate::before(fn () => true);
        $this->actingAs($this->makeUser(), 'api')
            ->postJson('/whatsapp/tokens/consume', ['phone' => '628111', 'text' => str_repeat('1 ', 600)])
            ->assertStatus(422);
    }

    public function test_plain_chat_does_not_burn_attempts()
    {
        $token = WhatsApp::createToken('628111', 'otp', [], ['format' => 'numeric']);
        config(['whatsapp.tokens.max_attempts' => 1]);
        WhatsApp::consumeToken('628111', 'hello there');
        $this->assertNotNull(WhatsApp::consumeToken('628111', $token->plainToken));
    }

    public function test_token_is_single_use()
    {
        $token = WhatsApp::createToken('628111', 'otp');
        $this->assertNotNull(WhatsApp::consumeToken('628111', $token->plainToken));
        $this->assertNull(WhatsApp::consumeToken('628111', $token->plainToken));
    }

    public function test_numeric_tokens_are_not_reproducible_from_the_mt_rand_seed()
    {
        $gen = function () {
            mt_srand(1234);
            return implode(',', array_map(
                fn () => WhatsApp::createToken('628111', 'otp', [], ['format' => 'numeric', 'length' => 9])->plainToken,
                range(1, 3)
            ));
        };

        $this->assertNotSame($gen(), $gen());
    }
}
