// NexaPOS shop admin (2026-12-19): the owner's page for the nexapos.cc shop - orders (the owner sets every status, writes
// the payment details of a confirmed request and notes to the customer), products with photos (add, edit, hide,
// delete), reviews (hide or delete) and customers. Talks only to this licence server, signed in with admin-auth.js
// (email + password + authenticator code; the session is shared with the device dashboard). Everything from the server is put on the page as text, never
// as HTML, and no control has an inline handler (the page runs under a CSP without inline script).
'use strict';

const API = new URL('../index.php', location.href).href;
const SHOP_URL = 'https://nexapos.cc/shop/';
const MAX_PHOTOS = 11;
const PHOTO_SIDE = 1600;

// The owner's words for each status (the customer sees friendlier ones, sent by the server).
const STATUS_LABEL = {
  pending_payment: 'Waiting for the online payment',
  requested: 'Order request - confirm it',
  awaiting_payment: 'Confirmed - waiting for payment',
  paid: 'Paid',
  processing: 'Order in preparation',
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
let customerWords = {};     // what the customer reads for each stage (from the server)
const CONDITIONS = ['80%', '85%', '90%', '95%', '99%', 'Used', 'Good', 'Very good', 'Excellent'];
// ready-made order updates: [label, status ('' = keep), message]
const TEMPLATES = [
  ['Payment received - preparing the order', 'processing', 'We have received your payment and are preparing your order.'],
  ['Getting the item from our supplier', 'processing', 'We are getting your item from our supplier. We will update you as soon as it is with us.'],
  ['Packed and ready to go', 'processing', 'Your order is packed and ready to go.'],
  ['Handed to the courier', 'shipped', 'Your order has been handed to the courier.'],
  ['Arrived in your town', 'shipped', 'Your order has arrived in your town. We will call you before delivering it.'],
  ['Out for delivery today', 'shipped', 'Your order is out for delivery today. Please keep your phone on.'],
  ['Ready for pick-up', 'shipped', 'Your order is ready for you to pick up. Chat with us to agree on the time and place.'],
  ['Delayed', '', 'Sorry - your order is delayed. We will update you as soon as we know more.'],
  ['Delivered - thank you', 'delivered', 'Your order was delivered. Thank you for shopping with NexaPOS!'],
];

// (owner 2026-12-21) statuses of an order that is paid
const PAID = ['paid', 'processing', 'shipped', 'delivered'];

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
  // "2026-12-19 21:24:38" (this server) or "2026-12-19T21:24:38Z" (the sync server), both UTC
  const text = String(utc).replace(' ', 'T');
  const d = new Date(/(Z|[+-]\d\d:?\d\d)$/.test(text) ? text : text + 'Z');
  return isNaN(d.getTime()) ? String(utc) : d.toLocaleString(undefined, { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}
function say(id, kind, text) {
  const box = document.getElementById(id);
  box.textContent = text || '';
  box.className = 'msg' + (kind && text ? ' ' + kind : '');
}
function imageUrl(id) { return API + '?action=store_image&id=' + encodeURIComponent(id); }

/** A customer's review photo, loaded with the admin key (the public link shows it only while its review is shown). */
function privatePhoto(id, alt) {
  const img = el('img', { alt: alt || 'Review photo' });
  const link = el('a', { target: '_blank', rel: 'noopener' }, [img]);
  NexaAdmin.fetch(API + '?action=store_admin_image&id=' + encodeURIComponent(id))
    .then((res) => (res.ok ? res.blob() : null))
    .then((blob) => {
      if (!blob) { img.alt = 'Photo not found'; return; }
      const url = URL.createObjectURL(blob);
      img.src = url;
      link.href = url;
    }, () => { img.alt = 'Photo could not be loaded'; });
  return link;
}
function pill(status, words) { return el('span', { class: 'pill ' + status, text: words || STATUS_LABEL[status] || status }); }

// ---- signed in (admin-auth.js) --------------------------------------------------------------------------------------------
/** Truthy once signed in. */
function adminSecret() { return window.NexaAdmin && NexaAdmin.signedIn() ? 'session' : ''; }
function signOut() { NexaAdmin.signOut(); }

/** One call: resolves the JSON answer, or {success:false, message} (also for no connection). */
async function api(action, body, query) {
  const params = new URLSearchParams(Object.assign({ action }, query || {}));
  const headers = {};
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  try {
    const res = await NexaAdmin.fetch(API + '?' + params.toString(), { method: body !== undefined ? 'POST' : 'GET', headers, body: body !== undefined ? JSON.stringify(body) : undefined });
    const data = await res.json().catch(() => ({}));
    if (res.status === 401) return { success: false, message: data.message || 'Sign in again.' };   // (NexaAdmin.fetch shows the sign-in again)
    return data && typeof data === 'object' ? data : { success: false, message: 'The server gave an odd answer.' };
  } catch (e) {
    return { success: false, message: 'No connection to the licence server. Check the internet and try again.' };
  }
}

// ---- signing in, overview ----------------------------------------------------------------------------------------------
async function signIn() {
  if (!adminSecret()) return;
  say('loadMsg', '', '');
  const data = await api('store_admin_overview');
  if (!data.success) { say('loadMsg', 'err', data.message || 'Could not sign in.'); return; }
  document.body.classList.add('signed-in');
  drawOverview(data);
  showTab(tab);
}

function drawOverview(data) {
  if (data.status_words) customerWords = data.status_words;
  const tiles = clear(document.getElementById('tiles'));
  const counts = data.counts || {};
  const tile = (n, words, filter) => {
    const t = el('button', { type: 'button', class: 'tile', 'data-filter': filter || '' }, [el('span', { class: 'n', text: String(n) }), el('span', { class: 'w', text: words })]);
    return t;
  };
  tiles.appendChild(tile(counts.requested || 0, 'Requests to confirm', 'requested'));
  tiles.appendChild(tile(counts.awaiting_payment || 0, 'Waiting for payment', 'awaiting_payment'));
  tiles.appendChild(tile(counts.paid || 0, 'Paid - to prepare', 'paid'));
  tiles.appendChild(tile(counts.processing || 0, 'In preparation', 'processing'));
  tiles.appendChild(tile(counts.shipped || 0, 'On the way', 'shipped'));
  tiles.appendChild(tile(money(data.paid_this_month_cents), 'Paid this month', ''));
  tiles.appendChild(tile(money(data.paid_total_cents), 'Paid in total', ''));
  if (data.paystack === false && data.paystack_ready === false) tiles.appendChild(el('div', { class: 'warn-box', text: 'Paystack is not set up on the licence server, so customers can only send order requests.' }));
}

async function refreshOverview() {
  const data = await api('store_admin_overview');
  if (data.success) drawOverview(data);
}

function showTab(name) {
  tab = name;
  for (const button of document.querySelectorAll('#tabs button')) button.classList.toggle('on', button.dataset.tab === name);
  for (const panel of ['orders', 'products', 'reviews', 'customers', 'mpesa', 'delivery', 'coupons']) document.getElementById(panel + 'Panel').hidden = panel !== name;
  if (name === 'orders') loadOrders();
  else if (name === 'delivery') { loadDelivery(); loadSignature(); }
  else if (name === 'coupons') loadCoupons();
  else if (name === 'products') loadProducts();
  else if (name === 'reviews') { if (reviewView === 'reviews') loadReviews(); loadReviewRequests(); }
  else if (name === 'mpesa') loadMpesa();
  else loadCustomers();
}

function refresh() { refreshOverview(); showTab(tab); }

// ---- orders --------------------------------------------------------------------------------------------------------------
function fillOrderFilter() {
  const template = document.getElementById('orderTemplate');
  template.appendChild(el('option', { value: '', text: 'Write my own update' }));
  TEMPLATES.forEach((t, i) => template.appendChild(el('option', { value: String(i), text: t[0] })));
  const select = document.getElementById('orderFilter');
  select.appendChild(el('option', { value: 'open', text: 'Open orders (not delivered or cancelled)' }));
  select.appendChild(el('option', { value: '', text: 'All orders' }));
  // (owner 2026-12-21) sales recorded by hand are saved as delivered, so "Open orders" never shows them
  select.appendChild(el('option', { value: 'manual', text: 'Recorded by you (sales outside the shop)' }));
  // (owner 2026-12-29) orders with something left to pay: paid in parts, or recorded with only part paid
  select.appendChild(el('option', { value: 'balance', text: 'With a balance left to pay' }));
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
  const copies = copiesOf(data.orders);
  for (const o of data.orders) {
    const items = o.items.map((i) => i.quantity + ' × ' + i.name).join(', ');
    body.appendChild(el('tr', { class: 'click', 'data-order': o.number, tabindex: '0' }, [
      el('td', {}, [el('strong', { text: o.number }), el('div', { class: 'muted small', text: when(o.created_at) })]),
      el('td', {}, [el('div', { text: o.customer.name || o.delivery.name }), el('div', { class: 'muted small', text: o.has_account === false ? 'No account yet' : o.customer.email })]),
      el('td', { class: 'hide-small', text: items }),
      el('td', {}, [el('div', { text: money(o.total_cents) }), o.parts ? el('div', { class: 'muted small', text: balanceWords(o) }) : null]),
      el('td', {}, [pill(o.status, o.status_label || undefined), el('div', { class: 'muted small', text: o.payment === 'paystack' ? 'Paystack' : (o.payment === 'manual' ? 'Recorded by hand' : 'Request') }),
        copies[o.number] ? el('div', { class: 'small', style: 'color:var(--danger)', text: 'Copy of ' + copies[o.number] + '?' }) : null]),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['Order', 'Customer', 'Items', 'Total', 'Status'].map((h, i) => el('th', { class: i === 2 ? 'hide-small' : null, text: h })))]), body]));
  list._orders = data.orders;
}

/** Under the total in the orders list: paid in parts, or (owner 2026-12-29) a recorded sale's invoiced balance. */
function balanceWords(o) {
  if (o.balance_cents <= 0) return o.invoice ? 'Fully paid' : 'In parts · fully paid';
  if (o.invoice) return money(o.balance_cents) + ' left · ' + (o.invoice.amount_cents > 0 ? 'invoice of ' + money(o.invoice.amount_cents) + ' sent' : 'invoice not sent yet');
  return 'In parts · ' + money(o.paid_cents) + ' paid';
}

function openOrder(number) {
  const order = (document.getElementById('ordersList')._orders || []).concat(customerOrders, requestOrders).find((o) => o.number === number);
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
  box.appendChild(el('p', {}, [pill(o.status, o.status_label || undefined), ' ', el('span', { class: 'muted small', text: (o.payment === 'manual' ? 'Recorded by you (a sale outside the shop), dated ' : 'Placed ') + when(o.created_at) + ' · ' + (o.payment === 'paystack' ? 'Paystack' : (o.payment === 'manual' ? (o.invoice ? 'part paid outside the shop' : 'paid outside the shop') : 'Order request')) + (o.paid_at && o.payment !== 'manual' ? ' · paid ' + when(o.paid_at) : '') })]));
  if (o.status === 'requested') box.appendChild(el('div', { class: 'warn-box', text: 'To confirm this request: choose "Confirmed - waiting for payment", write the payment details below and save. The customer gets them by email and on their account. Not selling it? Press "Cancel this request".' }));
  if (o.can_cancel) box.appendChild(el('div', { class: 'row', style: 'margin:4px 0 10px' }, [el('button', { type: 'button', class: 'danger', 'data-cancel-order': o.number, text: o.status === 'requested' ? 'Cancel this request' : 'Cancel this order' })]));
  if (o.payment === 'manual' || o.review_mail_at) box.appendChild(el('div', { class: 'muted small', style: 'margin-bottom:8px', text: reviewMailWords(o) }));
  // (owner 2026-12-21) email the review request again (never record the sale twice for it); delete a sale recorded by mistake
  const extra = [];
  if (o.status === 'delivered' && o.has_account !== false) extra.push(el('button', { type: 'button', class: 'ghost small', 'data-resend-review': o.number, text: 'Send the review email again' }));
  if (o.payment === 'manual') extra.push(el('button', { type: 'button', class: 'danger small', 'data-delete-sale': o.number, text: 'Delete this recorded sale' }));
  if (extra.length) box.appendChild(el('div', { class: 'row', style: 'margin:0 0 10px' }, extra));
  // (owner 2026-12-21) the customer paid for the items while the fee was still to confirm: the fee is invoiced
  if (o.delivery_fee_pending && PAID.includes(o.status) && !o.parts) box.appendChild(el('div', { class: 'warn-box', text: 'The customer paid for the items. Write the last-mile delivery fee' + (o.delivery_region && o.delivery_region !== 'Somewhere else' ? ' to ' + o.delivery_region : ' (the customer chose "Somewhere else": see the town and address)') + ' below and save: they get an invoice for it and pay it on their order. Write 0 if delivery is free.' }));
  if (o.delivery_fee_pending && ['requested', 'awaiting_payment'].includes(o.status)) box.appendChild(el('div', { class: 'warn-box', text: 'Write the last-mile delivery fee' + (o.delivery_region && o.delivery_region !== 'Somewhere else' ? ' to ' + o.delivery_region : ' (the customer chose "Somewhere else": see the town and address)') + ' below before you confirm: it is added to what the customer pays.' }));
  for (const i of o.items) {
    box.appendChild(el('div', { class: 'line' }, [el('span', { text: i.quantity + ' × ' + i.name + ' (' + money(i.unit_price_cents) + ' each)' }), el('strong', { text: money(i.line_total_cents) })]));
    if (i.photos && i.photos.length) box.appendChild(el('div', { class: 'photos order-photos' }, i.photos.map((id, n) => el('div', { class: 'photo' }, [privatePhoto(id, 'Photo ' + (n + 1) + ' of ' + i.name)]))));
  }
  // (2026-12-21) last-mile delivery: the fee, or that it is still to be written (orders from before have none)
  if (o.delivery_region || o.delivery_fee_cents !== null) box.appendChild(el('div', { class: 'line' }, [el('span', { text: 'Last-mile delivery' + (o.delivery_region && o.delivery_region !== 'Somewhere else' ? ' (' + o.delivery_region + ')' : '') }),
    el('strong', { text: o.delivery_fee_pending ? 'to set' : money(o.delivery_fee_cents) })]));
  // (2026-12-21) a coupon's amount off
  if (o.discount_cents > 0) box.appendChild(el('div', { class: 'line' }, [el('span', { text: 'Coupon ' + (o.coupon_code || '') }), el('strong', { text: '−' + money(o.discount_cents) })]));
  box.appendChild(el('div', { class: 'line' }, [el('strong', { text: 'Total' }), el('strong', { text: money(o.total_cents) + (o.delivery_fee_pending ? ' + delivery' : '') })]));
  // (2026-12-21) paid in parts: each part, what is paid and what is left
  if (o.parts) {
    // (owner 2026-12-29) a recorded sale with a balance has no parts of its own: only what was paid and what is left
    box.appendChild(el('h2', { style: 'margin-top:16px', text: o.invoice ? 'Payments' : 'Paid in parts' }));
    if (!o.invoice) o.parts.list.forEach((p, i) => box.appendChild(el('div', { class: 'line' }, [el('span', { text: 'Part ' + (i + 1) + ': ' + money(p.amount_cents) }),
      el('strong', { text: p.paid_cents >= p.amount_cents ? 'paid' : (p.paid_cents > 0 ? money(p.paid_cents) + ' paid' : 'to pay') })])));
    box.appendChild(el('div', { class: 'line' }, [el('span', { text: 'Paid so far' }), el('strong', { text: money(o.paid_cents) })]));
    box.appendChild(el('div', { class: 'line' }, [el('strong', { text: 'Left to pay' }), el('strong', { text: money(o.balance_cents) })]));
    for (const p of o.parts.payments) box.appendChild(el('div', { class: 'small muted' }, [money(p.amount_cents) + ' by ' + p.method + (p.reference ? ' (' + p.reference + ')' : '') + ' · ' + when(p.at)]));
  }
  const d = o.delivery;
  box.appendChild(el('h2', { style: 'margin-top:16px', text: 'Customer and delivery' }));
  box.appendChild(el('div', { class: 'pre', text: [o.has_account === false ? 'Not on an account yet (attach it below when the buyer has one)' : o.customer.email, d.name + ', ' + d.phone, d.address + ', ' + d.town, o.delivery_region ? 'Delivery region: ' + o.delivery_region : '', d.notes ? 'Notes: ' + d.notes : ''].filter(Boolean).join('\n') }));
  if (o.receipt && o.receipt.payments) box.appendChild(el('div', { class: 'ok-box', text: 'Receipt ' + o.receipt.number + ' · ' + money(o.receipt.amount_cents) + ' paid in ' + o.receipt.payments.length + (o.receipt.payments.length === 1 ? ' payment' : ' payments') + (o.receipt.balance_cents > 0 ? ' · ' + money(o.receipt.balance_cents) + ' left' : ' · fully paid') }));
  else if (o.receipt) box.appendChild(el('div', { class: 'ok-box', text: 'Receipt ' + o.receipt.number + ' · ' + money(o.receipt.amount_cents) + ' by ' + o.receipt.method + (o.receipt.reference ? ' (' + o.receipt.reference + ')' : '') + ' · ' + when(o.receipt.paid_at) }));
  // (owner 2026-12-28) the buyer signed the sale and delivery agreement on the website
  if (o.agreement_signed_at) box.appendChild(el('div', { class: 'ok-box' }, ['📄 Delivery agreement signed by the buyer ' + when(o.agreement_signed_at) + ' ',
    el('button', { type: 'button', class: 'ghost small', 'data-show-agreement': o.number, text: 'Show the signatures' })]));
  if (o.mpesa && o.mpesa.length) {
    box.appendChild(el('h2', { style: 'margin-top:16px', text: 'M-Pesa payments' }));
    const how = { auto: 'matched automatically', customer: "from the customer's message", owner: 'code typed by you', daraja: 'PIN prompt' };
    for (const m of o.mpesa) box.appendChild(el('div', { class: 'small' }, [el('code', { text: m.code }), ' · ' + money(m.amount_cents) + (m.payer_name ? ' from ' + m.payer_name : '') + (m.payer_phone ? ' (' + m.payer_phone + ')' : '') + ' · ' + (how[m.how] || m.how) + ' · ' + when(m.created_at)]));
  }
  if (o.prompts && o.prompts.length) {
    box.appendChild(el('h2', { style: 'margin-top:16px', text: 'M-Pesa PIN prompts' }));
    const words = { waiting: 'waiting for the PIN', paid: 'paid', failed: 'not paid' };
    for (const d of o.prompts) box.appendChild(el('div', { class: 'small' }, [
      (d.receipt ? el('code', { text: d.receipt }) : ''), (d.receipt ? ' · ' : '') + 'KSh ' + Number(d.amount_shillings).toLocaleString('en-KE') + ' to 0' + String(d.phone).slice(3)
        + ' · ' + (words[d.status] || d.status) + (d.status === 'failed' && d.result_desc ? ' (' + d.result_desc + ')' : '') + ' · ' + when(d.created_at)]));
  }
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
  // a paid order's next update is "Order in preparation" (owner 2026-12-20): suggested, saved only when the owner presses Save
  document.getElementById('orderStatus').value = o.status === 'paid' ? 'processing' : o.status;
  document.getElementById('orderPaymentDetails').value = o.payment_details || '';
  document.getElementById('orderMpesaCode').value = '';
  document.getElementById('orderEta').value = o.eta_date || '';
  document.getElementById('orderStatusLabel').value = o.status_label || '';
  labelHint();
  document.getElementById('orderTemplate').value = '';
  document.getElementById('orderMpesaBox').hidden = !(['awaiting_payment', 'requested', 'pending_payment', 'cancelled'].includes(o.status) || (o.parts && o.balance_cents > 0));
  // the delivery fee can be written (or changed) until the customer pays
  document.getElementById('deliveryFeeBox').hidden = !(['requested', 'awaiting_payment'].includes(o.status) || (o.delivery_fee_pending && PAID.includes(o.status) && !o.parts));
  document.getElementById('orderDeliveryFee').value = o.delivery_fee_cents === null || o.delivery_fee_cents === undefined ? '' : String(o.delivery_fee_cents / 100);
  // (2026-12-21) paying in parts: set when confirming, changed while something is left to pay
  document.getElementById('partsBox').hidden = !!o.invoice || !(['requested', 'awaiting_payment'].includes(o.status) || (o.parts && o.balance_cents > 0 && o.status !== 'cancelled'));
  document.getElementById('partsOn').checked = !!o.parts;
  document.getElementById('partsOn').disabled = !!(o.parts && o.paid_cents > 0);
  document.getElementById('partsEditor').hidden = !o.parts;
  drawParts(o.parts ? o.parts.list.map((p) => p.amount_cents) : []);
  drawBalance(o);
  showPaymentBox();
  const linkBox = document.getElementById('linkBox');
  linkBox.hidden = o.payment !== 'manual';
  const noAccount = o.has_account === false;
  document.getElementById('linkTitle').textContent = noAccount ? 'Attach this order to an account' : 'Move this sale to another account';
  document.getElementById('linkHelp').textContent = noAccount
    ? 'Once the buyer has signed up on nexapos.cc, choose their account: the order then shows on their My account page (and they can review it once delivered).'
    : 'If the buyer signed up on nexapos.cc with another email, move the sale to their account so they can review what they bought.';
  document.getElementById('linkBtn').textContent = noAccount ? 'Attach the order' : 'Move the sale';
  say('linkMsg', '', '');
  if (!linkBox.hidden) fillAccounts(document.getElementById('linkAccount'), 'Choose the account', o.has_account === false ? '' : (o.customer ? o.customer.email : ''));
}

// ---- (owner 2026-12-29) the balance: send an invoice, record a payment ---------------------------------------------------
function drawBalance(o) {
  const open = !!(o.parts && o.balance_cents > 0 && o.status !== 'cancelled');
  document.getElementById('balanceBox').hidden = !open;
  document.getElementById('invoiceForm').hidden = !o.invoice;
  say('balanceMsg', '', '');
  if (!open) return;
  let text = 'Paid ' + money(o.paid_cents) + ' of ' + money(o.total_cents) + '. Left to pay: ' + money(o.balance_cents) + '.';
  if (o.invoice) {
    text += o.invoice.amount_cents > 0 ? ' Invoice open: ' + money(o.invoice.amount_cents) + ' - waiting for the buyer to pay it.' : ' No invoice sent yet: the buyer sees that one is coming.';
    if (o.has_account === false) text += ' This sale is on no account yet: attach it to the buyer\'s account (above) before you send an invoice.';
  }
  document.getElementById('balanceState').textContent = text;
  document.getElementById('invoiceAmount').value = o.invoice ? String((o.invoice.amount_cents > 0 ? o.invoice.amount_cents : o.balance_cents) / 100) : '';
  document.getElementById('invoiceNote').value = '';
  document.getElementById('payAmount').value = '';
  document.getElementById('payMethod').value = 'Cash';
  document.getElementById('payRef').value = '';
}

/** Shillings typed by the owner ("20,000", "KSh 4500.50") in cents; null when empty, false when not a number. */
function typedCents(id) {
  const text = document.getElementById(id).value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
  if (text === '') return null;
  if (!/^\d+(\.\d{1,2})?$/.test(text)) return false;
  return Math.round(Number(text) * 100);
}

async function afterBalance(data, button, done) {
  button.disabled = false;
  if (!data.success) { say('balanceMsg', 'err', data.message || 'It could not be saved.'); return; }
  drawOrder(data.order);
  say('balanceMsg', 'ok', done);
  loadOrders();
  if (document.getElementById('customerDialog').open) loadCustomerOrders();
  refreshOverview();
}

async function sendInvoice() {
  const o = currentOrder;
  const amount = typedCents('invoiceAmount');
  if (!amount) { say('balanceMsg', 'err', 'Write the amount to invoice in shillings, for example 20000.'); return; }
  if (amount > o.balance_cents) { say('balanceMsg', 'err', 'That is more than what is left (' + money(o.balance_cents) + ').'); return; }
  if (!confirm('Send ' + (o.customer && o.customer.email ? o.customer.email : 'the buyer') + ' an invoice for ' + money(amount) + ' on order ' + o.number + '?'
    + (o.invoice && o.invoice.amount_cents > 0 ? '\n\nIt replaces the open invoice of ' + money(o.invoice.amount_cents) + '.' : ''))) return;
  const button = document.getElementById('invoiceBtn');
  button.disabled = true;
  say('balanceMsg', '', 'Sending...');
  const data = await api('store_admin_send_invoice', { number: o.number, amount_cents: amount, note: document.getElementById('invoiceNote').value });
  afterBalance(data, button, 'Invoice sent: the buyer was emailed and can pay ' + money(amount) + ' on their order.');
}

async function recordPayment() {
  const o = currentOrder;
  const amount = typedCents('payAmount');
  if (!amount) { say('balanceMsg', 'err', 'Write the amount they paid in shillings, for example 5000.'); return; }
  if (amount > o.balance_cents) { say('balanceMsg', 'err', 'That is more than what is left (' + money(o.balance_cents) + ').'); return; }
  const method = document.getElementById('payMethod').value;
  const reference = document.getElementById('payRef').value.trim();
  if (!confirm('Record ' + money(amount) + ' received (' + method + (reference ? ' ' + reference : '') + ') on order ' + o.number + '?\n\nThe buyer gets the updated receipt by email. Only do this once you have the money.')) return;
  const button = document.getElementById('payBtn');
  button.disabled = true;
  say('balanceMsg', '', 'Saving...');
  const data = await api('store_admin_record_payment', { number: o.number, amount_cents: amount, method, reference });
  const left = data.success ? data.order.balance_cents : 0;
  afterBalance(data, button, 'Payment recorded. ' + (left > 0 ? money(left) + ' is still left.' : 'The order is fully paid.'));
}

// ---- customer accounts in pickers (past sales) -------------------------------------------------------------------------
let accounts = null;

/** Buyers with an account; the ones who signed in (and so chose a username) first. */
async function fillAccounts(select, firstText, skipEmail) {
  clear(select).appendChild(el('option', { value: '', text: 'Loading the accounts...' }));
  if (accounts === null) {
    const data = await api('store_admin_customers');
    if (!data.success) { clear(select).appendChild(el('option', { value: '', text: data.message || 'The accounts could not be loaded.' })); return; }
    accounts = data.customers.slice().sort((a, b) => (b.username ? 1 : 0) - (a.username ? 1 : 0));
  }
  clear(select).appendChild(el('option', { value: '', text: firstText }));
  for (const c of accounts) {
    if (c.email === skipEmail) continue;
    select.appendChild(el('option', { value: c.email, text: (c.username ? c.username + ' · ' : '') + c.email + (c.name ? ' · ' + c.name : '') + (c.username ? '' : ' (not signed in yet)') }));
  }
}

function pastAccountChosen() {
  const c = (accounts || []).find((a) => a.email === document.getElementById('pastAccount').value);
  if (!c) return;
  document.getElementById('pastEmail').value = c.email;
  if (c.name) document.getElementById('pastName').value = c.name;
  if (c.phone) document.getElementById('pastPhone').value = c.phone;
}

async function linkOrder() {
  const number = currentOrder.number;
  const email = document.getElementById('linkAccount').value;
  if (!email) { say('linkMsg', 'err', 'Choose the account first.'); return; }
  const button = document.getElementById('linkBtn');
  button.disabled = true;
  say('linkMsg', '', currentOrder.has_account === false ? 'Attaching...' : 'Moving...');
  const data = await api('store_admin_link_order', { number, email });
  button.disabled = false;
  if (!data.success) { say('linkMsg', 'err', data.message || 'It could not be moved.'); return; }
  accounts = null;
  await loadOrders();
  drawOrder(data.order);
  say('linkMsg', 'ok', 'It is now on ' + email + "'s account" + (data.order.status === 'delivered' ? ': they can review it on My account.' : ': they can follow it on My account.'));
}

async function useMpesaCode() {
  if (!currentOrder) return;
  const code = document.getElementById('orderMpesaCode').value.trim();
  if (!code) { say('orderMsg', 'err', 'Type the M-Pesa code first.'); return; }
  const button = document.getElementById('orderMpesaBtn');
  button.disabled = true;
  say('orderMsg', '', 'Checking the payment...');
  const data = await api('store_admin_use_mpesa', { number: currentOrder.number, code });
  button.disabled = false;
  if (!data.success) { say('orderMsg', 'err', data.message || 'It could not be used.'); return; }
  drawOrder(data.order);
  say('orderMsg', 'ok', 'Paid - the customer was emailed a receipt.');
  loadOrders();
  refreshOverview();
}

/**
 * A ready-made update: its message goes in the box; its status too, unless the order is already further along. An order
 * not paid yet keeps its status (only "Payment received" moves it on): the paid steps send the customer a receipt.
 */
function applyTemplate() {
  const index = Number(document.getElementById('orderTemplate').value);
  const t = document.getElementById('orderTemplate').value === '' ? null : TEMPLATES[index];
  if (!t) return;
  document.getElementById('orderNote').value = t[2];
  const rank = { requested: 0, pending_payment: 0, awaiting_payment: 1, paid: 2, processing: 3, shipped: 4, delivered: 5 };
  const now = currentOrder ? currentOrder.status : '';
  const paid = now in rank && rank[now] >= 2;
  if (t[1] && now in rank && rank[t[1]] >= rank[now] && (paid || index === 0)) {
    document.getElementById('orderStatus').value = t[1];
    stageChanged();
  }
}

/** The standard words of the chosen stage show in the empty box, so the owner sees what the customer will read. */
function labelHint() {
  const stage = document.getElementById('orderStatus').value;
  document.getElementById('orderStatusLabel').placeholder = customerWords[stage] || STATUS_LABEL[stage] || '';
}

/** A new stage starts with its standard words (the owner's own words were for the old stage). */
function stageChanged() {
  if (currentOrder && document.getElementById('orderStatus').value !== currentOrder.status) document.getElementById('orderStatusLabel').value = '';
  labelHint();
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
  const body = { number: currentOrder.number, status, status_label: document.getElementById('orderStatusLabel').value, note: document.getElementById('orderNote').value, notify: document.getElementById('orderNotify').checked };
  if (!document.getElementById('paymentDetailsBox').hidden && details !== (currentOrder.payment_details || '')) body.payment_details = details;
  if (!document.getElementById('deliveryFeeBox').hidden) {
    const fee = typedFee();
    if (fee === false) { say('orderMsg', 'err', 'Write the delivery fee in shillings, for example 500.'); return; }
    if (fee !== null) {
      if (fee !== currentOrder.delivery_fee_cents) body.delivery_fee_cents = fee;
    } else if (currentOrder.delivery_fee_pending && !['requested', 'cancelled'].includes(status)) {
      say('orderMsg', 'err', PAID.includes(currentOrder.status) ? 'Write the last-mile delivery fee first: the customer gets an invoice for it (write 0 if it is free).' : 'Write the last-mile delivery fee first: the customer pays it with the order.');
      return;
    }
  }
  const eta = document.getElementById('orderEta').value;
  if (eta !== (currentOrder.eta_date || '')) body.eta = eta;
  const parts = readParts();
  if (typeof parts === 'string') { say('orderMsg', 'err', parts); return; }
  if (parts !== null) body.parts = parts;
  const split = !!currentOrder.parts || !!(parts && parts.length);
  const paidSteps = ['paid', 'processing', 'shipped', 'delivered'];
  if (split && status === 'paid' && currentOrder.status !== 'paid' && currentOrder.balance_cents > 0
    && !confirm('Mark the rest of order ' + currentOrder.number + ' (' + money(currentOrder.balance_cents) + ') as paid?' + (body.notify ? '\n\nThe customer is emailed a receipt.' : '') + '\n\nOnly do this once you have checked the money arrived.')) return;
  if (!split && paidSteps.includes(status) && !paidSteps.includes(currentOrder.status)
    && !confirm('Mark order ' + currentOrder.number + ' as paid (' + money(currentOrder.total_cents) + ')?' + (body.notify ? '\n\nThe customer is emailed a receipt.' : '') + '\n\nOnly do this once you have checked the money arrived.')) return;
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

/** The delivery fee typed in the order (cents), null when empty, false when it cannot be read. */
function typedFee() {
  const text = document.getElementById('orderDeliveryFee').value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
  if (text === '') return null;
  if (!/^\d+(\.\d{1,2})?$/.test(text)) return false;
  return Math.round(Number(text) * 100);
}

// ---- paying in parts (owner 2026-12-21) ------------------------------------------------------------------------------------
/** The total the parts must add up to: with the delivery fee being written now. */
function partsTotal() {
  const o = currentOrder;
  if (!o) return 0;
  const fee = document.getElementById('deliveryFeeBox').hidden ? null : typedFee();
  return typeof fee === 'number' ? o.items_cents - (o.discount_cents || 0) + fee : o.total_cents;
}

/** The part inputs: every part but the last (the last is the rest of the total). */
function drawParts(list) {
  const rows = clear(document.getElementById('partsRows'));
  const firsts = list.length >= 2 ? list.slice(0, -1) : [];
  firsts.forEach((cents) => addPartRow(cents));
  partsChanged();
}

function addPartRow(cents) {
  const rows = document.getElementById('partsRows');
  if (rows.children.length >= 5) { say('orderMsg', 'err', 'At most 6 parts.'); return; }
  rows.appendChild(el('div', { class: 'part-row' }, [
    el('span', { class: 'small part-name' }),
    el('input', { class: 'part-in', inputmode: 'numeric', maxlength: '10', placeholder: 'KSh', value: cents ? String(cents / 100) : '', 'aria-label': 'Amount of this part in KSh' }),
    el('button', { type: 'button', class: 'ghost', 'data-remove-part': '1', text: 'Remove' }),
  ]));
  partsChanged();
}

/** Turning parts on starts with two: about half now, the rest later. */
function partsSwitched() {
  const on = document.getElementById('partsOn').checked;
  document.getElementById('partsEditor').hidden = !on;
  if (on && document.getElementById('partsRows').children.length === 0) {
    const half = Math.round(partsTotal() / 2 / 10000) * 10000;
    addPartRow(half > 0 ? half : '');
  }
  partsChanged();
}

/** Names the parts and shows what the last one (the rest) comes to. */
function partsChanged() {
  const inputs = Array.from(document.querySelectorAll('#partsRows .part-in'));
  document.querySelectorAll('#partsRows .part-name').forEach((span, i) => { span.textContent = 'Part ' + (i + 1); });
  const sum = document.getElementById('partsSum');
  if (!document.getElementById('partsOn').checked) { sum.textContent = ''; return; }
  let typed = 0;
  for (const input of inputs) typed += /^\d+$/.test(input.value.replace(/[,\s]/g, '')) ? Number(input.value.replace(/[,\s]/g, '')) * 100 : 0;
  const rest = partsTotal() - typed;
  sum.textContent = 'Part ' + (inputs.length + 1) + ' (the rest): ' + (rest >= 100 ? money(rest) : 'nothing left - make the parts smaller') + ' · total ' + money(partsTotal());
  sum.className = 'small' + (rest >= 100 ? '' : ' err');
}

/** The parts to send: null = unchanged, [] = in one go again, a list of cents, or what is wrong (text). */
function readParts() {
  if (document.getElementById('partsBox').hidden) return null;
  const on = document.getElementById('partsOn').checked;
  if (!on) return currentOrder.parts ? [] : null;
  const list = [];
  for (const input of document.querySelectorAll('#partsRows .part-in')) {
    const text = input.value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
    if (!/^\d+$/.test(text) || Number(text) < 1) return 'Write each part in whole shillings, for example 20000.';
    list.push(Number(text) * 100);
  }
  if (list.length === 0) return 'Add the first part (the deposit), or untick paying in parts.';
  const rest = partsTotal() - list.reduce((a, b) => a + b, 0);
  if (rest < 100) return 'The parts are more than the total (' + money(partsTotal()) + '): make them smaller.';
  list.push(rest);
  const before = currentOrder.parts ? currentOrder.parts.list.map((p) => p.amount_cents) : null;
  return before && before.length === list.length && before.every((v, i) => v === list[i]) ? null : list;
}

// ---- coupons (owner 2026-12-21) ----------------------------------------------------------------------------------------------
async function loadCoupons(email) {
  await fillAccounts(document.getElementById('couponAccount'), 'Choose the customer', '');
  if (email) document.getElementById('couponAccount').value = email;
  const data = await api('store_admin_coupons');
  if (!data.success) { say('couponsMsg', 'err', data.message); return; }
  drawCoupons(data.coupons);
}

function drawCoupons(coupons) {
  const list = clear(document.getElementById('couponsList'));
  if (coupons.length === 0) { list.appendChild(el('div', { class: 'empty', text: 'No coupons sent yet.' })); return; }
  const body = el('tbody');
  for (const c of coupons) {
    const state = c.state === 'used' ? 'Used on ' + (c.order_number || 'an order') + (c.used_at ? ' · ' + when(c.used_at) : '')
      : c.state === 'ended' ? 'Ended ' + c.expires_on : 'Not used yet' + (c.expires_on ? ' · until ' + c.expires_on : '');
    body.appendChild(el('tr', {}, [
      el('td', {}, [el('code', { text: c.code }), c.note ? el('div', { class: 'muted small', text: c.note }) : null]),
      el('td', {}, [el('div', { text: c.name || c.email }), el('div', { class: 'muted small', text: c.email })]),
      el('td', { text: money(c.amount_cents) }),
      el('td', { class: 'small coupon-state', text: state }),
      el('td', {}, [c.state === 'used' ? null : el('button', { type: 'button', class: 'ghost', 'data-take-coupon': c.code, text: 'Take back' })]),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['Code', 'Customer', 'Off', 'Status', ''].map((h) => el('th', { text: h })))]), body]));
}

async function sendCoupon() {
  const email = document.getElementById('couponAccount').value;
  const amountText = document.getElementById('couponAmount').value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
  if (!email) { say('couponsMsg', 'err', 'Choose the customer first.'); return; }
  if (!/^\d+$/.test(amountText) || Number(amountText) < 1) { say('couponsMsg', 'err', 'Write the amount off in whole shillings, for example 500.'); return; }
  const body = { email, amount_cents: Number(amountText) * 100, expires_on: document.getElementById('couponEnds').value,
    code: document.getElementById('couponCode').value.trim(), note: document.getElementById('couponNote').value.trim() };
  if (!confirm('Send a ' + money(body.amount_cents) + ' coupon to ' + email + '?\n\nThey are emailed the code; it works only on their account.')) return;
  const button = document.getElementById('couponSendBtn');
  button.disabled = true;
  say('couponsMsg', '', 'Sending...');
  const data = await api('store_admin_send_coupon', body);
  button.disabled = false;
  if (!data.success) { say('couponsMsg', 'err', data.message || 'It could not be sent.'); return; }
  for (const id of ['couponAmount', 'couponEnds', 'couponCode', 'couponNote']) document.getElementById(id).value = '';
  say('couponsMsg', 'ok', 'Coupon ' + data.code + ' sent to ' + email + '.');
  drawCoupons(data.coupons);
}

async function takeCoupon(code) {
  if (!confirm('Take back coupon ' + code + '? It stops working (the customer is not emailed).')) return;
  const data = await api('store_admin_delete_coupon', { code });
  if (!data.success) { say('couponsMsg', 'err', data.message); return; }
  say('couponsMsg', 'ok', 'Coupon ' + code + ' taken back.');
  drawCoupons(data.coupons);
}

// ---- last-mile delivery fees (owner 2026-12-21) --------------------------------------------------------------------------
function feeText(cents) { return cents === null || cents === undefined ? '' : String(cents / 100); }

function deliveryRow(r) {
  return el('div', { class: 'dl-row' }, [
    el('input', { class: 'dl-region', maxlength: '60', placeholder: 'e.g. Nairobi', list: 'kenyaPlaces', value: r ? r.region : '', 'aria-label': 'Place: a town or a county' }),
    el('input', { class: 'dl-fee', 'data-kind': 'phone', inputmode: 'decimal', maxlength: '12', placeholder: 'Confirm first', value: r ? feeText(r.phone) : '', 'aria-label': 'Fee for a phone or small item, in KSh' }),
    el('input', { class: 'dl-fee', 'data-kind': 'laptop', inputmode: 'decimal', maxlength: '12', placeholder: 'Confirm first', value: r ? feeText(r.laptop) : '', 'aria-label': 'Fee for a laptop, in KSh' }),
    el('button', { type: 'button', class: 'ghost', 'data-remove-delivery': '1', text: 'Remove' }),
  ]);
}

function drawDelivery(data) {
  // (owner 2026-12-21) the towns and counties customers choose from, suggested while typing a place
  const places = clear(document.getElementById('kenyaPlaces'));
  for (const g of data.towns || []) {
    places.appendChild(el('option', { value: g.county, label: g.county + ' County' + ((data.county_wide || []).includes(g.county) ? ' (all its towns)' : '') }));
    for (const t of g.towns) if (t !== g.county) places.appendChild(el('option', { value: t, label: t + ' (' + g.county + ' County)' }));
  }
  const box = clear(document.getElementById('deliveryRows'));
  box.appendChild(el('div', { class: 'dl-row dl-head muted small' }, [el('span', { text: 'Place' }), el('span', { text: 'Phone or small item (KSh)' }), el('span', { text: 'Laptop (KSh)' }), el('span')]));
  for (const r of data.regions || []) box.appendChild(deliveryRow(r));
}

async function loadDelivery() {
  say('deliveryMsg', '', 'Loading...');
  const data = await api('store_admin_delivery_fees');
  if (!data.success) { say('deliveryMsg', 'err', data.message || 'The fees could not be loaded.'); return; }
  say('deliveryMsg', '', '');
  drawDelivery(data);
}

// ---- (owner 2026-12-28) the owner's one-time signature for the sale and delivery agreements ---------------------------------
const sig = { ctx: null, ink: 0, last: null };
function sigFit() {
  const canvas = document.getElementById('sigPad');
  const w = canvas.clientWidth, h = canvas.clientHeight;
  if (!w || !h) return;
  const r = window.devicePixelRatio || 1;
  canvas.width = Math.round(w * r);
  canvas.height = Math.round(h * r);
  sig.ctx = canvas.getContext('2d');
  sig.ctx.fillStyle = '#ffffff';
  sig.ctx.fillRect(0, 0, canvas.width, canvas.height);
  sig.ink = 0;
  sig.last = null;
}
function sigPoint(event) {
  const canvas = document.getElementById('sigPad');
  const b = canvas.getBoundingClientRect();
  const s = canvas.width / (b.width || 1);
  return { x: (event.clientX - b.left) * s, y: (event.clientY - b.top) * s, s };
}
function sigDown(event) {
  if (!sig.ctx) sigFit();
  if (!sig.ctx) return;
  event.preventDefault();
  try { event.currentTarget.setPointerCapture(event.pointerId); } catch (e) { /* old browsers */ }
  sig.last = sigPoint(event);
  sig.ctx.fillStyle = '#111827';
  sig.ctx.beginPath(); sig.ctx.arc(sig.last.x, sig.last.y, 1.3 * sig.last.s, 0, Math.PI * 2); sig.ctx.fill();
}
function sigMove(event) {
  if (!sig.last) return;
  event.preventDefault();
  const p = sigPoint(event);
  const c = sig.ctx;
  c.strokeStyle = '#111827'; c.lineWidth = 2.6 * p.s; c.lineCap = 'round'; c.lineJoin = 'round';
  c.beginPath(); c.moveTo(sig.last.x, sig.last.y); c.lineTo(p.x, p.y); c.stroke();
  sig.ink += Math.hypot(p.x - sig.last.x, p.y - sig.last.y) / p.s;
  sig.last = p;
}
function sigPng() {
  const canvas = document.getElementById('sigPad');
  const w = Math.min(canvas.width, 900);
  const h = Math.max(20, Math.round(canvas.height * w / canvas.width));
  const out = document.createElement('canvas');
  out.width = w; out.height = h;
  const c = out.getContext('2d');
  c.fillStyle = '#ffffff'; c.fillRect(0, 0, w, h);
  c.drawImage(canvas, 0, 0, w, h);
  return out.toDataURL('image/png');
}
function drawSignature(data) {
  const box = clear(document.getElementById('sigCurrent'));
  const s = data.signature;
  if (!s) { box.appendChild(el('div', { class: 'warn-box', text: 'No signature saved yet: buyers cannot sign their agreements on the website until you sign here.' })); return; }
  box.appendChild(el('div', { class: 'ok-box' }, [
    'Saved ' + when(s.saved_at) + ' as ' + s.name + ' · ' + (data.signed_count || 0) + ' agreement' + (data.signed_count === 1 ? '' : 's') + ' signed by buyers so far',
    el('img', { src: s.signature, alt: 'Your saved signature' })
  ]));
  const name = document.getElementById('sigName');
  if (!name.value) name.value = s.name;
}
async function loadSignature() {
  say('sigMsg', '', '');
  const data = await api('store_admin_signature');
  if (!data.success) { say('sigMsg', 'err', data.message || 'Your signature could not be loaded.'); return; }
  drawSignature(data);
  sigFit();
}
async function saveSignature() {
  const name = document.getElementById('sigName').value.trim();
  if (name.length < 2) { say('sigMsg', 'err', 'Write the name that goes beside your signature.'); return; }
  if (sig.ink <= 60) { say('sigMsg', 'err', 'Sign in the box with your finger, a pen or the mouse.'); return; }
  const button = document.getElementById('sigSaveBtn');
  button.disabled = true;
  say('sigMsg', '', 'Saving...');
  const data = await api('store_admin_save_signature', { name, signature: sigPng() });
  button.disabled = false;
  if (!data.success) { say('sigMsg', 'err', data.message || 'It could not be saved.'); return; }
  say('sigMsg', 'ok', 'Saved. Buyers can now sign their agreements on the website.');
  drawSignature(data);
  sigFit();
}
async function showAgreement(number, button) {
  button.disabled = true;
  const data = await api('store_admin_agreement', undefined, { number });
  const holder = button.parentNode;
  button.remove();
  if (!data.success) { holder.appendChild(el('div', { class: 'small', text: data.message || 'It could not be loaded.' })); return; }
  const a = data.agreement;
  if (!a.signed) { holder.appendChild(el('div', { class: 'small', text: 'Not signed.' })); return; }
  const part = (title, lines, url) => el('div', {}, [el('strong', { text: title }), el('div', { class: 'small', text: lines.filter(Boolean).join(' · ') }), url ? el('img', { src: url, alt: 'Signature: ' + title }) : null]);
  holder.appendChild(el('div', { class: 'ag-sigs' }, [
    part('Seller', [a.seller.name], a.seller.signature),
    part('Buyer', [a.buyer.name, a.buyer.id_no ? 'ID ' + a.buyer.id_no : ''], a.buyer.signature),
    a.witness ? part('Witness', [a.witness.name, a.witness.id_no ? 'ID ' + a.witness.id_no : '', a.witness.phone], a.witness.signature) : part('Witness', ['none on the website'], null)
  ]));
  holder.appendChild(el('div', { class: 'small muted', style: 'margin-top:6px', text: 'Signed ' + when(a.signed_at) + ' from ' + (a.ip || '?') + ' · fingerprint ' + a.fingerprint + ' · words of ' + a.terms_version }));
}

function addDeliveryRow() {
  const box = document.getElementById('deliveryRows');
  box.appendChild(deliveryRow(null));
  box.lastChild.querySelector('input').focus();
}

async function saveDelivery() {
  const regions = [];
  for (const row of document.querySelectorAll('#deliveryRows .dl-row:not(.dl-head)')) {
    const region = row.querySelector('.dl-region').value.trim();
    const fees = {};
    let typed = region !== '';
    for (const input of row.querySelectorAll('.dl-fee')) {
      const t = input.value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
      if (t === '') { fees[input.dataset.kind] = null; continue; }
      typed = true;
      if (!/^\d+(\.\d{1,2})?$/.test(t)) { say('deliveryMsg', 'err', (region || 'A place') + ': write the fee in shillings, for example 350, or leave it empty.'); return; }
      fees[input.dataset.kind] = Math.round(Number(t) * 100);
    }
    if (!typed) continue;   // an empty row
    if (region === '') { say('deliveryMsg', 'err', 'Give every place a name, or remove it.'); return; }
    regions.push(Object.assign({ region }, fees));
  }
  const button = document.getElementById('deliverySaveBtn');
  button.disabled = true;
  say('deliveryMsg', '', 'Saving...');
  const data = await api('store_admin_save_delivery_fees', { regions });
  button.disabled = false;
  if (!data.success) { say('deliveryMsg', 'err', data.message || 'They could not be saved.'); return; }
  drawDelivery(data);
  say('deliveryMsg', 'ok', 'Saved. The shop uses these fees from now on.');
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
    body.appendChild(el('tr', { 'data-search': [p.description || '', p.category || '', p.status === 'active' ? 'shown' : 'hidden', Object.values(p.options || {}).flat().map((c) => (c && c.label) || '').join(' ')].join(' ') }, [
      el('td', {}, [p.images.length ? el('img', { class: 'thumb', src: imageUrl(p.images[0]), alt: '' }) : el('span', { class: 'thumb' })]),
      el('td', {}, [el('strong', { text: p.name }), el('div', { class: 'muted small', text: (p.category ? p.category + ' · ' : '') + p.images.length + (p.images.length === 1 ? ' photo' : ' photos') + (p.shipping_time ? ' · ships: ' + p.shipping_time : '') + ' · ' + p.sold_orders + ' paid ' + (p.sold_orders === 1 ? 'order' : 'orders') }),
        el('div', { class: 'show-small' }, [pill(p.status, p.status === 'active' ? 'Shown' : 'Hidden')])]),   // (phone: the Shop column is hidden)
      el('td', {}, p.on_sale
        ? [el('div', { text: money(p.sale_price_cents) }), el('div', { class: 'muted small', text: 'Discount (was ' + money(p.price_cents) + ')' + (p.sale_ends ? ' until ' + p.sale_ends : '') })]
        : [el('div', { text: money(p.price_cents) }), p.sale_price_cents !== null ? el('div', { class: 'muted small', text: 'Discount ended' }) : null]),
      el('td', { text: p.stock === null ? 'Not counted' : String(p.stock) }),
      el('td', { class: 'hide-small' }, [pill(p.status, p.status === 'active' ? 'Shown' : 'Hidden')]),
      el('td', {}, [el('div', { class: 'row' }, [
        el('button', { type: 'button', class: 'small', 'data-edit-product': p.id, text: 'Edit' }),
        el('button', { type: 'button', class: 'small ghost', 'data-copy-product': p.id, text: 'Copy for chat' }),
        p.images.length ? el('a', { class: 'small', href: imageUrl(p.images[0]), target: '_blank', rel: 'noopener', text: 'Photo' }) : null,
      ])]),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['', 'Product', 'Price', 'Stock', 'Shop', ''].map((h) => el('th', { class: h === 'Shop' ? 'hide-small' : null, text: h })))]), body]));
  filterList('productsList', 'productsSearch');
}

function chatText(p) {
  const price = p.on_sale ? money(p.sale_price_cents) + ' (was ' + money(p.price_cents) + (p.sale_ends ? ', offer ends ' + p.sale_ends : '') + ')' : money(p.price_cents);
  return p.name + ' - ' + price + (p.description ? '\n\n' + p.description : '') + '\n\nSee it and order: ' + SHOP_URL + '#/p/' + p.id;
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
  draftReady = false;
  const p = id ? products.find((x) => x.id === id) : null;
  editing = { id: p ? p.id : null, images: p ? p.images.slice() : [], updatedAt: p ? p.updated_at : '' };
  document.getElementById('productTitle').textContent = p ? 'Edit ' + p.name : 'Add a product';
  document.getElementById('productName').value = p ? p.name : '';
  document.getElementById('productDescription').value = p ? p.description : '';
  document.getElementById('productCategory').value = p ? p.category || '' : '';
  document.getElementById('productShippingTime').value = p ? p.shipping_time || '' : '';
  const list = document.getElementById('categoryList');
  clear(list);
  [...new Set(products.map((x) => x.category).filter(Boolean))].sort((a, b) => a.localeCompare(b)).forEach((c) => list.appendChild(el('option', { value: c })));
  document.getElementById('productPrice').value = p ? String(p.price_cents / 100) : '';
  // an ended discount is not shown again (saving removes it)
  document.getElementById('productSalePrice').value = p && p.on_sale ? String(p.sale_price_cents / 100) : '';
  document.getElementById('productSaleEnds').value = p && p.on_sale && p.sale_ends ? p.sale_ends : '';
  document.getElementById('productStock').value = p && p.stock !== null ? String(p.stock) : '';
  document.getElementById('productStatus').value = p ? p.status : 'active';
  document.getElementById('productConfirmFirst').checked = !!(p && p.confirm_first);
  document.getElementById('productDeliveryKind').value = p ? p.delivery_kind || 'phone' : 'phone';
  drawOptions(p ? p.options || {} : {});
  loadPairPrices(p ? p.options || {} : {}, p ? p.price_cents : 0);
  document.getElementById('draftNote').hidden = !restoreDraft(p);
  document.getElementById('productDeleteBtn').hidden = !p;
  say('productMsg', '', '');
  drawPhotos();
  if (!document.getElementById('productDialog').open) document.getElementById('productDialog').showModal();
  draftReady = true;
}

function drawPhotos() {
  const box = clear(document.getElementById('productPhotos'));
  editing.images.forEach((id, i) => {
    box.appendChild(el('div', { class: 'photo' }, [
      el('img', { src: imageUrl(id), alt: 'Photo ' + (i + 1) }),
      el('span', { class: 'photo-no', text: 'Photo ' + (i + 1) }),
      el('div', { class: 'row' }, [
        i > 0 ? el('button', { type: 'button', class: 'ghost', 'data-photo-left': i, title: 'Move earlier', text: '←' }) : null,
        el('button', { type: 'button', class: 'danger', 'data-photo-remove': i, title: 'Remove', text: '✕' }),
      ]),
    ]));
  });
  if (editing.images.length === 0) box.appendChild(el('span', { class: 'muted small', text: 'No photos yet.' }));
  document.getElementById('productPhotoBtn').disabled = editing.images.length >= MAX_PHOTOS;
  refreshPhotoSelects();
  saveDraft();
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
  await uploadPhotos(files);
}

/** Photos pasted (Ctrl+V) into the product window: only pictures are taken; pasted text goes into the field as usual. */
function pastePhotos(event) {
  const files = Array.from((event.clipboardData && event.clipboardData.files) || []).filter((f) => /^image\//.test(f.type));
  if (files.length === 0) {
    if (event.clipboardData && /<img\b/i.test(event.clipboardData.getData('text/html') || '') && !event.clipboardData.getData('text/plain')) {
      say('productMsg', 'err', 'That picture could not be pasted from the web page. Save it to your computer first, then add it with "+ Add photos" (or drag it here).');
    }
    return;
  }
  event.preventDefault();
  uploadPhotos(files);
}

/** Photos dragged from the computer onto the product window. */
function dropPhotos(event) {
  event.preventDefault();
  const files = Array.from((event.dataTransfer && event.dataTransfer.files) || []).filter((f) => /^image\//.test(f.type));
  if (files.length === 0) { say('productMsg', 'err', 'Drop photo files (JPEG, PNG or WebP).'); return; }
  uploadPhotos(files);
}

async function uploadPhotos(files) {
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
  // with a price table, the price at the top is the cheapest mix (each mix = its difference from it)
  const pairs = readPairPrices();
  if (typeof pairs === 'string') { say('productMsg', 'err', pairs); return; }
  if (pairs) document.getElementById('productPrice').value = String(Math.min(...pairs.map((x) => x.price_cents)) / 100);
  const priceText = document.getElementById('productPrice').value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
  if (!/^\d+(\.\d{1,2})?$/.test(priceText)) { say('productMsg', 'err', 'Write the price in shillings, for example 4500 or 4500.50.'); return; }
  const saleText = document.getElementById('productSalePrice').value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
  if (saleText !== '' && !/^\d+(\.\d{1,2})?$/.test(saleText)) { say('productMsg', 'err', 'Write the discounted price in shillings, for example 3999, or leave it empty.'); return; }
  if (saleText !== '' && Math.round(Number(saleText) * 100) >= Math.round(Number(priceText) * 100)) { say('productMsg', 'err', 'The discounted price must be below the usual price.'); return; }
  const saleEnds = document.getElementById('productSaleEnds').value;
  const stockText = document.getElementById('productStock').value.trim();
  if (stockText !== '' && !/^\d+$/.test(stockText)) { say('productMsg', 'err', 'Stock is a whole number, or leave it empty.'); return; }
  const body = {
    name: document.getElementById('productName').value,
    description: document.getElementById('productDescription').value,
    category: document.getElementById('productCategory').value,
    shipping_time: document.getElementById('productShippingTime').value.trim(),
    price_cents: Math.round(Number(priceText) * 100),
    stock: stockText === '' ? null : Number(stockText),
    sale_price_cents: saleText === '' ? null : Math.round(Number(saleText) * 100),
    sale_ends: saleText === '' ? '' : saleEnds,
    status: document.getElementById('productStatus').value,
    confirm_first: document.getElementById('productConfirmFirst').checked,
    delivery_kind: document.getElementById('productDeliveryKind').value,
    images: editing.images,
  };
  const options = readOptions();
  if (typeof options === 'string') { say('productMsg', 'err', options); return; }
  if (pairs) {
    options.prices = pairs.map((x) => Object.assign({}, x.combo, { extra_cents: x.price_cents - body.price_cents }));
    for (const group of pairGroups()) for (const c of options[group] || []) c.extra_cents = 0;
  }
  body.options = options;
  if (editing.id) body.id = editing.id;
  const button = document.getElementById('productSaveBtn');
  button.disabled = true;
  say('productMsg', '', 'Saving...');
  const data = await api('store_admin_save_product', body);
  button.disabled = false;
  if (!data.success) { say('productMsg', 'err', data.message || 'It could not be saved.'); return; }
  draftReady = false;
  forgetDraft(editing.id);   // saved: nothing left to keep
  document.getElementById('productDialog').close();
  say('productsMsg', 'ok', 'Saved "' + body.name.trim() + '".');
  loadProducts();
  refreshOverview();
}

const OPTION_BOXES = { storage: 'optStorage', ram: 'optRam', version: 'optVersion', colour: 'optColour' };   // the groups the owner types in (condition is ticked)
const OPTION_TYPED = [['storage', 'optStorage', 'Storage'], ['ram', 'optRam', 'RAM'], ['version', 'optVersion', 'Version'], ['colour', 'optColour', 'Colour']];
// ---- choices (storage, RAM, version, colour, condition) ----------------------------------------------------------------------------------
function centsText(cents) { return cents ? String(cents / 100) : ''; }
/** "80% new", "Good", "Used": how a condition shows (owner 2026-12-21: "80% new", not "80% condition"). */
function conditionText(label) { return /^\d+%$/.test(label) ? label + ' new' : label; }

// ---- a price for each mix of choices (owner 2026-12-21 storage + condition; 2026-12-28 any groups, e.g. storage + colour) ----
const PRICE_GROUPS = [['storage', 'Storage'], ['ram', 'RAM'], ['version', 'Version'], ['colour', 'Colour'], ['condition', 'Condition']];
const MAX_PRICE_ROWS = 400;   // the server's limit too
let pairValues = {};   // "storage=128GB\u001Fcolour=Blue" => the price typed, kept while choices change
function pairKey(row, groups) { return groups.map((g) => g + '=' + row[g]).join('\u001F'); }
/** The choices of a group as they are in the editor now (typed names, or the ticked conditions). */
function groupChoices(group) {
  if (group === 'condition') return [...document.querySelectorAll('#optCondition .cond-on')].filter((c) => c.checked).map((c) => c.dataset.label);
  const seen = new Set();
  return [...document.querySelectorAll('#' + OPTION_BOXES[group] + ' .opt-label')].map((i) => i.value.trim()).filter((s) => s !== '' && !seen.has(s) && seen.add(s));
}
/** The groups ticked for the table, in the shop's order. */
function pairGroups() { return [...document.querySelectorAll('#pairGroups .pair-group')].filter((c) => c.checked).map((c) => c.dataset.group); }
function choiceText(group, label) { return group === 'condition' ? conditionText(label) : label; }
/** The price typed for a mix; a mix not typed yet takes the price of a smaller mix it contains (e.g. 512GB 80% new -> 512GB 80% new Blue). */
function pairValue(row, groups) {
  const key = pairKey(row, groups);
  if (key in pairValues) return pairValues[key];
  const parts = new Set(key.split('\u001F'));
  let best = '', bestSize = 0;
  for (const k of Object.keys(pairValues)) {
    const kp = k.split('\u001F');
    if (pairValues[k] !== '' && kp.length > bestSize && kp.length < parts.size && kp.every((p) => parts.has(p))) { best = pairValues[k]; bestSize = kp.length; }
  }
  return best;
}

function drawPairPrices() {
  const on = document.getElementById('pairPricesOn').checked;
  document.getElementById('pairPricesBox').hidden = !on;
  const groups = on ? pairGroups() : [];
  const dialog = document.getElementById('productDialog');
  for (const [g] of PRICE_GROUPS) dialog.classList.toggle('pg-' + g, groups.length >= 2 && groups.includes(g));
  const box = clear(document.getElementById('pairPrices'));
  if (!on) return;
  if (groups.length < 2) { box.appendChild(el('p', { class: 'muted small', text: 'Tick at least two groups above, for example Storage and Colour.' })); return; }
  const lists = groups.map((g) => groupChoices(g));
  const empty = groups.filter((g, i) => !lists[i].length);
  if (empty.length) {
    box.appendChild(el('p', { class: 'muted small', text: 'Add the ' + empty.map((g) => PRICE_GROUPS.find((x) => x[0] === g)[1].toLowerCase()).join(' and ') + ' choices above: a box for each mix shows here.' }));
    return;
  }
  // the last group ticked is the columns; every mix of the others is a row
  const colGroup = groups[groups.length - 1], cols = lists[lists.length - 1];
  let rows = [{}];
  groups.slice(0, -1).forEach((g, i) => { rows = rows.flatMap((r) => lists[i].map((label) => Object.assign({}, r, { [g]: label }))); });
  if (rows.length * cols.length > MAX_PRICE_ROWS) {
    box.appendChild(el('p', { class: 'msg err', text: 'That is ' + rows.length * cols.length + ' prices: at most ' + MAX_PRICE_ROWS + '. Untick a group or remove some choices.' }));
    return;
  }
  const head = el('tr', {}, [el('th', { text: '' })].concat(cols.map((c) => el('th', { text: choiceText(colGroup, c) }))));
  const body = rows.map((r) => {
    const rowWords = groups.slice(0, -1).map((g) => choiceText(g, r[g])).join(' · ');
    return el('tr', {}, [el('th', { text: rowWords })].concat(cols.map((c) => {
      const combo = Object.assign({}, r, { [colGroup]: c });
      const words = groups.map((g) => choiceText(g, combo[g])).join(' ');
      return el('td', {}, [el('input', { class: 'pair-price', inputmode: 'decimal', maxlength: '12', placeholder: 'Not sold', value: pairValue(combo, groups),
        'data-key': pairKey(combo, groups), 'data-combo': JSON.stringify(combo), 'data-words': words, 'aria-label': 'Price of ' + words + ' in KSh' })]);
    })));
  });
  box.appendChild(el('table', {}, [el('thead', {}, [head]), el('tbody', {}, body)]));
}

/** Turning the table on with no group ticked: tick the groups that have two or more choices (at least storage + condition). */
function pairTableTurnedOn() {
  if (!document.getElementById('pairPricesOn').checked || pairGroups().length) return;
  let pick = PRICE_GROUPS.map((x) => x[0]).filter((g) => groupChoices(g).length >= 2);
  if (pick.length < 2) pick = ['storage', 'condition'];
  for (const c of document.querySelectorAll('#pairGroups .pair-group')) c.checked = pick.includes(c.dataset.group);
}

/** Typing in the editor: keep the prices typed, and redraw the table when the choices change. */
function productEdited(event) {
  const t = event.target;
  if (t.classList && t.classList.contains('pair-price')) pairValues[t.dataset.key] = t.value;
  else if (t.id === 'pairPricesOn' || (t.classList && (t.classList.contains('cond-on') || t.classList.contains('pair-group') || t.classList.contains('opt-label')))) {
    if (t.id === 'pairPricesOn') pairTableTurnedOn();
    drawPairPrices();
  }
  const colourRow = t.closest && t.closest('.colour-row');
  if (colourRow) paintColour(colourRow);
  saveDraft();
}

/** The prices typed: [{combo, price_cents}], or the problem in words; null when the table is off. */
function readPairPrices() {
  if (!document.getElementById('pairPricesOn').checked) return null;
  if (pairGroups().length < 2) return 'Tick at least two groups for the price table (for example Storage and Colour), or untick the table.';
  const inputs = document.querySelectorAll('#pairPrices .pair-price');
  if (!inputs.length) return 'The price table is not complete: add the choices of the groups you ticked, or untick the table.';
  const out = [];
  for (const input of inputs) {
    const t = input.value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
    if (t === '') continue;
    if (!/^\d+(\.\d{1,2})?$/.test(t) || Number(t) <= 0) return input.dataset.words + ': write the price in shillings, for example 30000, or leave it empty if you do not sell it.';
    out.push({ combo: JSON.parse(input.dataset.combo), price_cents: Math.round(Number(t) * 100) });
  }
  if (!out.length) return 'Write at least one price in the price table, or untick it.';
  return out;
}

function optionRow(group, label, extra, imageId) {
  const photo = group === 'colour' ? el('select', { class: 'opt-photo', 'aria-label': 'Photo shown for this colour' }) : null;
  if (photo) fillPhotoSelect(photo, imageId || null);
  const name = el('input', { class: 'opt-label', maxlength: '40', placeholder: group === 'storage' ? 'e.g. 256GB' : group === 'ram' ? 'e.g. 8GB' : group === 'version' ? 'e.g. UK version' : 'e.g. Mint green', value: label || '', 'aria-label': group === 'storage' ? 'Storage size' : group === 'ram' ? 'RAM size' : group === 'version' ? 'Version' : 'Colour' });
  const row = el('div', { class: 'opt-row' + (photo ? ' colour-row' : ''), 'data-group': group }, [
    photo ? el('div', { class: 'opt-name' }, [el('span', { class: 'opt-dot unknown', 'aria-hidden': 'true' }), name]) : name,
    el('input', { class: 'opt-extra', inputmode: 'decimal', placeholder: 'Price difference', value: centsText(extra), 'aria-label': 'Price difference in KSh' }),
    photo ? el('div', { class: 'opt-photo-wrap' }, [photo, el('img', { class: 'opt-thumb', alt: '', hidden: true })]) : null,
    el('button', { type: 'button', class: 'ghost', 'data-remove-option': '1', text: 'Remove' }),
  ]);
  if (photo) paintColour(row);
  return row;
}

// ---- colour dots (owner 2026-12-21): the colour typed, shown as a dot, next to the photo chosen for it ----------------------
// (the same words the shop's colour dots know; other names are tried as CSS colours: "Blue", "Midnight green" -> green)
// (2026-12-28) "titanium", "metallic"... only name the finish: "Black Titanium" is black, "Blue Titanium" blue; alone they are grey
const COLOUR_WORDS = { mint: '#98e0c2', cream: '#efe6d2', graphite: '#4a4b52', midnight: '#1f2937', starlight: '#f2ead9',
  champagne: '#e9d8b4', bronze: '#a97142', burgundy: '#7f1d2d', rosegold: '#e8b7a6', spacegrey: '#5b5d63', spacegray: '#5b5d63', phantomblack: '#1c1c1e', pinkgold: '#e8c4b8',
  naturaltitanium: '#a8a296', deserttitanium: '#bfa48f', whitetitanium: '#ecebe6', blacktitanium: '#3b3b3d', bluetitanium: '#3f4b5c', natural: '#a8a296' };
const FINISH_WORDS = { titanium: '#8a8a8f', metallic: '#8a8a8f', steel: '#8a8a8f', aluminium: '#b8bcc2', aluminum: '#b8bcc2', matte: null, glossy: null };
function swatchColour(label) {
  const all = String(label || '').toLowerCase().replace(/[^a-z ]/g, ' ').split(/\s+/).filter(Boolean);
  const joined = all.join('');
  if (COLOUR_WORDS[joined]) return COLOUR_WORDS[joined];
  const words = all.filter((w) => !(w in FINISH_WORDS));
  const plain = words.join('');
  if (plain && COLOUR_WORDS[plain]) return COLOUR_WORDS[plain];
  for (const w of words) if (COLOUR_WORDS[w]) return COLOUR_WORDS[w];
  for (const t of (plain ? [plain] : []).concat(words.slice().reverse())) if (window.CSS && CSS.supports && CSS.supports('color', t)) return t;
  for (const w of all) if (FINISH_WORDS[w]) return FINISH_WORDS[w];
  return null;
}
function paintColour(row) {
  const dot = row.querySelector('.opt-dot');
  const label = row.querySelector('.opt-label').value.trim();
  const colour = swatchColour(label);
  dot.className = 'opt-dot' + (colour ? '' : ' unknown');
  dot.style.background = colour || '';
  dot.title = colour ? label : (label ? 'No dot for "' + label + '": customers see the name only' : '');
  const select = row.querySelector('.opt-photo');
  const thumb = row.querySelector('.opt-thumb');
  if (select && thumb) {
    if (select.value) thumb.src = imageUrl(Number(select.value));
    thumb.hidden = !select.value;
  }
}

// ---- unsaved product drafts (owner 2026-12-21): what is typed is kept on this computer until it is saved -------------------
const DRAFT_PREFIX = 'nexapos_admin_product_draft_';
const DRAFT_FIELDS = ['productName', 'productDescription', 'productCategory', 'productShippingTime', 'productPrice', 'productSalePrice', 'productSaleEnds', 'productStock', 'productStatus', 'productDeliveryKind'];
let draftReady = false;   // false while a product is being opened (filling the form is not typing)
function draftKey(id) { return DRAFT_PREFIX + (id || 'new'); }
function readDraft(id) {
  try { const d = JSON.parse(localStorage.getItem(draftKey(id)) || 'null'); return d && typeof d === 'object' && d.fields ? d : null; } catch (e) { return null; }
}
function forgetDraft(id) { try { localStorage.removeItem(draftKey(id)); } catch (e) { /* storage off */ } }

function saveDraft() {
  if (!draftReady || !editing || !document.getElementById('productDialog').open) return;
  const fields = {};
  for (const id of DRAFT_FIELDS) fields[id] = document.getElementById(id).value;
  fields.productConfirmFirst = document.getElementById('productConfirmFirst').checked;
  const typed = {};
  for (const [group, id] of OPTION_TYPED) {
    typed[group] = [...document.getElementById(id).children].map((row) => ({
      label: row.querySelector('.opt-label').value, extra: row.querySelector('.opt-extra').value,
      photo: row.querySelector('.opt-photo') ? row.querySelector('.opt-photo').value : '',
    }));
  }
  const conditions = [...document.querySelectorAll('#optCondition .cond-row')].map((row) => ({
    label: row.querySelector('.cond-on').dataset.label, on: row.querySelector('.cond-on').checked, extra: row.querySelector('.opt-extra').value,
  }));
  const draft = { saved_at: Date.now(), updated_at: editing.updatedAt || '', fields, typed, conditions,
    pairs_on: document.getElementById('pairPricesOn').checked, pair_groups: pairGroups(), pairs: Object.assign({}, pairValues), images: editing.images.slice() };
  try { localStorage.setItem(draftKey(editing.id), JSON.stringify(draft)); } catch (e) { /* storage full or off: no draft */ }
}

/** Puts back what was typed and not saved (for a product: only if nobody saved it since). True when a draft was put back. */
function restoreDraft(p) {
  const d = readDraft(p ? p.id : null);
  if (!d) return false;
  const age = Date.now() - Number(d.saved_at || 0);
  if (!(age >= 0 && age < 14 * 86400e3) || (p && d.updated_at !== p.updated_at)) { forgetDraft(p ? p.id : null); return false; }
  for (const id of DRAFT_FIELDS) if (typeof d.fields[id] === 'string') document.getElementById(id).value = d.fields[id];
  document.getElementById('productConfirmFirst').checked = !!d.fields.productConfirmFirst;
  // photos added but not saved are deleted by the server after a day: an older draft keeps the product's own photos
  const photosKept = age < 20 * 3600e3;
  if (photosKept && Array.isArray(d.images)) editing.images = d.images.filter((x) => Number.isInteger(x)).slice(0, MAX_PHOTOS);
  for (const [group, id] of OPTION_TYPED) {
    const box = clear(document.getElementById(id));
    for (const c of (d.typed && d.typed[group]) || []) {
      const row = optionRow(group, String(c.label || ''), 0, Number(c.photo) || null);
      row.querySelector('.opt-extra').value = String(c.extra || '');
      box.appendChild(row);
    }
  }
  for (const c of d.conditions || []) {
    const check = [...document.querySelectorAll('#optCondition .cond-on')].find((x) => x.dataset.label === c.label);
    if (!check) continue;
    check.checked = !!c.on;
    check.closest('.cond-row').querySelector('.opt-extra').value = String(c.extra || '');
  }
  // (a draft from before 2026-12-28 kept "128GB\u001F80%" for storage + condition)
  const oldDraft = !Array.isArray(d.pair_groups);
  pairValues = {};
  for (const [k, v] of Object.entries(d.pairs && typeof d.pairs === 'object' ? d.pairs : {})) {
    const parts = k.split('\u001F');
    pairValues[oldDraft && parts.length === 2 && !k.includes('=') ? 'storage=' + parts[0] + '\u001Fcondition=' + parts[1] : k] = String(v);
  }
  setPairGroups(oldDraft ? (d.pairs_on ? ['storage', 'condition'] : []) : d.pair_groups);
  document.getElementById('pairPricesOn').checked = !!d.pairs_on;
  drawPairPrices();
  document.getElementById('draftText').textContent = 'Not saved yet: this is what you typed ' + when(new Date(d.saved_at).toISOString().slice(0, 19).replace('T', ' ')) + '. Save it to put it in the shop.'
    + (!photosKept && Array.isArray(d.images) && d.images.length ? ' Photos you added then must be added again.' : '');
  return true;
}

function discardDraft() {
  forgetDraft(editing ? editing.id : null);
  openProduct(editing ? editing.id : null);
}

/** "No photo", "Photo 1", "Photo 2"... (the product's photos as they are now); the chosen photo is kept if it is still there. */
function fillPhotoSelect(select, imageId) {
  clear(select);
  select.appendChild(el('option', { value: '', text: 'No photo' }));
  editing.images.forEach((id, i) => select.appendChild(el('option', { value: String(id), text: 'Photo ' + (i + 1) })));
  select.value = imageId && editing.images.includes(imageId) ? String(imageId) : '';
}

function refreshPhotoSelects() {
  for (const select of document.querySelectorAll('#optColour .opt-photo')) { fillPhotoSelect(select, Number(select.value) || null); paintColour(select.closest('.opt-row')); }
}

function addOptionRow(group) {
  const box = document.getElementById(OPTION_BOXES[group]);
  box.appendChild(optionRow(group, '', 0));
  box.lastChild.querySelector('input').focus();
}

function drawOptions(options) {
  for (const [group, id] of OPTION_TYPED) {
    const box = clear(document.getElementById(id));
    for (const c of options[group] || []) box.appendChild(optionRow(group, c.label, c.extra_cents, c.image_id));
  }
  const conditions = clear(document.getElementById('optCondition'));
  const have = {};
  for (const c of options.condition || []) have[c.label] = c;
  for (const label of CONDITIONS) {
    const check = el('input', { type: 'checkbox', class: 'cond-on', 'data-label': label });
    check.checked = !!have[label];
    conditions.appendChild(el('div', { class: 'opt-row cond-row' }, [
      el('label', { class: 'check', style: 'margin:0' }, [check, ' ' + conditionText(label)]),
      el('input', { class: 'opt-extra', inputmode: 'decimal', placeholder: 'Price difference', value: have[label] ? centsText(have[label].extra_cents) : '', 'aria-label': 'Price difference for ' + (label === 'Used' ? 'used' : conditionText(label)) }),
    ]));
  }
}

function setPairGroups(groups) {
  for (const c of document.querySelectorAll('#pairGroups .pair-group')) c.checked = groups.includes(c.dataset.group);
}

/** The price table of a product as typed prices (its usual price plus each mix's difference). */
function loadPairPrices(options, priceCents) {
  pairValues = {};
  const rows = options.prices || [];
  const groups = rows.length ? PRICE_GROUPS.map((x) => x[0]).filter((g) => g in rows[0]) : [];
  for (const row of rows) pairValues[pairKey(row, groups)] = String((priceCents + row.extra_cents) / 100);
  setPairGroups(groups);
  document.getElementById('pairPricesOn').checked = !!rows.length;
  drawPairPrices();
}

/** The choices as the server wants them, or the problem in words. */
function readOptions() {
  function cents(text, what) {
    const t = text.replace(/[,\s]/g, '').replace(/^ksh/i, '');
    if (t === '') return 0;
    if (!/^[-+]?\d+(\.\d{1,2})?$/.test(t)) return what + ': write the price difference in shillings, e.g. 5000 or -2000.';
    return Math.round(Number(t) * 100);
  }
  const out = {};
  for (const [group, id, words] of OPTION_TYPED) {
    const list = [];
    for (const row of document.getElementById(id).children) {
      const label = row.querySelector('.opt-label').value.trim();
      const extraText = row.querySelector('.opt-extra').value;
      if (label === '' && extraText.trim() === '') continue;
      if (label === '') return words + ': give every choice a name, or remove it.';
      const extra = cents(extraText, words + ' ' + label);
      if (typeof extra === 'string') return extra;
      const photo = row.querySelector('.opt-photo');
      list.push(Object.assign({ label, extra_cents: extra }, photo && photo.value ? { image_id: Number(photo.value) } : {}));
    }
    out[group] = list;
  }
  const conditions = [];
  for (const row of document.getElementById('optCondition').children) {
    const check = row.querySelector('.cond-on');
    if (!check.checked) continue;
    const extra = cents(row.querySelector('.opt-extra').value, 'Condition ' + check.dataset.label);
    if (typeof extra === 'string') return extra;
    conditions.push({ label: check.dataset.label, extra_cents: extra });
  }
  out.condition = conditions;
  return out;
}

async function deleteProduct() {
  if (!editing || !editing.id) return;
  const name = document.getElementById('productName').value.trim();
  if (!confirm('Delete "' + name + '" from the shop? Its photos are deleted too. Orders that have it keep its name and price.')) return;
  const data = await api('store_admin_delete_product', { id: editing.id });
  if (!data.success) { say('productMsg', 'err', data.message || 'It could not be deleted.'); return; }
  draftReady = false;
  forgetDraft(editing.id);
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
      el('td', {}, [
        el('div', { class: 'pre', text: r.auto ? 'Automatic rating (no review within 5 days of delivery)' : (r.body || '(no text)') }),
        (r.images || []).length ? el('div', { class: 'review-photos' }, r.images.map((id) => privatePhoto(id))) : null,
        el('div', { class: 'muted small', text: [r.username ? '@' + r.username + ' (shown as ' + r.shown_as + ')' : '', r.name, r.email].filter(Boolean).join(' · ') }),
      ]),
      el('td', {}, [pill(r.status, r.status === 'visible' ? 'Shown' : 'Hidden')]),
      el('td', {}, [el('div', { class: 'row' }, [
        el('button', { type: 'button', class: 'small ghost', 'data-review': r.id, 'data-do': r.status === 'visible' ? 'hide' : 'show', text: r.status === 'visible' ? 'Hide' : 'Show' }),
        el('button', { type: 'button', class: 'small danger', 'data-review': r.id, 'data-do': 'delete', text: 'Delete' }),
      ])]),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['Product', 'Stars', 'Review', 'Shop', ''].map((h) => el('th', { text: h })))]), body]));
  filterList('reviewsList', 'reviewsSearch');
}

// ---- the review emails sent (owner 2026-12-28: "If I have sent review request show them so that I can see pending ones
// and completed ones") ------------------------------------------------------------------------------------------------------
let reviewView = 'reviews';
let requestOrders = [];

function showReviewView(name) {
  reviewView = name;
  for (const button of document.querySelectorAll('#reviewViews button')) button.classList.toggle('on', button.dataset.reviewView === name);
  document.getElementById('reviewsList').hidden = name !== 'reviews';
  document.getElementById('reviewRequestsList').hidden = name === 'reviews';
  document.getElementById('reviewsSearch').placeholder = name === 'reviews' ? 'Search reviews (product, customer, words...)' : 'Search (order, customer, email, product...)';
  say('reviewsMsg', '', '');
  if (name === 'reviews') loadReviews();
  loadReviewRequests();
}

/** One item of a request, as the owner reads it. */
function requestItemWords(i) {
  if (i.state === 'written') return ['✓', 'written', i.name + ' - ' + '★'.repeat(i.rating) + '☆'.repeat(5 - i.rating) + ' on ' + when(i.reviewed_at)];
  if (i.state === 'auto') return ['…', 'auto', i.name + ' - not written yet (5 automatic stars after 5 days; they can still write one)'];
  if (i.state === 'gone') return ['–', 'gone', i.name + ' - deleted from the shop, cannot be reviewed'];
  return ['…', 'waiting', i.name + ' - not reviewed yet'];
}

async function loadReviewRequests() {
  const data = await api('store_admin_review_requests');
  if (data.success) {
    document.getElementById('rvWaitingCount').textContent = data.waiting ? String(data.waiting) : '';
    document.getElementById('rvReviewedCount').textContent = data.reviewed ? String(data.reviewed) : '';
    requestOrders = data.requests.map((r) => r.order);
  }
  if (reviewView === 'reviews') return;   // (on the Reviews view only the counts on the buttons are wanted)
  const list = clear(document.getElementById('reviewRequestsList'));
  if (!data.success) { say('reviewsMsg', 'err', data.message || 'The review emails could not be loaded.'); return; }
  const rows = data.requests.filter((r) => r.state === reviewView);
  if (rows.length === 0) {
    list.appendChild(el('div', { class: 'empty', text: reviewView === 'waiting'
      ? (data.requests.length ? 'Nothing waiting: every buyer you emailed has reviewed what they bought.' : 'No review emails sent yet. They go when you mark an order Delivered, or record a past sale.')
      : 'No buyer has reviewed everything from a review email yet.' }));
    return;
  }
  const body = el('tbody');
  for (const r of rows) {
    const o = r.order;
    const buyer = (o.customer && o.customer.name) || (o.delivery && o.delivery.name) || '';
    const email = (o.customer && o.customer.email) || '';
    const sentAgo = (Date.now() - new Date(String(r.sent_at).replace(' ', 'T') + 'Z').getTime()) / 60000;
    body.appendChild(el('tr', { class: 'click', 'data-order': r.number, tabindex: '0', title: 'Open order ' + r.number }, [
      el('td', {}, [el('strong', { text: r.number }), el('div', { class: 'muted small', text: 'Emailed ' + when(r.sent_at) })]),
      el('td', {}, [el('div', { text: buyer || email }), buyer && email ? el('div', { class: 'muted small', text: email }) : null]),
      el('td', {}, [el('ul', { class: 'rv-items' }, r.items.map((i) => {
        const w = requestItemWords(i);
        return el('li', {}, [el('span', { class: 'rv-mark ' + w[1], 'aria-hidden': 'true', text: w[0] }), el('span', { class: 'small', text: w[2] })]);
      }))]),
      el('td', {}, [r.state === 'waiting'
        ? pill('requested', r.written ? r.waiting + ' of ' + (r.waiting + r.written) + ' waiting' : 'Waiting')
        : pill('delivered', 'Reviewed')]),
      el('td', {}, [r.state === 'waiting' && o.status === 'delivered'
        ? el('button', { type: 'button', class: 'small ghost', 'data-resend-review': r.number, disabled: sentAgo < 10 ? 'disabled' : null,
          title: sentAgo < 10 ? 'Sent less than 10 minutes ago' : 'Email the buyer the review request again', text: 'Send again' })
        : null]),
    ]));
  }
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['Order', 'Buyer', 'Items', 'Review', ''].map((h) => el('th', { text: h })))]), body]));
  filterList('reviewRequestsList', 'reviewsSearch');
}

async function reviewAction(id, what) {
  if (what === 'delete' && !confirm('Delete this review for good?')) return;
  const data = await api('store_admin_review', { id, do: what });
  say('reviewsMsg', data.success ? 'ok' : 'err', data.success ? (what === 'delete' ? 'Review deleted.' : what === 'hide' ? 'Review hidden from the shop.' : 'Review shown in the shop.') : data.message);
  loadReviews();
}

// ---- one customer's page (owner 2026-12-21: "click ... and see how many orders they have made ... cancel order requests ...
// orders made outside the shop that I've emailed the users make them show") ------------------------------------------------
let customerOrders = [];
let openCustomerId = null;

function reviewMailWords(o) {
  if (o.review_mail_at) return 'Review email sent ' + when(o.review_mail_at) + '.';
  if (o.payment !== 'manual') return '';
  if (o.has_account === false) return 'No email yet: attach the sale to the buyer\'s account once they sign up.';
  if (o.status !== 'delivered') return 'The review email goes when you mark it delivered.';
  return 'No review email sent (you unticked it, or the buyer had already reviewed it).';
}

async function openCustomer(id) {
  const c = (document.getElementById('customersList')._customers || []).find((x) => x.id === id);
  if (!c) return;
  openCustomerId = id;
  document.getElementById('customerTitle').textContent = c.name || c.email;
  const head = clear(document.getElementById('customerHead'));
  head.appendChild(el('div', { class: 'pre', text: [c.email, [c.phone, c.town].filter(Boolean).join(' · '), (c.username ? 'Username ' + c.username + ' · ' : '') + 'Joined ' + when(c.created_at) + (c.last_seen_at ? ' · last seen ' + when(c.last_seen_at) : ' · has not signed in yet')].filter(Boolean).join('\n') }));
  head.appendChild(el('div', { class: 'row', style: 'margin-top:10px' }, [el('button', { type: 'button', class: 'ghost', 'data-coupon-for': c.email, text: 'Give a coupon' })]));
  say('customerMsg', '', '');
  document.getElementById('customerDialog').showModal();
  await loadCustomerOrders();
}

async function loadCustomerOrders() {
  const box = clear(document.getElementById('customerOrders'));
  const stats = clear(document.getElementById('customerStats'));
  box.appendChild(el('p', { class: 'muted small', text: 'Loading the orders...' }));
  const data = await api('store_admin_orders', undefined, { status: '', customer: String(openCustomerId) });
  clear(box);
  if (!data.success) { say('customerMsg', 'err', data.message || 'The orders could not be loaded.'); return; }
  customerOrders = data.orders;
  const paid = data.orders.reduce((sum, o) => sum + (o.status === 'cancelled' ? 0 : (o.paid_cents || 0)), 0);
  const outside = data.orders.filter((o) => o.payment === 'manual').length;
  const requests = data.orders.filter((o) => o.status === 'requested').length;
  const cancelled = data.orders.filter((o) => o.status === 'cancelled').length;
  [[String(data.orders.length), data.orders.length === 1 ? 'Order' : 'Orders'], [String(outside), 'Outside the shop'], [String(requests), requests === 1 ? 'Request to confirm' : 'Requests to confirm'], [money(paid), 'Paid'], [String(cancelled), 'Cancelled']]
    .forEach((s) => stats.appendChild(el('div', { class: 'cust-stat' }, [el('strong', { text: s[0] }), el('span', { class: 'muted small', text: s[1] })])));
  if (data.orders.length === 0) { box.appendChild(el('div', { class: 'empty', text: 'No orders yet.' })); return; }
  const copies = copiesOf(data.orders);
  if (Object.keys(copies).length) say('customerMsg', 'err', Object.keys(copies).length === 1 ? 'One sale is recorded twice: delete the copy below.' : Object.keys(copies).length + ' sales are recorded twice: delete the copies below.');
  for (const o of data.orders) {
    box.appendChild(el('div', { class: 'cust-order click', 'data-order': o.number, tabindex: '0', title: 'Open order ' + o.number }, [
      el('div', { class: 'cust-order-top' }, [el('strong', { text: o.number }), pill(o.status, o.status_label || undefined), el('strong', { class: 'cust-total', text: money(o.total_cents) })]),
      el('div', { class: 'muted small', text: when(o.created_at) + ' · ' + (o.payment === 'paystack' ? 'Paystack' : (o.payment === 'manual' ? 'Recorded by you (outside the shop)' : 'Order request')) }),
      el('div', { class: 'small', text: o.items.map((i) => i.quantity + ' × ' + i.name).join(', ') }),
      reviewMailWords(o) ? el('div', { class: 'muted small', text: reviewMailWords(o) }) : null,
      copies[o.number] ? el('div', { class: 'warn-box', style: 'margin:4px 0 0' }, ['Looks like a copy of ' + copies[o.number] + ' (same day, items and price). ',
        el('button', { type: 'button', class: 'danger small', 'data-delete-sale': o.number, text: 'Delete this copy' })]) : null,
      o.can_cancel ? el('div', { class: 'row', style: 'margin-top:6px' }, [el('button', { type: 'button', class: 'danger small', 'data-cancel-order': o.number, text: o.status === 'requested' ? 'Cancel this request' : 'Cancel this order' })]) : null,
    ]));
  }
}

/** Cancel an order request (or an unpaid order) from its row or its page: the customer is emailed, the stock goes back. */
async function cancelOrder(number) {
  const o = (document.getElementById('ordersList')._orders || []).concat(customerOrders).find((x) => x.number === number) || (currentOrder && currentOrder.number === number ? currentOrder : null);
  if (!o) return;
  if (!confirm('Cancel ' + (o.status === 'requested' ? 'the order request ' : 'order ') + number + ' (' + money(o.total_cents) + ')?\n\nThe customer is emailed that it was cancelled.')) return;
  const dialogOpen = document.getElementById('orderDialog').open && currentOrder && currentOrder.number === number;
  const where = dialogOpen ? 'orderMsg' : (document.getElementById('customerDialog').open ? 'customerMsg' : 'ordersMsg');
  say(where, '', 'Cancelling...');
  const data = await api('store_admin_update_order', { number, status: 'cancelled', note: '', notify: true });
  if (!data.success) { say(where, 'err', data.message || 'It could not be cancelled.'); return; }
  if (dialogOpen) drawOrder(data.order);
  say(where, 'ok', 'Order ' + number + ' cancelled - the customer was emailed.');
  if (document.getElementById('customerDialog').open) loadCustomerOrders();
  loadOrders();
  refreshOverview();
}

/** (owner 2026-12-21) Delete a sale recorded by hand (a copy made by mistake). */
async function deleteRecordedSale(number) {
  const o = (document.getElementById('ordersList')._orders || []).concat(customerOrders).find((x) => x.number === number) || (currentOrder && currentOrder.number === number ? currentOrder : null);
  if (!o) return;
  if (!confirm('Delete the recorded sale ' + number + ' (' + money(o.total_cents) + ', ' + o.items.map((i) => i.quantity + ' × ' + i.name).join(', ') + ') for good?\n\nIt disappears from the orders and from the buyer\'s account. Their reviews stay. This cannot be undone.')) return;
  const dialogOpen = document.getElementById('orderDialog').open && currentOrder && currentOrder.number === number;
  const data = await api('store_admin_delete_recorded_sale', { number });
  const where = dialogOpen ? 'orderMsg' : (document.getElementById('customerDialog').open ? 'customerMsg' : 'ordersMsg');
  if (!data.success) { say(where, 'err', data.message || 'It could not be deleted.'); return; }
  if (dialogOpen) document.getElementById('orderDialog').close();
  if (document.getElementById('customerDialog').open) { await loadCustomerOrders(); say('customerMsg', 'ok', 'Sale ' + number + ' deleted.'); }
  else say('ordersMsg', 'ok', 'Sale ' + number + ' deleted.');
  loadOrders();
  if (tab === 'customers') loadCustomers();
  refreshOverview();
}

/** (owner 2026-12-21) The review email again, for a delivered order. */
async function resendReview(number, button) {
  if (!confirm('Email the buyer of ' + number + ' the review request again?')) return;
  const where = document.getElementById('orderDialog').open && currentOrder && currentOrder.number === number ? 'orderMsg'
    : (document.getElementById('customerDialog').open ? 'customerMsg' : 'reviewsMsg');
  button.disabled = true;
  const data = await api('store_admin_resend_review', { number });
  button.disabled = false;
  if (!data.success) { say(where, 'err', data.message || 'It could not be sent.'); return; }
  if (where === 'orderMsg') drawOrder(data.order);
  if (document.getElementById('customerDialog').open) loadCustomerOrders();
  if (tab === 'reviews' && reviewView !== 'reviews') await loadReviewRequests();
  say(where, 'ok', data.message);
}

// ---- search in the lists (owner 2026-12-21: "add search in store html") ------------------------------------------------
/** Shows only the rows of a list that hold every word typed (any order, any case); the count says how many match. */
function filterList(listId, inputId) {
  const words = document.getElementById(inputId).value.toLowerCase().split(/\s+/).filter(Boolean);
  const rows = document.querySelectorAll('#' + listId + ' tbody tr');
  let shown = 0;
  for (const row of rows) {
    const text = (row.textContent + ' ' + (row.dataset.search || '')).toLowerCase();
    const hit = words.every((w) => text.includes(w));
    row.hidden = !hit;
    if (hit) shown++;
  }
  const list = document.getElementById(listId);
  let note = list.querySelector('.search-none');
  if (words.length && rows.length && shown === 0) {
    if (!note) list.appendChild(el('div', { class: 'empty search-none', text: 'Nothing matches "' + document.getElementById(inputId).value.trim() + '".' }));
    else note.textContent = 'Nothing matches "' + document.getElementById(inputId).value.trim() + '".';
  } else if (note) note.remove();
}

/** Sales recorded by hand that look like copies of an earlier one (same day, total and items): number -> the first one's number. */
function copiesOf(orders) {
  const seen = {};
  const copies = {};
  for (const o of orders.slice().reverse()) {   // oldest first: the first one is the sale, the later ones the copies
    if (o.payment !== 'manual') continue;
    const key = o.created_at + '|' + o.total_cents + '|' + o.items.map((i) => i.product_id + ':' + i.name + ':' + i.quantity + ':' + i.unit_price_cents).sort().join(',');
    if (seen[key]) copies[o.number] = seen[key]; else seen[key] = o.number;
  }
  return copies;
}

async function loadCustomers() {
  const list = clear(document.getElementById('customersList'));
  const data = await api('store_admin_customers');
  if (!data.success) { say('customersMsg', 'err', data.message); return; }
  if (data.customers.length === 0) { list.appendChild(el('div', { class: 'empty', text: 'No customers yet.' })); return; }
  const body = el('tbody');
  list._customers = data.customers;
  for (const c of data.customers) {
    // (owner 2026-12-21) a customer opens their own page: their orders (also the sales recorded by hand), cancel a request
    body.appendChild(el('tr', { class: 'click', 'data-customer': c.id, tabindex: '0', title: 'Open ' + (c.name || c.email), 'data-search': [c.username, c.phone, c.town].filter(Boolean).join(' ') }, [
      el('td', {}, [el('strong', { text: c.name || '(no name yet)' }), el('div', { class: 'muted small', text: c.email }),
        c.requests > 0 ? el('div', {}, [pill('requested', c.requests === 1 ? '1 request to confirm' : c.requests + ' requests to confirm')]) : null,
        el('div', { class: 'show-small muted small', text: [c.phone, c.town].filter(Boolean).join(' · ') })]),   // (phone: that column is hidden)
      el('td', { class: 'hide-small', text: [c.phone, c.town].filter(Boolean).join(' · ') }),
      el('td', {}, [el('div', { text: String(c.orders) }), c.outside_orders > 0 ? el('div', { class: 'muted small', text: c.outside_orders + ' outside the shop' }) : null]),
      el('td', { text: money(c.paid_cents) }),
      el('td', { class: 'hide-small muted small', text: 'Joined ' + when(c.created_at) + (c.last_seen_at ? '\nLast seen ' + when(c.last_seen_at) : '') }),
      el('td', {}, [el('button', { type: 'button', class: 'ghost', 'data-coupon-for': c.email, text: 'Give a coupon' })]),
    ]));
  }
  // (the 5th column, joined / last seen, is hidden on a phone: its heading too, so the columns stay in line)
  list.appendChild(el('table', {}, [el('thead', {}, [el('tr', {}, ['Customer', 'Phone · town', 'Orders', 'Paid', '', ''].map((h, i) => el('th', { class: i === 1 || i === 4 ? 'hide-small' : null, text: h })))]), body]));
  filterList('customersList', 'customersSearch');
}

// ---- sales made before the online shop ------------------------------------------------------------------------------------------
let pastProducts = [];

async function openPastSale() {
  say('pastMsg', '', 'Loading the products...');
  for (const id of ['pastEmail', 'pastName', 'pastPhone', 'pastNote']) document.getElementById(id).value = '';
  const today = new Date();
  const date = document.getElementById('pastDate');
  date.max = today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0');
  date.value = '';
  document.getElementById('pastInvite').checked = true;
  document.getElementById('pastStatus').value = 'delivered';
  document.getElementById('pastStatusLabel').value = '';
  document.getElementById('pastPaid').value = 'all';
  for (const id of ['pastPaidAmount', 'pastPaidRef']) document.getElementById(id).value = '';
  document.getElementById('pastPaidMethod').value = 'Cash';
  pastPaidChanged();
  pastStatusChanged();
  clear(document.getElementById('pastItems'));
  document.getElementById('pastDialog').showModal();
  accounts = null;
  fillAccounts(document.getElementById('pastAccount'), 'A new buyer - I type the email below', '');
  const data = await api('store_admin_products');
  if (!data.success) { say('pastMsg', 'err', data.message); return; }
  pastProducts = data.products;
  if (pastProducts.length === 0) { say('pastMsg', 'err', 'Add the product to the shop first (Products tab; it can be hidden).'); return; }
  say('pastMsg', '', '');
  addPastItem();
}

function addPastItem() {
  const product = el('select', { class: 'past-product', 'aria-label': 'Product' });
  for (const p of pastProducts) product.appendChild(el('option', { value: String(p.id), text: p.name + (p.status === 'hidden' ? ' (hidden)' : '') }));
  const price = el('input', { class: 'past-price', inputmode: 'decimal', placeholder: 'Price paid (KSh)', 'aria-label': 'Price paid each, in KSh' });
  const fillPrice = () => { const p = pastProducts.find((x) => String(x.id) === product.value); price.value = p ? String(p.price_cents / 100) : ''; };
  product.addEventListener('change', fillPrice);
  fillPrice();
  // (owner 2026-12-21) photos of what was sold: shown on the order to the owner and the buyer only
  const file = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/webp', multiple: true, hidden: true });
  const photos = el('div', { class: 'photos past-photos-list' });
  const addBtn = el('button', { type: 'button', class: 'ghost small-btn', text: '+ Photos of this item', title: 'Or paste a photo (Ctrl+V) while typing in this item, or drag photos onto it' });
  const row = el('div', { class: 'opt-row past-row' }, [
    product,
    el('input', { class: 'past-details', maxlength: '100', placeholder: 'Details, e.g. 256GB Mint', 'aria-label': 'Details (optional)' }),
    el('input', { class: 'past-qty', inputmode: 'numeric', value: '1', 'aria-label': 'How many' }),
    price,
    el('button', { type: 'button', class: 'ghost', 'data-remove-option': '1', text: 'Remove' }),
    el('div', { class: 'past-photos' }, [addBtn, file, photos]),
  ]);
  row.pastPhotos = [];
  addBtn.addEventListener('click', () => file.click());
  file.addEventListener('change', () => { const files = Array.from(file.files || []); file.value = ''; addPastPhotos(row, files); });
  photos.addEventListener('click', (event) => {
    const remove = event.target.closest('[data-past-photo-remove]');
    if (!remove) return;
    row.pastPhotos.splice(Number(remove.dataset.pastPhotoRemove), 1);
    drawPastPhotos(row);
  });
  drawPastPhotos(row);
  document.getElementById('pastItems').appendChild(row);
}

const PAST_PHOTOS = 4;

function drawPastPhotos(row) {
  const box = clear(row.querySelector('.past-photos-list'));
  row.pastPhotos.forEach((id, i) => {
    box.appendChild(el('div', { class: 'photo' }, [
      privatePhoto(id, 'Photo ' + (i + 1)),
      el('div', { class: 'row' }, [el('button', { type: 'button', class: 'danger', 'data-past-photo-remove': i, title: 'Remove', text: '✕' })]),
    ]));
  });
  row.querySelector('.past-photos button').disabled = row.pastPhotos.length >= PAST_PHOTOS;
}

/** (owner 2026-12-21) photos pasted (Ctrl+V) into the sale window go to the item being typed in, else the last item. */
function pastePastPhotos(event) {
  const files = Array.from((event.clipboardData && event.clipboardData.files) || []).filter((f) => /^image\//.test(f.type));
  if (files.length === 0) {
    if (event.clipboardData && /<img\b/i.test(event.clipboardData.getData('text/html') || '') && !event.clipboardData.getData('text/plain')) {
      say('pastMsg', 'err', 'That picture could not be pasted from the web page. Save it to your computer first, then add it with "+ Photos of this item" (or drag it onto the item).');
    }
    return;
  }
  const rows = document.querySelectorAll('#pastItems .past-row');
  const row = (document.activeElement && document.activeElement.closest && document.activeElement.closest('#pastItems .past-row')) || rows[rows.length - 1];
  if (!row) { say('pastMsg', 'err', 'Add the item first, then paste its photos.'); return; }
  event.preventDefault();
  addPastPhotos(row, files);
}

/** Photos dragged from the computer onto an item (or anywhere in the window: the last item). */
function dropPastPhotos(event) {
  event.preventDefault();
  const files = Array.from((event.dataTransfer && event.dataTransfer.files) || []).filter((f) => /^image\//.test(f.type));
  if (files.length === 0) { say('pastMsg', 'err', 'Drop photo files (JPEG, PNG or WebP).'); return; }
  const rows = document.querySelectorAll('#pastItems .past-row');
  const row = event.target.closest('#pastItems .past-row') || rows[rows.length - 1];
  if (!row) { say('pastMsg', 'err', 'Add the item first, then drop its photos.'); return; }
  addPastPhotos(row, files);
}

async function addPastPhotos(row, files) {
  for (const file of files) {
    if (row.pastPhotos.length >= PAST_PHOTOS) { say('pastMsg', 'err', 'At most ' + PAST_PHOTOS + ' photos for each item.'); break; }
    say('pastMsg', '', 'Uploading ' + file.name + '...');
    try {
      const data = await api('store_admin_upload_image', { data: await shrinkPhoto(file) });
      if (!data.success) { say('pastMsg', 'err', data.message || 'The photo could not be uploaded.'); continue; }
      row.pastPhotos.push(data.id);
      drawPastPhotos(row);
      say('pastMsg', 'ok', 'Photo added. Save the sale to keep it.');
    } catch (e) {
      say('pastMsg', 'err', e.message);
    }
  }
}

/** "Delivered" or "On the way": the date's label and the email the buyer gets follow the choice. */
function pastStatusChanged() {
  const status = document.getElementById('pastStatus').value;
  document.getElementById('pastDateLabel').textContent = status === 'delivered' ? 'Day it was delivered' : (status === 'shipped' ? 'Day you sent it' : 'Day of the sale');
  document.getElementById('pastInviteText').textContent = status === 'delivered'
    ? ' Email the buyer an invitation to review (only if you typed an email)'
    : (status === 'shipped' ? ' Email the buyer that it is on the way (only if you typed an email)' : ' Email the buyer about the order (only if you typed an email)');
}

/** (owner 2026-12-29) paid only part: what they paid, and the balance it leaves */
function pastTotal() {
  let total = 0;
  for (const row of document.getElementById('pastItems').children) {
    const qty = Number(row.querySelector('.past-qty').value.trim());
    const price = Number(row.querySelector('.past-price').value.replace(/[,\s]/g, '').replace(/^ksh/i, ''));
    if (!(qty >= 1) || !(price >= 0)) return null;
    total += Math.round(price * 100) * qty;
  }
  return total;
}

function pastPaidChanged() {
  const part = document.getElementById('pastPaid').value === 'part';
  document.getElementById('pastPartBox').hidden = !part;
  const line = document.getElementById('pastBalance');
  if (!part) { line.textContent = ''; return; }
  const total = pastTotal();
  const paid = typedCents('pastPaidAmount');
  if (total === null || !paid) { line.textContent = total ? 'Total ' + money(total) + '.' : ''; return; }
  line.textContent = paid >= total ? 'That is the whole total (' + money(total) + '): choose "Paid in full".' : 'Total ' + money(total) + ' · paid ' + money(paid) + ' · left to pay: ' + money(total - paid);
}

async function savePastSale() {
  const items = [];
  for (const row of document.getElementById('pastItems').children) {
    const qty = row.querySelector('.past-qty').value.trim();
    const priceText = row.querySelector('.past-price').value.replace(/[,\s]/g, '').replace(/^ksh/i, '');
    if (!/^\d+$/.test(qty) || Number(qty) < 1) { say('pastMsg', 'err', 'How many: a whole number from 1.'); return; }
    if (!/^\d+(\.\d{1,2})?$/.test(priceText)) { say('pastMsg', 'err', 'Write the price paid in shillings, for example 4500.'); return; }
    items.push({ product_id: Number(row.querySelector('.past-product').value), details: row.querySelector('.past-details').value, quantity: Number(qty), price_cents: Math.round(Number(priceText) * 100), photos: row.pastPhotos || [] });
  }
  const body = {
    email: document.getElementById('pastEmail').value, name: document.getElementById('pastName').value, phone: document.getElementById('pastPhone').value,
    status: document.getElementById('pastStatus').value, status_label: document.getElementById('pastStatusLabel').value,
    delivered_on: document.getElementById('pastDate').value, note: document.getElementById('pastNote').value, invite: document.getElementById('pastInvite').checked, items,
  };
  if (document.getElementById('pastPaid').value === 'part') {
    const paid = typedCents('pastPaidAmount');
    if (!paid) { say('pastMsg', 'err', 'Write what they paid so far in shillings, for example 20000 (or choose "Paid in full").'); return; }
    body.paid_cents = paid;
    body.paid_method = document.getElementById('pastPaidMethod').value;
    body.paid_reference = document.getElementById('pastPaidRef').value;
  }
  const button = document.getElementById('pastSaveBtn');
  button.disabled = true;
  say('pastMsg', '', 'Saving...');
  let data = await api('store_admin_record_past_sale', body);
  // (owner 2026-12-21) the same sale again (same buyer, day, items, prices): saved only if the owner says it is another sale
  if (!data.success && data.duplicate_of) {
    if (!confirm(data.message + '\n\nRecord it again as ANOTHER sale?')) { button.disabled = false; say('pastMsg', 'err', data.message); return; }
    body.again = true;
    data = await api('store_admin_record_past_sale', body);
  }
  button.disabled = false;
  if (!data.success) { say('pastMsg', 'err', data.message || 'It could not be saved.'); return; }
  document.getElementById('pastDialog').close();
  await loadOrders();   // (it clears the orders message, so the note comes after)
  const emailed = body.invite && body.email.trim() !== '';
  say('ordersMsg', 'ok', 'Saved as order ' + data.order.number
    + (body.paid_cents ? ' with ' + money(data.order.balance_cents) + ' left to pay (open it to send the invoice when it is due)' : '')
    + (body.email.trim() === '' ? ' - on no account yet: open it and attach it when the buyer has signed up.'
      : (emailed ? (body.status === 'delivered' ? ' - the buyer was emailed an invitation to review.' : (body.status === 'shipped' && !body.status_label.trim() ? ' - the buyer was emailed that it is on the way.' : ' - the buyer was emailed about the order.')) : '.')));
  refreshOverview();
}

// ---- M-Pesa ------------------------------------------------------------------------------------------------------------------
async function loadMpesa() {
  say('mpesaMsg', '', 'Loading...');
  const data = await api('store_admin_mpesa_settings');
  if (!data.success) { say('mpesaMsg', 'err', data.message); return; }
  drawMpesa(data);
  if (data.shop_id) loadTillPhones(0);
}

let darajaTestId = null;

function drawDaraja(d) {
  if (!d) return;
  const box = document.getElementById('darajaEnabled');
  box.checked = !!d.enabled;
  box.disabled = !d.configured;
  document.getElementById('darajaState').textContent = !d.configured
    ? 'Not set up yet. On the server, the file config/daraja.local.php still needs: ' + d.missing.join(', ') + '.'
    : (d.enabled ? 'On' : 'Ready, but off') + ' · paying your till ' + d.till + '.';
  document.getElementById('darajaTestBtn').disabled = !d.configured;
  const qr = document.getElementById('darajaQrEnabled');
  qr.checked = !!d.qr_enabled;
  qr.disabled = !d.qr_configured;
  document.getElementById('darajaQrTestBtn').disabled = !d.qr_configured;
  document.getElementById('darajaQrState').textContent = !d.qr_configured
    ? 'The QR code still needs on the server (config/daraja.local.php): ' + (d.qr_missing || []).join(', ') + '.'
    : 'QR code ' + (d.qr_enabled ? 'on' : 'off') + '.';
}

async function testDarajaQr() {
  const button = document.getElementById('darajaQrTestBtn');
  const img = document.getElementById('darajaQrImg');
  button.disabled = true;
  img.hidden = true;
  say('darajaMsg', '', 'Asking Safaricom for the QR code...');
  const data = await api('store_admin_daraja_qr_test', { amount: document.getElementById('darajaTestAmount').value });
  button.disabled = false;
  if (!data.success) { say('darajaMsg', 'err', data.message || 'The QR code could not be made.'); return; }
  if (typeof data.qr !== 'string' || !data.qr.startsWith('data:image/png;base64,')) { say('darajaMsg', 'err', 'Safaricom gave an odd answer.'); return; }
  img.src = data.qr;
  img.hidden = false;
  const amount = 'KSh ' + Number(data.amount || 1).toLocaleString('en-KE');
  img.alt = 'Test M-Pesa QR code for ' + amount;
  say('darajaMsg', 'ok', 'Scan it with the M-Pesa app on your phone: it should show till ' + data.till + ' and ' + amount + '. You do not have to pay it.');
}

async function saveDaraja() {
  const button = document.getElementById('darajaSaveBtn');
  button.disabled = true;
  say('darajaMsg', '', 'Saving...');
  const body = { enabled: document.getElementById('darajaEnabled').checked };
  if (!document.getElementById('darajaQrEnabled').disabled) body.qr_enabled = document.getElementById('darajaQrEnabled').checked;
  const data = await api('store_admin_save_daraja', body);
  button.disabled = false;
  if (!data.success) { say('darajaMsg', 'err', data.message || 'It could not be saved.'); return; }
  drawDaraja(data.daraja);
  say('darajaMsg', 'ok', (data.daraja.enabled ? 'Saved. Customers can now pay with the M-Pesa prompt.' : 'Saved. The M-Pesa prompt is off.') + (data.daraja.qr_enabled ? ' Confirmed orders show the M-Pesa QR code.' : ''));
}

async function testDaraja() {
  const button = document.getElementById('darajaTestBtn');
  button.disabled = true;
  say('darajaMsg', '', 'Sending the prompt...');
  const data = await api('store_admin_daraja_test', { phone: document.getElementById('darajaTestPhone').value, amount: document.getElementById('darajaTestAmount').value });
  button.disabled = false;
  if (!data.success) { say('darajaMsg', 'err', data.message || 'The test could not be sent.'); return; }
  darajaTestId = data.checkout_id;
  document.getElementById('darajaCheckBtn').hidden = false;
  say('darajaMsg', 'ok', data.message);
}

async function checkDarajaTest() {
  if (!darajaTestId) return;
  const button = document.getElementById('darajaCheckBtn');
  button.disabled = true;
  say('darajaMsg', '', 'Asking Safaricom...');
  const data = await api('store_admin_daraja_test_check', { checkout_id: darajaTestId });
  button.disabled = false;
  if (!data.success) { say('darajaMsg', 'err', data.message || 'It could not be checked.'); return; }
  say('darajaMsg', data.status === 'paid' ? 'ok' : (data.status === 'failed' ? 'err' : ''), data.message);
}

function drawMpesa(data) {
  drawDaraja(data.daraja);
  const select = clear(document.getElementById('mpesaShop'));
  select.appendChild(el('option', { value: '0', text: 'None - I confirm M-Pesa payments myself' }));
  for (const s of data.shops || []) {
    select.appendChild(el('option', { value: String(s.id), text: (s.name || 'Shop') + ' (shop ' + s.id + ', ' + s.phones + (s.phones === 1 ? ' till phone' : ' till phones') + (s.last_used_at ? ', last message ' + when(s.last_used_at) : '') + ')' }));
  }
  if (data.shop_id && !(data.shops || []).some((s) => s.id === data.shop_id)) select.appendChild(el('option', { value: String(data.shop_id), text: 'Shop ' + data.shop_id + ' (no till phone right now)' }));
  select.value = String(data.shop_id || 0);
  const paystack = document.getElementById('paystackOffered');
  paystack.checked = !!data.paystack_offered;
  paystack.disabled = !data.paystack_ready;
  document.getElementById('paystackNote').textContent = !data.paystack_ready ? 'Paystack is not set up on the licence server.'
    : data.paystack_offered ? 'On: customers can pay with Paystack at checkout, or send an order request.' : 'Off: customers send an order request, you confirm it and give the payment details.';
  if (data.problem) say('mpesaMsg', 'err', data.problem);
  else say('mpesaMsg', '', data.shop_id ? 'On. Last checked ' + (data.checked_at ? when(data.checked_at) : 'never') + '. Orders are checked whenever you or a customer open them.' : ((data.shops || []).length ? 'Off.' : 'Off. No shop has a till phone passing M-Pesa messages on yet (NexaPOS app: Settings > M-Pesa Till Phone).'));
}

async function saveMpesa() {
  const button = document.getElementById('mpesaSaveBtn');
  button.disabled = true;
  say('mpesaMsg', '', 'Saving...');
  const body = { shop_id: Number(document.getElementById('mpesaShop').value) };
  if (!document.getElementById('paystackOffered').disabled) body.paystack_offered = document.getElementById('paystackOffered').checked;
  const data = await api('store_admin_save_mpesa_settings', body);
  button.disabled = false;
  if (!data.success) { say('mpesaMsg', 'err', data.message || 'It could not be saved.'); return; }
  drawMpesa(data);
  say('mpesaMsg', 'ok', 'Saved. ' + (data.shop_id ? 'Website M-Pesa payments are checked automatically.' : 'Automatic M-Pesa checks are off.') + (data.paystack_offered ? ' Paystack is offered.' : ' Paystack is not offered.'));
}

// ---- till phones: add (its set-up link is shown once), list and remove -------------------------------------------------
let tillShopId = 0;

function drawTillPhones(data) {
  const box = clear(document.getElementById('tillPhones'));
  if (!data || !data.shop) return;
  tillShopId = data.shop.id;
  document.getElementById('tillShopNo').value = String(data.shop.id);
  const phones = data.phones || [];
  box.appendChild(el('p', { class: 'muted', text: (data.shop.name || 'Shop') + ' (shop ' + data.shop.id + '): ' + (phones.length ? phones.length + (phones.length === 1 ? ' till phone' : ' till phones') : 'no till phone yet') + (data.max_phones ? ' of ' + data.max_phones : '') + '.' }));
  for (const p of phones) {
    const words = p.label + ' - added ' + when(p.added_at) + (p.added_by ? ' by ' + p.added_by : '') + ', ' + (p.last_message_at ? 'last message ' + when(p.last_message_at) : 'no message yet');
    box.appendChild(el('div', { class: 'row', style: 'align-items:center;margin:4px 0' }, [
      el('span', { text: words }),
      el('button', { type: 'button', class: 'ghost', 'data-remove-phone': String(p.id), 'data-label': p.label, text: 'Remove' }),
    ]));
  }
}

function mpesaShopChosen() {
  const shopId = Number(document.getElementById('mpesaShop').value);
  if (shopId > 0) loadTillPhones(shopId);
}

function tillShopNumber() {
  const n = Number(document.getElementById('tillShopNo').value);
  return Number.isInteger(n) && n > 0 ? n : 0;
}

async function loadTillPhones(shopId) {
  const data = await api('store_admin_till_phones', undefined, shopId ? { shop_id: String(shopId) } : undefined);
  if (!data.success) { clear(document.getElementById('tillPhones')); if (shopId) say('tillMsg', 'err', data.message); return; }
  say('tillMsg', '', '');
  drawTillPhones(data);
}

async function showTillPhones() {
  const shopId = tillShopNumber();
  if (!shopId) { say('tillMsg', 'err', 'Type the number of the NexaPOS shop (the device dashboard shows it).'); return; }
  say('tillMsg', '', 'Loading...');
  await loadTillPhones(shopId);
}

async function addTillPhone() {
  const shopId = tillShopNumber();
  const label = document.getElementById('tillLabel').value.trim();
  if (!shopId) { say('tillMsg', 'err', 'Type the number of the NexaPOS shop first (the device dashboard shows it).'); return; }
  if (!label) { say('tillMsg', 'err', 'Give the phone a name, for example "Till phone".'); return; }
  if (shopId !== tillShopId && !confirm('Add a till phone to shop ' + shopId + '? Its M-Pesa messages will go to that shop.')) return;
  const button = document.getElementById('tillAddBtn');
  button.disabled = true;
  say('tillMsg', '', 'Adding...');
  const data = await api('store_admin_add_till_phone', { shop_id: shopId, label });
  button.disabled = false;
  if (!data.success) { say('tillMsg', 'err', data.message || 'The phone could not be added.'); return; }
  document.getElementById('tillLabel').value = '';
  document.getElementById('tillKeyLink').textContent = data.setup_link;
  document.getElementById('tillKeyBox').hidden = false;
  if (data.phones) drawTillPhones({ shop: data.shop, phones: data.phones, max_phones: data.max_phones });
  say('tillMsg', 'ok', 'Added "' + label + '".' + (data.chosen ? ' Website payments now use this shop.' : ''));
  if (data.chosen) loadMpesa();
}

async function copyTillLink() {
  const link = document.getElementById('tillKeyLink').textContent;
  try { await navigator.clipboard.writeText(link); say('tillMsg', 'ok', 'Link copied. Open it on the till phone.'); }
  catch (e) { say('tillMsg', 'err', 'Copying did not work here: select the link and copy it.'); }
}

function hideTillLink() {
  document.getElementById('tillKeyLink').textContent = '';
  document.getElementById('tillKeyBox').hidden = true;
}

async function tillPhonesClick(event) {
  const target = event.target instanceof Element ? event.target.closest('[data-remove-phone]') : null;
  if (!target) return;
  if (!confirm('Remove "' + target.dataset.label + '"? It stops passing M-Pesa messages on (what it passed on stays).')) return;
  target.disabled = true;
  const data = await api('store_admin_remove_till_phone', { shop_id: tillShopId, phone_id: Number(target.dataset.removePhone) });
  if (!data.success) { target.disabled = false; say('tillMsg', 'err', data.message || 'It could not be removed.'); return; }
  drawTillPhones(data);
  say('tillMsg', 'ok', 'Removed.');
}

async function checkMpesa() {
  const button = document.getElementById('mpesaCheckBtn');
  button.disabled = true;
  say('mpesaMsg', '', 'Checking...');
  const data = await api('store_admin_check_mpesa', {});
  button.disabled = false;
  if (!data.success) { say('mpesaMsg', 'err', data.message || 'It could not be checked.'); return; }
  say('mpesaMsg', 'ok', data.matched ? data.matched + (data.matched === 1 ? ' order was' : ' orders were') + ' marked paid.' : 'No new payments matched an order for certain.');
  refreshOverview();
}

// ---- wiring (no inline handlers: the page's CSP refuses them) -----------------------------------------------------------
(function wireControls() {
  function on(id, type, handler) { document.getElementById(id).addEventListener(type, handler); }
  on('signOutBtn', 'click', function (event) { signOut(); });
  on('refreshBtn', 'click', function (event) { refresh(); });
  on('tillShowBtn', 'click', function (event) { showTillPhones(); });
  on('tillShopNo', 'keydown', function (event) { if (event.key === 'Enter') showTillPhones(); });
  on('tillAddBtn', 'click', function (event) { addTillPhone(); });
  on('tillCopyBtn', 'click', function (event) { copyTillLink(); });
  on('tillKeyDoneBtn', 'click', function (event) { hideTillLink(); });
  on('tillPhones', 'click', function (event) { tillPhonesClick(event); });
  on('mpesaShop', 'change', function (event) { mpesaShopChosen(); });
  on('darajaQrTestBtn', 'click', function (event) { testDarajaQr(); });
  on('orderFilter', 'change', function (event) { loadOrders(); });
  on('orderSearch', 'input', function (event) { clearTimeout(searchTimer); searchTimer = setTimeout(loadOrders, 300); });
  on('orderDialogClose', 'click', function (event) { document.getElementById('orderDialog').close(); });
  on('customerDialogClose', 'click', function (event) { document.getElementById('customerDialog').close(); });
  on('productsSearch', 'input', function (event) { filterList('productsList', 'productsSearch'); });
  on('reviewsSearch', 'input', function (event) { filterList(reviewView === 'reviews' ? 'reviewsList' : 'reviewRequestsList', 'reviewsSearch'); });
  on('customersSearch', 'input', function (event) { filterList('customersList', 'customersSearch'); });
  on('orderStatus', 'change', function (event) { stageChanged(); });
  on('orderSaveBtn', 'click', function (event) { saveOrder(); });
  on('addProductBtn', 'click', function (event) { openProduct(null); });
  on('productDialogClose', 'click', function (event) { document.getElementById('productDialog').close(); });
  on('productPhotoBtn', 'click', function (event) { document.getElementById('productPhotoFile').click(); });
  on('productPhotoFile', 'change', function (event) { addPhotos(); });
  on('productPhotos', 'click', function (event) { photoAction(event); });
  on('productDialog', 'paste', function (event) { pastePhotos(event); });
  on('productDialog', 'dragover', function (event) { event.preventDefault(); });
  on('productDialog', 'drop', function (event) { dropPhotos(event); });
  on('productSaveBtn', 'click', function (event) { saveProduct(); });
  on('productDialog', 'input', function (event) { productEdited(event); });
  on('productDialog', 'change', function (event) { productEdited(event); });
  on('draftDiscardBtn', 'click', function (event) { discardDraft(); });
  on('productDeleteBtn', 'click', function (event) { deleteProduct(); });
  on('orderMpesaBtn', 'click', function (event) { useMpesaCode(); });
  on('mpesaSaveBtn', 'click', function (event) { saveMpesa(); });
  on('mpesaCheckBtn', 'click', function (event) { checkMpesa(); });
  on('orderTemplate', 'change', function (event) { applyTemplate(); });
  on('recordPastBtn', 'click', function (event) { openPastSale(); });
  on('darajaSaveBtn', 'click', function (event) { saveDaraja(); });
  on('pastAccount', 'change', function (event) { pastAccountChosen(); });
  on('linkBtn', 'click', function (event) { linkOrder(); });
  on('darajaTestBtn', 'click', function (event) { testDaraja(); });
  on('darajaCheckBtn', 'click', function (event) { checkDarajaTest(); });
  on('pastDialogClose', 'click', function (event) { document.getElementById('pastDialog').close(); });
  on('pastDialog', 'paste', function (event) { pastePastPhotos(event); });
  on('pastDialog', 'dragover', function (event) { event.preventDefault(); });
  on('pastDialog', 'drop', function (event) { dropPastPhotos(event); });
  on('addPastItemBtn', 'click', function (event) { addPastItem(); });
  on('pastSaveBtn', 'click', function (event) { savePastSale(); });
  on('pastStatus', 'change', function (event) { pastStatusChanged(); });
  on('pastPaid', 'change', function (event) { pastPaidChanged(); });
  on('pastPartBox', 'input', function (event) { pastPaidChanged(); });
  on('pastItems', 'input', function (event) { pastPaidChanged(); });
  on('invoiceBtn', 'click', function (event) { sendInvoice(); });
  on('payBtn', 'click', function (event) { recordPayment(); });
  on('addStorageBtn', 'click', function (event) { addOptionRow('storage'); });
  on('addRamBtn', 'click', function (event) { addOptionRow('ram'); });
  on('addVersionBtn', 'click', function (event) { addOptionRow('version'); });
  on('addColourBtn', 'click', function (event) { addOptionRow('colour'); });
  on('addDeliveryBtn', 'click', function (event) { addDeliveryRow(); });
  on('deliverySaveBtn', 'click', function (event) { saveDelivery(); });
  on('sigPad', 'pointerdown', function (event) { sigDown(event); });
  on('sigPad', 'pointermove', function (event) { sigMove(event); });
  on('sigPad', 'pointerup', function (event) { sig.last = null; });
  on('sigPad', 'pointercancel', function (event) { sig.last = null; });
  on('sigClearBtn', 'click', function (event) { sigFit(); });
  on('sigSaveBtn', 'click', function (event) { saveSignature(); });
  on('partsOn', 'change', function (event) { partsSwitched(); });
  on('addPartBtn', 'click', function (event) { addPartRow(''); });
  on('partsRows', 'input', function (event) { partsChanged(); });
  on('orderDeliveryFee', 'input', function (event) { partsChanged(); });
  on('couponSendBtn', 'click', function (event) { sendCoupon(); });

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
    const cancel = event.target.closest('[data-cancel-order]');
    if (cancel) { cancelOrder(cancel.dataset.cancelOrder); return; }
    const delSale = event.target.closest('[data-delete-sale]');
    if (delSale) { deleteRecordedSale(delSale.dataset.deleteSale); return; }
    const agreementButton = event.target.closest('[data-show-agreement]');
    if (agreementButton) { showAgreement(agreementButton.dataset.showAgreement, agreementButton); return; }
    const resend = event.target.closest('[data-resend-review]');
    if (resend) { resendReview(resend.dataset.resendReview, resend); return; }
    const orderRow = event.target.closest('[data-order]');
    if (orderRow) { openOrder(orderRow.dataset.order); return; }
    const edit = event.target.closest('[data-edit-product]');
    if (edit) { openProduct(Number(edit.dataset.editProduct)); return; }
    const copy = event.target.closest('[data-copy-product]');
    if (copy) { copyProduct(Number(copy.dataset.copyProduct), copy); return; }
    const removeOption = event.target.closest('[data-remove-option]');
    if (removeOption) { removeOption.closest('.opt-row').remove(); drawPairPrices(); saveDraft(); return; }
    const removeDelivery = event.target.closest('[data-remove-delivery]');
    if (removeDelivery) { removeDelivery.closest('.dl-row').remove(); return; }
    const removePart = event.target.closest('[data-remove-part]');
    if (removePart) { removePart.closest('.part-row').remove(); partsChanged(); return; }
    const takeBack = event.target.closest('[data-take-coupon]');
    if (takeBack) { takeCoupon(takeBack.dataset.takeCoupon); return; }
    const couponFor = event.target.closest('[data-coupon-for]');
    if (couponFor) { tab = 'coupons'; for (const b of document.querySelectorAll('#tabs button')) b.classList.toggle('on', b.dataset.tab === 'coupons');
      for (const panel of ['orders', 'products', 'reviews', 'customers', 'mpesa', 'delivery', 'coupons']) document.getElementById(panel + 'Panel').hidden = panel !== 'coupons';
      document.getElementById('customerDialog').close();
      loadCoupons(couponFor.dataset.couponFor); return; }
    const customerRow = event.target.closest('tr[data-customer]');
    if (customerRow) { openCustomer(Number(customerRow.dataset.customer)); return; }
    const view = event.target.closest('[data-review-view]');
    if (view) { showReviewView(view.dataset.reviewView); return; }
    const review = event.target.closest('[data-review]');
    if (review) reviewAction(Number(review.dataset.review), review.dataset.do);
  });
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Enter' || !event.target.closest || event.target.closest('button')) return;
    const orderRow = event.target.closest('[data-order]');
    if (orderRow) { openOrder(orderRow.dataset.order); return; }
    const customerRow = event.target.closest('tr[data-customer]');
    if (customerRow) openCustomer(Number(customerRow.dataset.customer));
  });
})();

fillOrderFilter();
// Signed in (now, or already by the session cookie): load the page.
NexaAdmin.start({ mount: document.getElementById('nxAuth'), onSignedIn: signIn });
