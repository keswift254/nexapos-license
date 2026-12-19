// Signed releases (app 2.1.8+): generator.js must build EXACTLY the text the app signs-checks
// (update_signature.dart releaseSigningText) and must recognise the real keys' signatures.
// Run: node --test tests/
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const script = fs.readFileSync('public/admin/generator.js', 'utf8');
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
const keys = script.match(/const RELEASE_SIGNING_KEYS = \{[\s\S]*?\};/)[0];
const context = vm.createContext({crypto: globalThis.crypto, atob, TextEncoder, Uint8Array});
vm.runInContext([keys, functionSource('releaseSigningText'), functionSource('checkReleaseSignature'),
  'this.releaseSigningText = releaseSigningText; this.checkReleaseSignature = checkReleaseSignature;'].join('\n'), context);

const host = 'https://nexapos-downloads.condojuniur.workers.dev';
// The same release as test/data/update/update_signature_test.dart in the app, signed with openssl.
const fields = {
  version: ' 2.1.8 ',
  windowsInstallerUrl: `${host}/NexaPOS-Setup-2.1.8.exe`,
  windowsInstallerSha256: 'AB220A797BDAD6B1B37C7CFCDF5129AC93A42A4C13CD9B28F57D69BF57B37D5A',
  legacyUrl: `${host}/NexaPOS-Setup-Windows7-8-2.1.8.exe`,
  legacySha256: 'ded98f01aebdae224c1baaf806f54c862ee9ea5c3946d2d548924d80e7cc7125',
  androidUrl: 'https://pub-2a7877d5b6bf40a18da4c1d6ed977081.r2.dev/NexaPOS-2.1.8.apk',
  androidSha256: '63aeedcd06cb66c29753e0fb0ab076aeff63ae573710322fafb9ff65528c66d5',
  patchFromVersion: '2.1.7',
  androidPatchUrl: '', androidPatchSha256: 'ffff - ignored because its URL is blank',
  windowsInstallerPatchUrl: `${host}/patch-2.1.7-2.1.8.zip`,
  windowsInstallerPatchSha256: '1111111111111111111111111111111111111111111111111111111111111111',
  windowsLegacyPatchUrl: '', windowsLegacyPatchSha256: '',
  patchApplierUrl: `${host}/NexaPosPatchApply.exe`,
  patchApplierSha256: '2222222222222222222222222222222222222222222222222222222222222222',
};
const expected = 'NexaPOS release v1\nversion=2.1.8\n'
  + `windows_installer_url=${host}/NexaPOS-Setup-2.1.8.exe\n`
  + 'windows_installer_sha256=ab220a797bdad6b1b37c7cfcdf5129ac93a42a4c13cd9b28f57d69bf57b37d5a\n'
  + `windows_legacy_installer_url=${host}/NexaPOS-Setup-Windows7-8-2.1.8.exe\n`
  + 'windows_legacy_installer_sha256=ded98f01aebdae224c1baaf806f54c862ee9ea5c3946d2d548924d80e7cc7125\n'
  + 'android_url=https://pub-2a7877d5b6bf40a18da4c1d6ed977081.r2.dev/NexaPOS-2.1.8.apk\n'
  + 'android_sha256=63aeedcd06cb66c29753e0fb0ab076aeff63ae573710322fafb9ff65528c66d5\n'
  + 'patch_from_version=2.1.7\nandroid_patch_url=\nandroid_patch_sha256=\n'
  + `windows_installer_patch_url=${host}/patch-2.1.7-2.1.8.zip\n`
  + 'windows_installer_patch_sha256=1111111111111111111111111111111111111111111111111111111111111111\n'
  + 'windows_legacy_installer_patch_url=\nwindows_legacy_installer_patch_sha256=\n'
  + `patch_applier_url=${host}/NexaPosPatchApply.exe\n`
  + 'patch_applier_sha256=2222222222222222222222222222222222222222222222222222222222222222\n';
const MAIN = 'OS+ifipPSr5nQzJYDfvd5KlR79MYveX+//57K8Rhf1rsNtk3O7e3vtdQ8l14r/vEjn6KbWhvFN/XkGkqIyPoCQ==';
const BACKUP = 'WFXZiegA4yQlBhwuQAC1ESgFJ4FhXrpiMuBh1rNgEsMVJBiuDHZj/oYlBcyWP6kMaJU5uCLmeljVYy9xJ/tjDQ==';
const STRANGER = '1/yfmoi1Gwyl1YS0qw0IsA5+rpKptfj/kTmWf4F8J10xxh9DGiuSZ3SeySDScl1JqL3j8Anf25PlcOfAEufUAw==';

test('the generator builds exactly the text the app checks', () => {
  assert.equal(context.releaseSigningText(fields), expected);
});

test('the generator recognises the MAIN and BACKUP keys and nothing else', async () => {
  assert.equal(await context.checkReleaseSignature(expected, MAIN), 'MAIN');
  assert.equal(await context.checkReleaseSignature(expected, BACKUP), 'BACKUP');
  assert.equal(await context.checkReleaseSignature(expected, STRANGER), 'bad');
  assert.equal(await context.checkReleaseSignature(expected.replace('2.1.8.exe', '2.1.9.exe'), MAIN), 'bad');
  assert.equal(await context.checkReleaseSignature(expected, ''), 'bad');
  assert.equal(await context.checkReleaseSignature(expected, '%%%'), 'bad');
});

test('the generator sends the signature and refuses to publish without a matching one', () => {
  const publish = functionSource('publishVersion');
  assert.match(publish, /release_signature: releaseSignature/);
  assert.match(publish, /if \(!releaseSignature\) \{[\s\S]*?return;/);
  assert.match(publish, /signatureState === 'bad'\) \{[\s\S]*?return;/);
  assert.ok(publish.indexOf("signatureState === 'bad'") < publish.indexOf("'?action=set_latest_version'"));
});
