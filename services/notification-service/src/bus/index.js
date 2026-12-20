import { HttpBus } from './http.js';
import { AmqpBus } from './amqp.js';
import { MemoryBus } from './memory.js';

/** EVENT_BUS = amqp | http | memory — mirrors EventBusFactory in the PHP services. */
export function createBus(env, logger) {
  switch (env.EVENT_BUS ?? 'http') {
    case 'amqp': return new AmqpBus(env.AMQP_URL ?? 'amqp://guest:guest@localhost:5672', logger);
    case 'http': return new HttpBus(env.DEV_BROKER_URL ?? 'http://127.0.0.1:8090', logger);
    case 'memory': return new MemoryBus();
    default: throw new Error(`Unknown EVENT_BUS ${env.EVENT_BUS}`);
  }
}
