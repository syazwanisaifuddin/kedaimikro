// Turns order events into customer notifications and keeps the most recent ones.
const money = (cents, currency = 'MYR') => `${currency === 'MYR' ? 'RM' : currency} ${(cents / 100).toFixed(2)}`;
const shortId = (id) => `#${String(id).slice(0, 8).toUpperCase()}`;

const TEMPLATES = {
  'order.created': (d) => ({
    subject: `We received your order ${shortId(d.orderId)}`,
    body: `Hi ${d.customer?.name ?? 'there'}, thanks for your order of ${money(d.totalCents, d.currency)}. We're checking stock now.`,
  }),
  'order.confirmed': (d) => ({
    subject: `Order ${shortId(d.orderId)} confirmed`,
    body: `Good news ${d.customer?.name ?? ''}! Your order (${money(d.totalCents, d.currency)}) is confirmed and will be packed soon.`.replace(' !', '!'),
  }),
  'order.cancelled': (d) => ({
    subject: `Order ${shortId(d.orderId)} cancelled`,
    body: `Sorry ${d.customer?.name ?? ''}, we couldn't fulfil your order. Reason: ${d.reason ?? 'unknown'}. You have not been charged.`,
  }),
};

export const SUBSCRIBED_EVENTS = Object.keys(TEMPLATES);

export function buildNotification(event) {
  const template = TEMPLATES[event.type];
  if (!template) return null;
  const { subject, body } = template(event.data ?? {});
  return {
    id: event.id,
    channel: 'email',
    to: event.data?.customer?.email ?? null,
    subject,
    body,
    orderId: event.data?.orderId ?? null,
    eventType: event.type,
    correlationId: event.correlationId ?? null,
    sentAt: new Date().toISOString(),
  };
}

/**
 * Ring buffer of the latest notifications + an idempotency set of processed event ids,
 * so a redelivered event never produces a second email.
 */
export class NotificationStore {
  constructor({ capacity = 50, rememberIds = 5000 } = {}) {
    this.capacity = capacity;
    this.rememberIds = rememberIds;
    this.items = [];
    this.seen = new Set();
  }

  /** @returns {boolean} true if stored, false if it was a duplicate */
  add(notification) {
    if (this.seen.has(notification.id)) return false;
    this.seen.add(notification.id);
    if (this.seen.size > this.rememberIds) this.seen.delete(this.seen.values().next().value);
    this.items.unshift(notification);
    if (this.items.length > this.capacity) this.items.pop();
    return true;
  }

  list({ limit = 20, orderId } = {}) {
    const filtered = orderId ? this.items.filter((n) => n.orderId === orderId) : this.items;
    return filtered.slice(0, Math.max(1, Math.min(limit, this.capacity)));
  }
}

export function createEventHandler(store, logger) {
  return async (event) => {
    const notification = buildNotification(event);
    if (!notification) return;
    if (!store.add(notification)) {
      logger.info('Duplicate event ignored', { eventId: event.id, correlationId: event.correlationId });
      return;
    }
    // A real implementation would call an email/SMS/WhatsApp provider here.
    logger.info('notification sent', { channel: notification.channel, to: notification.to, subject: notification.subject, orderId: notification.orderId, correlationId: event.correlationId });
  };
}
