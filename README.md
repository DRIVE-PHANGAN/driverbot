# Drive Phangan

Production rewrite of the Drive Phangan rental system. Laravel owns business logic,
data and the admin application. The Node.js Telegram bot uses the versioned Laravel
Bot API in the production mode; direct Knex mode remains as historical code.

## Current operating documentation (December 2026)

- [Owner documentation in Russian](docs/owner/README.md): owner, pricing, operator roles and deployment guides in one place.
- [Pricing guide in Russian](docs/owner/PRICING_GUIDE_RU.md): package totals, card daily averages, both rounding controls, calendar months and worked examples.
- [Owner guide](docs/owner/OWNER_GUIDE_RU.md) and [operator permissions](docs/owner/OPERATOR_ROLES_RU.md): current staff workflows and access boundaries.
- [Project map](docs/owner/PROJECT_MAP_RU.md) and [agent start](docs/owner/AGENT_START_HERE_RU.md): handover to the owner's developer or Claude agent.
- [Production release guide](docs/owner/DEPLOYMENT_GUIDE_RU.md): manual GitHub release after CI, one production server, no mandatory TEST stage.

The production server is `2.29.18.203`. GitHub remains the shared source of code;
existing owner/team access is preserved. The main branch is named `origin`.
The permanent server documentation copy lives at `/srv/drive-phangan/docs`.
An accepted commit, successful CI and an installed production release are separate states.

The dated `STAGE_*` documents retain implementation history. Their historical counts, original pricing algorithm and old deployment statuses are not current production settings. See the current guides before changing a tariff or deploying.

## Source layout

- `backend/` - Laravel 13, Vue 3, TypeScript and Inertia admin application.
- `bot/` - Node.js Telegram UI, Laravel API client, Redis sessions and legacy rollback code.
- `scripts/` - shared local environment and setup commands.
- `ARCHITECTURE.md` - approved system boundaries and technical decisions.
- `IMPLEMENTATION_ROADMAP.md` - staged implementation plan and acceptance gates.
- `STAGE_4_BOOKING_CORE.md` - implemented booking and availability invariants.
- `STAGE_5_BOOKINGS_ADMIN.md` - implemented booking administration workflows and UI.
- `STAGE_6_TIMELINE.md` - implemented fleet availability timeline and calendar workflows.
- `STAGE_7_CATALOG_CUSTOMERS_EXPORT.md` - implemented fleet catalog, pricing, customers,
  private documents and CSV export.
- `STAGE_8_BOT_API.md` - implemented Bot API, Node.js cutover mode and operational runbook.
- This README describes the project structure and local setup.

## Local infrastructure

From the repository root:

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\start-local-redis.ps1
npm run check:environment
```

The environment check reads the ignored `bot/.env`. In Laravel mode it verifies
Laravel readiness plus Redis; in legacy mode it verifies the old PostgreSQL plus Redis.

## Telegram bot: Laravel mode

Start the Laravel application and Redis first. Issue a service token once:

```powershell
cd backend
php artisan bot-api:client issue --name="Local Telegram Bot"
```

Configure `bot/.env` from `bot/.env.example`. Required target-mode values are
`BOT_DATA_MODE=laravel`, `BOT_API_URL`, `BOT_API_TOKEN`, `REDIS_URL` and
`BOOKING_TZ=Asia/Bangkok`. PostgreSQL credentials are not required in this mode.

```powershell
cd bot
npm ci
npm run preflight
npm start
```

Do not run two instances with the same Telegram token. Token rotation and the full
cutover/rollback procedure are documented in `STAGE_8_BOT_API.md`.

## Historical legacy bot reference

This mode is retained for historical reference. It is not the current production
release or rollback route. Do not import the old database, restart old-server
writers, or run a second bot with the production Telegram token. Follow the
[current release guide](docs/owner/DEPLOYMENT_GUIDE_RU.md) for production changes.

```powershell
cd bot
npm ci
Copy-Item .env.example .env
# Set BOT_DATA_MODE=legacy and fill the legacy PG_* variables in .env.
npm run migrate
npm run preflight
npm start
```

The existing local `bot/.env` is already ignored by Git. Detailed legacy setup notes
are in `bot/README.md`.

From the repository root, the bot can also be started and checked with:

```powershell
npm start
npm run preflight
```

## Laravel backend

Start Redis, then prepare the dedicated local PostgreSQL role and database:

```powershell
npm run setup:laravel-local
cd backend
composer install
npm install
php artisan key:generate
php artisan migrate
php artisan storage:link
npm run build
```

Vehicle thumbnail generation requires PHP GD with WebP support. The web server must
allow Laravel to write to `storage/app/public`, `storage/app/private` and
`storage/framework`; only the public disk may be exposed through `public/storage`.

Create or update the administrator with a hidden password prompt:

```powershell
php artisan admin:create admin@example.com --name="Administrator"
```

Run the application:

```powershell
composer run dev
```

Application: `http://127.0.0.1:8000`

Health endpoints:

- `GET /health/live` - process liveness.
- `GET /health/ready` - PostgreSQL and Redis readiness.

Quality gates:

```powershell
composer ci:check
npm run build
```

Run the complete project gate from the repository root. The bot profile is selected
by `BOT_DATA_MODE` in `bot/.env`:

```powershell
npm run precheck
```

## Current boundary

Laravel is the only production writer of business data; permanent dual-write is
prohibited. The public website, admin and Telegram bot use this shared backend.
The dated stage documents describe implementation history. Check the current
owner/release guides, CI and installed manifest for the present operating state.
