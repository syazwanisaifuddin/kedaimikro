// Adapter for tools/dev-broker (local mode without Docker). Same contract as the PHP HttpEventBus.
export class HttpBus {
  constructor(brokerUrl, logger, { waitMs = 5000 } = {}) {
    this.url = brokerUrl.replace(/\/$/, '');
    this.logger = logger;
    this.waitMs = waitMs;
    this.handlers = new Map();
    this.stopped = false;
  }

  async #call(method, path, body) {
    const res = await fetch(this.url + path, {
      method,
      headers: { 'Content-Type': 'application/json' },
      body: body ? JSON.stringify(body) : undefined,
      signal: AbortSignal.timeout(this.waitMs + 5000),
    });
    if (!res.ok) throw new Error(`dev broker ${method} ${path} → ${res.status}`);
    return res.json();
  }

  publish(event) {
    return this.#call('POST', '/publish', { routingKey: event.type, message: event });
  }

  async subscribe(queue, keys, handler) {
    await this.#call('PUT', `/queues/${encodeURIComponent(queue)}`, { bindings: keys });
    this.handlers.set(queue, handler);
  }

  async consume() {
    while (!this.stopped) {
      for (const [queue, handler] of this.handlers) {
        let batch;
        try {
          batch = await this.#call('GET', `/queues/${encodeURIComponent(queue)}/messages?max=10&waitMs=${this.waitMs}`);
        } catch (err) {
          if (this.stopped) return;
          this.logger.warn('Broker unreachable, retrying', { error: err.message });
          await new Promise((r) => setTimeout(r, 1000));
          continue;
        }
        for (const { deliveryTag, message } of batch.messages) {
          try {
            await handler(message);
            await this.#call('POST', `/queues/${encodeURIComponent(queue)}/ack`, { deliveryTag });
          } catch (err) {
            this.logger.error('Handler failed, message will be redelivered', { eventId: message.id, error: err.message, correlationId: message.correlationId });
            await this.#call('POST', `/queues/${encodeURIComponent(queue)}/nack`, { deliveryTag }).catch(() => {});
          }
        }
      }
    }
  }

  async close() { this.stopped = true; }
}
