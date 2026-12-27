# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [3.1.0] - 2026-12-27

### Added
- Notification channel `whatsapp` (`Notifications\WhatsAppChannel`, also usable by class name): notifications return a
  `Notifications\WhatsAppMessage` (text, or approved template with language default `id`) from `toWhatsApp()`; the
  number(s) come from `routeNotificationForWhatsApp()` / `Notification::route('whatsapp', ...)` (an array sends to each).
  Each send creates a `whatsapp_messages` row and runs `SendMessageJob`, so logging, status webhooks and error columns
  work as for the HTTP API. Delivery is at-least-once (a timeout can produce a duplicate).
- Numbers are normalized to E.164 and validated (`Support\PhoneNumber::e164()`; config
  `notifications.default_country_code` / `WHATSAPP_DEFAULT_COUNTRY_CODE`, default `62`). Without `+`/`00` a number is
  national (`812…`, `0812…`, `620812…` all become `+62812…`; a trunk `0` after a non-`62` code is kept); foreign numbers need `+`. Invalid numbers are not sent.
- Tenant-safe account choice: tenant = `WhatsAppMessage->tenant()`, else `TenantResolver::current()`, else the
  notifiable user's tenant; the `.env` single account when enabled (any tenant), else with a tenant only its own
  accounts, without one only unowned accounts. A queued notification in a worker never falls back to another tenant's account.
- Failures dispatch `NotificationFailed` with `data.code` and `data.transient`. Permanent (not thrown):
  `WHATSAPP_INVALID_NUMBER`, `WHATSAPP_NO_ACCOUNT`, `WHATSAPP_INVALID_MESSAGE`, Meta request rejections. Transient
  (row `failed`, rethrown for the queue retry): HTTP 5xx/429/401/403, timeouts, and Meta throttling/temporary/token
  codes such as `130429` and `190` even when Meta answers HTTP 400.
- `Exceptions\WhatsAppApiException` (extends `RuntimeException`, same message, adds `status` and Meta's `metaCode`) is
  thrown by `WhatsAppService::sendRaw()` for non-2xx Graph answers.
- `WhatsappAccount::defaultFor(?string $tenant)`.
- `WhatsAppFake`: `assertNotificationSent()`, `assertNotificationNotSent()`, `assertNotificationFailed()`, `notificationsSent()`.
- README "Notifications"; CI job running the suite on MySQL 8.4 and PostgreSQL 16.

### Changed
- `SendMessageJob` no longer runs the broadcast-recipient update for messages that are not part of a broadcast.

## [3.0.0] - 2026-12-26

### Breaking
See [UPGRADE.md](UPGRADE.md).
- Requires `elgibor-solution/laravel-support` ^1.1 and PHP ^8.3 (Laravel 12/13 unchanged).
- Route config moves into `routes` (`enabled`, `prefix`, `middleware`, `webhook_middleware`); `routes_prefix`,
  `routes_middleware`, `webhook_middleware` removed. Default URLs, middleware and route names unchanged.
- The user's tenant comes from laravel-support's `TenantResolver::forUser()` (`ELGIBOR_TENANT_USER_ATTRIBUTE`);
  `tenant_attribute` / `WHATSAPP_TENANT_ATTRIBUTE` and `WhatsappAccount::tenantOf()` removed.
- Customized removed keys or `WHATSAPP_TENANT_ATTRIBUTE` set to anything but `tenant_id` throw `LegacyConfigException` (maintenance commands warn).
- Class events replace string events: `Events\TokenVerified` (was `whatsapp.token.verified` /
  `whatsapp.token.verified.{type}`), `Events\CallPermissionUpdated` (was `whatsapp.call_permission.updated`, array payload).
- `WHATSAPP_QUEUE` is only a queue name: the pre-2.2 fallback that used it as the connection is removed, and, while
  `WHATSAPP_QUEUE_CONNECTION` is unset, a `WHATSAPP_QUEUE` equal to a queue connection name throws `LegacyConfigException` (use `WHATSAPP_QUEUE_CONNECTION`).
- Security: `per_page` on `GET /templates` and `GET /broadcasts` is capped at 100 (was unlimited) in both response modes;
  the only change to the default (envelope off) responses.

### Added
- Optional response envelope (`ELGIBOR_RESPONSE_ENVELOPE=true`): `{status, message, data, errors}` (+`meta` on pages)
  on management routes, errors rendered as the envelope. Off by default: responses byte-identical to 2.4 (golden tests).
- `php artisan whatsapp:install {--force}`.
- `WhatsAppWebhook::callPermissionReply()` test builder; `CallPermissionUpdated::$tenantId`.
- `UPGRADE.md`; PHPStan level 5 (`composer analyse`) with baseline; README lint, dependabot, CODEOWNERS; CI on
  PHP 8.3/8.4 × Laravel 12/13.

## [2.4.0] - 2026-12-26

### Added
- Test fakes for apps (`src/Testing/`, never active unless called): `WhatsAppFake` (Graph API stubs over `Http::fake`,
  `failNext`, intent assertions; throws `LogicException` outside tests) and `WhatsAppWebhook` (Meta-signed status / inbound webhook requests). See README "Testing your app".
- Model factories: `WhatsappAccount::factory()`, `WhatsappMessage::factory()`.
- Stuck broadcast recovery: `whatsapp:broadcast-run` re-dispatches `SendMessageJob` for broadcast messages still `queued`
  after `broadcast.stuck_after_minutes` (new config key, default 30, `0` disables) — the case of a worker killed between
  claiming a recipient and queueing its job.

### Changed
- `SendMessageJob` claims its message atomically (`queued`/`retrying` → `sending`) before calling Meta and skips messages in
  any other status, so duplicate jobs never double-send. New transient message status `sending`. If your app dispatches
  `SendMessageJob` for a message in another status (e.g. re-sending a `failed` one), set it back to `queued` first.

### Fixed
- Failed-status webhooks now store Meta's `errors[0].error_data.details` in `error_details` (previously read a top-level
  `details` key that Meta does not send).

## [2.3.0] - 2026-12-26

### Added
- `docs/openapi.json`: OpenAPI 3.1 spec of every route (request/response schemas, `x-permission` per operation,
  `X-Hub-Signature-256` header on the webhook), generated with dedoc/scramble (dev dependency, pinned).
- `composer openapi` (regenerate) and `composer openapi:check` (fails when stale; runs in CI).
- Scramble attributes and PHPDoc summaries on controllers for parameters the generator cannot infer
  (attributes are inert at runtime).

### Removed
- `whatsapp-api.postman_collection.json`: replaced by `docs/openapi.json` (importable into Postman).

## [2.2.0] - 2026-12-26

### Added
- `queue_connection` config key (`WHATSAPP_QUEUE_CONNECTION`, default `null` = app default connection).

### Fixed
- `whatsapp.queue` was used as a queue connection for `SendMessageJob`/`SendBroadcastChunkJob` and as a queue name
  for `ForwardWebhookJob`. Every job now uses `queue_connection` as connection and `queue` as queue name.
- `broadcast.max_retries` and `broadcast.retry_delay_seconds` were never read. `SendBroadcastChunkJob` now uses them
  (`tries` = 1 + `max_retries`, `backoff` = `retry_delay_seconds`); default attempts go from 2 to 4.
- A retried or overlapping `SendBroadcastChunkJob` (`whatsapp:broadcast-run` re-dispatches pending recipients each run)
  could queue the same recipient twice. Each recipient is now claimed with a conditional `pending` → `queued` update;
  only the job that claimed it queues the message (claim and message row are written in one transaction). If queueing fails the recipient goes back to `pending`.

### Deprecated
- Setting `WHATSAPP_QUEUE` to a connection name. It still selects that connection while `queue_connection` is null;
  use `WHATSAPP_QUEUE_CONNECTION`. Removed next major. See README "Upgrading → To 2.2".

## [2.1.1] - 2026-12-26

### Added
- `AGENTS.md`, `CLAUDE.md` and `llms.txt`: concise package reference for developers and AI agents.

### Changed
- README: migrations are auto-loaded; publishing them is optional.

## [2.1.0] - 2026-12-26

### Security
- Account access control: `whatsapp_accounts.tenant_id` (new nullable column). Users can only use accounts of
  their own tenant (`whatsapp.tenant_attribute`, default `tenant_id`) for sending, the `/accounts/{account}/...`
  routes, the default-account pick, and template/broadcast listing and reads. Other accounts return 404.
  Accounts with no tenant, including all existing rows, are restricted to the new `WhatsApp.Accounts.Manage`
  permission. See README "Upgrading → To 2.1".
- Path ids are tied to the account: `{phoneNumberId}` must be the account's `phone_number_id`, media calls are
  scoped by the account's `phone_number_id` at Graph, and `{flowId}` must belong to the account's WABA (404 otherwise).
- Inbound tokens are tenant-scoped (`whatsapp_tokens.tenant_id`). A tenant cannot verify or expire another
  tenant's tokens; webhook codes verify against the receiving account's tenant.

### Fixed
- A failed provider send left the message `queued`. Each failed attempt now records `error_code`, `error_title`
  and `error_details` with status `retrying`; the final failure sets `failed`.
- Inbound webhook messages are stored with their account (matched by `phone_number_id`) instead of none.

## [2.0.0] - 2026-12-25

### Security
- Webhook POSTs are verified against Meta's `X-Hub-Signature-256` (HMAC-SHA256 with `app_secret`, timing-safe) before any processing; missing/invalid signature or unset secret returns 401.
- Webhook GET handshake compares `hub.verify_token` timing-safe and rejects when no token is configured.
- Management routes default to `['api', 'auth:api']` and each route requires a `WhatsApp.Resource.Action` permission (configurable in `whatsapp.permissions`).
- `POST /tokens` no longer returns the token value.
- Inbound tokens: stored as HMAC, compared with `hash_equals`, always expire, single use (atomic), one open token per phone (a new one expires older ones), generated codes always contain a digit, failed attempts tracked per phone in the cache with lockout (`tokens.max_attempts`, `tokens.lockout_minutes`); a message with several code-like words never verifies; `tokens/consume` text capped at 1024 chars.
- Numeric tokens use `random_int` instead of `rand`.
- Onboarding token exchange no longer leaks `client_secret` via connection-error messages; explicit HTTP timeout.

### Added
- Config keys `app_secret`, `client_id`, `webhook_middleware`, `permissions`, `tokens.max_attempts`, `tokens.lockout_minutes`.
- Webhook idempotency: an inbound message id already stored is skipped.
- CI workflow, `composer test`.

### Changed
- Requires PHP ^8.2 and Laravel ^12.0|^13.0 (dropped 10/11).
- `WhatsappToken::$token` holds the hash and is hidden; plain code is on `$token->plainToken` from `createToken()`.
- `POST /tokens` returns 201.

### Fixed
- `WebhookStatusOrderingTest` fixtures missing required columns.
