// KedaiMikro dev broker: HTTP facade over Broker (see broker.js).
//   PUT  /queues/:name              { bindings: ["order.created"] }
//   POST /publish                   { routingKey, message }
//   GET  /queues/:name/messages     ?max=10&waitMs=5000  (long-poll)
//   POST /queues/:name/ack | /nack  { deliveryTag }
//   GET  /queues  GET /events  GET /dead-letters  GET /health
import http from 'node:http';
import { pathToFileURL } from 'node:url';
import { Broker } from './broker.js';

const log = (level, msg, extra = {}) =>
  process.stdout.write(JSON.stringify({ ts: new Date().toISOString(), level, service: 'dev-broker', msg, ...extra }) + '\n');

export function createServer(broker = new Broker()) {
  const sweeper = setInterval(() => broker.sweep(), 1000);
  sweeper.unref();

  const server = http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://localhost');
    const send = (status, body) => {
      res.writeHead(status, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify(body));
    };
    try {
      const body = ['POST', 'PUT'].includes(req.method) ? await readJson(req) : {};
      const parts = url.pathname.split('/').filter(Boolean).map(decodeURIComponent);

      if (req.method === 'GET' && url.pathname === '/health') return send(200, { status: 'ok', service: 'dev-broker' });
      if (req.method === 'GET' && url.pathname === '/queues') return send(200, { data: broker.stats() });
      if (req.method === 'GET' && url.pathname === '/events') return send(200, { data: broker.history.slice().reverse() });
      if (req.method === 'GET' && url.pathname === '/dead-letters') return send(200, { data: broker.deadLetters });
      if (req.method === 'POST' && url.pathname === '/publish') {
        if (typeof body.routingKey !== 'string' || typeof body.message !== 'object') return send(422, { error: 'routingKey and message are required' });
        const routedTo = broker.publish(body.routingKey, body.message);
        log('info', 'published', { routingKey: body.routingKey, eventId: body.message.id, correlationId: body.message.correlationId, routedTo });
        return send(202, { routedTo });
      }
      if (parts[0] === 'queues' && parts.length === 2 && req.method === 'PUT') {
        broker.declare(parts[1], Array.isArray(body.bindings) ? body.bindings : []);
        log('info', 'queue declared', { queue: parts[1], bindings: body.bindings });
        return send(200, { queue: parts[1] });
      }
      if (parts[0] === 'queues' && parts[2] === 'messages' && req.method === 'GET') {
        const max = Math.min(100, Number(url.searchParams.get('max') ?? 10));
        const waitMs = Math.min(30_000, Number(url.searchParams.get('waitMs') ?? 0));
        const messages = await broker.fetch(parts[1], { max, waitMs });
        return send(200, { messages });
      }
      if (parts[0] === 'queues' && ['ack', 'nack'].includes(parts[2]) && req.method === 'POST') {
        const ok = broker[parts[2]](parts[1], body.deliveryTag);
        return send(ok ? 200 : 404, { ok });
      }
      send(404, { error: 'not_found' });
    } catch (err) {
      send(err.status ?? 400, { error: err.message });
    }
  });
  server.on('close', () => { clearInterval(sweeper); broker.close(); });
  return server;
}

function readJson(req) {
  return new Promise((resolve, reject) => {
    let data = '';
    req.on('data', (chunk) => (data += chunk));
    req.on('end', () => {
      try { resolve(data ? JSON.parse(data) : {}); } catch { reject(new Error('invalid JSON')); }
    });
    req.on('error', reject);
  });
}

if (import.meta.url === pathToFileURL(process.argv[1]).href) {
  const port = Number(process.env.PORT ?? 8090);
  const server = createServer();
  server.listen(port, '127.0.0.1', () => log('info', `dev broker listening on http://127.0.0.1:${port}`));
  for (const sig of ['SIGINT', 'SIGTERM']) process.on(sig, () => server.close(() => process.exit(0)));
}
