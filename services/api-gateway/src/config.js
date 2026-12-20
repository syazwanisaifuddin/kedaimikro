export function loadConfig(env = process.env) {
  return {
    port: Number(env.PORT ?? 8080),
    host: env.HOST ?? '127.0.0.1',
    upstreams: {
      products: env.PRODUCT_SERVICE_URL ?? 'http://127.0.0.1:8081',
      orders: env.ORDER_SERVICE_URL ?? 'http://127.0.0.1:8082',
      notifications: env.NOTIFICATION_SERVICE_URL ?? 'http://127.0.0.1:8083',
    },
    jwtSecret: env.JWT_SECRET ?? 'dev-only-change-me-please-32-chars-min',
    tokenTtlSeconds: Number(env.TOKEN_TTL_SECONDS ?? 3600),
    // Demo client credentials (client-credentials style). In production these live in a secret store.
    clients: { [env.DEMO_CLIENT_ID ?? 'kedaimikro-web']: env.DEMO_CLIENT_SECRET ?? 'demo-secret' },
    rateLimit: { limit: Number(env.RATE_LIMIT_PER_MINUTE ?? 300), windowMs: 60_000 },
    upstreamTimeoutMs: Number(env.UPSTREAM_TIMEOUT_MS ?? 10_000),
    logSilent: env.LOG_SILENT === '1',
  };
}
