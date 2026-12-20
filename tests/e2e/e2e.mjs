#!/usr/bin/env node
// End-to-end test: boots the whole system in local mode (scripts/dev.sh --fresh),
// drives it through the API gateway like a real client, then shuts everything down.
//
//   node tests/e2e/e2e.mjs            # start, test, stop
//   E2E_NO_START=1 node tests/e2e/e2e.mjs   # run against an already running stack
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const GATEWAY = process.env.GATEWAY_URL ?? 'http://127.0.0.1:8080';
const BROKER = process.env.DEV_BROKER_URL ?? 'http://127.0.0.1:8090';
const manageStack = !process.env.E2E_NO_START;

const results = [];
async function step(name, fn) {
  const started = Date.now();
  try {
    await fn();
    results.push({ name, ok: true });
    console.log(`  \x1b[32m✓\x1b[0m ${name} \x1b[2m(${Date.now() - started}ms)\x1b[0m`);
  } catch (err) {
    results.push({ name, ok: false });
    console.log(`  \x1b[31m✗ ${name}\x1b[0m\n    ${err.message.split('\n').join('\n    ')}`);
    throw err;
  }
}

async function api(method, path, { body, token, requestId } = {}) {
  const headers = { 'Content-Type': 'application/json' };
  if (token) headers.Authorization = `Bearer ${token}`;
  if (requestId) headers['X-Request-Id'] = requestId;
  const res = await fetch(GATEWAY + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
  const text = await res.text();
  return { status: res.status, headers: res.headers, body: text ? JSON.parse(text) : null };
}

async function eventually(fn, { timeoutMs = 10_000, intervalMs = 100 } = {}) {
  const deadline = Date.now() + timeoutMs;
  let lastError;
  while (Date.now() < deadline) {
    try { return await fn(); } catch (err) { lastError = err; }
    await new Promise((r) => setTimeout(r, intervalMs));
  }
  throw lastError;
}

async function main() {
  if (manageStack) {
    console.log('Booting KedaiMikro in local mode...');
    execFileSync(`${ROOT}scripts/dev.sh`, ['--fresh'], { stdio: 'inherit' });
  }
  console.log('\nRunning end-to-end scenarios against', GATEWAY);

  const runId = Date.now().toString(36);
  let token, product, confirmedOrder, cancelledOrder;

  await step('gateway health reports every upstream as up', async () => {
    const { status, body } = await api('GET', '/health');
    assert.equal(status, 200);
    assert.deepEqual(body.services, { products: 'up', orders: 'up', notifications: 'up' });
  });

  await step('writes without a token are rejected (401)', async () => {
    const { status } = await api('POST', '/api/orders', { body: {} });
    assert.equal(status, 401);
  });

  await step('obtain a JWT from /auth/token', async () => {
    const { status, body } = await api('POST', '/auth/token', { body: { clientId: 'kedaimikro-web', clientSecret: 'demo-secret' } });
    assert.equal(status, 200);
    token = body.accessToken;
  });

  await step('create a product with 5 units in stock', async () => {
    const { status, body } = await api('POST', '/api/products', {
      token, body: { sku: `E2E-${runId}`, name: 'E2E Rendang Paste', description: 'Created by the e2e test', priceCents: 1500, stock: 5 },
    });
    assert.equal(status, 201, JSON.stringify(body));
    assert.equal(body.stock, 5);
    product = body;
  });

  await step('invalid order is rejected with field errors (422)', async () => {
    const { status, body } = await api('POST', '/api/orders', { token, body: { customer: { name: 'A', email: 'nope' }, items: [] } });
    assert.equal(status, 422);
    assert.ok(body.errors['customer.email'] && body.errors.items);
  });

  const requestId = `e2e-${runId}-ok`;
  await step('place an order for 3 units → 202 PENDING', async () => {
    const { status, body, headers } = await api('POST', '/api/orders', {
      token, requestId,
      body: { customer: { name: 'Aisyah Rahman', email: 'aisyah@example.com' }, items: [{ productId: product.id, quantity: 3 }] },
    });
    assert.equal(status, 202, JSON.stringify(body));
    assert.equal(body.status, 'PENDING');
    assert.equal(body.totalCents, 4500);
    assert.equal(headers.get('x-request-id'), requestId);
    confirmedOrder = body;
  });

  await step('saga completes: order becomes CONFIRMED', async () => {
    await eventually(async () => {
      const { body } = await api('GET', `/api/orders/${confirmedOrder.id}`);
      assert.equal(body.status, 'CONFIRMED');
    });
  });

  await step('stock was decremented 5 → 2', async () => {
    const { body } = await api('GET', `/api/products/${product.id}`);
    assert.equal(body.stock, 2);
  });

  await step('notifications recorded for created + confirmed, carrying the request id', async () => {
    await eventually(async () => {
      const { body } = await api('GET', `/api/notifications?orderId=${confirmedOrder.id}`);
      const types = body.data.map((n) => n.eventType).sort();
      assert.deepEqual(types, ['order.confirmed', 'order.created']);
      assert.ok(body.data.every((n) => n.correlationId === requestId), 'correlation id must flow gateway → order → product → order → notification');
      assert.equal(body.data.find((n) => n.eventType === 'order.confirmed').to, 'aisyah@example.com');
    });
  });

  await step('correlation id appears in every service log', async () => {
    for (const log of ['api-gateway', 'order-service', 'product-worker', 'order-worker', 'notification-service']) {
      const content = readFileSync(`${ROOT}var/log/${log}.log`, 'utf8');
      assert.ok(content.includes(requestId), `${log}.log does not mention ${requestId}`);
    }
  });

  await step('out-of-stock order (5 > 2 left) is CANCELLED with a reason', async () => {
    const { status, body } = await api('POST', '/api/orders', {
      token, body: { customer: { name: 'Hafiz', email: 'hafiz@example.com' }, items: [{ productId: product.id, quantity: 5 }] },
    });
    assert.equal(status, 202);
    cancelledOrder = body;
    await eventually(async () => {
      const { body: order } = await api('GET', `/api/orders/${cancelledOrder.id}`);
      assert.equal(order.status, 'CANCELLED');
      assert.match(order.cancelReason, /Insufficient stock/);
    });
  });

  await step('cancelled order left stock untouched and notified the customer', async () => {
    const { body } = await api('GET', `/api/products/${product.id}`);
    assert.equal(body.stock, 2);
    await eventually(async () => {
      const { body: n } = await api('GET', `/api/notifications?orderId=${cancelledOrder.id}`);
      assert.ok(n.data.some((x) => x.eventType === 'order.cancelled' && x.to === 'hafiz@example.com'));
    });
  });

  if (process.env.EVENT_BUS === 'amqp') {
    console.log('  - skipping redelivery check (needs the dev broker\'s /events endpoint)');
    return;
  }
  await step('redelivered order.created event is ignored (idempotent consumer)', async () => {
    const events = (await (await fetch(`${BROKER}/events`)).json()).data;
    const original = events.find((e) => e.routingKey === 'order.created' && e.message.data.orderId === confirmedOrder.id);
    assert.ok(original, 'original order.created event not found in broker history');
    await fetch(`${BROKER}/publish`, { method: 'POST', body: JSON.stringify({ routingKey: 'order.created', message: original.message }) });
    await new Promise((r) => setTimeout(r, 1000));
    const { body } = await api('GET', `/api/products/${product.id}`);
    assert.equal(body.stock, 2, 'stock must not be decremented twice');
    const { body: n } = await api('GET', `/api/notifications?orderId=${confirmedOrder.id}`);
    assert.equal(n.data.length, 2, 'no duplicate notification');
  });
}

let failed = false;
try {
  await main();
} catch {
  failed = true;
} finally {
  if (manageStack) execFileSync(`${ROOT}scripts/stop.sh`, { stdio: 'ignore' });
}
const passed = results.filter((r) => r.ok).length;
console.log(`\n${failed ? '\x1b[31mFAILED' : '\x1b[32mPASSED'}\x1b[0m ${passed}/${results.length} end-to-end checks`);
process.exit(failed ? 1 : 0);
