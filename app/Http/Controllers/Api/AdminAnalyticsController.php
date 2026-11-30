<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdminAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class AdminAnalyticsController extends Controller
{
    private const MAX_ORDER_RANGE_DAYS = 366;

    public function __construct(private readonly AdminAnalyticsService $analytics) {}

    /**
     * GET /api/admin/analytics/get-registration-stats
     * Total registrations plus today, last 3 days, this week and this month.
     */
    public function registrationStats(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->analytics->registrationSummary()]);
    }

    /**
     * GET /api/admin/analytics/get-registration-growth?months=12
     * Month-by-month registration timeline (1–60 months, default 12).
     */
    public function registrationGrowth(Request $request): JsonResponse
    {
        $validated = $request->validate(['months' => ['sometimes', 'integer', 'min:1', 'max:60']]);

        return response()->json([
            'success' => true,
            'data' => $this->analytics->registrationGrowth((int) ($validated['months'] ?? 12)),
        ]);
    }

    /**
     * GET /api/admin/analytics/get-order-daily-stats?from=2026-11-01&to=2026-11-30&channel=web
     * Day-by-day order counts and revenue. Defaults to the last 30 days including today.
     */
    public function orderDailyStats(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'days' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_ORDER_RANGE_DAYS],
            'channel' => ['sometimes', 'string', 'in:web,pos'],
        ]);

        $timezone = AdminAnalyticsService::TIMEZONE;
        $to = isset($validated['to'])
            ? CarbonImmutable::createFromFormat('Y-m-d', $validated['to'], $timezone)
            : $this->analytics->now();
        $from = isset($validated['from'])
            ? CarbonImmutable::createFromFormat('Y-m-d', $validated['from'], $timezone)
            : $to->subDays((int) ($validated['days'] ?? 30) - 1);

        $from = $from->startOfDay();
        $to = $to->startOfDay();

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => 'The from date must be on or before the to date.']);
        }
        if ($from->diffInDays($to, true) + 1 > self::MAX_ORDER_RANGE_DAYS) {
            throw ValidationException::withMessages(['from' => 'The date range cannot be longer than '.self::MAX_ORDER_RANGE_DAYS.' days.']);
        }

        return response()->json([
            'success' => true,
            'data' => $this->analytics->orderDailyStats($from, $to, $validated['channel'] ?? null),
        ]);
    }
}
