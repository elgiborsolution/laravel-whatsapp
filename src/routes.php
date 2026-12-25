<?php

use Illuminate\Support\Facades\Route;
use ESolution\WhatsApp\Http\Middleware\VerifyWebhookSignature;
use ESolution\WhatsApp\Http\Controllers\{
    WebhookController,
    TemplateController,
    MessageController,
    BroadcastController,
    AssetController,
    FlowsController,
    MediaController,
    OnboardingController,
    ProfileController,
    AnalyticsController,
    TokenController
};

$prefix = config('whatsapp.routes_prefix', 'whatsapp');
$can = fn (string $key) => 'can:' . config("whatsapp.permissions.$key");

// Meta webhook: unauthenticated, POST verified by X-Hub-Signature-256.
Route::middleware(config('whatsapp.webhook_middleware', ['api']))
    ->prefix($prefix)
    ->group(function () {
        Route::get('webhook', [WebhookController::class, 'verify']);
        Route::post('webhook', [WebhookController::class, 'handle'])->middleware(VerifyWebhookSignature::class);
    });

Route::middleware(config('whatsapp.routes_middleware', ['api', 'auth:api']))
    ->prefix($prefix)
    ->group(function () use ($can) {
        Route::get('templates', [TemplateController::class, 'index'])->middleware($can('templates_view'));
        Route::post('templates', [TemplateController::class, 'store'])->middleware($can('templates_create'));
        Route::get('templates/{id}', [TemplateController::class, 'show'])->middleware($can('templates_view'));
        Route::put('templates/{id}', [TemplateController::class, 'update'])->middleware($can('templates_edit'));
        Route::delete('templates/{id}', [TemplateController::class, 'destroy'])->middleware($can('templates_delete'));
        Route::post('templates/{id}/sync', [TemplateController::class, 'syncFromMeta'])->middleware($can('templates_sync'));

        Route::post('messages/send', [MessageController::class, 'send'])->middleware($can('messages_send'));

        Route::get('broadcasts', [BroadcastController::class, 'index'])->middleware($can('broadcasts_view'));
        Route::post('broadcasts', [BroadcastController::class, 'store'])->middleware($can('broadcasts_create'));
        Route::post('broadcasts/{id}/schedule', [BroadcastController::class, 'schedule'])->middleware($can('broadcasts_send'));
        Route::post('broadcasts/{id}/pause', [BroadcastController::class, 'pause'])->middleware($can('broadcasts_send'));
        Route::post('broadcasts/{id}/resume', [BroadcastController::class, 'resume'])->middleware($can('broadcasts_send'));

        // Tech Provider Assets
        Route::get('accounts/{account}/phone-numbers', [AssetController::class, 'index'])->middleware($can('phone_numbers_view'));
        Route::get('accounts/{account}/phone-numbers/{phoneNumberId}', [AssetController::class, 'show'])->middleware($can('phone_numbers_view'));
        Route::post('accounts/{account}/phone-numbers/{phoneNumberId}/register', [AssetController::class, 'register'])->middleware($can('phone_numbers_edit'));
        Route::post('accounts/{account}/phone-numbers/{phoneNumberId}/verify', [AssetController::class, 'verify'])->middleware($can('phone_numbers_edit'));

        // Tech Provider Flows
        Route::get('accounts/{account}/flows', [FlowsController::class, 'index'])->middleware($can('flows_view'));
        Route::post('accounts/{account}/flows', [FlowsController::class, 'store'])->middleware($can('flows_create'));
        Route::post('accounts/{account}/flows/{flowId}/assets', [FlowsController::class, 'updateAsset'])->middleware($can('flows_edit'));
        Route::post('accounts/{account}/flows/{flowId}/publish', [FlowsController::class, 'publish'])->middleware($can('flows_publish'));

        // Tech Provider Media
        Route::post('accounts/{account}/media', [MediaController::class, 'store'])->middleware($can('media_create'));
        Route::get('accounts/{account}/media/{mediaId}', [MediaController::class, 'show'])->middleware($can('media_view'));
        Route::delete('accounts/{account}/media/{mediaId}', [MediaController::class, 'destroy'])->middleware($can('media_delete'));

        // Tech Provider Onboarding
        Route::post('onboarding/exchange-token', [OnboardingController::class, 'exchangeToken'])->middleware($can('accounts_onboard'));
        Route::post('onboarding/debug-token', [OnboardingController::class, 'debugToken'])->middleware($can('accounts_onboard'));

        // Tech Provider Profile
        Route::get('accounts/{account}/profile/{phoneNumberId}', [ProfileController::class, 'show'])->middleware($can('profiles_view'));
        Route::post('accounts/{account}/profile/{phoneNumberId}', [ProfileController::class, 'update'])->middleware($can('profiles_edit'));

        // Tech Provider Analytics
        Route::get('accounts/{account}/analytics', [AnalyticsController::class, 'wabaMetrics'])->middleware($can('analytics_view'));
        Route::get('accounts/{account}/phone-numbers/{phoneNumberId}/health', [AnalyticsController::class, 'phoneHealth'])->middleware($can('analytics_view'));

        // Inbound Tokens
        Route::post('tokens', [TokenController::class, 'store'])->middleware($can('tokens_create'));
        Route::post('tokens/consume', [TokenController::class, 'consume'])->middleware($can('tokens_verify'));
    });
