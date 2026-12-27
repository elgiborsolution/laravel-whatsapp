<?php

namespace ESolution\WhatsApp\Tests;

use ElgiborSolution\Support\SupportServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use ESolution\WhatsApp\WhatsAppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    public const APP_SECRET = 'test-app-secret';

    /** Most tests exercise behaviour, not auth: act as a user holding every ability. */
    protected bool $actAsAdmin = true;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->actAsAdmin) {
            Gate::before(fn () => true);
            $this->actingAs($this->makeUser(), 'api');
        }
    }

    protected function makeUser(): User
    {
        return (new User())->forceFill(['id' => 1]);
    }

    /** POST a webhook payload signed the way Meta signs it. */
    protected function postWebhook(array $payload, ?string $secret = self::APP_SECRET)
    {
        $body = json_encode($payload);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($secret !== null) {
            $server['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', $body, $secret);
        }

        return $this->call('POST', '/whatsapp/webhook', [], [], [], $server, $body);
    }

    protected function getPackageProviders($app)
    {
        return [
            SupportServiceProvider::class,
            WhatsAppServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        config()->set('database.default', 'testing');
        config()->set('database.connections.testing', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
        // Optional real-DB run (CI database job): TEST_DB_DRIVER=pgsql|mysql plus DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD
        if ($driver = env('TEST_DB_DRIVER')) {
            config()->set('database.connections.testing', array_merge(config("database.connections.{$driver}"), [
                'host' => env('DB_HOST'), 'port' => env('DB_PORT'), 'database' => env('DB_DATABASE'),
                'username' => env('DB_USERNAME'), 'password' => env('DB_PASSWORD'),
            ]));
        }

        // Mock Meta Webhook Token
        config()->set('whatsapp.webhook_verify_token', 'test-token');
        config()->set('whatsapp.app_secret', self::APP_SECRET);
        config()->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);
    }

    protected function defineDatabaseMigrations()
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }
}
