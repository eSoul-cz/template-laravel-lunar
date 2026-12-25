# Application name

Replace this title and the sentence below with what the application does.

## Getting started

1. Clone: `git clone git@github.com:eSoul-cz/<repository>.git`, then `git lfs pull` where the project keeps `assets/` or `.pen` files in LFS.
2. Agent skills: the project commits `skills-lock.json` and `.agents/skills/`, so they come with the clone; `npx skills experimental_install` restores or refreshes them. Optional personal layers (installed once per user, not part of the project): `npx @esoul-cz/skills install project helpers`; `npx @esoul-cz/skills layers` lists them.
3. Local environment: [Setup](#setup) (`cp .env.example .env`, `docker compose up -d --build`).
4. Access, asked from the project lead or devops: the GitHub repository, the Freelo project (`CONTEXT.md` › Freelo), the Jenkins job (its `Jenkins` check runs on every pull request), Komodo (read-only, for the stack and its logs) and the project's vault in 1Password (secrets and staging logins live there, never in Git). Then read `AGENTS.md` and `CONTEXT.md`.

## Requirements

- Docker with Compose (OrbStack or Docker Desktop). The application runs only in the Docker stack; `artisan serve` on the host is not supported.
- PHP 8.5, Composer, Node 26 and pnpm 12 on the host are optional: only for running the linters, static analysis and the tests outside the container.
- Access to the eSoul container registry (`rg.fr-par.scw.cloud`) to pull the PHP base image.

## Setup

```bash
cp .env.example .env
docker compose up -d --build
docker compose exec laravel php artisan key:generate   # only when APP_KEY in .env is empty
```

The first start installs the Composer and pnpm dependencies, waits for the database, runs the migrations and starts php-fpm, the queue listener, the scheduler and Vite. Follow it with `docker compose logs -f laravel`.
`composer create-project` already copies `.env` and generates the key.

**In a project fresh from the template, commit `pnpm-lock.yaml` after the first start**, which writes it (`composer.lock` is already there). The release image runs `pnpm install --frozen-lockfile` and cannot be built without it. Pull-request builds do not show the gap: their tests run `pnpm install`, which leaves a lockfile in the workspace before the test image is built, so the first failure is the build of `main`.

## Ports

| Port | Service | Setting |
|---|---|---|
| 8080 | The application (nginx) | `APP_PORT` |
| 5173 | Vite dev server | `VITE_PORT` |
| 8025 | Mailpit inbox: every mail the application sends | `MAILPIT_UI_PORT` |
| 1025 | Mailpit SMTP | `MAIL_PORT` |
| 3306 | MariaDB, for a client on the host | `FORWARD_DB_PORT` |

## Commands

Application commands run in the container:

```bash
docker compose exec laravel php artisan <command>
docker compose exec laravel php artisan migrate
docker compose exec laravel php artisan db:seed       # local development data (DatabaseSeeder: the test account)
```

Checks, in the container or on the host; CI runs the same ones:

```bash
composer phpstan   # Larastan, level 10
composer cs        # Pint, check only (`composer pint` fixes)
composer test      # PHPUnit in parallel, SQLite in memory
composer mutation  # Infection on the lines changed against main (local, never in CI)
pnpm build         # Vite production build
```

## Configuration

The settings are in `.env` (local) and in the stack's environment (deployed). A new variable is added to `.env.example` with a placeholder and named in the pull request's deploy notes.

| Variable | Meaning |
|---|---|
| `APP_PORT`, `VITE_PORT`, `MAILPIT_UI_PORT`, `FORWARD_DB_PORT`, `WWWUSER`, `WWWGROUP` | The local stack only (`docker-compose.yml`) |
| `RUN_MIGRATIONS`, `RUN_SCHEDULER`, `RUN_QUEUE_WORKER` | What the production container starts, each exactly `true` or `false`. Exactly one container of a stack runs the scheduler |
| `TRUSTED_PROXIES` | Addresses or CIDR ranges of the reverse proxies whose forwarded headers are trusted. Empty trusts none, which is right behind the host NGINX. Never `*` |
| `MONEY_DEFAULT_CURRENCY` | ISO code used by `App\Infrastructure\Casts\MoneyCast` when a row has no currency |
| `OTEL_*` | OpenTelemetry export, see below |

## Production start

`docker/production/start` caches the configuration, runs the migrations where `RUN_MIGRATIONS=true` and starts Supervisor. A failing migration does not stop the container: `MIGRATION FAILED` is written to standard error and php-fpm starts anyway, so whoever monitors the deployment reads the log and decides (fix forward or roll back). The script never seeds. A seeder is run by hand in the container (`docker exec <container> php artisan db:seed --class=ProductionSeeder --force`). Only the specialised seeders may run in staging or production: a production seeder (what every environment needs; idempotent, create-only, no account) and a demo seeder (deliberate demo content, no account with credentials outside local development). `DatabaseSeeder` is the general seeder for local development: it refuses to run outside `local` and `testing`. Heavy data tasks (recalculations, syncs, imports) run in the background, never in this script.

## OpenTelemetry

Every deployed application exports traces, metrics and logs over OTLP/HTTP (protobuf, port 4318) to the host collector, which needs no PHP extension; gRPC (port 4317) is optional per project and needs the `grpc` extension. The base image has the `opentelemetry` PHP extension, and `composer.json` has the SDK (`open-telemetry/sdk`), the OTLP exporter and the Laravel and PSR-18 auto-instrumentation. `.env.example` keeps `OTEL_PHP_AUTOLOAD_ENABLED=false`, so a local run exports nothing.
The deployed stack's environment switches it on: the server's `app_stack` role gives a PHP stack `OTEL_PHP_AUTOLOAD_ENABLED=true`, the OTLP exporters for traces, metrics and logs, the collector's endpoint and `OTEL_SERVICE_NAME` (the stack's name unless the manifest sets another).
Logs reach OpenTelemetry through the Laravel auto-instrumentation while `OTEL_LOGS_EXPORTER=otlp`: its log watcher sees every record of every channel (`Log::channel('audit')` too) and exports it when the default channel (`LOG_CHANNEL`) handles the record's level, so a record below the default channel's level is not exported even if its own channel writes it. Keep an `otel` channel (the Monolog OpenTelemetry handler) out of `LOG_STACK`: it would export every record a second time.
Host-side test runs export `OTEL_PHP_DISABLED_INSTRUMENTATIONS=all` when the extension is installed.

Metrics use delta temporality (`OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta`): php-fpm builds a meter provider per request, so a cumulative total would start from zero with every request; the collector adds the deltas up per stream and drops a point that arrives out of order. So that two processes never write one stream at the same moment, each PHP process (a php-fpm request, an artisan command, the scheduler, a queue worker) reports its own `service.instance.id`, `<instance>-<slot>`: `bootstrap/telemetry.php` (loaded by Composer's autoloader) takes the lowest free slot as a lock file in the temporary directory and holds it until the request or the process ends, after the SDK's export. `<instance>` is a `service.instance.id` from `OTEL_RESOURCE_ATTRIBUTES`, else the host name; Prometheus stores the result as the label `instance`, so a container has as many series as it ever ran PHP processes at once, and a dashboard sums over `instance`.
The stack's environment sets the same `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE` and `OTEL_PHP_DETECTORS` as `.env.example` (defaults of the `app_stack` role, which a manifest can override): the `process` detector (`process.pid`) and the `service_instance` detector (a random id per request) would make every process or request a series of its own. Leave `OTEL_PHP_EXPERIMENTAL_AUTO_ROOT_SPAN` off: it builds the SDK while Composer loads it, before the slot is taken.
A process that cannot take a slot (the temporary directory is missing or not writable) keeps the instance without a slot, can lose delta points again, and writes `OpenTelemetry: no instance slot in …` to the PHP error log; in Prometheus its series carry an `instance` without the `-<slot>` suffix.

## Production image

`docker/production/Dockerfile` builds the release image: php-fpm on port 9000 under Supervisor with the optional queue worker and scheduler, and no web server (the host nginx reaches php-fpm over FastCGI). Its `HEALTHCHECK` fails when a Supervisor program that should run is not `RUNNING` or when a FastCGI request for `/up` does not answer `200`.

## Addons

The addons this project took are listed in `.esoul/template.json`; their documentation is linked below.

<!-- @esoul-slot addons -->

## Troubleshooting

- **`docker compose up` hangs at "Waiting for the database"**: the MariaDB container is still initialising on the first start; the entrypoint retries for two minutes. `docker compose logs mariadb` shows the reason when it does not come up.
- **Port already in use**: change `APP_PORT`, `VITE_PORT`, `MAILPIT_UI_PORT` or `FORWARD_DB_PORT` in `.env`.
- **Files written by the container belong to root on Linux**: set `WWWUSER` and `WWWGROUP` to `id -u` and `id -g` in `.env` and rebuild (`docker compose up -d --build`). Docker Desktop and OrbStack ignore them.
- **Missing PHP extension or base image**: the extension belongs to the shared base image, not to this repository's Dockerfile.

## Frontend (Inertia and Vue)

Run the read-only checks before pushing; CI runs the same ones:

- `pnpm eslint` (`pnpm eslint:fix` fixes) and `pnpm format:check` (`pnpm format` fixes)
- `pnpm tsc` type-checks the Vue and TypeScript sources
- `pnpm test` runs Vitest; `pnpm build` is the production Vite build

The Wayfinder route and action files are generated by Vite (`pnpm dev`, `pnpm build`) and by `php artisan wayfinder:generate --with-form`; they are not committed. The dev server runs inside the `laravel` container and is reached on `VITE_PORT`.

## Lunar

The shop runs on Lunar 1.x with its own admin panel (Filament 4) at `/admin`, registered by `App\Domain\Providers\Filament\LunarPanelProvider`.

- First setup, once the stack is up: `docker compose exec laravel php artisan migrate`, then `docker compose exec laravel php artisan lunar:install` (default language, currency, channel, tax class and the first admin).
- Lunar's configuration is not published, except `config/lunar/cart.php`, which swaps Lunar's `CalculateLines` cart step for the project's integer-arithmetic one (`App\Infrastructure\Lunar\Cart\CalculateLines`: minor units, rounded half away from zero). `docker compose exec laravel php artisan vendor:publish --tag=lunar` publishes the rest when it needs changing and leaves that file alone.
- A currency the shop sells in must be a case of `App\Domain\ValueObjects\Currency`.
- The panel's stylesheets, scripts and fonts are files under `public/`, published by `php artisan filament:upgrade`, which Composer runs after every install and autoload dump (`post-autoload-dump`), in the release image too. They are generated and ignored by git; a panel without styles means they are missing: run `composer dump-autoload`.
