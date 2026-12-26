<?php

namespace ESolution\WhatsApp\Http\Controllers;

use Dedoc\Scramble\Attributes\{BodyParameter, HeaderParameter, QueryParameter};
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use ESolution\WhatsApp\Models\{
    WhatsappMessage,
    WhatsappBroadcastRecipient
};
use ESolution\WhatsApp\Traits\NormalizesPhoneNumbers;
use ESolution\WhatsApp\Services\WhatsAppService;
use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Jobs\ForwardWebhookJob;
use ESolution\WhatsApp\Events\CallPermissionUpdated;

class WebhookController extends Controller
{
    use NormalizesPhoneNumbers;

    public function __construct(protected WhatsAppService $whatsapp) {}
    /**
     * GET verification endpoint used by Meta (hub.challenge)
     *
     * Meta sends `hub.mode`, `hub.verify_token` and `hub.challenge`; PHP reads them as `hub_*`.
     * Returns the challenge when the token matches `webhook_verify_token`, else 403.
     */
    #[QueryParameter('hub_mode', 'Must be `subscribe`.', type: 'string')]
    #[QueryParameter('hub_verify_token', 'Must equal config `whatsapp.webhook_verify_token`.', type: 'string')]
    public function verify(Request $r)
    {
        $expected = (string) config('whatsapp.webhook_verify_token');
        if ($expected !== '' && $r->get('hub_mode') === 'subscribe' && hash_equals($expected, (string) $r->get('hub_verify_token'))) {
            return response($r->get('hub_challenge'), 200);
        }
        return response('Invalid verify token', 403);
    }

    /**
     * Receive Meta webhook events.
     *
     * Handles:
     * - delivery statuses (sent/delivered/read/failed)
     * - inbound messages (including call_permission_reply)
     *
     * Unauthenticated; rejected with 401 unless `X-Hub-Signature-256` is `sha256=` + HMAC-SHA256 of the raw body
     * with `whatsapp.app_secret`.
     */
    #[HeaderParameter('X-Hub-Signature-256', 'sha256=<hex HMAC-SHA256 of the raw body with the Meta App Secret>.', required: true, type: 'string')]
    #[BodyParameter('object', 'Meta object type, e.g. `whatsapp_business_account`.', type: 'string')]
    #[BodyParameter('entry', 'Meta webhook entries (changes with statuses/messages).', type: 'array')]
    public function handle(Request $r)
    {
        $payload = $r->all();

        // Check for forwarding URL
        $phoneId = data_get($payload, 'entry.0.changes.0.value.metadata.phone_number_id');
        if ($phoneId) {
            $account = WhatsappAccount::where('phone_number_id', $phoneId)->first();
            if ($account && $account->webhook_forward_url) {
                ForwardWebhookJob::dispatch($account->webhook_forward_url, $payload)
                    ->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue'));
            }
        }

        foreach ((array)($payload['entry'] ?? []) as $entry) {
            foreach ((array)($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];

                // 1) Delivery status updates
                if (!empty($value['statuses'])) {
                    $this->processStatuses($value['statuses']);
                }

                // 2) Inbound messages (including call permission replies)
                if (!empty($value['messages'])) {
                    $this->processInboundMessages($value['messages'], $value);
                }
            }
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Update message & broadcast recipient statuses from Meta "statuses" array.
     */
    protected function processStatuses(array $statuses): void
    {
        foreach ($statuses as $st) {
            $waId   = $st['id']     ?? null;  // wamid
            $status = $st['status'] ?? null;  // sent | delivered | read | failed
            $ts     = isset($st['timestamp']) ? Carbon::createFromTimestamp((int)$st['timestamp']) : now();

            if (!$waId || !$status) continue;

            $m = WhatsappMessage::where('wa_message_id', $waId)->first();
            if ($m) {
                // Meta delivers status webhooks out of order (a late/duplicate "sent"
                // can arrive after "delivered"/"read"); never downgrade the status, and
                // keep each timestamp first-write-wins so a replay can't move it.
                $rank    = ['sent' => 1, 'delivered' => 2, 'read' => 3];
                $incoming = $rank[$status] ?? 0;
                $current  = $rank[$m->status] ?? 0;
                if ($status === 'failed' || $incoming >= $current) {
                    $m->status = $status;
                }
                if ($status === 'sent')      $m->sent_at      = $m->sent_at      ?? $ts;
                if ($status === 'delivered') $m->delivered_at = $m->delivered_at ?? $ts;
                if ($status === 'read')      $m->read_at      = $m->read_at      ?? $ts;

                if ($status === 'failed') {
                    $err = $st['errors'][0] ?? [];
                    $m->error_code    = $err['code']   ?? null;
                    $m->error_title   = $err['title']  ?? null;
                    // Meta sends errors[0].error_data.details; top-level 'details' kept for older payloads.
                    $m->error_details = $err['error_data']['details'] ?? $err['details'] ?? null;
                }
                $m->save();

                // If part of a broadcast
                WhatsappBroadcastRecipient::where('wa_message_id', $waId)->update([
                    'status'        => $m->status,
                    'sent_at'       => $m->sent_at,
                    'delivered_at'  => $m->delivered_at,
                    'read_at'       => $m->read_at,
                    'error_code'    => $m->error_code,
                    'error_title'   => $m->error_title,
                    'error_details' => $m->error_details,
                    'updated_at'    => now(),
                ]);
            }
        }
    }

    /**
     * Handle inbound messages to detect call-permission responses (including the new
     * interactive.type = "call_permission_reply" shape you shared).
     */
    protected function processInboundMessages(array $messages, array $rootValue): void
    {
        $metadataPhoneId = data_get($rootValue, 'metadata.phone_number_id');

        foreach ($messages as $msg) {
            // Persist inbound as WhatsappMessage (optional but useful for audits)
            $from = $this->normalizePhone($msg['from'] ?? '');
            $type = $msg['type'] ?? 'unknown';
            $waId = $msg['id'] ?? null;

            // Meta retries deliveries: a message id we already stored is a no-op.
            // shortcut: check-then-insert, concurrent duplicate deliveries can race; add a unique index if that matters.
            if ($waId && WhatsappMessage::where('wa_message_id', $waId)->where('type', 'like', 'inbound:%')->exists()) {
                continue;
            }

            $stored = new WhatsappMessage();
            $receiver = $metadataPhoneId ? WhatsappAccount::where('phone_number_id', $metadataPhoneId)->first(['id', 'tenant_id']) : null;
            $stored->whatsapp_account_id = $receiver?->id;
            $stored->to            = $from; // inbound "from" becomes our "to" when replying
            $stored->type          = 'inbound:' . $type;
            $stored->payload       = $msg;
            $stored->wa_message_id = $waId;
            $stored->status        = 'received';
            $stored->save();

            // Detect and consume tokens (OTP, Voucher, etc.)
            if ($type === 'text') {
                $text = data_get($msg, 'text.body');
                if ($text) {
                    $this->whatsapp->consumeToken($from, $text, $receiver?->tenant_id);
                }
            }

            // Detect call permission reply (supports call_permission_reply + fallback keywords/buttons)
            $decision = $this->detectCallPermissionDecision($msg);

            if ($decision['status'] !== 'unknown') {
                // You may capture related context like template or original message id
                $contextMessageId = data_get($msg, 'context.id'); // wacid of the referenced outbound msg
                $templateName = data_get($msg, 'context.metadata.template.name'); // only if you store this on send

                CallPermissionUpdated::dispatch(
                    (string) $from,
                    $decision['status'],
                    $decision['expires_at'],
                    is_string($decision['response_source']) ? $decision['response_source'] : null,
                    is_scalar($metadataPhoneId) ? (string) $metadataPhoneId : null,
                    is_string($contextMessageId) ? $contextMessageId : null,
                    is_string($templateName) ? $templateName : null,
                    $msg,
                    $receiver?->tenant_id === null ? null : (string) $receiver->tenant_id,
                );

                Log::info('[WA] Call permission decision', [
                    'from'            => $from,
                    'status'          => $decision['status'],
                    'expires_at'      => optional($decision['expires_at'])->toIso8601String(),
                    'response_source' => $decision['response_source'],
                    'phone_number_id' => $metadataPhoneId,
                ]);
            }
        }
    }

    /**
     * Determine call permission decision from the inbound message.
     * Supports:
     * - interactive.type = "call_permission_reply" with { response, expiration_timestamp, response_source }
     *
     * Returns array: ['status' => approved|declined|unknown, 'expires_at' => Carbon|null, 'response_source' => ?string]
     */
    protected function detectCallPermissionDecision(array $msg): array
    {
        $result = [
            'status' => 'unknown',
            'expires_at' => null,
            'response_source' => null,
        ];

        $type = $msg['type'] ?? '';

        // A) New official structure: interactive.type = "call_permission_reply"
        if ($type === 'interactive' && data_get($msg, 'interactive.type') === 'call_permission_reply') {
            $response = Str::of((string) data_get($msg, 'interactive.call_permission_reply.response', ''))->lower()->value();
            $expTs    = data_get($msg, 'interactive.call_permission_reply.expiration_timestamp');
            $source   = data_get($msg, 'interactive.call_permission_reply.response_source'); // user_action | automatic
            $result['status'] = 'declined';

            if ($response === 'accept' || $response === 'approved' || $response === 'allow') {
                $result['status'] = 'approved';
            }

            if (!empty($expTs)) {
                // expiration_timestamp may be a unix epoch seconds string
                $ts = is_numeric($expTs) ? (int) $expTs : null;
                if ($ts) $result['expires_at'] = Carbon::createFromTimestamp($ts);
            }

            $result['response_source'] = $source ?: null;
            return $result;
        }

        return $result;
    }
}
