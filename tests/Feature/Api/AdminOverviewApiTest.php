<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\Role;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminOverviewApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_overview_reports_real_counts_not_placeholders(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']));
        Sanctum::actingAs($admin);

        // Empty platform: everything must be a real zero.
        $this->getJson('/api/admin/overview/get-overview')->assertOk()
            ->assertJsonPath('data.counts.total_users', 0) // the admin has no "user" role
            ->assertJsonPath('data.counts.active_drops', 0)
            ->assertJsonPath('data.counts.estimated_gmv', 0)
            ->assertJsonPath('data.counts.pending_rewards', 0)
            ->assertJsonPath('data.counts.pending_payout_requests', 0);

        $seller = Seller::create(['user_id' => $admin->id, 'store_name' => 'S', 'slug' => 's', 'contact_phone' => '01700000001', 'status' => 'active']);
        $base = ['user_id' => $admin->id, 'seller_id' => $seller->id, 'channel' => 'web', 'payment_method' => 'cod',
            'shipping_name' => 'T', 'shipping_phone' => '01711223344', 'shipping_upazila' => 'Sadar', 'shipping_address' => 'Road 1'];
        Order::forceCreate($base + ['order_number' => 'A1', 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 500, 'total_amount' => 500]);
        Order::forceCreate($base + ['order_number' => 'A2', 'status' => 'cancelled', 'payment_status' => 'unpaid', 'subtotal' => 900, 'total_amount' => 900]);
        Order::forceCreate($base + ['order_number' => 'A3', 'status' => 'delivered', 'payment_status' => 'refunded', 'subtotal' => 300, 'total_amount' => 300]);

        $this->getJson('/api/admin/overview/get-overview')->assertOk()
            ->assertJsonPath('data.counts.estimated_gmv', 500);
    }
}
