async function supportRecovery(action) {
  const deviceId = document.getElementById('recoveryDevice').value.trim();
  if (!deviceId) return showMsg('recoveryMsg', 'Enter the device ID.', false);
  const password = document.getElementById('recoveryPassword');
  password.hidden = true;
  password.value = '';
  try {
    const response = await NexaAdmin.fetch(serverUrl() + '?action=' + action, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ device_id: deviceId }),
    });
    const data = await response.json();
    showMsg('recoveryMsg', data.message || 'Recovery request failed.', data.success === true);
    if (data.success && data.password) {
      password.hidden = false;
      password.value = data.password;
      showMsg('recoveryMsg', 'Username: nexapos-support. ' + data.message, true);
    }
  } catch (_) { showMsg('recoveryMsg', 'Could not reach the server. Try again.', false); }
}
let countdownInterval = null;

// (2026-12-20) Signing in: admin-auth.js (email + password + authenticator code). The page only ever talks to the licence
// server it is served from, so a save can never go to another deployment.
NexaAdmin.start({ mount: document.getElementById('nxAuth') });
loadSuggestedVersion();

// Bumps just the last dotted segment ("1.0.1" -> "1.0.2") - the common
// case by far (a bug-fix release, which is what this admin tool is
// mostly used for). A real minor/major bump is rare enough that it's
// not worth a second control for it here.
function incrementPatch(version) {
  const parts = version.split('.');
  const last = parseInt(parts[parts.length - 1], 10);
  parts[parts.length - 1] = Number.isNaN(last) ? '1' : String(last + 1);
  return parts.join('.');
}

// The owner, 2026-12-05: the release after 1.0.101 is called 2.1.2, and from then on only the last number goes up
// (2.1.3, 2.1.4, ...). So while the published version is older than 2.1.2 the suggestion is 2.1.2 itself; once 2.1.2
// is out, it is the usual "last number + 1" again.
const FIRST_VERSION_OF_2_LINE = '2.1.2';

// Whether dotted version a is newer than b, number by number - the same rule the app uses to decide whether an update
// is newer ("1.0.101" is older than "2.1.2"; "1.0.9" is older than "1.0.10"). A missing or non-numeric part counts as 0.
function isNewerVersion(a, b) {
  const pa = String(a).split('.').map((p) => parseInt(p, 10) || 0);
  const pb = String(b).split('.').map((p) => parseInt(p, 10) || 0);
  for (let i = 0; i < Math.max(pa.length, pb.length); i++) {
    const x = pa[i] || 0;
    const y = pb[i] || 0;
    if (x !== y) return x > y;
  }
  return false;
}

// The version suggested for the next release, from the one published now.
function suggestedNextVersion(published) {
  return isNewerVersion(FIRST_VERSION_OF_2_LINE, published) ? FIRST_VERSION_OF_2_LINE : incrementPatch(published);
}

// Locked to auto-computed-from-the-currently-published-version on
// purpose - a hand-typed version field is exactly what produced a
// broken publish once already ("Version 1.0.2" typed as literal text,
// which the app's numeric version comparison silently treated as
// 0.0.2). Deriving it removes that whole class of mistake.
//
// Also remembers the currently-published hashes (publishedShas) so
// hashPublishFile can tell "genuinely new file" apart from "someone
// published a new version number without actually rebuilding" - which
// happened twice for real (1.0.2 and again at 1.0.4/1.0.5) before this
// existed: the URLs never changed, so the "update" silently reinstalled
// the same bits every time and devices never actually moved version.
let publishedShas = {
  windowsInstaller: null,
  android: null,
  windowsLegacy: null,
  // Tracked alongside the hashes above so the delta-patch box (see
  // togglePatchPublish) can prefill "built FROM version" with the
  // version this page loaded as currently-published, and can carry the
  // patch applier's URL/hash forward release to release without
  // re-pasting it every time - it rarely changes (see patch_applier_url's
  // own doc comment in update_gateway.dart).
  currentVersion: null,
  patchApplierUrl: null,
  patchApplierSha256: null,
};

// Big downloads live on Cloudflare, NOT GitHub. Measured 2026-09-24 from
// the operator's Kenyan network: GitHub Pages (a Fastly edge in the UAE)
// managed ~2-4 KB/s per connection - a 19 MB installer took over an hour -
// while Cloudflare gave ~4 MB/s for the same files. GitHub Releases was
// tried earlier (1.0.34) and was worse, and also sends no CORS header, which
// breaks this page's own "Fetch & verify files". Both hosts below send
// Access-Control-Allow-Origin: * (Workers via publish-downloads/_headers,
// R2 via the bucket's CORS policy), which the URL-exists check and
// "Fetch & verify" need, because they are browser fetches.
//   - DOWNLOADS_HOST: Cloudflare Workers static assets, fed by the private
//     repo keswift254/nexapos-downloads (push to main = deploy). Each file
//     must stay under 25 MiB: Windows installers, patch bundles, the patch
//     applier.
//   - APK_HOST: Cloudflare R2 bucket nexapos-apk (public r2.dev URL); the
//     APK is over the 25 MiB limit. Uploaded by hand in the R2 dashboard.
const DOWNLOADS_HOST = 'https://nexapos-downloads.condojuniur.workers.dev';
const APK_HOST = 'https://pub-2a7877d5b6bf40a18da4c1d6ed977081.r2.dev';

function setSuggestedDownloadUrls(version) {
  document.getElementById('publishWindowsInstallerUrl').value =
    `${DOWNLOADS_HOST}/NexaPOS-Setup-${version}.exe`;
  document.getElementById('publishAndroidUrl').value =
    `${APK_HOST}/NexaPOS-${version}.apk`;
  // The Windows 7/8 edition is ticked by default, so its address follows the version too (it used to be filled in only when the box was ticked by hand).
  if (includeLegacy()) {
    document.getElementById('publishWindowsLegacyUrl').value = suggestedLegacyUrl(version);
  }
}

function suggestedLegacyUrl(version) {
  return `${DOWNLOADS_HOST}/NexaPOS-Setup-Windows7-8-${version}.exe`;
}

function includeLegacy() {
  return document.getElementById('publishIncludeLegacy').checked;
}

// The Windows 7/8 edition is optional per release. Unticked, its fields are
// hidden AND cleared, so nothing left over from an earlier attempt can be
// published by accident.
function toggleLegacyPublish() {
  const on = includeLegacy();
  document.getElementById('legacyPublishFields').hidden = !on;
  const url = document.getElementById('publishWindowsLegacyUrl');
  const sha = document.getElementById('publishWindowsLegacySha256');
  url.value = on ? suggestedLegacyUrl(document.getElementById('publishVersion').value.trim()) : '';
  sha.value = '';
  document.getElementById('publishWindowsLegacyProgress').textContent = '';
  updatePublishButtonState();
}

function includePatches() {
  return document.getElementById('publishIncludePatches').checked;
}

// Same "hide AND clear when unticked" rule as toggleLegacyPublish, for the
// same reason: nothing left over from an earlier attempt (or an earlier
// release that used patches) can be published by accident just because the
// box happens to be unticked this time. Turning it back ON re-prefills
// "built FROM version" and the patch applier fields from whatever this page
// most recently saw as currently published (see loadSuggestedVersion) - the
// applier in particular rarely changes release to release, so this saves
// re-pasting it every time.
function togglePatchPublish() {
  const on = includePatches();
  document.getElementById('patchPublishFields').hidden = !on;
  document.getElementById('publishPatchFromVersion').value = on ? (publishedShas.currentVersion || '') : '';
  document.getElementById('publishAndroidPatchUrl').value = '';
  document.getElementById('publishAndroidPatchSha256').value = '';
  document.getElementById('publishWindowsInstallerPatchUrl').value = '';
  document.getElementById('publishWindowsInstallerPatchSha256').value = '';
  document.getElementById('publishWindowsLegacyPatchUrl').value = '';
  document.getElementById('publishWindowsLegacyPatchSha256').value = '';
  document.getElementById('publishPatchApplierUrl').value = on ? (publishedShas.patchApplierUrl || '') : '';
  document.getElementById('publishPatchApplierSha256').value = on ? (publishedShas.patchApplierSha256 || '') : '';
  ['publishAndroidPatchProgress', 'publishWindowsInstallerPatchProgress', 'publishWindowsLegacyPatchProgress', 'publishPatchApplierProgress']
    .forEach((id) => { document.getElementById(id).textContent = ''; });
  updatePublishButtonState();
}

async function loadSuggestedVersion() {
  const field = document.getElementById('publishVersion');
  try {
    const res = await NexaAdmin.fetch(serverUrl() + '?action=latest_version');
    const data = await res.json();
    field.value = data.success && data.version ? suggestedNextVersion(data.version) : '1.0.0';
    setSuggestedDownloadUrls(field.value);
    if (data.success) {
      publishedShas = {
        windowsInstaller: data.windows_installer_sha256 || null,
        android: data.android_sha256 || null,
        windowsLegacy: data.windows_legacy_installer_sha256 || null,
        currentVersion: data.version || null,
        patchApplierUrl: data.patch_applier_url || null,
        patchApplierSha256: data.patch_applier_sha256 || null,
      };
    }
  } catch (e) {
    field.placeholder = 'Could not auto-fill - check server address above';
  }
}

// onProgress(receivedBytes, totalBytes|0, phase, bytesPerSec) where
// phase is 'downloading' or 'hashing' - lets the caller show real
// numbers instead of a placeholder that can't be told apart from being
// stuck.
async function sha256OfUrl(url, onProgress) {
  // A multi-ten-megabyte download over a flaky connection can drop with
  // a generic "Failed to fetch" that a plain retry clears right up -
  // seen in practice on the ~75MB Android APK specifically, never the
  // much smaller Windows EXE. Three tries, no backoff needed since the
  // failure mode here is a dropped connection, not a rate limit.
  let lastError;
  for (let attempt = 1; attempt <= 3; attempt++) {
    try {
      const res = await fetch(url, { cache: 'no-store' });
      if (!res.ok) throw new Error(`HTTP ${res.status}`);
      const total = Number(res.headers.get('Content-Length')) || 0;
      // Streamed via the reader (rather than a single res.arrayBuffer())
      // purely so onProgress has something to report as bytes actually
      // arrive - digesting still needs the whole thing assembled first,
      // since SubtleCrypto has no incremental/streaming digest API.
      const reader = res.body.getReader();
      const chunks = [];
      let received = 0;
      // Instantaneous rate over the window since the last UI update
      // (throttled to ~4x/sec) rather than a running average since the
      // start - a running average would still read "slow" for a while
      // after a bad start even once the transfer actually sped up.
      let windowStart = performance.now();
      let windowBytes = 0;
      for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        chunks.push(value);
        received += value.length;
        windowBytes += value.length;
        const elapsed = performance.now() - windowStart;
        if (onProgress && elapsed >= 250) {
          onProgress(received, total, 'downloading', windowBytes / (elapsed / 1000));
          windowStart = performance.now();
          windowBytes = 0;
        }
      }
      const buffer = new Uint8Array(received);
      let offset = 0;
      for (const chunk of chunks) {
        buffer.set(chunk, offset);
        offset += chunk.length;
      }
      if (onProgress) onProgress(received, total, 'hashing');
      const digest = await crypto.subtle.digest('SHA-256', buffer);
      return Array.from(new Uint8Array(digest)).map(b => b.toString(16).padStart(2, '0')).join('');
    } catch (e) {
      lastError = e;
    }
  }
  throw lastError;
}

function formatMB(bytes) {
  return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
}

function formatSpeed(bytesPerSec) {
  return (bytesPerSec / (1024 * 1024)).toFixed(2) + ' MB/s';
}

function isValidSha256(value) {
  return /^[0-9a-f]{64}$/i.test(value.trim());
}

// Publishing no longer strictly requires this - the SHA-256 fields are
// plain editable inputs, so a hash already known from a local build
// (computed by whatever's fastest on hand, without waiting on a
// download through this page) can just be pasted in directly. This
// fetches the real file at the Windows/Android URL and hashes it
// client-side as the slower but drift-proof alternative: the hash can
// never be wrong relative to what the URL actually serves, and (see
// hashBothPublishFiles) it also catches "that URL still serves the old
// build" before a version bump announces an update with nothing new
// behind it - neither of which a pasted-in hash can promise.
async function hashPublishFile(platform) {
  const fieldIds = {
    windowsInstaller: ['publishWindowsInstallerUrl', 'publishWindowsInstallerSha256', 'publishWindowsInstallerProgress'],
    android: ['publishAndroidUrl', 'publishAndroidSha256', 'publishAndroidProgress'],
    windowsLegacy: ['publishWindowsLegacyUrl', 'publishWindowsLegacySha256', 'publishWindowsLegacyProgress'],
    androidPatch: ['publishAndroidPatchUrl', 'publishAndroidPatchSha256', 'publishAndroidPatchProgress'],
    windowsInstallerPatch: ['publishWindowsInstallerPatchUrl', 'publishWindowsInstallerPatchSha256', 'publishWindowsInstallerPatchProgress'],
    windowsLegacyPatch: ['publishWindowsLegacyPatchUrl', 'publishWindowsLegacyPatchSha256', 'publishWindowsLegacyPatchProgress'],
    patchApplier: ['publishPatchApplierUrl', 'publishPatchApplierSha256', 'publishPatchApplierProgress'],
  };
  const [urlId, shaId, progressId] = fieldIds[platform];
  const urlField = document.getElementById(urlId);
  const shaField = document.getElementById(shaId);
  const progressEl = document.getElementById(progressId);
  const url = urlField.value.trim();
  if (!url) return null;
  shaField.value = '';
  shaField.placeholder = 'Fetching and hashing...';
  if (progressEl) progressEl.textContent = 'Starting…';
  try {
    const hash = await sha256OfUrl(url, (received, total, phase, bytesPerSec) => {
      if (!progressEl) return;
      if (phase === 'hashing') {
        progressEl.textContent = 'Verifying checksum…';
      } else if (total) {
        const pct = Math.round((received / total) * 100);
        progressEl.textContent = `Downloading… ${formatMB(received)} / ${formatMB(total)} (${pct}%) - ${formatSpeed(bytesPerSec)}`;
      } else {
        progressEl.textContent = `Downloading… ${formatMB(received)} - ${formatSpeed(bytesPerSec)}`;
      }
    });
    shaField.value = hash;
    shaField.placeholder = '';
    updatePublishButtonState();
    if (progressEl) progressEl.textContent = 'Verified ✓';
    return hash;
  } catch (e) {
    // GitHub Release assets redirect to release-assets.githubusercontent.com
    // (Azure Blob Storage), which sends no Access-Control-Allow-Origin at
    // all - the browser blocks the cross-origin fetch itself before this
    // page ever sees a real response, always surfacing as this same
    // generic TypeError regardless of the file or connection. There's no
    // client-side fix for that; paste the hash in directly instead (from
    // `sha256sum` / `Get-FileHash` on the file you built, or a fetch/hash
    // done against a CORS-friendly host like GitHub Pages).
    const looksLikeCors = url.includes('github.com/') && url.includes('/releases/download/');
    shaField.placeholder = looksLikeCors
      ? 'GitHub Releases blocks this kind of check (no CORS header) - paste the SHA-256 in manually instead.'
      : 'Could not fetch/hash this file: ' + e;
    if (progressEl) progressEl.textContent = '';
    updatePublishButtonState();
    return null;
  }
}

// Publish only needs both URLs filled in and both SHA-256 fields
// holding something that's at least shaped like a real hash - it
// doesn't care whether that hash arrived by typing it in or by
// hashPublishFile() actually fetching the file, so this is the single
// place both paths funnel through to arm/disarm the button.
// A patch pair is "ready" either left completely blank (it's optional) or
// filled in with a URL and a validly-shaped SHA-256 - same permissive-but-
// not-half-filled-in rule applied to each of the four patch pairs below.
function patchPairReady(urlId, shaId) {
  const url = document.getElementById(urlId).value.trim();
  if (!url) return true;
  return isValidSha256(document.getElementById(shaId).value);
}

function updatePublishButtonState() {
  const windowsInstallerUrl = document.getElementById('publishWindowsInstallerUrl').value.trim();
  const androidUrl = document.getElementById('publishAndroidUrl').value.trim();
  const windowsInstallerSha256 = document.getElementById('publishWindowsInstallerSha256').value;
  const androidSha256 = document.getElementById('publishAndroidSha256').value;
  const legacyReady = !includeLegacy() || (
    document.getElementById('publishWindowsLegacyUrl').value.trim() &&
    isValidSha256(document.getElementById('publishWindowsLegacySha256').value));
  const patchesReady = !includePatches() || (
    patchPairReady('publishAndroidPatchUrl', 'publishAndroidPatchSha256') &&
    patchPairReady('publishWindowsInstallerPatchUrl', 'publishWindowsInstallerPatchSha256') &&
    patchPairReady('publishWindowsLegacyPatchUrl', 'publishWindowsLegacyPatchSha256') &&
    patchPairReady('publishPatchApplierUrl', 'publishPatchApplierSha256'));
  const ready = windowsInstallerUrl && androidUrl &&
    isValidSha256(windowsInstallerSha256) && isValidSha256(androidSha256) && legacyReady && patchesReady;
  document.getElementById('publishBtn').disabled = !ready;
}

async function hashBothPublishFiles() {
  const btn = document.getElementById('hashFilesBtn');
  const publishBtn = document.getElementById('publishBtn');
  btn.disabled = true;
  publishBtn.disabled = true;
  document.getElementById('hashMsg').className = 'msg';
  try {
    // Sequential, not Promise.all - measured for real: a direct browser
    // download of the same GitHub Releases file ran ~200 KB/s, but
    // fetching the ~18MB EXE and ~75MB APK at the same time through here
    // dragged both down to ~20 KB/s combined, a far worse hit than an
    // even bandwidth split would explain. Whatever the exact cause
    // (connection contention, or the two read-loops/digests competing
    // on the main thread), one at a time is dramatically faster in
    // practice despite "sounding" slower on paper.
    const windowsInstallerSha = await hashPublishFile('windowsInstaller');
    const androidSha = await hashPublishFile('android');
    const legacySha = includeLegacy() ? await hashPublishFile('windowsLegacy') : true;
    if (!windowsInstallerSha || !androidSha || !legacySha) {
      showMsg('hashMsg', 'Could not fetch/hash one or more files - check the field(s) above for details (GitHub Releases URLs need the SHA-256 pasted in manually; see the placeholder text).', false);
      return;
    }
    // The optional patch files and the patch applier: the same button hashes
    // every one that has a URL (a blank one is simply not part of this release).
    // Until now they were hashed only when their own URL field was edited, so a
    // click here skipped them and their SHA-256 boxes stayed empty or stale.
    const failedPatchFiles = [];
    let patchFilesChecked = 0;
    if (includePatches()) {
      for (const [platform, urlId, label] of PATCH_PUBLISH_FILES) {
        if (!document.getElementById(urlId).value.trim()) continue;
        patchFilesChecked++;
        if (!await hashPublishFile(platform)) failedPatchFiles.push(label);
      }
    }
    if (failedPatchFiles.length) {
      updatePublishButtonState();
      showMsg(
        'hashMsg',
        `Could not fetch/hash: ${failedPatchFiles.join(', ')} - check the field(s) above for details. The installers themselves verified fine.`,
        false,
      );
      return;
    }
    const staleWindowsInstaller = publishedShas.windowsInstaller && windowsInstallerSha === publishedShas.windowsInstaller;
    const staleAndroid = publishedShas.android && androidSha === publishedShas.android;
    const staleLegacy = includeLegacy() && publishedShas.windowsLegacy && legacySha === publishedShas.windowsLegacy;
    if (staleWindowsInstaller || staleAndroid || staleLegacy) {
      const staleList = [staleWindowsInstaller && 'Windows setup EXE', staleAndroid && 'Android', staleLegacy && 'Windows 7/8 setup EXE'].filter(Boolean);
      const which = staleList.join(', ');
      showMsg(
        'hashMsg',
        `${which} file${staleList.length > 1 ? 's are' : ' is'} identical to what's already published - `
          + `looks like the new build wasn't actually pushed to the download site yet. Rebuild and push first, then try again.`,
        false,
      );
      // Overrides updatePublishButtonState()'s otherwise-correct "both
      // fields look like valid hashes" verdict - a hash that's real but
      // identical to the currently-published one is exactly the case
      // this whole check exists to block.
      publishBtn.disabled = true;
      return;
    }
    showMsg(
      'hashMsg',
      patchFilesChecked
        ? `Every file verified (installers plus ${patchFilesChecked} patch file${patchFilesChecked === 1 ? '' : 's'}/applier) and the installers are genuinely different from the currently-published version.`
        : 'Every file verified and is genuinely different from the currently-published version.',
      true,
    );
  } finally {
    btn.disabled = false;
  }
}

// The optional delta-update files, in the order they are fetched: [key given to
// hashPublishFile, id of its URL box, name used in messages].
const PATCH_PUBLISH_FILES = [
  ['androidPatch', 'publishAndroidPatchUrl', 'Android patch'],
  ['windowsInstallerPatch', 'publishWindowsInstallerPatchUrl', 'Windows patch'],
  ['windowsLegacyPatch', 'publishWindowsLegacyPatchUrl', 'Windows 7/8 patch'],
  ['patchApplier', 'publishPatchApplierUrl', 'patch applier'],
];

function serverUrl() {
  return new URL('../index.php', location.href).href;
}
/** Truthy once signed in. */
function adminSecret() {
  return window.NexaAdmin && NexaAdmin.signedIn() ? 'session' : '';
}
function expiryMinutes() {
  const preset = document.getElementById('expiryPreset').value;
  if (preset !== 'custom') return parseInt(preset, 10);
  return parseInt(document.getElementById('expiryCustom').value, 10) || 30;
}
function onExpiryPresetChange() {
  const isCustom = document.getElementById('expiryPreset').value === 'custom';
  document.getElementById('expiryCustom').style.display = isCustom ? 'block' : 'none';
}
function durationDays() {
  const preset = document.getElementById('durationPreset').value;
  if (preset === '') return null;
  if (preset !== 'custom') return parseInt(preset, 10);
  return parseInt(document.getElementById('durationCustom').value, 10) || null;
}
function onDurationPresetChange() {
  const isCustom = document.getElementById('durationPreset').value === 'custom';
  document.getElementById('durationCustom').style.display = isCustom ? 'block' : 'none';
}
function showMsg(id, text, ok) {
  const el = document.getElementById(id);
  el.textContent = text;
  el.className = 'msg show ' + (ok ? 'ok' : 'err');
}

async function generateKey() {
  const btn = document.getElementById('generateBtn');
  btn.disabled = true;
  document.getElementById('generateMsg').className = 'msg';
  try {
    const days = durationDays();
    const res = await NexaAdmin.fetch(serverUrl() + '?action=issue', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ expiry_minutes: expiryMinutes(), license_duration_days: days }),
    });
    const data = await res.json();
    if (!data.success) {
      showMsg('generateMsg', data.message || 'Could not generate a key.', false);
      document.getElementById('result').className = 'result';
      return;
    }
    document.getElementById('codeText').textContent = data.code;
    document.getElementById('durationText').textContent = days
      ? `Once activated, valid for ${days} day${days === 1 ? '' : 's'}`
      : 'Once activated, never expires';
    document.getElementById('result').className = 'result show';
    startCountdown(data.expires_at);
    downloadKeyPdf(data, days);
  } catch (e) {
    showMsg('generateMsg', 'Could not reach the license server: ' + e, false);
  } finally {
    btn.disabled = false;
  }
}

// Receipt-width (80mm) rather than a full page - matches the thermal
// receipt printers these shops already use for POS receipts, and a
// single short code doesn't need a full sheet. jsPDF's own save()
// triggers a normal browser download, which lands wherever downloads
// normally go on that device (Downloads folder on desktop, the Files/
// Downloads app on mobile) - no separate device-specific handling
// needed, the browser already does the right thing per platform.
// sequence_number is license_keys.id itself (see index.php's issue
// action) - "Key No." on the PDF always matches that row 1:1.
function downloadKeyPdf(data, durationDaysValue) {
  const { jsPDF } = window.jspdf;
  const doc = new jsPDF({ unit: 'mm', format: [80, 120] });
  const centerX = 40;
  let y = 12;

  doc.setFont('helvetica', 'bold');
  doc.setFontSize(12);
  doc.text('NexaPOS License Key', centerX, y, { align: 'center' });
  y += 7;

  doc.setFont('helvetica', 'normal');
  doc.setFontSize(9);
  const seq = String(data.sequence_number ?? '').padStart(4, '0');
  doc.text(`Key No. ${seq}`, centerX, y, { align: 'center' });
  y += 8;

  doc.setDrawColor(200);
  doc.line(6, y, 74, y);
  y += 8;

  doc.setFont('courier', 'bold');
  doc.setFontSize(16);
  doc.text(data.code, centerX, y, { align: 'center' });
  y += 10;

  doc.setFont('helvetica', 'normal');
  doc.setFontSize(8);
  const issuedAt = new Date().toISOString().replace('T', ' ').slice(0, 16) + ' UTC';
  doc.text(`Issued: ${issuedAt}`, centerX, y, { align: 'center' });
  y += 5;
  const expiresAt = (data.expires_at || '').slice(0, 16);
  doc.text(`Activation window closes: ${expiresAt}`, centerX, y, { align: 'center', maxWidth: 68 });
  y += 5;
  doc.text(
    durationDaysValue
      ? `Once activated: valid ${durationDaysValue} day${durationDaysValue === 1 ? '' : 's'}`
      : 'Once activated: never expires',
    centerX, y, { align: 'center' }
  );
  y += 8;

  doc.setDrawColor(200);
  doc.line(6, y, 74, y);
  y += 6;
  doc.setFontSize(7);
  doc.text('One-time use - locks to the first device that activates it.', centerX, y, { align: 'center', maxWidth: 68 });

  doc.save(`NexaPOS-Key-${seq}-${data.code}.pdf`);
}

function startCountdown(expiresAtUtc) {
  if (countdownInterval) clearInterval(countdownInterval);
  const expiry = new Date(expiresAtUtc.replace(' ', 'T') + 'Z').getTime();
  const tick = () => {
    const remaining = Math.max(0, Math.floor((expiry - Date.now()) / 1000));
    const timerEl = document.getElementById('timerText');
    if (remaining <= 0) {
      timerEl.textContent = 'Expired - generate a new one if the customer hasn\'t activated yet.';
      clearInterval(countdownInterval);
      return;
    }
    const d = Math.floor(remaining / 86400);
    const h = Math.floor((remaining % 86400) / 3600);
    const m = Math.floor((remaining % 3600) / 60);
    const s = remaining % 60;
    let parts;
    if (d > 0) parts = `${d}d ${h}h ${m}m`;
    else if (h > 0) parts = `${h}h ${m}m`;
    else parts = `${m}m ${s.toString().padStart(2, '0')}s`;
    timerEl.textContent = `Expires in ${parts}`;
  };
  tick();
  countdownInterval = setInterval(tick, 1000);
}

async function revokeKey() {
  const code = document.getElementById('revokeCode').value.trim();
  if (!code) return;
  document.getElementById('revokeMsg').className = 'msg';
  try {
    const res = await NexaAdmin.fetch(serverUrl() + '?action=revoke', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ code }),
    });
    const data = await res.json();
    if (data.success && data.revoked) {
      showMsg('revokeMsg', 'Revoked.', true);
    } else {
      showMsg('revokeMsg', data.message || 'That code was not found.', false);
    }
  } catch (e) {
    showMsg('revokeMsg', 'Could not reach the license server: ' + e, false);
  }
}

async function unrevokeLicense() {
  const deviceId = document.getElementById('unrevokeDevice').value.trim();
  if (!deviceId) return showMsg('unrevokeMsg', 'Enter the device ID.', false);
  const btn = document.querySelector('#unrevokeDevice ~ button');
  btn.disabled = true;
  showMsg('unrevokeMsg', 'Restoring - this can take up to a minute if the platform server is waking up…', true);
  try {
    const res = await NexaAdmin.fetch(serverUrl() + '?action=unrevoke', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ device_id: deviceId }),
    });
    const data = await res.json();
    // Green only when the whole job is done: something was actually restored,
    // the platform answered (an unanswered platform leaves the device possibly
    // still disabled), and the license has not also run out. A half-restored
    // device looks fixed and is not.
    const fullyOk = data.success === true && !data.expired && data.platform_reached === true
      && (data.license_restored === true || data.platform_restored === true);
    showMsg('unrevokeMsg', data.message || 'Could not unrevoke.', fullyOk);
  } catch (e) {
    showMsg('unrevokeMsg', 'Could not reach the license server: ' + e, false);
  } finally {
    btn.disabled = false;
  }
}

async function extendLicense() {
  const code = document.getElementById('extendCode').value.trim();
  const extraDays = parseInt(document.getElementById('extendDays').value, 10);
  document.getElementById('extendMsg').className = 'msg';
  if (!code || !extraDays || extraDays < 1) {
    showMsg('extendMsg', 'Enter the code and a positive number of days.', false);
    return;
  }
  try {
    const res = await NexaAdmin.fetch(serverUrl() + '?action=extend', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ code, extra_days: extraDays }),
    });
    const data = await res.json();
    if (data.success) {
      showMsg('extendMsg', `Extended - now valid until ${data.valid_until} UTC.`, true);
    } else {
      showMsg('extendMsg', data.message || 'Could not extend that key.', false);
    }
  } catch (e) {
    showMsg('extendMsg', 'Could not reach the license server: ' + e, false);
  }
}

async function setLicenseExpiry() {
  const code = document.getElementById('setExpiryCode').value.trim();
  const localValue = document.getElementById('setExpiryDate').value;
  document.getElementById('setExpiryMsg').className = 'msg';
  if (!code || !localValue) {
    showMsg('setExpiryMsg', 'Enter the activated license code and its new expiry date.', false);
    return;
  }
  const expiry = new Date(localValue);
  if (Number.isNaN(expiry.getTime())) {
    showMsg('setExpiryMsg', 'Enter a valid expiry date and time.', false);
    return;
  }
  if (!confirm(`Set license ${code.toUpperCase()} to expire at ${expiry.toLocaleString()}?\n\nThis replaces its current expiry date.`)) return;

  const btn = document.getElementById('setExpiryBtn');
  btn.disabled = true;
  try {
    const res = await NexaAdmin.fetch(serverUrl() + '?action=set_expiry', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ code, valid_until: expiry.toISOString() }),
    });
    const data = await res.json();
    if (data.success) {
      showMsg('setExpiryMsg', `Expiry changed - now valid until ${data.valid_until} UTC.`, true);
    } else {
      showMsg('setExpiryMsg', data.message || 'Could not change that expiry date.', false);
    }
  } catch (e) {
    showMsg('setExpiryMsg', 'Could not reach the license server: ' + e, false);
  } finally {
    btn.disabled = false;
  }
}

/** Owner, 2026-12-19: an expiring license made never-expiring (set_expiry does the other way round). */
async function setLicenseNeverExpires() {
  const code = document.getElementById('setExpiryCode').value.trim();
  document.getElementById('setExpiryMsg').className = 'msg';
  if (!code) {
    showMsg('setExpiryMsg', 'Enter the activated license code.', false);
    return;
  }
  if (!confirm(`Make license ${code.toUpperCase()} never expire?\n\nThis takes away its current end date.`)) return;

  const btn = document.getElementById('setNeverExpiresBtn');
  btn.disabled = true;
  try {
    const res = await NexaAdmin.fetch(serverUrl() + '?action=set_never_expires', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ code }),
    });
    const data = await res.json();
    if (data.success) {
      showMsg('setExpiryMsg', data.unchanged ? 'This license already never expires.' : 'Done - this license now never expires.', true);
    } else {
      showMsg('setExpiryMsg', data.message || 'Could not change that license.', false);
    }
  } catch (e) {
    showMsg('setExpiryMsg', 'Could not reach the license server: ' + e, false);
  } finally {
    btn.disabled = false;
  }
}

// ---- Customers and purchases -------------------------------------------------
// Everything below builds its rows with textContent, never innerHTML: emails and
// device IDs are typed into the app by whoever installs it, so they are not
// trusted, and this page is where the admin secret lives.
function node(tag, className, text) {
  const n = document.createElement(tag);
  if (className) n.className = className;
  if (text !== undefined && text !== null) n.textContent = String(text);
  return n;
}
function chip(kind, text) { return node('span', 'chip ' + kind, text); }
function utc(s) { return s ? String(s).slice(0, 16) + ' UTC' : '-'; }
function isPast(s) { return !!s && new Date(String(s).replace(' ', 'T') + 'Z').getTime() < Date.now(); }
function listTitle(text) { return node('div', 'list-title', text); }

async function adminCall(action, body) {
  const options = { cache: 'no-store', headers: { 'Content-Type': 'application/json' } };
  if (body) { options.method = 'POST'; options.body = JSON.stringify(body); }
  const res = await NexaAdmin.fetch(serverUrl() + '?action=' + action, options);
  return res.json();
}

function licenseStatusChip(l) {
  if (l.revoked) return chip('bad', 'Revoked');
  if (!l.device_id) return chip('mute', 'Not used yet');
  if (l.valid_until && isPast(l.valid_until)) return chip('warn', 'Expired');
  return chip('ok', 'Active');
}
function purchaseStatusChip(p) {
  switch (p.status) {
    case 'issued': return chip('ok', 'Issued');
    case 'paid': return chip('warn', 'Paid - not collected yet');
    case 'failed': return chip('bad', 'Failed');
    default: return chip('mute', 'Waiting for payment');
  }
}
// How long a plan lasts, in words: months and/or days (the test plan is one day).
function planLength(p) {
  if (p.lifetime) return 'Lifetime';
  const parts = [];
  if (p.months > 0) parts.push(`${p.months} month${p.months === 1 ? '' : 's'}`);
  if (p.days > 0) parts.push(`${p.days} day${p.days === 1 ? '' : 's'}`);
  return parts.join(' + ') || '-';
}
function purchaseItem(p) {
  const item = node('div', 'item');
  const top = node('div', 'top');
  top.append(node('span', null, `KSh ${p.amount_kes} - ${planLength(p)}${p.plan_id === 'test' ? ' (test plan)' : ''}`), purchaseStatusChip(p));
  item.append(top);
  item.append(node('div', 'dim', `${p.email} - ${utc(p.paid_at || p.created_at)}`));
  item.append(node('div', 'dim', `Device: ${p.device_id}`));
  if (p.license_code) item.append(node('div', 'dim', `License: ${p.license_code}`));
  return item;
}

function renderFind(data) {
  const out = document.getElementById('findResult');
  out.replaceChildren();
  if (data.lead) {
    out.append(listTitle('Registered on the website'));
    const item = node('div', 'item');
    item.append(node('div', null, data.lead.name || '-'));
    item.append(node('div', 'dim', [data.lead.business_name, data.lead.phone, data.lead.email].filter(Boolean).join(' - ')));
    const leadList = node('div', 'list');
    leadList.append(item);
    out.append(leadList);
  }
  out.append(listTitle('Licenses'));
  const licenses = node('div', 'list');
  if (!data.licenses.length) licenses.append(node('div', 'empty', 'No license found.'));
  for (const l of data.licenses) {
    const item = node('div', 'item');
    const top = node('div', 'top');
    top.append(node('span', 'mono', l.code), licenseStatusChip(l));
    item.append(top);
    item.append(node('div', 'dim', l.device_id ? `On device: ${l.device_id}` : 'Not on any device yet'));
    item.append(node('div', 'dim', l.valid_until ? `Valid until ${utc(l.valid_until)}` : (l.device_id ? 'Never expires' : '')));
    if (l.device_id && !l.revoked) {
      const expiry = node('button', 'small secondary', 'Change expiry date...');
      expiry.style.marginTop = '8px';
      expiry.onclick = () => {
        document.getElementById('setExpiryCode').value = l.code;
        document.getElementById('setExpiryDate').focus();
        document.getElementById('setExpiryCard').scrollIntoView({ behavior: 'smooth', block: 'center' });
      };
      item.append(expiry);
      const move = node('button', 'small secondary', 'Move to a new device...');
      move.style.marginTop = '8px';
      move.style.marginLeft = '8px';
      move.onclick = () => {
        document.getElementById('moveFrom').value = l.code;
        document.getElementById('moveTo').focus();
        document.getElementById('moveTo').scrollIntoView({ behavior: 'smooth', block: 'center' });
      };
      item.append(move);
    }
    licenses.append(item);
  }
  out.append(licenses);
  out.append(listTitle('Payments made in the app'));
  const purchases = node('div', 'list');
  if (!data.purchases.length) purchases.append(node('div', 'empty', 'None.'));
  for (const p of data.purchases) purchases.append(purchaseItem(p));
  out.append(purchases);
  if (data.transfers.length) {
    out.append(listTitle('Moves between devices'));
    const moves = node('div', 'list');
    for (const t of data.transfers) {
      const item = node('div', 'item');
      item.append(node('div', 'mono', t.code));
      item.append(node('div', 'dim', `${t.from_device_id || '-'}  ->  ${t.to_device_id}`));
      item.append(node('div', 'dim', `${utc(t.created_at)} - by ${t.moved_by === 'admin' ? 'you' : 'the customer'}`));
      moves.append(item);
    }
    out.append(moves);
  }
}

async function findCustomer() {
  const query = document.getElementById('findQuery').value.trim();
  document.getElementById('findMsg').className = 'msg';
  document.getElementById('findResult').replaceChildren();
  if (!query) return showMsg('findMsg', 'Enter an email, a device ID or a license code.', false);
  const btn = document.getElementById('findBtn');
  btn.disabled = true;
  try {
    const data = await adminCall('find_license', { query });
    if (!data.success) return showMsg('findMsg', data.message || 'Could not look that up.', false);
    renderFind(data);
  } catch (e) {
    showMsg('findMsg', 'Could not reach the license server: ' + e, false);
  } finally {
    btn.disabled = false;
  }
}

async function moveLicense() {
  const from = document.getElementById('moveFrom').value.trim();
  const to = document.getElementById('moveTo').value.trim();
  document.getElementById('moveMsg').className = 'msg';
  if (!from || !to) return showMsg('moveMsg', 'Enter the license code (or old device ID) and the new device ID.', false);
  if (!confirm(`Move the license on "${from}" to the device "${to}"?\n\nThe old device stops being licensed.`)) return;
  const btn = document.getElementById('moveBtn');
  btn.disabled = true;
  try {
    // A license code is 10 characters from an alphabet with no dashes; a device ID
    // is longer. Anything else is treated as the device it is on now.
    const looksLikeCode = /^[A-Za-z0-9]{10}$/.test(from);
    const data = await adminCall('transfer_license', looksLikeCode
      ? { code: from, new_device_id: to }
      : { from_device_id: from, new_device_id: to });
    if (!data.success) return showMsg('moveMsg', data.message || 'Could not move it.', false);
    showMsg('moveMsg', `${data.message} Moved: ${(data.moved_codes || []).join(', ')}. Valid until ${data.valid_until ? utc(data.valid_until) : 'no end date'}.`, !data.expired);
  } catch (e) {
    showMsg('moveMsg', 'Could not reach the license server: ' + e, false);
  } finally {
    btn.disabled = false;
  }
}

async function loadPurchases() {
  const out = document.getElementById('purchasesResult');
  out.replaceChildren();
  document.getElementById('purchasesMsg').className = 'msg';
  const btn = document.getElementById('purchasesBtn');
  btn.disabled = true;
  try {
    const data = await adminCall('list_purchases');
    if (!data.success) return showMsg('purchasesMsg', data.message || 'Could not load purchases.', false);
    const shown = data.purchases;
    const waiting = data.purchases.filter((p) => p.status === 'paid').length;
    if (waiting) showMsg('purchasesMsg', `${waiting} payment${waiting === 1 ? ' is' : 's are'} paid but not collected yet - the customer's app has not asked for the license. Usually they reinstalled or closed the app: use Find a customer.`, false);
    const list = node('div', 'list');
    if (!shown.length) list.append(node('div', 'empty', 'Nothing bought yet.'));
    for (const p of shown) list.append(purchaseItem(p));
    out.append(list);
  } catch (e) {
    showMsg('purchasesMsg', 'Could not reach the license server: ' + e, false);
  } finally {
    btn.disabled = false;
  }
}

// ---- Plans & prices ----------------------------------------------------------
// One editable row per plan; the server checks every value again, this only saves
// a round trip for the obvious mistakes. Built with textContent/value, never innerHTML.
function field(labelText, control) {
  const wrap = node('div');
  const label = node('label', null, labelText);
  wrap.append(label, control);
  return wrap;
}
function numberInput(value, min, placeholder) {
  const input = document.createElement('input');
  input.type = 'number';
  input.min = String(min);
  input.value = value === undefined || value === null ? '' : String(value);
  if (placeholder) input.placeholder = placeholder;
  return input;
}
function textInput(value, placeholder, readOnly) {
  const input = document.createElement('input');
  input.value = value || '';
  if (placeholder) input.placeholder = placeholder;
  input.readOnly = !!readOnly;
  return input;
}
function checkbox(labelText, checked) {
  const box = document.createElement('input');
  box.type = 'checkbox';
  box.checked = !!checked;
  box.style.cssText = 'width:auto;margin:0 8px 0 0';
  const label = node('label', null, '');
  label.style.cssText = 'display:flex;align-items:center;margin:0 0 10px;font-weight:500;color:var(--text)';
  label.append(box, document.createTextNode(labelText));
  return { box, label };
}

// The controls of one plan, in [holder]. isNew: the code can be typed.
function planEditor(holder, plan, isNew) {
  const code = textInput(plan.id, 'e.g. m6 or lifetime', !isNew);
  const label = textInput(plan.label, 'e.g. 6 months');
  const months = numberInput(plan.months, 0, '0');
  const days = numberInput(plan.days, 0, '0');
  const price = numberInput(plan.amount_kes, 1, 'KSh');
  const order = numberInput(plan.sort_order, -1000, '100');
  const lifetime = checkbox('Lifetime (never expires)', plan.lifetime);
  const onSale = checkbox('On sale', plan.active !== false);
  const test = checkbox('Test plan', plan.test);
  const syncLifetime = () => { months.disabled = days.disabled = lifetime.box.checked; };
  lifetime.box.onchange = syncLifetime;
  syncLifetime();

  const grid = node('div', 'grid-2');
  grid.append(field('Name customers see', label), field('Code (fixed once created)', code));
  const grid2 = node('div', 'grid-2');
  grid2.append(field('Months', months), field('Extra days', days));
  const grid3 = node('div', 'grid-2');
  grid3.append(field('Price (KSh)', price), field('Order (lower shows first)', order));
  holder.append(grid, lifetime.label, grid2, grid3, onSale.label, test.label);

  const collect = () => ({
    id: code.value.trim(),
    label: label.value.trim(),
    months: lifetime.box.checked ? 0 : parseInt(months.value || '0', 10),
    days: lifetime.box.checked ? 0 : parseInt(days.value || '0', 10),
    lifetime: lifetime.box.checked,
    amount_kes: parseInt(price.value || '0', 10),
    sort_order: parseInt(order.value || '100', 10),
    active: onSale.box.checked,
    test: test.box.checked,
  });
  return { collect, code };
}

function renderPlans(plans) {
  const list = document.getElementById('plansList');
  list.replaceChildren();
  if (!plans.length) list.append(node('div', 'empty', 'No plans yet - add one below. Until there is one, the app says plans are not available.'));
  for (const plan of plans) {
    const item = node('div', 'item');
    const top = node('div', 'top');
    top.append(node('span', 'mono', plan.label), plan.active ? chip('ok', 'On sale') : chip('mute', 'Hidden'));
    item.append(top);
    item.append(node('div', 'dim', `KSh ${plan.amount_kes} - ${planLength(plan)}${plan.test ? ' - test plan' : ''}`));
    const details = document.createElement('details');
    details.style.marginTop = '8px';
    details.append(node('summary', null, 'Edit'));
    const body = node('div');
    body.style.marginTop = '10px';
    const editor = planEditor(body, plan, false);
    const save = node('button', 'small', 'Save changes');
    save.style.marginRight = '8px';
    save.onclick = () => savePlan(editor.collect(), save);
    const remove = node('button', 'small danger', 'Remove this plan');
    remove.onclick = () => removePlan(plan, remove);
    const buttons = node('div');
    buttons.style.cssText = 'display:flex;gap:8px;flex-wrap:wrap';
    buttons.append(save, remove);
    body.append(buttons);
    details.append(body);
    item.append(details);
    list.append(item);
  }
  // the add form
  const addRow = document.getElementById('planAddRow');
  addRow.replaceChildren();
  const editor = planEditor(addRow, { id: '', label: '', months: 6, days: 0, lifetime: false, amount_kes: '', sort_order: (plans.length + 1) * 10, active: true, test: false }, true);
  const add = node('button', 'small', 'Add plan');
  add.onclick = () => savePlan(editor.collect(), add);
  addRow.append(add);
  document.getElementById('planAdd').hidden = false;
}

async function loadPlans() {
  const btn = document.getElementById('plansBtn');
  document.getElementById('plansMsg').className = 'msg';
  btn.disabled = true;
  try {
    const data = await adminCall('list_plans');
    if (!data.success) return showMsg('plansMsg', data.message || 'Could not load the plans.', false);
    renderPlans(data.plans);
  } catch (e) {
    showMsg('plansMsg', 'Could not load plans from the license server: ' + e, false);
  } finally {
    btn.disabled = false;
  }
}

// The editor response shows what the admin API saved; verify separately what
// an activation screen can actually read before claiming customers see it.
async function verifyPublicPlans(adminPlans) {
  const url = new URL(serverUrl());
  url.searchParams.set('action', 'plans');
  url.searchParams.set('v', '2');
  url.searchParams.set('_', Date.now().toString());
  const response = await fetch(url, { cache: 'no-store' });
  const publicData = await response.json();
  if (!response.ok || !publicData.success || !Array.isArray(publicData.plans)) {
    throw new Error('Public plans endpoint did not confirm the change.');
  }
  const expected = adminPlans.filter(p => p.active && (!p.test || publicData.plans.some(q => q.id === p.id)));
  const fields = ['id', 'label', 'months', 'days', 'lifetime', 'amount_kes', 'test'];
  const matches = expected.length === publicData.plans.length && expected.every(p => {
    const visible = publicData.plans.find(q => q.id === p.id);
    return visible && fields.every(key => p[key] === visible[key]);
  });
  if (!matches) throw new Error('Saved, but the public plans still differ. Check the license server address above and refresh this page.');
}

async function savePlan(plan, button) {
  document.getElementById('plansMsg').className = 'msg';
  if (!plan.id || !plan.label) return showMsg('plansMsg', 'Give the plan a code and a name.', false);
  if (!plan.lifetime && !(plan.months > 0 || plan.days > 0)) return showMsg('plansMsg', 'Say how long it lasts, or tick Lifetime.', false);
  if (!(plan.amount_kes > 0)) return showMsg('plansMsg', 'Enter the price in shillings.', false);
  button.disabled = true;
  try {
    const data = await adminCall('save_plan', plan);
    if (!data.success) return showMsg('plansMsg', data.message || 'Could not save it.', false);
    renderPlans(data.plans);
    await verifyPublicPlans(data.plans);
    showMsg('plansMsg', `Saved "${plan.label}" and verified the public plans. Open activation screens refresh automatically.`, true);
  } catch (e) {
    showMsg('plansMsg', 'Plan save or public verification failed: ' + e, false);
  } finally {
    button.disabled = false;
  }
}

async function removePlan(plan, button) {
  if (!confirm(`Remove the plan "${plan.label}"?\n\nCustomers stop seeing it. Anyone already paying for it still gets what they chose.`)) return;
  button.disabled = true;
  try {
    const data = await adminCall('delete_plan', { id: plan.id });
    if (!data.success) return showMsg('plansMsg', data.message || 'Could not remove it.', false);
    renderPlans(data.plans);
    await verifyPublicPlans(data.plans);
    showMsg('plansMsg', `Removed "${plan.label}" and verified the public plans.`, true);
  } catch (e) {
    showMsg('plansMsg', 'Plan removal or public verification failed: ' + e, false);
  } finally {
    button.disabled = false;
  }
}

// HEAD-only, not the full GET sha256OfUrl does - this just needs to
// know the URL resolves to something before shipping it to every
// installed device, not verify its exact contents. Added after a real
// incident: the version field auto-advancing (loadSuggestedVersion)
// also re-guesses both URLs to match the new version number
// (setSuggestedDownloadUrls), and publishing straight from that guess
// without noticing the file was never actually built/uploaded at that
// exact URL put a 404 in front of every device's update check.
async function urlExists(url) {
  try {
    const res = await fetch(url, { method: 'HEAD', cache: 'no-store' });
    return res.ok;
  } catch (e) {
    return false;
  }
}

// ---------------------------------------------------------------- signed releases
// The public halves of the two keys that sign releases (release-tools/update-signing - the private
// keys never leave the vendor's PC). The same two are built into the app (2.1.8+), which refuses a
// Windows update whose details are not signed by one of them. Checked here too, only to catch a
// paste mistake before it reaches every till.
const RELEASE_SIGNING_KEYS = {
  MAIN: 'CJK7MoefCCPA/oi411rDrxbjjT9kZf0+FXsZfYXIaqQ=',
  BACKUP: 'kNGIFRoXL4GmMOPDd5ppdEQoHldZy7kIqY3XeM0YTjE=',
};

// The exact text that is signed: every detail that decides what a till downloads and runs, as the
// server will store and serve it (trimmed, hashes in lower case, a hash dropped when its URL is
// blank). Must match releaseSigningText() in the app's update_signature.dart and sign-release.html.
function releaseSigningText(f) {
  const s = (v) => String(v ?? '').trim();
  const sha = (url, value) => (s(url) ? s(value).toLowerCase() : '');
  return [
    'NexaPOS release v1',
    'version=' + s(f.version),
    'windows_installer_url=' + s(f.windowsInstallerUrl),
    'windows_installer_sha256=' + s(f.windowsInstallerSha256).toLowerCase(),
    'windows_legacy_installer_url=' + s(f.legacyUrl),
    'windows_legacy_installer_sha256=' + sha(f.legacyUrl, f.legacySha256),
    'android_url=' + s(f.androidUrl),
    'android_sha256=' + s(f.androidSha256).toLowerCase(),
    'patch_from_version=' + s(f.patchFromVersion),
    'android_patch_url=' + s(f.androidPatchUrl),
    'android_patch_sha256=' + sha(f.androidPatchUrl, f.androidPatchSha256),
    'windows_installer_patch_url=' + s(f.windowsInstallerPatchUrl),
    'windows_installer_patch_sha256=' + sha(f.windowsInstallerPatchUrl, f.windowsInstallerPatchSha256),
    'windows_legacy_installer_patch_url=' + s(f.windowsLegacyPatchUrl),
    'windows_legacy_installer_patch_sha256=' + sha(f.windowsLegacyPatchUrl, f.windowsLegacyPatchSha256),
    'patch_applier_url=' + s(f.patchApplierUrl),
    'patch_applier_sha256=' + sha(f.patchApplierUrl, f.patchApplierSha256),
  ].join('\n') + '\n';
}

/** 'MAIN' / 'BACKUP' when [signatureB64] signs [text] with that key, 'bad' when it does not, 'unsupported' when this browser cannot check. */
async function checkReleaseSignature(text, signatureB64) {
  let signature;
  try {
    signature = Uint8Array.from(atob(String(signatureB64).trim()), (c) => c.charCodeAt(0));
  } catch (_) {
    return 'bad';
  }
  if (signature.length !== 64) return 'bad';
  const data = new TextEncoder().encode(text);
  for (const [name, keyB64] of Object.entries(RELEASE_SIGNING_KEYS)) {
    let key;
    try {
      key = await crypto.subtle.importKey('raw', Uint8Array.from(atob(keyB64), (c) => c.charCodeAt(0)), { name: 'Ed25519' }, false, ['verify']);
    } catch (_) {
      return 'unsupported';
    }
    if (await crypto.subtle.verify({ name: 'Ed25519' }, key, signature, data)) return name;
  }
  return 'bad';
}

/** Everything the publish form says, exactly as publishVersion sends it. */
function currentReleaseFields() {
  return {
    version: document.getElementById('publishVersion').value.trim(),
    windowsInstallerUrl: document.getElementById('publishWindowsInstallerUrl').value.trim(),
    androidUrl: document.getElementById('publishAndroidUrl').value.trim(),
    windowsInstallerSha256: document.getElementById('publishWindowsInstallerSha256').value.trim(),
    androidSha256: document.getElementById('publishAndroidSha256').value.trim(),
    releaseNotes: document.getElementById('publishNotes').value.trim(),
    legacyUrl: includeLegacy() ? document.getElementById('publishWindowsLegacyUrl').value.trim() : '',
    legacySha256: includeLegacy() ? document.getElementById('publishWindowsLegacySha256').value.trim() : '',
    patchFromVersion: includePatches() ? document.getElementById('publishPatchFromVersion').value.trim() : '',
    androidPatchUrl: includePatches() ? document.getElementById('publishAndroidPatchUrl').value.trim() : '',
    androidPatchSha256: includePatches() ? document.getElementById('publishAndroidPatchSha256').value.trim() : '',
    windowsInstallerPatchUrl: includePatches() ? document.getElementById('publishWindowsInstallerPatchUrl').value.trim() : '',
    windowsInstallerPatchSha256: includePatches() ? document.getElementById('publishWindowsInstallerPatchSha256').value.trim() : '',
    windowsLegacyPatchUrl: includePatches() ? document.getElementById('publishWindowsLegacyPatchUrl').value.trim() : '',
    windowsLegacyPatchSha256: includePatches() ? document.getElementById('publishWindowsLegacyPatchSha256').value.trim() : '',
    patchApplierUrl: includePatches() ? document.getElementById('publishPatchApplierUrl').value.trim() : '',
    patchApplierSha256: includePatches() ? document.getElementById('publishPatchApplierSha256').value.trim() : '',
  };
}

async function copyReleaseText() {
  const text = releaseSigningText(currentReleaseFields());
  try {
    await navigator.clipboard.writeText(text);
    showMsg('signMsg', 'Release text copied. Paste it into sign-release.html on your PC, then paste the signature here.', true);
  } catch (_) {
    showMsg('signMsg', 'Could not copy automatically. Allow clipboard access for this page and try again.', false);
  }
}

async function showSignatureState() {
  const signature = document.getElementById('publishSignature').value.trim();
  if (!signature) { document.getElementById('signMsg').className = 'msg'; return; }
  const state = await checkReleaseSignature(releaseSigningText(currentReleaseFields()), signature);
  if (state === 'MAIN' || state === 'BACKUP') showMsg('signMsg', `Signature checks out (${state === 'MAIN' ? 'main' : 'backup'} key).`, true);
  else if (state === 'unsupported') showMsg('signMsg', 'This browser cannot check signatures - update Chrome or Edge. The tills will still check it.', false);
  else showMsg('signMsg', 'This signature does not match the details above. Copy the release text and sign again.', false);
}

async function publishVersion() {
  const releaseFields = currentReleaseFields();
  const version = document.getElementById('publishVersion').value.trim();
  const windowsInstallerUrl = document.getElementById('publishWindowsInstallerUrl').value.trim();
  const androidUrl = document.getElementById('publishAndroidUrl').value.trim();
  const windowsInstallerSha256 = document.getElementById('publishWindowsInstallerSha256').value.trim();
  const androidSha256 = document.getElementById('publishAndroidSha256').value.trim();
  const releaseNotes = document.getElementById('publishNotes').value.trim();
  const legacyUrl = includeLegacy() ? document.getElementById('publishWindowsLegacyUrl').value.trim() : '';
  const legacySha256 = includeLegacy() ? document.getElementById('publishWindowsLegacySha256').value.trim() : '';
  const patchFromVersion = includePatches() ? document.getElementById('publishPatchFromVersion').value.trim() : '';
  const androidPatchUrl = includePatches() ? document.getElementById('publishAndroidPatchUrl').value.trim() : '';
  const androidPatchSha256 = includePatches() ? document.getElementById('publishAndroidPatchSha256').value.trim() : '';
  const windowsInstallerPatchUrl = includePatches() ? document.getElementById('publishWindowsInstallerPatchUrl').value.trim() : '';
  const windowsInstallerPatchSha256 = includePatches() ? document.getElementById('publishWindowsInstallerPatchSha256').value.trim() : '';
  const windowsLegacyPatchUrl = includePatches() ? document.getElementById('publishWindowsLegacyPatchUrl').value.trim() : '';
  const windowsLegacyPatchSha256 = includePatches() ? document.getElementById('publishWindowsLegacyPatchSha256').value.trim() : '';
  const patchApplierUrl = includePatches() ? document.getElementById('publishPatchApplierUrl').value.trim() : '';
  const patchApplierSha256 = includePatches() ? document.getElementById('publishPatchApplierSha256').value.trim() : '';
  document.getElementById('publishMsg').className = 'msg';
  if (includeLegacy() && (!legacyUrl || !isValidSha256(legacySha256))) {
    showMsg('publishMsg', 'The Windows 7/8 edition is ticked, so it needs both its URL and a valid 64-character SHA-256 (or untick it).', false);
    return;
  }
  if (!version || !windowsInstallerUrl || !androidUrl) {
    showMsg('publishMsg', 'Version, Windows setup EXE URL, and Android URL are all required.', false);
    return;
  }
  if (!isValidSha256(windowsInstallerSha256) || !isValidSha256(androidSha256)) {
    // Shouldn't be reachable - updatePublishButtonState() disables the
    // button until both SHA-256 fields look valid, whether pasted in
    // manually or filled by "Fetch & verify files" - but this is the
    // one action in the whole page that actually ships an update to
    // every installed device, so it gets its own belt-and-suspenders
    // check rather than trusting button-disabled state alone.
    showMsg('publishMsg', 'Both SHA-256 fields need a valid 64-character hash - paste one in, or click "Fetch & verify files".', false);
    return;
  }
  const anyPatchTarget = androidPatchUrl || windowsInstallerPatchUrl || windowsLegacyPatchUrl;
  if (anyPatchTarget && !patchFromVersion) {
    showMsg('publishMsg', 'A patch URL is filled in but "Patch built FROM version" is blank - devices would never be able to use it. Fill it in, or clear the patch URL(s).', false);
    return;
  }
  if (patchFromVersion && patchFromVersion === version) {
    showMsg('publishMsg', '"Patch built FROM version" cannot be the same as the version being published.', false);
    return;
  }
  if ((windowsInstallerPatchUrl || windowsLegacyPatchUrl) && (!patchApplierUrl || !isValidSha256(patchApplierSha256))) {
    showMsg('publishMsg', 'A Windows patch bundle is filled in, so the patch applier needs both its URL and a valid 64-character SHA-256 too.', false);
    return;
  }
  for (const [label, url, sha256] of [
    ['Android patch', androidPatchUrl, androidPatchSha256],
    ['Windows 10/11 patch bundle', windowsInstallerPatchUrl, windowsInstallerPatchSha256],
    ['Windows 7/8 patch bundle', windowsLegacyPatchUrl, windowsLegacyPatchSha256],
    ['patch applier', patchApplierUrl, patchApplierSha256],
  ]) {
    if (url && !isValidSha256(sha256)) {
      showMsg('publishMsg', `${label} has a URL but no valid 64-character SHA-256 - paste one in, or click "Fetch & verify files".`, false);
      return;
    }
  }
  // Every Windows till on 2.1.8 or later refuses an update whose details are not signed with one
  // of RELEASE_SIGNING_KEYS - an unsigned or wrongly signed publish would strand them.
  const releaseSignature = document.getElementById('publishSignature').value.trim();
  if (!releaseSignature) {
    showMsg('publishMsg', 'Sign this release first (see "Sign this release" above) - Windows NexaPOS 2.1.8 and later will not install an unsigned update.', false);
    return;
  }
  const signatureState = await checkReleaseSignature(releaseSigningText(releaseFields), releaseSignature);
  if (signatureState === 'bad') {
    showMsg('publishMsg', 'The signature does not match these details. After any change, copy the release text and sign again.', false);
    return;
  }
  if (signatureState === 'unsupported' && !confirm('This browser cannot check the signature (update Chrome or Edge). Publish anyway? If the signature is wrong, Windows tills will refuse this update.')) {
    return;
  }
  const publishBtn = document.getElementById('publishBtn');
  publishBtn.disabled = true;
  showMsg('publishMsg', 'Checking that every URL actually exists before publishing…', true);
  const urlChecks = [
    ['Windows setup EXE', windowsInstallerUrl],
    ['Android', androidUrl],
    ['Windows 7/8 setup EXE', legacyUrl],
    ['Android patch', androidPatchUrl],
    ['Windows 10/11 patch bundle', windowsInstallerPatchUrl],
    ['Windows 7/8 patch bundle', windowsLegacyPatchUrl],
    ['patch applier', patchApplierUrl],
  ].filter(([, url]) => url);
  const results = await Promise.all(urlChecks.map(([, url]) => urlExists(url)));
  const failed = urlChecks.filter((_, i) => !results[i]).map(([label]) => label);
  if (failed.length) {
    showMsg(
      'publishMsg',
      `${failed.join(', ')} URL doesn't actually resolve (404 or unreachable) - this is exactly what put a broken update in front of every device last time. Fix the URL before publishing.`,
      false,
    );
    updatePublishButtonState();
    return;
  }
  try {
    const res = await NexaAdmin.fetch(serverUrl() + '?action=set_latest_version', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        version,
        windows_installer_url: windowsInstallerUrl,
        android_url: androidUrl,
        windows_installer_sha256: windowsInstallerSha256,
        android_sha256: androidSha256,
        // Blank when unticked: the server then CLEARS any earlier legacy
        // installer so a Windows 7/8 PC is never pointed at an older one.
        windows_legacy_installer_url: legacyUrl,
        windows_legacy_installer_sha256: legacySha256,
        // Likewise blank when the patches box is unticked - the server
        // clears all of these too, so a patch built for an earlier
        // release can never survive into one it wasn't actually built for.
        patch_from_version: patchFromVersion,
        android_patch_url: androidPatchUrl,
        android_patch_sha256: androidPatchSha256,
        windows_installer_patch_url: windowsInstallerPatchUrl,
        windows_installer_patch_sha256: windowsInstallerPatchSha256,
        windows_legacy_installer_patch_url: windowsLegacyPatchUrl,
        windows_legacy_installer_patch_sha256: windowsLegacyPatchSha256,
        patch_applier_url: patchApplierUrl,
        patch_applier_sha256: patchApplierSha256,
        release_signature: releaseSignature,
        release_notes: releaseNotes,
      }),
    });
    const data = await res.json();
    if (data.success) {
      showMsg('publishMsg', `Published version ${version} - installed apps will see it on their next update check.`, true);
      // Re-arm: publishedShas now reflects what was just published, and
      // the button goes back to disabled until the next real release is
      // verified fresh - prevents an accidental double-click (or a
      // second "publish" for a version that hasn't actually changed
      // again) from sailing through on stale button-enabled state.
      publishedShas = {
        windowsInstaller: windowsInstallerSha256,
        android: androidSha256,
        windowsLegacy: legacySha256 || null,
        currentVersion: version,
        patchApplierUrl: patchApplierUrl || null,
        patchApplierSha256: patchApplierSha256 || null,
      };
      document.getElementById('publishBtn').disabled = true;
    } else {
      showMsg('publishMsg', data.message || 'Could not publish the update.', false);
      updatePublishButtonState();
    }
  } catch (e) {
    showMsg('publishMsg', 'Could not reach the license server: ' + e, false);
    updatePublishButtonState();
  }
}

// Buttons and fields are wired here, not with onclick="..." in the page, so the page can run under a
// Content-Security-Policy that refuses inline script (see public/.htaccess).
(function wireControls() {
  function on(id, type, handler) { document.getElementById(id).addEventListener(type, handler); }
  on('expiryPreset', 'change', function (event) { onExpiryPresetChange(); });
  on('durationPreset', 'change', function (event) { onDurationPresetChange(); });
  on('generateBtn', 'click', function (event) { generateKey(); });
  on('revokeBtn', 'click', function (event) { revokeKey(); });
  on('unrevokeBtn', 'click', function (event) { unrevokeLicense(); });
  on('extendBtn', 'click', function (event) { extendLicense(); });
  on('setExpiryBtn', 'click', function (event) { setLicenseExpiry(); });
  on('setNeverExpiresBtn', 'click', function (event) { setLicenseNeverExpires(); });
  on('findQuery', 'keydown', function (event) { if (event.key === 'Enter') findCustomer(); });
  on('findBtn', 'click', function (event) { findCustomer(); });
  on('moveBtn', 'click', function (event) { moveLicense(); });
  on('purchasesBtn', 'click', function (event) { loadPurchases(); });
  on('plansBtn', 'click', function (event) { loadPlans(); });
  on('publishWindowsInstallerUrl', 'change', function (event) { hashPublishFile('windowsInstaller'); });
  on('publishWindowsInstallerUrl', 'input', function (event) { updatePublishButtonState(); });
  on('publishWindowsInstallerSha256', 'input', function (event) { updatePublishButtonState(); });
  on('publishAndroidUrl', 'change', function (event) { hashPublishFile('android'); });
  on('publishAndroidUrl', 'input', function (event) { updatePublishButtonState(); });
  on('publishAndroidSha256', 'input', function (event) { updatePublishButtonState(); });
  on('publishIncludeLegacy', 'change', function (event) { toggleLegacyPublish(); });
  on('publishWindowsLegacyUrl', 'change', function (event) { hashPublishFile('windowsLegacy'); });
  on('publishWindowsLegacyUrl', 'input', function (event) { updatePublishButtonState(); });
  on('publishWindowsLegacySha256', 'input', function (event) { updatePublishButtonState(); });
  on('publishIncludePatches', 'change', function (event) { togglePatchPublish(); });
  on('publishPatchFromVersion', 'input', function (event) { updatePublishButtonState(); });
  on('publishAndroidPatchUrl', 'change', function (event) { hashPublishFile('androidPatch'); });
  on('publishAndroidPatchUrl', 'input', function (event) { updatePublishButtonState(); });
  on('publishAndroidPatchSha256', 'input', function (event) { updatePublishButtonState(); });
  on('publishWindowsInstallerPatchUrl', 'change', function (event) { hashPublishFile('windowsInstallerPatch'); });
  on('publishWindowsInstallerPatchUrl', 'input', function (event) { updatePublishButtonState(); });
  on('publishWindowsInstallerPatchSha256', 'input', function (event) { updatePublishButtonState(); });
  on('publishWindowsLegacyPatchUrl', 'change', function (event) { hashPublishFile('windowsLegacyPatch'); });
  on('publishWindowsLegacyPatchUrl', 'input', function (event) { updatePublishButtonState(); });
  on('publishWindowsLegacyPatchSha256', 'input', function (event) { updatePublishButtonState(); });
  on('publishPatchApplierUrl', 'change', function (event) { hashPublishFile('patchApplier'); });
  on('publishPatchApplierUrl', 'input', function (event) { updatePublishButtonState(); });
  on('publishPatchApplierSha256', 'input', function (event) { updatePublishButtonState(); });
  on('hashFilesBtn', 'click', function (event) { hashBothPublishFiles(); });
  on('publishBtn', 'click', function (event) { publishVersion(); });
  on('copyReleaseTextBtn', 'click', function (event) { copyReleaseText(); });
  on('publishSignature', 'input', function (event) { showSignatureState(); });
  on('resetAuthenticatorBtn', 'click', function (event) { supportRecovery('reset_authenticator'); });
  on('supportAccessBtn', 'click', function (event) { supportRecovery('issue_support_access'); });
})();
