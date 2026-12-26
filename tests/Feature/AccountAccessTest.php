<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappBroadcast, WhatsappTemplate, WhatsappToken};
use ESolution\WhatsApp\Services\WhatsAppService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use ESolution\WhatsApp\Tests\TestCase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class AccountAccessTest extends TestCase
{
    protected bool $actAsAdmin = false;

    private array $abilities = [];

    protected function setUp(): void
    {
        parent::setUp();
        Gate::before(fn ($user, string $ability) => in_array($ability, $user->abilities ?? [], true) ?: null);
        Queue::fake();
    }

    private function user(?string $tenant, array $abilities = ['WhatsApp.Messages.Send', 'WhatsApp.Media.View', 'WhatsApp.Templates.View', 'WhatsApp.Templates.Edit', 'WhatsApp.Broadcasts.View', 'WhatsApp.Broadcasts.Send']): User
    {
        $u = (new User())->forceFill(['id' => random_int(1, 1_000_000), 'tenant_id' => $tenant]);
        $u->abilities = $abilities;

        return $u;
    }

    private function account(string $pn, ?string $tenant): WhatsappAccount
    {
        return WhatsappAccount::create(['name' => $pn, 'phone_number_id' => $pn, 'access_token' => 't', 'tenant_id' => $tenant]);
    }

    private function send(User $u, ?int $accountId)
    {
        return $this->actingAs($u, 'api')->postJson('/whatsapp/messages/send', array_filter(['whatsapp_account_id' => $accountId]) + ['to' => '628', 'type' => 'text', 'payload' => ['body' => 'x']]);
    }

    public function test_user_can_only_use_accounts_of_their_tenant(): void
    {
        $a = $this->account('PN1', '1');
        $b = $this->account('PN2', '2');
        $u = $this->user('1');
        Http::fake(['*' => Http::response(['id' => 'm1'])]);

        $this->send($u, $a->id)->assertOk();
        $this->send($u, $b->id)->assertNotFound();
        $this->actingAs($u, 'api')->getJson("/whatsapp/accounts/{$a->id}/media/m1")->assertOk();
        $this->actingAs($u, 'api')->getJson("/whatsapp/accounts/{$b->id}/media/m1")->assertNotFound();
    }

    public function test_default_account_is_picked_among_accessible_accounts(): void
    {
        $this->account('PN-OTHER', '2')->update(['is_default' => true]);
        $mine = $this->account('PN-MINE', '1');

        $this->send($this->user('1'), null)->assertOk();
        $this->assertDatabaseHas('whatsapp_messages', ['whatsapp_account_id' => $mine->id]);
        $this->send($this->user('3'), null)->assertNotFound();
    }

    public function test_unowned_account_is_admin_only(): void
    {
        $legacy = $this->account('PN0', null);

        $this->send($this->user('1'), $legacy->id)->assertNotFound();
        $this->send($this->user(null), $legacy->id)->assertNotFound();
        $this->send($this->user('1', ['WhatsApp.Messages.Send', 'WhatsApp.Accounts.Manage']), $legacy->id)->assertOk();
    }

    public function test_manage_permission_does_not_cross_tenants(): void
    {
        $b = $this->account('PN2', '2');
        $this->send($this->user('1', ['WhatsApp.Messages.Send', 'WhatsApp.Accounts.Manage']), $b->id)->assertNotFound();
    }

    public function test_templates_and_broadcasts_are_scoped_to_accessible_accounts(): void
    {
        $a = $this->account('PN1', '1');
        $b = $this->account('PN2', '2');
        $mine = WhatsappTemplate::create(['whatsapp_account_id' => $a->id, 'name' => 'mine', 'language' => 'en', 'status' => 'APPROVED', 'components' => []]);
        $theirs = WhatsappTemplate::create(['whatsapp_account_id' => $b->id, 'name' => 'theirs', 'language' => 'en', 'status' => 'APPROVED', 'components' => []]);
        $bc = WhatsappBroadcast::create(['whatsapp_account_id' => $b->id, 'name' => 'b', 'type' => 'text', 'payload' => [], 'status' => 'draft']);
        $u = $this->user('1');

        $this->actingAs($u, 'api')->getJson('/whatsapp/templates')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $mine->id);
        $this->actingAs($u, 'api')->getJson("/whatsapp/templates/{$theirs->id}")->assertNotFound();
        $this->actingAs($u, 'api')->putJson("/whatsapp/templates/{$theirs->id}", ['name' => 'x'])->assertNotFound();
        $this->actingAs($u, 'api')->getJson('/whatsapp/broadcasts')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($u, 'api')->postJson("/whatsapp/broadcasts/{$bc->id}/pause")->assertNotFound();
    }

    public function test_inbound_webhook_message_is_mapped_to_its_account(): void
    {
        $a = $this->account('67890', '1');
        $this->postWebhook(['object' => 'whatsapp_business_account', 'entry' => [['id' => 'W', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '67890'],
            'messages' => [['from' => '628111', 'id' => 'wamid.MAP', 'type' => 'text', 'text' => ['body' => 'hi']]],
        ]]]]]])->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', ['wa_message_id' => 'wamid.MAP', 'whatsapp_account_id' => $a->id]);
    }

    private function admin(?string $tenant): User
    {
        return $this->user($tenant, ['WhatsApp.PhoneNumbers.View', 'WhatsApp.PhoneNumbers.Edit', 'WhatsApp.Profiles.View', 'WhatsApp.Profiles.Edit',
            'WhatsApp.Analytics.View', 'WhatsApp.Media.View', 'WhatsApp.Media.Delete', 'WhatsApp.Flows.Edit', 'WhatsApp.Flows.Publish',
            'WhatsApp.Templates.View', 'WhatsApp.Templates.Create', 'WhatsApp.Broadcasts.View', 'WhatsApp.Broadcasts.Create',
            'WhatsApp.Tokens.Create', 'WhatsApp.Tokens.Verify']);
    }

    public function test_phone_number_routes_only_accept_the_accounts_own_number(): void
    {
        $a = WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN1', 'waba_id' => 'W1', 'access_token' => 't', 'tenant_id' => '1']);
        $this->account('PN2', '2');
        $u = $this->admin('1');
        Http::fake(['*' => Http::response(['success' => true])]);
        $routes = [['GET', 'phone-numbers/%s', []], ['POST', 'phone-numbers/%s/register', ['pin' => '123456']], ['POST', 'phone-numbers/%s/verify', ['code' => '1']],
            ['GET', 'profile/%s', []], ['POST', 'profile/%s', ['about' => 'x']], ['GET', 'phone-numbers/%s/health', []]];

        foreach ($routes as [$m, $path, $data]) {
            $this->actingAs($u, 'api')->json($m, "/whatsapp/accounts/{$a->id}/".sprintf($path, 'PN2'), $data)->assertNotFound();
        }
        Http::assertNothingSent();
        foreach ($routes as [$m, $path, $data]) {
            $this->assertNotSame(404, $this->actingAs($u, 'api')->json($m, "/whatsapp/accounts/{$a->id}/".sprintf($path, 'PN1'), $data)->status(), "$m $path own number");
        }
    }

    public function test_media_is_scoped_to_the_accounts_phone_number_at_graph(): void
    {
        $a = $this->account('PN1', '1');
        // Graph only serves/deletes media uploaded on the phone_number_id passed with the call.
        Http::fake(fn (HttpRequest $r) => str_contains($r->url(), 'mine') && str_contains($r->url(), 'phone_number_id=PN1')
            ? Http::response(['id' => 'mine', 'url' => 'https://x']) : Http::response(['error' => ['message' => 'not found']], 400));
        $u = $this->admin('1');

        $this->actingAs($u, 'api')->getJson("/whatsapp/accounts/{$a->id}/media/mine")->assertOk();
        $this->actingAs($u, 'api')->getJson("/whatsapp/accounts/{$a->id}/media/theirs")->assertNotFound();
        $this->actingAs($u, 'api')->deleteJson("/whatsapp/accounts/{$a->id}/media/theirs")->assertNotFound();
        $this->actingAs($u, 'api')->deleteJson("/whatsapp/accounts/{$a->id}/media/mine")->assertOk();
    }

    public function test_flow_routes_require_a_flow_of_the_accounts_waba(): void
    {
        $a = WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN1', 'waba_id' => 'W1', 'access_token' => 't', 'tenant_id' => '1']);
        Http::fake(fn (HttpRequest $r) => match (true) {
            $r->method() === 'GET' && str_contains($r->url(), '/mine') => Http::response(['id' => 'mine', 'whatsapp_business_account' => ['id' => 'W1']]),
            $r->method() === 'GET' => Http::response(['id' => 'theirs', 'whatsapp_business_account' => ['id' => 'W2']]),
            default => Http::response(['success' => true]),
        });
        $u = $this->admin('1');

        $this->actingAs($u, 'api')->postJson("/whatsapp/accounts/{$a->id}/flows/theirs/publish")->assertNotFound();
        $this->actingAs($u, 'api')->post("/whatsapp/accounts/{$a->id}/flows/theirs/assets", ['file' => UploadedFile::fake()->createWithContent('f.json', '{}')], ['Accept' => 'application/json'])->assertNotFound();
        Http::assertNotSent(fn (HttpRequest $r) => $r->method() === 'POST');
        $this->actingAs($u, 'api')->postJson("/whatsapp/accounts/{$a->id}/flows/mine/publish")->assertOk()->assertJson(['success' => true]);
    }

    public function test_single_account_mode_does_not_widen_template_or_broadcast_scope(): void
    {
        config(['whatsapp.single_account' => ['enabled' => true, 'name' => 'env', 'phone_number_id' => 'ENV', 'access_token' => 't']]);
        $b = $this->account('PN2', '2');
        $tpl = WhatsappTemplate::create(['whatsapp_account_id' => $b->id, 'name' => 't', 'language' => 'en', 'status' => 'APPROVED', 'components' => []]);
        WhatsappBroadcast::create(['whatsapp_account_id' => $b->id, 'name' => 'b', 'type' => 'text', 'payload' => [], 'status' => 'draft']);
        $a = $this->admin('1');

        $this->actingAs($a, 'api')->getJson('/whatsapp/templates')->assertJsonCount(0, 'data');
        $this->actingAs($a, 'api')->getJson("/whatsapp/templates/{$tpl->id}")->assertNotFound();
        $this->actingAs($a, 'api')->getJson('/whatsapp/broadcasts')->assertJsonCount(0, 'data');
        $this->actingAs($this->admin('2'), 'api')->getJson('/whatsapp/templates')->assertJsonCount(1, 'data');
    }

    public function test_tokens_are_tenant_scoped(): void
    {
        $a = $this->admin('1');
        $b = $this->admin('2');
        $tokA = app(WhatsAppService::class)->createToken('628111', 'otp', [], ['tenant_id' => '1']);

        // tenant 2 creating a token for the same phone must not expire tenant 1's, nor verify it
        $this->actingAs($b, 'api')->postJson('/whatsapp/tokens', ['phone' => '628111'])->assertCreated();
        $this->actingAs($b, 'api')->postJson('/whatsapp/tokens/consume', ['phone' => '628111', 'text' => $tokA->plainToken])->assertNotFound();
        $this->actingAs($a, 'api')->postJson('/whatsapp/tokens/consume', ['phone' => '628111', 'text' => $tokA->plainToken])->assertOk();
        $this->assertSame('2', WhatsappToken::where('id', '!=', $tokA->id)->value('tenant_id'));
    }

    public function test_inbound_code_only_verifies_tokens_of_the_receiving_accounts_tenant(): void
    {
        $this->account('67890', '1');
        $other = app(WhatsAppService::class)->createToken('628111', 'otp', [], ['tenant_id' => '2']);
        $inbound = fn (string $id) => ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'W', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '67890'],
            'messages' => [['from' => '628111', 'id' => $id, 'type' => 'text', 'text' => ['body' => $other->plainToken]]],
        ]]]]]];

        $this->postWebhook($inbound('wamid.T1'))->assertOk();
        $this->assertNull($other->fresh()->verified_at);

        $mine = app(WhatsAppService::class)->createToken('628111', 'otp', [], ['tenant_id' => '1']);
        $this->postWebhook(array_replace_recursive($inbound('wamid.T2'), ['entry' => [['changes' => [['value' => ['messages' => [['text' => ['body' => $mine->plainToken]]]]]]]]]))->assertOk();
        $this->assertNotNull($mine->fresh()->verified_at);
    }
}
