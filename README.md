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

## 🚀 Installation

1. Install:

```bash
composer require elgibor-solution/laravel-whatsapp-meta:*
```

3. Publish config & run migrations:

```bash
php artisan vendor:publish --tag=whatsapp-config
php artisan migrate
```

Migrations are loaded from the package automatically. Publish them (`--tag=whatsapp-migrations`) only if you
want copies in your app.

4. Add to **scheduler**:

```php
// routes/console.php
$schedule->command('whatsapp:broadcast-run')->everyMinute();
```

---

## ⚙️ Configuration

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
| `routes_middleware` | `['api', 'auth:api']` | Middleware for all management routes |
| `webhook_middleware` | `['api']` | Middleware for the webhook routes (signature check is always added to POST) |
| `app_secret` | `WHATSAPP_APP_SECRET` | Verifies `X-Hub-Signature-256` on webhook POSTs; also the onboarding `client_secret` |
| `permissions` | see below | Ability names checked with `can:` per route; rename to fit your app |
| `tenant_attribute` | `WHATSAPP_TENANT_ATTRIBUTE` (`tenant_id`) | Attribute of the authenticated user matched against `whatsapp_accounts.tenant_id` (dot notation allowed) |
| `tokens.max_attempts` | `5` | Failed verification attempts per phone before lockout |
| `tokens.lockout_minutes` | `15` | Lockout / failure-counter window |
| `queue_connection` | `WHATSAPP_QUEUE_CONNECTION` (`null`) | Queue connection for all package jobs; `null` = app default connection |
| `queue` | `WHATSAPP_QUEUE` (`null`) | Queue name for all package jobs; `null` = the connection's default queue |
| `broadcast.max_retries` | `3` | Retries of a failed `SendBroadcastChunkJob` after the first attempt |
| `broadcast.retry_delay_seconds` | `30` | Seconds between `SendBroadcastChunkJob` attempts |
| `broadcast.stuck_after_minutes` | `30` | `whatsapp:broadcast-run` re-dispatches broadcast messages still `queued` this long (`WHATSAPP_BROADCAST_STUCK_AFTER_MINUTES`, `0` = off) |

### Multi Account

If multiple accounts are needed:

- Insert rows into `whatsapp_accounts` table (migration provided).
- Mark one with `is_default = 1` as the default account.
- Set `tenant_id` on each account (see Account access below).

### Account access

Each row in `whatsapp_accounts` belongs to a tenant (`tenant_id`, nullable string). Every authenticated
route that uses an account checks that the user may use it, on top of the route permission:

- A user may use an account whose `tenant_id` equals the user's `tenant_attribute` (default `$user->tenant_id`).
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

## 📡 Routes & permissions

Machine-readable spec: [`docs/openapi.json`](docs/openapi.json) (OpenAPI 3.1, generated by `composer openapi`; each operation lists its required permission in `x-permission`; paths use the default prefix).

All endpoints use the prefix `/whatsapp`. Management routes require `auth:api` plus the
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

When the user sends a message containing the token (e.g., "Hi, here is my code: ABC-123"), the package fires an event.

**Register Listeners:**

```php
// app/Providers/EventServiceProvider.php
protected $listen = [
    'whatsapp.token.verified' => [
        \App\Listeners\LogVerification::class,
    ],
    /** OR type-specific listener **/
    'whatsapp.token.verified.voucher' => [
        \App\Listeners\ApplyDiscount::class,
    ],
];
```

**Listener Example:**

```php
public function handle($token)
{
    // $token is an instance of ESolution\WhatsApp\Models\WhatsappToken
    $phone = $token->phone;
    $metadata = $token->metadata; // ['discount' => '10%', ...]

    // Perform your logic here
}
```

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

Call permission are broadcast through event:
`whatsapp.call_permission.updated`

You need to create your own event listener and register it at EventServiceProvider

```bash
// app/Providers/EventServiceProvider.php
protected $listen = [
  'whatsapp.call_permission.updated' => [
    \App\Listeners\HandleCallPermissionUpdated::class,
  ],
];
```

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

## 🧪 Testing your app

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
- Webhooks: `sent|delivered|read|failed($message)`, `inboundText($from, $text, $account)`, `inbound($from, [...])`;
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

## 🧪 Testing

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

## ⬆️ Upgrading

### To 2.4

- Only if your code dispatches `SendMessageJob` itself: the job now sends only messages in status `queued` or `retrying`
  (it marks them `sending` first) and silently skips any other status. Set the message back to `queued` before
  dispatching (e.g. to re-send a `failed` one). Otherwise nothing to change.
- Keep `whatsapp:broadcast-run` scheduled every minute: it now also recovers stuck broadcast messages.

### To 2.2

- `WHATSAPP_QUEUE` is now the queue **name** for every package job, and the new `WHATSAPP_QUEUE_CONNECTION` picks
  the connection. Before 2.2 `WHATSAPP_QUEUE` was the connection for message/broadcast jobs and the queue name
  for `ForwardWebhookJob`.
- Compatibility: if `WHATSAPP_QUEUE_CONNECTION` is unset and `WHATSAPP_QUEUE` names a connection in
  `config/queue.php`, it is still used as the connection (deprecated, removed next major). Move the value to
  `WHATSAPP_QUEUE_CONNECTION`. If it named something else (a queue), message and broadcast jobs now go to that
  queue on the default connection instead of failing with an unknown connection.
- In that compatibility case `ForwardWebhookJob` now also uses the connection (it used the value as a queue name).
- `SendBroadcastChunkJob` now reads `broadcast.max_retries` (default 3 → 4 attempts, was 2) and
  `broadcast.retry_delay_seconds` (default 30 s, unchanged).
- Published config: nothing to add. Missing top-level keys are filled from the package config, so
  `WHATSAPP_QUEUE_CONNECTION` is read even if your published `config/whatsapp.php` has no `queue_connection` key.

### To 2.1

- **Run the migrations** (adds `whatsapp_accounts.tenant_id`).
- **Assign every existing account to a tenant**, e.g. `UPDATE whatsapp_accounts SET tenant_id = '…'`, or grant
  `WhatsApp.Accounts.Manage` to the admins who should keep using unassigned accounts. Until then, existing accounts
  return `404` to users without that permission. If your users keep their tenant somewhere other than `tenant_id`,
  set `WHATSAPP_TENANT_ATTRIBUTE`.
- Tokens created in PHP without `options['tenant_id']` stay tenant-less (any tenant's inbound code can verify them,
  as before). Pass the tenant to scope them.
- `{phoneNumberId}` routes now only accept the account's own `phone_number_id`.
- Sync the new permission: `php artisan authentication:sync-permissions WhatsApp.Accounts.Manage`.
- Messages whose provider send fails are no longer left `queued`: they become `retrying`, then `failed`.

### To 2.0

- **Set `WHATSAPP_APP_SECRET`.** Webhook POSTs without a valid `X-Hub-Signature-256` now get `401`. Set `WHATSAPP_WEBHOOK_VERIFY_TOKEN` too (the `change-me` default is gone).
- **Management routes require auth + permissions.** Default middleware is `['api', 'auth:api']` and each route checks a permission (table above). Grant the permissions to roles, or relax `routes_middleware` / rename `permissions` in the published config. Re-publish or merge `config/whatsapp.php`.
- **`POST /tokens` no longer returns the code** (201 with `id, phone, type, expires_at`). Generate tokens in PHP with `createToken()` and read `$token->plainToken` if you need to display the code.
- **Tokens are stored hashed.** Tokens created before the upgrade can no longer be verified; they are short-lived, let them expire. `$token->token` now holds the hash and is hidden from serialization.
- **Token matching is stricter**: messages with several code-like words don't verify, and every token now expires (`expires_in` <= 0 creates an already-expired token), and creating a token expires older open tokens for the same phone.
- Requires PHP 8.2+ and Laravel 12 or 13.

---

## Support & Hiring

Need professional help or want to move faster? **Hire the E-Solution / Elgibor team** for integration, audits, or custom features.  
📧 **info@elgibor-solution.com**

---

## Donations

If this package saves you time, consider supporting development ❤️

- **Ko‑fi**: [![ko-fi](https://ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/U7U21L7D5J)
