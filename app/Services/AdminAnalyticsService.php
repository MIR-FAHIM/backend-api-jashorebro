<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Read-only analytics for the admin dashboard.
 *
 * Timestamps are stored in UTC; all day/week/month boundaries are calculated
 * in the business timezone (Asia/Dhaka) so "today" matches the admin's day.
 */
class AdminAnalyticsService
{
    public const TIMEZONE = 'Asia/Dhaka';

    /** Bangladesh business week runs Saturday → Friday. */
    public const WEEK_STARTS_AT = CarbonInterface::SATURDAY;

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }

    /**
     * Registration counts for fixed dashboard periods.
     * Only accounts with the "user" role count; soft-deleted ones still count (they did sign up).
     */
    public function registrationSummary(): array
    {
        $now = $this->now();
        $periods = [
            'today' => [$now->startOfDay(), $now],
            'last_3_days' => [$now->subDays(2)->startOfDay(), $now],
            'this_week' => [$now->startOfWeek(self::WEEK_STARTS_AT), $now],
            'this_month' => [$now->startOfMonth(), $now],
        ];

        $counts = [];
        $ranges = [];
        foreach ($periods as $key => [$from, $to]) {
            $counts[$key] = $this->registrations()->whereBetween('created_at', $this->utcRange($from, $to))->count();
            $ranges[$key] = ['from' => $from->toDateString(), 'to' => $to->toDateString()];
        }

        $previousMonthStart = $now->subMonthNoOverflow()->startOfMonth();
        $previousMonthSamePoint = $previousMonthStart->addSeconds((int) $now->startOfMonth()->diffInSeconds($now, true));
        $previousMonthToDate = $this->registrations()
            ->whereBetween('created_at', $this->utcRange($previousMonthStart, min($previousMonthSamePoint, $previousMonthStart->endOfMonth())))
            ->count();

        return [
            'timezone' => self::TIMEZONE,
            'generated_at' => $now->toIso8601String(),
            'counts' => [
                'total' => $this->registrations()->count(),
                'active_accounts' => User::query()->withUserRole()->count(),
                ...$counts,
            ],
            'comparison' => [
                'previous_month_to_date' => $previousMonthToDate,
                'this_month_growth_percent' => $this->growthPercent($counts['this_month'], $previousMonthToDate),
            ],
            'ranges' => $ranges,
        ];
    }

    /**
     * Month-by-month registrations, zero-filled, oldest first.
     */
    public function registrationGrowth(int $months): array
    {
        $now = $this->now();
        $start = $now->startOfMonth()->subMonthsNoOverflow($months - 1);

        $rows = $this->registrations()
            ->selectRaw($this->bucketExpression('created_at', 'month').' as bucket, COUNT(*) as aggregate')
            ->whereBetween('created_at', $this->utcRange($start, $now))
            ->groupBy('bucket')
            ->pluck('aggregate', 'bucket');

        $cumulative = $this->registrations()->where('created_at', '<', $start->utc())->count();
        $startingTotal = $cumulative;
        $previous = null;
        $timeline = [];

        for ($month = $start; $month->lessThanOrEqualTo($now); $month = $month->addMonthNoOverflow()) {
            $key = $month->format('Y-m');
            $count = (int) ($rows[$key] ?? 0);
            $cumulative += $count;
            $timeline[] = [
                'month' => $key,
                'label' => $month->format('M Y'),
                'registrations' => $count,
                'cumulative_total' => $cumulative,
                'growth_percent' => $previous === null ? null : $this->growthPercent($count, $previous),
                'is_current_month' => $month->isSameMonth($now),
            ];
            $previous = $count;
        }

        $best = collect($timeline)->sortByDesc('registrations')->first();

        return [
            'timezone' => self::TIMEZONE,
            'months' => $months,
            'from' => $start->format('Y-m'),
            'to' => $now->format('Y-m'),
            'summary' => [
                'registrations_in_range' => $cumulative - $startingTotal,
                'total_before_range' => $startingTotal,
                'total_at_end' => $cumulative,
                'average_per_month' => round(($cumulative - $startingTotal) / max(count($timeline), 1), 2),
                'best_month' => $best && $best['registrations'] > 0 ? ['month' => $best['month'], 'registrations' => $best['registrations']] : null,
            ],
            'timeline' => $timeline,
        ];
    }

    /**
     * Day-by-day order counts and amounts between two dates (inclusive), zero-filled.
     * Revenue excludes cancelled orders.
     */
    public function orderDailyStats(CarbonImmutable $from, CarbonImmutable $to, ?string $channel = null): array
    {
        $from = $from->startOfDay();
        $to = $to->endOfDay();
        $now = $this->now();
        $effectiveTo = $to->greaterThan($now) ? $now : $to;

        $base = fn () => Order::query()
            ->when($channel, fn (Builder $q) => $q->where('channel', $channel))
            ->whereBetween('created_at', $this->utcRange($from, $effectiveTo));

        $rows = $base()
            ->selectRaw($this->bucketExpression('created_at', 'day').' as bucket')
            ->selectRaw('COUNT(*) as orders')
            ->selectRaw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled")
            ->selectRaw("SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered")
            ->selectRaw("SUM(CASE WHEN status <> 'cancelled' THEN total_amount ELSE 0 END) as revenue")
            ->selectRaw("SUM(CASE WHEN status <> 'cancelled' THEN 1 ELSE 0 END) as valid_orders")
            ->groupBy('bucket')
            ->get()
            ->keyBy('bucket');

        $days = [];
        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $key = $day->toDateString();
            $row = $rows->get($key);
            $valid = (int) ($row->valid_orders ?? 0);
            $revenue = round((float) ($row->revenue ?? 0), 2);
            $days[] = [
                'date' => $key,
                'weekday' => $day->format('D'),
                'orders' => (int) ($row->orders ?? 0),
                'valid_orders' => $valid,
                'cancelled_orders' => (int) ($row->cancelled ?? 0),
                'delivered_orders' => (int) ($row->delivered ?? 0),
                'revenue' => $revenue,
                'average_order_value' => $valid > 0 ? round($revenue / $valid, 2) : 0.0,
            ];
        }

        $totalOrders = array_sum(array_column($days, 'orders'));
        $validOrders = array_sum(array_column($days, 'valid_orders'));
        $revenue = round(array_sum(array_column($days, 'revenue')), 2);
        $dayCount = count($days);

        // Same-length window immediately before, for trend arrows.
        $previousTo = $from->subSecond();
        $previousFrom = $from->subDays($dayCount);
        $previous = Order::query()
            ->when($channel, fn (Builder $q) => $q->where('channel', $channel))
            ->whereBetween('created_at', $this->utcRange($previousFrom, $previousTo))
            ->selectRaw('COUNT(*) as orders')
            ->selectRaw("SUM(CASE WHEN status <> 'cancelled' THEN total_amount ELSE 0 END) as revenue")
            ->first();
        $previousOrders = (int) ($previous->orders ?? 0);
        $previousRevenue = round((float) ($previous->revenue ?? 0), 2);

        $busiest = collect($days)->sortByDesc('orders')->first();

        return [
            'timezone' => self::TIMEZONE,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'channel' => $channel ?? 'all',
            'summary' => [
                'days' => $dayCount,
                'total_orders' => $totalOrders,
                'valid_orders' => $validOrders,
                'cancelled_orders' => array_sum(array_column($days, 'cancelled_orders')),
                'delivered_orders' => array_sum(array_column($days, 'delivered_orders')),
                'cancellation_rate_percent' => $totalOrders > 0 ? round(array_sum(array_column($days, 'cancelled_orders')) / $totalOrders * 100, 2) : 0.0,
                'revenue' => $revenue,
                'average_order_value' => $validOrders > 0 ? round($revenue / $validOrders, 2) : 0.0,
                'average_orders_per_day' => round($totalOrders / max($dayCount, 1), 2),
                'busiest_day' => $busiest && $busiest['orders'] > 0 ? ['date' => $busiest['date'], 'orders' => $busiest['orders']] : null,
                'previous_period' => [
                    'from' => $previousFrom->toDateString(),
                    'to' => $previousTo->toDateString(),
                    'total_orders' => $previousOrders,
                    'revenue' => $previousRevenue,
                    'orders_growth_percent' => $this->growthPercent($totalOrders, $previousOrders),
                    'revenue_growth_percent' => $this->growthPercent($revenue, $previousRevenue),
                ],
            ],
            'breakdown' => [
                'by_status' => $this->countBy($base(), 'status'),
                'by_payment_method' => $this->countBy($base(), 'payment_method'),
                'by_payment_status' => $this->countBy($base(), 'payment_status'),
                'by_channel' => $this->countBy($base(), 'channel'),
            ],
            'daily' => $days,
        ];
    }

    /**
     * Customer registrations: accounts holding the "user" role (admins/staff
     * without it are excluded). Soft-deleted accounts still count — they signed up.
     */
    private function registrations(): Builder
    {
        return User::withTrashed()->withUserRole();
    }

    private function countBy(Builder $query, string $column): array
    {
        return $query->select($column, DB::raw('COUNT(*) as aggregate'))
            ->groupBy($column)
            ->orderByDesc('aggregate')
            ->pluck('aggregate', $column)
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function utcRange(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [$from->utc(), $to->utc()];
    }

    private function growthPercent(float|int $current, float|int $previous): ?float
    {
        if ($previous == 0) {
            return $current == 0 ? 0.0 : null;
        }

        return round(($current - $previous) / $previous * 100, 2);
    }

    /**
     * SQL that converts a UTC timestamp column into a local 'Y-m-d' or 'Y-m' key.
     * Asia/Dhaka has no daylight saving, so a fixed offset is exact.
     */
    private function bucketExpression(string $column, string $unit): string
    {
        $offset = $this->now()->getOffset();
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'mysql', 'mariadb' => sprintf(
                "DATE_FORMAT(DATE_ADD(%s, INTERVAL %d SECOND), '%s')",
                $column, $offset, $unit === 'month' ? '%Y-%m' : '%Y-%m-%d'
            ),
            'sqlite' => sprintf(
                "strftime('%s', %s, '%+d seconds')",
                $unit === 'month' ? '%Y-%m' : '%Y-%m-%d', $column, $offset
            ),
            'pgsql' => sprintf(
                "to_char(%s + interval '%d seconds', '%s')",
                $column, $offset, $unit === 'month' ? 'YYYY-MM' : 'YYYY-MM-DD'
            ),
            default => throw new InvalidArgumentException("Analytics bucketing is not supported on [{$driver}]."),
        };
    }
}
