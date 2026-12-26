<?php

namespace ESolution\WhatsApp\Http\Controllers;

use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Services\TechProvider\AnalyticsService;
use Illuminate\Http\Request;
use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Routing\Controller;

class AnalyticsController extends Controller
{
    public function __construct(protected AnalyticsService $service) {}

    /**
     * Get WABA messaging metrics.
     */
    public function wabaMetrics(Request $request, WhatsappAccount $account)
    {
        $request->validate([
            'granularity' => 'nullable|string|in:HALF_HOUR,DAY,MONTH',
            'start' => 'nullable|string',
            'end' => 'nullable|string',
        ]);

        $data = $this->service->getWabaAnalytics(
            $account,
            $request->query('granularity', 'DAY'),
            $request->query('start'),
            $request->query('end')
        );

        return ApiResponse::enabled() ? ApiResponse::success($data) : response()->json($data);
    }

    /**
     * Get phone number health status and quality rating.
     */
    public function phoneHealth(WhatsappAccount $account, string $phoneNumberId)
    {
        abort_unless($account->ownsPhoneNumber($phoneNumberId), 404);
        $data = $this->service->getPhoneNumberHealth($account, $phoneNumberId);

        return ApiResponse::enabled() ? ApiResponse::success($data) : response()->json($data);
    }
}
