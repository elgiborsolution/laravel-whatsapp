<?php

namespace ESolution\WhatsApp\Notifications;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\WhatsApp\Exceptions\WhatsAppApiException;
use ESolution\WhatsApp\Jobs\SendMessageJob;
use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Models\WhatsappMessage as MessageRecord;
use ESolution\WhatsApp\Support\PhoneNumber;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use InvalidArgumentException;
use Throwable;

/**
 * Notification channel `whatsapp`: $notification->toWhatsApp($notifiable) returns a WhatsAppMessage, the number(s)
 * come from $notifiable->routeNotificationForWhatsApp() (or Notification::route('whatsapp', ...)).
 *
 * Sends through the package's own path: a whatsapp_messages row + SendMessageJob (run inline, so the
 * notification job owns retries), hence the same logs, status webhooks and error columns as the HTTP API.
 * Queue the notification (ShouldQueue) to keep the Graph call off the request. Delivery is at-least-once.
 */
class WhatsAppChannel
{
    public const NAME = 'whatsapp';

    public function __construct(protected Dispatcher $events) {}

    /** @return MessageRecord|list<MessageRecord>|null one row per accepted number (a list for an array route) */
    public function send(object $notifiable, Notification $notification): MessageRecord|array|null
    {
        $route = $notifiable->routeNotificationFor(self::NAME, $notification);
        if ($route === null || $route === '' || $route === []) {
            return null; // Laravel convention: no route, nothing to send
        }

        try {
            $message = $notification->toWhatsApp($notifiable); // @phpstan-ignore method.notFound (the notification's contract)
        } catch (InvalidArgumentException $e) {
            return $this->fail($notifiable, $notification, 'WHATSAPP_INVALID_MESSAGE', exception: $e);
        }
        if (! $message instanceof WhatsAppMessage) {
            return $this->fail($notifiable, $notification, 'WHATSAPP_INVALID_MESSAGE');
        }

        $account = $this->account($message, $notifiable);
        if ($account === null) {
            return $this->fail($notifiable, $notification, 'WHATSAPP_NO_ACCOUNT');
        }

        $sent = [];
        foreach (is_array($route) ? array_values($route) : [$route] as $number) {
            $to = is_string($number) ? PhoneNumber::e164($number, (string) config('whatsapp.notifications.default_country_code', '62')) : null;
            if ($to === null) {
                $this->fail($notifiable, $notification, 'WHATSAPP_INVALID_NUMBER');

                continue;
            }
            if ($record = $this->sendOne($notifiable, $notification, $message, $account, $to)) {
                $sent[] = $record;
            }
        }

        return is_array($route) ? $sent : ($sent[0] ?? null);
    }

    protected function sendOne(object $notifiable, Notification $notification, WhatsAppMessage $message, WhatsappAccount $account, string $to): ?MessageRecord
    {
        $record = MessageRecord::create([
            'whatsapp_account_id' => $account->id ?: null, // `.env` single account has no row
            'to' => substr($to, 1), // Meta's format (E.164 without '+'), as normalizePhone() stores it
            'type' => $message->type,
            'payload' => $message->payload,
            'status' => 'queued',
        ]);

        $job = new SendMessageJob($record->id);
        try {
            app()->call([$job, 'handle']);
        } catch (Throwable $e) {
            $job->failed($e); // final state for this row; a retry of the notification creates a new row
            $record->refresh();
            // Permanent (Meta rejects the request itself: number, template, parameters): report, never retry.
            // Transient (5xx, 429, throttling codes, credentials, timeouts, anything unknown): report and rethrow.
            $transient = ! $e instanceof WhatsAppApiException || $e->isTransient();
            $this->fail($notifiable, $notification, $record->error_code ?? 'WHATSAPP_SEND_FAILED', $record, $e, $transient);

            if ($transient) {
                throw $e;
            }

            return null;
        }

        return $record->refresh();
    }

    /**
     * Tenant: the message's tenant(), else TenantResolver::current(), else the notifiable's own (forUser) when it is
     * a user. With a tenant: an explicit account must be that tenant's, else its default account. Without one: only
     * the `.env` single account or an unowned (tenant_id null) account. Never another tenant's account.
     */
    protected function account(WhatsAppMessage $message, object $notifiable): ?WhatsappAccount
    {
        $resolver = app(TenantResolver::class);
        $tenant = $message->tenant ?? $resolver->current()
            ?? ($notifiable instanceof Authenticatable ? $resolver->forUser($notifiable) : null);

        if ($message->accountId !== null) {
            $account = WhatsappAccount::find($message->accountId);
            $owner = $account?->tenant_id === null ? null : (string) $account->tenant_id;

            return $account && $owner === $tenant ? $account : null;
        }

        return WhatsappAccount::defaultFor($tenant);
    }

    protected function fail(object $notifiable, Notification $notification, string $code, ?MessageRecord $record = null, ?Throwable $exception = null, bool $transient = false): null
    {
        $this->events->dispatch(new NotificationFailed($notifiable, $notification, self::NAME, array_filter([
            'code' => $code,
            'transient' => $transient,
            'message_id' => $record?->id,
            'exception' => $exception,
        ], fn ($v) => $v !== null)));

        return null;
    }
}
