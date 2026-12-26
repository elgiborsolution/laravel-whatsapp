<?php

namespace ESolution\WhatsApp;

use ElgiborSolution\Support\Config\LegacyConfig;
use Illuminate\Support\ServiceProvider;
use ESolution\WhatsApp\Services\WhatsAppService;
use ESolution\WhatsApp\Console\Commands\BroadcastRunCommand;
use ESolution\WhatsApp\Console\Commands\InstallCommand;

class WhatsAppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/whatsapp.php', 'whatsapp');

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

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->publishes([__DIR__ . '/../config/whatsapp.php' => config_path('whatsapp.php')], 'whatsapp-config');
        $this->publishes([__DIR__ . '/../database/migrations' => database_path('migrations')], 'whatsapp-migrations');

        $this->loadRoutesFrom(__DIR__ . '/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([BroadcastRunCommand::class, InstallCommand::class]);
        }
    }
}
