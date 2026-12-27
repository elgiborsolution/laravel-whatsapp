# Laravel WhatsApp Cloud API Package

Laravel package for integrating **Meta WhatsApp Business Cloud API**, providing:

- **CRUD Templates** for WhatsApp Business
- **Send messages** (text, media, template, interactive, location, document)
- **Multi-account support** (auto-pick default if only one)
- **Broadcast** to millions of recipients (chunking, scheduling, job queue)
- **Webhook** to update message status (sent, delivered, read, failed)
- **Inbound Tokens** for OTP, Vouchers, and mixed-message parsing
- **Queue + Retry** for reliability

---

## Installation

Requires PHP 8.3+, Laravel 12 or 13 and `elgibor-solution/laravel-support` ^1.1 (installed as a dependency).

1. Install:

```bash
composer require elgibor-solution/laravel-whatsapp-meta
```

2. Publish the config (idempotent; `--force` overwrites) and run migrations:

```bash
php artisan whatsapp:install
php artisan migrate
```

`whatsapp:install` publishes `config/whatsapp.php` (tag `whatsapp-config`), lists the permissions to create and prints
the next steps. It never migrates or edits `.env`.

Migrations are loaded from the package automatically. Publish them (`--tag=whatsapp-migrations`) only if you
want copies in your app.

3. Add to **scheduler** and run a queue worker (sends are queued jobs):

```php
// routes/console.php
$schedule->command('whatsapp:broadcast-run')->everyMinute();
```

---

## Configuration

### Single Account (via `.env`)

```env
WHATSAPP_SINGLE_ACCOUNT=true
WHATSAPP_NAME=default
WHATSAPP_PHONE_NUMBER_ID=YOUR_PHONE_ID
WHATSAPP_ACCESS_TOKEN=YOUR_LONG_LIVED_TOKEN
WHATSAPP_WABA_ID=YOUR_WABA_ID
WHATSAPP_WEBHOOK_VERIFY_TOKEN=a-long-random-string   # required, GET handshake rejected while empty
WHATSAPP_APP_SECRET=your-meta-app-secret             # required, webhook POSTs rejected while empty
WHATSAPP_APP_ID=your-meta-app-id                     # only for onboarding token exchange
```

Other `config/whatsapp.php` keys:

| Key | Default | Purpose |
|---|---|---|
| `routes.enabled` | `true` | `false`: the package registers no routes |
| `routes.prefix` | `whatsapp` | URI prefix of every route (required while enabled) |
| `routes.middleware` | `['api', 'auth:api']` | Middleware for all management routes |
| `routes.webhook_middleware` | `['api']` | Middleware for the webhook routes (signature check is always added to POST) |
| `app_secret` | `WHATSAPP_APP_SECRET` | Verifies `X-Hub-Signature-256` on webhook POSTs; also the onboarding `client_secret` |
| `permissions` | see below | Ability names checked with `can:` per route; rename to fit your app |
| `tokens.max_attempts` | `5` | Failed verification attempts per phone before lockout |
| `tokens.lockout_minutes` | `15` | Lockout / failure-counter window |
| `queue_connection` | `WHATSAPP_QUEUE_CONNECTION` (`null`) | Queue connection for all package jobs; `null` = app default connection |
| `queue` | `WHATSAPP_QUEUE` (`null`) | Queue name for all package jobs; `null` = the connection's default queue |
| `broadcast.max_retries` | `3` | Retries of a failed `SendBroadcastChunkJob` after the first attempt |
| `broadcast.retry_delay_seconds` | `30` | Seconds between `SendBroadcastChunkJob` attempts |
| `broadcast.stuck_after_minutes` | `30` | `whatsapp:broadcast-run` re-dispatches broadcast messages still `queued` this long (`WHATSAPP_BROADCAST_STUCK_AFTER_MINUTES`, `0` = off) |

The user's tenant comes from `elgibor-solution/laravel-support` (`config/elgibor.php` `tenancy.user_attribute`, env
`ELGIBOR_TENANT_USER_ATTRIBUTE`, default `tenant_id`, dot notation allowed).

### Responses (`ELGIBOR_RESPONSE_ENVELOPE`)

Off by default: every management route answers exactly as in 2.x (raw models, raw paginators, Graph API passthrough,
`{"success": true}`, `{"queued": true, "message_id": 1}`, `{"message": "..."}` on 404, Laravel's default error bodies).
The one change in both modes: `per_page` on `GET /templates` and `GET /broadcasts` is capped at 100.

With `ELGIBOR_RESPONSE_ENVELOPE=true` (one switch for every Elgibor package in the app) management routes answer
`{status, message, data, errors}`: the old body becomes `data`, pages put the items in `data` and the page info in
`meta`, errors (401, 403, 404, 422, 500) are rendered as the envelope (`message` = `Not found.` for unknown ids,
`Server error.` for 5xx unless `app.debug`):

```json
{"status": 200, "message": "OK", "data": {"queued": true, "message_id": 12}, "errors": null}
{"status": 200, "message": "OK", "data": [{"id": 1, "name": "welcome"}], "errors": null,
 "meta": {"current_page": 1, "per_page": 25, "total": 1, "last_page": 1}}
{"status": 404, "message": "Token not found or expired", "data": null, "errors": null}
```

Graph API passthrough bodies are put in `data` unchanged. The Meta webhook (`GET`/`POST /webhook`) keeps Meta's
format in both modes.

### Multi Account

If multiple accounts are needed:

- Insert rows into `whatsapp_accounts` table (migration provided).
- Mark one with `is_default = 1` as the default account.
- Set `tenant_id` on each account (see Account access below).

### Account access

Each row in `whatsapp_accounts` belongs to a tenant (`tenant_id`, nullable string). Every authenticated
route that uses an account checks that the user may use it, on top of the route permission:

- A user may use an account whose `tenant_id` equals the user's tenant (`TenantResolver::forUser()`, default
  `$user->tenant_id`). The `X-Tenant` header is never used to pick or authorize an account.
- An account with `tenant_id = null` (for example every account created before 2.1) can only be used by users
  holding `WhatsApp.Accounts.Manage` (`accounts_manage`). That permission never reaches another tenant's accounts.
- Inaccessible accounts return `404`: `POST /messages/send` (including the default-account pick, which only
  considers accessible accounts), every `/accounts/{a}/...` route, and templates/broadcasts, which are listed and
  read only for accessible accounts.
- Ids in the path are checked against the account too, because a tech-provider token may reach other
  tenants' assets: `{phoneNumberId}` must equal the account's `phone_number_id` (to manage another number of
  the same WABA, add it as its own account row); `{mediaId}` is sent to Graph with the account's
  `phone_number_id`, so Graph only serves or deletes media uploaded on that number; `{flowId}` must belong
  to the account's `waba_id` (Graph lookup, fails closed). Mismatches return `404`.
- Inbound tokens (`/tokens`, `/tokens/consume`) carry the creating user's tenant. A tenant only verifies its own
  and tenant-less tokens, and creating a token only expires older tokens of the same tenant. Inbound webhook codes
  verify against the receiving account's tenant. In PHP pass `createToken(..., options: ['tenant_id' => ...])` and
  `consumeToken($phone, $text, $tenantId)`.
- Inbound webhook messages are stored with the account matched by `metadata.phone_number_id`.
- Single-account mode (`WHATSAPP_SINGLE_ACCOUNT`) is the app's only account and is usable by anyone with the
  route permission.
- There is no per-user sharing. An account is shared by every user of its tenant, which is how the package
  already works (one WABA per business). Single-tenant apps can give every account and user the same `tenant_id`.
- Code that calls `WhatsappAccount::resolve()`, the facade or jobs directly is not checked. Use
  `WhatsappAccount::resolveFor($user, $id)` or the `accessibleBy($user)` scope in your own endpoints.

---

## Permissions

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`; paths use the default prefix).

All endpoints use the prefix `/whatsapp` (`routes.prefix`). Management routes require `auth:api` plus the
permission below (via `can:`). Names follow `Module.Resource.Action` and live in
`config('whatsapp.permissions')`. With elgibor-solution/laravel-authentication v2 they resolve
through role permissions automatically; otherwise define matching Gates.

| Route | Permission (config key) | Allows |
|---|---|---|
| `GET /webhook`, `POST /webhook` | none (verify token / signature) | Meta webhook |
| `GET /templates`, `GET /templates/{id}` | `WhatsApp.Templates.View` (`templates_view`) | List / show templates |
| `POST /templates` | `WhatsApp.Templates.Create` | Create template |
| `PUT /templates/{id}` | `WhatsApp.Templates.Edit` | Update template |
| `DELETE /templates/{id}` | `WhatsApp.Templates.Delete` | Delete template |
| `POST /templates/{id}/sync` | `WhatsApp.Templates.Sync` | Pull template from Meta |
| `POST /messages/send` | `WhatsApp.Messages.Send` | Queue an outbound message |
| `GET /broadcasts` | `WhatsApp.Broadcasts.View` | List broadcasts |
| `POST /broadcasts` | `WhatsApp.Broadcasts.Create` | Create broadcast |
| `POST /broadcasts/{id}/schedule\|pause\|resume` | `WhatsApp.Broadcasts.Send` | Control broadcast dispatch |
| `GET /accounts/{a}/phone-numbers[/{id}]` | `WhatsApp.PhoneNumbers.View` | Read phone numbers |
| `POST /accounts/{a}/phone-numbers/{id}/register\|verify` | `WhatsApp.PhoneNumbers.Edit` | Register / verify number |
| `GET /accounts/{a}/flows` | `WhatsApp.Flows.View` | List flows |
| `POST /accounts/{a}/flows` | `WhatsApp.Flows.Create` | Create flow |
| `POST /accounts/{a}/flows/{id}/assets` | `WhatsApp.Flows.Edit` | Upload flow JSON |
| `POST /accounts/{a}/flows/{id}/publish` | `WhatsApp.Flows.Publish` | Publish flow |
| `GET /accounts/{a}/media/{id}` | `WhatsApp.Media.View` | Media metadata |
| `POST /accounts/{a}/media` | `WhatsApp.Media.Create` | Upload media |
| `DELETE /accounts/{a}/media/{id}` | `WhatsApp.Media.Delete` | Delete media |
| `POST /onboarding/exchange-token\|debug-token` | `WhatsApp.Accounts.Onboard` | Embedded-signup token exchange / inspect |
| (any account route) | `WhatsApp.Accounts.Manage` (`accounts_manage`) | Use accounts with no tenant (`tenant_id` null) |
| `GET /accounts/{a}/profile/{id}` | `WhatsApp.Profiles.View` | Read business profile |
| `POST /accounts/{a}/profile/{id}` | `WhatsApp.Profiles.Edit` | Update business profile |
| `GET /accounts/{a}/analytics`, `.../phone-numbers/{id}/health` | `WhatsApp.Analytics.View` | Metrics & quality |
| `POST /tokens` | `WhatsApp.Tokens.Create` | Create inbound token (code is **not** returned) |
| `POST /tokens/consume` | `WhatsApp.Tokens.Verify` | Verify a token from text server-side |

Create them with laravel-authentication:

```bash
php artisan authentication:sync-permissions WhatsApp.Templates.View WhatsApp.Templates.Create \
  WhatsApp.Templates.Edit WhatsApp.Templates.Delete WhatsApp.Templates.Sync WhatsApp.Messages.Send \
  WhatsApp.Broadcasts.View WhatsApp.Broadcasts.Create WhatsApp.Broadcasts.Send \
  WhatsApp.PhoneNumbers.View WhatsApp.PhoneNumbers.Edit WhatsApp.Flows.View WhatsApp.Flows.Create \
  WhatsApp.Flows.Edit WhatsApp.Flows.Publish WhatsApp.Media.View WhatsApp.Media.Create WhatsApp.Media.Delete \
  WhatsApp.Accounts.Onboard WhatsApp.Accounts.Manage WhatsApp.Profiles.View WhatsApp.Profiles.Edit WhatsApp.Analytics.View \
  WhatsApp.Tokens.Create WhatsApp.Tokens.Verify
```

---

## 🧩 Usage via Facade

```php
use WhatsApp;
use ESolution\WhatsApp\Models\WhatsappAccount;

$acc = WhatsappAccount::resolve();

// 1. Send text
WhatsApp::sendText($acc, '08123456789', 'Hello from Cloud API!');

// 2. Send template
WhatsApp::sendTemplate($acc, '08123456789', 'order_update', 'en', [
    ['type'=>'body','parameters'=>[['type'=>'text','text'=>'John']]]
]);

// 3. Send media
WhatsApp::sendMedia($acc, '08123456789', 'image', [
    'link'=>'https://example.com/img.jpg',
    'caption'=>'Promo'
]);

// 4. Send location
WhatsApp::sendLocation($acc, '08123456789', -6.2, 106.8, 'Office', 'Jakarta');

// 5. Send interactive
WhatsApp::sendInteractive($acc, '08123456789', [
    'type'=>'list',
    'header'=>['type'=>'text','text'=>'Menu'],
    'body'=>['text'=>'Choose option'],
    'footer'=>['text'=>'E-Solution'],
    'action'=>[
        'button'=>'View',
        'sections'=>[
            ['title'=>'Products','rows'=>[
                ['id'=>'prod1','title'=>'Product 1','description'=>'Description 1'],
                ['id'=>'prod2','title'=>'Product 2','description'=>'Description 2'],
            ]]
        ]
    ]
]);
```

---

## 🔑 Inbound Tokens (OTP / Vouchers)

Allow users to verify or claim items by sending a unique code back to your WhatsApp Business Number. The code may be the whole message or one word inside it (e.g. "my code is 123456").

Security rules:
- Codes are generated with a CSPRNG (`random_int` / `random_bytes`) and stored only as an HMAC (keyed with `APP_KEY`).
- Every token expires (`expires_in` minutes, default 10) and is single use. Creating a token expires any older open token for that phone.
- Generated codes always contain a digit.
- A message containing more than one code-like word (with a digit) never verifies.
- A message with a code-like word that matches nothing counts as a failed attempt for the phone; after `tokens.max_attempts` the phone is locked for `tokens.lockout_minutes` (tracked in the cache, so use a shared cache store in multi-server setups).
- The plain code is only available on the model returned by `createToken()` as `$token->plainToken`; the HTTP API never returns it.

### 1. Create a Token

```php
use ESolution\WhatsApp\Facades\WhatsApp;

// Generate an 8-character alphanumeric code (default)
$token = WhatsApp::createToken('08123456789', 'otp');
$code = $token->plainToken; // show this to the user; it is not stored

// Generate a 10% discount voucher valid for 1 hour
$voucher = WhatsApp::createToken('08123456789', 'voucher', [
    'discount' => '10%',
    'campaign' => 'black_friday'
], [
    'expires_in' => 60,
    'length' => 12
]);

// Generate a secure UUID token
$uuid = WhatsApp::createToken('08123456789', 'secure_claim', [], [
    'format' => 'uuid'
]);
```

### 2. Handle Verification

When the user sends a message containing the token (e.g., "Hi, here is my code: ABC-123"), the package fires `TokenVerified`.

Listen to `ESolution\WhatsApp\Events\TokenVerified` (see [Events](#events)).

---

## 📜 Template CRUD

```php
$acc = WhatsappAccount::resolve();

// List
$list = WhatsApp::listTemplates($acc);

// Create
$tpl = WhatsApp::createTemplate($acc, [
  'name'=>'promo_aug',
  'category'=>'MARKETING',
  'language'=>'en',
  'components'=>[['type'=>'BODY','text'=>'Hello {{1}}, August promo!']]
]);

// Delete
WhatsApp::deleteTemplate($acc, 'promo_aug', 'en');
```

---

## 📢 Broadcast

### Create Broadcast

```json
POST /whatsapp/broadcasts
{
  "name": "Promo August",
  "type": "template",
  "payload": {
    "name": "promo_aug",
    "language": "en",
    "components": [
      { "type": "body", "parameters": [ { "type": "text", "text": "Customer" } ] }
    ]
  },
  "recipients": ["0811111111","0812222222","0813333333"],
  "chunk_size": 2000,
  "rate_per_min": 6000
}
```

### Schedule Broadcast

```json
POST /whatsapp/broadcasts/1/schedule
{ "scheduled_at": "2025-08-24 22:00:00" }
```

### Run Scheduler

```bash
php artisan schedule:run
```

Broadcasts will be dispatched in chunks using `SendBroadcastChunkJob` with respect to `chunk_size` and `rate_per_min`.

---

## 🚀 Tech Provider (Partner) Services

For Meta Tech Providers, this package provides specialized services and **API endpoints** for managing client accounts at scale.

### 🌐 API Endpoints

All routes are prefixed with `/whatsapp/` (customizable in config).

#### 📱 Asset Management (Phone Numbers)

- `GET /accounts/{acc_id}/phone-numbers` – List phone numbers for WABA.
- `GET /accounts/{acc_id}/phone-numbers/{phone_id}` – Get details.
- `POST /accounts/{acc_id}/phone-numbers/{phone_id}/register` – Register for Cloud API.
- `POST /accounts/{acc_id}/phone-numbers/{phone_id}/verify` – Verify with SMS code.

#### 🌊 WhatsApp Flows

- `GET /accounts/{acc_id}/flows` – List all flows.
- `POST /accounts/{acc_id}/flows` – Create new flow.
- `POST /accounts/{acc_id}/flows/{flow_id}/assets` – Upload JSON asset.
- `POST /accounts/{acc_id}/flows/{flow_id}/publish` – Publish flow.

#### 📁 Media Management

- `POST /accounts/{acc_id}/media` – Upload media (multipart/form-data).
- `GET /accounts/{acc_id}/media/{media_id}` – Get metadata.
- `DELETE /accounts/{acc_id}/media/{media_id}` – Delete media.

#### 🤝 Onboarding

- `POST /onboarding/exchange-token` – Exchange short-lived FB token.
- `POST /onboarding/debug-token` – Get WABA/token info.

#### 👤 Business Profile

- `GET /accounts/{acc_id}/profile/{phone_id}` – Get profile.
- `POST /accounts/{acc_id}/profile/{phone_id}` – Update profile fields.

#### 📊 Analytics & Health

- `GET /accounts/{acc_id}/analytics` – WABA messaging metrics.
- `GET /accounts/{acc_id}/phone-numbers/{phone_id}/health` – Quality rating & status.

---

## 🔑 Inbound Tokens (OTP / Vouchers)

### 🌐 API Endpoints

- `POST /whatsapp/tokens` – Create a token.
- `POST /whatsapp/tokens/consume` – Manually verify token from string.

---

## 🔔 Webhook

- **URL**: `/whatsapp/webhook`
- **Signature**: every `POST` must carry Meta's `X-Hub-Signature-256` (HMAC-SHA256 of the raw body with your App Secret); otherwise `401` and nothing is processed. Set `WHATSAPP_APP_SECRET`.
- **Idempotency**: an inbound message whose `id` was already stored is skipped (Meta retries deliveries). Status updates never downgrade.
- **Verify**: Meta calls `GET /webhook?hub_mode=subscribe&hub_verify_token=xxx&hub_challenge=1234`
- **Status**: Meta sends `POST` updates with message status (`sent`, `delivered`, `read`, `failed`).
- **Call Permission**: Meta sends `POST` updates with call_permission_reply status (`accept`, `reject`).
- **Forwarding**: If `webhook_forward_url` is set for an account, the raw payload is forwarded to that URL via a queued POST request.

Statuses are saved to:

- `whatsapp_messages`
- `whatsapp_broadcast_recipients`

Call-permission replies fire `CallPermissionUpdated` (see [Events](#events)).

---

## Events

Class events (`ESolution\WhatsApp\Events\`), dispatched synchronously (inside the webhook request or the `consumeToken()` call). Since 3.0
there are no string events: `whatsapp.token.verified`, `whatsapp.token.verified.{type}`, `whatsapp.call_permission.updated`
and `whatsapp.*` wildcard listeners no longer fire.

| Event | When | Payload |
|---|---|---|
| `TokenVerified` | An inbound message (webhook) or `consumeToken()` / `POST /tokens/consume` verified a token | `public readonly WhatsappToken $token` (filter by `$event->token->type`, tenant in `$event->token->tenant_id`) |
| `CallPermissionUpdated` | A contact answered a call-permission request (`interactive.call_permission_reply`) | `string $from`, `string $status` (`approved`/`declined`), `?CarbonInterface $expiresAt`, `?string $responseSource`, `?string $phoneNumberId`, `?string $contextMessageId`, `?string $templateName`, `array $raw` (the Meta message), `?string $tenantId` (receiving account's tenant) |

```php
use ESolution\WhatsApp\Events\{CallPermissionUpdated, TokenVerified};
use Illuminate\Support\Facades\Event;

Event::listen(function (TokenVerified $event) {
    if ($event->token->type === 'voucher') {
        // apply $event->token->metadata['discount'] ...
    }
});
Event::listen(CallPermissionUpdated::class, HandleCallPermission::class);
```

Queued listeners run without a request: wrap tenant-scoped work in
`app(\ElgiborSolution\Support\Tenancy\TenantResolver::class)->runAs($event->tenantId, fn () => ...)`
(`$event->token->tenant_id` for `TokenVerified`).

---

## Notifications

Laravel notification channel `whatsapp` (or `ESolution\WhatsApp\Notifications\WhatsAppChannel::class` in `via()`):

```php
use ESolution\WhatsApp\Notifications\WhatsAppMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class InvoiceIssued extends Notification implements ShouldQueue   // queue it: no Graph call in the request
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['whatsapp'];
    }

    public function toWhatsApp(object $notifiable): WhatsAppMessage
    {
        return WhatsAppMessage::template('invoice_issued', 'id', [
            ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'INV/2026/12/0001']]],
        ]);
        // or WhatsAppMessage::text('Invoice INV/2026/12/0001 is ready')   (1..4096 chars)
        // multi-tenant: ->tenant($notifiable->tenant_id)
    }
}

// The notifiable provides the number:
public function routeNotificationForWhatsApp(): ?string { return $this->phone; }

$user->notify(new InvoiceIssued());
Notification::route('whatsapp', '0812-3456-7890')->notify(new InvoiceIssued());
```

- **Numbers** are normalized to E.164 and validated. Spaces, dashes, dots and parentheses are allowed. **Foreign numbers
  need `+` or `00`**; anything else is a national number of `whatsapp.notifications.default_country_code`
  (`WHATSAPP_DEFAULT_COUNTRY_CODE`, default `62`): `0812…` and `812…` become `+62812…`, a number already starting with
  `62` keeps it, and a trunk `0` after `62` is dropped (`620812…`, `+62 (0)812…`; other codes keep it, e.g. `+39 06…`). Indonesian numbers need at least
  9 digits after `62`; E.164 allows 8 to 15 digits. Anything else is not sent. A notifiable without a number is skipped;
  an array route sends to each number (an invalid one is reported, the others are sent). Retrying an array route
  (e.g. a queued notification after a transient failure) can resend to numbers that already succeeded.
- **Same sender as the HTTP API**: each number gets a `whatsapp_messages` row and `SendMessageJob` runs for it, so it is
  logged, its status follows Meta's webhooks (`sent` → `delivered` → `read` / `failed`) and errors land in
  `error_code` / `error_title`. The channel returns that row (a list for an array route) as `NotificationSent::$response`.
- **Tenant and account**: the tenant is `WhatsAppMessage->tenant($key)`, else `TenantResolver::current()`, else the
  notifiable's own tenant when it is a user (`forUser()`). When the `.env` single account is enabled it is the
  default for every tenant (as in the HTTP API). Otherwise, with a tenant, the message is sent from that tenant's default
  account, or from `->account($id)` only if that account belongs to the tenant. Without any tenant (e.g. a queued
  notification in a worker that sets neither), only an unowned (`tenant_id` null) account is used, and `->account($id)` must be unowned. A tenant's account is never used for another tenant or for no tenant.
  In multi-tenant apps set `->tenant($key)` in `toWhatsApp()` (or wrap the dispatch in `runAs()` and pass the tenant on).
- **Failures** dispatch `Illuminate\Notifications\Events\NotificationFailed` (channel `whatsapp`) with `data['code']` and
  `data['transient']` (plus `data['message_id']` / `data['exception']` once a row exists):
  - permanent, nothing thrown, never retried: `WHATSAPP_INVALID_NUMBER`, `WHATSAPP_NO_ACCOUNT`,
    `WHATSAPP_INVALID_MESSAGE` (`toWhatsApp()` threw `InvalidArgumentException`, e.g. text over 4096 characters or a
    bad template name), and Meta rejections of the request itself (e.g. `131026` undeliverable, `132001` template
    missing/not approved, `100` invalid parameter); the row is marked `failed`.
  - transient, rethrown so the queued notification is retried with its backoff: HTTP 5xx, 429, 401/403, timeouts and
    connection errors (`WHATSAPP_SEND_FAILED`), and Meta's throttling/temporary/token codes even when sent with HTTP 400
    (`1`, `2`, `4`, `190`, `80007`, `130429`, `131000`, `131016`, `131048`, `131056`, `133004`). The row is marked
    `failed`; each retry creates a new row.
  - Alert on them: `190` or 401/403 means the access token is invalid or expired (every send fails until it is fixed);
    a run of `130429` / `131048` / `131056` means throttling; permanent codes are data problems (log them).
  - Laravel still dispatches `NotificationSent` after a permanent failure, with a `null` response.
- **Delivery is at-least-once**: a timeout after Meta accepted the message is retried and can send it twice (Meta has no
  idempotency key); an array route retried after a transient failure repeats the numbers already sent.
- The package has no opt-out list; honour your own opt-outs in `via()`.
- Tests: `WhatsAppFake` records channel sends, see "Testing".

---

## ⏱️ Queue & Retry

- Messages are sent via `SendMessageJob`.
- Broadcasts are handled via `SendBroadcastChunkJob`.
- Use Redis / SQS / Horizon queues for scaling.
- Jobs go to `queue_connection` (`WHATSAPP_QUEUE_CONNECTION`) on queue `queue` (`WHATSAPP_QUEUE`).
- `SendBroadcastChunkJob` retries `broadcast.max_retries` times, `broadcast.retry_delay_seconds` apart; a retried
  chunk only queues recipients still `pending`. Each recipient is claimed atomically (`pending` → `queued`) before its
  message is queued, so overlapping chunk jobs never queue it twice; if queueing fails it goes back to `pending`.
- `SendMessageJob` retry: `tries = 3`, `backoff = 30s`. A failed attempt sets the message `status` to `retrying` and
  records `error_code` / `error_title` / `error_details`; the final failure sets `failed`.
- `SendMessageJob` first claims the message atomically (`queued`/`retrying` → `sending`) and does nothing if the claim
  fails, so a duplicate job never sends twice. A message still `sending` after a worker was killed mid-request is not
  re-sent (Meta may already have it); check such rows manually.
- Stuck recovery: if a worker dies after a recipient is claimed but before its `SendMessageJob` is queued, the message stays
  `queued` with no job. `whatsapp:broadcast-run` (schedule it every minute) re-dispatches broadcast messages still `queued`
  `broadcast.stuck_after_minutes` (30) after their last update, at most once per threshold per message. If your queue backlog
  can exceed that, a duplicate job may be queued, but the claim above makes it a no-op; raise the threshold to avoid the noise.

## Testing

`WhatsAppFake` fakes the Graph API over HTTP (only `whatsapp.base_url`), so the real service, jobs and status bookkeeping run;
`WhatsAppWebhook` builds Meta-signed webhook requests; `WhatsappAccount::factory()` / `WhatsappMessage::factory()` create rows.

```php
use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappMessage};
use ESolution\WhatsApp\Testing\{WhatsAppFake, WhatsAppWebhook};

$fake = WhatsAppFake::fake();                       // also sets a random app_secret used by the webhook builder
WhatsappAccount::factory()->default()->create();
$this->postJson('/whatsapp/messages/send', ['to' => '0812345678', 'type' => 'text', 'payload' => ['body' => 'Hi']]);
$fake->assertMessageSent('0812345678', fn (array $body) => $body['text']['body'] === 'Hi');
WhatsAppWebhook::delivered(WhatsappMessage::first())->send($this)->assertOk();
$this->assertSame('delivered', WhatsappMessage::first()->status);
```

- Failures: `$fake->failNext('send', 401)` (Meta error body, code 190) or `failNext('send', new ConnectionException('timeout'))`.
- Other assertions: `assertMessageNotSent`, `assertSentCount`, `assertNothingSent`, `assertMarkedRead`, `assertTemplateCreated`.
- Notification channel: `assertNotificationSent(InvoiceIssued::class, ?$to, ?fn ($notification, $notifiable, $row) => ...)`,
  `assertNotificationNotSent(InvoiceIssued::class, ?$to)`, `assertNotificationFailed(InvoiceIssued::class, ?$code)`,
  `notificationsSent()`. They read Laravel's notification events, so they also work with `Notification::send()` in your code
  (not together with `Notification::fake()`, which sends nothing).
- Webhooks: `sent|delivered|read|failed($message)`, `inboundText($from, $text, $account)`, `inbound($from, [...])`,
  `callPermissionReply($from, $accept, $account)` (fires `CallPermissionUpdated`; use `Event::fake()` to assert events);
  `withSecret('wrong')` / `unsigned()` for rejection tests; `toRequest()` returns `[method, uri, body, headers]`.
- Sends run in a queued job: use the `sync` queue in tests (or `Queue::fake()` and assert `SendMessageJob`).
- Register your own `Http::fake` stubs for other Graph endpoints (media, flows, ...) before `WhatsAppFake::fake()`; the fake
  answers them with a 400 "not faked" otherwise.

---

## ✅ Best Practices

- Always use **APPROVED templates** for outbound messages beyond 24h window.
- Respect **WABA tier rate limits**. `rate_per_min` only throttles locally.
- Media must be **public URLs**.
- Phone numbers are normalized: leading `0` → `62`. Adjust if needed.
- Store and log Graph API responses for error analysis.

---

## Package development

The package uses **Orchestra Testbench** for comprehensive testing.

1. Install dev dependencies:

```bash
composer install
```

2. Run tests:

```bash
composer test
```

Test coverage includes:

- **Unit**: Component logic and traits.
- **Integration**: Database models and migrations.
- **Feature**: Webhook routes and payload processing.

---

## Upgrading

3.0 moves the route keys into `routes` (`routes_prefix` → `routes.prefix`, `routes_middleware` → `routes.middleware`,
`webhook_middleware` → `routes.webhook_middleware`), reads the user's tenant from laravel-support
(`ELGIBOR_TENANT_USER_ATTRIBUTE` instead of `WHATSAPP_TENANT_ATTRIBUTE`), replaces the string events with class events,
makes `WHATSAPP_QUEUE` only a queue name (a connection name there throws), caps `per_page` at 100 and adds the optional response envelope. Customized
removed keys throw `LegacyConfigException` until moved. Step-by-step guide for every major: [UPGRADE.md](UPGRADE.md).

---

## Support & Hiring

Need professional help or want to move faster? **Hire the E-Solution / Elgibor team** for integration, audits, or custom features.  
📧 **info@elgibor-solution.com**

---

## Donations

If this package saves you time, consider supporting development ❤️

- **Ko‑fi**: [![ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/U7U21L7D5J)
