# Upgrade guide

## From 3.0 to 3.1

No breaking changes. New optional notification channel (README "Notifications") and config key
`notifications.default_country_code` (merged from the package default when your published config lacks it).

## From 2.x to 3.0

Requires elgibor-solution/laravel-support ^1.1 (installed with the package), PHP ^8.3, Laravel 12 or 13.

### Config

Route keys move into one `routes` block (same default URLs, middleware and route names):

```diff
- 'routes_middleware' => ['api', 'auth:api'],
- 'routes_prefix' => 'whatsapp',
- 'webhook_middleware' => ['api'],
+ 'routes' => [
+     'enabled' => true,
+     'prefix' => 'whatsapp',
+     'middleware' => ['api', 'auth:api'],
+     'webhook_middleware' => ['api'],
+ ],
```

The user's tenant (account access, inbound tokens) is read by laravel-support's `TenantResolver::forUser()`:

```diff
- 'tenant_attribute' => env('WHATSAPP_TENANT_ATTRIBUTE', 'tenant_id'),
```
```diff
# .env
- WHATSAPP_TENANT_ATTRIBUTE=company.id
+ ELGIBOR_TENANT_USER_ATTRIBUTE=company.id
```

`ELGIBOR_TENANT_USER_ATTRIBUTE` is shared by every Elgibor package (config `elgibor.tenancy.user_attribute`). To change
the rule, bind your own `ElgiborSolution\Support\Tenancy\TenantResolver` (config `elgibor.tenancy.resolver`).

Customized removed keys (`routes_prefix`, `routes_middleware`, `webhook_middleware`, `tenant_attribute` with a
non-default value) and `WHATSAPP_TENANT_ATTRIBUTE` set to anything but `tenant_id` throw `LegacyConfigException` until they are moved (HTTP,
queue workers, scheduled commands such as `whatsapp:broadcast-run`, `route:cache`, `config:cache`); only maintenance
commands (`package:discover`, `vendor:publish`, `config:clear`, `whatsapp:install`, ...) warn. An untouched 2.x
published file (default values) keeps working; delete the old keys anyway.

### Queue

The pre-2.2 fallback is gone: `WHATSAPP_QUEUE` is only a queue name. While `WHATSAPP_QUEUE_CONNECTION` is unset, a
`WHATSAPP_QUEUE` equal to the name of a configured queue connection (`config('queue.connections')`) throws
`LegacyConfigException` by the same rules as the removed keys above (with `WHATSAPP_QUEUE_CONNECTION` set, any queue
name is accepted). Move the value:

```diff
- WHATSAPP_QUEUE=redis
+ WHATSAPP_QUEUE_CONNECTION=redis
```

### Events

String events are replaced by class events (`ESolution\WhatsApp\Events\`). String and wildcard (`whatsapp.*`)
listeners stop firing.

```diff
- Event::listen('whatsapp.token.verified', fn (WhatsappToken $token) => ...);
- Event::listen('whatsapp.token.verified.voucher', fn (WhatsappToken $token) => ...);
+ Event::listen(function (TokenVerified $event) {
+     if ($event->token->type === 'voucher') { /* $event->token */ }
+ });
```

```diff
- Event::listen('whatsapp.call_permission.updated', function (array $payload) {
-     $payload['from']; $payload['status']; $payload['expires_at']; $payload['response_source'];
-     $payload['phone_number_id']; $payload['context_message_id']; $payload['template_name']; $payload['raw'];
- });
+ Event::listen(function (CallPermissionUpdated $event) {
+     $event->from; $event->status; $event->expiresAt; $event->responseSource;
+     $event->phoneNumberId; $event->contextMessageId; $event->templateName; $event->raw;
+     $event->tenantId; // new: tenant of the receiving account
+ });
```

In tests: `Event::assertDispatched(TokenVerified::class)` instead of `Event::assertDispatched('whatsapp.token.verified')`.
`WhatsAppWebhook::callPermissionReply()` builds a signed call-permission reply.

### PHP API

- Removed `WhatsappAccount::tenantOf($user)`. Use
  `app(\ElgiborSolution\Support\Tenancy\TenantResolver::class)->forUser($user)`.

### Responses

`per_page` on `GET /templates` and `GET /broadcasts` is capped at 100 (it was unlimited). Larger values return 100 rows
per page; values below 1 return 1.

Everything else is unchanged by default. With `ELGIBOR_RESPONSE_ENVELOPE=true` (optional, all Elgibor packages):

```diff
- {"success": true}
+ {"status": 200, "message": "OK", "data": {"success": true}, "errors": null}
```
```diff
- {"current_page": 1, "data": [...], "per_page": 25, "total": 1, "last_page": 1, "links": [...], ...}
+ {"status": 200, "message": "OK", "data": [...], "errors": null, "meta": {"current_page": 1, "per_page": 25, "total": 1, "last_page": 1}}
```
```diff
- {"message": "No query results for model [ESolution\\WhatsApp\\Models\\WhatsappTemplate] 9"}
+ {"status": 404, "message": "Not found.", "data": null, "errors": null}
```
```diff
- {"message": "Sync placeholder - filter from $svc->listTemplates()"}
+ {"status": 200, "message": "Sync placeholder - filter from $svc->listTemplates()", "data": null, "errors": null}
```

The Meta webhook keeps Meta's format in both modes.

### Commands

New `php artisan whatsapp:install {--force}`: publishes `config/whatsapp.php` and prints the next steps.

## To 2.4

- Only if your code dispatches `SendMessageJob` itself: the job now sends only messages in status `queued` or `retrying`
  (it marks them `sending` first) and silently skips any other status. Set the message back to `queued` before
  dispatching (e.g. to re-send a `failed` one). Otherwise nothing to change.
- Keep `whatsapp:broadcast-run` scheduled every minute: it now also recovers stuck broadcast messages.

## To 2.2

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

## To 2.1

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

## To 2.0

- **Set `WHATSAPP_APP_SECRET`.** Webhook POSTs without a valid `X-Hub-Signature-256` now get `401`. Set `WHATSAPP_WEBHOOK_VERIFY_TOKEN` too (the `change-me` default is gone).
- **Management routes require auth + permissions.** Default middleware is `['api', 'auth:api']` and each route checks a permission (table above). Grant the permissions to roles, or relax `routes_middleware` / rename `permissions` in the published config. Re-publish or merge `config/whatsapp.php`.
- **`POST /tokens` no longer returns the code** (201 with `id, phone, type, expires_at`). Generate tokens in PHP with `createToken()` and read `$token->plainToken` if you need to display the code.
- **Tokens are stored hashed.** Tokens created before the upgrade can no longer be verified; they are short-lived, let them expire. `$token->token` now holds the hash and is hidden from serialization.
- **Token matching is stricter**: messages with several code-like words don't verify, and every token now expires (`expires_in` <= 0 creates an already-expired token), and creating a token expires older open tokens for the same phone.
- Requires PHP 8.2+ and Laravel 12 or 13.

