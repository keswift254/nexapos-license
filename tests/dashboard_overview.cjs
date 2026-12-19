// The dashboard's overview: the figures at the top, the shop list's filters and sorting, one shop's page data, and
// "Paid this month". Run: node --test tests/
const {test} = require('node:test');
const strict = require('node:assert/strict');
// Values built inside the vm context come from another realm: compare them as plain JSON.
const assert = Object.assign((v, m) => strict.ok(v, m), strict, {
  deepEqual: (a, b, m) => strict.deepEqual(JSON.parse(JSON.stringify(a)), JSON.parse(JSON.stringify(b)), m),
});
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync('public/admin/dashboard.js', 'utf8');
const NL = String.fromCharCode(10);

function functionSource(name) {
  const start = script.search(new RegExp('(^|\\n)(async )?function ' + name + '\\('));
  assert.ok(start >= 0, name + ' is missing');
  let depth = 0;
  for (let i = script.indexOf('{', start); i < script.length; i++) {
    if (script[i] === '{') depth++;
    if (script[i] === '}' && --depth === 0) return script.slice(start, i + 1);
  }
  throw new Error('unbalanced ' + name);
}
function constLine(name) {
  const line = script.split(NL).find((l) => l.startsWith('const ' + name + ' '));
  assert.ok(line, name + ' is missing');
  return line;
}

const context = vm.createContext({});
vm.runInContext([
  ...['ONLINE_WINDOW_MS', 'LICENSE_GOOD_STATES', 'QUIET_MS'].map(constLine),
  ...['parseServerDate', 'formatDuration', 'groupByShop', 'isRealActiveDevice', 'isNeverRegistered', 'isDisabledDevice',
    'isDeviceOnline', 'licenseNeedsLook', 'roughAgo', 'buildShops', 'shopMatchesFilter', 'sortShops', 'moneyThisMonth',
    'computeSummary'].map(functionSource),
  'this.api = {buildShops, shopMatchesFilter, sortShops, moneyThisMonth, computeSummary, roughAgo};',
].join(NL), context);
const {buildShops, shopMatchesFilter, sortShops, moneyThisMonth, computeSummary, roughAgo} = context.api;

const now = Date.now();
// The servers write UTC as "YYYY-MM-DD HH:MM:SS".
const at = (msAgo) => new Date(now - msAgo).toISOString().slice(0, 19).replace('T', ' ');
const MIN = 60000;
const DAY = 86400000;

const device = (id, shop, name, seenAgo, extra = {}) => ({
  id, device_id: 'dev-' + id, device_label: 'Till ' + id, shop_id: shop, business_name: name, is_owner: 0,
  status: 'active', last_seen_at: seenAgo === null ? null : at(seenAgo), created_at: at(30 * DAY - shop * DAY), ...extra,
});
const rows = [
  // Shop 1 Mama Mboga: one online, one 2 days quiet; licence active.
  {device: device(1, 1, 'Mama Mboga', 1 * MIN), license: {status: 'used', valid_until: at(-100 * DAY)}},
  {device: device(2, 1, 'Mama Mboga', 2 * DAY), license: null},
  // Shop 2 Pent Chemist: on a free trial ending in 30 minutes, online.
  {device: device(3, 2, 'Pent Chemist', 2 * MIN), license: {status: 'trial', valid_until: at(-30 * MIN)}},
  // Shop 3 Zebra Hardware: quiet for 9 days, licence needs a look.
  {device: device(4, 3, 'Zebra Hardware', 9 * DAY), license: {status: 'used', valid_until: at(5 * DAY)}},
  // Shop 4 Old Kiosk: every device removed (revoked), quiet for a long time.
  {device: device(5, 4, 'Old Kiosk', 40 * DAY, {status: 'disabled'}), license: null},
  // A code nobody has activated, and a device that activated but never registered: no shop at all.
  {device: null, license: {status: 'unused', code: 'ABCD'}},
  {device: {device_id: 'orphan', unregistered: true}, license: {status: 'used'}},
];
const report = {shops: [
  {shop_id: 1, verified_state: 'active', mismatch: false, check_error: null, devices: []},
  {shop_id: 2, verified_state: 'trial', mismatch: false, check_error: null, devices: []},
  {shop_id: 3, verified_state: 'expired', mismatch: false, check_error: null, devices: []},
]};
const tickets = [
  {id: 10, shop_id: 1, status: 'open', channel: 'app', subject: 'Printer'},
  {id: 11, shop_id: 1, status: 'closed', channel: 'app', subject: 'Old'},
  {id: 12, shop_id: 3, status: 'pending', channel: 'app', subject: 'Sync'},
  // A website visitor's ticket belongs to no shop, whatever shop_id it carries.
  {id: 13, shop_id: 2, status: 'open', channel: 'website', subject: 'Price?'},
];

const shops = buildShops(rows, report, tickets, now);
const byId = (id) => shops.find((s) => Number(s.shopId) === id);

test('one entry per shop: devices online, last sync, licence, tickets; rows with no shop are left out', () => {
  assert.deepEqual(shops.map((s) => Number(s.shopId)).sort(), [1, 2, 3, 4]);
  const mama = byId(1);
  assert.equal(mama.onlineCount, 1);
  assert.equal(mama.activeCount, 2);
  assert.ok(Math.abs(mama.lastSeenMs - (now - MIN)) < 1500, 'last sync = the most recent device');
  assert.equal(mama.licenceState, 'active');
  assert.equal(mama.needsLook, false);
  assert.deepEqual(mama.tickets.map((t) => t.id), [10, 11]);
  assert.equal(mama.openTickets, 1);
  assert.equal(byId(2).tickets.length, 0, 'a website ticket is not a shop ticket');
  assert.equal(byId(2).onTrial, true);
  assert.equal(byId(3).needsLook, true, 'expired licence');
  assert.equal(byId(4).revoked, true);
  assert.equal(byId(4).onlineCount, 0);
  assert.equal(byId(4).licenceState, null, 'no licence check row: not checked');
});

test('the filters', () => {
  const ids = (filter) => shops.filter((s) => shopMatchesFilter(s, filter, now)).map((s) => Number(s.shopId)).sort();
  assert.deepEqual(ids('all'), [1, 2, 3, 4]);
  assert.deepEqual(ids('online'), [1, 2]);
  assert.deepEqual(ids('quiet'), [3], 'a revoked shop is not "quiet", it is revoked');
  assert.deepEqual(ids('trial'), [2]);
  assert.deepEqual(ids('look'), [3]);
  assert.deepEqual(ids('tickets'), [1], 'only waiting (open) tickets');
  assert.deepEqual(ids('revoked'), [4]);
});

test('a trial that has ended is no longer a free trial', () => {
  const ended = buildShops([{device: device(9, 9, 'Ended', MIN), license: {status: 'trial', valid_until: at(10 * MIN)}}], null, [], now);
  assert.equal(ended[0].onTrial, false);
});

test('sorting by each column, both ways, ties in shop number order', () => {
  const order = (key, dir) => sortShops(shops, {key, dir}).map((s) => Number(s.shopId));
  assert.deepEqual(order('name', 1), [1, 4, 2, 3]);
  assert.deepEqual(order('name', -1), [3, 2, 4, 1]);
  assert.deepEqual(order('lastActive', -1), [1, 2, 3, 4]);
  assert.deepEqual(order('lastActive', 1), [4, 3, 2, 1]);
  assert.deepEqual(order('tickets', -1), [1, 3, 2, 4], 'waiting tickets first, then any tickets, then equal shops by number');
  assert.deepEqual(order('online', -1).slice(0, 2), [1, 2], 'shops with devices online first');
  const numbered = buildShops([10, 5, 2].map((n) => ({device: device(n, n, 'Shop number ' + n, MIN), license: null})), null, [], now);
  assert.deepEqual(sortShops(numbered, {key: 'name', dir: 1}).map((s) => s.businessName), ['Shop number 2', 'Shop number 5', 'Shop number 10']);
  const neverSeen = buildShops([{device: device(7, 7, 'New', null), license: null}, ...rows], report, tickets, now);
  assert.equal(sortShops(neverSeen, {key: 'lastActive', dir: -1}).at(-1).shopId, 7, 'never seen sorts last');
});

test('the figures at the top', () => {
  const paid = [{status: 'issued', plan_id: 'm1', amount_kes: 1500, paid_at: at(0)}];
  const s = computeSummary(rows, tickets, report, paid, now);
  assert.equal(s.shops, 3);
  assert.equal(s.revokedShops, 1);
  assert.equal(s.online, 2);
  assert.equal(s.devices, 4, 'removed devices and placeholder rows are not devices');
  assert.equal(s.trials, 1);
  assert.equal(s.trialsEndingSoon, 1);
  assert.equal(s.ticketsWaiting, 2, 'open tickets, the website one included');
  assert.equal(s.ticketsPending, 1);
  assert.equal(s.licencesToLook, 1);
  assert.deepEqual({...s.money}, {total: 1500, count: 1});
  const empty = computeSummary([], [], null, null, now);
  assert.equal(empty.licencesToLook, null, 'licence check not loaded yet');
  assert.equal(empty.money, null, 'purchases not loaded yet');
});

test('paid this month: issued or paid, this calendar month, never the test plan or a waiting or failed one', () => {
  const ref = new Date(2026, 11, 15, 12, 0, 0).getTime();
  const utc = (y, m, d, h = 9) => new Date(y, m, d, h).toISOString().slice(0, 19).replace('T', ' ');
  const list = [
    {status: 'issued', plan_id: 'm1', amount_kes: 1500, paid_at: utc(2026, 11, 3)},
    {status: 'paid', plan_id: 'm6', amount_kes: 7500, paid_at: utc(2026, 11, 14)},
    {status: 'issued', plan_id: 'test', amount_kes: 10, paid_at: utc(2026, 11, 14)},
    {status: 'pending', plan_id: 'm1', amount_kes: 1500, paid_at: null, created_at: utc(2026, 11, 14)},
    {status: 'failed', plan_id: 'm1', amount_kes: 1500, paid_at: null, created_at: utc(2026, 11, 14)},
    {status: 'issued', plan_id: 'm1', amount_kes: 1500, paid_at: utc(2026, 10, 30)},
    {status: 'issued', plan_id: 'm1', amount_kes: 1500, paid_at: utc(2025, 11, 10)},
  ];
  assert.deepEqual({...moneyThisMonth(list, ref)}, {total: 9000, count: 2});
  assert.deepEqual({...moneyThisMonth([], ref)}, {total: 0, count: 0});
});

test('"ago" text that changes at most once a minute, so rows are not rebuilt under the mouse every second', () => {
  assert.equal(roughAgo(null, now), 'Never');
  assert.equal(roughAgo(now - 20000, now), 'just now');
  assert.equal(roughAgo(now - 5 * MIN - 59000, now), '5 min ago');
  assert.equal(roughAgo(now - 3 * 3600000, now), '3 h ago');
  assert.equal(roughAgo(now - DAY, now), '1 day ago');
  assert.equal(roughAgo(now - 9 * DAY, now), '9 days ago');
});

test('the new state is declared before the page loads by itself (already signed in)', () => {
  const autoLoad = script.indexOf("NexaAdmin.start({ mount: document.getElementById('nxAuth'), onSignedIn: loadDashboard });");
  assert.ok(autoLoad > 0, 'the start-up load moved');
  for (const name of ['purchases', 'purchasesLoadedAt', 'shopFilter', 'shopSort', 'openShopId', 'autoRefreshPaused', 'lastLoadedAt',
    'pendingActions', 'SHOP_FILTERS', 'QUIET_MS', 'UNDO_MS', 'lastHtml']) {
    const atLet = script.indexOf(NL + 'let ' + name + ' ');
    const atConst = script.indexOf(NL + 'const ' + name + ' ');
    const where = Math.max(atLet, atConst);
    assert.ok(where >= 0 && where < autoLoad, name + ' is declared after the start-up load');
  }
});

test('Delete and Revoke wait with an Undo instead of acting at once', () => {
  assert.match(functionSource('deleteDevice'), /scheduleAction\('device:' \+ clientId/);
  assert.match(functionSource('revokeShop'), /scheduleAction\('shop:' \+ shopId/);
  assert.doesNotMatch(functionSource('deleteDevice'), /fetch\(/, 'nothing is sent straight away');
  assert.doesNotMatch(functionSource('revokeShop'), /fetch\(/, 'nothing is sent straight away');
  assert.match(constLine('UNDO_MS'), /10 \* 1000/);
});
