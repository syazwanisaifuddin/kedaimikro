// RabbitMQ adapter (docker-compose). Same topology as the PHP AmqpEventBus.
const EXCHANGE = 'kedaimikro.events';
const DLX = 'kedaimikro.dlx';

export class AmqpBus {
  constructor(url, logger) { this.url = url; this.logger = logger; }

  async #channel() {
    if (this.channel) return this.channel;
    const amqp = await import('amqplib'); // loaded lazily so local/test mode needs no broker library
    for (let attempt = 1; ; attempt++) {
      try {
        this.connection = await amqp.connect(this.url);
        break;
      } catch (err) {
        if (attempt >= 30) throw err;
        this.logger.warn('RabbitMQ not ready, retrying', { attempt });
        await new Promise((r) => setTimeout(r, 1000));
      }
    }
    this.channel = await this.connection.createChannel();
    await this.channel.assertExchange(EXCHANGE, 'topic', { durable: true });
    await this.channel.assertExchange(DLX, 'fanout', { durable: true });
    await this.channel.assertQueue('kedaimikro.dead-letters', { durable: true });
    await this.channel.bindQueue('kedaimikro.dead-letters', DLX, '');
    await this.channel.prefetch(10);
    return this.channel;
  }

  async publish(event) {
    const ch = await this.#channel();
    ch.publish(EXCHANGE, event.type, Buffer.from(JSON.stringify(event)), {
      contentType: 'application/json', persistent: true, messageId: event.id, correlationId: event.correlationId, type: event.type,
    });
  }

  async subscribe(queue, keys, handler) {
    const ch = await this.#channel();
    await ch.assertQueue(queue, { durable: true, deadLetterExchange: DLX });
    for (const key of keys) await ch.bindQueue(queue, EXCHANGE, key);
    await ch.consume(queue, async (msg) => {
      if (!msg) return;
      let event;
      try {
        event = JSON.parse(msg.content.toString());
        await handler(event);
        ch.ack(msg);
      } catch (err) {
        const requeue = !msg.fields.redelivered;
        this.logger.error('Handler failed', { eventId: event?.id, requeue, error: err.message, correlationId: event?.correlationId });
        ch.nack(msg, false, requeue);
      }
    });
  }

  async consume() {} // amqplib pushes messages; nothing to poll

  async close() {
    await this.channel?.close().catch(() => {});
    await this.connection?.close().catch(() => {});
  }
}
