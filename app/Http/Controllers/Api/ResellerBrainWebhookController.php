<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ResellerBrain\ResellerBrainCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /api/webhooks/resellerbrain
 * Signed by ResellerBrain: X-RB-Signature = HMAC-SHA256(raw body, RESELLERBRAIN_WEBHOOK_SECRET).
 */
class ResellerBrainWebhookController extends Controller
{
    public function __invoke(Request $request, ResellerBrainCatalogService $service): JsonResponse
    {
        $secret = (string) config('services.resellerbrain.webhook_secret');
        $given = (string) $request->header('X-RB-Signature');

        if ($secret === '' || $given === '' || ! hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $given)) {
            return response()->json(['success' => false, 'message' => 'Invalid signature.'], 401);
        }

        $event = (string) $request->input('event');
        if ($event === 'ping') {
            return response()->json(['success' => true, 'message' => 'pong']);
        }

        try {
            $service->handleWebhook($event, (array) $request->input('data', []));
        } catch (Throwable $e) {
            // ResellerBrain does not retry, and the 15-minute sync will catch up.
            Log::warning('ResellerBrain webhook failed', ['event' => $event, 'error' => $e->getMessage()]);
        }

        return response()->json(['success' => true]);
    }
}
