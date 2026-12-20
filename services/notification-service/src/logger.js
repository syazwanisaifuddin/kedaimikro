// Structured JSON logs (one object per line), same shape as the PHP services.
const LEVELS = { debug: 0, info: 1, warn: 2, error: 3 };

export function createLogger(service, { level = process.env.LOG_LEVEL ?? 'info', silent = process.env.LOG_SILENT === '1', stream = process.stdout } = {}) {
  const min = LEVELS[level] ?? 1;
  const write = (lvl) => (msg, extra = {}) => {
    if (silent || LEVELS[lvl] < min) return;
    stream.write(JSON.stringify({ ts: new Date().toISOString(), level: lvl, service, correlationId: extra.correlationId ?? null, msg, ...extra }) + '\n');
  };
  return { debug: write('debug'), info: write('info'), warn: write('warn'), error: write('error') };
}
