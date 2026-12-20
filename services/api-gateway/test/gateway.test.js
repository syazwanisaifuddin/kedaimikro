import { test, before, after } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import { createGateway } from '../src/app.js';
import { loadConfig } from '../src/config.js';
import { sign, verify } from '../src/jwt.js';
import { RateLimiter } from '../src/rateLimiter.js';

const silent = { info() {}, error() {} };
let upstream, gateway, base, seen;

const listen = (server) => new Promise((r) => server.listen(0, '127.0.0.1', () => r(`http://127.0.0.1:${server.address().port}`)));

before(async () => {
  // A fake upstream that echoes what the gateway forwarded.
  upstream = http.createServer((req, res) => {
    let body = '';
    req.on('data', (c) => (body += c));
    req.on('end', () => {
      seen = { method: req.method, url: req.url, headers: req.headers, body };
      res.writeHead(req.url === '/health' ? 200 : 201, { 'Content-Type': 'application/json' });
      res.end(JSON.stringify({ ok: true }));
    });
  });
  const upstreamUrl = await listen(upstream);
  const config = loadConfig({ PRODUCT_SERVICE_URL: upstreamUrl, ORDER_SERVICE_URL: upstreamUrl, NOTIFICATION_SERVICE_URL: upstreamUrl, RATE_LIMIT_PER_MINUTE: '1000' });
  gateway = createGateway(config, silent);
  base = await listen(gateway);
});

after(() => { gateway.close(); upstream.close(); });

async function token() {
  const res = await fetch(`${base}/auth/token`, { method: 'POST', body: JSON.stringify({ clientId: 'kedaimikro-web', clientSecret: 'demo-secret' }) });
  return (await res.json()).accessToken;
}

test('JWT sign/verify round-trip, tamper and expiry detection', () => {
  const t = sign({ sub: 'x' }, 'secret', 60);
  assert.equal(verify(t, 'secret').sub, 'x');
  assert.equal(verify(t, 'other-secret'), null);
  assert.equal(verify(t.slice(0, -2) + 'xx', 'secret'), null);
  assert.equal(verify(sign({ sub: 'x' }, 'secret', 60, 1000), 'secret', 2000), null);
});

test('rate limiter allows N per window then blocks', () => {
  let now = 0;
  const rl = new RateLimiter({ limit: 2, windowMs: 1000 }, () => now);
  assert.ok(rl.hit('ip').allowed);
  assert.ok(rl.hit('ip').allowed);
  assert.equal(rl.hit('ip').allowed, false);
  assert.ok(rl.hit('other-ip').allowed);
  now = 1000;
  assert.ok(rl.hit('ip').allowed, 'new window');
});

test('routes /api/products/* to product-service with request id propagated', async () => {
  const res = await fetch(`${base}/api/products/abc?x=1`, { headers: { 'X-Request-Id': 'req-123' } });
  assert.equal(res.status, 201);
  assert.equal(seen.url, '/products/abc?x=1');
  assert.equal(seen.headers['x-correlation-id'], 'req-123');
  assert.equal(res.headers.get('x-request-id'), 'req-123');
  assert.ok(res.headers.get('x-ratelimit-limit'));
});

test('generates a request id when missing', async () => {
  const res = await fetch(`${base}/api/orders`);
  assert.match(res.headers.get('x-request-id'), /^[0-9a-f-]{36}$/);
  assert.equal(seen.url, '/orders');
});

test('writes require a bearer token', async () => {
  const res = await fetch(`${base}/api/orders`, { method: 'POST', body: '{}' });
  assert.equal(res.status, 401);
  assert.equal((await res.json()).error, 'unauthorized');
});

test('authorized writes are forwarded with client id and body, auth header stripped', async () => {
  const res = await fetch(`${base}/api/orders`, {
    method: 'POST',
    headers: { Authorization: `Bearer ${await token()}`, 'Content-Type': 'application/json', 'X-Client-Id': 'spoofed' },
    body: JSON.stringify({ hello: 'world' }),
  });
  assert.equal(res.status, 201);
  assert.equal(seen.method, 'POST');
  assert.equal(seen.body, '{"hello":"world"}');
  assert.equal(seen.headers['x-client-id'], 'kedaimikro-web');
  assert.equal(seen.headers.authorization, undefined);
});

test('wrong client secret is rejected', async () => {
  const res = await fetch(`${base}/auth/token`, { method: 'POST', body: JSON.stringify({ clientId: 'kedaimikro-web', clientSecret: 'nope' }) });
  assert.equal(res.status, 401);
});

test('aggregated health reports upstreams', async () => {
  const res = await fetch(`${base}/health`);
  const body = await res.json();
  assert.equal(res.status, 200);
  assert.deepEqual(body.services, { products: 'up', orders: 'up', notifications: 'up' });
});

test('serves the web UI and blocks path traversal', async () => {
  const res = await fetch(`${base}/`);
  assert.equal(res.status, 200);
  assert.match(res.headers.get('content-type'), /text\/html/);
  const traversal = await fetch(`${base}/..%2f..%2fpackage.json`);
  assert.notEqual(traversal.status, 200);
});

test('returns 502 when an upstream is down', async () => {
  const config = loadConfig({ PRODUCT_SERVICE_URL: 'http://127.0.0.1:1' });
  const gw = createGateway(config, silent);
  const url = await listen(gw);
  const res = await fetch(`${url}/api/products`);
  assert.equal(res.status, 502);
  gw.close();
});

test('rate limit returns 429 with Retry-After', async () => {
  const gw = createGateway(loadConfig({ RATE_LIMIT_PER_MINUTE: '1', PRODUCT_SERVICE_URL: `http://127.0.0.1:${upstream.address().port}` }), silent);
  const url = await listen(gw);
  await fetch(`${url}/api/products`);
  const res = await fetch(`${url}/api/products`);
  assert.equal(res.status, 429);
  assert.ok(Number(res.headers.get('retry-after')) > 0);
  gw.close();
});
