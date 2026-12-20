import { test } from 'node:test';
import assert from 'node:assert/strict';
import { Broker, topicMatches } from '../broker.js';

test('topic matching follows AMQP rules', () => {
  assert.ok(topicMatches('order.created', 'order.created'));
  assert.ok(topicMatches('order.*', 'order.confirmed'));
  assert.ok(!topicMatches('order.*', 'order.item.added'));
  assert.ok(topicMatches('order.#', 'order.item.added'));
  assert.ok(topicMatches('#', 'anything.at.all'));
  assert.ok(!topicMatches('stock.*', 'order.created'));
});

test('routes to bound queues only, and acks remove messages', async () => {
  const b = new Broker();
  b.declare('orders', ['stock.*']);
  b.declare('notify', ['order.*']);
  assert.deepEqual(b.publish('order.created', { id: '1' }), ['notify']);
  const [d] = await b.fetch('notify', { max: 10 });
  assert.equal(d.message.id, '1');
  assert.ok(b.ack('notify', d.deliveryTag));
  assert.deepEqual(await b.fetch('notify'), []);
});

test('long-poll resolves when a message arrives', async () => {
  const b = new Broker();
  b.declare('q', ['x']);
  const pending = b.fetch('q', { waitMs: 1000 });
  b.publish('x', { id: 'late' });
  const [d] = await pending;
  assert.equal(d.message.id, 'late');
});

test('nack and visibility timeout cause redelivery, then dead-lettering', async () => {
  const b = new Broker({ visibilityTimeoutMs: 0, maxDeliveries: 2 });
  b.declare('q', ['x']);
  b.publish('x', { id: 'm' });
  const [first] = await b.fetch('q');
  b.nack('q', first.deliveryTag);
  const [second] = await b.fetch('q');
  assert.equal(second.redelivered, true);
  b.sweep(Date.now() + 1); // consumer "crashed" without acking
  assert.equal(b.deadLetters.length, 1);
});
