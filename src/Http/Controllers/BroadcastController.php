<?php

namespace ESolution\WhatsApp\Http\Controllers;

use Dedoc\Scramble\Attributes\QueryParameter;
use Illuminate\Http\Request;
use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Routing\Controller;
use ESolution\WhatsApp\Models\{WhatsappBroadcast, WhatsappBroadcastRecipient, WhatsappAccount};

class BroadcastController extends Controller
{
    /** List broadcasts the user can access (paginated). */
    #[QueryParameter('status', 'Only broadcasts with this status (draft, scheduled, paused, ...).', type: 'string')]
    public function index(Request $r)
    {
        // per_page is capped at 100 (both modes).
        $page = WhatsappBroadcast::accessibleBy($r->user())
            ->when($r->status, fn($q,$s)=>$q->where('status',$s))
            ->paginate(min(max((int) $r->get('per_page', 25), 1), 100));

        return ApiResponse::enabled() ? ApiResponse::paginated($page) : $page;
    }

    /**
     * Create a draft broadcast with its recipients.
     *
     * `recipients` is a list of phone numbers; schedule it to start sending.
     */
    public function store(Request $r)
    {
        $data = $r->validate([
            'whatsapp_account_id' => 'nullable|integer',
            'name' => 'required|string',
            'type' => 'required|string',
            'payload' => 'required|array',
            'recipients' => 'required|array',
            'chunk_size' => 'nullable|integer',
            'rate_per_min' => 'nullable|integer',
        ]);

        $acc = WhatsappAccount::resolveFor($r->user(), $data['whatsapp_account_id'] ?? null);

        $b = WhatsappBroadcast::create([
            'whatsapp_account_id' => $acc->id ?: ($data['whatsapp_account_id'] ?? null),
            'name' => $data['name'],
            'type' => $data['type'],
            'payload' => $data['payload'],
            'status' => 'draft',
            'chunk_size' => $data['chunk_size'] ?? config('whatsapp.broadcast.chunk_size'),
            'rate_per_min' => $data['rate_per_min'] ?? config('whatsapp.broadcast.rate_per_min'),
        ]);

        $rows = [];
        foreach ($data['recipients'] as $to) {
            $rows[] = [
                'whatsapp_broadcast_id' => $b->id,
                'to' => $to,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            WhatsappBroadcastRecipient::insert($chunk);
        }

        return ApiResponse::enabled() ? ApiResponse::success(['id'=>$b->id,'created'=>true]) : response()->json(['id'=>$b->id,'created'=>true]);
    }

    /** Schedule a broadcast; `whatsapp:broadcast-run` sends it from `scheduled_at`. */
    public function schedule($id, Request $r)
    {
        $b = WhatsappBroadcast::accessibleBy($r->user())->findOrFail($id);
        $data = $r->validate(['scheduled_at'=>'required|date']);
        $b->scheduled_at = $data['scheduled_at'];
        $b->status = 'scheduled';
        $b->save();
        return ApiResponse::enabled() ? ApiResponse::success(['scheduled'=>true]) : response()->json(['scheduled'=>true]);
    }

    /** Pause a broadcast. */
    public function pause($id, Request $r) {
        $b = WhatsappBroadcast::accessibleBy($r->user())->findOrFail($id);
        $b->status = 'paused'; $b->save();
        return ApiResponse::enabled() ? ApiResponse::success(['paused'=>true]) : ['paused'=>true];
    }
    /** Resume a paused broadcast (status back to `scheduled`). */
    public function resume($id, Request $r) {
        $b = WhatsappBroadcast::accessibleBy($r->user())->findOrFail($id);
        $b->status = 'scheduled'; $b->save();
        return ApiResponse::enabled() ? ApiResponse::success(['resumed'=>true]) : ['resumed'=>true];
    }
}
