import http from 'node:http';
import { readFile } from 'node:fs/promises';
import { randomUUID } from 'node:crypto';

const SPEC = new URL('../openapi.yaml', import.meta.url);

export function createApp({ store, logger }) {
  return http.createServer(async (req, res) => {
    const started = process.hrtime.bigint();
    const correlationId = req.headers['x-correlation-id'] ?? req.headers['x-request-id'] ?? randomUUID();
    const url = new URL(req.url, 'http://localhost');
    const send = (status, body, type = 'application/json') => {
      res.writeHead(status, { 'Content-Type': type, 'X-Correlation-Id': correlationId });
      res.end(type === 'application/json' ? JSON.stringify(body) : body);
      logger.info('http_request', { method: req.method, path: url.pathname, status, durationMs: Number(process.hrtime.bigint() - started) / 1e6, correlationId });
    };

    if (req.method === 'GET' && url.pathname === '/health') {
      return send(200, { status: 'ok', service: 'notification-service', checks: { store: 'ok' }, stored: store.items.length });
    }
    if (req.method === 'GET' && url.pathname === '/notifications') {
      const limit = Number.parseInt(url.searchParams.get('limit') ?? '20', 10) || 20;
      return send(200, { data: store.list({ limit, orderId: url.searchParams.get('orderId') ?? undefined }) });
    }
    if (req.method === 'GET' && url.pathname === '/openapi.yaml') {
      return send(200, await readFile(SPEC, 'utf8'), 'application/yaml');
    }
    send(404, { error: 'not_found', message: 'Route not found.' });
  });
}
