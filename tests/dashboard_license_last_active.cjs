// The licence check's "Last active" column: a shop the licence server does not see as active but whose devices still
// talk to the sync server is the row to sort out before anything is enforced. Run: node --test tests/
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync('public/admin/dashboard.js', 'utf8');

// The source of one top-level function, found by matching its braces.
function functionSource(name) {
  const start = script.indexOf('function ' + name + '(');
  assert.ok(start >= 0, name + ' is missing');
  let depth = 0;
  for (let i = script.indexOf('{', start); i < script.length; i++) {
    if (script[i] === '{') depth++;
    if (script[i] === '}' && --depth === 0) return script.slice(start, i + 1);
  }
  throw new Error('unbalanced ' + name);
}

const lines = script.split(String.fromCharCode(10));
const constLines = ['const LICENSE_IN_USE_MS ', 'const LICENSE_GOOD_STATES '].map((start) => {
  const line = lines.find((candidate) => candidate.startsWith(start));
  assert.ok(line, start + 'is missing');
  return line;
});
const context = vm.createContext({});
vm.runInContext([...constLines, functionSource('parseServerDate'), functionSource('formatDuration'), functionSource('licenseLastActive'),
  'this.lastActive = licenseLastActive;'].join(String.fromCharCode(10)), context);
const lastActive = context.lastActive;

const now = Date.parse('2026-12-04T20:00:00Z');
const daysAgo = (d) => new Date(now - d * 86400000).toISOString().slice(0, 19).replace('T', ' ');

test('a shop never seen says Never and is not flagged', () => {
  assert.deepEqual({...lastActive({last_seen_at: null, verified_state: 'none'}, now)}, {label: 'Never', inUse: false});
});

test('the time is read as UTC, as the sync server stores it', () => {
  assert.equal(lastActive({last_seen_at: '2026-12-04 17:00:00', verified_state: 'active'}, now).label, '3h 0m ago');
});

test('seen this week without an active licence is flagged, whatever the reason', () => {
  for (const state of ['none', 'expired', 'revoked']) {
    assert.equal(lastActive({last_seen_at: daysAgo(2), verified_state: state}, now).inUse, true, state);
  }
});

test('an active licence, an unchecked shop, or a shop gone quiet for over a week is not flagged', () => {
  assert.equal(lastActive({last_seen_at: daysAgo(1), verified_state: 'active'}, now).inUse, false);
  assert.equal(lastActive({last_seen_at: daysAgo(1), verified_state: null}, now).inUse, false);
  assert.equal(lastActive({last_seen_at: daysAgo(8), verified_state: 'none'}, now).inUse, false);
  assert.equal(lastActive({last_seen_at: daysAgo(8), verified_state: 'none'}, now).label, '8d 0h ago');
});

test('a shop on its free trial is not flagged, the same as an active licence', () => {
  assert.equal(lastActive({last_seen_at: daysAgo(0.1), verified_state: 'trial'}, now).inUse, false);
});

test('the table has a Last active column and the empty row spans every column', () => {
  const html = fs.readFileSync('public/admin/dashboard.html', 'utf8');
  const header = html.match(/<th>Shop<\/th><th>Main device says<\/th>.*?<\/tr>|<th>Shop<\/th><th>Main device says<\/th>[^\n]*/)[0];
  const columns = (header.match(/<th>/g) || []).length;
  assert.equal(columns, 7);
  assert.match(header, /<th>Where the licence is<\/th><th>Last active<\/th><th>Checked<\/th>/);
  const render = functionSource('renderLicenseReport');
  assert.match(render, new RegExp('td\\.colSpan = ' + columns + ';'));
  assert.equal((render.match(/add\(tr, /g) || []).length, columns, 'one cell per column');
});
