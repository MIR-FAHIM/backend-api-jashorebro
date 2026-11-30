# Admin analytics API

Read-only endpoints for the admin dashboard. All require `Authorization: Bearer <token>` for a user with the `admin` or `super_admin` role (otherwise `403`).

- **Timezone:** every day, week and month boundary is calculated in **Asia/Dhaka**. Timestamps are stored in UTC, so a signup at 01:00 Dhaka time counts as that Dhaka day.
- **Week:** Saturday → Friday (Bangladesh business week).
- **Who counts as a registration:** accounts with the `user` role in `user_roles`. `/api/auth/register` gives every new account that role (looked up by name, so the role's id doesn't matter). Admin or staff accounts without the `user` role aren't counted. Migration `2026_12_01_000001_assign_user_role_to_existing_accounts` gives the role to older accounts that had no role at all.
- Code: `app/Services/AdminAnalyticsService.php`, `app/Http/Controllers/Api/AdminAnalyticsController.php`. Tests: `tests/Feature/Api/AdminAnalyticsApiTest.php`.

---

## 1. Registration summary

`GET /api/admin/analytics/get-registration-stats`

| Field | Meaning |
|---|---|
| `counts.total` | All customer accounts ever registered (role `user`), including deleted ones |
| `counts.active_accounts` | Customer accounts that are not deleted (matches the overview's `total_users`) |
| `counts.today` | From 00:00 today (Dhaka) until now |
| `counts.last_3_days` | Today plus the 2 days before it |
| `counts.this_week` | From Saturday 00:00 until now |
| `counts.this_month` | From the 1st of this month until now |
| `comparison.previous_month_to_date` | Signups in the same stretch of last month (e.g. 1–30 Oct when today is 30 Nov) |
| `comparison.this_month_growth_percent` | This month versus that figure. `null` when last month had 0 |
| `ranges.*` | The `from` / `to` dates used for each count |

```json
{
  "success": true,
  "data": {
    "timezone": "Asia/Dhaka",
    "generated_at": "2026-11-30T10:00:00+06:00",
    "counts": { "total": 1240, "active_accounts": 1236, "today": 18, "last_3_days": 47, "this_week": 47, "this_month": 312 },
    "comparison": { "previous_month_to_date": 260, "this_month_growth_percent": 20.0 },
    "ranges": {
      "today": { "from": "2026-11-30", "to": "2026-11-30" },
      "last_3_days": { "from": "2026-11-28", "to": "2026-11-30" },
      "this_week": { "from": "2026-11-28", "to": "2026-11-30" },
      "this_month": { "from": "2026-11-01", "to": "2026-11-30" }
    }
  }
}
```

## 2. Registration growth by month

`GET /api/admin/analytics/get-registration-growth?months=12`

| Query | Default | Rules |
|---|---|---|
| `months` | `12` | Whole number from 1 to 60. The window ends with the current month |

The timeline runs oldest to newest, and months with no signups appear with `0`. Each month has:
- `registrations`: signups that month
- `cumulative_total`: running total of all accounts at the end of that month, including accounts from before the window
- `growth_percent`: change versus the previous month. It is `null` for the first month and when the previous month was 0
- `is_current_month`: `true` for this month, which is still in progress

```json
{
  "success": true,
  "data": {
    "timezone": "Asia/Dhaka",
    "months": 3, "from": "2026-09", "to": "2026-11",
    "summary": {
      "registrations_in_range": 690, "total_before_range": 550, "total_at_end": 1240,
      "average_per_month": 230.0,
      "best_month": { "month": "2026-11", "registrations": 312 }
    },
    "timeline": [
      { "month": "2026-09", "label": "Sep 2026", "registrations": 118, "cumulative_total": 668, "growth_percent": null, "is_current_month": false },
      { "month": "2026-10", "label": "Oct 2026", "registrations": 260, "cumulative_total": 928, "growth_percent": 120.34, "is_current_month": false },
      { "month": "2026-11", "label": "Nov 2026", "registrations": 312, "cumulative_total": 1240, "growth_percent": 20.0, "is_current_month": true }
    ]
  }
}
```

## 3. Orders by day

`GET /api/admin/analytics/get-order-daily-stats`

| Query | Default | Rules |
|---|---|---|
| `from` | `to` minus (`days` − 1) | `YYYY-MM-DD` (Dhaka date) |
| `to` | today | `YYYY-MM-DD`; must be on or after `from` |
| `days` | `30` | 1–366; only used when `from` is not sent |
| `channel` | all | `web` or `pos` |

The range can be at most 366 days. Every day in the range appears, including days with 0 orders.

- **Per day:** `orders`, `valid_orders` (not cancelled), `cancelled_orders`, `delivered_orders`, `revenue`, `average_order_value`. Revenue is the sum of `total_amount` and **leaves out cancelled orders**.
- **`summary`:** totals for the range, `cancellation_rate_percent`, `average_orders_per_day`, `busiest_day`, and `previous_period`. The previous period is the same number of days immediately before `from`, with growth percentages.
- **`breakdown`:** order counts `by_status`, `by_payment_method`, `by_payment_status` and `by_channel`.

```json
{
  "success": true,
  "data": {
    "timezone": "Asia/Dhaka",
    "from": "2026-11-28", "to": "2026-11-30", "channel": "all",
    "summary": {
      "days": 3, "total_orders": 4, "valid_orders": 3, "cancelled_orders": 1, "delivered_orders": 1,
      "cancellation_rate_percent": 25.0, "revenue": 1000.0, "average_order_value": 333.33,
      "average_orders_per_day": 1.33,
      "busiest_day": { "date": "2026-11-30", "orders": 2 },
      "previous_period": { "from": "2026-11-25", "to": "2026-11-27", "total_orders": 2, "revenue": 900.0, "orders_growth_percent": 100.0, "revenue_growth_percent": 11.11 }
    },
    "breakdown": {
      "by_status": { "pending": 2, "delivered": 1, "cancelled": 1 },
      "by_payment_method": { "cod": 4 },
      "by_payment_status": { "unpaid": 4 },
      "by_channel": { "web": 3, "pos": 1 }
    },
    "daily": [
      { "date": "2026-11-28", "weekday": "Sat", "orders": 1, "valid_orders": 1, "cancelled_orders": 0, "delivered_orders": 0, "revenue": 200.0, "average_order_value": 200.0 },
      { "date": "2026-11-29", "weekday": "Sun", "orders": 1, "valid_orders": 0, "cancelled_orders": 1, "delivered_orders": 0, "revenue": 0.0, "average_order_value": 0.0 },
      { "date": "2026-11-30", "weekday": "Mon", "orders": 2, "valid_orders": 2, "cancelled_orders": 0, "delivered_orders": 1, "revenue": 800.0, "average_order_value": 400.0 }
    ]
  }
}
```

## Errors
- `403`: not signed in as an admin
- `422`: bad input, e.g. `from` after `to`, a range over 366 days, a date not in `YYYY-MM-DD` format, or `months` outside 1–60

## Database support
Grouping by day and month works on MySQL/MariaDB (production), SQLite (local and tests) and PostgreSQL. Asia/Dhaka has no daylight saving, so a fixed +06:00 shift is exact.
