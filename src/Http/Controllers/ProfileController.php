<?php

namespace ESolution\WhatsApp\Http\Controllers;

use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Services\TechProvider\ProfileService;
use Illuminate\Http\Request;
use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Routing\Controller;

class ProfileController extends Controller
{
    public function __construct(protected ProfileService $service) {}

    /**
     * Get WhatsApp Business Profile.
     */
    public function show(WhatsappAccount $account, string $phoneNumberId)
    {
        abort_unless($account->ownsPhoneNumber($phoneNumberId), 404);
        $data = $this->service->getProfile($account, $phoneNumberId);

        return ApiResponse::enabled() ? ApiResponse::success($data) : response()->json($data);
    }

    /**
     * Update WhatsApp Business Profile.
     */
    public function update(Request $request, WhatsappAccount $account, string $phoneNumberId)
    {
        abort_unless($account->ownsPhoneNumber($phoneNumberId), 404);
        $request->validate([
            'about' => 'nullable|string',
            'address' => 'nullable|string',
            'description' => 'nullable|string',
            'email' => 'nullable|email',
            'profile_picture_url' => 'nullable|url',
            'websites' => 'nullable|array',
            'vertical' => 'nullable|string',
        ]);

        $success = $this->service->updateProfile($account, $phoneNumberId, $request->all());

        return ApiResponse::enabled() ? ApiResponse::success(['success' => $success]) : response()->json(['success' => $success]);
    }
}
