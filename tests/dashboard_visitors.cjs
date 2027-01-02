// The dashboard's Website visitors card (owner, 2027-01-02): the figures per site and period, the change against the
// period before, the sparklines, and how the card sits on the page. Run: node --test tests/
const {test} = require('node:test');
const strict = require('node:assert/strict');
// Values built inside the vm context come from another realm: compare them as plain JSON.
const assert = Object.assign((v, m) => strict.ok(v, m), strict, {
  deepEqual: (a, b, m) => strict.deepEqual(JSON.parse(JSON.stringify(a)), JSON.parse(JSON.stringify(b)), m),
});
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync('public/admin/dashboard.js', 'utf8');
const html = fs.readFileSync('public/admin/dashboard.html', 'utf8');
const NL = String.fromCharCode(10);

function balanced(start, open, close) {
  let depth = 0;
  for (let i = script.indexOf(open, start); i < script.length; i++) {
    if (script[i] === open) depth++;
    if (script[i] === close && --depth === 0) return script.slice(start, i + 1);
  }
  throw new Error('unbalanced');
}
function functionSource(name) {
  const start = script.search(new RegExp('(^|\\n)(async )?function ' + name + '\\('));
  assert.ok(start >= 0, name + ' is missing');
  return balanced(start, '{', '}');
}
function constSource(name) {
  const start = script.indexOf(NL + 'const ' + name + ' = ');
  assert.ok(start >= 0, name + ' is missing');
  const line = script.slice(start + 1, script.indexOf(NL, start + 1));
  return line.trimEnd().endsWith(';') ? line : balanced(start + 1, '[', ']') + ';';
}

function makeContext() {
  const nodes = new Map();
  const node = (id) => {
    if (!nodes.has(id)) nodes.set(id, {id, textContent: '', innerHTML: '', className: ''});
    return nodes.get(id);
  };
  const context = vm.createContext({
    document: {getElementById: node, querySelectorAll: () => []},
  });
  vm.runInContext([
    'let visitors = null; let visitorsLoadedAt = 0; let visitorRange = "d7"; let activeSpark = null;',
    ...['VISITORS_REFRESH_MS', 'VISITOR_RANGE_DAYS', 'VISITOR_RANGE_BEFORE', 'VISITOR_ICON', 'VISITOR_SITES'].map(constSource),
    'const lastHtml = new Map();',
    ...['setHtml', 'showMsg', 'escapeHtml', 'visitorSeries', 'visitorFigures', 'visitorChange', 'sparklineGeometry', 'visitorDay',
      'visitorUnit', 'renderVisitors'].map(functionSource),
    'this.api = {visitorSeries, visitorFigures, visitorChange, sparklineGeometry, visitorDay, renderVisitors, VISITOR_SITES,',
    '  VISITOR_RANGE_DAYS, VISITORS_REFRESH_MS, set: (data, range) => { visitors = data; visitorRange = range; visitorsLoadedAt = Date.now(); }};',
  ].join(NL), context);
  return {api: context.api, node};
}
const {api} = makeContext();

// 30 days ending 2027-01-30, value = day number (1..30), pages = twice that.
function days(field, extra) {
  return Array.from({length: 30}, (_, i) => Object.assign({day: '2027-01-' + String(i + 1).padStart(2, '0'), [field]: i + 1, pageviews: 2 * (i + 1)}, extra));
}
function answer(overrides) {
  return Object.assign({
    success: true, today: '2027-01-30', counting_since: '2027-01-01',
    sites: {
      website: {days: days('visitors'), previous_30: 100},
      shop: {days: days('visitors'), previous_30: 0},
      pos: {days: days('visitors'), previous_30: 465},
      lite: {days: days('visitors'), previous_30: 465},
    },
    host: {
      website: {available: true, unique_this_month: 40, unique_last_month: 673, updated: '2027-01-30 09:01', days: days('visits')},
      billing: {available: true, updated: '2027-01-30 09:05', days: days('visits')},
    },
  }, overrides);
}

test('each site reads its own days; billing reads the hosting statistics and is empty when they could not be read', () => {
  const data = answer();
  assert.deepEqual(api.visitorSeries(data, 'shop').slice(-1), [{day: '2027-01-30', value: 30, pages: 60}]);
  assert.equal(api.visitorSeries(data, 'billing').length, 30);
  assert.deepEqual(api.visitorSeries(data, 'billing')[0], {day: '2027-01-01', value: 1, pages: 2});
  assert.deepEqual(api.visitorSeries(answer({host: {billing: {available: false}}}), 'billing'), []);
  assert.deepEqual(api.visitorSeries(null, 'website'), []);
  assert.deepEqual(api.visitorSeries({sites: {}}, 'pos'), []);
});

test('a period adds up its days and compares with the same length of time just before it', () => {
  const series = api.visitorSeries(answer(), 'website');
  assert.deepEqual(api.visitorFigures(series, 'today'), {value: 30, pages: 60, previous: 29});
  // last 7 days: 24..30 = 189; the 7 before: 17..23 = 140
  assert.deepEqual(api.visitorFigures(series, 'd7'), {value: 189, pages: 378, previous: 140});
  // 30 days: 1..30 = 465, compared with the server's previous_30
  assert.deepEqual(api.visitorFigures(series, 'd30', 100), {value: 465, pages: 930, previous: 100});
  assert.equal(api.visitorFigures(series, 'd30').previous, null, 'no previous_30 (billing): no comparison');
  assert.equal(api.visitorFigures(series.slice(-5), 'd7').previous, null, 'fewer than 14 days: no 7-day comparison');
  assert.deepEqual(api.visitorFigures([], 'd7'), {value: 0, pages: 0, previous: null});
});

test('the change reads as a signed percentage, "new" from nothing, and nothing when there is nothing to compare', () => {
  assert.deepEqual(api.visitorChange(12, 10), {text: '+20%', dir: 1});
  assert.deepEqual(api.visitorChange(8, 10), {text: '−20%', dir: -1});
  assert.deepEqual(api.visitorChange(10, 10), {text: '0%', dir: 0});
  assert.deepEqual(api.visitorChange(5, 0), {text: 'new', dir: 1});
  assert.deepEqual(api.visitorChange(0, 0), {text: '', dir: 0});
  assert.deepEqual(api.visitorChange(5, null), {text: '', dir: 0});
});

test('the sparkline spans the box: the biggest day at the top padding, zero days on the bottom padding', () => {
  const geo = api.sparklineGeometry([0, 5, 10], 200, 48, 5);
  assert.equal(geo.line, 'M0 43 L100 24 L200 5');
  assert.equal(geo.area, 'M0 43 L100 24 L200 5 L200 48 L0 48 Z');
  assert.deepEqual(geo.points.map((p) => p.fx), [0, 0.5, 1]);
  assert.equal(api.sparklineGeometry([0, 0, 0], 200, 48, 5).line, 'M0 43 L100 43 L200 43', 'all zero: a flat line, no division by zero');
  assert.equal(api.sparklineGeometry([7], 200, 48, 5).points[0].fx, 0.5);
  assert.deepEqual(api.sparklineGeometry([], 200, 48, 5), {line: '', area: '', points: []});
});

test('the card draws every site, the tile adds up today, and billing says when its statistics could not be read', () => {
  const {api: local, node} = makeContext();
  local.set(answer(), 'd7');
  local.renderVisitors();
  const grid = node('visitorGrid').innerHTML;
  assert.equal((grid.match(/class="visitor-card/g) || []).length, 5);
  for (const site of ['Website', 'Shop', 'Web POS', 'Lite till', 'Billing system']) assert.match(grid, new RegExp('>' + site + '<'));
  assert.equal(node('tileVisitors').textContent, '120', 'four counted sites x 30 people today (billing is not people)');
  assert.match(node('tileVisitorsSub').textContent, /^756 in the last 7 days$/);
  assert.match(grid, /▲ \+35%/, '189 against 140');
  assert.equal((node('visitorRows').innerHTML.match(/<tr>/g) || []).length, 30);
  assert.match(node('visitorsNote').textContent, /Counting since .*673 people last month, 40 so far this month\./);

  local.set(answer({host: {billing: {available: false}}}), 'today');
  local.renderVisitors();
  const grid2 = node('visitorGrid').innerHTML;
  assert.match(grid2, /visitor-card host unavailable/);
  assert.match(grid2, /statistics could not be read/);
  assert.match(node('visitorsNote').textContent, /could not be read/);
});

test('today shows yesterday as it was; billing has no "today" (the hosting counts once a day) and keeps its visits apart', () => {
  const {api: local, node} = makeContext();
  local.set(answer(), 'today');
  local.renderVisitors();
  const [counted, billing] = node('visitorGrid').innerHTML.split('visitor-card host');
  assert.match(counted, /vc-value">30<\/span><span class="vc-delta flat" title="Yesterday, the whole day">yesterday 29</, 'today is not a fall against all of yesterday');
  assert.doesNotMatch(counted, /▼|▲/);
  assert.match(billing, /vc-value">–</);
  assert.match(billing, /updated once a day by the hosting/);
  local.set(answer(), 'd30');
  local.renderVisitors();
  assert.match(node('visitorGrid').innerHTML.split('visitor-card host')[1], /465<\/span>[\s\S]*visits · 930 pages/);
});

test('the page has the card, its period buttons, a table with one column per site, and the readout outside the glass', () => {
  assert.match(html, /<details class="card after-sign-in" id="visitorsSection" open>/);
  assert.match(html, /id="tileVisitorsBox" data-jump="visitorsSection"/);
  for (const range of Object.keys(api.VISITOR_RANGE_DAYS)) assert.match(html, new RegExp('data-visitor-range="' + range + '"'));
  assert.match(html, /data-visitor-range="d7" aria-pressed="true" class="on"/, 'the page opens on 7 days, as the script does');
  const header = html.match(/<th>Day<\/th>(.*?)<\/tr>/)[1];
  assert.deepEqual(header.match(/<th>([^<]+)<\/th>/g).map((th) => th.replace(/<\/?th>/g, '').replace(' (visits)', '').replace('Billing', 'Billing system')),
    api.VISITOR_SITES.map((s) => s.name));
  const from = html.indexOf('<details class="card after-sign-in" id="visitorsSection"');
  const between = html.slice(from, html.indexOf('id="vizTip"'));
  assert.equal((between.match(/<details/g) || []).length, (between.match(/<\/details>/g) || []).length,
    'the readout is not inside a frosted card (a backdrop-filter would pin position: fixed to the card)');
});

test('the look is loaded after the glass, the cache keys moved on, and the figures are asked once a minute', () => {
  const glass = html.indexOf('href="admin-glass.css');
  const look = html.indexOf('href="dashboard-look.css?v=');
  assert.ok(glass > 0 && look > glass, 'dashboard-look.css comes after admin-glass.css');
  assert.ok(fs.existsSync('public/admin/dashboard-look.css'));
  assert.match(html, /<script src="dashboard\.js\?v=20270102"><\/script>/);
  assert.ok(api.VISITORS_REFRESH_MS >= 60000);
  assert.match(functionSource('loadDashboard'), /refreshVisitors\(\);/);
  assert.match(functionSource('refreshVisitors'), /Date\.now\(\) - visitorsLoadedAt < VISITORS_REFRESH_MS/);
  assert.match(functionSource('refreshVisitors'), /action=admin_visitors/);
});

test('the readout writes text, never HTML', () => {
  const show = functionSource('showSparkPoint');
  assert.doesNotMatch(show, /innerHTML/);
  assert.match(show, /textContent/);
});

test('the first day after the update: zeros, flat lines, no changes, and the note says counting has just started', () => {
  const {api: local, node} = makeContext();
  const zero = () => ({days: days('visitors').map((d) => ({...d, visitors: 0, pageviews: 0})), previous_30: 0});
  local.set(answer({counting_since: null, sites: {website: zero(), shop: zero(), pos: zero(), lite: zero()}, host: {website: {available: false}, billing: {available: false}}}), 'd7');
  local.renderVisitors();
  const grid = node('visitorGrid').innerHTML;
  assert.equal(node('tileVisitors').textContent, '0');
  assert.doesNotMatch(grid, /vc-delta/, 'nothing before, nothing now: no change shown');
  assert.match(grid, /d="M0 43 L[^"]* L200 43"/, 'a flat line on the bottom');
  assert.match(node('visitorsNote').textContent, /^Counting starts with the first visit after this update\./);
  assert.doesNotMatch(node('visitorsNote').textContent, /hosting's own count for all of nexapos\.cc/);
});
