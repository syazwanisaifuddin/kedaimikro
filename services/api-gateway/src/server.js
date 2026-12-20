import { loadConfig } from './config.js';
import { createGateway } from './app.js';

const config = loadConfig();
const logger = {
  info: (msg, extra = {}) => !config.logSilent && process.stdout.write(JSON.stringify({ ts: new Date().toISOString(), level: 'info', service: 'api-gateway', msg, ...extra }) + '\n'),
  error: (msg, extra = {}) => process.stdout.write(JSON.stringify({ ts: new Date().toISOString(), level: 'error', service: 'api-gateway', msg, ...extra }) + '\n'),
};

const server = createGateway(config, logger);
server.listen(config.port, config.host, () => logger.info(`api-gateway listening on http://${config.host}:${config.port}`, { upstreams: config.upstreams }));

for (const sig of ['SIGINT', 'SIGTERM']) process.on(sig, () => server.close(() => process.exit(0)));
