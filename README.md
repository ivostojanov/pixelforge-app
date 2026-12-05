# Pixelforge App

Users write a prompt, see the price up front, and generate images through the
[Pixelforge](https://pixelforge.promptedit.dev/docs) API. They are charged the
exact provider cost plus 25%, only for images that succeed.

Laravel 12, Inertia 2, Vue 3 and TypeScript (starting from `laravel/vue-starter-kit`), with Pest for tests.

## What's in it

| Page | What it does |
|---|---|
| **Generate** (`/generate`) | Prompt, size, quality and up to 4 reference image URLs. A live estimate shows the expected and the maximum price, the token breakdown and your balance. Generating is blocked if the maximum is more than your balance. |
| **History** (`/generations`) | Every generation with live status (submitting, queued, processing, succeeded, failed), the estimated and actual price, the image, token usage, and a plain-language error when one fails. It polls every 2 seconds while anything is still in flight. |
| **Credits** (`/credits`) | Balance, a fake "Buy credits" button, and the ledger of every hold, release, charge and purchase. |
| **Admin report** (`/admin/report`) | Credit spend, provider cost and profit per UTC day and per user, compared line by line with `GET /v1/usage`. |

## Design decisions

### Money: integer nanodollars

All money is stored and calculated as **integer nanodollars** (`1 USD = 1_000_000_000`), in
`bigint` columns, and never goes through a float.

- Pixelforge reports money as decimal strings with nine places (`"0.046125000"`), so a nanodollar
  is the smallest unit it uses. Every provider amount fits in an integer exactly.
- A signed 64-bit integer goes up to about $9.2 billion, which is plenty.
- Decimal strings are parsed by splitting on the dot and padding to nine digits
  (`App\Support\Nanodollars::fromDecimal`). Anything finer than a nanodollar is rejected rather than rounded silently.
- Rates are stored as **nanodollars per 1M tokens** (`$12.50 / 1M` → `12_500_000_000`).
- The UI shows amounts without rounding them (`$0.07435`, `$0.000000001`), trimming only trailing zeros.

### Pricing and rounding

`App\Pricing\CostCalculator` is the only place where tokens become money:

```
provider cost = Σ(tokens × rate per 1M) / 1,000,000     exact
user price    = provider cost × 12,500 / 10,000         rounded half up to a nanodollar
```

- **Cost is computed from the rates stored on the generation**, which Pixelforge returns on the
  generation itself and fixes when it is created. The current price list is only used for estimates.
- The four products are summed *before* dividing by 1M. With rates quoted to cents, the division is
  always exact, so our cost equals Pixelforge's to the nanodollar. If a rate ever had more than three
  decimals, the cost would be rounded half up and a warning logged.
- **The 25% markup is the only step that can produce a fraction of a nanodollar** (for example 1 nanodollar × 1.25).
  It is rounded **half up**, once per generation, using integer arithmetic only:
  `intdiv(2 × cost × 12500 + 10000, 2 × 10000)`. Rounding per generation (not per day or per user) means
  every number a user sees is exactly what they were charged, and reports are plain sums.
- The markup in effect is stored on each generation (`markup_bps`), so changing it later doesn't change past prices.

**Estimates.** Output and image tokens are exact. Text tokens are `ceil(chars / 4)` ± 15% and reasoning
tokens fall in a range per quality, both read from `GET /v1/pricing` (cached for 5 minutes, with the last
known list kept as a fallback). We show two numbers, and store both on the generation, separately from the actual price:

- **Estimated** (`estimated_price_nano`): the text estimate plus the middle of the reasoning range.
- **At most** (`max_price_nano`): +15% text tokens (rounded up) and the maximum reasoning. This reproduces
  the docs' worked example exactly ($0.373875 cost → $0.46734375 price).

### Credits: holds so concurrent generations can't overspend

Balances are a ledger (`credit_transactions`) plus a cached `users.credit_balance_nano`, always updated in
the same transaction. A generation's lifecycle on the ledger:

1. **hold** − max price, when it is created (with the user row locked, so two tabs can't both spend the last dollar)
2. **release** + max price, when it becomes final
3. **charge** − actual price, only if it succeeded

A unique index on `(generation_id, type)` means each of these can happen once per generation at most.
Failed generations end with a hold and a release that cancel out: **they cost nothing**.

### Idempotent submission and retries

- Each generation gets a UUID when we create the row. It is sent as the **`Idempotency-Key`** and in
  `metadata.app_generation_id`, and the request body is rebuilt from the stored row each time, so retries
  always send the same parameters and can never create or bill a second generation.
- The row and its credit hold are **committed before** calling Pixelforge, so a webhook that arrives
  before the create request returns can always find it.
- The first attempt happens during the request, so definite errors show up on the form right away:
  - **400** content policy, **401** bad API key, **422** validation, **409** key reuse, **429 daily quota**:
    final. The generation is marked failed (free) and the user gets a clear message. A 401 is also logged as critical.
  - **429** rate/concurrency limit and **503** overloaded: retried from a queued job after
    `max(Retry-After, backoff)`, where backoff is 1, 2, 4 … seconds capped at 60. After 8 attempts we give up
    and tell the user Pixelforge was busy (free, since a 429/503 creates nothing).
  - **No response, timeouts and other 5xx**: Pixelforge may have created the generation. It is flagged
    `submission_uncertain`, and we keep retrying with the same key (a replay returns the existing generation)
    rather than ever declaring it failed and free.
- Form validation mirrors Pixelforge's own (sizes and qualities from `/v1/pricing`, max 4,000 characters,
  max 4 http(s) URLs), so most 422s never reach Pixelforge.

### Webhooks: verified, deduplicated, order-independent

`POST /webhooks/pixelforge` is registered outside the `web` middleware group (no session or CSRF).

1. **Signature**: `Pixelforge-Signature: t=…,v1=…` is checked against the **raw body** (before JSON
   decoding) as HMAC-SHA256 of `"{t}.{body}"`, compared with `hash_equals` (constant time). Timestamps more than
   300 seconds away are rejected to stop replays. Several `v1` values are accepted, to allow secret rotation. Bad signatures get a 400.
2. **Deduplication**: in one transaction, the event is inserted with `INSERT … ON CONFLICT DO NOTHING` on a
   **unique `event_id`**. If nothing was inserted, it's a redelivery and we answer 200 without doing anything.
   If applying the event throws, the event row rolls back with it and Pixelforge's retry is processed normally.
3. **Ordering**: every update, whether from the create response, a webhook or polling, goes through
   `GenerationLifecycle::apply()`. It locks the row (`SELECT … FOR UPDATE`) and **only moves status forward**
   (`pending → queued → processing → succeeded | failed`). `succeeded` and `failed` are final. So:
   - a late `generation.processing` after `generation.succeeded` is ignored,
   - `succeeded` without a `processing` first is fine,
   - a webhook that beats the create response is matched by `metadata.app_generation_id`, fills in the Pixelforge
     id and rates, and the late 202 response ("queued") then changes nothing.
4. **Charge exactly once**: the charge is written in the same transaction as the move to `succeeded`, and that move
   can only happen once. The ledger's unique index is a second guard.

The work is a few indexed queries, so it runs inline instead of in a queued job. That keeps "event recorded" and
"event applied" in one transaction, and still answers well within Pixelforge's 10-second limit.

### Polling fallback

`php artisan pixelforge:sync` runs every minute (`routes/console.php`):

- It polls `GET /v1/generations/{id}` for generations in `queued`/`processing` with no update for 60 seconds
  (oldest first, at most 20 a run, stopping on a 429 to respect the shared 60 requests/minute limit) and applies
  the result through the same lifecycle.
- It resubmits (with the same Idempotency-Key) generations still `pending` 5 minutes after their last
  attempt, which covers a lost queue job or an uncertain create request.

### Admin report and reconciliation

A generation counts on the **UTC day it completed**, using Pixelforge's `completed_at`, because that is the day
Pixelforge bills it on. For each day the report shows credit spend (what users paid), provider cost and profit,
broken down by user, next to `GET /v1/usage` for the same days, with a ✓ when the cost and the count of generations
match exactly. Usage is per API key, so each environment uses its own key and reconciles only its own generations.

To open it, make a user an admin: `php artisan app:make-admin someone@example.com`.

### Images

Images are shown from Pixelforge's signed URL. After 24 hours the URL expires and the history page says so instead of showing a broken image.

## Running locally

```bash
composer install && npm install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
# Put your *local* key in .env: PIXELFORGE_API_KEY and PIXELFORGE_WEBHOOK_SECRET
composer run dev   # web server, queue worker, logs and Vite
php artisan schedule:work   # in another terminal, for the polling fallback
```

For webhooks to reach your machine, expose it with a tunnel (e.g. `cloudflared tunnel --url http://localhost:8000`)
and set `https://<tunnel>/webhooks/pixelforge` as the webhook URL of your local API key in the Pixelforge dashboard.

```bash
php artisan test     # Pest
```

The tests cover the pricing math (including the docs' worked examples and rounding), signature verification,
duplicate events, out-of-order events, webhooks that beat the create response, failed generations being free,
retries with Retry-After, polling and the reconciliation report.

Useful test prompts: `[fail]` (accepted then fails, free), `[slow]` (60–90 s), `[duplicate]` (every webhook twice),
`[blocked]` (400), `[overloaded]` (503).

## Deploying

### Single server with Docker (how the live demo runs)

`deploy/` holds a production stack built from one image:
- FrankenPHP (PHP 8.4 with Caddy, which gets a Let's Encrypt certificate automatically)
- a queue worker and a scheduler
- Postgres 17
- a one-off `migrate` service that runs first

```bash
cd deploy
cp .env.example .env   # APP_KEY, SERVER_NAME/APP_URL, DB_PASSWORD, Pixelforge key + webhook secret
docker compose up -d --build
docker compose exec app php artisan app:make-admin you@example.com
```

Without a domain, `<ip-with-dashes>.sslip.io` resolves to the server and still gets a real certificate.

**Continuous deployment.** `.github/workflows/ci.yml` runs Pint, PSR-12 (phpcs), ESLint, Prettier, vue-tsc,
PHPStan and the Unit and Feature suites on every push and pull request. A push to `main` that passes all of
them is deployed by the `deploy` job: it SSHes to the server with a key that can only run
`/usr/local/sbin/deploy-app pixelforge <sha>`. That script checks the commit is on `main`, checks it out in
`/root/pixelforge-app` (a clone of this repo; `deploy/.env` and `deploy/compose.override.yaml` stay
server-only), runs `docker compose up -d --build` and waits for the app to be healthy and `/up` to answer.
The key and host live in the repository's `production` environment, which only `main` can deploy to.

To roll back, re-run the `deploy` job of an older run. To deploy by hand on the server:
`deploy-app pixelforge <full commit sha>`.

### Laravel Cloud

1. Create an app from this repository, with a Postgres database attached.
2. Environment variables: `PIXELFORGE_API_KEY` and `PIXELFORGE_WEBHOOK_SECRET` from a **separate "deployed" API key**.
3. Turn on the **scheduler** (for `pixelforge:sync`) and a **queue worker** (for delayed retries).
4. Deploy command: `php artisan migrate --force`.
5. In the Pixelforge dashboard, set that key's webhook URL to `https://<your-app>/webhooks/pixelforge` and press "Send test event".
6. Register, then `php artisan app:make-admin <email>` for the admin report.
