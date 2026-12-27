<?php

use ElgiborSolution\Support\Config\LegacyConfig;

return [
    'routes' => [
        // false: the package registers no routes.
        'enabled' => true,
        'prefix' => 'whatsapp',
        // Management routes (send, broadcasts, templates, tokens, ...). Each route is
        // additionally guarded by the permission listed under 'permissions'.
        'middleware' => ['api', 'auth:api'],
        // Meta webhook routes: no auth; POST is always verified by X-Hub-Signature-256 (appended in code).
        'webhook_middleware' => ['api'],
    ],

    // Required. GET handshake is rejected while empty.
    'webhook_verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),

    // Required. Meta App Secret, used to verify webhook signatures (POST is rejected while empty)
    // and as client_secret for the onboarding token exchange.
    'app_secret' => env('WHATSAPP_APP_SECRET'),
    'client_id' => env('WHATSAPP_APP_ID'),

    // Module.Resource.Action abilities checked with `can:` on each route.
    'permissions' => [
        'templates_view' => 'WhatsApp.Templates.View',
        'templates_create' => 'WhatsApp.Templates.Create',
        'templates_edit' => 'WhatsApp.Templates.Edit',
        'templates_delete' => 'WhatsApp.Templates.Delete',
        'templates_sync' => 'WhatsApp.Templates.Sync',
        'messages_send' => 'WhatsApp.Messages.Send',
        'broadcasts_view' => 'WhatsApp.Broadcasts.View',
        'broadcasts_create' => 'WhatsApp.Broadcasts.Create',
        'broadcasts_send' => 'WhatsApp.Broadcasts.Send',
        'phone_numbers_view' => 'WhatsApp.PhoneNumbers.View',
        'phone_numbers_edit' => 'WhatsApp.PhoneNumbers.Edit',
        'flows_view' => 'WhatsApp.Flows.View',
        'flows_create' => 'WhatsApp.Flows.Create',
        'flows_edit' => 'WhatsApp.Flows.Edit',
        'flows_publish' => 'WhatsApp.Flows.Publish',
        'media_view' => 'WhatsApp.Media.View',
        'media_create' => 'WhatsApp.Media.Create',
        'media_delete' => 'WhatsApp.Media.Delete',
        'accounts_onboard' => 'WhatsApp.Accounts.Onboard',
        // Use accounts with no tenant (tenant_id null, e.g. all accounts created before 2.1). Never crosses tenants.
        'accounts_manage' => 'WhatsApp.Accounts.Manage',
        'profiles_view' => 'WhatsApp.Profiles.View',
        'profiles_edit' => 'WhatsApp.Profiles.Edit',
        'analytics_view' => 'WhatsApp.Analytics.View',
        'tokens_create' => 'WhatsApp.Tokens.Create',
        'tokens_verify' => 'WhatsApp.Tokens.Verify',
    ],

    // Account access: a user may use the accounts whose tenant_id equals the user's tenant, read by
    // elgibor-solution/laravel-support's TenantResolver::forUser() (config/elgibor.php `tenancy.user_attribute`,
    // env ELGIBOR_TENANT_USER_ATTRIBUTE, default 'tenant_id').

    'tokens' => [
        // Failed verification attempts per phone (messages carrying a code-like value
        // that does not match) before the phone is locked out for lockout_minutes.
        'max_attempts' => env('WHATSAPP_TOKEN_MAX_ATTEMPTS', 5),
        'lockout_minutes' => env('WHATSAPP_TOKEN_LOCKOUT_MINUTES', 15),
    ],

    'single_account' => [
        'enabled' => env('WHATSAPP_SINGLE_ACCOUNT', false),
        'name' => env('WHATSAPP_NAME', 'default'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'waba_id' => env('WHATSAPP_WABA_ID'),
    ],

    'broadcast' => [
        'chunk_size' => env('WHATSAPP_BROADCAST_CHUNK', 100),
        'rate_per_min' => env('WHATSAPP_BROADCAST_RPM', 60),
        // SendBroadcastChunkJob: retries after the first attempt, and seconds between attempts.
        'max_retries' => 3,
        'retry_delay_seconds' => 30,
        // whatsapp:broadcast-run re-dispatches SendMessageJob for broadcast messages still `queued` this
        // many minutes after their last update (job lost to a worker crash). 0 disables the sweep.
        'stuck_after_minutes' => env('WHATSAPP_BROADCAST_STUCK_AFTER_MINUTES', 30),
    ],

    // Queue connection for all package jobs (null = the app's default connection).
    'queue_connection' => env('WHATSAPP_QUEUE_CONNECTION'),
    // Queue name for all package jobs (null = the connection's default queue). Only a queue name:
    // set the connection with WHATSAPP_QUEUE_CONNECTION.
    'queue' => env('WHATSAPP_QUEUE', null),

    'base_url' => env('WHATSAPP_BASE_URL', 'https://graph.facebook.com/v23.0'),

    // Notification channel `whatsapp`: country code given to local numbers (leading 0) before E.164 validation.
    'notifications' => [
        'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '62'),
    ],

    // Removed env vars still set in .env (names only; checked at boot, survives config:cache).
    // WHATSAPP_TENANT_ATTRIBUTE set to its old default 'tenant_id' is inert (same as the new default).
    'removed_env' => env('WHATSAPP_TENANT_ATTRIBUTE', 'tenant_id') === 'tenant_id' ? [] : LegacyConfig::env(['WHATSAPP_TENANT_ATTRIBUTE']),
];
