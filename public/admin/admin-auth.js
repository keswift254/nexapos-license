// Signing in to the admin pages (2026-12-20): email + password + the code from an authenticator app (or a backup code).
// The session is an HttpOnly cookie this script cannot read; every request also sends X-NexaPOS-Admin: 1, which only
// these pages can (the server's CORS answer does not allow it from other sites). The admin secret is typed only once,
// to set the sign-in up; it is never kept in the browser. The sync server is reached through the licence server
// (action admin_platform), so the secret stays on the servers.
//
// A page calls NexaAdmin.start({ mount, onSignedIn }) and uses NexaAdmin.fetch(url, init) where it used to call
// fetch(url) with the admin secret in a header: the address is turned into this server's own, any secret header
// dropped and the session added.
(function () {
  'use strict';

  const API = new URL('../index.php', location.href).href;
  const OLD_SECRET_KEY = 'nexapos.dashboard.adminSecret';
  // the sync server's admin actions, reached through admin_platform (the same list the server allows)
  const PLATFORM_ACTIONS = new Set(['list_all_devices', 'admin_list_support_tickets', 'admin_support_thread', 'admin_support_attachment',
    'admin_support_react', 'admin_support_reply', 'admin_close_support_ticket', 'admin_revoke_device', 'admin_revoke_shop',
    'admin_license_report', 'admin_license_check', 'admin_license_settings']);

  let signedIn = false;
  let email = '';
  let options = { mount: null, onSignedIn: null };

  // A secret saved by the old pages stays in this browser no more.
  try { localStorage.removeItem(OLD_SECRET_KEY); } catch (e) { /* nothing saved */ }

  // ---- talking to the server ---------------------------------------------------------------------------------------------
  function adminFetch(url, init) {
    init = init || {};
    const given = new URL(String(url), location.href);
    const action = given.searchParams.get('action') || '';
    const target = new URL(API);
    if (PLATFORM_ACTIONS.has(action)) {
      target.searchParams.set('action', 'admin_platform');
      target.searchParams.set('do', action);
    } else {
      target.searchParams.set('action', action);
    }
    given.searchParams.forEach(function (value, key) { if (key !== 'action') target.searchParams.set(key, value); });
    const headers = new Headers(init.headers || {});
    headers.delete('X-Admin-Secret');
    headers.set('X-NexaPOS-Admin', '1');
    return fetch(target.href, Object.assign({}, init, { headers: headers, credentials: 'same-origin', cache: 'no-store' })).then(function (res) {
      if (res.status === 401 && signedIn) expired();
      return res;
    });
  }

  function call(action, body) {
    const init = { method: body === undefined ? 'GET' : 'POST', headers: { 'X-NexaPOS-Admin': '1' }, credentials: 'same-origin', cache: 'no-store' };
    if (body !== undefined) { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(body); }
    return fetch(API + '?action=' + action, init).then(function (res) {
      return res.json().catch(function () { return { success: false, message: 'The server gave an unexpected answer.' }; });
    }).catch(function () { return { success: false, message: 'Could not reach the server. Check the connection and try again.' }; });
  }

  // The session ended (idle 2 hours, 12 hours old, or signed out elsewhere): back to the sign-in box.
  let expiredOnce = false;
  function expired() {
    if (expiredOnce) return;
    expiredOnce = true;
    signedIn = false;
    alert('You were signed out (or the session ended). Sign in again.');
    location.reload();
  }

  // ---- small DOM helpers (textContent only: nothing is read as HTML) -----------------------------------------------------
  function el(tag, attrs, children) {
    const node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (key) {
      const value = attrs[key];
      if (value === null || value === undefined || value === false) return;
      if (key === 'text') node.textContent = value;
      else if (key === 'onclick') node.addEventListener('click', value);
      else if (key === 'class') node.className = value;
      else node.setAttribute(key, value === true ? '' : value);
    });
    (children || []).forEach(function (child) { if (child) node.appendChild(typeof child === 'string' ? document.createTextNode(child) : child); });
    return node;
  }
  function field(id, label, type, extra) {
    return [el('label', { for: id, text: label }), el('input', Object.assign({ id: id, type: type || 'text', autocomplete: 'off' }, extra || {}))];
  }
  function value(id) { const node = document.getElementById(id); return node ? node.value : ''; }
  function say(node, kind, text) { node.className = 'msg nx-msg ' + (kind || '') + (text ? ' show' : ''); node.textContent = text || ''; }
  function onEnter(ids, button) {
    ids.forEach(function (id) {
      const node = document.getElementById(id);
      if (node) node.addEventListener('keydown', function (event) { if (event.key === 'Enter') { event.preventDefault(); button.click(); } });
    });
  }
  function clear(node) { while (node.firstChild) node.removeChild(node.firstChild); return node; }

  function codeList(codes) {
    const list = el('div', { class: 'nx-codes' }, codes.map(function (c) { return el('span', { text: c }); }));
    const copy = el('button', { type: 'button', class: 'secondary-btn ghost', text: 'Copy the codes', onclick: function () {
      navigator.clipboard.writeText(codes.join('\n')).then(function () { copy.textContent = 'Copied'; }, function () { copy.textContent = 'Copy failed - write them down'; });
    } });
    return [el('p', { class: 'nx-note', text: 'Your backup codes. Each signs in once instead of the app code - for when your phone is lost. Keep them somewhere safe, NOT on the phone. They are shown only now.' }), list, copy];
  }

  // (owner 2026-12-28) the key without spaces, a Copy button, and a QR code to scan (drawn here by qrcode.js: nothing is sent anywhere)
  function keyQr(uri) {
    if (typeof window.qrcode !== 'function') return null;
    try {
      const q = window.qrcode(0, 'M');
      q.addData(uri);
      q.make();
      return el('img', { class: 'nx-qr', src: q.createDataURL(5, 4), alt: 'QR code to scan with your authenticator app',
        style: 'display:block;width:200px;height:200px;image-rendering:pixelated;background:#fff;border-radius:12px;margin:6px 0 10px' });
    } catch (e) { return null; }
  }
  function keyBox(data) {
    const key = String(data.key || data.key_words || '').replace(/\s+/g, '');
    const qr = keyQr(data.uri);
    const keyNode = el('div', { class: 'nx-key', text: key });
    const copy = el('button', { type: 'button', class: 'secondary-btn ghost', text: 'Copy the key', style: 'margin-top:6px', onclick: function () {
      function done() { copy.textContent = 'Copied'; setTimeout(function () { copy.textContent = 'Copy the key'; }, 2000); }
      function fallback() {   // older or locked-down browsers: select the key and copy the selection
        const range = document.createRange();
        range.selectNodeContents(keyNode);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        if (ok) done(); else copy.textContent = 'The key is selected: press Ctrl+C';
      }
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(key).then(done, fallback);
      else fallback();
    } });
    return [
      el('p', { class: 'nx-note', text: qr ? 'Scan this QR code with the authenticator app on your phone (Google Authenticator, Microsoft Authenticator...):' : 'Add this key to your authenticator app:' }),
      qr,
      el('p', { class: 'nx-note', text: 'Or paste this key (time based) - in the phone app choose "Enter a setup key"; on your PC, "Add a key" in NexaPOS Authenticator:' }),
      keyNode,
      copy,
      el('p', { class: 'nx-note' }, ['On the phone itself you can also ', el('a', { href: data.uri, text: 'open the app with this link' }), '.']),
    ].filter(Boolean);
  }

  // ---- the sign-in box ------------------------------------------------------------------------------------------------
  function render(status) {
    const box = clear(options.mount);
    box.classList.add('nx-auth');
    if (status.setup_needed) return renderSetup(box, status);
    renderSignIn(box);
  }

  function renderSignIn(box) {
    const msg = el('div', { class: 'msg nx-msg', role: 'status' });
    const button = el('button', { type: 'button', id: 'nxSignInBtn', text: 'Sign in' });
    box.appendChild(el('h2', { class: 'nx-title', text: 'Sign in' }));
    field('nxEmail', 'Email', 'email', { autocomplete: 'username', maxlength: '190' }).forEach(function (n) { box.appendChild(n); });
    field('nxPassword', 'Password', 'password', { autocomplete: 'current-password', maxlength: '200' }).forEach(function (n) { box.appendChild(n); });
    field('nxCode', 'Code from your authenticator app (or a backup code)', 'text', { autocomplete: 'one-time-code', inputmode: 'text', maxlength: '20', placeholder: '123456' }).forEach(function (n) { box.appendChild(n); });
    box.appendChild(el('label', { class: 'check' }, [el('input', { type: 'checkbox', id: 'nxKeep' }), ' Keep me signed in for 12 hours (only on your own computer)']));
    box.appendChild(button);
    box.appendChild(msg);
    button.addEventListener('click', function () {
      button.disabled = true;
      say(msg, '', 'Signing in...');
      call('admin_auth_sign_in', { email: value('nxEmail'), password: value('nxPassword'), code: value('nxCode'), keep: document.getElementById('nxKeep').checked }).then(function (r) {
        button.disabled = false;
        if (!r.success) { say(msg, 'err', r.message || 'It did not work.'); document.getElementById('nxCode').value = ''; return; }
        if (r.backup_codes_left !== undefined && r.backup_codes_left <= 3) alert('You have ' + r.backup_codes_left + ' backup codes left. Make new ones under Security.');
        done(r.email);
      });
    });
    onEnter(['nxEmail', 'nxPassword', 'nxCode'], button);
    setTimeout(function () { const first = document.getElementById('nxEmail'); if (first) first.focus(); }, 0);
  }

  function renderSetup(box, status) {
    const msg = el('div', { class: 'msg nx-msg', role: 'status' });
    const button = el('button', { type: 'button', id: 'nxSetupBtn', text: 'Next' });
    box.appendChild(el('h2', { class: 'nx-title', text: status.reset ? 'Set up the admin sign-in again' : 'Set up the admin sign-in' }));
    box.appendChild(el('p', { class: 'nx-note', text: (status.reset ? 'The sign-in was reset on the server. ' : '')
      + 'From now on these pages need your email, a password and a code from an authenticator app on your phone. Type the admin secret one last time to prove it is you; after this it no longer works in a browser.' }));
    field('nxSecret', 'Admin secret (one last time)', 'password', { autocomplete: 'off' }).forEach(function (n) { box.appendChild(n); });
    field('nxEmail', 'Your email (sign-in alerts are sent here)', 'email', { autocomplete: 'username', maxlength: '190' }).forEach(function (n) { box.appendChild(n); });
    field('nxPassword', 'A new password (at least 10 characters)', 'password', { autocomplete: 'new-password', maxlength: '200' }).forEach(function (n) { box.appendChild(n); });
    field('nxPassword2', 'The password again', 'password', { autocomplete: 'new-password', maxlength: '200' }).forEach(function (n) { box.appendChild(n); });
    box.appendChild(button);
    box.appendChild(msg);
    button.addEventListener('click', function () {
      if (value('nxPassword') !== value('nxPassword2')) { say(msg, 'err', 'The two passwords are not the same.'); return; }
      button.disabled = true;
      say(msg, '', 'Checking...');
      const secret = value('nxSecret');
      call('admin_auth_setup_begin', { admin_secret: secret, email: value('nxEmail'), password: value('nxPassword') }).then(function (r) {
        button.disabled = false;
        if (!r.success) { say(msg, 'err', r.message || 'It did not work.'); return; }
        renderSetupCode(box, secret, r);
      });
    });
    onEnter(['nxSecret', 'nxEmail', 'nxPassword', 'nxPassword2'], button);
  }

  function renderSetupCode(box, secret, data) {
    clear(box);
    const msg = el('div', { class: 'msg nx-msg', role: 'status' });
    const button = el('button', { type: 'button', id: 'nxSetupConfirmBtn', text: 'Finish' });
    box.appendChild(el('h2', { class: 'nx-title', text: 'Add it to your authenticator app' }));
    keyBox(data).forEach(function (n) { box.appendChild(n); });
    field('nxCode', 'The 6-digit code the app shows now', 'text', { autocomplete: 'one-time-code', inputmode: 'numeric', maxlength: '6', placeholder: '123456' }).forEach(function (n) { box.appendChild(n); });
    box.appendChild(button);
    box.appendChild(msg);
    button.addEventListener('click', function () {
      button.disabled = true;
      say(msg, '', 'Checking...');
      call('admin_auth_setup_confirm', { admin_secret: secret, code: value('nxCode') }).then(function (r) {
        button.disabled = false;
        if (!r.success) { say(msg, 'err', r.message || 'It did not work.'); return; }
        secret = '';
        clear(box);
        box.appendChild(el('h2', { class: 'nx-title', text: 'Done: the admin sign-in is set up' }));
        if (r.reset_flag_left) box.appendChild(el('p', { class: 'msg err show', text: 'Delete the file config/admin-reset.flag on the server now (it could not be removed by itself).' }));
        codeList(r.backup_codes).forEach(function (n) { box.appendChild(n); });
        box.appendChild(el('button', { type: 'button', id: 'nxCodesSavedBtn', text: 'I saved them - continue', onclick: function () { done(r.email); } }));
      });
    });
    onEnter(['nxCode'], button);
  }

  // ---- signed in: the account bar and the Security dialog -------------------------------------------------------------
  function done(who) {
    signedIn = true;
    email = who || '';
    clear(options.mount);
    document.body.classList.add('nx-signed-in');
    document.body.classList.remove('nx-signed-out');
    drawBar();
    if (typeof options.onSignedIn === 'function') options.onSignedIn();
  }

  function drawBar() {
    let bar = document.getElementById('nxAccountBar');
    if (bar) bar.remove();
    bar = el('div', { id: 'nxAccountBar', class: 'nx-bar' }, [
      el('span', { class: 'nx-who', text: 'Signed in as ' + email }),
      el('button', { type: 'button', class: 'secondary-btn ghost', id: 'nxSecurityBtn', text: 'Security', onclick: openSecurity }),
      el('button', { type: 'button', class: 'secondary-btn ghost', id: 'nxSignOutBtn', text: 'Sign out', onclick: function () { signOut(); } }),
    ]);
    document.body.insertBefore(bar, document.body.firstChild);
  }

  function signOut() {
    return call('admin_auth_sign_out', {}).then(function () { signedIn = false; location.reload(); });
  }

  function openSecurity() {
    let dialog = document.getElementById('nxSecurity');
    if (dialog) dialog.remove();
    dialog = el('dialog', { id: 'nxSecurity', class: 'nx-dialog', 'aria-labelledby': 'nxSecurityTitle' });
    const body = el('div', { class: 'nx-dialog-body' });
    dialog.appendChild(el('div', { class: 'nx-dialog-head' }, [el('h2', { id: 'nxSecurityTitle', text: 'Security' }),
      el('button', { type: 'button', class: 'secondary-btn ghost', text: 'Close', onclick: function () { dialog.close(); dialog.remove(); } })]));
    dialog.appendChild(body);
    document.body.appendChild(dialog);
    drawSecurity(body);
    dialog.showModal();
  }

  function section(body, title, note) {
    const part = el('div', { class: 'nx-section' }, [el('h3', { text: title }), note ? el('p', { class: 'nx-note', text: note }) : null]);
    body.appendChild(part);
    return part;
  }

  function drawSecurity(body) {
    // change the password
    let part = section(body, 'Change password', 'Other browsers are signed out.');
    field('nxCurrent', 'Current password', 'password', { autocomplete: 'current-password' }).forEach(function (n) { part.appendChild(n); });
    field('nxNew', 'New password (at least 10 characters)', 'password', { autocomplete: 'new-password' }).forEach(function (n) { part.appendChild(n); });
    field('nxNew2', 'New password again', 'password', { autocomplete: 'new-password' }).forEach(function (n) { part.appendChild(n); });
    field('nxPwCode', 'Code from your authenticator app', 'text', { inputmode: 'numeric', maxlength: '6' }).forEach(function (n) { part.appendChild(n); });
    let msg = el('div', { class: 'msg nx-msg' });
    part.appendChild(el('button', { type: 'button', id: 'nxPasswordBtn', text: 'Change password', onclick: function () {
      if (value('nxNew') !== value('nxNew2')) { say(this.nextSibling, 'err', 'The two new passwords are not the same.'); return; }
      const m = this.nextSibling;
      call('admin_auth_password', { current: value('nxCurrent'), password: value('nxNew'), code: value('nxPwCode') }).then(function (r) {
        say(m, r.success ? 'ok' : 'err', r.success ? 'Password changed. Other browsers were signed out.' : r.message);
      });
    } }));
    part.appendChild(msg);

    // new backup codes
    part = section(body, 'Backup codes', 'Make 10 new ones (the old ones stop working).');
    field('nxCodesCode', 'Code from your authenticator app', 'text', { inputmode: 'numeric', maxlength: '6' }).forEach(function (n) { part.appendChild(n); });
    const codesOut = el('div');
    msg = el('div', { class: 'msg nx-msg' });
    part.appendChild(el('button', { type: 'button', id: 'nxCodesBtn', text: 'Make new backup codes', onclick: function () {
      const m = msg;
      call('admin_auth_backup_codes', { code: value('nxCodesCode') }).then(function (r) {
        if (!r.success) { say(m, 'err', r.message); return; }
        say(m, 'ok', 'New backup codes made.');
        clear(codesOut);
        codeList(r.backup_codes).forEach(function (n) { codesOut.appendChild(n); });
      });
    } }));
    part.appendChild(msg);
    part.appendChild(codesOut);

    // move to a new phone
    part = section(body, 'Move to a new phone', 'Lost or changed your phone? (Sign in with a backup code first.) Your password, then add the new key on the new phone.');
    field('nxPhonePassword', 'Your password', 'password', { autocomplete: 'current-password' }).forEach(function (n) { part.appendChild(n); });
    const phoneOut = el('div');
    const phoneMsg = el('div', { class: 'msg nx-msg' });
    part.appendChild(el('button', { type: 'button', id: 'nxPhoneBtn', text: 'Show the new key', onclick: function () {
      call('admin_auth_phone_begin', { password: value('nxPhonePassword') }).then(function (r) {
        if (!r.success) { say(phoneMsg, 'err', r.message); return; }
        say(phoneMsg, '', '');
        clear(phoneOut);
        keyBox(r).forEach(function (n) { phoneOut.appendChild(n); });
        field('nxPhoneCode', 'The code the NEW phone shows now', 'text', { inputmode: 'numeric', maxlength: '6' }).forEach(function (n) { phoneOut.appendChild(n); });
        phoneOut.appendChild(el('button', { type: 'button', id: 'nxPhoneConfirmBtn', text: 'Use the new phone', onclick: function () {
          call('admin_auth_phone_confirm', { code: value('nxPhoneCode') }).then(function (r2) {
            say(phoneMsg, r2.success ? 'ok' : 'err', r2.success ? 'Done: only the new phone\'s codes work now.' : r2.message);
            if (r2.success) clear(phoneOut);
          });
        } }));
      });
    } }));
    part.appendChild(phoneOut);
    part.appendChild(phoneMsg);

    // sign out everywhere
    part = section(body, 'Sign out everywhere', 'Every browser signed in to the admin pages, this one too.');
    part.appendChild(el('button', { type: 'button', id: 'nxEverywhereBtn', class: 'danger', text: 'Sign out everywhere', onclick: function () {
      if (!confirm('Sign out of the admin pages on every browser?')) return;
      call('admin_auth_sign_out_everywhere', {}).then(function () { signedIn = false; location.reload(); });
    } }));
  }

  // ---- start ----------------------------------------------------------------------------------------------------------
  function start(given) {
    options = Object.assign({ mount: null, onSignedIn: null }, given || {});
    document.body.classList.add('nx-signed-out');
    say(options.mount.appendChild(el('div', { class: 'msg nx-msg' })), '', 'Checking the sign-in...');
    call('admin_auth_status').then(function (status) {
      if (!status.success) { clear(options.mount).appendChild(el('div', { class: 'msg err show', text: status.message || 'The sign-in could not be checked. Reload the page.' })); return; }
      if (status.signed_in) { done(status.email); return; }
      render(status);
    });
  }

  window.NexaAdmin = {
    start: start,
    fetch: adminFetch,
    signOut: signOut,
    signedIn: function () { return signedIn; },
    api: API,
  };
})();
