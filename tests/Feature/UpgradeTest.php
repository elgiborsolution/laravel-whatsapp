<?php

namespace ESolution\WhatsApp\Tests\Feature;

use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappTemplate};
use ESolution\WhatsApp\Tests\TestCase;
use ESolution\WhatsApp\WhatsAppServiceProvider;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/** 3.0 breaks: removed keys fail loudly, routes config shape, tenancy via laravel-support, per_page cap, install command. */
class UpgradeTest extends TestCase
{
    /** @param  string  $command  artisan command in argv (LegacyConfig only warns in maintenance commands) */
    private function bootProviderAgain(bool $console, string $command = 'package:discover'): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $before = [$property->getValue($this->app), $_SERVER['argv'] ?? null];
        $property->setValue($this->app, $console);
        $_SERVER['argv'] = ['artisan', $command];
        try {
            (new WhatsAppServiceProvider($this->app))->boot();
        } finally {
            $property->setValue($this->app, $before[0]);
            $_SERVER['argv'] = $before[1];
        }
    }

    private function uris(): array
    {
        Route::getRoutes()->refreshNameLookups();

        return collect(Route::getRoutes()->getRoutes())->map->uri()->all();
    }

    public function test_untouched_old_values_are_inert(): void
    {
        config([
            'whatsapp.routes_prefix' => 'whatsapp',
            'whatsapp.routes_middleware' => ['api', 'auth:api'],
            'whatsapp.webhook_middleware' => ['api'],
            'whatsapp.tenant_attribute' => 'tenant_id',
        ]);

        $this->bootProviderAgain(console: false);
        $this->addToAssertionCount(1);
    }

    public function test_customized_removed_keys_fail_except_in_maintenance_commands(): void
    {
        config([
            'whatsapp.routes_prefix' => 'wa',
            'whatsapp.routes_middleware' => ['api', 'auth:sanctum'],
            'whatsapp.tenant_attribute' => 'company.id',
            'whatsapp.removed_env' => ['WHATSAPP_TENANT_ATTRIBUTE' => true],
        ]);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('whatsapp.routes_prefix: moved to routes.prefix', $e->getMessage());
            $this->assertStringContainsString('whatsapp.routes_middleware', $e->getMessage());
            $this->assertStringContainsString('whatsapp.tenant_attribute', $e->getMessage());
            $this->assertStringContainsString('env WHATSAPP_TENANT_ATTRIBUTE', $e->getMessage());
            $this->assertStringNotContainsString('webhook_middleware', $e->getMessage());
        }

        foreach (['whatsapp:broadcast-run', 'queue:work', 'route:cache'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'whatsapp:install');
        $this->bootProviderAgain(console: true, command: 'package:discover');
        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_whatsapp_queue_naming_a_connection_fails_except_in_maintenance_commands(): void
    {
        config(['queue.connections.redis' => ['driver' => 'redis'], 'whatsapp.queue' => 'redis']);

        try {
            $this->bootProviderAgain(console: false);
            $this->fail('expected LegacyConfigException');
        } catch (LegacyConfigException $e) {
            $this->assertStringContainsString('WHATSAPP_QUEUE_CONNECTION=redis', $e->getMessage());
        }
        foreach (['whatsapp:broadcast-run', 'queue:work', 'route:cache'] as $command) {
            try {
                $this->bootProviderAgain(console: true, command: $command);
                $this->fail("expected LegacyConfigException in {$command}");
            } catch (LegacyConfigException) {
            }
        }

        Log::spy();
        $this->bootProviderAgain(console: true, command: 'whatsapp:install');
        Log::shouldHaveReceived('warning')->once();

        // A plain queue name (no such connection) is fine.
        config(['whatsapp.queue' => 'whatsapp']);
        $this->bootProviderAgain(console: false);

        // Valid 2.2+ setup: connection set explicitly, queue named like a connection.
        config(['queue.connections.whatsapp' => ['driver' => 'redis'], 'whatsapp.queue_connection' => 'whatsapp', 'whatsapp.queue' => 'whatsapp']);
        $this->bootProviderAgain(console: false);
    }

    public function test_whatsapp_tenant_attribute_env_only_fails_when_it_differs_from_the_old_default(): void
    {
        $removedEnv = function (?string $value): array {
            if ($value === null) {
                putenv('WHATSAPP_TENANT_ATTRIBUTE');
                unset($_ENV['WHATSAPP_TENANT_ATTRIBUTE'], $_SERVER['WHATSAPP_TENANT_ATTRIBUTE']);
            } else {
                putenv("WHATSAPP_TENANT_ATTRIBUTE={$value}");
                $_ENV['WHATSAPP_TENANT_ATTRIBUTE'] = $_SERVER['WHATSAPP_TENANT_ATTRIBUTE'] = $value;
            }

            return (require __DIR__.'/../../config/whatsapp.php')['removed_env'];
        };

        try {
            $this->assertSame([], $removedEnv(null));
            $this->assertSame([], $removedEnv('tenant_id'));
            $this->assertSame(['WHATSAPP_TENANT_ATTRIBUTE' => true], $removedEnv('company.id'));
        } finally {
            $removedEnv(null);
        }
    }

    public function test_old_config_only_warns_while_its_own_install_command_runs(): void
    {
        // Declared in register() via LegacyConfig::installCommand(): any other install command still throws.
        Log::spy();
        foreach ([['whatsapp.routes_prefix' => 'wa'], ['queue.connections.redis' => ['driver' => 'redis'], 'whatsapp.queue' => 'redis']] as $old) {
            config($old);
            foreach (['gosend:install', 'laravel-email:install', 'migrate'] as $command) {
                try {
                    $this->bootProviderAgain(console: true, command: $command);
                    $this->fail("expected LegacyConfigException in {$command}");
                } catch (LegacyConfigException) {
                }
            }

            $this->bootProviderAgain(console: true, command: 'whatsapp:install');
            config(['whatsapp.routes_prefix' => null, 'whatsapp.queue' => null]);
        }
        Log::shouldHaveReceived('warning')->twice(); // once per old setting, only in whatsapp:install
    }

    public function test_prefix_and_disabling_come_from_config(): void
    {
        config(['whatsapp.routes.prefix' => '/x/wa/']);
        $this->bootProviderAgain(console: true);
        $this->assertContains('x/wa/templates', $this->uris());
        $this->assertContains('x/wa/webhook', $this->uris());
    }

    public function test_disabled_routes_register_nothing(): void
    {
        $before = count(Route::getRoutes());
        config(['whatsapp.routes' => ['enabled' => false]]);
        $this->bootProviderAgain(console: false);

        $this->assertSame($before, count(Route::getRoutes()));
    }

    public function test_per_page_is_capped_at_100_in_both_modes(): void
    {
        foreach ([false, true] as $envelope) {
            config(['elgibor.responses.envelope' => $envelope]);
            $this->assertSame(100, $this->getJson('/whatsapp/templates?per_page=5000')->assertOk()->json($envelope ? 'meta.per_page' : 'per_page'));
            $this->assertSame(100, $this->getJson('/whatsapp/broadcasts?per_page=5000')->assertOk()->json($envelope ? 'meta.per_page' : 'per_page'));
            $this->assertSame(1, $this->getJson('/whatsapp/templates?per_page=-3')->assertOk()->json($envelope ? 'meta.per_page' : 'per_page'));
        }
    }

    public function test_account_tenant_comes_from_the_elgibor_user_attribute_and_ignores_x_tenant(): void
    {
        config(['elgibor.tenancy.user_attribute' => 'company.id']);
        $mine = WhatsappAccount::create(['name' => 'a', 'phone_number_id' => 'PN1', 'access_token' => 't', 'tenant_id' => '7']);
        $other = WhatsappAccount::create(['name' => 'b', 'phone_number_id' => 'PN2', 'access_token' => 't', 'tenant_id' => '8']);
        WhatsappTemplate::create(['whatsapp_account_id' => $mine->id, 'name' => 'mine', 'language' => 'id', 'status' => 'PENDING', 'components' => []]);
        WhatsappTemplate::create(['whatsapp_account_id' => $other->id, 'name' => 'other', 'language' => 'id', 'status' => 'PENDING', 'components' => []]);
        $user = (new User)->forceFill(['id' => 5, 'tenant_id' => '8', 'company' => ['id' => 7]]);

        $names = $this->actingAs($user, 'api')->withHeader('X-Tenant', '8')->getJson('/whatsapp/templates')->assertOk()->json('data.*.name');

        $this->assertSame(['mine'], $names);
    }

    public function test_install_is_idempotent_and_force_overwrites(): void
    {
        $target = config_path('whatsapp.php');
        File::delete($target);

        try {
            $this->artisan('whatsapp:install')
                ->expectsOutputToContain('WhatsApp.Messages.Send')
                ->expectsOutputToContain('whatsapp:broadcast-run')
                ->assertSuccessful();
            $this->assertFileExists($target);

            file_put_contents($target, "<?php return ['edited' => true];\n");
            $this->artisan('whatsapp:install')->assertSuccessful();
            $this->assertStringContainsString('edited', (string) file_get_contents($target));

            $this->artisan('whatsapp:install', ['--force' => true])->assertSuccessful();
            $this->assertStringNotContainsString('edited', (string) file_get_contents($target));
        } finally {
            File::delete($target);
        }
    }
}
