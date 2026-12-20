# KedaiMikro

**An event-driven order system for a small online shop, built as microservices with PHP (Slim 4), Node.js and RabbitMQ.**

KedaiMikro is a portfolio project that shows how I design a backend that is split into independent services: each one has its own codebase, its own database and its own tests, and they coordinate through events instead of shared tables. An order goes through a small **saga**. It is accepted straight away, stock is reserved asynchronously, and the order is then confirmed or cancelled. Every step can be traced with a single correlation id.

The whole system runs with **`docker compose up`** (RabbitMQ + PostgreSQL). It also runs **without Docker**, using plain `php -S` and `node` processes and a tiny HTTP broker that behaves like RabbitMQ.

![Dashboard after placing an order](docs/screenshots/01-dashboard-order-confirmed.png)

<details>
<summary>More screenshots</summary>

| Out-of-stock order: the saga cancels it | Full page |
|---|---|
| ![Cancelled saga](docs/screenshots/02-saga-out-of-stock-cancelled.png) | ![Full page](docs/screenshots/03-full-page.png) |

</details>

---

## Contents

- [Architecture](#architecture)
- [Services](#services)
- [Event flow (saga)](#event-flow-saga)
- [Getting started with Docker](#getting-started-with-docker)
- [Getting started without Docker](#getting-started-without-docker)
- [API examples](#api-examples)
- [Running the tests](#running-the-tests)
- [Design decisions](#design-decisions)
- [Project layout](#project-layout)
- [What I would add next](#what-i-would-add-next)
- [License](#license)

## Architecture

```mermaid
flowchart LR
    client([Browser / curl])

    subgraph edge[Edge]
        gw[api-gateway<br/><sub>Node.js · JWT · rate limit · request ids</sub>]
    end

    subgraph products[product-service]
        papi[HTTP API<br/><sub>PHP · Slim 4</sub>]
        pworker[worker<br/><sub>consumes order.created</sub>]
        pdb[(products DB)]
        papi --- pdb
        pworker --- pdb
    end

    subgraph orders[order-service]
        oapi[HTTP API<br/><sub>PHP · Slim 4</sub>]
        oworker[worker<br/><sub>consumes stock.*</sub>]
        odb[(orders DB)]
        oapi --- odb
        oworker --- odb
    end

    subgraph notifications[notification-service]
        napi[HTTP API + consumer<br/><sub>Node.js</sub>]
    end

    bus{{RabbitMQ topic exchange<br/>kedaimikro.events}}

    client -->|HTTP| gw
    gw -->|/api/products| papi
    gw -->|/api/orders| oapi
    gw -->|/api/notifications| napi
    oapi -.->|price lookup| papi

    oapi -- order.created --> bus
    bus -- order.created --> pworker
    pworker -- stock.reserved / stock.failed --> bus
    bus -- stock.* --> oworker
    oworker -- order.confirmed / order.cancelled --> bus
    bus -- order.* --> napi
```

A static version of the diagram is in [`docs/architecture.svg`](docs/architecture.svg).

## Services

| Service | Tech | Port (local) | Responsibility |
|---|---|---|---|
| **api-gateway** | Node.js 22, no runtime dependencies | `8080` | The only public entry point. Routes `/api/*` to services, issues and checks JWTs (all writes need a token), rate-limits per client, creates or propagates `X-Request-Id`, aggregates `/health`, and serves the web UI. |
| **product-service** | PHP 8.3, Slim 4, PDO | `8081` | Product catalogue and stock. Its worker consumes `order.created` and reserves stock all-or-nothing, then publishes `stock.reserved` or `stock.failed`. |
| **order-service** | PHP 8.3, Slim 4, PDO | `8082` | Places orders (`202 Accepted`, status `PENDING`) and publishes `order.created`. Its worker consumes `stock.*` to move the order to `CONFIRMED` or `CANCELLED`, then publishes `order.confirmed` or `order.cancelled`. |
| **notification-service** | Node.js 22, amqplib | `8083` | Consumes `order.*` and "sends" customer emails (written to the log). Keeps the latest 50 in memory and exposes them at `GET /notifications`. |
| **RabbitMQ** | rabbitmq:3.13-management | `5672`, `15672` | Topic exchange `kedaimikro.events`, one durable queue per service, and a dead-letter queue. Docker mode only. |
| **dev-broker** | Node.js, no dependencies | `8090` | Local stand-in for RabbitMQ: an in-memory topic exchange over HTTP with acks, redelivery and dead-lettering. Used only when running without Docker. |
| **PostgreSQL** ×2 | postgres:16 | (internal) | One database per service (`products`, `orders`). SQLite is used in local mode and in tests. |

Shared PHP building blocks (event bus port and adapters, JSON logger, correlation-id middleware, validator, idempotency helper) live in [`libs/php-common`](libs/php-common). The services pull it in as a Composer path package, the way an internal package would be published in a real company.

Each service has its own `composer.json` or `package.json`, `Dockerfile`, `openapi.yaml` (also served at `GET /openapi.yaml`), `/health` endpoint and test suite.

## Event flow (saga)

```mermaid
sequenceDiagram
    autonumber
    actor C as Client
    participant G as api-gateway
    participant O as order-service
    participant P as product-service
    participant B as RabbitMQ
    participant N as notification-service

    C->>G: POST /api/orders (Bearer JWT, X-Request-Id: r-42)
    G->>O: POST /orders (X-Correlation-Id: r-42)
    O->>P: GET /products/{id} (price snapshot)
    O->>O: save order PENDING
    O-->>B: order.created (correlationId r-42)
    O-->>G: 202 Accepted {status: PENDING}
    G-->>C: 202 Accepted

    B-->>P: order.created
    P->>P: tx: mark event processed + decrement stock (all-or-nothing)
    alt enough stock
        P-->>B: stock.reserved
        B-->>O: stock.reserved
        O->>O: PENDING → CONFIRMED
        O-->>B: order.confirmed
    else not enough stock
        P-->>B: stock.failed (reason)
        B-->>O: stock.failed
        O->>O: PENDING → CANCELLED (reason)
        O-->>B: order.cancelled
    end
    B-->>N: order.created / order.confirmed / order.cancelled
    N->>N: store + "send" email (deduplicated by event id)
    C->>G: GET /api/orders/{id} → CONFIRMED or CANCELLED
```

All events share one envelope (PHP and Node produce the same JSON):

```json
{
  "id": "5b0c1c9e-0f3e-4c55-9d0e-6a1d6d1f2a10",
  "type": "order.created",
  "occurredAt": "2026-12-20T14:14:37.706Z",
  "correlationId": "r-42",
  "source": "order-service",
  "data": { "orderId": "…", "items": [{ "productId": "…", "quantity": 2 }], "totalCents": 7280, "currency": "MYR" }
}
```

## Getting started with Docker

Requirements: Docker with Compose v2.

```bash
docker compose up --build
```

| URL | What |
|---|---|
| http://localhost:8080 | Web UI (place orders and watch the saga) |
| http://localhost:8080/health | Aggregated health of all services |
| http://localhost:15672 | RabbitMQ management UI (`guest` / `guest`) |

Compose starts 9 containers: the gateway, the product API and worker, the order API and worker, the notification service, RabbitMQ and two PostgreSQL databases. Every container has a healthcheck, and `depends_on: condition: service_healthy` makes them start in the right order. The API container runs the migrations, so a worker only starts after its API is healthy. Products are seeded on first start.

```bash
docker compose down -v   # stop and delete the databases
```

## Getting started without Docker

Requirements: PHP ≥ 8.2 (with `pdo_sqlite`, plus `pcntl` for graceful worker shutdown), Composer, Node.js ≥ 20 and `curl`.

```bash
scripts/dev.sh --fresh   # installs dependencies on the first run, migrates and seeds SQLite, starts 7 processes
open http://127.0.0.1:8080
scripts/stop.sh          # stops everything that dev.sh started
```

`dev.sh` starts the dev broker, the product and order APIs (`php -S`), the two PHP workers, the notification service and the gateway. Logs are written to `var/log/<process>.log` as JSON lines, and the PIDs are kept in `var/run/`. While it runs, `http://127.0.0.1:8090/events` shows the last 200 events that went through the broker.

The same scripts can also run against real infrastructure:

```bash
EVENT_BUS=amqp AMQP_URL=amqp://guest:guest@127.0.0.1:5672/ \
PRODUCT_DATABASE_URL=pgsql://user:pass@127.0.0.1:5432/products \
ORDER_DATABASE_URL=pgsql://user:pass@127.0.0.1:5432/orders \
scripts/dev.sh
```

A `Makefile` wraps the common commands: `make dev`, `make stop`, `make test`, `make e2e`, `make up`.

## API examples

All examples go through the gateway.

```bash
GW=http://localhost:8080

# 1. Get a token (writes need it; reads are public)
TOKEN=$(curl -s -X POST $GW/auth/token \
  -H 'Content-Type: application/json' \
  -d '{"clientId":"kedaimikro-web","clientSecret":"demo-secret"}' | jq -r .accessToken)

# 2. List products
curl -s $GW/api/products | jq '.data[] | {id, name, priceCents, stock}'

# 3. Create a product
curl -s -X POST $GW/api/products \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"sku":"RENDANG-200","name":"Rendang Paste 200g","description":"Family recipe","priceCents":1500,"stock":5}'

# 4. Place an order (202 Accepted, status PENDING)
PRODUCT_ID=$(curl -s $GW/api/products | jq -r '.data[] | select(.sku=="RENDANG-200") | .id')
curl -s -X POST $GW/api/orders \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -H 'X-Request-Id: demo-123' \
  -d "{\"customer\":{\"name\":\"Aisyah\",\"email\":\"aisyah@example.com\"},\"items\":[{\"productId\":\"$PRODUCT_ID\",\"quantity\":3}]}"

# 5. A moment later: CONFIRMED (or CANCELLED with a reason)
curl -s "$GW/api/orders?limit=1" | jq '.data[0] | {id, status, cancelReason, totalCents}'

# 6. Notifications for that order, all carrying correlationId "demo-123"
curl -s "$GW/api/notifications?limit=5" | jq '.data[] | {eventType, to, subject, correlationId}'
```

Errors share one JSON shape:

```json
{ "error": "validation_failed", "message": "The given data was invalid.",
  "errors": { "customer.email": "customer.email must be a valid email address." } }
```

OpenAPI specs: [gateway](services/api-gateway/openapi.yaml) · [product-service](services/product-service/openapi.yaml) · [order-service](services/order-service/openapi.yaml) · [notification-service](services/notification-service/openapi.yaml).

## Running the tests

```bash
make install   # composer install ×2, npm ci
make test      # every unit and HTTP test suite
make e2e       # boots the whole system locally and runs the end-to-end scenarios
```

| Suite | Command | What it covers |
|---|---|---|
| product-service | `cd services/product-service && vendor/bin/phpunit` | Domain rules, all-or-nothing reservation with rollback, duplicate event ignored, HTTP endpoints, validation, JSON errors, correlation ids, shared messaging primitives |
| order-service | `cd services/order-service && vendor/bin/phpunit` | Order state machine, saga handlers, idempotency, HTTP endpoints, validation, price snapshot, line merging |
| api-gateway | `cd services/api-gateway && npm test` | JWT sign/verify/tamper/expiry, rate limiting, routing, auth, request-id propagation, 502 on upstream failure, static files and path traversal |
| notification-service | `cd services/notification-service && npm test` | Message templates, idempotent consumer, ring buffer, HTTP API |
| dev-broker | `cd tools/dev-broker && npm test` | Topic matching, routing, long-poll, nack, visibility timeout, dead-lettering |
| **end-to-end** | `node tests/e2e/e2e.mjs` | Starts everything with `scripts/dev.sh --fresh` and checks, through the gateway: health → 401 without a token → create product → place order → **stock decremented → order CONFIRMED → notifications recorded** → correlation id present in every service's log → **out-of-stock order CANCELLED** with stock unchanged → a replayed `order.created` is ignored |

PHP services are tested with an in-memory SQLite database and an `InMemoryEventBus`, so the tests need no external services. The HTTP tests send PSR-7 requests straight into the Slim app.

CI ([`.github/workflows/ci.yml`](.github/workflows/ci.yml)) runs the PHP and Node suites, the end-to-end test in local mode, the end-to-end test again against **real RabbitMQ and PostgreSQL** service containers, and `docker compose build`.

## Design decisions

**Database per service.** product-service and order-service each own their schema, and no service reads another service's tables. order-service gets prices over HTTP and keeps a *snapshot* (name and unit price) on each order line, so later catalogue changes never rewrite past orders. The SQL is kept portable, so the same code runs on SQLite (local and tests) and PostgreSQL (Docker). Both paths are exercised by the end-to-end test.

**Saga instead of a distributed transaction.** Placing an order and reserving stock happen in two different databases. Instead of a two-phase commit, the order is stored as `PENDING`, `order.created` is published, and product-service answers with `stock.reserved` or `stock.failed`. The API returns **202 Accepted** to be honest about this eventual consistency, and clients poll or listen for notifications. Stock reservation is all-or-nothing: the decrements run inside a transaction with a `SAVEPOINT`, and each one is a conditional `UPDATE … SET stock = stock - ? WHERE id = ? AND stock >= ?`, so two concurrent orders can never oversell.

**Idempotent consumers.** Brokers deliver *at least once*, so every handler must be safe to run twice. Both PHP workers write the event id to a `processed_events` table **in the same transaction** as their side effects, and a redelivered event is then a no-op. The `Order` aggregate also refuses invalid transitions (for example, confirming a cancelled order), so conflicting messages fail loudly and end up in the dead-letter queue. notification-service deduplicates by event id. The end-to-end test replays a real `order.created` event to prove that stock is not decremented twice.

**Correlation ids end to end.** The gateway accepts or creates `X-Request-Id` and forwards it as `X-Correlation-Id`. The PHP middleware stores it in a request context, every event created during that request carries it, and the workers restore it when they consume. Every log line in every service is JSON with `service` and `correlationId`, so one `grep r-42 var/log/*.log` (or a single query in Loki or ELK) shows the whole journey of an order.

**Ports and adapters for messaging.** Application code depends only on the `EventBus` interface (`publish`, `subscribe`, `consume`). The adapters are `AmqpEventBus` (RabbitMQ: durable topic exchange, persistent messages, manual acks, prefetch, dead-letter exchange), `HttpEventBus` (local dev broker) and `InMemoryEventBus` (tests). Node has the same three adapters. Switching is one environment variable: `EVENT_BUS=amqp|http|memory`.

**Separate API and worker processes.** Each PHP service runs from one image with two entry points: `public/index.php` (HTTP) and `bin/worker.php` (consumer, with graceful shutdown on SIGTERM). They scale independently, and a slow consumer never blocks HTTP requests.

**A thin gateway.** The gateway handles cross-cutting concerns (authentication, rate limiting, request ids, and serving the UI from the same origin) so that the services can stay focused on the domain. It is written with no runtime dependencies to keep the attack surface and the image small.

**Explicit composition roots.** Each PHP service wires its dependencies by hand in `Kernel.php`. At this size that is easier to read than a DI container, and tests can swap the database, the bus or the product catalogue in one line.

## Project layout

```
kedaimikro/
├── docker-compose.yml          # full stack: RabbitMQ + 2× Postgres + services + workers
├── libs/php-common/            # shared PHP: EventBus port + adapters, logging, middleware, validation
├── services/
│   ├── api-gateway/            # Node.js gateway + web UI (public/)
│   ├── product-service/        # Slim 4: src/{Domain,Application,Http}, bin/worker.php, tests/
│   ├── order-service/          # Slim 4: src/{Domain,Application,Http,Infrastructure}, tests/
│   └── notification-service/   # Node.js consumer + API
├── tools/dev-broker/           # RabbitMQ stand-in for local development
├── scripts/                    # dev.sh, stop.sh, screenshots.mjs
├── tests/e2e/                  # end-to-end scenarios
└── docs/                       # architecture.svg, screenshots/
```

## What I would add next

- **Transactional outbox.** Events are currently published right after the database commit, so a crash between the two could lose an event. An outbox table plus a relay process would close that gap.
- **Compensation steps.** Customer-initiated cancellation of a confirmed order would publish `order.cancel_requested`, and stock would be released.
- **Production web server.** The PHP containers use PHP's built-in server with `PHP_CLI_SERVER_WORKERS` for simplicity. In production I would use FrankenPHP or nginx + PHP-FPM.
- **Observability.** OpenTelemetry traces and metrics on top of the existing correlation ids.
- **Shared rate-limit state.** Redis for the rate limiter, so the gateway can run more than one instance.

## License

[MIT](LICENSE) © 2026 Nurul Syazwani Saifuddin
