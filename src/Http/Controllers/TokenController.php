<?php

namespace ESolution\WhatsApp\Http\Controllers;

use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class TokenController extends Controller
{
    public function __construct(protected WhatsAppService $service) {}

    /**
     * Create a new inbound token.
     */
    public function store(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'type' => 'nullable|string',
            'metadata' => 'nullable|array',
            'options' => 'nullable|array',
            'options.format' => 'nullable|in:alphanumeric,numeric,uuid',
            'options.length' => 'nullable|integer|between:6,16',
            'options.expires_in' => 'nullable|integer|between:1,1440',
        ]);

        $token = $this->service->createToken(
            $request->phone,
            $request->input('type', 'otp'),
            $request->input('metadata', []),
            ['tenant_id' => WhatsappAccount::tenantOf($request->user())] + $request->input('options', [])
        );

        // Never return the code: whoever holds it could verify on the user's behalf.
        return response()->json($token->only(['id', 'phone', 'type', 'expires_at']), 201);
    }

    /**
     * Manually consume/verify a token from text.
     */
    public function consume(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'text' => 'required|string|max:1024',
        ]);

        $token = $this->service->consumeToken($request->phone, $request->text, WhatsappAccount::tenantOf($request->user()));

        if (!$token) {
            return response()->json(['message' => 'Token not found or expired'], 404);
        }

        return response()->json($token->only(['id', 'phone', 'type', 'metadata', 'verified_at']));
    }
}
