<?php

namespace ESolution\WhatsApp\Console\Commands;

use Illuminate\Console\Command;
use ESolution\WhatsApp\Models\{WhatsappBroadcast, WhatsappBroadcastRecipient, WhatsappMessage};
use ESolution\WhatsApp\Jobs\{SendBroadcastChunkJob, SendMessageJob};

class BroadcastRunCommand extends Command
{
    protected $signature = 'whatsapp:broadcast-run {--id=}';
    protected $description = 'Pick scheduled broadcasts and enqueue jobs in chunks';

    public function handle(): int
    {
        $query = WhatsappBroadcast::query()
            ->when($this->option('id'), fn($q,$id)=>$q->where('id',$id))
            ->whereIn('status', ['scheduled','running'])
            ->where(function($q){ $q->whereNull('scheduled_at')->orWhere('scheduled_at','<=', now()); });

        $count = 0;
        foreach ($query->cursor() as $b) {
            $b->status = 'running'; $b->save();

            $pendings = WhatsappBroadcastRecipient::where('whatsapp_broadcast_id',$b->id)
                ->whereIn('status', ['pending'])
                ->pluck('id')
                ->toArray();

            if (empty($pendings)) {
                $b->status = 'finished'; $b->save();
                $this->info("Broadcast {$b->id} finished.");
                continue;
            }

            $chunks = array_chunk($pendings, (int)$b->chunk_size);
            foreach ($chunks as $chunk) {
                dispatch((new SendBroadcastChunkJob($b->id, $chunk))
                    ->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue')));
                $count += count($chunk);
            }
            $this->info("Broadcast {$b->id}: dispatched ".count($pendings)." recipients.");
        }

        $this->info("Total dispatched recipients: {$count}");

        if ($requeued = $this->requeueStuckMessages()) {
            $this->info("Re-dispatched {$requeued} stuck broadcast messages.");
        }
        return self::SUCCESS;
    }

    /**
     * Broadcast messages still `queued` after broadcast.stuck_after_minutes lost their SendMessageJob
     * (worker killed between the claim commit and the dispatch). Re-dispatch them once per threshold.
     * Safe against double sends: SendMessageJob claims queued -> sending, so if the original job does
     * still run, only one of the two sends.
     */
    protected function requeueStuckMessages(): int
    {
        $minutes = (int) config('whatsapp.broadcast.stuck_after_minutes', 30);
        if ($minutes <= 0) return 0;

        $count = 0;
        $stuck = WhatsappMessage::where('status', 'queued')
            ->whereNotNull('payload->broadcast_id')
            // JSON containment, not `=`: payload->>'broadcast_id' is text on pgsql and an int binding fails there.
            ->when($this->option('id'), fn ($q, $id) => $q->whereJsonContains('payload->broadcast_id', (int) $id))
            ->where('updated_at', '<', now()->subMinutes($minutes));

        foreach ($stuck->lazyById(200) as $m) {
            // Claim by moving updated_at off the value we read: a concurrent broadcast-run matches 0 rows,
            // and the row is not picked again until another full threshold passes.
            $claimed = WhatsappMessage::whereKey($m->id)->where('status', 'queued')
                ->where('updated_at', $m->getRawOriginal('updated_at'))
                ->update(['updated_at' => now()]);
            if (!$claimed) continue;

            dispatch((new SendMessageJob($m->id))
                ->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue')));
            $count++;
        }

        return $count;
    }
}
