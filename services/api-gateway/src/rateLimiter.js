// Fixed-window rate limiter keyed by client (IP). In-memory: fine for a single gateway instance;
// a multi-instance deployment would back this with Redis.
export class RateLimiter {
  constructor({ limit, windowMs }, now = () => Date.now()) {
    this.limit = limit;
    this.windowMs = windowMs;
    this.now = now;
    this.windows = new Map();
  }

  hit(key) {
    const now = this.now();
    let w = this.windows.get(key);
    if (!w || now >= w.resetAt) {
      w = { count: 0, resetAt: now + this.windowMs };
      this.windows.set(key, w);
    }
    w.count++;
    if (this.windows.size > 10_000) this.#evict(now);
    return {
      allowed: w.count <= this.limit,
      limit: this.limit,
      remaining: Math.max(0, this.limit - w.count),
      resetSeconds: Math.ceil((w.resetAt - now) / 1000),
    };
  }

  #evict(now) {
    for (const [key, w] of this.windows) if (now >= w.resetAt) this.windows.delete(key);
  }
}
