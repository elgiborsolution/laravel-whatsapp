<?php

namespace ESolution\WhatsApp\Http\Controllers;

use Illuminate\Http\Request;
use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Routing\Controller;
use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappMessage};
use ESolution\WhatsApp\Jobs\SendMessageJob;

class MessageController extends Controller
{
    /** Queue a WhatsApp message for sending (SendMessageJob). */
    public function send(Request $r)
    {
        $data = $r->validate([
            'whatsapp_account_id' => 'nullable|integer',
            'to' => 'required|string',
            'type' => 'required|string',
            'payload' => 'required|array'
        ]);

        $acc = WhatsappAccount::resolveFor($r->user(), $data['whatsapp_account_id'] ?? null);

        $msg = WhatsappMessage::create([
            'whatsapp_account_id' => $acc->id ?: ($data['whatsapp_account_id'] ?? null),
            'to' => $data['to'],
            'type' => $data['type'],
            'payload' => $data['payload'],
            'status' => 'queued'
        ]);

        dispatch((new SendMessageJob($msg->id))->onConnection(config('whatsapp.queue_connection'))->onQueue(config('whatsapp.queue')));

        return ApiResponse::enabled() ? ApiResponse::success(['queued' => true, 'message_id' => $msg->id]) : response()->json(['queued' => true, 'message_id' => $msg->id]);
    }
}
