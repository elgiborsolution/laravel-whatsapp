<?php

namespace ESolution\WhatsApp\Testing;

use Closure;
use ESolution\WhatsApp\Models\WhatsappMessage;
use ESolution\WhatsApp\Notifications\WhatsAppChannel;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use ESolution\WhatsApp\Services\WhatsAppService;
use ESolution\WhatsApp\Traits\NormalizesPhoneNumbers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert as PHPUnit;
use Throwable;

/**
 * Fakes the Meta WhatsApp Cloud (Graph) API at the HTTP layer, so the package's real code
 * (WhatsAppService, SendMessageJob, status bookkeeping) runs against realistic Meta responses.
 *
 * Only `<whatsapp.base_url>/*` is stubbed; it composes with the app's own Http::fake for other hosts.
 * Faked operations: send (POST /{phone-number-id}/messages), markRead, listTemplates, createTemplate,
 * getTemplate, deleteTemplate. Any other Graph call gets a Meta-style 400 "not faked" error.
 */
class WhatsAppFake
{
    use NormalizesPhoneNumbers;

    public const OPERATIONS = ['send', 'markRead', 'listTemplates', 'createTemplate', 'getTemplate', 'deleteTemplate'];

    protected string $base;

    /** @var array<string, list<array{0: int|Throwable, 1: ?array}>> */
    protected array $failures = [];

    /** @var list<array{notification: object, notifiable: object, to: string, record: mixed}> sends of the `whatsapp` notification channel */
    protected array $notifications = [];

    /** @var list<array{notification: object, notifiable: object, data: array}> */
    protected array $failedNotifications = [];

    final public function __construct(protected array $overrides = [])
    {
        $this->base = rtrim((string) config('whatsapp.base_url'), '/');
    }

    /**
     * @param array $overrides  Per-operation success body merged over the default (array) or a
     *                          Closure(Request): array|PromiseInterface; plus 'app_secret' /
     *                          'webhook_verify_token' to pin the generated test secrets.
     */
    public static function fake(array $overrides = []): static
    {
        if (! app()->runningUnitTests() && ! app()->environment('testing')) throw new \LogicException('WhatsAppFake can only be used in tests.');
        config([
            'whatsapp.app_secret' => $overrides['app_secret'] ?? 'test-app-secret-' . Str::random(24),
            'whatsapp.webhook_verify_token' => $overrides['webhook_verify_token'] ?? 'test-verify-token-' . Str::random(16),
        ]);
        // The service captures config when built; rebuild it so it uses the base_url stubbed below.
        app()->forgetInstance(WhatsAppService::class);

        $fake = new static($overrides);
        Http::fake([$fake->base . '/*' => fn (Request $r) => $fake->respond($r)]);

        // Record the `whatsapp` notification channel (by name or class) from Laravel's notification events.
        $ours = fn (string $channel) => in_array($channel, [WhatsAppChannel::NAME, WhatsAppChannel::class], true);
        Event::listen(NotificationSent::class, function (NotificationSent $e) use ($fake, $ours) {
            if (! $ours($e->channel)) {
                return;
            }
            // null response = skipped / failed; a list = one row per number of an array route
            foreach (is_array($e->response) ? $e->response : [$e->response] as $record) {
                if ($record instanceof WhatsappMessage) {
                    $fake->notifications[] = ['notification' => $e->notification, 'notifiable' => $e->notifiable, 'to' => (string) $record->getAttribute('to'), 'record' => $record];
                }
            }
        });
        Event::listen(NotificationFailed::class, function (NotificationFailed $e) use ($fake, $ours) {
            if ($ours($e->channel)) {
                $fake->failedNotifications[] = ['notification' => $e->notification, 'notifiable' => $e->notifiable, 'data' => $e->data];
            }
        });

        return $fake;
    }

    /** Make the next call of $operation fail with a Meta error response (status) or throw (exception). */
    public function failNext(string $operation, int|Throwable $statusOrException = 400, ?array $body = null): static
    {
        if (!in_array($operation, self::OPERATIONS, true)) {
            throw new \InvalidArgumentException("Unknown operation [$operation]; use one of " . implode(', ', self::OPERATIONS));
        }
        $this->failures[$operation][] = [$statusOrException, $body];

        return $this;
    }

    /** Meta's error envelope for a status (190 bad token, 130429 rate limit, else 131026 undeliverable). */
    public static function error(int $status = 400, ?int $code = null, ?string $message = null): array
    {
        [$code, $message] = match (true) {
            $code !== null => [$code, $message ?? 'Error'],
            $status === 401 => [190, 'Invalid OAuth access token - Cannot parse access token'],
            $status === 429 => [130429, 'Rate limit hit'],
            default => [131026, 'Message Undeliverable.'],
        };

        return ['error' => [
            'message' => "(#$code) $message",
            'type' => 'OAuthException',
            'code' => $code,
            'error_data' => ['messaging_product' => 'whatsapp', 'details' => $message],
            'fbtrace_id' => Str::random(23),
        ]];
    }

    // ---- assertions -------------------------------------------------------------------------

    /** A message to $to was accepted by (fake) Meta. $fn(array $body, Request $request): bool */
    public function assertMessageSent(string $to, ?callable $fn = null): static
    {
        PHPUnit::assertNotEmpty($this->sentTo($to, $fn), "No WhatsApp message to [$to] matching the callback was sent.");

        return $this;
    }

    public function assertMessageNotSent(string $to, ?callable $fn = null): static
    {
        PHPUnit::assertEmpty($this->sentTo($to, $fn), "An unexpected WhatsApp message to [$to] was sent.");

        return $this;
    }

    /** Number of messages accepted by (fake) Meta. */
    public function assertSentCount(int $count): static
    {
        PHPUnit::assertCount($count, $this->sent(), 'Unexpected number of WhatsApp messages sent.');

        return $this;
    }

    /** No request at all reached the Graph API (any operation, success or failure). */
    public function assertNothingSent(): static
    {
        PHPUnit::assertEmpty($this->requests(), 'Unexpected WhatsApp Graph API requests were made.');

        return $this;
    }

    public function assertMarkedRead(string $wamid): static
    {
        PHPUnit::assertNotEmpty(
            $this->requests('markRead', fn (Request $r) => ($r['message_id'] ?? null) === $wamid),
            "Message [$wamid] was not marked as read."
        );

        return $this;
    }

    /** $fn(array $body, Request $request): bool */
    public function assertTemplateCreated(?callable $fn = null): static
    {
        PHPUnit::assertNotEmpty(
            $this->requests('createTemplate', fn (Request $r) => !$fn || $fn($r->data(), $r)),
            'No WhatsApp template matching the callback was created.'
        );

        return $this;
    }

    /**
     * A notification of $class went out through the `whatsapp` channel (accepted by fake Meta).
     * $to: any number format; $fn(object $notification, object $notifiable, ?WhatsappMessage $record): bool
     */
    public function assertNotificationSent(string $class, ?string $to = null, ?callable $fn = null): static
    {
        PHPUnit::assertNotEmpty($this->notificationsSent($class, $to, $fn), "No [$class] WhatsApp notification".($to ? " to [$to]" : '').' was sent.');

        return $this;
    }

    public function assertNotificationNotSent(string $class, ?string $to = null): static
    {
        PHPUnit::assertEmpty($this->notificationsSent($class, $to), "An unexpected [$class] WhatsApp notification was sent.");

        return $this;
    }

    /** The channel raised NotificationFailed for $class (optionally with this package/Meta error code). */
    public function assertNotificationFailed(string $class, ?string $code = null): static
    {
        PHPUnit::assertNotEmpty(
            array_filter($this->failedNotifications, fn ($f) => $f['notification'] instanceof $class && ($code === null || ($f['data']['code'] ?? null) === $code)),
            "No failed [$class] WhatsApp notification".($code ? " with code [$code]" : '').'.'
        );

        return $this;
    }

    /** @return list<array{notification: object, notifiable: object, to: string, record: mixed}> */
    public function notificationsSent(?string $class = null, ?string $to = null, ?callable $fn = null): array
    {
        $to = $to === null ? null : $this->normalizePhone($to);

        return array_values(array_filter($this->notifications, fn ($n) => ($class === null || $n['notification'] instanceof $class)
            && ($to === null || $n['to'] === $to)
            && (!$fn || $fn($n['notification'], $n['notifiable'], $n['record']))));
    }

    /** Bodies of the messages Meta accepted, in order. */
    public function sent(): array
    {
        return array_map(fn (Request $r) => $r->data(), $this->requests('send'));
    }

    // ---- internals --------------------------------------------------------------------------

    protected function sentTo(string $to, ?callable $fn): array
    {
        $to = $this->normalizePhone($to);

        return $this->requests('send', fn (Request $r) => ($r['to'] ?? null) === $to && (!$fn || $fn($r->data(), $r)));
    }

    /** @return list<Request> Graph requests (successful only when $operation is given). */
    protected function requests(?string $operation = null, ?callable $filter = null): array
    {
        return Http::recorded(fn (Request $r, $res) => str_starts_with($r->url(), $this->base . '/')
            && ($operation === null || ($this->operation($r) === $operation && $res?->successful()))
            && (!$filter || $filter($r)))
            ->map(fn ($pair) => $pair[0])->values()->all();
    }

    protected function operation(Request $r): string
    {
        $path = substr((string) strtok($r->url(), '?'), strlen($this->base));
        $method = $r->method();

        return match (true) {
            $method === 'POST' && (bool) preg_match('#^/[^/]+/messages$#', $path) => ($r['status'] ?? null) === 'read' ? 'markRead' : 'send',
            (bool) preg_match('#^/[^/]+/message_templates$#', $path) => match ($method) {
                'GET' => 'listTemplates', 'POST' => 'createTemplate', 'DELETE' => 'deleteTemplate', default => 'unknown',
            },
            $method === 'GET' && (bool) preg_match('#^/\d+$#', $path) => 'getTemplate',
            default => 'unknown',
        };
    }

    protected function respond(Request $r)
    {
        $op = $this->operation($r);

        if (!empty($this->failures[$op])) {
            [$failure, $body] = array_shift($this->failures[$op]);
            if ($failure instanceof Throwable) {
                throw $failure;
            }

            return Http::response($body ?? static::error($failure), $failure);
        }

        if ($op === 'unknown') {
            return Http::response(static::error(400, 100, "Unsupported request (not faked by WhatsAppFake): {$r->method()} {$r->url()}"), 400);
        }

        $override = $this->overrides[$op] ?? null;
        if ($override instanceof Closure) {
            return $override($r);
        }

        return Http::response(array_replace_recursive($this->defaults($op, $r), (array) $override), 200);
    }

    /** Success bodies as returned by the Graph API (v23). */
    protected function defaults(string $op, Request $r): array
    {
        return match ($op) {
            'send' => [
                'messaging_product' => 'whatsapp',
                'contacts' => [['input' => $r['to'], 'wa_id' => $r['to']]],
                'messages' => [['id' => static::wamid()] + (($r['type'] ?? null) === 'template' ? ['message_status' => 'accepted'] : [])],
            ],
            'markRead', 'deleteTemplate' => ['success' => true],
            'listTemplates' => ['data' => [], 'paging' => ['cursors' => ['before' => 'MAZDZD', 'after' => 'MjQZD']]],
            'createTemplate' => ['id' => (string) random_int(100000000000000, 999999999999999), 'status' => 'PENDING', 'category' => $r['category'] ?? 'MARKETING'],
            'getTemplate' => [
                'id' => ltrim(substr((string) strtok($r->url(), '?'), strlen($this->base)), '/'),
                'name' => 'sample_template',
                'language' => 'en_US',
                'status' => 'APPROVED',
                'category' => 'MARKETING',
                'components' => [['type' => 'BODY', 'text' => 'Hello {{1}}']],
            ],
        };
    }

    public static function wamid(): string
    {
        return 'wamid.HBgN' . Str::random(52);
    }
}
