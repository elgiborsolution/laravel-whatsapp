<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappBroadcast, WhatsappTemplate};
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
        Http::fake(['*' => Http::response(['id' => 'm1'])]);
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
}
