<?php

namespace ESolution\WhatsApp;

use ElgiborSolution\Support\Config\LegacyConfig;
use ElgiborSolution\Support\Exceptions\LegacyConfigException;
use Illuminate\Support\ServiceProvider;
use ESolution\WhatsApp\Services\WhatsAppService;
use ESolution\WhatsApp\Console\Commands\BroadcastRunCommand;
use ESolution\WhatsApp\Console\Commands\InstallCommand;
use ESolution\WhatsApp\Notifications\WhatsAppChannel;
use Illuminate\Notifications\ChannelManager;

class WhatsAppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/whatsapp.php', 'whatsapp');
        // Old config only warns while whatsapp:install runs (plus laravel-support's maintenance commands).
        LegacyConfig::installCommand('whatsapp', 'whatsapp:install');

        $this->app->singleton(WhatsAppService::class, function ($app) {
            return new WhatsAppService(config('whatsapp'));
        });

        foreach (
            [
                Services\TechProvider\AssetService::class,
                Services\TechProvider\FlowsService::class,
                Services\TechProvider\MediaService::class,
                Services\TechProvider\OnboardingService::class,
                Services\TechProvider\ProfileService::class,
                Services\TechProvider\AnalyticsService::class,
            ] as $service
        ) {
            $this->app->singleton($service, function ($app) use ($service) {
                return new $service(config('whatsapp'));
            });
        }
    }

    public function boot(): void
    {
        // Removed in 3.0 (UPGRADE.md): customized values fail loudly; only maintenance commands warn.
        LegacyConfig::assertAbsent('elgibor-solution/laravel-whatsapp-meta', 'whatsapp', [
            'routes_prefix' => ['moved to routes.prefix', 'whatsapp'],
            'routes_middleware' => ['moved to routes.middleware', ['api', 'auth:api']],
            'webhook_middleware' => ['moved to routes.webhook_middleware', ['api']],
            'tenant_attribute' => ['set ELGIBOR_TENANT_USER_ATTRIBUTE (config elgibor.tenancy.user_attribute) instead', 'tenant_id'],
        ], [
            'WHATSAPP_TENANT_ATTRIBUTE' => 'renamed to ELGIBOR_TENANT_USER_ATTRIBUTE (laravel-support tenancy)',
        ]);

        // The pre-2.2 meaning (WHATSAPP_QUEUE = a connection, used while no queue_connection is set) is gone:
        // fail loudly instead of silently queueing on a same-named queue of the default connection.
        // With WHATSAPP_QUEUE_CONNECTION set, any queue name is valid. Same policy as assertAbsent().
        $queue = config('whatsapp.queue');
        if (config('whatsapp.queue_connection') === null && is_string($queue) && array_key_exists($queue, (array) config('queue.connections'))) {
            LegacyConfig::raise(new LegacyConfigException(
                "elgibor-solution/laravel-whatsapp-meta: config whatsapp.queue (WHATSAPP_QUEUE) is '{$queue}', the name of a queue connection. "
                ."It is only a queue name since 3.0: set WHATSAPP_QUEUE_CONNECTION={$queue} and WHATSAPP_QUEUE to a queue name (or unset it). See UPGRADE.md.",
            ), 'whatsapp');
        }

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->publishes([__DIR__ . '/../config/whatsapp.php' => config_path('whatsapp.php')], 'whatsapp-config');
        $this->publishes([__DIR__ . '/../database/migrations' => database_path('migrations')], 'whatsapp-migrations');

        $this->loadRoutesFrom(__DIR__ . '/routes.php');

        // Notification channel `whatsapp` (the class name works in via() too).
        $this->callAfterResolving(ChannelManager::class, fn (ChannelManager $channels) => $channels->extend(
            WhatsAppChannel::NAME, fn ($app) => $app->make(WhatsAppChannel::class),
        ));

        if ($this->app->runningInConsole()) {
            $this->commands([BroadcastRunCommand::class, InstallCommand::class]);
        }
    }
}
