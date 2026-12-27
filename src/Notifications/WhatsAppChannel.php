<?php

namespace ESolution\WhatsApp\Notifications;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\WhatsApp\Exceptions\WhatsAppApiException;
use ESolution\WhatsApp\Jobs\SendMessageJob;
use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Models\WhatsappMessage as MessageRecord;
use ESolution\WhatsApp\Support\PhoneNumber;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Notification channel `whatsapp`: $notification->toWhatsApp($notifiable) returns a WhatsAppMessage, the number
 * comes from $notifiable->routeNotificationForWhatsApp() (or Notification::route('whatsapp', ...)).
 *
 * Sends through the package's own path: a whatsapp_messages row + SendMessageJob (run inline, so the
 * notification job owns retries), hence the same logs, status webhooks and error columns as the HTTP API.
 * Queue the notification (ShouldQueue) to keep the Graph call off the request.
 */
class WhatsAppChannel
{
    public const NAME = 'whatsapp';

    public function __construct(protected Dispatcher $events) {}

    public function send(object $notifiable, Notification $notification): ?MessageRecord
    {
        $route = $notifiable->routeNotificationFor(self::NAME, $notification);
        if ($route === null || $route === '') {
            return null; // Laravel convention: no route, nothing to send
        }
        /** @var WhatsAppMessage $message */
        $message = $notification->toWhatsApp($notifiable); // @phpstan-ignore method.notFound (the notification's contract)

        $to = is_string($route) ? PhoneNumber::e164($route, (string) config('whatsapp.notifications.default_country_code', '62')) : null;
        if ($to === null) {
            return $this->fail($notifiable, $notification, 'WHATSAPP_INVALID_NUMBER');
        }

        $account = $this->account($message);
        if ($account === null) {
            return $this->fail($notifiable, $notification, 'WHATSAPP_NO_ACCOUNT');
        }

        $record = MessageRecord::create([
            'whatsapp_account_id' => $account->id,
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
            // Permanent (Meta 4xx except 429: number, template, permissions): report, never retry.
            // Transient (5xx, 429, timeouts, anything else): report and rethrow for the queue retry.
            $permanent = $e instanceof WhatsAppApiException && $e->isPermanent();
            $this->fail($notifiable, $notification, $record->error_code ?? 'WHATSAPP_SEND_FAILED', $record, $e, transient: ! $permanent);

            if (! $permanent) {
                throw $e;
            }

            return null;
        }

        return $record->refresh();
    }

    /** Explicit account (must match the current tenant), else the current tenant's default, else (no tenant) resolve(). */
    protected function account(WhatsAppMessage $message): ?WhatsappAccount
    {
        $tenant = app(TenantResolver::class)->current();

        if ($message->accountId !== null) {
            $account = WhatsappAccount::find($message->accountId);

            return $account && ($tenant === null || $account->tenant_id === $tenant) ? $account : null;
        }
        if ($tenant !== null) {
            return WhatsappAccount::where('tenant_id', $tenant)->orderByDesc('is_default')->orderBy('id')->first();
        }

        try {
            return WhatsappAccount::resolve();
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return null;
        }
    }

    protected function fail(object $notifiable, Notification $notification, string $code, ?MessageRecord $record = null, ?Throwable $e = null, bool $transient = false): null
    {
        $this->events->dispatch(new NotificationFailed($notifiable, $notification, self::NAME, array_filter([
            'code' => $code,
            'transient' => $transient,
            'message_id' => $record?->id,
            'exception' => $e,
        ], fn ($v) => $v !== null)));

        return null;
    }
}
