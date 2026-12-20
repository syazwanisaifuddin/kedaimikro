import http from 'node:http';
import { readFile } from 'node:fs/promises';
import { extname, join, normalize } from 'node:path';
import { randomUUID } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { sign, verify } from './jwt.js';
import { RateLimiter } from './rateLimiter.js';

const PUBLIC_DIR = fileURLToPath(new URL('../public/', import.meta.url));
const SPEC = fileURLToPath(new URL('../openapi.yaml', import.meta.url));
const MIME = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.svg': 'image/svg+xml', '.png': 'image/png', '.ico': 'image/x-icon' };

// Route table: public prefix → [upstream key, upstream path prefix]
const ROUTES = [
  ['/api/products', 'products', '/products'],
  ['/api/orders', 'orders', '/orders'],
  ['/api/notifications', 'notifications', '/notifications'],
];

const HOP_BY_HOP = new Set(['connection', 'keep-alive', 'transfer-encoding', 'upgrade', 'host', 'content-length', 'authorization']);

export function createGateway(config, logger) {
  const limiter = new RateLimiter(config.rateLimit);

  return http.createServer(async (req, res) => {
    const started = process.hrtime.bigint();
    const incoming = req.headers['x-request-id'];
    const requestId = typeof incoming === 'string' && /^[\w.:-]{1,100}$/.test(incoming) ? incoming : randomUUID();
    const url = new URL(req.url, 'http://gateway');
    let upstream = null;
    delete req.headers['x-client-id']; // only the gateway may set this, after verifying the token

    res.setHeader('X-Request-Id', requestId);
    res.setHeader('X-Content-Type-Options', 'nosniff');
    res.setHeader('Referrer-Policy', 'no-referrer');
    res.on('finish', () => {
      logger.info('http_request', {
        correlationId: requestId, method: req.method, path: url.pathname, status: res.statusCode, upstream,
        durationMs: Math.round(Number(process.hrtime.bigint() - started) / 1e4) / 100,
      });
    });

    const json = (status, body, headers = {}) => {
      res.writeHead(status, { 'Content-Type': 'application/json', ...headers });
      res.end(JSON.stringify(body));
    };

    try {
      if (url.pathname === '/health') return json(...(await aggregateHealth(config, requestId)));
      if (url.pathname === '/openapi.yaml') return sendFile(res, SPEC, 'application/yaml');

      // Rate limiting applies to the API surface (not static assets)
      if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/auth/')) {
        const rl = limiter.hit(clientIp(req));
        res.setHeader('X-RateLimit-Limit', rl.limit);
        res.setHeader('X-RateLimit-Remaining', rl.remaining);
        res.setHeader('X-RateLimit-Reset', rl.resetSeconds);
        if (!rl.allowed) {
          return json(429, { error: 'rate_limited', message: 'Too many requests, slow down.' }, { 'Retry-After': rl.resetSeconds });
        }
      }

      if (url.pathname === '/auth/token' && req.method === 'POST') {
        const body = await readJson(req).catch(() => ({}));
        if (!body.clientId || config.clients[body.clientId] === undefined || config.clients[body.clientId] !== body.clientSecret) {
          return json(401, { error: 'invalid_client', message: 'Unknown client or wrong secret.' });
        }
        const accessToken = sign({ sub: body.clientId, scope: 'orders:write products:write' }, config.jwtSecret, config.tokenTtlSeconds);
        return json(200, { accessToken, tokenType: 'Bearer', expiresIn: config.tokenTtlSeconds });
      }

      const route = ROUTES.find(([prefix]) => url.pathname === prefix || url.pathname.startsWith(prefix + '/'));
      if (route) {
        const [prefix, key, upstreamPrefix] = route;
        upstream = key;
        // Reads are public; anything that changes state needs a valid bearer token.
        if (!['GET', 'HEAD', 'OPTIONS'].includes(req.method)) {
          const token = (req.headers.authorization ?? '').replace(/^Bearer\s+/i, '');
          const claims = token ? verify(token, config.jwtSecret) : null;
          if (!claims) {
            return json(401, { error: 'unauthorized', message: 'A valid Bearer token is required. POST /auth/token first.' }, { 'WWW-Authenticate': 'Bearer' });
          }
          req.headers['x-client-id'] = claims.sub;
        }
        const target = config.upstreams[key] + upstreamPrefix + url.pathname.slice(prefix.length) + url.search;
        return await proxy(req, res, target, requestId, config.upstreamTimeoutMs);
      }

      if (req.method === 'GET') return serveStatic(res, url.pathname);
      json(404, { error: 'not_found', message: 'Route not found.' });
    } catch (err) {
      logger.error('gateway error', { correlationId: requestId, error: err.message });
      if (!res.headersSent) json(500, { error: 'internal_error', message: 'Gateway error.' });
    }
  });
}

async function proxy(req, res, target, requestId, timeoutMs) {
  const headers = {};
  for (const [k, v] of Object.entries(req.headers)) if (!HOP_BY_HOP.has(k)) headers[k] = v;
  headers['x-request-id'] = requestId;
  headers['x-correlation-id'] = requestId;
  headers['x-forwarded-for'] = clientIp(req);

  const body = ['GET', 'HEAD'].includes(req.method) ? undefined : await readBody(req);
  let upstreamRes;
  try {
    upstreamRes = await fetch(target, { method: req.method, headers, body, signal: AbortSignal.timeout(timeoutMs) });
  } catch (err) {
    const timeout = err.name === 'TimeoutError';
    res.writeHead(timeout ? 504 : 502, { 'Content-Type': 'application/json' });
    return res.end(JSON.stringify({ error: timeout ? 'gateway_timeout' : 'bad_gateway', message: 'Upstream service unavailable.' }));
  }
  const out = {};
  for (const [k, v] of upstreamRes.headers) if (!['content-encoding', 'content-length', 'transfer-encoding', 'connection'].includes(k)) out[k] = v;
  res.writeHead(upstreamRes.status, out);
  res.end(Buffer.from(await upstreamRes.arrayBuffer()));
}

async function aggregateHealth(config, requestId) {
  const entries = await Promise.all(Object.entries(config.upstreams).map(async ([name, base]) => {
    try {
      const r = await fetch(`${base}/health`, { headers: { 'x-request-id': requestId }, signal: AbortSignal.timeout(2000) });
      return [name, r.ok ? 'up' : 'down'];
    } catch {
      return [name, 'down'];
    }
  }));
  const services = Object.fromEntries(entries);
  const healthy = Object.values(services).every((s) => s === 'up');
  return [healthy ? 200 : 503, { status: healthy ? 'ok' : 'degraded', service: 'api-gateway', services }];
}

async function serveStatic(res, pathname) {
  const rel = normalize(pathname === '/' ? '/index.html' : pathname).replace(/^(\.\.[/\\])+/, '');
  const file = join(PUBLIC_DIR, rel);
  if (!file.startsWith(PUBLIC_DIR)) {
    res.writeHead(403);
    return res.end();
  }
  return sendFile(res, file, MIME[extname(file)] ?? 'application/octet-stream');
}

async function sendFile(res, file, type) {
  try {
    const data = await readFile(file);
    res.writeHead(200, { 'Content-Type': type, 'Cache-Control': 'no-cache' });
    res.end(data);
  } catch {
    res.writeHead(404, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ error: 'not_found', message: 'Route not found.' }));
  }
}

function clientIp(req) {
  return req.socket.remoteAddress ?? 'unknown';
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    let size = 0;
    req.on('data', (c) => {
      size += c.length;
      if (size > 1_000_000) { reject(new Error('Body too large')); req.destroy(); }
      chunks.push(c);
    });
    req.on('end', () => resolve(Buffer.concat(chunks)));
    req.on('error', reject);
  });
}

async function readJson(req) {
  const raw = await readBody(req);
  return raw.length ? JSON.parse(raw.toString()) : {};
}
