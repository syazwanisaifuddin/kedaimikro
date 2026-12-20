// KedaiMikro demo UI — vanilla JS, talks only to the API gateway.
const $ = (sel) => document.querySelector(sel);
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const money = (cents) => `RM ${(cents / 100).toFixed(2)}`;
const shortId = (id) => `#${id.slice(0, 8).toUpperCase()}`;
const timeAgo = (iso) => {
  const s = Math.max(0, Math.round((Date.now() - new Date(iso)) / 1000));
  return s < 5 ? 'just now' : s < 60 ? `${s}s ago` : s < 3600 ? `${Math.round(s / 60)}m ago` : new Date(iso).toLocaleString();
};

const state = { products: [], cart: new Map(), orders: [], notifications: [], selectedOrder: null, token: null, lastStock: new Map() };

async function token() {
  if (state.token) return state.token;
  const res = await fetch('/auth/token', { method: 'POST', body: JSON.stringify({ clientId: 'kedaimikro-web', clientSecret: 'demo-secret' }) });
  state.token = (await res.json()).accessToken;
  return state.token;
}

async function getJson(path) {
  const res = await fetch(path);
  if (!res.ok) throw new Error(`${path} → ${res.status}`);
  return res.json();
}

function toast(message, error = false) {
  const el = $('#toast');
  el.textContent = message;
  el.className = `toast show${error ? ' error' : ''}`;
  clearTimeout(toast.timer);
  toast.timer = setTimeout(() => (el.className = 'toast'), 3500);
}

// ---- health -------------------------------------------------------------------------------
async function refreshHealth() {
  let body = { services: {} };
  let gatewayUp = true;
  try { body = await (await fetch('/health')).json(); } catch { gatewayUp = false; }
  document.querySelectorAll('.pill').forEach((pill) => {
    const svc = pill.dataset.svc;
    const up = svc === 'gateway' ? gatewayUp : body.services?.[svc] === 'up';
    pill.className = `pill ${up ? 'up' : 'down'}`;
  });
}

// ---- products -----------------------------------------------------------------------------
function stockBadge(p) {
  const cls = p.stock === 0 ? 'out' : p.stock <= 5 ? 'low' : 'ok';
  const label = p.stock === 0 ? 'Out of stock' : `${p.stock} in stock`;
  const changed = state.lastStock.has(p.id) && state.lastStock.get(p.id) !== p.stock;
  return `<span class="stock ${cls}${changed ? ' flash' : ''}">${label}</span>`;
}

function renderProducts() {
  $('#products').innerHTML = state.products.map((p) => `
    <article class="card product">
      <div class="top">
        <div><div class="name">${esc(p.name)}</div><div class="sku">${esc(p.sku)}</div></div>
        ${stockBadge(p)}
      </div>
      <p class="desc">${esc(p.description)}</p>
      <div class="bottom">
        <span class="price">${money(p.priceCents)}</span>
        <button class="add" data-add="${esc(p.id)}">Add to cart</button>
      </div>
    </article>`).join('');
  state.products.forEach((p) => state.lastStock.set(p.id, p.stock));
}

async function refreshProducts() {
  state.products = (await getJson('/api/products')).data;
  renderProducts();
}

// ---- cart ---------------------------------------------------------------------------------
function renderCart() {
  const lines = [...state.cart.entries()].map(([id, qty]) => ({ product: state.products.find((p) => p.id === id), qty })).filter((l) => l.product);
  $('#cart').innerHTML = lines.length === 0 ? '<p class="empty">Cart is empty.</p>' : lines.map(({ product, qty }) => `
    <div class="cart-line">
      <span>${esc(product.name)}</span>
      <span class="qty"><button data-dec="${esc(product.id)}" aria-label="Decrease">−</button>${qty}<button data-inc="${esc(product.id)}" aria-label="Increase">+</button></span>
      <span class="amt">${money(product.priceCents * qty)}</span>
    </div>`).join('');
  $('#cart-total').textContent = money(lines.reduce((sum, l) => sum + l.product.priceCents * l.qty, 0));
  $('#place-order').disabled = lines.length === 0;
}

document.addEventListener('click', (e) => {
  const add = e.target.closest('[data-add]')?.dataset.add;
  const inc = e.target.closest('[data-inc]')?.dataset.inc;
  const dec = e.target.closest('[data-dec]')?.dataset.dec;
  const id = add ?? inc ?? dec;
  if (id) {
    const next = (state.cart.get(id) ?? 0) + (dec ? -1 : 1);
    next > 0 ? state.cart.set(id, next) : state.cart.delete(id);
    renderCart();
  }
  const row = e.target.closest('tr[data-order]');
  if (row) {
    state.selectedOrder = row.dataset.order;
    renderOrders();
    renderSaga();
  }
});

$('#place-order').addEventListener('click', async () => {
  const button = $('#place-order');
  button.disabled = true;
  try {
    const res = await fetch('/api/orders', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${await token()}` },
      body: JSON.stringify({
        customer: { name: $('#customer-name').value, email: $('#customer-email').value },
        items: [...state.cart.entries()].map(([productId, quantity]) => ({ productId, quantity })),
      }),
    });
    const body = await res.json();
    if (res.status === 401) state.token = null;
    if (!res.ok) {
      toast(body.errors ? Object.values(body.errors).join(' ') : body.message, true);
      return;
    }
    toast(`Order ${shortId(body.id)} accepted (202) — waiting for stock reservation…`);
    state.cart.clear();
    state.selectedOrder = body.id;
    renderCart();
    await refreshOrders();
  } catch (err) {
    toast(err.message, true);
  } finally {
    renderCart();
  }
});

// ---- orders -------------------------------------------------------------------------------
function renderOrders() {
  if (state.orders.length === 0) return;
  $('#orders').innerHTML = state.orders.map((o) => `
    <tr data-order="${esc(o.id)}" class="${o.id === state.selectedOrder ? 'selected' : ''}">
      <td><span class="id">${shortId(o.id)}</span></td>
      <td>${esc(o.customer.name)}<span class="sub">${esc(o.customer.email)}</span></td>
      <td>${o.items.map((i) => `${i.quantity}× ${esc(i.name)}`).join('<br>')}</td>
      <td class="num">${money(o.totalCents)}</td>
      <td><span class="status ${esc(o.status)}">${esc(o.status)}</span>${o.cancelReason ? `<span class="reason">${esc(o.cancelReason)}</span>` : ''}</td>
      <td><span class="sub">${timeAgo(o.createdAt)}</span></td>
    </tr>`).join('');
}

async function refreshOrders() {
  state.orders = (await getJson('/api/orders?limit=8')).data;
  if (!state.selectedOrder && state.orders[0]) state.selectedOrder = state.orders[0].id;
  renderOrders();
  renderSaga();
}

// ---- saga trace ---------------------------------------------------------------------------
function renderSaga() {
  const order = state.orders.find((o) => o.id === state.selectedOrder);
  if (!order) return;
  const notes = state.notifications.filter((n) => n.orderId === order.id);
  const finalType = order.status === 'CONFIRMED' ? 'order.confirmed' : 'order.cancelled';
  const notified = notes.some((n) => n.eventType === finalType);
  const pending = order.status === 'PENDING';
  const ok = order.status === 'CONFIRMED';

  const steps = [
    ['done', 'Order placed', 'order.created', 'order-service'],
    [pending ? 'wait' : ok ? 'done' : 'fail', pending ? 'Reserving stock…' : ok ? 'Stock reserved' : 'Stock check failed', pending ? 'awaiting product-service' : ok ? 'stock.reserved' : 'stock.failed', 'product-service'],
    [pending ? 'wait' : ok ? 'done' : 'fail', pending ? 'Awaiting outcome' : ok ? 'Order confirmed' : 'Order cancelled', pending ? '—' : finalType, 'order-service'],
    [notified ? 'done' : 'wait', notified ? 'Customer notified' : 'Notifying customer…', notified ? `email → ${order.customer.email}` : '—', 'notification-service'],
  ];
  $('#saga-order').textContent = shortId(order.id);
  $('#saga-steps').innerHTML = steps.map(([cls, title, evt, svc]) => `<li class="${cls}"><span class="svc">${svc}</span>${esc(title)}<span class="evt">${esc(evt)}</span></li>`).join('');
  const corr = notes[0]?.correlationId;
  $('#saga-corr').textContent = corr ? `correlation-id: ${corr}` : '';
}

// ---- notifications ------------------------------------------------------------------------
async function refreshNotifications() {
  state.notifications = (await getJson('/api/notifications?limit=20')).data;
  $('#notif-count').textContent = state.notifications.length;
  if (state.notifications.length === 0) return;
  $('#notifications').innerHTML = state.notifications.slice(0, 8).map((n) => `
    <li class="n">
      <div class="meta"><span class="tag ${esc(n.eventType)}">${esc(n.eventType)}</span><span>${esc(n.channel)} · ${timeAgo(n.sentAt)}</span></div>
      <div class="subj">${esc(n.subject)}</div>
      <div class="body">${esc(n.body)}</div>
    </li>`).join('');
  renderSaga();
}

// ---- polling loop -------------------------------------------------------------------------
const safely = (fn) => () => fn().catch(() => {});
await Promise.all([refreshHealth(), refreshProducts(), refreshOrders(), refreshNotifications()].map((p) => p.catch(() => {})));
renderCart();
setInterval(safely(refreshOrders), 1000);
setInterval(safely(refreshNotifications), 1000);
setInterval(safely(refreshProducts), 2000);
setInterval(safely(refreshHealth), 5000);
