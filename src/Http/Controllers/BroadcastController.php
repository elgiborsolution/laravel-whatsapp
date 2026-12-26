<?php

namespace ESolution\WhatsApp\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use ESolution\WhatsApp\Models\{WhatsappBroadcast, WhatsappBroadcastRecipient, WhatsappAccount};

class BroadcastController extends Controller
{
    public function index(Request $r)
    {
        return WhatsappBroadcast::accessibleBy($r->user())
            ->when($r->status, fn($q,$s)=>$q->where('status',$s))
            ->paginate($r->get('per_page', 25));
    }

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

        return response()->json(['id'=>$b->id,'created'=>true]);
    }

    public function schedule($id, Request $r)
    {
        $b = WhatsappBroadcast::accessibleBy($r->user())->findOrFail($id);
        $data = $r->validate(['scheduled_at'=>'required|date']);
        $b->scheduled_at = $data['scheduled_at'];
        $b->status = 'scheduled';
        $b->save();
        return response()->json(['scheduled'=>true]);
    }

    public function pause($id, Request $r) {
        $b = WhatsappBroadcast::accessibleBy($r->user())->findOrFail($id);
        $b->status = 'paused'; $b->save();
        return ['paused'=>true];
    }
    public function resume($id, Request $r) {
        $b = WhatsappBroadcast::accessibleBy($r->user())->findOrFail($id);
        $b->status = 'scheduled'; $b->save();
        return ['resumed'=>true];
    }
}
