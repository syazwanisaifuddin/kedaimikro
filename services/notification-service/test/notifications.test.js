import { test } from 'node:test';
import assert from 'node:assert/strict';
import { MemoryBus } from '../src/bus/memory.js';
import { topicMatches } from '../src/bus/topic.js';
import { createApp } from '../src/app.js';
import { createLogger } from '../src/logger.js';
import { NotificationStore, SUBSCRIBED_EVENTS, buildNotification, createEventHandler } from '../src/notifications.js';

const logger = createLogger('test', { silent: true });
const event = (type, data, id = crypto.randomUUID()) => ({ id, type, data, correlationId: 'corr-1', source: 'order-service', occurredAt: new Date().toISOString() });
const customer = { name: 'Aisyah', email: 'aisyah@example.com' };

test('builds a confirmation email with formatted ringgit amount', () => {
  const n = buildNotification(event('order.confirmed', { orderId: 'abcdef12-3456', customer, totalCents: 7280, currency: 'MYR' }));
  assert.equal(n.to, 'aisyah@example.com');
  assert.equal(n.subject, 'Order #ABCDEF12 confirmed');
  assert.match(n.body, /RM 72\.80/);
  assert.equal(n.correlationId, 'corr-1');
});

test('cancellation email includes the reason', () => {
  const n = buildNotification(event('order.cancelled', { orderId: 'o1', customer, totalCents: 100, reason: 'Out of stock' }));
  assert.match(n.body, /Reason: Out of stock/);
});

test('ignores event types it does not handle', () => {
  assert.equal(buildNotification(event('stock.reserved', { orderId: 'o1' })), null);
});

test('consumer is idempotent: redelivered events are stored once', async () => {
  const store = new NotificationStore();
  const bus = new MemoryBus();
  await bus.subscribe('notification-service', SUBSCRIBED_EVENTS, createEventHandler(store, logger));
  const e = event('order.created', { orderId: 'o1', customer, totalCents: 1890 });
  await bus.publish(e);
  await bus.publish(e);
  await bus.publish(event('stock.failed', { orderId: 'o1' }));
  assert.equal(store.items.length, 1);
});

test('store keeps only the latest N, newest first', () => {
  const store = new NotificationStore({ capacity: 3 });
  for (let i = 1; i <= 5; i++) store.add({ id: `n${i}`, orderId: `o${i}` });
  assert.deepEqual(store.list({ limit: 10 }).map((n) => n.id), ['n5', 'n4', 'n3']);
  assert.deepEqual(store.list({ orderId: 'o4' }).map((n) => n.id), ['n4']);
});

test('topic matching', () => {
  assert.ok(topicMatches('order.*', 'order.created'));
  assert.ok(!topicMatches('order.*', 'stock.failed'));
});

test('HTTP API exposes health and notifications', async (t) => {
  const store = new NotificationStore();
  store.add(buildNotification(event('order.created', { orderId: 'o1', customer, totalCents: 1890 })));
  const server = createApp({ store, logger });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  t.after(() => server.close());
  const base = `http://127.0.0.1:${server.address().port}`;

  const health = await fetch(`${base}/health`);
  assert.equal(health.status, 200);
  assert.equal((await health.json()).status, 'ok');

  const res = await fetch(`${base}/notifications?limit=5`, { headers: { 'X-Correlation-Id': 'abc' } });
  assert.equal(res.headers.get('x-correlation-id'), 'abc');
  const body = await res.json();
  assert.equal(body.data.length, 1);
  assert.equal(body.data[0].eventType, 'order.created');

  assert.equal((await fetch(`${base}/nope`)).status, 404);
});
