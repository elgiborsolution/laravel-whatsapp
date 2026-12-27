<?php

namespace ESolution\WhatsApp\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use ESolution\WhatsApp\Models\{WhatsappMessage, WhatsappAccount, WhatsappBroadcastRecipient};
use ESolution\WhatsApp\Services\WhatsAppService;

class SendMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $backoff = 30;

    public function __construct(public int $messageId) {}

    public function handle(WhatsAppService $svc): void
    {
        // Claim before sending: a duplicate job (e.g. re-dispatched by the broadcast-run stuck sweeper while
        // the original was still queued) finds the row already taken and skips, so Meta gets one request.
        // A worker killed mid-send leaves `sending`; it is never re-sent (outcome unknown, at-most-once).
        if (!WhatsappMessage::whereKey($this->messageId)->whereIn('status', ['queued', 'retrying'])->update(['status' => 'sending'])) {
            return;
        }
        $msg = WhatsappMessage::find($this->messageId);
        $payload = $msg->payload;
        $to = $msg->to;

        // Everything that can throw after the claim stays in the try, so the row never stays `sending` without a send.
        try {
            $acc = WhatsappAccount::resolve($msg->whatsapp_account_id);
            $resp = $this->send($svc, $acc, $msg, $to, $payload);
        } catch (\Throwable $e) {
            // The queue retries up to $tries; the last attempt (or failed()) marks the message failed.
            $this->recordFailure($msg, $e, $this->attempts() >= $this->tries ? 'failed' : 'retrying');
            throw $e;
        }

        $waId = $resp['messages'][0]['id'] ?? null;
        $msg->wa_message_id = $waId;
        $msg->status = 'sent';
        $msg->sent_at = now();
        $msg->save();

        if ($waId && isset($payload['broadcast_id'])) {
            WhatsappBroadcastRecipient::where('whatsapp_broadcast_id', $payload['broadcast_id'])
                ->where('to', $msg->to)
                ->update(['wa_message_id' => $waId, 'status' => 'sent', 'sent_at' => now()]);
        }
    }

    public function failed(\Throwable $e): void
    {
        if ($msg = WhatsappMessage::find($this->messageId)) {
            $this->recordFailure($msg, $e, 'failed');
        }
    }

    protected function send(WhatsAppService $svc, WhatsappAccount $acc, WhatsappMessage $msg, string $to, array $payload): array
    {
        return match ($msg->type) {
            'text' => $svc->sendText($acc, $to, $payload['body'] ?? '', $payload['preview_url'] ?? null),
            'template' => $svc->sendTemplate($acc, $to, $payload['name'], $payload['language'] ?? 'en_US', $payload['components'] ?? []),
            'image', 'audio', 'video', 'document' => $svc->sendMedia($acc, $to, $msg->type, $payload),
            'location' => $svc->sendLocation($acc, $to, (float)$payload['lat'], (float)$payload['lng'], $payload['name'] ?? null, $payload['address'] ?? null),
            'interactive' => $svc->sendInteractive($acc, $to, $payload),
            default => throw new \InvalidArgumentException('Unsupported type ' . $msg->type),
        };
    }

    protected function recordFailure(WhatsappMessage $msg, \Throwable $e, string $status): void
    {
        // WhatsAppService errors carry Meta's JSON body: {"error":{"message":..,"code":..}}
        $body = json_decode((string) strstr($e->getMessage(), '{'), true);
        $msg->forceFill([
            'status' => $status,
            'error_code' => isset($body['error']['code']) ? (string) $body['error']['code'] : null,
            'error_title' => isset($body['error']['message']) ? mb_substr((string) $body['error']['message'], 0, 255) : null,
            'error_details' => $e->getMessage(),
        ])->save();
    }
}
