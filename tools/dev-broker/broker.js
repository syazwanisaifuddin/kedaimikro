// In-memory topic broker with at-least-once delivery semantics:
//  - queues are bound to routing-key patterns ("order.*", "stock.#")
//  - delivered messages stay "unacked" until acked; unacked messages are
//    redelivered after a visibility timeout or an explicit nack
//  - after MAX_DELIVERIES failed attempts a message is dead-lettered
import { randomUUID } from 'node:crypto';

export function topicMatches(pattern, routingKey) {
  const p = pattern.split('.');
  const w = routingKey.split('.');
  const match = (i, j) => {
    if (i === p.length) return j === w.length;
    if (p[i] === '#') {
      for (let k = j; k <= w.length; k++) if (match(i + 1, k)) return true;
      return false;
    }
    if (j === w.length) return false;
    return (p[i] === '*' || p[i] === w[j]) && match(i + 1, j + 1);
  };
  return match(0, 0);
}

export class Broker {
  constructor({ visibilityTimeoutMs = 30_000, maxDeliveries = 5, historySize = 200 } = {}) {
    this.visibilityTimeoutMs = visibilityTimeoutMs;
    this.maxDeliveries = maxDeliveries;
    this.historySize = historySize;
    this.queues = new Map();
    this.history = [];
    this.deadLetters = [];
  }

  declare(name, bindings = []) {
    let q = this.queues.get(name);
    if (!q) {
      q = { name, bindings: new Set(), ready: [], unacked: new Map(), waiters: [], stats: { published: 0, acked: 0, redelivered: 0 } };
      this.queues.set(name, q);
    }
    for (const b of bindings) q.bindings.add(b);
    return q;
  }

  publish(routingKey, message) {
    this.history.push({ routingKey, message, at: new Date().toISOString() });
    if (this.history.length > this.historySize) this.history.shift();
    const routedTo = [];
    for (const q of this.queues.values()) {
      if ([...q.bindings].some((b) => topicMatches(b, routingKey))) {
        q.ready.push({ message, deliveries: 0 });
        q.stats.published++;
        routedTo.push(q.name);
        this.#wake(q);
      }
    }
    return routedTo;
  }

  /** Resolves with up to `max` deliveries, waiting at most `waitMs` for the first one. */
  fetch(name, { max = 10, waitMs = 0 } = {}) {
    const q = this.queues.get(name);
    if (!q) return Promise.reject(Object.assign(new Error(`Queue ${name} not declared`), { status: 404 }));
    if (q.ready.length > 0 || waitMs <= 0) return Promise.resolve(this.#take(q, max));
    return new Promise((resolve) => {
      const waiter = { max, resolve };
      waiter.timer = setTimeout(() => {
        q.waiters = q.waiters.filter((w) => w !== waiter);
        resolve([]);
      }, waitMs);
      q.waiters.push(waiter);
    });
  }

  ack(name, deliveryTag) {
    const q = this.queues.get(name);
    if (!q || !q.unacked.delete(deliveryTag)) return false;
    q.stats.acked++;
    return true;
  }

  nack(name, deliveryTag) {
    const q = this.queues.get(name);
    const entry = q?.unacked.get(deliveryTag);
    if (!entry) return false;
    q.unacked.delete(deliveryTag);
    this.#requeue(q, entry);
    return true;
  }

  /** Redeliver messages whose consumer never acked them (crashed worker, timeout). */
  sweep(now = Date.now()) {
    for (const q of this.queues.values()) {
      for (const [tag, entry] of q.unacked) {
        if (entry.deadline <= now) {
          q.unacked.delete(tag);
          this.#requeue(q, entry);
        }
      }
    }
  }

  stats() {
    return [...this.queues.values()].map((q) => ({
      name: q.name,
      bindings: [...q.bindings],
      ready: q.ready.length,
      unacked: q.unacked.size,
      consumersWaiting: q.waiters.length,
      ...q.stats,
    }));
  }

  close() {
    for (const q of this.queues.values()) for (const w of q.waiters) { clearTimeout(w.timer); w.resolve([]); }
  }

  #requeue(q, entry) {
    if (entry.deliveries >= this.maxDeliveries) {
      this.deadLetters.push({ queue: q.name, message: entry.message, deliveries: entry.deliveries });
      return;
    }
    q.stats.redelivered++;
    q.ready.unshift({ message: entry.message, deliveries: entry.deliveries });
    this.#wake(q);
  }

  #take(q, max) {
    const out = [];
    while (out.length < max && q.ready.length > 0) {
      const entry = q.ready.shift();
      entry.deliveries++;
      const deliveryTag = randomUUID();
      q.unacked.set(deliveryTag, { ...entry, deadline: Date.now() + this.visibilityTimeoutMs });
      out.push({ deliveryTag, redelivered: entry.deliveries > 1, message: entry.message });
    }
    return out;
  }

  #wake(q) {
    while (q.waiters.length > 0 && q.ready.length > 0) {
      const waiter = q.waiters.shift();
      clearTimeout(waiter.timer);
      waiter.resolve(this.#take(q, waiter.max));
    }
  }
}
