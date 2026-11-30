<?php

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ResellerBrainOrderLink;
use App\Models\ResellerBrainProductLink;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderStatusService;
use App\Services\ResellerBrain\ResellerBrainCatalogService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

function rbProduct(array $override = []): array
{
    return array_merge([
        'id' => 77,
        'available' => true,
        'name' => 'Electric Rice Cooker',
        'slug' => 'electric-rice-cooker',
        'sku' => 'RC-1',
        'admin_price' => 750,
        'suggested_price' => 975,
        'max_resell_price' => 1125,
        'current_stock' => 12,
        'min_qty' => 1,
        'weight' => 2,
        'primary_image_url' => 'https://cdn.rb.test/a.jpg',
        'gallery_images' => ['https://cdn.rb.test/a.jpg', 'https://cdn.rb.test/b.jpg'],
        'description' => 'Cooks rice.',
        'category' => ['id' => 3, 'name' => 'Kitchen'],
        'variants' => [
            ['id' => 501, 'attribute_id' => 1, 'attribute' => 'Size', 'value' => '1.8L', 'stock' => 7, 'is_active' => true],
        ],
    ], $override);
}

function rbOk(array $data, int $status = 200): \GuzzleHttp\Promise\PromiseInterface
{
    return Http::response(['status' => 'success', 'message' => 'ok', 'data' => $data], $status);
}

beforeEach(function () {
    config([
        'services.resellerbrain.api_url' => 'https://rb.test/api',
        'services.resellerbrain.api_key' => 'rb_live_pk_test',
        'services.resellerbrain.api_secret' => 'rb_live_sk_test',
        'services.resellerbrain.webhook_secret' => 'rb_whsec_test',
        'services.resellerbrain.default_markup_percent' => 30,
    ]);

    $role = Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']);
    $this->admin = User::factory()->create(['status' => 'active']);
    $this->admin->roles()->sync([$role->id]);
    $this->customer = User::factory()->create(['status' => 'active']);
    $this->category = Category::create(['name' => 'Kitchen', 'slug' => 'kitchen-rb', 'is_active' => true]);
});

function importCooker($test, array $body = []): \Illuminate\Testing\TestResponse
{
    return $test->actingAs($test->admin, 'sanctum')->postJson('/api/admin/resellerbrain/import', array_merge([
        'rb_product_ids' => [77],
        'price_mode' => 'markup_percent',
        'price_value' => 30,
        'category_id' => $test->category->id,
        'status' => 'published',
    ], $body));
}

test('only admins can open the ResellerBrain catalog', function () {
    Http::fake();
    $this->actingAs($this->customer, 'sanctum')->getJson('/api/admin/resellerbrain/catalog')->assertStatus(403);
});

test('catalog shows ResellerBrain products with AddaBuy price hints and added marks', function () {
    rbFake(['rb.test/*' => rbOk([
        'current_page' => 1, 'last_page' => 1, 'per_page' => 24, 'total' => 1, 'products' => [rbProduct()],
    ])]);

    $res = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/resellerbrain/catalog?q=cooker')->assertOk();

    expect($res->json('data.0.id'))->toBe(77)
        ->and((float) $res->json('data.0.default_addabuy_price'))->toBe(975.0)
        ->and((float) $res->json('data.0.min_addabuy_price'))->toBe(759.0) // (750 + 1.30) / 0.99 = 758.9, rounded up
        ->and($res->json('data.0.addabuy_product_id'))->toBeNull();

    Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-RB-API-KEY', 'rb_live_pk_test')
        && str_contains($r->url(), 'search=cooker'));
});

test('catalog says clearly when keys are missing', function () {
    config(['services.resellerbrain.api_key' => null]);
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/resellerbrain/catalog')
        ->assertStatus(502)->assertJsonPath('success', false);
});

test('admin adds a product at AddaBuy price with photos and variants', function () {
    Http::fake(['rb.test/api/partner/v1/products/77' => rbOk(rbProduct())]);

    $res = importCooker($this)->assertStatus(201);
    $product = Product::with(['images', 'variants', 'resellerBrainLink'])->findOrFail($res->json('data.imported.0.id'));

    expect($product->base_price)->toBe(975.0)
        ->and($product->status)->toBe('published')
        ->and($product->stock_quantity)->toBe(12)
        ->and($product->is_group_buy_enabled)->toBeFalse()
        ->and($product->images)->toHaveCount(2)
        ->and($product->variants)->toHaveCount(1)
        ->and($product->variants[0]->name)->toBe('Size: 1.8L')
        ->and($product->resellerBrainLink->rb_product_id)->toBe(77)
        ->and($product->resellerBrainLink->wholesale_price)->toBe(750.0)
        ->and($product->resellerBrainLink->variant_map)->toBe([(string) $product->variants[0]->id => 501]);

    // Adding it twice is refused.
    importCooker($this)->assertStatus(422);
    expect(ResellerBrainProductLink::count())->toBe(1);
});

test('wholesale price never leaks into the public product page', function () {
    Http::fake(['rb.test/api/partner/v1/products/77' => rbOk(rbProduct())]);
    $slug = Product::findOrFail(importCooker($this)->json('data.imported.0.id'))->slug;

    $body = $this->getJson("/api/products/{$slug}")->assertOk()->getContent();
    expect($body)->not->toContain('wholesale_price')->not->toContain('reseller_brain_link');
});

test('price below wholesale plus COD is refused', function () {
    Http::fake(['rb.test/api/partner/v1/products/77' => rbOk(rbProduct())]);

    importCooker($this, ['price_mode' => 'fixed', 'price_value' => 755])
        ->assertStatus(422)->assertJsonPath('success', false);
    expect(Product::count())->toBe(0);
});

test('sync follows wholesale in markup mode and hides then re-shows products', function () {
    Http::fake(['rb.test/api/partner/v1/products/77' => rbOk(rbProduct())]);
    $id = importCooker($this)->json('data.imported.0.id');
    $service = app(ResellerBrainCatalogService::class);

    // Wholesale up to 800, stock 3: markup price follows (800 × 1.3 = 1040).
    rbFake(['rb.test/*' => rbOk(['products' => [rbProduct(['admin_price' => 800, 'current_stock' => 3])], 'unavailable_ids' => []])]);
    $service->syncAll();
    $p = Product::findOrFail($id);
    expect($p->base_price)->toBe(1040.0)->and($p->stock_quantity)->toBe(3)->and($p->visibility)->toBe('public');

    // Gone from ResellerBrain: hidden.
    rbFake(['rb.test/*' => rbOk(['products' => [], 'unavailable_ids' => [77]])]);
    $service->syncAll();
    expect(Product::findOrFail($id)->visibility)->toBe('hidden')
        ->and(ResellerBrainProductLink::first()->sync_status)->toBe('unavailable');

    // Back: shown again, because the sync hid it.
    rbFake(['rb.test/*' => rbOk(['products' => [rbProduct()], 'unavailable_ids' => []])]);
    $service->syncAll();
    expect(Product::findOrFail($id)->visibility)->toBe('public');
});

test('fixed price is hidden when wholesale rises above it', function () {
    Http::fake(['rb.test/api/partner/v1/products/77' => rbOk(rbProduct())]);
    $id = importCooker($this, ['price_mode' => 'fixed', 'price_value' => 900])->json('data.imported.0.id');

    rbFake(['rb.test/*' => rbOk(['products' => [rbProduct(['admin_price' => 950])], 'unavailable_ids' => []])]);
    app(ResellerBrainCatalogService::class)->syncAll();

    $p = Product::findOrFail($id);
    expect($p->base_price)->toBe(900.0)->and($p->visibility)->toBe('hidden')
        ->and(ResellerBrainProductLink::first()->sync_status)->toBe('price_too_low');

    // Admin raises the price: shown again.
    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/admin/resellerbrain/products/{$id}/pricing", ['price_mode' => 'fixed', 'price_value' => 1200])
        ->assertOk();
    expect(Product::findOrFail($id)->visibility)->toBe('public');
});

function rbOrderFor($test, Product $product): Order
{
    $order = Order::create([
        'order_number' => 'AB-' . random_int(1000, 9999),
        'user_id' => $test->customer->id,
        'seller_id' => $product->seller_id,
        'channel' => 'web',
        'status' => 'pending',
        'payment_status' => 'unpaid',
        'payment_method' => 'cod',
        'subtotal' => 1950,
        'shipping_fee' => 130,
        'total_amount' => 2080,
        'shipping_name' => 'Karim',
        'shipping_phone' => '01711111111',
        'shipping_district' => 'Jashore',
        'shipping_upazila' => 'Sadar',
        'shipping_address' => 'Road 5',
    ]);
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_variant_id' => $product->variants->first()?->id,
        'purchase_mode' => 'normal',
        'product_title' => $product->title,
        'unit_price' => 975,
        'quantity' => 2,
        'line_total' => 1950,
    ]);

    return $order;
}

test('confirming an order books it in ResellerBrain once', function () {
    Http::fake(['rb.test/api/partner/v1/products/77' => rbOk(rbProduct())]);
    $product = Product::with('variants')->findOrFail(importCooker($this)->json('data.imported.0.id'));
    $order = rbOrderFor($this, $product);

    Http::fake(['rb.test/api/partner/v1/orders/create' => rbOk([
        'order_number' => 'ORD-P1-20261130-ABCDE', 'status' => 'Pending', 'total_cod' => 2080, 'reseller_profit' => 429.2,
    ], 201)]);

    app(OrderStatusService::class)->transition($order, 'processing', 'admin', $this->admin);
    app()->terminate(); // after-response work runs here

    $link = ResellerBrainOrderLink::where('order_id', $order->id)->firstOrFail();
    expect($link->status)->toBe('sent')
        ->and($link->rb_order_number)->toBe('ORD-P1-20261130-ABCDE')
        ->and($link->external_order_id)->toBe($order->order_number);

    Http::assertSent(function (HttpRequest $r) use ($order) {
        $d = $r->data();
        return str_ends_with($r->url(), '/orders/create')
            && $d['external_order_id'] === $order->order_number
            && $d['district'] === 'Jashore'
            && $d['items'][0] === ['product_id' => 77, 'quantity' => 2, 'selling_price' => 975.0, 'attribute_id' => 501];
    });

    // Sending again does nothing.
    $before = Http::recorded()->count();
    app(ResellerBrainCatalogService::class)->forwardOrder($order->fresh());
    expect(Http::recorded()->count())->toBe($before)
        ->and(Http::recorded(fn ($r) => str_ends_with($r->url(), "/orders/create"))->count())->toBe(1);
});

test('a refused order is marked failed and can be retried; 409 counts as sent', function () {
    Http::fake(['rb.test/api/partner/v1/products/77' => rbOk(rbProduct())]);
    $product = Product::with('variants')->findOrFail(importCooker($this)->json('data.imported.0.id'));
    $order = rbOrderFor($this, $product);

    rbFake(['rb.test/*' => Http::response(['status' => 'failed', 'message' => 'Insufficient stock'], 422)]);
    $this->actingAs($this->admin, 'sanctum')->postJson("/api/admin/resellerbrain/orders/{$order->id}/send")
        ->assertStatus(422);
    expect(ResellerBrainOrderLink::first()->status)->toBe('failed')
        ->and(ResellerBrainOrderLink::first()->last_error)->toBe('Insufficient stock');

    rbFake(['rb.test/*' => Http::response([
        'status' => 'failed', 'message' => 'already received', 'errors' => ['order_number' => 'ORD-P1-X', 'status' => 'Pending'],
    ], 409)]);
    app(ResellerBrainCatalogService::class)->retryFailedForwards();
    expect(ResellerBrainOrderLink::first()->status)->toBe('sent')
        ->and(ResellerBrainOrderLink::first()->rb_order_number)->toBe('ORD-P1-X');
});

test('orders without ResellerBrain products are not sent', function () {
    Http::fake();
    $order = Order::create([
        'order_number' => 'AB-LOCAL', 'user_id' => $this->customer->id,
        'seller_id' => app(\App\Services\AdminProductService::class)->getOrCreatePlatformSeller($this->admin->id)->id,
        'status' => 'pending', 'subtotal' => 100, 'total_amount' => 100,
        'shipping_name' => 'A', 'shipping_phone' => '1', 'shipping_upazila' => 'B', 'shipping_address' => 'C',
    ]);

    expect(app(ResellerBrainCatalogService::class)->forwardOrder($order))->toBeNull();
    Http::assertNothingSent();
});

test('webhook needs a valid signature and updates order status', function () {
    $order = Order::create([
        'order_number' => 'AB-WH', 'user_id' => $this->customer->id,
        'seller_id' => app(\App\Services\AdminProductService::class)->getOrCreatePlatformSeller($this->admin->id)->id,
        'status' => 'processing', 'subtotal' => 100, 'total_amount' => 100,
        'shipping_name' => 'A', 'shipping_phone' => '1', 'shipping_upazila' => 'B', 'shipping_address' => 'C',
    ]);
    ResellerBrainOrderLink::create(['order_id' => $order->id, 'external_order_id' => 'AB-WH', 'status' => 'sent', 'rb_order_number' => 'ORD-P1-Y']);

    $body = json_encode(['event' => 'order.status_changed', 'data' => [
        'order_number' => 'ORD-P1-Y', 'external_order_id' => 'AB-WH', 'status_id' => 9, 'status_name' => 'Delivered', 'status_type' => 'delivered',
    ]]);

    $this->call('POST', '/api/webhooks/resellerbrain', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_RB_SIGNATURE' => 'bad',
    ], $body)->assertStatus(401);

    $this->call('POST', '/api/webhooks/resellerbrain', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_RB_SIGNATURE' => hash_hmac('sha256', $body, 'rb_whsec_test'),
    ], $body)->assertOk();

    expect(ResellerBrainOrderLink::first()->rb_status_type)->toBe('delivered')
        ->and(ResellerBrainOrderLink::first()->rb_status_name)->toBe('Delivered');
});

test('admin product list can filter ResellerBrain products', function () {
    Http::fake(['rb.test/api/partner/v1/products/77' => rbOk(rbProduct())]);
    importCooker($this);

    $res = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/products/get-products?source=resellerbrain')->assertOk();
    expect($res->json('data'))->toHaveCount(1)
        ->and((float) $res->json('data.0.reseller_brain_link.wholesale_price'))->toBe(750.0);

    $local = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/products/get-products?source=local')->assertOk();
    expect($local->json('data'))->toHaveCount(0);
});

/** Replace all HTTP fakes (a second Http::fake() only adds stubs, and the first match wins). */
function rbFake(array $stubs): void
{
    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake($stubs);
}

function rbCategories(): array
{
    return [
        ['id' => 3, 'parent_id' => 0, 'level' => 0, 'order_level' => 1, 'name' => 'Home & Kitchen', 'slug' => 'home-kitchen', 'icon' => 'https://cdn.rb.test/home.png', 'banner' => null],
        ['id' => 31, 'parent_id' => 3, 'level' => 1, 'order_level' => 2, 'name' => 'Cookware', 'slug' => 'cookware', 'icon' => null, 'banner' => null],
        ['id' => 311, 'parent_id' => 31, 'level' => 2, 'order_level' => 3, 'name' => 'Rice Cookers', 'slug' => 'rice-cookers', 'icon' => null, 'banner' => null],
        ['id' => 4, 'parent_id' => 0, 'level' => 0, 'order_level' => 4, 'name' => 'Fashion', 'slug' => 'fashion', 'icon' => null, 'banner' => null],
    ];
}

test('ResellerBrain category tree is copied into AddaBuy without duplicates', function () {
    // An AddaBuy category with the same name already exists: it is reused, not duplicated.
    $existing = Category::create(['name' => 'Fashion', 'slug' => 'fashion-addabuy', 'is_active' => false]);
    rbFake(['rb.test/api/partner/v1/categories' => rbOk(rbCategories())]);

    $service = app(ResellerBrainCatalogService::class);
    $first = $service->syncCategories();
    expect($first['created'])->toBe(3)->and($first['linked'])->toBe(1);

    $home = Category::where('rb_category_id', 3)->firstOrFail();
    $cookware = Category::where('rb_category_id', 31)->firstOrFail();
    $rice = Category::where('rb_category_id', 311)->firstOrFail();
    expect($home->parent_id)->toBeNull()
        ->and($cookware->parent_id)->toBe($home->id)
        ->and($rice->parent_id)->toBe($cookware->id)
        ->and($home->image_url)->toBe('https://cdn.rb.test/home.png')
        ->and(Category::where('rb_category_id', 4)->value('id'))->toBe($existing->id)
        ->and($existing->fresh()->is_active)->toBeFalse(); // admin's on/off is kept

    // Renamed on ResellerBrain: renamed here; running again creates nothing new.
    $rows = rbCategories();
    $rows[1]['name'] = 'Cookware & Pots';
    rbFake(['rb.test/api/partner/v1/categories' => rbOk($rows)]);
    $second = $service->syncCategories();
    expect($second['created'])->toBe(0)
        ->and($cookware->fresh()->name)->toBe('Cookware & Pots')
        ->and(Category::whereNotNull('rb_category_id')->count())->toBe(4);
});

test('adding a product without a category puts it in its ResellerBrain category', function () {
    rbFake([
        'rb.test/api/partner/v1/products/77' => rbOk(rbProduct(['category' => ['id' => 311, 'name' => 'Rice Cookers']])),
        'rb.test/api/partner/v1/categories' => rbOk(rbCategories()),
    ]);

    // No category_id and "publish now": the ResellerBrain category is used (synced on the fly).
    $id = importCooker($this, ['category_id' => null])->assertStatus(201)->json('data.imported.0.id');

    $product = Product::with('resellerBrainLink')->findOrFail($id);
    expect($product->category_id)->toBe(Category::where('rb_category_id', 311)->value('id'))
        ->and($product->resellerBrainLink->rb_category_id)->toBe(311);
});

test('category sync puts already-added products into their ResellerBrain category', function () {
    // Product added earlier with no category.
    rbFake([
        'rb.test/api/partner/v1/products/77' => rbOk(rbProduct(['category' => null])),
    ]);
    // Publishing with no category at all is refused with a clear message, not a database error.
    $refused = importCooker($this, ['category_id' => null, 'status' => 'published'])->assertStatus(422);
    expect($refused->json('message'))->toContain('category')->not->toContain('SQLSTATE');

    // AddaBuy needs a category on every product: with none known, the draft waits in "Others".
    $id = importCooker($this, ['category_id' => null, 'status' => 'draft'])->assertStatus(201)->json('data.imported.0.id');
    expect(Product::findOrFail($id)->category->slug)->toBe('others');

    // ResellerBrain now reports its category.
    rbFake([
        'rb.test/api/partner/v1/categories' => rbOk(rbCategories()),
        'rb.test/api/partner/v1/products*' => rbOk(['products' => [rbProduct(['category' => ['id' => 31, 'name' => 'Cookware']])], 'unavailable_ids' => []]),
    ]);
    $res = $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/resellerbrain/categories/sync')->assertOk();

    expect(Product::findOrFail($id)->category_id)->toBe(Category::where('rb_category_id', 31)->value('id'))
        ->and($res->json('data.created'))->toBe(4);

    // The admin's own category choice is kept unless they ask to overwrite.
    $mine = Category::create(['name' => 'Deals', 'slug' => 'deals', 'is_active' => true]);
    Product::findOrFail($id)->update(['category_id' => $mine->id]);
    $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/resellerbrain/categories/sync')->assertOk();
    expect(Product::findOrFail($id)->category_id)->toBe($mine->id);
    $this->actingAs($this->admin, 'sanctum')->postJson('/api/admin/resellerbrain/categories/sync', ['overwrite' => true])->assertOk();
    expect(Product::findOrFail($id)->category_id)->toBe(Category::where('rb_category_id', 31)->value('id'));
});

test('catalog shows which AddaBuy category a product will go into', function () {
    rbFake(['rb.test/api/partner/v1/categories' => rbOk(rbCategories())]);
    app(ResellerBrainCatalogService::class)->syncCategories();

    rbFake(['rb.test/*' => rbOk(['current_page' => 1, 'last_page' => 1, 'per_page' => 24, 'total' => 1,
        'products' => [rbProduct(['category' => ['id' => 311, 'name' => 'Rice Cookers']])]])]);
    $res = $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/resellerbrain/catalog')->assertOk();
    expect($res->json('data.0.addabuy_category.name'))->toBe('Rice Cookers');
});
