<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use App\Models\ResellerBrainOrderLink;
use App\Services\ResellerBrain\ResellerBrainCatalogService;
use App\Services\ResellerBrain\ResellerBrainClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Admin → Catalog → "ResellerBrain catalog" tab.
 */
class AdminResellerBrainController extends Controller
{
    public function __construct(
        private ResellerBrainCatalogService $service,
        private ResellerBrainClient $client,
    ) {}

    private function unreachable(RuntimeException $e): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 502);
    }

    /** GET /admin/resellerbrain/catalog?q=&category_id=&in_stock_only=1&page=1 */
    public function catalog(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => 'nullable|string|max:100',
            'category_id' => 'nullable|integer',
            'in_stock_only' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $filters['in_stock_only'] = $request->boolean('in_stock_only', true);

        try {
            $page = $this->service->catalog($filters);
        } catch (RuntimeException $e) {
            return $this->unreachable($e);
        }

        return response()->json([
            'success' => true,
            'data' => $page['products'],
            'meta' => [
                'current_page' => $page['current_page'] ?? 1,
                'last_page' => $page['last_page'] ?? 1,
                'per_page' => $page['per_page'] ?? 24,
                'total' => $page['total'] ?? count($page['products']),
                'default_markup_percent' => $page['default_markup_percent'],
            ],
        ]);
    }

    /** GET /admin/resellerbrain/categories */
    public function categories(): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $this->client->categories()]);
        } catch (RuntimeException $e) {
            return $this->unreachable($e);
        }
    }

    /**
     * POST /admin/resellerbrain/categories/sync
     * Copies the ResellerBrain category tree into AddaBuy, then puts imported products into
     * their ResellerBrain category (only ones without a category, or all with overwrite=1).
     */
    public function syncCategories(Request $request): JsonResponse
    {
        $data = $request->validate(['overwrite' => 'nullable|boolean']);

        try {
            $counts = $this->service->syncCategories();
            $this->service->syncAll(); // learns each imported product's ResellerBrain category
            $matched = $this->service->matchProductCategories((bool) ($data['overwrite'] ?? false));
        } catch (RuntimeException $e) {
            return $this->unreachable($e);
        }

        return response()->json([
            'success' => true,
            'message' => "Categories synced: {$counts['created']} new, {$counts['linked']} matched to existing, {$counts['updated']} updated. {$matched} product(s) moved to their ResellerBrain category.",
            'data' => $counts + ['products_matched' => $matched],
        ]);
    }

    /** POST /admin/resellerbrain/import — one product, or several with the same pricing. */
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rb_product_ids' => 'required|array|min:1|max:50',
            'rb_product_ids.*' => 'integer|min:1',
            'price_mode' => ['required', Rule::in(ResellerBrainCatalogService::PRICE_MODES)],
            'price_value' => 'required|numeric|min:0|max:10000000',
            'category_id' => 'nullable|exists:categories,id',
            'status' => 'nullable|in:draft,published',
            'title' => 'nullable|string|max:255',
        ]);

        $imported = [];
        $failed = [];
        foreach (array_unique($data['rb_product_ids']) as $rbId) {
            try {
                $imported[] = $this->service->import((int) $rbId, [
                    'price_mode' => $data['price_mode'],
                    'price_value' => (float) $data['price_value'],
                    'category_id' => $data['category_id'] ?? null,
                    'status' => $data['status'] ?? 'draft',
                    'title' => count($data['rb_product_ids']) === 1 ? ($data['title'] ?? null) : null,
                ], $request->user());
            } catch (ValidationException $e) {
                $failed[] = ['rb_product_id' => (int) $rbId, 'message' => collect($e->errors())->flatten()->first()];
            } catch (\Illuminate\Database\QueryException $e) {
                // Never show SQL to the admin; the details go to the log.
                report($e);
                $failed[] = ['rb_product_id' => (int) $rbId, 'message' => 'Could not save this product on AddaBuy. Please try again.'];
            } catch (RuntimeException $e) {
                $failed[] = ['rb_product_id' => (int) $rbId, 'message' => $e->getMessage()];
            }
        }

        if (empty($imported)) {
            return response()->json([
                'success' => false,
                'message' => $failed[0]['message'] ?? 'Nothing was added.',
                'errors' => ['rb_product_ids' => array_column($failed, 'message')],
                'data' => ['imported' => [], 'failed' => $failed],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => count($imported) . ' product(s) added to AddaBuy.' . ($failed ? ' ' . count($failed) . ' could not be added.' : ''),
            'data' => ['imported' => $imported, 'failed' => $failed],
        ], 201);
    }

    /** PATCH /admin/resellerbrain/products/{id}/pricing */
    public function updatePricing(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'price_mode' => ['required', Rule::in(ResellerBrainCatalogService::PRICE_MODES)],
            'price_value' => 'required|numeric|min:0|max:10000000',
        ]);

        $product = Product::with('resellerBrainLink')->findOrFail($id);
        $product = $this->service->updatePricing($product, $data['price_mode'], (float) $data['price_value']);

        return response()->json(['success' => true, 'message' => 'AddaBuy price updated.', 'data' => $product]);
    }

    /** POST /admin/resellerbrain/sync — refresh stock and prices now. */
    public function sync(): JsonResponse
    {
        try {
            $counts = $this->service->syncAll();
            $retried = $this->service->retryFailedForwards();
        } catch (RuntimeException $e) {
            return $this->unreachable($e);
        }

        return response()->json([
            'success' => true,
            'message' => "Checked {$counts['checked']} product(s): {$counts['hidden']} hidden, {$counts['shown']} shown again.",
            'data' => $counts + ['orders_retried' => $retried],
        ]);
    }

    /** POST /admin/resellerbrain/orders/{orderId}/send — send (or retry) by hand. */
    public function sendOrder(int $orderId): JsonResponse
    {
        $order = Order::findOrFail($orderId);
        if ($order->status === 'cancelled') {
            return response()->json(['success' => false, 'message' => 'This order is cancelled.'], 422);
        }

        $link = $this->service->forwardOrder($order);
        if (! $link) {
            return response()->json(['success' => false, 'message' => 'This order has no ResellerBrain products.'], 422);
        }

        return response()->json([
            'success' => $link->status === 'sent',
            'message' => $link->status === 'sent'
                ? "Sent to ResellerBrain as {$link->rb_order_number}."
                : 'ResellerBrain did not accept the order: ' . $link->last_error,
            'data' => $link,
        ], $link->status === 'sent' ? 200 : 422);
    }

    /** GET /admin/resellerbrain/orders/{orderId} */
    public function orderLink(int $orderId): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => ResellerBrainOrderLink::where('order_id', $orderId)->first(),
        ]);
    }
}
