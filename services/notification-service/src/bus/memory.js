// Synchronous in-process bus for tests.
import { topicMatches } from './topic.js';

export class MemoryBus {
  constructor() { this.subscriptions = []; this.published = []; }
  async publish(event) {
    this.published.push(event);
    for (const s of this.subscriptions) if (s.keys.some((k) => topicMatches(k, event.type))) await s.handler(event);
  }
  async subscribe(queue, keys, handler) { this.subscriptions.push({ queue, keys, handler }); }
  async consume() {}
  async close() {}
}
