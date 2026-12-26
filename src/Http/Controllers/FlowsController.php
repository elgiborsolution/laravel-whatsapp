<?php

namespace ESolution\WhatsApp\Http\Controllers;

use ESolution\WhatsApp\Models\WhatsappAccount;
use ESolution\WhatsApp\Services\TechProvider\FlowsService;
use Illuminate\Http\Request;
use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Routing\Controller;

class FlowsController extends Controller
{
    public function __construct(protected FlowsService $service) {}

    /**
     * List all flows for a WABA.
     */
    public function index(WhatsappAccount $account)
    {
        $data = $this->service->listFlows($account);

        return ApiResponse::enabled() ? ApiResponse::success($data) : response()->json($data);
    }

    /**
     * Create a new WhatsApp Flow.
     */
    public function store(Request $request, WhatsappAccount $account)
    {
        $request->validate([
            'name' => 'required|string',
            'categories' => 'required|array',
        ]);

        $data = $this->service->createFlow($account, $request->name, $request->categories);

        return ApiResponse::enabled() ? ApiResponse::success($data) : response()->json($data);
    }

    /**
     * Update a flow (upload JSON asset).
     */
    public function updateAsset(Request $request, WhatsappAccount $account, string $flowId)
    {
        abort_unless($this->service->belongsToAccount($account, $flowId), 404);
        $request->validate([
            'file' => 'required|file',
        ]);

        $path = $request->file('file')->getRealPath();

        $success = $this->service->updateFlowAsset($account, $flowId, $path);

        return ApiResponse::enabled() ? ApiResponse::success(['success' => $success]) : response()->json(['success' => $success]);
    }

    /**
     * Publish a flow.
     */
    public function publish(WhatsappAccount $account, string $flowId)
    {
        abort_unless($this->service->belongsToAccount($account, $flowId), 404);
        $success = $this->service->publishFlow($account, $flowId);

        return ApiResponse::enabled() ? ApiResponse::success(['success' => $success]) : response()->json(['success' => $success]);
    }
}
