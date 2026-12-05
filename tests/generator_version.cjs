// The version the generator suggests for the next release. Run: node --test tests/
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync('public/admin/generator.js', 'utf8');

/** The source of one top-level function of the script, found by its name and matching braces. */
function functionSource(name) {
  const start = script.search(new RegExp(`(^|\\n)(async )?function ${name}\\(`));
  assert.ok(start >= 0, `function ${name} not found`);
  let depth = 0;
  for (let i = script.indexOf('{', start); i < script.length; i++) {
    if (script[i] === '{') depth++;
    if (script[i] === '}' && --depth === 0) return script.slice(start, i + 1);
  }
  throw new Error(`function ${name} has no end`);
}

const first = script.match(/\nconst FIRST_VERSION_OF_2_LINE = '([^']+)';/);
const context = vm.createContext({});
vm.runInContext(
  [`const FIRST_VERSION_OF_2_LINE = '${first ? first[1] : ''}';`,
    functionSource('incrementPatch'), functionSource('isNewerVersion'), functionSource('suggestedNextVersion'),
    'this.suggestedNextVersion = suggestedNextVersion; this.isNewerVersion = isNewerVersion;'].join('\n'),
  context,
);

test('after 1.0.101 the next release is 2.1.2 (the owner, 2026-12-05)', () => {
  assert.ok(first, 'FIRST_VERSION_OF_2_LINE not found');
  assert.equal(context.suggestedNextVersion('1.0.101'), '2.1.2');
  assert.equal(context.suggestedNextVersion('1.0.9'), '2.1.2');
  assert.equal(context.suggestedNextVersion('2.1.1'), '2.1.2');
});

test('from 2.1.2 on only the last number goes up', () => {
  assert.equal(context.suggestedNextVersion('2.1.2'), '2.1.3');
  assert.equal(context.suggestedNextVersion('2.1.9'), '2.1.10');
  assert.equal(context.suggestedNextVersion('2.1.10'), '2.1.11');
  assert.equal(context.suggestedNextVersion('2.2.0'), '2.2.1');
});

test('versions are compared number by number, as the app does', () => {
  assert.equal(context.isNewerVersion('2.1.2', '1.0.101'), true);
  assert.equal(context.isNewerVersion('1.0.101', '2.1.2'), false);
  assert.equal(context.isNewerVersion('1.0.10', '1.0.9'), true);
  assert.equal(context.isNewerVersion('2.1.2', '2.1.2'), false);
  assert.equal(context.isNewerVersion('2.1', '2.1.0'), false);
});

test('the version box is filled from the published version with this rule, and the download links follow it', () => {
  const load = functionSource('loadSuggestedVersion');
  assert.match(load, /field\.value = data\.success && data\.version \? suggestedNextVersion\(data\.version\) : '1\.0\.0';/);
  assert.match(load, /setSuggestedDownloadUrls\(field\.value\);/);
});
