# Subscription Billing & Usage Metering

A multi-tenant Laravel 13 backend. It meters usage per customer per day and invoices base price plus overage, with proration for mid-cycle starts and plan changes.

## Run it

Needs PHP 8.3+, Composer, MySQL 8 or MariaDB 10.6+, and Redis. Without Redis, set `CACHE_STORE` and `QUEUE_CONNECTION` to `database` in `.env`.

```bash
composer install
cp .env.example .env          # set DB_* for your machine and create the database
php artisan key:generate
php artisan migrate --seed

php artisan serve             # terminal 1
php artisan queue:work        # terminal 2
php artisan schedule:work     # terminal 3
```

Open http://localhost:8000 and load merchant `1` with API key `demo-acme-key`. The second demo tenant is merchant `2` with `demo-globex-key`. To start again, run `php artisan migrate:fresh --seed`.

```bash
php artisan test              # in-memory SQLite, no setup needed
```

### Jobs by hand

| Command | What it does |
|---|---|
| `php artisan usage:aggregate` | Queue the daily rollup (`--sync` runs it now) |
| `php artisan billing:close-cycles` | Queue an invoice job for every subscription that is due |
| `php artisan billing:close-cycles --as-of="2027-01-03"` | Demo: bill as if it were that UTC time. Refused in production |
| `php artisan usage:seed-bulk 5000000` | Load 50 lakh events into a separate merchant |

## API

Every request needs `Authorization: Bearer <api key>`. The key identifies the merchant.

| Endpoint | Purpose |
|---|---|
| `POST /usage` | Record an event. Needs an `Idempotency-Key` header |
| `GET /merchants/{id}/dashboard` | Top 5, projected overage, churn risk, 30-day trend |
| `GET /plans`, `POST /plans`, `PUT /plans/{id}/pricing` | Manage plans |
| `GET /customers`, `POST /customers` | Manage customers |
| `POST`, `PUT /customers/{id}/subscription` | Subscribe, change plan |
| `GET /customers/{id}/invoices` | Invoices with a line per plan segment |

```bash
curl -X POST http://localhost:8000/usage \
  -H "Authorization: Bearer demo-acme-key" -H "Idempotency-Key: evt-1001" \
  -H "Content-Type: application/json" \
  -d '{"customer_id": 1, "units": 25}'
```

`occurred_at` is optional and must be ISO 8601 with a timezone. The first call returns 201. A retry returns 200 with the original event and `Idempotent-Replayed: true`. The same key with a different body returns 409.

## How it fits together

```
POST /usage ──> usage_events ──(queued rollup, every 5 min)──> daily_usages ──> dashboard
                     │                                              │
                     └──(final recount inside the invoice job)──────┴──> invoices
```

### Schema

| Table | Notes |
|---|---|
| `merchants` | API key stored as a SHA-256 hash |
| `plans`, `plan_versions` | Prices live in versions that are never updated. A price change adds a version |
| `customers` | |
| `subscriptions` | `active_customer_id` is unique and NULL once ended, so the database itself allows one active subscription per customer. `bill_at` is indexed and says when the next invoice is due |
| `subscription_segments` | One row per stretch of days on one plan version. A plan change closes one and opens another |
| `usage_events` | Append-only. Unique on `(merchant_id, idempotency_key)`, indexed on `(customer_id, usage_date, units)` |
| `daily_usages` | Rollup, primary key `(customer_id, usage_date)` |
| `invoices`, `invoice_lines` | Unique on `(subscription_id, period_start)`. Lines copy the price and allowance used |

Deliberate denormalization: `daily_usages` repeats what `usage_events` holds, `merchant_id` is repeated on the usage tables to avoid joins, and invoice lines copy plan values so an old invoice never changes.

### Billing rules

For each segment of days on one plan version:

- base = price × segment days ÷ cycle days, rounded half up to a paisa
- allowance = included units × segment days ÷ cycle days, rounded up, in the customer's favour
- overage = units above that allowance × rate, rounded half up to a paisa

All arithmetic uses integers and `brick/math`, never floats. Per-unit rates are stored in millionths of a rupee, because a rate such as ₹0.0025 is less than one paisa.

### Idempotency

The unique index decides, not a `SELECT` before the insert, so simultaneous retries cannot both get in. The rollup recomputes each day's total and overwrites it instead of adding to it, so a retried job cannot double-count either. Invoice jobs lock the subscription row, and the unique index on invoices backs that up.

### Late events

An event is accepted until 24 hours after its day ends. The invoice is generated one hour after that window closes for the last day of the period. An accepted event therefore can't miss its invoice, and an invoice never needs reopening.

### Caching

| Key | Content | Invalidation |
|---|---|---|
| `plan_version:{id}` | Price terms of one version | None needed: the row never changes |
| `merchant_plans:{id}` | Current price of each plan | Deleted after the transaction commits when a plan is added or repriced |
| `dashboard:{id}` | The dashboard response | 30-second TTL (`DASHBOARD_CACHE_TTL`), and deleted when a customer subscribes or changes plan |
| `merchant_key:{hash}`, `merchant:{id}:customer:{id}` | Tenant lookups for `POST /usage` | 10-minute TTL. There is no endpoint that edits these. Key rotation would need to delete the key |

When the dashboard entry expires, one request rebuilds it behind a lock and the others wait for that result, so a burst of viewers costs one build. New usage appears after the next rollup plus at most 30 seconds.

The plan and tenant entries expire after 10 minutes as a safety net. A reader that loaded the old price just before a commit could write it back just after the delete, so the plan list can be stale for up to one TTL. Subscribing and changing plan read prices from the database, so that can never affect what someone pays.

With the cache warm, `POST /usage` runs one query: the insert.

## Holding up at 50 lakh+ events

Measured with `usage:seed-bulk 5000000` (2,000 customers, 60 days, one merchant) on a 2-core, 8 GB Linux VM with MariaDB 10.11 and a 512 MB buffer pool:

| Operation | Median |
|---|---|
| Record one event (service call, without HTTP) | 0.4 ms |
| Rollup job: 500 customers × 3 days | 44 ms |
| Rebuild the whole rollup: 2,000 customers × 60 days | 5.1 s |
| Dashboard, 2,000 active subscriptions, not cached | 0.31 s |
| For comparison: top 5 directly from `usage_events` | 23 s |

The events table took about 480 MB of data plus 650 MB of indexes. The rollup was about 1.2 lakh rows and 14 MB. That is why nothing user-facing reads raw events: the rollup grows with customers × days, not with traffic.

What changes as it grows:

1. **Partition `usage_events` by month**, at a few crore rows, or once old events have to be deleted: dropping a partition is instant, a large `DELETE` is not. MySQL requires the partition column in every unique key, so `(merchant_id, idempotency_key)` could no longer be enforced on its own. The key would move to a small separate table, inserted in the same transaction and purged after the retry window. It is not done here because at 50 lakh rows it adds that second write for little gain. The table already has no foreign keys, which partitioned tables do not allow.
2. **Retention.** Raw events must be kept for at least one full billing cycle (a year for yearly plans), because the invoice job recounts them. Archive after that; `daily_usages` stays.
3. **Random idempotency keys** make the unique index the first write bottleneck once it no longer fits in memory. Time-ordered keys (UUIDv7) from clients help.
4. **Sustained writes beyond one server:** put a durable queue in front and insert in batches. The unique key keeps that safe.
5. **Very large merchants:** the dashboard loads one row per active subscription for the projection. The cache hides that cost from most requests, but beyond tens of thousands the projection should be precomputed during the rollup.

## Load test

`wrk` against nginx and PHP-FPM (16 workers), with the 50 lakh events above. MariaDB, Redis and `wrk` itself shared the same 2 cores, so these are low figures. The rate limit was raised for the test: at the default 120 a minute, most of this traffic would get 429.

"At once" means every user sends the next request as soon as the last one returns.

| Users | `POST /usage` | Typical wait | Slowest 1% | Errors |
|---|---|---|---|---|
| 100 at once | 315/s | 0.32 s | 0.39 s | None |
| 1,000 at once | 318/s | 3.1 s | 3.5 s | None |
| 10,000, one request each per ~40 s | 201/s | 0.03 s | 3.9 s | None |

| Users | Dashboard before | Dashboard now |
|---|---|---|
| 100 at once | 6/s, 15 s wait | 546/s, 0.18 s wait |
| 1,000 at once | 6/s, 16 s or more | 516/s, 1.9 s wait |

"Before" had no dashboard cache and opened new database and Redis connections for each request. The test showed the dashboard was the weak spot, and that a flood of dashboard requests also blocked `POST /usage`, because both use the same PHP workers. That led to the cache and to `DB_PERSISTENT` and `REDIS_PERSISTENT`.

- **No double counting.** Every stored event had a distinct key, and at 100 and 1,000 users the stored rows matched the requests the server handled, including those whose client disconnected when the test ended.
- **PHP CPU is the limit.** It used most of both cores and MariaDB about 17% of one, so throughput should grow with web servers first.
- **10,000 at once is too much for one such server.** About 4,096 requests wait in the queue and the rest get 502 immediately. Rejected events can be resent with the same key. Handling that burst needs more web servers, or a queue in front of the insert.

### On a Windows laptop

The same checks on the development machine: Windows, WAMP, PHP 8.3.29 and MySQL 8.0.31, using eight workers of PHP's built-in server, with the cache in MySQL instead of Redis. Data: 1 lakh existing events and 500 subscribers. Each level ran for 15 seconds, and requests still in flight at the end were completed.

| Test | Requests/s | Typical wait | Slowest 1% | Result |
|---|---|---|---|---|
| `POST /usage`, 100 users | 138 | 0.71 s | 0.95 s | 2,169 accepted, 2,169 rows stored |
| `POST /usage`, 1,000 users | 114 | 7.2 s | 11.6 s | 3,022 accepted, 3,022 rows stored |
| Dashboard, 100 users | 216 | 0.44 s | 1.6 s | All 3,319 succeeded |
| Dashboard, 1,000 users | 182 | 5.0 s | 7.2 s | All 3,876 succeeded |
| One event sent 200 times | 57 | 2.0 s | 3.5 s | Stored once, 199 replays |

No request failed at either level. It is slower than the Linux run, as expected from a development server without Redis, but the counts still match exactly.

Next step under real load: separate PHP-FPM pools for `/usage` and the dashboard, so neither can starve the other.

## Assumptions

- **Cycles follow the calendar** in the merchant's timezone: the 1st to month end, or 1 January to 31 December. "Started mid-cycle" only has meaning that way. The start day is billed.
- **A plan change applies from the start of today**, because usage is metered per day. Several changes in one day keep the last.
- **Each plan segment has its own allowance.** Unused units do not carry from one plan to the next within a cycle. The alternative, pooling them, is kinder to uneven usage but leaves it unclear which plan's rate applies to the overage.
- **Switching between monthly and yearly** ends the current subscription, bills it up to that day, and starts a new prorated one.
- **A price change does not affect existing subscribers.** They get the new price by changing to the same plan again.
- **Base price is billed in arrears**, on the same invoice as overage.
- **Usage without a subscription** is recorded but not billed.
- **Projected overage** extends each customer's run rate so far to the end of the cycle.
- **Churn** compares the completed days of this month with the same days of last month. Comparing a part-month with a full month would flag nearly everyone. Early in the month the comparison covers few days and is noisy.
- **Rate limit** is 120 requests a minute per merchant, as in the wireframe. It is `USAGE_RATE_LIMIT` in `.env`. For real high-volume clients, raise it or add a batch endpoint.
- **Currencies** have two decimals.

Not included: payments, tax, cancellation, credit notes and user logins.

## Tests

66 tests, run on both SQLite and MariaDB. They cover overage boundaries, proration across month lengths and leap years, plan changes (same day, first day, across cycle types, after cycle end), idempotent retries, repeated jobs, the late-event window, timezones, cache invalidation, rate limiting and tenant isolation.

## AI use

This project was built with Claude. The prompts are in [`/prompts`](prompts/README.md).
