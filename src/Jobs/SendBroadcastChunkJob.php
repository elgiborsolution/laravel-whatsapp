<?php

namespace ESolution\WhatsApp\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use ESolution\WhatsApp\Models\{WhatsappBroadcast, WhatsappBroadcastRecipient, WhatsappMessage, WhatsappAccount};

class SendBroadcastChunkJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $broadcastId, public array $recipientIds) {}

    public function tries(): int
    {
        return 1 + max(0, (int) config('whatsapp.broadcast.max_retries', 3));
    }

    public function backoff(): int
    {
        return max(0, (int) config('whatsapp.broadcast.retry_delay_seconds', 30));
    }

    public function handle(): void
    {
        $b = WhatsappBroadcast::find($this->broadcastId);
        if (!$b || $b->status === 'paused') return;

        $acc = WhatsappAccount::resolve($b->whatsapp_account_id);
        $rpm = max(60, (int)$b->rate_per_min);

        foreach (WhatsappBroadcastRecipient::whereIn('id', $this->recipientIds)->where('status', 'pending')->cursor() as $rec) {
            RateLimiter::attempt(
                'wa-broadcast:' . $acc->phone_number_id,
                $rpm,
                function () use ($b, $acc, $rec) {
                    // Claim + message in one transaction: an error or crash rolls back to pending, and an
                    // overlapping chunk job (broadcast-run re-dispatches pending rows) skips a claimed row.
                    $msg = DB::transaction(function () use ($b, $acc, $rec) {
                        if (!WhatsappBroadcastRecipient::whereKey($rec->id)->where('status', 'pending')->update(['status' => 'queued'])) {
                            return null;
                        }
                        return WhatsappMessage::create([
                            'whatsapp_account_id' => $acc->id ?: null,
                            'to'   => $rec->to,
                            'type' => $b->type,
                            'payload' => array_merge($b->payload, ['broadcast_id' => $b->id]),
                            'status' => 'queued',
                        ]);
                    });
                    if (!$msg) return;
                    // A hard kill between commit and push leaves the message queued with no job:
                    // whatsapp:broadcast-run re-dispatches it after broadcast.stuck_after_minutes.
                    try {
                        dispatch(new \ESolution\WhatsApp\Jobs\SendMessageJob($msg->id))
                            ->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue'));
                    } catch (\Throwable $e) {
                        // Not queued: release the claim so a retry or the next broadcast-run picks it up.
                        WhatsappBroadcastRecipient::whereKey($rec->id)->update(['status' => 'pending']);
                        $msg->forceFill(['status' => 'failed', 'error_details' => $e->getMessage()])->save();
                        throw $e;
                    }
                },
                60
            );
        }
    }
}
