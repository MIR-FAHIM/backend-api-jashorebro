<?php

namespace App\Services\ResellerBrain;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Talks to the ResellerBrain partner API (/api/partner/v1) with AddaBuy's partner keys.
 * Keys live in .env: RESELLERBRAIN_API_URL, RESELLERBRAIN_API_KEY, RESELLERBRAIN_API_SECRET.
 */
class ResellerBrainClient
{
    public function isConfigured(): bool
    {
        return filled(config('services.resellerbrain.api_url'))
            && filled(config('services.resellerbrain.api_key'))
            && filled(config('services.resellerbrain.api_secret'));
    }

    private function http(): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('ResellerBrain is not connected. Add RESELLERBRAIN_API_URL, RESELLERBRAIN_API_KEY and RESELLERBRAIN_API_SECRET to .env.');
        }

        return Http::baseUrl(rtrim((string) config('services.resellerbrain.api_url'), '/') . '/partner/v1')
            ->withHeaders([
                'X-RB-API-KEY' => config('services.resellerbrain.api_key'),
                'X-RB-API-SECRET' => config('services.resellerbrain.api_secret'),
                'Accept' => 'application/json',
            ])
            ->timeout(20)
            ->connectTimeout(5);
    }

    /** @return array{status:int, body:array} */
    private function call(string $method, string $path, array $data = [], bool $retry = true): array
    {
        $request = $this->http();
        if ($retry) {
            $request = $request->retry(2, 300, throw: false);
        }

        $response = $method === 'get' ? $request->get($path, $data) : $request->post($path, $data);

        return ['status' => $response->status(), 'body' => (array) $response->json()];
    }

    private function data(array $result): array
    {
        if ($result['status'] >= 400 || ($result['body']['status'] ?? null) !== 'success') {
            throw new RuntimeException($result['body']['message'] ?? "ResellerBrain answered HTTP {$result['status']}.");
        }

        return (array) ($result['body']['data'] ?? []);
    }

    public function categories(): array
    {
        return $this->data($this->call('get', '/categories'));
    }

    /** Catalog page: search, category_id, in_stock_only, page, per_page. */
    public function products(array $filters = []): array
    {
        return $this->data($this->call('get', '/products', array_filter($filters, fn ($v) => $v !== null && $v !== '')));
    }

    /** Products by ResellerBrain id (max 100): ['products' => [...], 'unavailable_ids' => [...]] */
    public function productsByIds(array $ids): array
    {
        return $this->data($this->call('get', '/products', ['ids' => implode(',', array_slice($ids, 0, 100))]));
    }

    public function product(int $id): array
    {
        return $this->data($this->call('get', "/products/{$id}"));
    }

    /**
     * Never retried automatically: the caller decides. A repeat is safe anyway,
     * because ResellerBrain answers 409 for an external_order_id it already has.
     *
     * @return array{status:int, body:array}
     */
    public function createOrder(array $payload): array
    {
        return $this->call('post', '/orders/create', $payload, retry: false);
    }

    public function orderStatus(string $orderNumber): array
    {
        return $this->data($this->call('get', '/orders/' . rawurlencode($orderNumber) . '/status'));
    }
}
