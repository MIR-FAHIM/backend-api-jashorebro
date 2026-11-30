<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\Role;
use App\Models\Seller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminAnalyticsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Seller $seller;

    private int $orderSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 30 Nov 2026, 10:00 in Dhaka (04:00 UTC). Week (Sat→Fri) began Sat 28 Nov.
        Carbon::setTestNow($this->dhaka('2026-11-30 10:00'));

        $this->admin = User::factory()->create(['created_at' => $this->dhaka('2026-11-30 09:00')]);
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Administrator']));
        $this->seller = Seller::create([
            'user_id' => $this->admin->id,
            'store_name' => 'AddaBuy Official',
            'slug' => 'addabuy-official',
            'contact_phone' => '01700000001',
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function dhaka(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Asia/Dhaka')->utc();
    }

    /** A registered customer: has the "user" role, like accounts from /api/auth/register. */
    private function userAt(string $local): User
    {
        $user = User::factory()->create(['created_at' => $this->dhaka($local)]);
        $user->assignUserRole();

        return $user;
    }

    private function orderAt(string $local, float $total, string $status = 'pending', string $channel = 'web'): Order
    {
        $order = Order::forceCreate([
            'order_number' => 'AB-TEST-'.(++$this->orderSeq),
            'user_id' => $this->admin->id,
            'seller_id' => $this->seller->id,
            'channel' => $channel,
            'status' => $status,
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'subtotal' => $total,
            'total_amount' => $total,
            'shipping_name' => 'Test',
            'shipping_phone' => '01711223344',
            'shipping_upazila' => 'Sadar',
            'shipping_address' => 'Road 1',
        ]);
        $order->forceFill(['created_at' => $this->dhaka($local)])->saveQuietly();

        return $order;
    }

    public function test_registration_stats_use_dhaka_periods_and_saturday_week(): void
    {
        $this->userAt('2026-11-30 01:00');   // today in Dhaka, but 29 Nov in UTC
        $this->userAt('2026-11-29 12:00');   // last 3 days, this week
        $this->userAt('2026-11-28 00:30');   // last 3 days, this week (Saturday)
        $this->userAt('2026-11-27 23:30');   // this month only (Friday, last week)
        $this->userAt('2026-10-15 12:00')->delete(); // previous month, soft-deleted
        $this->userAt('2026-05-10 12:00');
        // Not counted: an account without the "user" role (like the admin from setUp).
        User::factory()->create(['created_at' => $this->dhaka('2026-11-30 02:00')]);

        Sanctum::actingAs($this->admin);
        $response = $this->getJson('/api/admin/analytics/get-registration-stats')->assertOk();

        $response->assertJsonPath('data.timezone', 'Asia/Dhaka')
            ->assertJsonPath('data.counts.total', 6)          // user-role accounts, incl. soft-deleted
            ->assertJsonPath('data.counts.active_accounts', 5)
            ->assertJsonPath('data.counts.today', 1)          // only the 01:00 signup; admin & role-less excluded
            ->assertJsonPath('data.counts.last_3_days', 3)
            ->assertJsonPath('data.counts.this_week', 3)
            ->assertJsonPath('data.counts.this_month', 4)
            ->assertJsonPath('data.ranges.this_week.from', '2026-11-28')
            ->assertJsonPath('data.ranges.last_3_days.from', '2026-11-28');
    }

    public function test_registration_growth_is_zero_filled_with_cumulative_totals(): void
    {
        $this->userAt('2025-06-01 12:00'); // before the 6-month window
        $this->userAt('2026-07-01 00:10'); // Dhaka July, UTC still June
        $this->userAt('2026-09-15 12:00');
        $this->userAt('2026-09-20 12:00');
        $this->userAt('2026-11-02 12:00');

        Sanctum::actingAs($this->admin);
        $data = $this->getJson('/api/admin/analytics/get-registration-growth?months=6')->assertOk()->json('data');

        $this->assertSame('2026-06', $data['from']);
        $this->assertSame(['2026-06', '2026-07', '2026-08', '2026-09', '2026-10', '2026-11'], array_column($data['timeline'], 'month'));
        $this->assertSame([0, 1, 0, 2, 0, 1], array_column($data['timeline'], 'registrations')); // admin (no user role) not counted
        $this->assertSame([1, 2, 2, 4, 4, 5], array_column($data['timeline'], 'cumulative_total'));
        $this->assertNull($data['timeline'][0]['growth_percent']);
        $this->assertNull($data['timeline'][1]['growth_percent']); // 0 → 1 has no percentage
        $this->assertEquals(-100.0, $data['timeline'][2]['growth_percent']);
        $this->assertTrue($data['timeline'][5]['is_current_month']);
        $this->assertSame(4, $data['summary']['registrations_in_range']);
        $this->assertSame(1, $data['summary']['total_before_range']);
        $this->assertSame(5, $data['summary']['total_at_end']);
    }

    public function test_order_daily_stats_bucket_by_dhaka_day_and_exclude_cancelled_revenue(): void
    {
        $this->orderAt('2026-11-30 01:00', 500);                 // Dhaka 30th, UTC 29th
        $this->orderAt('2026-11-30 08:00', 300, 'delivered');
        $this->orderAt('2026-11-29 15:00', 1000, 'cancelled');
        $this->orderAt('2026-11-28 12:00', 200, 'pending', 'pos');
        $this->orderAt('2026-11-20 12:00', 999);                 // before both windows
        $this->orderAt('2026-11-25 12:00', 400);                 // previous period

        Sanctum::actingAs($this->admin);
        $data = $this->getJson('/api/admin/analytics/get-order-daily-stats?from=2026-11-27&to=2026-11-30')->assertOk()->json('data');

        $this->assertSame(['2026-11-27', '2026-11-28', '2026-11-29', '2026-11-30'], array_column($data['daily'], 'date'));
        $this->assertSame([0, 1, 1, 2], array_column($data['daily'], 'orders'));
        $this->assertSame([0, 0, 1, 0], array_column($data['daily'], 'cancelled_orders'));
        $this->assertEquals([0, 200, 0, 800], array_column($data['daily'], 'revenue'));
        $this->assertEquals(400, $data['daily'][3]['average_order_value']);

        $this->assertSame(4, $data['summary']['total_orders']);
        $this->assertSame(3, $data['summary']['valid_orders']);
        $this->assertEquals(1000, $data['summary']['revenue']);
        $this->assertEquals(25.0, $data['summary']['cancellation_rate_percent']);
        $this->assertSame('2026-11-30', $data['summary']['busiest_day']['date']);
        $this->assertSame('2026-11-23', $data['summary']['previous_period']['from']);
        $this->assertSame('2026-11-26', $data['summary']['previous_period']['to']);
        $this->assertSame(1, $data['summary']['previous_period']['total_orders']); // only the 25th; the 20th is before it
        $this->assertEquals(300.0, $data['summary']['previous_period']['orders_growth_percent']);
        $this->assertSame(['web' => 3, 'pos' => 1], $data['breakdown']['by_channel']);

        $pos = $this->getJson('/api/admin/analytics/get-order-daily-stats?from=2026-11-27&to=2026-11-30&channel=pos')->json('data.summary');
        $this->assertSame(1, $pos['total_orders']);
    }

    public function test_order_daily_stats_defaults_to_last_30_days(): void
    {
        Sanctum::actingAs($this->admin);
        $data = $this->getJson('/api/admin/analytics/get-order-daily-stats')->assertOk()->json('data');

        $this->assertSame('2026-11-01', $data['from']);
        $this->assertSame('2026-11-30', $data['to']);
        $this->assertCount(30, $data['daily']);
        $this->assertSame(0, $data['summary']['total_orders']);
    }

    public function test_invalid_ranges_are_rejected(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/analytics/get-order-daily-stats?from=2026-11-30&to=2026-11-01')->assertUnprocessable();
        $this->getJson('/api/admin/analytics/get-order-daily-stats?from=2024-01-01&to=2026-11-30')->assertUnprocessable();
        $this->getJson('/api/admin/analytics/get-order-daily-stats?from=30-11-2026')->assertUnprocessable();
        $this->getJson('/api/admin/analytics/get-registration-growth?months=0')->assertUnprocessable();
    }

    public function test_non_admins_cannot_read_analytics(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/admin/analytics/get-registration-stats')->assertForbidden();
        $this->getJson('/api/admin/analytics/get-registration-growth')->assertForbidden();
        $this->getJson('/api/admin/analytics/get-order-daily-stats')->assertForbidden();
    }
}
