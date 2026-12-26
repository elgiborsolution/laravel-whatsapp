<?php

namespace ESolution\WhatsApp\Http\Controllers;

use ElgiborSolution\Support\Tenancy\TenantResolver;
use ESolution\WhatsApp\Services\WhatsAppService;
use Illuminate\Http\Request;
use ElgiborSolution\Support\Http\ApiResponse;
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
            ['tenant_id' => app(TenantResolver::class)->forUser($request->user())] + $request->input('options', [])
        );

        // Never return the code: whoever holds it could verify on the user's behalf.
        $data = $token->only(['id', 'phone', 'type', 'expires_at']);

        return ApiResponse::enabled() ? ApiResponse::created($data) : response()->json($data, 201);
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

        $token = $this->service->consumeToken($request->phone, $request->text, app(TenantResolver::class)->forUser($request->user()));

        if (!$token) {
            return ApiResponse::enabled()
                ? ApiResponse::error('Token not found or expired', 404)
                : response()->json(['message' => 'Token not found or expired'], 404);
        }

        $data = $token->only(['id', 'phone', 'type', 'metadata', 'verified_at']);

        return ApiResponse::enabled() ? ApiResponse::success($data) : response()->json($data);
    }
}
