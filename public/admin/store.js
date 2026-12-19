// NexaPOS shop admin (2026-12-19): the owner's page for the nexapos.cc shop - orders (the owner sets every status, writes
// the payment details of a confirmed request and notes to the customer), products with photos (add, edit, hide,
// delete), reviews (hide or delete) and customers. Talks only to this licence server with the admin secret, which it
// shares with the device dashboard (same saved sign-in). Everything from the server is put on the page as text, never
// as HTML, and no control has an inline handler (the page runs under a CSP without inline script).
'use strict';

const API = new URL('../index.php', location.href).href;
const SHOP_URL = 'https://nexapos.cc/shop/';
const ADMIN_SECRET_KEY = 'nexapos.dashboard.adminSecret';   // the device dashboard's saved sign-in
const ADMIN_SECRET_TTL_MS = 20 * 60 * 1000;
const ADMIN_SECRET_LONG_TTL_MS = 12 * 3600 * 1000;
const MAX_PHOTOS = 8;
const PHOTO_SIDE = 1600;

// The owner's words for each status (the customer sees friendlier ones, sent by the server).
const STATUS_LABEL = {
  pending_payment: 'Waiting for Paystack payment',
  requested: 'Order request - confirm it',
  awaiting_payment: 'Confirmed - waiting for payment',
  paid: 'Paid',
  processing: 'Being prepared',
  shipped: 'On the way',
  delivered: 'Delivered',
  cancelled: 'Cancelled',
};
const STATUS_ORDER = ['requested', 'pending_payment', 'awaiting_payment', 'paid', 'processing', 'shipped', 'delivered', 'cancelled'];

let tab = 'orders';
let products = [];
let currentOrder = null;
let editing = null;        // the product being edited: {id|null, images: [ids]}
let searchTimer = null;

// ---- small helpers -----------------------------------------------------------------------------------------------------
function el(tag, attrs, children) {
  const node = document.createElement(tag);
  for (const [key, value] of Object.entries(attrs || {})) {
    if (value === undefined || value === null || value === false) continue;
    if (key === 'text') node.textContent = value;
    else if (key === 'class') node.className = value;
    else if (value === true) node.setAttribute(key, '');
    else node.setAttribute(key, String(value));
  }
  for (const child of children || []) {
    if (child === null || child === undefined || child === false) continue;
    node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
  }
  return node;
}
function clear(node) { while (node.firstChild) node.removeChild(node.firstChild); return node; }
function money(cents) {
  cents = Math.round(Number(cents) || 0);
  const whole = Math.floor(Math.abs(cents) / 100).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const rest = Math.abs(cents) % 100;
  return (cents < 0 ? '-' : '') + 'KSh ' + whole + (rest ? '.' + String(rest).padStart(2, '0') : '');
}
function when(utc) {
  if (!utc) return '';
  const d = new Date(String(utc).replace(' ', 'T') + 'Z');
  return isNaN(d.getTime()) ? String(utc) : d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}
function say(id, kind, text) {
  const box = document.getElementById(id);
  box.textContent = text || '';
  box.className = 'msg' + (kind && text ? ' ' + kind : '');
}
function imageUrl(id) { return API + '?action=store_image&id=' + encodeURIComponent(id); }
function pill(status, words) { return el('span', { class: 'pill ' + status, text: words || STATUS_LABEL[status] || status }); }

// ---- the admin secret ----------------------------------------------------------------------------------------------------
function adminSecret() { return document.getElementById('adminSecret').value.trim(); }
function restoreAdminSecret() {
  try {
    const raw = localStorage.getItem(ADMIN_SECRET_KEY);
    if (!raw) return false;
    const { secret, savedAt, keep } = JSON.parse(raw);
    const ttl = keep === true ? ADMIN_SECRET_LONG_TTL_MS : ADMIN_SECRET_TTL_MS;
    if (!secret || typeof savedAt !== 'number' || Date.now() - savedAt >= ttl) {
      localStorage.removeItem(ADMIN_SECRET_KEY);
      return false;
    }
    document.getElementById('adminSecret').value = secret;
    document.getElementById('keepSignedIn').checked = keep === true;
    return true;
  } catch (e) {
    return false;
  }
}
function saveAdminSecret(secret) {
  try {
    const keep = document.getElementById('keepSignedIn').checked === true;
    localStorage.setItem(ADMIN_SECRET_KEY, JSON.stringify({ secret, savedAt: Date.now(), keep }));
  } catch (e) {
    // localStorage unavailable: the secret just won't survive a reload
  }
}
function signOut() {
  try { localStorage.removeItem(ADMIN_SECRET_KEY); } catch (e) { /* nothing saved */ }
  document.getElementById('adminSecret').value = '';
  location.reload();
}

/** One call: resolves the JSON answer, or {success:false, message} (also for no connection). */
async function api(action, body, query) {
  const params = new URLSearchParams(Object.assign({ action }, query || {}));
  const headers = { 'X-Admin-Secret': adminSecret() };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  try {
    const res = await fetch(API + '?' + params.toString(), { method: body !== undefined ? 'POST' : 'GET', headers, body: body !== undefined ? JSON.stringify(body) : undefined, cache: 'no-store' });
    const data = await res.json().catch(() => ({}));
    if (res.status === 401 || res.status === 403) {
      document.body.classList.remove('signed-in');
      say('loadMsg', 'err', data.message || 'That admin secret was not accepted.');
      return { success: false, message: data.message || 'Sign in again.' };
    }
    if (data && data.success) saveAdminSecret(adminSecret());
    return data && typeof data === 'object' ? data : { success: false, message: 'The server gave an odd answer.' };
  } catch (e) {
    return { success: false, message: 'No connection to the licence server. Check the internet and try again.' };
  }
}

// ---- signing in, overview ----------------------------------------------------------------------------------------------
async function signIn() {
  if (!adminSecret()) { say('loadMsg', 'err', 'Enter the admin secret first.'); return; }
  const button = document.getElementById('loadBtn');
  button.disabled = true;
  say('loadMsg', '', '');
  const data = await api('store_admin_overview');
  button.disabled = false;
  if (!data.success) { say('loadMsg', 'err', data.message || 'Could not sign in.'); return; }
  document.body.classList.add('signed-in');
  drawOverview(data);
  showTab(tab);
}

function drawOverview(data) {
  const tiles = clear(document.getElementById('tiles'));
  const counts = data.counts || {};
  const tile = (n, words, filter) => {
    const t = el('button', { type: 'button', class: 'tile', 'data-filter': filter || '' }, [el('span', { class: 'n', text: String(n) }), el('span', { class: 'w', text: words })]);
    return t;
  };
  tiles.appendChild(tile(counts.requested || 0, 'Requests to confirm', 'requested'));
  tiles.appendChild(tile(counts.awaiting_payment || 0, 'Waiting for payment', 'awaiting_payment'));
  tiles.appendChild(tile(counts.paid || 0, 'Paid - to send', 'paid'));
  tiles.appendChild(tile(counts.shipped || 0, 'On the way', 'shipped'));
  tiles.appendChild(tile(money(data.paid_this_month_cents), 'Paid this month', ''));
  tiles.appendChild(tile(money(data.paid_total_cents), 'Paid in total', ''));
  if (!data.paystack) tiles.appendChild(el('div', { class: 'warn-box', text: 'Paystack is not set up on the licence server, so customers can only send order requests.' }));
}

async function refreshOverview() {
  const data = await api('store_admin_overview');
  if (data.success) drawOverview(data);
}

function showTab(name) {
  tab = name;
  for (const button of document.querySelectorAll('#tabs button')) button.classList.toggle('on', button.dataset.tab === name);
  for (const panel of ['orders', 'products', 'reviews', 'customers']) document.getElementById(panel + 'Panel').hidden = panel !== name;
  if (name === 'orders') loadOrders();
  else if (name === 'products') loadProducts();
  else if (name === 'reviews') loadReviews();
  else loadCustomers();
}

function refresh() { refreshOverview(); showTab(tab); }

// ---- orders --------------------------------------------------------------------------------------------------------------
function fillOrderFilter() {
  const select = document.getElementById('orderFilter');
  select.appendChild(el('option', { value: 'open', text: 'Open orders (not delivered or cancelled)' }));
  select.appendChild(el('option', { value: '', text: 'All orders' }));
  for (const s of STATUS_ORDER) select.appendChild(el('option', { value: s, text: STATUS_LABEL[s] }));
  const status = document.getElementById('orderStatus');
  for (const s of STATUS_ORDER) status.appendChild(el('option', { value: s, text: STATUS_LABEL[s] }));
}

async function loadOrders() {
  const list = document.getElementById('ordersList');
  const data = await api('store_admin_orders', undefined, { status: document.getElementById('orderFilter').value, q: document.getElementById('orderSearch').value.trim() });
  if (!data.success) { say('ordersMsg', 'err', data.message); return; }
  say('ordersMsg', '', '');
  clear(list);
  if (data.orders.length === 0) { list.appendChild(el('div', { class: 'empty', text: 'No orders here.' })); return; }
  const body = el('tbody');
  for (const o of data.orders) {
    const items = o.items.map((i) => i.quantity + ' × ' + i.name).join(', ');
    body.appendChild(el('tr', { class: 'click', 'data-order': o.number, tabindex: '0' }, [
      el('td', {}, [el('strong', { text: o.number }), el('div', { class: 'muted small', text: when(o.created_at) })]),
      el('td', {}, [el('div', { text: o.customer.name || o.delivery.name }), el('div', { class: 'muted small', text: o.customer.email })]),
      el('td', { class: 'hide-small', text: items }),
      el('td', { text: money(o.total_cents) }),
      el('td', {}, [pill(o.status), el('div', { class: 'muted small', text: o.payment === 'paystack' ? 'Paystack' : 'Request' })]),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['Order', 'Customer', 'Items', 'Total', 'Status'].map((h, i) => el('th', { class: i === 2 ? 'hide-small' : null, text: h })))]), body]));
  list._orders = data.orders;
}

function openOrder(number) {
  const order = (document.getElementById('ordersList')._orders || []).find((o) => o.number === number);
  if (!order) return;
  drawOrder(order);
  say('orderMsg', '', '');
  document.getElementById('orderNote').value = '';
  document.getElementById('orderNotify').checked = true;
  document.getElementById('orderDialog').showModal();
}

function drawOrder(o) {
  currentOrder = o;
  document.getElementById('orderTitle').textContent = 'Order ' + o.number;
  const box = clear(document.getElementById('orderBody'));
  box.appendChild(el('p', {}, [pill(o.status), ' ', el('span', { class: 'muted small', text: 'Placed ' + when(o.created_at) + ' · ' + (o.payment === 'paystack' ? 'Paystack' : 'Order request') + (o.paid_at ? ' · paid ' + when(o.paid_at) : '') })]));
  if (o.status === 'requested') box.appendChild(el('div', { class: 'warn-box', text: 'To confirm this request: choose "Confirmed - waiting for payment", write the payment details below and save. The customer gets them by email and on their account.' }));
  for (const i of o.items) box.appendChild(el('div', { class: 'line' }, [el('span', { text: i.quantity + ' × ' + i.name + ' (' + money(i.unit_price_cents) + ' each)' }), el('strong', { text: money(i.line_total_cents) })]));
  box.appendChild(el('div', { class: 'line' }, [el('strong', { text: 'Total' }), el('strong', { text: money(o.total_cents) })]));
  const d = o.delivery;
  box.appendChild(el('h2', { style: 'margin-top:16px', text: 'Customer and delivery' }));
  box.appendChild(el('div', { class: 'pre', text: [o.customer.email, d.name + ', ' + d.phone, d.address + ', ' + d.town, d.notes ? 'Notes: ' + d.notes : ''].filter(Boolean).join('\n') }));
  if (o.payments && o.payments.length) {
    box.appendChild(el('h2', { style: 'margin-top:16px', text: 'Paystack payments' }));
    for (const p of o.payments) box.appendChild(el('div', { class: 'small' }, [el('code', { text: p.reference }), ' · ' + money(p.amount_minor) + ' · ' + p.status + (p.paystack_status ? ' (' + p.paystack_status + ')' : '') + ' · ' + when(p.created_at)]));
  }
  const history = el('ol', { class: 'history' });
  for (const h of o.history.slice().reverse()) {
    history.appendChild(el('li', {}, [el('strong', { text: STATUS_LABEL[h.status] || h.status }), ' ', el('span', { class: 'muted', text: when(h.at) + (h.by_owner ? ' · by you' : '') }), h.note ? el('span', { class: 'note', text: h.note }) : null]));
  }
  box.appendChild(el('h2', { style: 'margin-top:16px', text: 'Updates' }));
  box.appendChild(history);
  document.getElementById('orderStatus').value = o.status;
  document.getElementById('orderPaymentDetails').value = o.payment_details || '';
  showPaymentBox();
}

function showPaymentBox() {
  const status = document.getElementById('orderStatus').value;
  document.getElementById('paymentDetailsBox').hidden = !(status === 'awaiting_payment' || (currentOrder && currentOrder.payment_details));
}

async function saveOrder() {
  if (!currentOrder) return;
  const status = document.getElementById('orderStatus').value;
  const details = document.getElementById('orderPaymentDetails').value;
  const body = { number: currentOrder.number, status, note: document.getElementById('orderNote').value, notify: document.getElementById('orderNotify').checked };
  if (!document.getElementById('paymentDetailsBox').hidden && details !== (currentOrder.payment_details || '')) body.payment_details = details;
  if (status === 'cancelled' && currentOrder.status !== 'cancelled' && !confirm('Cancel order ' + currentOrder.number + '? Its items go back on the stock.' + (['paid', 'processing', 'shipped', 'delivered'].includes(currentOrder.status) ? '\n\nIt was paid: refund the customer yourself (Paystack or M-Pesa).' : ''))) return;
  const button = document.getElementById('orderSaveBtn');
  button.disabled = true;
  say('orderMsg', '', 'Saving...');
  const data = await api('store_admin_update_order', body);
  button.disabled = false;
  if (!data.success) { say('orderMsg', 'err', data.message || 'It could not be saved.'); return; }
  drawOrder(data.order);
  document.getElementById('orderNote').value = '';
  say('orderMsg', data.warnings && data.warnings.length ? 'err' : 'ok', data.warnings && data.warnings.length ? 'Saved. ' + data.warnings.join(' ') : 'Saved' + (body.notify ? ' - the customer was emailed.' : '.'));
  loadOrders();
  refreshOverview();
}

// ---- products ------------------------------------------------------------------------------------------------------------
async function loadProducts() {
  const list = document.getElementById('productsList');
  const data = await api('store_admin_products');
  if (!data.success) { say('productsMsg', 'err', data.message); return; }
  products = data.products;
  clear(list);
  if (products.length === 0) { list.appendChild(el('div', { class: 'empty', text: 'No products yet. Add your first one.' })); return; }
  const body = el('tbody');
  for (const p of products) {
    body.appendChild(el('tr', {}, [
      el('td', {}, [p.images.length ? el('img', { class: 'thumb', src: imageUrl(p.images[0]), alt: '' }) : el('span', { class: 'thumb' })]),
      el('td', {}, [el('strong', { text: p.name }), el('div', { class: 'muted small', text: p.images.length + (p.images.length === 1 ? ' photo' : ' photos') + ' · ' + p.sold_orders + ' paid ' + (p.sold_orders === 1 ? 'order' : 'orders') })]),
      el('td', { text: money(p.price_cents) }),
      el('td', { text: p.stock === null ? 'Not counted' : String(p.stock) }),
      el('td', {}, [pill(p.status, p.status === 'active' ? 'Shown' : 'Hidden')]),
      el('td', {}, [el('div', { class: 'row' }, [
        el('button', { type: 'button', class: 'small', 'data-edit-product': p.id, text: 'Edit' }),
        el('button', { type: 'button', class: 'small ghost', 'data-copy-product': p.id, text: 'Copy for chat' }),
        p.images.length ? el('a', { class: 'small', href: imageUrl(p.images[0]), target: '_blank', rel: 'noopener', text: 'Photo' }) : null,
      ])]),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['', 'Product', 'Price', 'Stock', 'Shop', ''].map((h) => el('th', { text: h })))]), body]));
}

function chatText(p) {
  return p.name + ' - ' + money(p.price_cents) + (p.description ? '\n\n' + p.description : '') + '\n\nSee it and order: ' + SHOP_URL + '#/p/' + p.id;
}

async function copyProduct(id, button) {
  const p = products.find((x) => x.id === id);
  if (!p) return;
  try {
    await navigator.clipboard.writeText(chatText(p));
    button.textContent = 'Copied ✓';
  } catch (e) {
    prompt('Copy this text:', chatText(p));
  }
  setTimeout(() => { button.textContent = 'Copy for chat'; }, 2000);
}

function openProduct(id) {
  const p = id ? products.find((x) => x.id === id) : null;
  editing = { id: p ? p.id : null, images: p ? p.images.slice() : [] };
  document.getElementById('productTitle').textContent = p ? 'Edit ' + p.name : 'Add a product';
  document.getElementById('productName').value = p ? p.name : '';
  document.getElementById('productDescription').value = p ? p.description : '';
  document.getElementById('productPrice').value = p ? String(p.price_cents / 100) : '';
  document.getElementById('productStock').value = p && p.stock !== null ? String(p.stock) : '';
  document.getElementById('productStatus').value = p ? p.status : 'active';
  document.getElementById('productDeleteBtn').hidden = !p;
  say('productMsg', '', '');
  drawPhotos();
  document.getElementById('productDialog').showModal();
}

function drawPhotos() {
  const box = clear(document.getElementById('productPhotos'));
  editing.images.forEach((id, i) => {
    box.appendChild(el('div', { class: 'photo' }, [
      el('img', { src: imageUrl(id), alt: 'Photo ' + (i + 1) }),
      el('div', { class: 'row' }, [
        i > 0 ? el('button', { type: 'button', class: 'ghost', 'data-photo-left': i, title: 'Move earlier', text: '←' }) : null,
        el('button', { type: 'button', class: 'danger', 'data-photo-remove': i, title: 'Remove', text: '✕' }),
      ]),
    ]));
  });
  if (editing.images.length === 0) box.appendChild(el('span', { class: 'muted small', text: 'No photos yet.' }));
  document.getElementById('productPhotoBtn').disabled = editing.images.length >= MAX_PHOTOS;
}

/** A photo shrunk in the browser (longest side 1600 px, JPEG on white) as a data URL. */
function shrinkPhoto(file) {
  return new Promise((resolve, reject) => {
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { reject(new Error(file.name + ': only JPEG, PNG or WebP photos.')); return; }
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      const scale = Math.min(1, PHOTO_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
      const canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.round(img.naturalWidth * scale));
      canvas.height = Math.max(1, Math.round(img.naturalHeight * scale));
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      resolve(canvas.toDataURL('image/jpeg', 0.85));
    };
    img.onerror = () => { URL.revokeObjectURL(url); reject(new Error(file.name + ' could not be read.')); };
    img.src = url;
  });
}

async function addPhotos() {
  const input = document.getElementById('productPhotoFile');
  const files = Array.from(input.files || []);
  input.value = '';
  for (const file of files) {
    if (editing.images.length >= MAX_PHOTOS) { say('productMsg', 'err', 'At most ' + MAX_PHOTOS + ' photos.'); break; }
    say('productMsg', '', 'Uploading ' + file.name + '...');
    try {
      const data = await api('store_admin_upload_image', { data: await shrinkPhoto(file) });
      if (!data.success) { say('productMsg', 'err', data.message || 'The photo could not be uploaded.'); continue; }
      editing.images.push(data.id);
      drawPhotos();
      say('productMsg', 'ok', 'Photo added. Save the product to keep it.');
    } catch (e) {
      say('productMsg', 'err', e.message);
    }
  }
}

function photoAction(event) {
  const left = event.target.closest('[data-photo-left]');
  const remove = event.target.closest('[data-photo-remove]');
  if (left) {
    const i = Number(left.dataset.photoLeft);
    [editing.images[i - 1], editing.images[i]] = [editing.images[i], editing.images[i - 1]];
    drawPhotos();
  } else if (remove) {
    editing.images.splice(Number(remove.dataset.photoRemove), 1);
    drawPhotos();
  }
}

async function saveProduct() {
  const priceText = document.getElementById('productPrice').value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
  if (!/^\d+(\.\d{1,2})?$/.test(priceText)) { say('productMsg', 'err', 'Write the price in shillings, for example 4500 or 4500.50.'); return; }
  const stockText = document.getElementById('productStock').value.trim();
  if (stockText !== '' && !/^\d+$/.test(stockText)) { say('productMsg', 'err', 'Stock is a whole number, or leave it empty.'); return; }
  const body = {
    name: document.getElementById('productName').value,
    description: document.getElementById('productDescription').value,
    price_cents: Math.round(Number(priceText) * 100),
    stock: stockText === '' ? null : Number(stockText),
    status: document.getElementById('productStatus').value,
    images: editing.images,
  };
  if (editing.id) body.id = editing.id;
  const button = document.getElementById('productSaveBtn');
  button.disabled = true;
  say('productMsg', '', 'Saving...');
  const data = await api('store_admin_save_product', body);
  button.disabled = false;
  if (!data.success) { say('productMsg', 'err', data.message || 'It could not be saved.'); return; }
  document.getElementById('productDialog').close();
  say('productsMsg', 'ok', 'Saved "' + body.name.trim() + '".');
  loadProducts();
  refreshOverview();
}

async function deleteProduct() {
  if (!editing || !editing.id) return;
  const name = document.getElementById('productName').value.trim();
  if (!confirm('Delete "' + name + '" from the shop? Its photos are deleted too. Orders that have it keep its name and price.')) return;
  const data = await api('store_admin_delete_product', { id: editing.id });
  if (!data.success) { say('productMsg', 'err', data.message || 'It could not be deleted.'); return; }
  document.getElementById('productDialog').close();
  say('productsMsg', 'ok', 'Deleted "' + name + '".');
  loadProducts();
  refreshOverview();
}

// ---- reviews and customers ------------------------------------------------------------------------------------------
async function loadReviews() {
  const list = clear(document.getElementById('reviewsList'));
  const data = await api('store_admin_reviews');
  if (!data.success) { say('reviewsMsg', 'err', data.message); return; }
  if (data.reviews.length === 0) { list.appendChild(el('div', { class: 'empty', text: 'No reviews yet. Customers can review an item once you mark their order Delivered.' })); return; }
  const body = el('tbody');
  for (const r of data.reviews) {
    body.appendChild(el('tr', {}, [
      el('td', {}, [el('strong', { text: r.product }), el('div', { class: 'muted small', text: when(r.created_at) })]),
      el('td', { text: '★'.repeat(r.rating) + '☆'.repeat(5 - r.rating) }),
      el('td', {}, [el('div', { class: 'pre', text: r.body || '(no text)' }), el('div', { class: 'muted small', text: (r.name || '') + ' · ' + r.email })]),
      el('td', {}, [pill(r.status, r.status === 'visible' ? 'Shown' : 'Hidden')]),
      el('td', {}, [el('div', { class: 'row' }, [
        el('button', { type: 'button', class: 'small ghost', 'data-review': r.id, 'data-do': r.status === 'visible' ? 'hide' : 'show', text: r.status === 'visible' ? 'Hide' : 'Show' }),
        el('button', { type: 'button', class: 'small danger', 'data-review': r.id, 'data-do': 'delete', text: 'Delete' }),
      ])]),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['Product', 'Stars', 'Review', 'Shop', ''].map((h) => el('th', { text: h })))]), body]));
}

async function reviewAction(id, what) {
  if (what === 'delete' && !confirm('Delete this review for good?')) return;
  const data = await api('store_admin_review', { id, do: what });
  say('reviewsMsg', data.success ? 'ok' : 'err', data.success ? (what === 'delete' ? 'Review deleted.' : what === 'hide' ? 'Review hidden from the shop.' : 'Review shown in the shop.') : data.message);
  loadReviews();
}

async function loadCustomers() {
  const list = clear(document.getElementById('customersList'));
  const data = await api('store_admin_customers');
  if (!data.success) { say('customersMsg', 'err', data.message); return; }
  if (data.customers.length === 0) { list.appendChild(el('div', { class: 'empty', text: 'No customers yet.' })); return; }
  const body = el('tbody');
  for (const c of data.customers) {
    body.appendChild(el('tr', {}, [
      el('td', {}, [el('strong', { text: c.name || '(no name yet)' }), el('div', { class: 'muted small', text: c.email })]),
      el('td', { text: [c.phone, c.town].filter(Boolean).join(' · ') }),
      el('td', { text: String(c.orders) }),
      el('td', { text: money(c.paid_cents) }),
      el('td', { class: 'hide-small muted small', text: 'Joined ' + when(c.created_at) + (c.last_seen_at ? '\nLast seen ' + when(c.last_seen_at) : '') }),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['Customer', 'Phone · town', 'Orders', 'Paid', ''].map((h) => el('th', { text: h })))]), body]));
}

// ---- wiring (no inline handlers: the page's CSP refuses them) -----------------------------------------------------------
(function wireControls() {
  function on(id, type, handler) { document.getElementById(id).addEventListener(type, handler); }
  on('loadBtn', 'click', function (event) { signIn(); });
  on('adminSecret', 'keydown', function (event) { if (event.key === 'Enter') signIn(); });
  on('signOutBtn', 'click', function (event) { signOut(); });
  on('refreshBtn', 'click', function (event) { refresh(); });
  on('orderFilter', 'change', function (event) { loadOrders(); });
  on('orderSearch', 'input', function (event) { clearTimeout(searchTimer); searchTimer = setTimeout(loadOrders, 300); });
  on('orderDialogClose', 'click', function (event) { document.getElementById('orderDialog').close(); });
  on('orderStatus', 'change', function (event) { showPaymentBox(); });
  on('orderSaveBtn', 'click', function (event) { saveOrder(); });
  on('addProductBtn', 'click', function (event) { openProduct(null); });
  on('productDialogClose', 'click', function (event) { document.getElementById('productDialog').close(); });
  on('productPhotoBtn', 'click', function (event) { document.getElementById('productPhotoFile').click(); });
  on('productPhotoFile', 'change', function (event) { addPhotos(); });
  on('productPhotos', 'click', function (event) { photoAction(event); });
  on('productSaveBtn', 'click', function (event) { saveProduct(); });
  on('productDeleteBtn', 'click', function (event) { deleteProduct(); });

  // Buttons drawn from the server's data carry data- attributes; one listener reads them back (never run as code).
  document.addEventListener('click', function (event) {
    const tabButton = event.target.closest('#tabs button[data-tab]');
    if (tabButton) { showTab(tabButton.dataset.tab); return; }
    const filterTile = event.target.closest('.tile[data-filter]');
    if (filterTile) {
      document.getElementById('orderFilter').value = filterTile.dataset.filter || 'open';
      document.getElementById('orderSearch').value = '';
      showTab('orders');
      return;
    }
    const orderRow = event.target.closest('tr[data-order]');
    if (orderRow) { openOrder(orderRow.dataset.order); return; }
    const edit = event.target.closest('[data-edit-product]');
    if (edit) { openProduct(Number(edit.dataset.editProduct)); return; }
    const copy = event.target.closest('[data-copy-product]');
    if (copy) { copyProduct(Number(copy.dataset.copyProduct), copy); return; }
    const review = event.target.closest('[data-review]');
    if (review) reviewAction(Number(review.dataset.review), review.dataset.do);
  });
  document.addEventListener('keydown', function (event) {
    const orderRow = event.target.closest && event.target.closest('tr[data-order]');
    if (orderRow && event.key === 'Enter') openOrder(orderRow.dataset.order);
  });
})();

fillOrderFilter();
if (restoreAdminSecret()) signIn();
