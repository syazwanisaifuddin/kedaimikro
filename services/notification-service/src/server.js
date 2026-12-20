import { createApp } from './app.js';
import { createBus } from './bus/index.js';
import { createLogger } from './logger.js';
import { NotificationStore, SUBSCRIBED_EVENTS, createEventHandler } from './notifications.js';

const QUEUE = 'notification-service';
const logger = createLogger('notification-service');
const store = new NotificationStore({ capacity: Number(process.env.NOTIFICATION_CAPACITY ?? 50) });
const bus = createBus(process.env, logger);
const port = Number(process.env.PORT ?? 8083);
const host = process.env.HOST ?? '127.0.0.1';

const server = createApp({ store, logger });
server.listen(port, host, () => logger.info(`listening on http://${host}:${port}`));

await bus.subscribe(QUEUE, SUBSCRIBED_EVENTS, createEventHandler(store, logger));
logger.info('consumer started', { queue: QUEUE, bindings: SUBSCRIBED_EVENTS });
bus.consume();

for (const sig of ['SIGINT', 'SIGTERM']) {
  process.on(sig, async () => {
    await bus.close();
    server.close(() => process.exit(0));
    setTimeout(() => process.exit(0), 2000).unref();
  });
}
