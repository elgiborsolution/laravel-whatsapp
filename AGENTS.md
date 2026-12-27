# elgibor-solution/laravel-whatsapp-meta

Laravel package for the Meta WhatsApp Business Cloud API: send messages, templates, broadcasts, multi-account with tenant scoping, signed webhooks, inbound OTP/voucher tokens and Tech Provider endpoints.

## Install

```bash
composer require elgibor-solution/laravel-whatsapp-meta
php artisan whatsapp:install    # publishes config/whatsapp.php (idempotent, --force overwrites), prints next steps
php artisan migrate
```

- Requires PHP ^8.3, Laravel 12/13 and `elgibor-solution/laravel-support` ^1.1 (routes, tenancy, envelope, LegacyConfig).

- Migrations are **auto-loaded** (`loadMigrationsFrom`); `--tag=whatsapp-migrations` only copies them if you want to own them.
- Required env: `WHATSAPP_APP_SECRET` (webhook POSTs get 401 while empty), `WHATSAPP_WEBHOOK_VERIFY_TOKEN`
  (GET handshake 403 while empty). `WHATSAPP_APP_ID` only for onboarding. Single-account mode:
  `WHATSAPP_SINGLE_ACCOUNT=true`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_WABA_ID`.
- Schedule `whatsapp:broadcast-run` every minute; run a queue worker (sends are queued).
- Provider `ESolution\WhatsApp\WhatsAppServiceProvider` and alias `WhatsApp` are auto-discovered.

## Public API

- Facade `ESolution\WhatsApp\Facades\WhatsApp` → `ESolution\WhatsApp\Services\WhatsAppService` (singleton). Graph calls
  return the decoded JSON array and throw `RuntimeException` on a non-2xx response (30 s timeout, `base_url` default `https://graph.facebook.com/v23.0`):
  - `sendText(WhatsappAccount $acc, string $to, string $text, ?bool $previewUrl = null): array`
  - `sendTemplate($acc, string $to, string $templateName, string $lang = 'id_ID', array $components = []): array`
  - `sendMedia($acc, $to, string $mediaType, array $mediaPayload)`, `sendLocation($acc, $to, float $lat, float $lng, ?string $name = null, ?string $address = null)`,
    `sendInteractive($acc, $to, array $interactive)`, `sendReaction($acc, $to, string $messageId, string $emoji)`, `markAsRead($acc, string $messageId)`, `sendRaw($acc, array $body)`
  - `listTemplates($acc, int $limit = 100, ?string $after = null)`, `createTemplate($acc, array $data)`, `getTemplate($acc, string $templateId)`, `deleteTemplate($acc, string $name, string $language): bool`
  - `createToken(string $phone, string $type = 'otp', array $metadata = [], array $options = []): WhatsappToken`
    (options: `expires_in` minutes (10), `length`, `format` alphanumeric|numeric|uuid, `tenant_id`; plain code only on `$token->plainToken`)
  - `consumeToken(string $phone, string $text, ?string $tenantId = null): ?WhatsappToken`
- Models (`ESolution\WhatsApp\Models\`): `WhatsappAccount` (`resolve(?int $id)` unchecked, `resolveFor(?Authenticatable $user, ?int $id)`
  tenant-checked, scope `accessibleBy($user)`, `ownsPhoneNumber()`), `WhatsappTemplate` and `WhatsappBroadcast`
  (scope `accessibleBy($user)` via their account), `WhatsappBroadcastRecipient`, `WhatsappMessage`, `WhatsappToken`.
- Tech Provider services (`ESolution\WhatsApp\Services\TechProvider\`, singletons): `AssetService`, `FlowsService`, `MediaService`,
  `OnboardingService`, `ProfileService`, `AnalyticsService`.
- Jobs: `SendMessageJob` (tries 3, backoff 30 s; first claims the message `queued`/`retrying` → `sending` and skips it otherwise, so duplicate jobs never double-send; failed attempt → `retrying`, last → `failed` with `error_*`),
  `SendBroadcastChunkJob` (1 + `broadcast.max_retries` tries, `broadcast.retry_delay_seconds` backoff; claims each recipient atomically `pending` → `queued`, reverts to `pending` if queueing fails), `ForwardWebhookJob` (tries 3, 30 s timeout).
- Command: `whatsapp:install {--force}` publishes `whatsapp-config`, prints the permissions and next steps.
- Command: `whatsapp:broadcast-run {--id=}` enqueues due `scheduled`/`running` broadcasts in chunks, then re-dispatches
  `SendMessageJob` for broadcast messages still `queued` after `broadcast.stuck_after_minutes` (job lost to a worker crash;
  claimed by a conditional `updated_at` update, so concurrent runs dispatch once).
- Phone numbers are normalized: non-digits stripped, leading `0` → `62`.

Routes (`config('whatsapp.routes')`: prefix default `whatsapp`; management routes = `PackageRoutes::api()` with
`routes.middleware` + `can:<ability>`; webhook = `PackageRoutes::webhooks()` with `routes.webhook_middleware` +
`VerifyWebhookSignature` on POST; `routes.enabled = false` registers nothing).
Full request/response schemas: `docs/openapi.json` (OpenAPI 3.1).

| Method | Path | Ability | Purpose |
|---|---|---|---|
| GET | `/webhook` | none (verify token) | Meta subscription handshake |
| POST | `/webhook` | none (`X-Hub-Signature-256`) | Meta statuses + inbound messages |
| GET | `/templates`, `/templates/{id}` | `WhatsApp.Templates.View` | List / show |
| POST | `/templates` | `WhatsApp.Templates.Create` | Create |
| PUT | `/templates/{id}` | `WhatsApp.Templates.Edit` | Update |
| DELETE | `/templates/{id}` | `WhatsApp.Templates.Delete` | Delete |
| POST | `/templates/{id}/sync` | `WhatsApp.Templates.Sync` | Pull from Meta |
| POST | `/messages/send` | `WhatsApp.Messages.Send` | Queue a message |
| GET | `/broadcasts` | `WhatsApp.Broadcasts.View` | List |
| POST | `/broadcasts` | `WhatsApp.Broadcasts.Create` | Create |
| POST | `/broadcasts/{id}/schedule\|pause\|resume` | `WhatsApp.Broadcasts.Send` | Control dispatch |
| GET | `/accounts/{account}/phone-numbers[/{phoneNumberId}]` | `WhatsApp.PhoneNumbers.View` | Read numbers |
| POST | `/accounts/{account}/phone-numbers/{phoneNumberId}/register\|verify` | `WhatsApp.PhoneNumbers.Edit` | Register / verify |
| GET | `/accounts/{account}/flows` | `WhatsApp.Flows.View` | List flows |
| POST | `/accounts/{account}/flows` | `WhatsApp.Flows.Create` | Create flow |
| POST | `/accounts/{account}/flows/{flowId}/assets` | `WhatsApp.Flows.Edit` | Upload flow JSON |
| POST | `/accounts/{account}/flows/{flowId}/publish` | `WhatsApp.Flows.Publish` | Publish flow |
| POST | `/accounts/{account}/media` | `WhatsApp.Media.Create` | Upload media |
| GET | `/accounts/{account}/media/{mediaId}` | `WhatsApp.Media.View` | Media metadata |
| DELETE | `/accounts/{account}/media/{mediaId}` | `WhatsApp.Media.Delete` | Delete media |
| POST | `/onboarding/exchange-token\|debug-token` | `WhatsApp.Accounts.Onboard` | Embedded signup |
| GET / POST | `/accounts/{account}/profile/{phoneNumberId}` | `WhatsApp.Profiles.View` / `.Edit` | Business profile |
| GET | `/accounts/{account}/analytics`, `/accounts/{account}/phone-numbers/{phoneNumberId}/health` | `WhatsApp.Analytics.View` | Metrics / quality |
| POST | `/tokens` | `WhatsApp.Tokens.Create` | Create inbound token (code not returned) |
| POST | `/tokens/consume` | `WhatsApp.Tokens.Verify` | Verify a code from text |

`{account}` binds only accounts the user may use (404 otherwise). `WhatsApp.Accounts.Manage` is checked by
`WhatsappAccount::accessibleBy()` (no route of its own): it allows accounts with `tenant_id = null`.
The user's tenant is `app(TenantResolver::class)->forUser($user)` (laravel-support, `elgibor.tenancy.user_attribute`);
`X-Tenant` is never read. `per_page` (templates, broadcasts) is clamped to 1..100.

Responses: `config('elgibor.responses.envelope')` (`ELGIBOR_RESPONSE_ENVELOPE`, default false). Off = byte-identical to
2.4 (golden fixtures `tests/Fixtures/legacy/responses.json`). On = `ApiResponse::success|created|paginated|error`
(old body → `data`, paginator → `data` + `meta`, errors rendered by laravel-support on the `api()` routes). The
webhook keeps Meta's format in both modes.

## Config (`config/whatsapp.php`)

| Key | Meaning |
|---|---|
| `routes.enabled` | `false` registers no routes. |
| `routes.prefix` | Route prefix (default `whatsapp`; required while enabled). |
| `routes.middleware` | Management route middleware, default `['api', 'auth:api']`. |
| `routes.webhook_middleware` | Webhook middleware, default `['api']` (signature check always added to POST). |
| `webhook_verify_token` | Expected `hub_verify_token` for the GET handshake. |
| `app_secret` | Meta App Secret: webhook HMAC key and onboarding `client_secret`. |
| `client_id` | Meta App id for onboarding. |
| `permissions` | Route key → ability map (25 entries, below). |
| `tokens.max_attempts`, `tokens.lockout_minutes` | Failed code attempts per phone before lockout (5) and window (15 min). |
| `single_account.*` | `.env`-defined account (`enabled`, `name`, `phone_number_id`, `access_token`, `waba_id`). |
| `broadcast.chunk_size`, `broadcast.rate_per_min` | Defaults for new broadcasts (100, 60). |
| `broadcast.max_retries`, `broadcast.retry_delay_seconds` | `SendBroadcastChunkJob` retries after the first attempt (3) and seconds between attempts (30). |
| `broadcast.stuck_after_minutes` | `broadcast-run` re-dispatches broadcast messages still `queued` this long (30, `WHATSAPP_BROADCAST_STUCK_AFTER_MINUTES`; 0 = off). |
| `queue_connection` | Queue connection for all package jobs (`WHATSAPP_QUEUE_CONNECTION`, null = app default). |
| `queue` | Queue name for all package jobs (`WHATSAPP_QUEUE`); only a queue name. While `queue_connection` is null, a value equal to a `queue.connections` key throws `LegacyConfigException` at boot (`LegacyConfig::raise`, same policy as removed keys). |
| `base_url` | Graph API base URL (default `https://graph.facebook.com/v23.0`). |
| `removed_env` | `LegacyConfig::env(['WHATSAPP_TENANT_ATTRIBUTE'])` unless it equals the old default `tenant_id` (names of removed env vars still set). |

Removed in 3.0, checked by `LegacyConfig::assertAbsent()` first in `boot()` (customized → `LegacyConfigException`,
maintenance commands only warn): `routes_prefix`, `routes_middleware`, `webhook_middleware`, `tenant_attribute`, env
`WHATSAPP_TENANT_ATTRIBUTE`. See UPGRADE.md.

## Permissions

`WhatsApp.Templates.View`, `WhatsApp.Templates.Create`, `WhatsApp.Templates.Edit`, `WhatsApp.Templates.Delete`,
`WhatsApp.Templates.Sync`, `WhatsApp.Messages.Send`, `WhatsApp.Broadcasts.View`, `WhatsApp.Broadcasts.Create`,
`WhatsApp.Broadcasts.Send`, `WhatsApp.PhoneNumbers.View`, `WhatsApp.PhoneNumbers.Edit`, `WhatsApp.Flows.View`,
`WhatsApp.Flows.Create`, `WhatsApp.Flows.Edit`, `WhatsApp.Flows.Publish`, `WhatsApp.Media.View`, `WhatsApp.Media.Create`,
`WhatsApp.Media.Delete`, `WhatsApp.Accounts.Onboard`, `WhatsApp.Accounts.Manage`, `WhatsApp.Profiles.View`,
`WhatsApp.Profiles.Edit`, `WhatsApp.Analytics.View`, `WhatsApp.Tokens.Create`, `WhatsApp.Tokens.Verify`.
Names come from `config('whatsapp.permissions')`; README has the `authentication:sync-permissions` command.

## Events

Class events only (`ESolution\WhatsApp\Events\`, `Dispatchable`, dispatched synchronously; listen per class):
- `TokenVerified(public readonly WhatsappToken $token)`: fired once when `consumeToken()` matches (from
  `POST /tokens/consume` or an inbound webhook text message); the token is marked verified atomically first.
  Filter by `$event->token->type`; tenant in `$event->token->tenant_id`.
- `CallPermissionUpdated(string $from, string $status (approved|declined), ?CarbonInterface $expiresAt, ?string $responseSource,
  ?string $phoneNumberId, ?string $contextMessageId, ?string $templateName, array $raw, ?string $tenantId)`: fired for
  inbound `interactive.type = call_permission_reply` messages; `$tenantId` = receiving account's tenant.
No string events (`grep -rn "event('" src` is empty).

Webhook `POST /webhook`: `X-Hub-Signature-256` (HMAC-SHA256 of the raw body with `app_secret`, `hash_equals`) is verified
before anything else; 401 otherwise. Statuses update `whatsapp_messages` and `whatsapp_broadcast_recipients` without
downgrading (sent < delivered < read; `failed` always applies; timestamps first-write-wins). Inbound messages are
stored once per Meta message id (check-then-insert, not a unique index). If the receiving account has
`webhook_forward_url`, the raw payload is forwarded by a queued `ForwardWebhookJob`.

## Notification channel

- `ESolution\WhatsApp\Notifications\WhatsAppChannel` (name `whatsapp`, `WhatsAppChannel::NAME`; registered with
  `ChannelManager::extend` in the provider). `send($notifiable, $notification): WhatsappMessage|list<WhatsappMessage>|null`
  reads `routeNotificationFor('whatsapp')` (string or array of numbers), calls `$notification->toWhatsApp($notifiable)`.
- `ESolution\WhatsApp\Notifications\WhatsAppMessage::text(string $body, bool $previewUrl = false)` (1..4096 chars),
  `::template(string $name, string $language = 'id', array $components = [])`, `->tenant(?string)`, `->account(?int $id)`.
  Class names are case-insensitive in PHP: it collides with the `WhatsappMessage` model when both are imported (alias one).
- `ESolution\WhatsApp\Support\PhoneNumber::e164(string $number, string $defaultCountryCode = '62'): ?string` (strict; no
  `+`/`00` = national for the default code; trunk 0 after the code dropped only for `TRUNK_PREFIX` codes (`62`); min 9 national digits for 62; the older
  `normalizePhone()` trait stays unchanged for the HTTP API).
- Flow: `toWhatsApp()` (`InvalidArgumentException` → `WHATSAPP_INVALID_MESSAGE`) → tenant (`message->tenant` ??
  `TenantResolver::current()` ?? `forUser($notifiable)` for Authenticatable) → account (explicit id must have exactly that
  `tenant_id`, null without a tenant; else `WhatsappAccount::defaultFor($tenant)`: `.env` single account first (any
  tenant, like `resolveFor()`), else tenant default / unowned account) → per number: E.164 check → `whatsapp_messages` row (`to` without `+`, `whatsapp_account_id` null for the
  `.env` account) → `SendMessageJob::handle()` inline → on throw `failed()` + `NotificationFailed` (`code` = Meta
  `error_code` or `WHATSAPP_SEND_FAILED`, `transient`, `message_id`, `exception`); rethrow only when transient
  (`! $e instanceof WhatsAppApiException || $e->isTransient()`: HTTP 5xx/401/403/429 or `metaCode` in
  `WhatsAppApiException::TRANSIENT_META_CODES`). Permanent failures return null. At-least-once delivery.
- Config `notifications.default_country_code` (`WHATSAPP_DEFAULT_COUNTRY_CODE`, `62`).

## Testing in apps

`ESolution\WhatsApp\Testing\` (autoloaded, never active unless called):

- `WhatsAppFake::fake(array $overrides = []): static` stubs only `<base_url>/*` with `Http::fake` (composes with the app's
  own stubs for other hosts) and returns Graph API v23 bodies: `send` → `{messaging_product, contacts, messages:[{id: wamid…}]}`,
  `markRead`/`deleteTemplate` → `{success:true}`, `listTemplates`, `createTemplate` (`PENDING`), `getTemplate`. Other Graph calls
  get a 400 "not faked". Sets `app_secret` / `webhook_verify_token` to random test values (pin with overrides of the same name).
  Overrides per operation: array merged over the default body, or `Closure(Request)` returning a response.
  `failNext(string $op, int|Throwable $statusOrException = 400, ?array $body = null)` (Meta error envelope: 401 → code 190,
  429 → 130429, else 131026). Assertions: `assertMessageSent(string $to, ?callable $fn(array $body, Request))`,
  `assertMessageNotSent`, `assertSentCount(int)` (accepted sends), `assertNothingSent()` (no Graph request at all),
  `assertMarkedRead(string $wamid)`, `assertTemplateCreated(?callable)`, `sent(): array`. Notification channel (from
  `NotificationSent` / `NotificationFailed` events, channel `whatsapp` or the class): `assertNotificationSent(string $class,
  ?string $to = null, ?callable $fn(notification, notifiable, ?WhatsappMessage))`, `assertNotificationNotSent(string $class, ?string $to = null)`,
  `assertNotificationFailed(string $class, ?string $code = null)`, `notificationsSent(?class, ?to, ?fn): array`.
- `WhatsAppWebhook` builds `POST <routes.prefix>/webhook` signed with `X-Hub-Signature-256` from `app_secret`:
  `sent|delivered|read(WhatsappMessage|string $wamid, array $extra = [])`, `failed($msg, int $code = 131026, string $title, ?string $details)`,
  `status($msg, string $status, array $extra)`, `inboundText(string $from, string $text, WhatsappAccount|string|null $to = null)`,
  `inbound(string $from, array $message, $to = null)`, `callPermissionReply(string $from, bool $accept = true, $to = null, ?int $expiresAt = null, string $source = 'user_action')`; options `withSecret()`, `unsigned()`; output `payload()`,
  `toRequest(): array{method, uri, body, headers}`, `send(TestCase): TestResponse` (posts the exact signed raw body).
- Factories: `WhatsappAccount::factory()` (states `default()`, `forTenant($id)`), `WhatsappMessage::factory()` (state `sent()` with a wamid).

```php
$fake = WhatsAppFake::fake();
WhatsappAccount::factory()->default()->create();
$this->postJson('/whatsapp/messages/send', ['to' => '0812345678', 'type' => 'text', 'payload' => ['body' => 'Hi']])->assertOk();
$fake->assertMessageSent('0812345678', fn ($body) => $body['text']['body'] === 'Hi');
WhatsAppWebhook::delivered(WhatsappMessage::first())->send($this)->assertOk();
```

Queue must run jobs (`sync`) for the send to happen in the test; with `Queue::fake()` assert `SendMessageJob` instead.

## Invariants (do not break)

- Webhook signature is verified before any side effect; empty `app_secret` / verify token fails closed.
- At-most-once sends: `SendMessageJob` only sends after atomically claiming `queued`/`retrying` → `sending`. A message left
  `sending` (worker killed mid-request) is never re-sent automatically; the stuck sweep only touches `queued` broadcast messages.
- Management routes stay authenticated + `can:`-guarded by default; ability names only from `config('whatsapp.permissions')`.
- Account access: every authenticated use of an account goes through `resolveFor` / `accessibleBy` / route binding;
  path ids (`phoneNumberId`, `mediaId`, `flowId`) are tied to the account; inaccessible → 404. `Accounts.Manage` never
  crosses tenants.
- Inbound tokens: CSPRNG, stored as HMAC only, `hash_equals`, always expire, single use, one open token per
  phone+tenant, attempt-limited; the HTTP API never returns the code.
- Webhooks are idempotent: no status downgrade, no duplicate inbound rows.
- `access_token` is hidden from serialization; never log tokens or secrets.
- Permissions are 3-segment `Module.Resource.Action`.
- Released migrations are immutable: add a new migration for schema changes.
- Both envelope modes: off = byte-identical legacy (golden test); every JSON response of an `api()` route has its
  `ApiResponse::enabled() ? ApiResponse::x() : legacy` branch inline in the controller.
- Tenancy: never read `X-Tenant`/body tenant for authorization; use `TenantResolver` (`forUser`); background work uses `runAs()`.

## Working on this repo

- `composer install`, then `composer test` (PHPUnit + Orchestra Testbench),
  `composer validate --strict`, `composer audit`, `composer analyse` (PHPStan level 5 + `phpstan-baseline.neon`),
  `vendor/bin/esol-lint readme README.md`.
- Golden fixtures: re-record only on purpose (`RECORD_LEGACY=1`, refused when `CI` is set).
- `composer openapi` regenerates `docs/openapi.json` (dedoc/scramble via Testbench, `tools/openapi.php`); `composer openapi:check` fails if it is stale (CI, PHP 8.4/Laravel 13 cell). Rerun after changing routes, controllers, validation rules or models.
- Tests: `tests/Feature` (webhooks, security, account access, tech provider API), `tests/Unit`, `tests/Integration`;
  base `tests/TestCase.php` (acts as an all-abilities user by default).
- CI (`.github/workflows/ci.yml`): PHP 8.3/8.4 × Laravel 12/13; validate, audit, test; openapi:check, analyse and README lint in the 8.4/13 cell.
- Versioning: SemVer, tags without prefix (`2.1.0`). CHANGELOG.md entry for every change; breaking → next major +
  UPGRADE.md section.
