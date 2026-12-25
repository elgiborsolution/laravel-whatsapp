# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [2.0.0] - Unreleased

### Security
- Webhook POSTs are verified against Meta's `X-Hub-Signature-256` (HMAC-SHA256 with `app_secret`, timing-safe) before any processing; missing/invalid signature or unset secret returns 401.
- Webhook GET handshake compares `hub.verify_token` timing-safe and rejects when no token is configured.
- Management routes default to `['api', 'auth:api']` and each route requires a `WhatsApp.Resource.Action` permission (configurable in `whatsapp.permissions`).
- `POST /tokens` no longer returns the token value.
- Inbound tokens: stored as HMAC, compared with `hash_equals`, always expire, single use (atomic), attempt-limited (`tokens.max_attempts`); a message with several code-like words never verifies.
- Numeric tokens use `random_int` instead of `rand`.
- Onboarding token exchange no longer leaks `client_secret` via connection-error messages; explicit HTTP timeout.

### Added
- Config keys `app_secret`, `client_id`, `webhook_middleware`, `permissions`, `tokens.max_attempts`.
- Migration adding `whatsapp_tokens.attempts`.
- Webhook idempotency: an inbound message id already stored is skipped.
- CI workflow, `composer test`.

### Changed
- Requires PHP ^8.2 and Laravel ^12.0|^13.0 (dropped 10/11).
- `WhatsappToken::$token` holds the hash and is hidden; plain code is on `$token->plainToken` from `createToken()`.
- `POST /tokens` returns 201.

### Fixed
- `WebhookStatusOrderingTest` fixtures missing required columns.
