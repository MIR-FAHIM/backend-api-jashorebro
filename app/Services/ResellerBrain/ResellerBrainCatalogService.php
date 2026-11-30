<?php

namespace App\Services\ResellerBrain;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\ResellerBrainOrderLink;
use App\Models\ResellerBrainProductLink;
use App\Models\Seller;
use App\Models\User;
use App\Services\LogService;
use App\Services\NotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * ResellerBrain products sold on AddaBuy at AddaBuy's own price.
 *
 * - Import: copies a ResellerBrain product into the AddaBuy catalog (title, photos, variants, stock).
 * - Sync: keeps wholesale price, stock and availability fresh; never touches AddaBuy's price
 *   (except markup mode, which follows wholesale) or the admin's edits to title and description.
 * - Orders: when an AddaBuy order with ResellerBrain items moves to "processing", those items are
 *   booked in ResellerBrain, which delivers them and pays AddaBuy the difference.
 */
class ResellerBrainCatalogService
{
    public const PRICE_MODES = ['fixed', 'markup_percent', 'markup_amount'];

    public const MAX_FORWARD_ATTEMPTS = 5;

    public function __construct(private ResellerBrainClient $client) {}

    // ---------------------------------------------------------------- pricing

    /** ResellerBrain's delivery charge outside Dhaka; the 1% COD charge is taken on price + delivery. */
    public static function deliveryCharge(): float
    {
        return (float) config('services.resellerbrain.delivery_charge', 130);
    }

    /** Lowest AddaBuy price that still leaves a profit after ResellerBrain's 1% COD charge. */
    public static function minPrice(float $wholesale): float
    {
        return (float) ceil(($wholesale + 0.01 * self::deliveryCharge()) / 0.99);
    }

    public static function priceFor(float $wholesale, string $mode, float $value): float
    {
        return (float) match ($mode) {
            'fixed' => round($value, 2),
            'markup_amount' => ceil($wholesale + $value),
            default => ceil($wholesale * (1 + $value / 100)),
        };
    }

    // ---------------------------------------------------------------- catalog

    /** One catalog page from ResellerBrain, with "already on AddaBuy" marks. */
    public function catalog(array $filters): array
    {
        $page = $this->client->products([
            'search' => $filters['q'] ?? null,
            'category_id' => $filters['category_id'] ?? null,
            'in_stock_only' => ($filters['in_stock_only'] ?? true) ? 1 : 0,
            'page' => $filters['page'] ?? 1,
            'per_page' => $filters['per_page'] ?? 24,
        ]);

        $products = collect($page['products'] ?? []);
        $links = ResellerBrainProductLink::whereIn('rb_product_id', $products->pluck('id'))
            ->get()->keyBy('rb_product_id');
        // The AddaBuy category each product will go into (null until categories are synced).
        $categories = Category::whereIn('rb_category_id', $products->pluck('category.id')->filter())
            ->get(['id', 'name', 'rb_category_id'])->keyBy('rb_category_id');

        $page['products'] = $products->map(function (array $p) use ($links, $categories) {
            $link = $links->get($p['id']);
            $wholesale = (float) ($p['admin_price'] ?? 0);
            $category = $categories->get($p['category']['id'] ?? null);

            return $p + [
                'min_addabuy_price' => self::minPrice($wholesale),
                'default_addabuy_price' => self::priceFor($wholesale, 'markup_percent', $this->defaultMarkup()),
                'addabuy_product_id' => $link?->product_id,
                'addabuy_category' => $category ? ['id' => $category->id, 'name' => $category->name] : null,
            ];
        })->values()->all();

        $page['default_markup_percent'] = $this->defaultMarkup();

        return $page;
    }

    private function defaultMarkup(): float
    {
        return (float) config('services.resellerbrain.default_markup_percent', 30);
    }

    // ---------------------------------------------------------------- import

    /**
     * @param  array{price_mode?:string, price_value?:float, category_id?:int|null, status?:string, title?:string|null}  $options
     */
    public function import(int $rbProductId, array $options, User $admin): Product
    {
        if ($existing = ResellerBrainProductLink::where('rb_product_id', $rbProductId)->first()) {
            throw ValidationException::withMessages([
                'rb_product_id' => ["This product is already on AddaBuy (product #{$existing->product_id})."],
            ]);
        }

        $rb = $this->client->product($rbProductId);
        if (empty($rb['available'])) {
            throw ValidationException::withMessages(['rb_product_id' => ['This product is out of stock or no longer sold on ResellerBrain.']]);
        }

        $wholesale = (float) $rb['admin_price'];
        $mode = $options['price_mode'] ?? 'markup_percent';
        $value = (float) ($options['price_value'] ?? $this->defaultMarkup());
        $price = self::priceFor($wholesale, $mode, $value);
        $this->assertPriceCovers($price, $wholesale);

        // No category chosen: use the product's ResellerBrain category (synced into AddaBuy).
        $rbCategoryId = isset($rb['category']['id']) ? (int) $rb['category']['id'] : null;
        $categoryId = ! empty($options['category_id']) ? (int) $options['category_id'] : $this->categoryForRb($rbCategoryId);

        $status = $options['status'] ?? 'draft';
        if ($status === 'published' && ! $categoryId) {
            throw ValidationException::withMessages(['category_id' => ['This product has no ResellerBrain category. Choose an AddaBuy category before publishing.']]);
        }
        // AddaBuy products must have a category: a draft without one waits in "Others"
        // until the category sync can place it.
        $options['category_id'] = $categoryId ?: $this->fallbackCategoryId();

        return DB::transaction(function () use ($rb, $rbCategoryId, $wholesale, $mode, $value, $price, $status, $options, $admin) {
            $title = trim((string) ($options['title'] ?? '')) ?: (string) $rb['name'];

            $product = Product::create([
                'seller_id' => $this->supplierSeller($admin)->id,
                'category_id' => $options['category_id'] ?? null,
                'title' => $title,
                'slug' => $this->uniqueSlug($title),
                'description' => $rb['description'] ?? null,
                'sku' => 'RB-' . $rb['id'],
                'status' => $status,
                'visibility' => 'public',
                'currency' => 'BDT',
                'base_price' => $price,
                'stock_quantity' => (int) $rb['current_stock'],
                'track_inventory' => true,
                'min_order_quantity' => max(1, (int) ($rb['min_qty'] ?? 1)),
                'is_normal_purchase_enabled' => true,
                'is_group_buy_enabled' => false, // stock and price belong to ResellerBrain
                'is_cod_available' => true,
                'is_free_shipping' => false,
                'shipping_charge' => self::deliveryCharge(),
                'weight_kg' => ($rb['weight'] ?? 0) > 0 ? (float) $rb['weight'] : null,
                'created_by' => $admin->id,
                'updated_by' => $admin->id,
            ]);

            foreach (array_values(array_filter((array) ($rb['gallery_images'] ?? []))) as $i => $url) {
                ProductImage::create([
                    'product_id' => $product->id,
                    'image_url' => $url,
                    'alt_text' => $title,
                    'is_primary' => $i === 0,
                    'sort_order' => $i,
                ]);
            }

            $variantMap = [];
            foreach ((array) ($rb['variants'] ?? []) as $v) {
                if (empty($v['is_active'])) {
                    continue;
                }
                $label = trim(($v['attribute'] ?? 'Option') . ': ' . ($v['value'] ?? $v['id']));
                $variant = ProductVariant::create([
                    'product_id' => $product->id,
                    'name' => $label,
                    'sku' => 'RB-' . $rb['id'] . '-' . $v['id'],
                    'stock_quantity' => (int) ($v['stock'] ?? 0),
                    'attributes' => [($v['attribute'] ?? 'Option') => (string) ($v['value'] ?? '')],
                    'is_active' => true,
                ]);
                $variantMap[(string) $variant->id] = (int) $v['id'];
            }

            ResellerBrainProductLink::create([
                'product_id' => $product->id,
                'rb_product_id' => (int) $rb['id'],
                'rb_category_id' => $rbCategoryId,
                'wholesale_price' => $wholesale,
                'max_price' => $rb['max_resell_price'] ?? null,
                'suggested_price' => $rb['suggested_price'] ?? null,
                'price_mode' => $mode,
                'price_value' => $value,
                'rb_stock' => (int) $rb['current_stock'],
                'sync_status' => 'active',
                'variant_map' => $variantMap ?: null,
                'synced_at' => now(),
            ]);

            app(LogService::class)->record(
                event: 'product.created',
                outcome: 'success',
                actor: $admin,
                subject: $product,
                metadata: ['product_id' => $product->id, 'rb_product_id' => (int) $rb['id'], 'base_price' => $price, 'source' => 'resellerbrain'],
                message: "Product '{$title}' added from the ResellerBrain catalog."
            );

            return $product->fresh(['category', 'primaryImage', 'images', 'variants', 'resellerBrainLink']);
        });
    }

    /** Change how an imported product is priced on AddaBuy. */
    public function updatePricing(Product $product, string $mode, float $value): Product
    {
        $link = $product->resellerBrainLink ?? throw ValidationException::withMessages(['product' => ['This product is not from ResellerBrain.']]);
        $price = self::priceFor($link->wholesale_price, $mode, $value);
        $this->assertPriceCovers($price, $link->wholesale_price);

        DB::transaction(function () use ($product, $link, $mode, $value, $price) {
            $link->update(['price_mode' => $mode, 'price_value' => $value]);
            $product->update(['base_price' => $price]);
            $this->applyVisibility($product, $link, $link->sync_status === 'unavailable' ? 'unavailable' : 'active');
        });

        return $product->fresh(['resellerBrainLink']);
    }

    private function assertPriceCovers(float $price, float $wholesale): void
    {
        $min = self::minPrice($wholesale);
        if ($price < $min) {
            throw ValidationException::withMessages([
                'price_value' => ["AddaBuy price ৳{$price} is too low. Wholesale is ৳{$wholesale}; the lowest price that still makes a profit after ResellerBrain's 1% COD charge is ৳{$min}."],
            ]);
        }
    }

    private function supplierSeller(User $admin): Seller
    {
        return Seller::firstOrCreate(['slug' => 'resellerbrain-supply'], [
            'user_id' => $admin->id,
            'store_name' => 'AddaBuy Direct',
            'tagline' => 'Delivered by AddaBuy partner warehouse',
            'contact_phone' => $admin->phone ?? '+8801700000000',
            'district' => 'Dhaka',
            'status' => 'active',
            'verified_at' => now(),
        ]);
    }

    private function uniqueSlug(string $title): string
    {
        $base = Str::slug($title) ?: 'product';
        $slug = $base;
        for ($i = 1; Product::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    // ---------------------------------------------------------------- categories

    /**
     * Mirrors the ResellerBrain category tree into AddaBuy categories.
     * - Already linked: name, picture, order and parent follow ResellerBrain.
     * - Not linked yet: an unlinked AddaBuy category with the same slug or name is reused,
     *   otherwise a new one is created.
     * Categories are never deleted, and "active" stays the admin's choice.
     *
     * @return array{created:int, linked:int, updated:int, total:int}
     */
    public function syncCategories(): array
    {
        $rows = collect($this->client->categories())
            ->filter(fn ($r) => ! empty($r['id']) && filled($r['name'] ?? null))
            ->keyBy(fn ($r) => (int) $r['id']);
        $counts = ['created' => 0, 'linked' => 0, 'updated' => 0, 'total' => $rows->count()];

        DB::transaction(function () use ($rows, &$counts) {
            $linked = Category::whereIn('rb_category_id', $rows->keys())->get()->keyBy('rb_category_id');

            foreach ($rows as $rbId => $r) {
                $name = Str::limit(trim((string) $r['name']), 250, '');
                $image = $r['icon'] ?? $r['banner'] ?? null;
                $order = (int) ($r['order_level'] ?? 0);
                $category = $linked->get($rbId);

                if (! $category) {
                    $slug = Str::slug((string) ($r['slug'] ?? '')) ?: Str::slug($name);
                    $category = Category::whereNull('rb_category_id')
                        ->where(fn ($q) => $q->where('slug', $slug)->orWhere('name', $name))
                        ->orderBy('id')
                        ->first();

                    if ($category) {
                        $category->rb_category_id = $rbId;
                        $counts['linked']++;
                    } else {
                        $category = new Category([
                            'rb_category_id' => $rbId,
                            'name' => $name,
                            'slug' => $this->uniqueCategorySlug($slug ?: 'category'),
                            'is_active' => true,
                        ]);
                        $counts['created']++;
                    }
                }

                $category->fill(['name' => $name, 'order_index' => $order]);
                if ($image) {
                    $category->image_url = $image;
                }
                if ($category->exists && $category->isDirty() && ! $category->isDirty('rb_category_id')) {
                    $counts['updated']++;
                }
                $category->save();
                $linked->put($rbId, $category);
            }

            // Second pass, once every category exists: the same parents as ResellerBrain.
            foreach ($rows as $rbId => $r) {
                $category = $linked->get($rbId);
                $parentRbId = (int) ($r['parent_id'] ?? 0);
                $parentId = $parentRbId && $parentRbId !== $rbId ? $linked->get($parentRbId)?->id : null;
                if ((int) $category->parent_id !== (int) $parentId) {
                    $category->update(['parent_id' => $parentId]);
                }
            }
        });

        return $counts;
    }

    /** AddaBuy category for a ResellerBrain category; syncs the tree once if it isn't there yet. */
    public function categoryForRb(?int $rbCategoryId, bool $syncIfMissing = true): ?int
    {
        if (! $rbCategoryId) {
            return null;
        }
        $id = Category::where('rb_category_id', $rbCategoryId)->value('id');
        if (! $id && $syncIfMissing) {
            try {
                $this->syncCategories();
            } catch (Throwable $e) {
                report($e);

                return null;
            }
            $id = Category::where('rb_category_id', $rbCategoryId)->value('id');
        }

        return $id ? (int) $id : null;
    }

    /**
     * Puts imported products into their ResellerBrain category.
     * Only products without a category, unless $overwrite (then every imported product).
     */
    public function matchProductCategories(bool $overwrite = false): int
    {
        $map = Category::whereNotNull('rb_category_id')->pluck('id', 'rb_category_id');
        $fallback = $this->fallbackCategoryId(create: false);
        $count = 0;

        ResellerBrainProductLink::with('product')->whereNotNull('rb_category_id')
            ->chunkById(200, function (Collection $links) use ($map, $overwrite, $fallback, &$count) {
                foreach ($links as $link) {
                    $categoryId = $map->get($link->rb_category_id);
                    $product = $link->product;
                    if (! $categoryId || ! $product || (int) $product->category_id === (int) $categoryId) {
                        continue;
                    }
                    if ($overwrite || $this->hasNoRealCategory($product, $fallback)) {
                        $product->update(['category_id' => $categoryId]);
                        $count++;
                    }
                }
            });

        return $count;
    }

    /** "Others": where a product without any known category waits. */
    public function fallbackCategoryId(bool $create = true): ?int
    {
        $id = Category::where('slug', 'others')->value('id');
        if (! $id && $create) {
            $id = Category::create(['name' => 'Others', 'slug' => 'others', 'is_active' => true, 'order_index' => 9999])->id;
        }

        return $id ? (int) $id : null;
    }

    private function hasNoRealCategory(Product $product, ?int $fallbackId): bool
    {
        return ! $product->category_id || ($fallbackId && (int) $product->category_id === $fallbackId);
    }

    private function uniqueCategorySlug(string $base): string
    {
        $slug = $base;
        for ($i = 1; Category::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    // ---------------------------------------------------------------- sync

    /** Refresh every imported product (100 per ResellerBrain call). Returns counts. */
    public function syncAll(): array
    {
        $counts = ['checked' => 0, 'hidden' => 0, 'shown' => 0];
        ResellerBrainProductLink::with('product')->chunkById(100, function (Collection $links) use (&$counts) {
            foreach ($this->syncLinks($links) as $k => $n) {
                $counts[$k] += $n;
            }
        });

        return $counts;
    }

    public function syncRbProduct(int $rbProductId): void
    {
        $links = ResellerBrainProductLink::with('product')->where('rb_product_id', $rbProductId)->get();
        if ($links->isNotEmpty()) {
            $this->syncLinks($links);
        }
    }

    private function syncLinks(Collection $links): array
    {
        $counts = ['checked' => 0, 'hidden' => 0, 'shown' => 0];
        $result = $this->client->productsByIds($links->pluck('rb_product_id')->all());
        $fresh = collect($result['products'] ?? [])->keyBy('id');

        foreach ($links as $link) {
            $product = $link->product;
            if (! $product) {
                continue;
            }
            $counts['checked']++;
            $wasHidden = $product->visibility === 'hidden';
            $rb = $fresh->get($link->rb_product_id);

            DB::transaction(function () use ($link, $product, $rb) {
                if (! $rb) {
                    $link->update(['rb_stock' => 0, 'synced_at' => now()]);
                    $product->update(['stock_quantity' => 0]);
                    $this->applyVisibility($product, $link, 'unavailable');

                    return;
                }

                $wholesale = (float) $rb['admin_price'];
                $link->fill([
                    'rb_category_id' => isset($rb['category']['id']) ? (int) $rb['category']['id'] : $link->rb_category_id,
                    'wholesale_price' => $wholesale,
                    'max_price' => $rb['max_resell_price'] ?? null,
                    'suggested_price' => $rb['suggested_price'] ?? null,
                    'rb_stock' => (int) $rb['current_stock'],
                    'synced_at' => now(),
                ])->save();

                $updates = ['stock_quantity' => (int) $rb['current_stock']];
                // A product without a category (or waiting in "Others") gets its ResellerBrain one;
                // never overrides the admin's choice.
                if ($link->rb_category_id && $this->hasNoRealCategory($product, $this->fallbackCategoryId(create: false))) {
                    $categoryId = $this->categoryForRb($link->rb_category_id, syncIfMissing: false);
                    if ($categoryId) {
                        $updates['category_id'] = $categoryId;
                    }
                }
                if ($link->price_mode !== 'fixed') {
                    $updates['base_price'] = self::priceFor($wholesale, $link->price_mode, $link->price_value);
                }
                $product->update($updates);

                $this->syncVariantStock($link, (array) ($rb['variants'] ?? []));
                $this->applyVisibility($product, $link, empty($rb['available']) ? 'unavailable' : 'active');
            });

            $nowHidden = $product->fresh()->visibility === 'hidden';
            if (! $wasHidden && $nowHidden) {
                $counts['hidden']++;
            } elseif ($wasHidden && ! $nowHidden) {
                $counts['shown']++;
            }
        }

        return $counts;
    }

    private function syncVariantStock(ResellerBrainProductLink $link, array $rbVariants): void
    {
        $byRbId = collect($rbVariants)->keyBy('id');
        foreach ((array) $link->variant_map as $variantId => $rbVariantId) {
            $v = $byRbId->get($rbVariantId);
            ProductVariant::where('id', (int) $variantId)->update([
                'stock_quantity' => $v ? (int) $v['stock'] : 0,
                'is_active' => $v ? (bool) $v['is_active'] : false,
            ]);
        }
    }

    /**
     * Hides a product that can't be sold (no stock on ResellerBrain, or wholesale rose above a fixed
     * AddaBuy price) and shows it again once fixed, but only if the sync was what hid it.
     */
    private function applyVisibility(Product $product, ResellerBrainProductLink $link, string $rbState): void
    {
        $status = $rbState;
        if ($status === 'active' && (float) $product->base_price < self::minPrice($link->wholesale_price)) {
            $status = 'price_too_low';
        }
        $previous = $link->getOriginal('sync_status');
        $link->update(['sync_status' => $status]);

        if ($status !== 'active' && $product->visibility === 'public') {
            $product->update(['visibility' => 'hidden']);
            $link->update(['hidden_by_sync' => true]);
        } elseif ($status === 'active' && $link->hidden_by_sync) {
            $product->update(['visibility' => 'public']);
            $link->update(['hidden_by_sync' => false]);
        }

        if ($status !== 'active' && $previous !== $status) {
            $why = $status === 'price_too_low'
                ? "Wholesale price rose to ৳{$link->wholesale_price}, above your AddaBuy price ৳{$product->base_price}."
                : 'It is out of stock or no longer sold on ResellerBrain.';
            app(NotificationService::class)->sendToAdmins(
                event: 'product.resellerbrain_hidden',
                title: "'{$product->title}' was hidden",
                message: $why,
                subject: $product,
                actionUrl: '/admin/catalog',
                dedupKey: "rb_hidden_{$product->id}_{$status}_" . now()->format('YmdH')
            );
        }
    }

    // ---------------------------------------------------------------- orders

    /** Lines of the order that ResellerBrain delivers. */
    private function rbLines(Order $order): Collection
    {
        $order->loadMissing('items.product.resellerBrainLink');

        return $order->items->filter(fn ($item) => $item->product?->resellerBrainLink !== null)->values();
    }

    public function hasRbItems(Order $order): bool
    {
        return $this->rbLines($order)->isNotEmpty();
    }

    /** Books the ResellerBrain items of an AddaBuy order. Safe to call again. */
    public function forwardOrder(Order $order): ?ResellerBrainOrderLink
    {
        $lines = $this->rbLines($order);
        if ($lines->isEmpty()) {
            return null;
        }

        $link = ResellerBrainOrderLink::firstOrCreate(
            ['order_id' => $order->id],
            ['external_order_id' => (string) $order->order_number, 'status' => 'queued']
        );
        if ($link->status === 'sent') {
            return $link;
        }

        $items = $lines->map(function ($item) {
            $productLink = $item->product->resellerBrainLink;
            $rbVariant = $item->product_variant_id
                ? ((array) $productLink->variant_map)[(string) $item->product_variant_id] ?? null
                : null;

            return array_filter([
                'product_id' => $productLink->rb_product_id,
                'quantity' => (int) $item->quantity,
                'selling_price' => (float) $item->unit_price,
                'attribute_id' => $rbVariant,
            ], fn ($v) => $v !== null);
        })->values()->all();

        $note = "AddaBuy order {$order->order_number}";
        if ($order->payment_status === 'paid') {
            $note .= ' | PAID ONLINE ON ADDABUY: do not collect product price';
        }

        $payload = [
            'external_order_id' => $link->external_order_id,
            'customer_name' => (string) ($order->shipping_name ?: ($order->user?->name ?? 'AddaBuy customer')),
            'customer_phone' => (string) ($order->shipping_phone ?: ($order->user?->phone ?? '')),
            'shipping_address' => trim(implode(', ', array_filter([$order->shipping_address, $order->shipping_upazila]))) ?: 'N/A',
            'district' => $order->shipping_district,
            'note' => Str::limit($note, 480, ''),
            'items' => $items,
        ];

        $link->increment('attempts');

        try {
            $res = $this->client->createOrder($payload);
        } catch (Throwable $e) {
            return $this->forwardFailed($order, $link, $e->getMessage());
        }

        $data = (array) ($res['body']['data'] ?? []);
        $errors = (array) ($res['body']['errors'] ?? []);

        if ($res['status'] === 201 || ($res['status'] === 409 && ! empty($errors['order_number']))) {
            $link->update([
                'status' => 'sent',
                'rb_order_number' => $data['order_number'] ?? $errors['order_number'],
                'rb_status_name' => $data['status'] ?? ($errors['status'] ?? 'Pending'),
                'rb_total_cod' => $data['total_cod'] ?? $link->rb_total_cod,
                'rb_profit' => $data['reseller_profit'] ?? $link->rb_profit,
                'last_error' => null,
                'sent_at' => now(),
            ]);

            return $link->fresh();
        }

        return $this->forwardFailed($order, $link, (string) ($res['body']['message'] ?? "HTTP {$res['status']}"));
    }

    private function forwardFailed(Order $order, ResellerBrainOrderLink $link, string $error): ResellerBrainOrderLink
    {
        $link->update(['status' => 'failed', 'last_error' => Str::limit($error, 1000)]);

        app(NotificationService::class)->sendToAdmins(
            event: 'order.resellerbrain_failed',
            title: "Order #{$order->order_number} not sent to ResellerBrain",
            message: Str::limit($error, 200),
            subject: $order,
            actionUrl: '/admin/orders',
            dedupKey: "rb_forward_failed_{$order->id}_{$link->attempts}"
        );

        return $link->fresh();
    }

    /** Retries orders that failed (network, stock) up to MAX_FORWARD_ATTEMPTS times. */
    public function retryFailedForwards(): int
    {
        $count = 0;
        ResellerBrainOrderLink::with('order')
            ->whereIn('status', ['queued', 'failed'])
            ->where('attempts', '<', self::MAX_FORWARD_ATTEMPTS)
            ->get()
            ->each(function (ResellerBrainOrderLink $link) use (&$count) {
                if ($link->order && $link->order->status !== 'cancelled') {
                    $this->forwardOrder($link->order);
                    $count++;
                }
            });

        return $count;
    }

    public function orderCancelledOnAddaBuy(Order $order): void
    {
        $link = ResellerBrainOrderLink::where('order_id', $order->id)->where('status', 'sent')->first();
        if (! $link) {
            return;
        }

        app(NotificationService::class)->sendToAdmins(
            event: 'order.resellerbrain_cancel_needed',
            title: "Cancel {$link->rb_order_number} on ResellerBrain",
            message: "AddaBuy order #{$order->order_number} was cancelled, but its ResellerBrain order {$link->rb_order_number} is still open. Ask ResellerBrain to cancel it.",
            subject: $order,
            actionUrl: '/admin/orders',
            dedupKey: "rb_cancel_needed_{$order->id}"
        );
    }

    // ---------------------------------------------------------------- webhooks

    public function handleWebhook(string $event, array $data): void
    {
        if ($event === 'product.updated' && ! empty($data['product_id'])) {
            $this->syncRbProduct((int) $data['product_id']);

            return;
        }

        if ($event === 'order.status_changed' && ! empty($data['external_order_id'])) {
            $link = ResellerBrainOrderLink::with('order')->where('external_order_id', (string) $data['external_order_id'])->first();
            if (! $link) {
                return;
            }
            $before = $link->rb_status_type;
            $link->update([
                'status' => 'sent',
                'rb_order_number' => $data['order_number'] ?? $link->rb_order_number,
                'rb_status_name' => $data['status_name'] ?? $link->rb_status_name,
                'rb_status_type' => $data['status_type'] ?? $link->rb_status_type,
            ]);

            if (($data['status_type'] ?? null) !== $before && $link->order) {
                app(NotificationService::class)->sendToAdmins(
                    event: 'order.resellerbrain_status',
                    title: "Order #{$link->order->order_number}: ResellerBrain says " . ($data['status_name'] ?? 'updated'),
                    message: 'Update the AddaBuy order status to match if needed.',
                    subject: $link->order,
                    actionUrl: '/admin/orders',
                    dedupKey: "rb_status_{$link->id}_" . ($data['status_id'] ?? '') . '_' . ($data['status_type'] ?? '')
                );
            }
        }
    }
}
