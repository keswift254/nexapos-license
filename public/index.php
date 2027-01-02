<?php

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    $prefix = 'License\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = __DIR__ . '/../app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (file_exists($path)) {
        require $path;
    }
});

use License\Core\Database;
use License\Core\LicenseCode;
use License\Core\SupportRecovery;
use License\Services\EmailCheck;
use License\Services\Mailer;
use License\Services\Paystack;
use License\Services\Plans;
use License\Services\Purchases;
use License\Services\Recovery;
use License\Services\AdminAuth;
use License\Services\Daraja;
use License\Services\Store;
use License\Services\TrialRefused;
use License\Services\Trials;

function jsonResponse(array $payload, int $status = 200, int $publicSeconds = 0): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json');
    if ($publicSeconds > 0 && $status === 200) {
        // (2026-12-19) the same answer for every visitor (the shop's items): browsers and the LiteSpeed server may keep it
        // for a few seconds, so many visitors at once do not each ask the database. Never used for anything personal.
        header('Cache-Control: public, max-age=' . $publicSeconds);
        header('X-LiteSpeed-Cache-Control: public,max-age=' . $publicSeconds);
    } else {
        header('Cache-Control: no-store, max-age=0');
        header('X-LiteSpeed-Cache-Control: no-cache');
    }
    echo json_encode($payload);
    exit;
}

function requestBody(): array
{
    $data = json_decode((string) file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

/**
 * Inline-styled on purpose - email clients (Outlook desktop especially)
 * ignore <style> blocks and external stylesheets, so anything not
 * inlined simply won't render. Numbered steps use a <table> rather than
 * flexbox/grid, which old Outlook's Word rendering engine doesn't
 * support - tables are the one layout primitive every email client
 * still renders correctly. Palette matches nexapos-site/index.html's
 * CSS variables exactly (--accent #4f46e5, --accent-dark #3730a3,
 * --accent-soft #eef2ff, --bg #f7f7fb, --ink #14141f, --ink-soft
 * #55556b) so the email reads as the same product as the site, not a
 * different one - user asked for this explicitly after the first
 * version leaned mostly gray/white with just one blue button.
 * htmlspecialchars on $name since it's user-submitted and this renders
 * as real HTML, unlike the plain-text fallback right next to every
 * call site.
 */
function welcomeEmailHtml(string $name): string
{
    $safeName = htmlspecialchars($name, ENT_QUOTES);
    $steps = [
        'Download the app for your device',
        "Install it and open it - you'll land on an activation screen",
        'Choose a plan and pay in the app - card or M-Pesa, and it activates by itself',
        "Prefer to pay another way? Message us and we'll send you a license key to enter",
    ];
    $stepsHtml = '';
    foreach ($steps as $i => $step) {
        $n = $i + 1;
        $stepsHtml .= <<<HTML
        <tr>
          <td style="width: 26px; vertical-align: top; padding-bottom: 12px;">
            <div style="width: 20px; height: 20px; background: #4f46e5; border-radius: 50%; color: #ffffff; font-size: 12px; font-weight: 700; line-height: 20px; text-align: center;">{$n}</div>
          </td>
          <td style="padding-left: 10px; padding-bottom: 12px; color: #14141f; font-size: 14px;">{$step}</td>
        </tr>
        HTML;
    }

    return <<<HTML
    <div style="font-family: -apple-system, Segoe UI, Roboto, sans-serif; max-width: 480px; margin: 0 auto; background: #f7f7fb;">
      <div style="background: #4f46e5; padding: 28px 20px; text-align: center; border-radius: 12px 12px 0 0;">
        <div style="width: 44px; height: 44px; background: #ffffff; border-radius: 12px; display: inline-block; color: #4f46e5; font-size: 20px; font-weight: 700; line-height: 44px; text-align: center; margin-bottom: 10px;">N</div>
        <div style="color: #ffffff; font-size: 17px; font-weight: 700;">NexaPOS</div>
      </div>
      <div style="background: #ffffff; padding: 32px 24px; border-radius: 0 0 12px 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.08);">
        <h1 style="font-size: 22px; text-align: center; margin: 0 0 8px; color: #14141f;">Welcome, {$safeName}!</h1>
        <p style="text-align: center; color: #55556b; font-size: 14px; margin: 0 0 28px;">Offline-first point of sale for your business.</p>

        <div style="background: #eef2ff; border: 1px solid #e6e6f0; border-radius: 10px; padding: 20px; margin-bottom: 24px;">
          <p style="margin: 0 0 14px; font-weight: 600; font-size: 14px; color: #3730a3;">Next steps</p>
          <table role="presentation" style="width: 100%; border-collapse: collapse;">
            {$stepsHtml}
          </table>
        </div>

        <div style="text-align: center; margin-bottom: 12px;">
          <a href="https://keswift254.github.io/nexapos-site/#get-started" style="display: inline-block; background: #4f46e5; color: #ffffff; text-decoration: none; padding: 13px 28px; border-radius: 8px; font-size: 14px; font-weight: 600;">Download NexaPOS</a>
        </div>
        <div style="text-align: center;">
          <a href="https://wa.me/message/M5SGWZ664XJ4C1" style="display: inline-block; background: #25D366; color: #ffffff; text-decoration: none; padding: 13px 28px; border-radius: 8px; font-size: 14px; font-weight: 600;">Chat on WhatsApp</a>
        </div>

        <p style="text-align: center; color: #999999; font-size: 12px; margin: 28px 0 0;">Questions? Just reply to this email or message us on WhatsApp.</p>
      </div>
      <p style="text-align: center; color: #55556b; font-size: 12px; margin: 16px 0 0;">&copy; 2026 NexaPOS</p>
    </div>
    HTML;
}

/**
 * Same case-insensitive-header gotcha nexapos_platform's Auth class
 * already hit and documented: $_SERVER['HTTP_AUTHORIZATION'] is unset
 * under some Apache/PHP configs, and a literal getallheaders() lookup
 * misses lowercase header names some clients send.
 */
function headerValue(string $name): string
{
    $server = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (!empty($_SERVER[$server])) {
        return (string) $_SERVER[$server];
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return (string) $value;
            }
        }
    }
    return '';
}

/**
 * The admin: (2026-12-20) the signed-in owner of an admin page (session cookie + the X-NexaPOS-Admin header, which only
 * the admin pages' own requests carry), or - for servers calling servers, and in a browser only until the admin sign-in
 * is set up - the admin secret. Once an admin account exists the secret works only for what the sync server itself asks:
 * license_status (its licence check) and license_paid_email (the email a shop paid with, for signing in on new devices,
 * 2027-01-02), so a secret seen or saved in a browser opens nothing else.
 */
function requireAdmin(array $licenseConfig): void
{
    global $action;
    $auth = adminAuth();
    if (adminPageRequest()) {
        $user = $auth->sessionUser(adminToken());
        if ($user !== null) {
            $GLOBALS['adminUser'] = $user;
            return;
        }
    }
    $secret = trim(headerValue('X-Admin-Secret'));
    $expected = (string) $licenseConfig['admin_secret'];
    if ($secret !== '' && $expected !== '' && hash_equals($expected, $secret)) {
        if (!$auth->accountsExist() || in_array($action, ['license_status', 'license_paid_email'], true)) {
            return;
        }
        jsonResponse(['success' => false, 'signed_out' => true, 'message' => 'The admin secret no longer opens the admin pages: sign in with your email, password and authenticator code.'], 401);
    }
    jsonResponse(['success' => false, 'signed_out' => true, 'message' => $auth->accountsExist() ? 'Sign in again.' : 'Invalid or missing admin secret.'], 401);
}

function adminAuth(): AdminAuth
{
    static $auth = null;
    if ($auth === null) {
        global $pdo, $licenseConfig;
        $auth = new AdminAuth($pdo, $licenseConfig, __DIR__ . '/../config/admin-reset.flag');
    }
    return $auth;
}

/** Only the admin pages' own requests carry it: a page on another site cannot (the CORS answer does not allow it). */
function adminPageRequest(): bool
{
    return headerValue('X-NexaPOS-Admin') === '1';
}

function httpsRequest(): bool
{
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    return ($https !== '' && $https !== 'off') || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

/** "__Host-" on https: only this host, Secure, path / - a cookie no other site or subdomain can set. */
function adminCookieName(): string
{
    return httpsRequest() ? AdminAuth::COOKIE_SECURE : AdminAuth::COOKIE_PLAIN;
}

function adminToken(): string
{
    $token = $_COOKIE[adminCookieName()] ?? '';
    return is_string($token) ? $token : '';
}

function setAdminCookie(string $token, bool $keep): void
{
    setcookie(adminCookieName(), $token, ['expires' => $keep ? time() + AdminAuth::MAX_SECONDS : 0, 'path' => '/',
        'secure' => httpsRequest(), 'httponly' => true, 'samesite' => 'Strict']);
}

function clearAdminCookie(): void
{
    setcookie(adminCookieName(), '', ['expires' => time() - 3600, 'path' => '/', 'secure' => httpsRequest(), 'httponly' => true, 'samesite' => 'Strict']);
}

set_exception_handler(function (\Throwable $e): void {
    error_log('[nexapos_license] ' . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'Server error.'], 500);
});

// Planned maintenance, e.g. moving the database: while config/maintenance.flag exists
// every request answers 503 BEFORE the database is touched. Clients treat 503 as "try
// again later", never as "recorded", so nothing can be written to a database that is
// being copied. Delete the file to go live again.
if (is_file(__DIR__ . '/../config/maintenance.flag')) {
    header('Retry-After: 120');
    jsonResponse(['success' => false, 'message' => 'NexaPOS is being upgraded. Please try again in a few minutes.'], 503);
}

$pdo = Database::connection();
$licenseConfig = require __DIR__ . '/../config/license.php';
$action = (string) ($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'];

// register_lead is the only action a browser calls cross-origin (from
// the registration site, a different host) - activate/verify come from
// the Flutter app (not subject to CORS) and issue/revoke/list_leads
// require the admin secret regardless of origin, so a permissive
// header here doesn't expose anything a stolen header wouldn't already.
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Admin-Secret');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ---- signing in to the admin pages (2026-12-20) ---------------------------------------------------------------------
// Every one needs the X-NexaPOS-Admin header (only the admin pages send it), so no other site can drive them.
if (str_starts_with($action, 'admin_auth_')) {
    if (!adminPageRequest()) {
        jsonResponse(['success' => false, 'message' => 'Open the admin page.'], 403);
    }
    $auth = adminAuth();
    $agent = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200);
    $answer = null;
    if ($action === 'admin_auth_status' && $method === 'GET') {
        $answer = $auth->status(adminToken());
    } elseif ($method === 'POST' && in_array($action, ['admin_auth_setup_begin', 'admin_auth_setup_confirm', 'admin_auth_sign_in', 'admin_auth_sign_out'], true)) {
        $body = requestBody();
        if ($action === 'admin_auth_setup_begin') {
            $answer = $auth->setupBegin($body, callerIp());
        } elseif ($action === 'admin_auth_setup_confirm' || $action === 'admin_auth_sign_in') {
            $answer = $action === 'admin_auth_sign_in' ? $auth->signIn($body, callerIp(), $agent) : $auth->setupConfirm($body, callerIp(), $agent);
            if (($answer[0]['success'] ?? false) === true) {
                setAdminCookie((string) $answer[0]['token'], ($answer[0]['keep'] ?? false) === true);
                unset($answer[0]['token']); // the page never sees it: the HttpOnly cookie carries it
            }
        } else {
            $answer = $auth->signOut(adminToken());
            clearAdminCookie();
        }
    } elseif ($method === 'POST' && in_array($action, ['admin_auth_sign_out_everywhere', 'admin_auth_backup_codes', 'admin_auth_password', 'admin_auth_phone_begin', 'admin_auth_phone_confirm'], true)) {
        $user = $auth->sessionUser(adminToken());
        if ($user === null) {
            jsonResponse(['success' => false, 'signed_out' => true, 'message' => 'Sign in again.'], 401);
        }
        $body = requestBody();
        $answer = match ($action) {
            'admin_auth_sign_out_everywhere' => $auth->signOutEverywhere($user),
            'admin_auth_backup_codes' => $auth->newBackupCodes($user, $body),
            'admin_auth_password' => $auth->changePassword($user, $body, adminToken()),
            'admin_auth_phone_begin' => $auth->authenticatorBegin($user, $body),
            'admin_auth_phone_confirm' => $auth->authenticatorConfirm($user, $body),
        };
        if ($action === 'admin_auth_sign_out_everywhere') {
            clearAdminCookie();
        }
    }
    if ($answer === null) {
        jsonResponse(['success' => false, 'message' => 'Unknown action.'], 404);
    }
    jsonResponse($answer[0], $answer[1]);
}

// The admin pages reach the sync server through here, so the admin secret stays on the servers: the signed-in owner,
// a fixed list of the sync server's admin actions, the answer passed back as it came (JSON, or a support photo).
if ($action === 'admin_platform' && ($method === 'GET' || $method === 'POST')) {
    requireAdmin($licenseConfig);
    $do = (string) ($_GET['do'] ?? '');
    $allowed = ['list_all_devices', 'admin_list_support_tickets', 'admin_support_thread', 'admin_support_attachment', 'admin_support_react',
        'admin_support_reply', 'admin_close_support_ticket', 'admin_revoke_device', 'admin_revoke_shop', 'admin_license_report',
        'admin_license_check', 'admin_license_settings'];
    if (!in_array($do, $allowed, true)) {
        jsonResponse(['success' => false, 'message' => 'That is not something the admin pages ask the sync server.'], 404);
    }
    $query = ['action' => $do];
    foreach ($_GET as $key => $value) {
        if ($key === 'action' || $key === 'do') {
            continue;
        }
        if (!is_string($key) || !is_string($value) || preg_match('/^[a-z_]{1,40}$/', $key) !== 1 || strlen($value) > 200) {
            jsonResponse(['success' => false, 'message' => 'Bad request.'], 422);
        }
        $query[$key] = $value;
    }
    $payload = $method === 'POST' ? (string) file_get_contents('php://input') : '';
    if (strlen($payload) > 30 * 1024 * 1024) {
        jsonResponse(['success' => false, 'message' => 'Too large.'], 413);
    }
    $base = (string) $licenseConfig['platform_base_url'];
    $ch = curl_init($base . (str_contains($base, '?') ? '&' : '?') . http_build_query($query));
    $headers = ['X-Admin-Secret: ' . (string) $licenseConfig['admin_secret'], 'Accept: application/json, image/*'];
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/json';
    }
    $answerType = '';
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$answerType): int {
            if (stripos($line, 'Content-Type:') === 0) {
                $answerType = strtolower(trim(substr($line, 13)));
            }
            return strlen($line);
        },
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    }
    $answer = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($answer) || $status === 0) {
        jsonResponse(['success' => false, 'message' => 'The sync server did not answer. Try again.'], 502);
    }
    $type = preg_match('#^image/(jpeg|png|webp|gif)\b#', $answerType, $m) === 1 ? 'image/' . $m[1] : 'application/json';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status >= 200 && $status < 600 ? $status : 502);
    header('Content-Type: ' . $type);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, max-age=0');
    header('X-LiteSpeed-Cache-Control: no-cache');
    echo $answer;
    exit;
}

// Render's health check hits this - deliberately goes through
// Database::connection() above rather than skipping it, so a deploy
// only reports healthy once the DB is actually reachable, not just PHP.
if ($action === 'health' && $method === 'GET') {
    // (security check 2026-12-30) No database host any more: there is one database (localhost on NameCrane) since the
    // Aiven standby went, and a health answer tells strangers nothing about the set-up.
    jsonResponse(['success' => true, 'service' => 'nexapos_license']);
}

/**
 * The website's email check (owner, 2026-12-13): nexapos.cc shows the download links only
 * after the visitor has confirmed their email with a 4-digit code (EmailCheck, the same
 * codes the app uses before paying). The browser is the "device": the page keeps a random
 * id and sends it as browser_id; codes and confirmations are stored under "site-" + that id.
 */
function siteEmailDevice(array $body): ?string
{
    $browserId = trim((string) ($body['browser_id'] ?? ''));
    return preg_match('/^[A-Za-z0-9_-]{16,58}$/', $browserId) === 1 ? 'site-' . $browserId : null;
}

/**
 * Has the visitor proven [$email] is theirs - by the code they typed now, or by a code
 * confirmed in this browser within the last day? Null when yes; otherwise the answer to
 * send back (email_code_required tells the page to show the code step).
 */
function siteEmailProblem(PDO $pdo, array $config, array $body, string $email): ?array
{
    $device = siteEmailDevice($body);
    $check = new EmailCheck($pdo, $config);
    $code = trim((string) ($body['code'] ?? ''));
    if ($device !== null && $code !== '') {
        [$payload, $status] = $check->verify(['device_id' => $device, 'email' => $email, 'code' => $code]);
        if ($status === 200 && ($payload['confirmed'] ?? false) === true) {
            return null;
        }
        return [$payload + ['email_code_required' => true], $status];
    }
    if ($device !== null && $check->confirmedRecently($email, $device)) {
        return null;
    }
    return [['success' => false, 'email_code_required' => true, 'message' => 'Confirm your email with the 4-digit code we email you first.'], 422];
}

/** One more registration or lookup from this connection - false once it made 5 in the last hour. */
function leadAttemptAllowed(PDO $pdo): bool
{
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ip === '') {
        return true;
    }
    $recent = $pdo->prepare('SELECT COUNT(*) FROM lead_attempts WHERE ip_address = ? AND attempted_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)');
    $recent->execute([$ip]);
    if ((int) $recent->fetchColumn() >= 5) {
        return false;
    }
    $pdo->prepare('INSERT INTO lead_attempts (ip_address) VALUES (?)')->execute([$ip]);
    return true;
}

/**
 * The website asks for a code. purpose "register" (the Get NexaPOS form) mails a code to
 * any address; purpose "lookup" (Already registered?) first checks the email is on file -
 * which the lookup always told, and still under the same per-connection limit - so no code
 * is mailed for an address that would lead nowhere. confirmed:true = this browser already
 * confirmed this email today, no code needed.
 */
if ($action === 'site_email_code' && $method === 'POST') {
    $body = requestBody();
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    $device = siteEmailDevice($body);
    if ($device === null) {
        jsonResponse(['success' => false, 'message' => 'Reload the page and try again.'], 422);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonResponse(['success' => false, 'message' => 'Enter a valid email address.'], 422);
    }
    if (($body['purpose'] ?? '') === 'lookup') {
        if (!leadAttemptAllowed($pdo)) {
            jsonResponse(['success' => false, 'message' => 'Too many attempts from this connection. Try again later.'], 429);
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM leads WHERE email = ?');
        $stmt->execute([$email]);
        if ((int) $stmt->fetchColumn() === 0) {
            jsonResponse(['success' => false, 'message' => "We don't have that email on file. Register below instead."], 404);
        }
    }
    [$payload, $status] = (new EmailCheck($pdo, $licenseConfig))->send(['device_id' => $device, 'email' => $email], callerIp(), true);
    jsonResponse($payload, $status);
}

/**
 * Public registration from the marketing/download site - a lead, not a
 * gate. See leads' own schema comment: purchase and key issuance stay
 * manual, this just tells the vendor who downloaded and how to follow
 * up with them.
 */
if ($action === 'register_lead' && $method === 'POST') {
    $body = requestBody();
    $name = trim((string) ($body['name'] ?? ''));
    $email = trim((string) ($body['email'] ?? ''));
    $businessName = trim((string) ($body['business_name'] ?? ''));
    $phone = trim((string) ($body['phone'] ?? ''));
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonResponse(['success' => false, 'message' => 'A valid name and email are required.'], 422);
    }
    // Required, not just validated-if-present: the vendor follows up
    // with leads by phone (see the WhatsApp CTA on the site), so a
    // registration with no reachable number isn't useful to them.
    // Mirrors the site form's own pattern - re-checked here since the
    // form's HTML5 validation is trivially bypassed by calling this
    // endpoint directly.
    if (!preg_match('/^0[17][0-9]{8}$/', $phone)) {
        jsonResponse(['success' => false, 'message' => 'Enter a valid phone number starting with 07 or 01 (10 digits).'], 422);
    }

    // The email must be confirmed with a code first (see siteEmailProblem) - before the
    // per-connection limit below, so a mistyped code does not use up a registration.
    $problem = siteEmailProblem($pdo, $licenseConfig, $body, $email);
    if ($problem !== null) {
        jsonResponse($problem[0], $problem[1]);
    }

    // This is the one action on this server callable cross-origin by
    // anyone (see the CORS comment above) with no auth of any kind - and
    // a successful call sends two real emails (vendor notification +
    // "welcome" to whatever address was typed in). Without a limit,
    // it's a free way to mass-email arbitrary third parties or flood the
    // vendor's inbox. leads.email being UNIQUE already stops the same
    // address being hit twice; this stops the same submitter from just
    // moving on to a new address each time.
    if (!leadAttemptAllowed($pdo)) {
        jsonResponse(['success' => false, 'message' => 'Too many registrations from this connection. Try again later.'], 429);
    }

    // leads.email is UNIQUE - catching the constraint violation is the
    // atomic version of this check (no separate SELECT-then-INSERT race
    // between two near-simultaneous submissions of the same address).
    try {
        $insert = $pdo->prepare('INSERT INTO leads (name, email, business_name, phone) VALUES (?, ?, ?, ?)');
        $insert->execute([$name, $email, $businessName !== '' ? $businessName : null, $phone]);
    } catch (\PDOException $e) {
        if ((int) $e->getCode() === 23000) {
            // Already registered - and the visitor has just proven the email is theirs, so
            // they simply get the downloads (no second welcome email).
            jsonResponse(['success' => true, 'already_registered' => true]);
        }
        throw $e;
    }

    // The lead is already saved above - a mail failure (unconfigured
    // SMTP, a bad password, the server being unreachable) must never
    // turn into a failed registration response for the customer. Two
    // separate sends (vendor notification + customer welcome) so one
    // failing doesn't take the other down with it.
    try {
        $mailer = new Mailer($licenseConfig);
        $mailer->send(
            (string) $licenseConfig['notify_email'],
            "New NexaPOS registration: $name",
            "Name: $name\nEmail: $email\nBusiness: " . ($businessName !== '' ? $businessName : '-') .
                "\nPhone: " . ($phone !== '' ? $phone : '-') . "\n\nRegistered at (UTC): " . gmdate('Y-m-d H:i:s')
        );
    } catch (\Throwable $e) {
        error_log('[nexapos_license] Could not send registration notification: ' . $e->getMessage());
    }
    try {
        $mailer = new Mailer($licenseConfig);
        $mailer->send(
            $email,
            'Welcome to NexaPOS - next steps',
            "Hi $name,\n\n" .
                "Thanks for registering for NexaPOS - offline-first point of sale for your business.\n\n" .
                "Next steps:\n" .
                "1. Download the app for your device: https://keswift254.github.io/nexapos-site/#get-started\n" .
                "2. Install it and open it - you'll land on an activation screen.\n" .
                "3. Choose a plan on that screen and pay in the app with card or M-Pesa - it activates by itself, and the app runs fully offline after that.\n" .
                "4. Prefer to pay another way? Reply to this email or message us on WhatsApp and we'll send you a license key to enter: https://wa.me/message/M5SGWZ664XJ4C1\n\n" .
                "Reinstalled the app or changed phone? Tap \"Restore my purchase\" on the activation screen and use the email you paid with.\n\n" .
                "Questions? Just reply to this email or message us on WhatsApp.\n\n" .
                '- The NexaPOS team',
            welcomeEmailHtml($name)
        );
    } catch (\Throwable $e) {
        error_log('[nexapos_license] Could not send welcome email: ' . $e->getMessage());
    }

    jsonResponse(['success' => true]);
}

/**
 * Public lookup from the marketing/download site for an already-
 * registered lead who just wants back to the download links, without
 * re-submitting the full form - re-submitting the same email through
 * register_lead above already fails on the leads.email UNIQUE
 * constraint today, leaving a returning visitor stuck. Confirms
 * existence only - never returns the lead's own stored name/business/
 * phone back to an unauthenticated caller, since anyone can call this.
 */
if ($action === 'check_lead' && $method === 'POST') {
    $body = requestBody();
    $email = trim((string) ($body['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonResponse(['success' => false, 'message' => 'Enter a valid email address.'], 422);
    }

    // Only for the person who owns the email: the code mailed by site_email_code (which
    // also carries the per-connection limit this lookup used to have), or this browser
    // confirmed it today.
    $problem = siteEmailProblem($pdo, $licenseConfig, $body, $email);
    if ($problem !== null) {
        jsonResponse($problem[0], $problem[1]);
    }

    $stmt = $pdo->prepare('SELECT COUNT(*) FROM leads WHERE email = ?');
    $stmt->execute([$email]);
    if ((int) $stmt->fetchColumn() === 0) {
        jsonResponse(['success' => false, 'message' => "We don't have that email on file. Register below instead."], 404);
    }
    jsonResponse(['success' => true]);
}

/** Admin action - see who has registered so far. */
if ($action === 'list_leads' && $method === 'GET') {
    requireAdmin($licenseConfig);
    $rows = $pdo->query('SELECT id, name, email, business_name, phone, created_at FROM leads ORDER BY id DESC')->fetchAll();
    jsonResponse(['success' => true, 'leads' => $rows]);
}

/**
 * Admin action - every license key, for the vendor-wide device
 * dashboard (matched to a device there by device_id, which this table
 * and nexapos_platform's clients table both populate from the same
 * client-generated UUID).
 *
 * status isn't a stored column - there's no schema flag for "was this
 * key ever extended", so it's derived here from what's already there:
 * a key's valid_until only ever drifts away from
 * activated_at + valid_days (the value it would still have if never
 * touched again after activation) via the extend action, so any
 * mismatch between the two really did come from a real extension.
 * Never expiring (valid_days/valid_until both NULL) can't be extended
 * at all (see the extend action's own check), so it can never produce
 * a false "extended" this way either.
 */
/**
 * Server to server: the sync server (nexapos_platform) asks what licenses the devices of its shops hold, instead of
 * believing what a shop's own device says (security review 2026-11-26, finding 6). Behind the admin secret.
 * POST {"device_ids": [up to 500 ids]} -> {"devices": {id: {state, valid_until, never_expires, licenses}}}, one entry
 * for every id asked about. state is the BEST over all of the device's activated licenses (a renewal or a purchase
 * adds a row, see Purchases): active (not revoked, no end date or one still ahead) > expired (not revoked, ended) >
 * revoked > none (no activated license at all). valid_until is in UTC ('Y-m-d H:i:s'): the latest end date of the
 * state's rows, null for none/revoked and for an active license that never expires.
 */
if ($action === 'license_status' && $method === 'POST') {
    requireAdmin($licenseConfig);
    $asked = requestBody()['device_ids'] ?? null;
    if (!is_array($asked) || count($asked) > 500) {
        jsonResponse(['success' => false, 'message' => 'device_ids must be a list of at most 500 device ids.'], 422);
    }
    $ids = [];
    foreach ($asked as $id) {
        if (is_string($id) && ($id = trim($id)) !== '' && strlen($id) <= 64) {
            $ids[$id] = true;
        }
    }
    $ids = array_keys($ids);
    $devices = [];
    foreach ($ids as $id) {
        $devices[$id] = ['state' => 'none', 'valid_until' => null, 'never_expires' => false, 'licenses' => 0];
    }
    if ($ids !== []) {
        $stmt = $pdo->prepare('SELECT id, device_id, revoked, valid_until,
                (valid_until IS NULL OR valid_until > UTC_TIMESTAMP()) AS current_license
            FROM license_keys
            WHERE activated_at IS NOT NULL AND device_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $trialKeys = Trials::trialKeyIds($pdo, array_column($rows, 'id'));
        // A free trial that is running is 'trial' (below a real license, above an ended one); one that has ended - or
        // was revoked - is no license at all, so it does not show as "expired" next to shops that once paid.
        $rank = ['none' => 0, 'revoked' => 1, 'expired' => 2, 'trial' => 3, 'active' => 4];
        foreach ($rows as $row) {
            $id = (string) $row['device_id'];
            if (!isset($devices[$id])) {
                continue;
            }
            $isTrial = isset($trialKeys[(int) $row['id']]);
            if ($isTrial && ((int) $row['revoked'] === 1 || (int) $row['current_license'] !== 1)) {
                continue;
            }
            $device = &$devices[$id];
            $device['licenses']++;
            $state = $isTrial ? 'trial' : ((int) $row['revoked'] === 1 ? 'revoked' : ((int) $row['current_license'] === 1 ? 'active' : 'expired'));
            $until = $row['valid_until'] === null ? null : (string) $row['valid_until'];
            if ($rank[$state] > $rank[$device['state']]) {
                $device['state'] = $state;
                $device['valid_until'] = $state === 'revoked' ? null : $until;
                $device['never_expires'] = $state === 'active' && $until === null;
            } elseif ($state === $device['state'] && $state !== 'revoked' && !$device['never_expires']) {
                if ($until === null) {
                    $device['valid_until'] = null;
                    $device['never_expires'] = $state === 'active';
                } elseif ($device['valid_until'] !== null && strcmp($until, $device['valid_until']) > 0) {
                    $device['valid_until'] = $until;
                }
            }
            unset($device);
        }
    }
    jsonResponse(['success' => true, 'checked_at' => gmdate('Y-m-d H:i:s'), 'devices' => $devices]);
}

/**
 * The email a device's paid license was bought with, for the sync server (behind the admin secret, like
 * license_status): a shop's main device that paid starts "Sign in on new devices" with that email (owner 2027-01-02:
 * "Paid email, else ask"). proven: a code sent to that email was typed in once - when paying (EmailCheck) or when the
 * license was restored (Recovery) - so the buyer really reads it. Only a license the device holds now, activated, not
 * revoked, not ended and bought (not a free trial, not a key handed out by hand) has an email; other devices are left
 * out of the answer.
 */
if ($action === 'license_paid_email' && $method === 'POST') {
    requireAdmin($licenseConfig);
    $asked = requestBody()['device_ids'] ?? null;
    if (!is_array($asked) || count($asked) > 50) {
        jsonResponse(['success' => false, 'message' => 'device_ids must be a list of at most 50 device ids.'], 422);
    }
    $ids = [];
    foreach ($asked as $id) {
        if (is_string($id) && ($id = trim($id)) !== '' && strlen($id) <= 64) {
            $ids[$id] = true;
        }
    }
    $ids = array_keys($ids);
    $devices = [];
    if ($ids !== []) {
        Database::ensurePurchaseTable();
        Database::ensureEmailCodeTable();
        Database::ensureRecoveryTables();
        $stmt = $pdo->prepare('SELECT k.device_id, LOWER(TRIM(p.email)) AS email
            FROM license_keys k
            JOIN license_purchases p ON p.license_code = k.code AND p.status = \'issued\'
            WHERE k.activated_at IS NOT NULL AND k.revoked = 0 AND (k.valid_until IS NULL OR k.valid_until > UTC_TIMESTAMP())
              AND k.device_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
            ORDER BY p.id DESC');
        $stmt->execute($ids);
        $proven = $pdo->prepare('SELECT (EXISTS (SELECT 1 FROM license_email_codes WHERE email = ? AND verified_at IS NOT NULL)
            OR EXISTS (SELECT 1 FROM license_restore_codes WHERE LOWER(email) = ? AND used = 1))');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['device_id'];
            $email = (string) $row['email'];
            if (isset($devices[$id]) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                continue; // the newest purchase counts
            }
            $proven->execute([$email, $email]);
            $devices[$id] = ['email' => $email, 'proven' => (int) $proven->fetchColumn() === 1];
        }
    }
    jsonResponse(['success' => true, 'devices' => (object) $devices]);
}

if ($action === 'list_licenses' && $method === 'GET') {
    requireAdmin($licenseConfig);
    $rows = $pdo->query('
        SELECT id, code, device_id, issued_at, expires_at, activated_at, valid_days, valid_until, revoked, revoked_at
        FROM license_keys
        ORDER BY id DESC
    ')->fetchAll(PDO::FETCH_ASSOC);
    $trialKeys = Trials::trialKeyIds($pdo, array_column($rows, 'id'));

    foreach ($rows as &$row) {
        $row['trial'] = isset($trialKeys[(int) $row['id']]);
        unset($row['id']);
        if ((int) $row['revoked'] === 1) {
            $row['status'] = 'revoked';
        } elseif ($row['trial']) {
            $row['status'] = 'trial';
        } elseif ($row['activated_at'] === null) {
            $row['status'] = 'unused';
        } elseif ($row['valid_days'] === null) {
            $row['status'] = 'used';
        } else {
            $baseline = strtotime((string) $row['activated_at'] . ' UTC') + ((int) $row['valid_days'] * 86400);
            $actual = $row['valid_until'] !== null ? strtotime((string) $row['valid_until'] . ' UTC') : null;
            $row['status'] = ($actual !== null && $actual !== $baseline) ? 'extended' : 'used';
        }
    }
    unset($row);

    jsonResponse(['success' => true, 'licenses' => $rows]);
}

/**
 * Only the key generator tool (run by whoever holds admin_secret) calls
 * this - once per sale, right after payment clears. Deliberately no
 * customer-identifying info accepted or stored here (see schema.sql's
 * comment) - just "a key now exists, redeemable for the next N minutes".
 * expiry_minutes is optional per-call override of the config default
 * (e.g. a longer window for "I'll install it tomorrow") - clamped to
 * 1 minute..7 days so a fat-fingered value can't create a code that
 * lingers unactivated for months, working against the "not a permanent
 * growing database" design (see schema.sql's comment on license_keys).
 * license_duration_days is a separate thing entirely - how long the
 * license stays valid AFTER activation (see valid_days/valid_until in
 * schema.sql) - omitted/0 means it never expires.
 */
if ($action === 'issue' && $method === 'POST') {
    requireAdmin($licenseConfig);

    $body = requestBody();
    $expiryMinutes = isset($body['expiry_minutes']) && $body['expiry_minutes'] !== ''
        ? (int) $body['expiry_minutes']
        : (int) $licenseConfig['key_expiry_minutes'];
    $expiryMinutes = max(1, min($expiryMinutes, 10080));

    $validDays = isset($body['license_duration_days']) && $body['license_duration_days'] !== ''
        ? (int) $body['license_duration_days']
        : null;
    if ($validDays !== null && $validDays < 1) {
        $validDays = null;
    }

    $code = LicenseCode::generate($pdo);
    $insert = $pdo->prepare('INSERT INTO license_keys (code, expires_at, valid_days) VALUES (?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE), ?)');
    $insert->execute([$code, $expiryMinutes, $validDays]);
    // license_keys.id is already a real auto-increment sequence - reused
    // directly as the printed/PDF'd key number rather than adding a
    // second counter, so "key #14" always means the 14th row, no
    // separate thing to keep in sync.
    $sequenceNumber = (int) $pdo->lastInsertId();

    $issued = $pdo->prepare('SELECT expires_at FROM license_keys WHERE code = ?');
    $issued->execute([$code]);

    jsonResponse([
        'success' => true,
        'code' => $code,
        'expires_at' => $issued->fetchColumn(),
        'valid_days' => $validDays,
        'sequence_number' => $sequenceNumber,
    ]);
}

/**
 * The app calls this once, the first time a key is entered. One-time
 * use, full stop - not even the same device that already claimed it
 * can redeem it again. A legitimate reinstall needs a fresh code from
 * the vendor, same as any other support request in this manually-run
 * model. Atomic claim (single UPDATE with the ownership check built
 * into its WHERE clause) so two requests racing for the same
 * still-unclaimed code can never both win - matches join_shop's same
 * pattern in nexapos_platform; the upfront SELECT-based checks below
 * exist only to give a precise error message in the common case, not
 * to guard the race (the UPDATE's own WHERE clause does that).
 */
if ($action === 'activate' && $method === 'POST') {
    $body = requestBody();
    $code = strtoupper(trim((string) ($body['code'] ?? '')));
    $deviceId = trim((string) ($body['device_id'] ?? ''));
    if ($code === '' || $deviceId === '') {
        jsonResponse(['success' => false, 'message' => 'code and device_id are required.'], 422);
    }

    $existing = $pdo->prepare('SELECT * FROM license_keys WHERE code = ?');
    $existing->execute([$code]);
    $row = $existing->fetch();
    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'Invalid license key.'], 422);
    }
    if ((int) $row['revoked'] === 1) {
        jsonResponse(['success' => false, 'message' => 'This license key has been revoked.'], 422);
    }
    if ($row['device_id'] !== null) {
        if (!hash_equals((string) $row['device_id'], $deviceId)) {
            jsonResponse(['success' => false, 'message' => 'This license belongs to another device. Contact support with your device ID.'], 422);
        }
        $activationToken = bin2hex(random_bytes(32));
        $renew = $pdo->prepare('UPDATE license_keys SET activation_token_hash = ?
            WHERE code = ? AND device_id = ? AND revoked = 0
            AND (valid_until IS NULL OR valid_until > UTC_TIMESTAMP())');
        $renew->execute([hash('sha256', $activationToken), $code, $deviceId]);
        if ($renew->rowCount() !== 1) {
            jsonResponse(['success' => false, 'message' => 'This license has expired. Ask support to extend it first.'], 422);
        }
        jsonResponse(['success' => true, 'activation_token' => $activationToken, 'valid_until' => $row['valid_until']]);
    }
    // ' UTC' is load-bearing: license_keys.expires_at is written via
    // MySQL's UTC_TIMESTAMP(), but this server's PHP default timezone is
    // NOT UTC (Europe/Berlin) - without forcing the zone, strtotime()
    // parses the DB's UTC clock-time string as if it were already local
    // time, shifting the computed epoch hours off and making a freshly
    // issued code appear expired immediately. Confirmed by testing, not
    // guessed - this exact bug fired on the very first activate() call.
    if (strtotime((string) $row['expires_at'] . ' UTC') < time()) {
        jsonResponse(['success' => false, 'message' => 'This license key has expired. Ask for a new one.'], 422);
    }

    $claim = $pdo->prepare('
        UPDATE license_keys
        SET device_id = ?, activated_at = UTC_TIMESTAMP()
        WHERE code = ? AND revoked = 0 AND device_id IS NULL AND expires_at > UTC_TIMESTAMP()
    ');
    $claim->execute([$deviceId, $code]);
    if ($claim->rowCount() !== 1) {
        jsonResponse(['success' => false, 'message' => 'Could not activate this license key. It may have just been claimed by someone else.'], 409);
    }

    if ($row['valid_days'] !== null) {
        $pdo->prepare('UPDATE license_keys SET valid_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY) WHERE code = ?')
            ->execute([(int) $row['valid_days'], $code]);
    }

    $activationToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $activationToken);
    $store = $pdo->prepare('UPDATE license_keys SET activation_token_hash = ? WHERE code = ?');
    $store->execute([$tokenHash, $code]);

    $final = $pdo->prepare('SELECT valid_until FROM license_keys WHERE code = ?');
    $final->execute([$code]);

    jsonResponse(['success' => true, 'activation_token' => $activationToken, 'valid_until' => $final->fetchColumn()]);
}

/**
 * Called once at activation to cache locally, then again only whenever
 * the app happens to have internet - a background health check, never
 * something checkout blocks on. "valid: false" means revoked OR past
 * valid_until; anything else (unreachable, timeout) the app already
 * treats as "couldn't check, keep running" on the caller's side, not
 * this endpoint's concern. valid_until is echoed back so the app can
 * refresh its own cached copy - the actual offline enforcement of it
 * happens client-side using the device's own clock, not by requiring
 * this endpoint to be reachable (see LicenseService.hasCachedLicense).
 */
if ($action === 'verify' && $method === 'POST') {
    $token = trim(headerValue('Authorization'));
    if (stripos($token, 'Bearer ') === 0) {
        $token = trim(substr($token, 7));
    }
    if ($token === '') {
        jsonResponse(['success' => false, 'valid' => false, 'message' => 'Missing activation token.'], 401);
    }

    $stmt = $pdo->prepare('SELECT id, revoked, valid_until, device_id FROM license_keys WHERE activation_token_hash = ?');
    $stmt->execute([hash('sha256', $token)]);
    $row = $stmt->fetch();
    if (!$row) {
        jsonResponse(['success' => true, 'valid' => false]);
    }

    // Same ' UTC' timezone gotcha as activate()'s expiry check above.
    $expired = $row['valid_until'] !== null && strtotime((string) $row['valid_until'] . ' UTC') < time();
    $valid = (int) $row['revoked'] === 0 && !$expired;
    // trial: the app shows the trial's banner and keeps to its limits while this is true (see Trials).
    $trial = isset(Trials::trialKeyIds($pdo, [(int) $row['id']])[(int) $row['id']]);
    jsonResponse(['success' => true, 'valid' => $valid, 'valid_until' => $row['valid_until'], 'trial' => $trial,
        'authenticator_generation' => $valid ? SupportRecovery::generation($pdo, (string) $row['device_id']) : 0]);
}

/**
 * The free trial (see Services/Trials.php): POST {device_id, machine_key?, platform?} from the activation screen. Answers
 * like activate - an activation token and the end (valid_until, UTC) - plus trial: true, or a refusal in words with a
 * reason (trial_used, licensed, too_many, invalid). No admin secret: anyone may try NexaPOS, once per device.
 */
if ($action === 'start_trial' && $method === 'POST') {
    $body = requestBody();
    try {
        $trial = (new Trials($pdo))->start(
            (string) ($body['device_id'] ?? ''),
            (string) ($body['machine_key'] ?? ''),
            (string) ($body['platform'] ?? ''),
            callerIp()
        );
    } catch (TrialRefused $refused) {
        jsonResponse(['success' => false, 'reason' => $refused->reason, 'message' => $refused->getMessage()], $refused->status);
    }
    jsonResponse(['success' => true] + $trial);
}

if (in_array($action, ['reset_authenticator', 'issue_support_access'], true) && $method === 'POST') {
    requireAdmin($licenseConfig);
    $deviceId = trim((string) (requestBody()['device_id'] ?? ''));
    if ($deviceId === '' || strlen($deviceId) > 190) {
        jsonResponse(['success' => false, 'message' => 'Enter a valid device ID.'], 422);
    }
    $licensed = $pdo->prepare('SELECT 1 FROM license_keys WHERE device_id = ? AND revoked = 0
        AND (valid_until IS NULL OR valid_until > UTC_TIMESTAMP()) LIMIT 1');
    $licensed->execute([$deviceId]);
    if (!$licensed->fetchColumn()) {
        jsonResponse(['success' => false, 'message' => 'No active license for this device. Renew its license first.'], 422);
    }
    SupportRecovery::ensureSchema($pdo);
    if ($action === 'reset_authenticator') {
        $pdo->prepare('INSERT INTO device_security_recovery (device_id, authenticator_generation) VALUES (?, 1)
            ON DUPLICATE KEY UPDATE authenticator_generation = authenticator_generation + 1')->execute([$deviceId]);
        jsonResponse(['success' => true, 'message' => 'Reset queued. On the device, connect to the internet and click Check for approved reset.']);
    }
    // 6 characters (2.1.6, was 48 hex): easy to read out over the phone. Still one use, 15 minutes, this device only,
    // and only with that device's own activation token - plus at most 5 wrong tries (see redeem_support_access).
    $code = SupportRecovery::newCode();
    $pdo->prepare('INSERT INTO device_security_recovery (device_id, access_hash, access_expires_at, access_attempts)
        VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), 0)
        ON DUPLICATE KEY UPDATE access_hash = VALUES(access_hash), access_expires_at = VALUES(access_expires_at),
          access_used_at = NULL, access_attempts = 0')
        ->execute([$deviceId, SupportRecovery::hash($deviceId, $code)]);
    jsonResponse(['success' => true, 'username' => 'nexapos-support', 'password' => $code,
        'message' => 'One-time support code. Expires in 15 minutes; works once, on this device only; 5 wrong tries cancel it.']);
}

if ($action === 'redeem_support_access' && $method === 'POST') {
    $body = requestBody();
    $deviceId = trim((string) ($body['device_id'] ?? ''));
    $code = SupportRecovery::normalize((string) ($body['password'] ?? ''));
    $token = preg_replace('/^Bearer\s+/i', '', trim(headerValue('Authorization')));
    if ($code === null || $deviceId === '' || $token === '') {
        jsonResponse(['success' => false, 'message' => 'Invalid support credentials.'], 401);
    }
    SupportRecovery::ensureSchema($pdo);
    $device = 'r.device_id = ? AND r.access_hash IS NOT NULL AND r.access_expires_at > UTC_TIMESTAMP()
        AND EXISTS (SELECT 1 FROM license_keys k WHERE k.device_id = r.device_id
          AND k.activation_token_hash = ? AND k.revoked = 0 AND (k.valid_until IS NULL OR k.valid_until > UTC_TIMESTAMP()))';
    // Count the try BEFORE checking the code, atomically, so racing requests cannot get more than MAX_ATTEMPTS.
    $spend = $pdo->prepare('UPDATE device_security_recovery r SET access_attempts = access_attempts + 1
        WHERE ' . $device . ' AND r.access_attempts < ' . SupportRecovery::MAX_ATTEMPTS);
    $spend->execute([$deviceId, hash('sha256', $token)]);
    if ($spend->rowCount() !== 1) {
        jsonResponse(['success' => false, 'message' => 'Support code expired, already used, or tried too many times. Ask NexaPOS support for a new one.'], 401);
    }
    $hashes = [SupportRecovery::hash($deviceId, $code), hash('sha256', $code)]; // the second: a pre-2.1.6 password
    $redeem = $pdo->prepare('UPDATE device_security_recovery r SET access_hash = NULL, access_used_at = UTC_TIMESTAMP()
        WHERE ' . $device . ' AND r.access_hash IN (?, ?)');
    $redeem->execute([$deviceId, hash('sha256', $token), $hashes[0], $hashes[1]]);
    if ($redeem->rowCount() !== 1) {
        jsonResponse(['success' => false, 'message' => 'That support code is not right. Check it with NexaPOS support.'], 401);
    }
    jsonResponse(['success' => true]);
}

/**
 * Admin action - the seller revoking a key after a refund/chargeback.
 * Also best-effort revokes the same device's platform/sync access if
 * one ever activated this code - otherwise a revoked license only locks
 * the app's own screens next time it checks in, while the device stays
 * "online" and able to sync in the background as far as nexapos_platform
 * is concerned, which doesn't match what an operator means by "revoke
 * this device". Failure of that secondary call (network hiccup, the
 * code never having been activated, PLATFORM_ADMIN_SECRET having
 * drifted out of sync with this service's own admin_secret) must never
 * block the license revoke itself, which is the part that actually
 * matters and has already succeeded by the time this runs.
 */
if ($action === 'revoke' && $method === 'POST') {
    requireAdmin($licenseConfig);
    $body = requestBody();
    $code = strtoupper(trim((string) ($body['code'] ?? '')));
    if ($code === '') {
        jsonResponse(['success' => false, 'message' => 'code is required.'], 422);
    }

    $existing = $pdo->prepare('SELECT device_id FROM license_keys WHERE code = ?');
    $existing->execute([$code]);
    $deviceId = $existing->fetchColumn();

    $revoke = $pdo->prepare('UPDATE license_keys SET revoked = 1, revoked_at = UTC_TIMESTAMP() WHERE code = ?');
    $revoke->execute([$code]);

    if ($deviceId) {
        try {
            $ch = curl_init(rtrim((string) $licenseConfig['platform_base_url'], '/') . '?action=admin_revoke_device_by_device_id');
            curl_setopt_array($ch, [
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Admin-Secret: ' . (string) $licenseConfig['admin_secret']],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => json_encode(['device_id' => $deviceId]),
            ]);
            curl_exec($ch);
            curl_close($ch);
        } catch (\Throwable $e) {
            // Swallowed deliberately - see this action's own comment above.
        }
    }

    jsonResponse(['success' => true, 'revoked' => $revoke->rowCount() === 1]);
}

/**
 * Admin action - the inverse of revoke, for a key revoked by mistake or a
 * dispute that has since been resolved. Keyed by DEVICE ID, not by code,
 * because the device ID is what the operator has in hand when a customer
 * writes in (it is shown on the device's own screens) - the code may be
 * long gone from their notes. Of the device's licenses it prefers a revoked
 * one (the most recently revoked, if several) and clears just that key's
 * revoked flag.
 *
 * Reinstating the license alone would not bring the device back: revoke
 * also disabled it on nexapos_platform, so this asks the platform to
 * re-enable it too. Unlike revoke - where the platform call is best-effort
 * and silent, because the license revoke is the part that matters - here
 * BOTH outcomes are reported back to the operator, since a device that is
 * licensed but still disabled on the platform looks fixed and is not.
 * Because the two steps are reported separately, running it a second time
 * is safe and is how a platform step that timed out (a cold-starting free
 * instance) is retried: the license part then finds nothing left to
 * restore and only the platform part runs.
 *
 * After this, a device that was locked back to the activation screen just
 * enters its own license key again - activate() lets the same device
 * re-activate a key that is not revoked and not expired.
 */
if ($action === 'unrevoke' && $method === 'POST') {
    requireAdmin($licenseConfig);
    $body = requestBody();
    $deviceId = trim((string) ($body['device_id'] ?? ''));
    if ($deviceId === '' || strlen($deviceId) > 190) {
        jsonResponse(['success' => false, 'message' => 'Enter a valid device ID.'], 422);
    }

    $find = $pdo->prepare('SELECT code, valid_until, revoked FROM license_keys WHERE device_id = ?
        ORDER BY revoked DESC, revoked_at DESC, id DESC LIMIT 1');
    $find->execute([$deviceId]);
    $license = $find->fetch();
    if (!$license) {
        jsonResponse(['success' => false, 'message' => 'No license is registered to that device ID. Check the ID and try again.'], 404);
    }

    $licenseRestored = false;
    if ((int) $license['revoked'] === 1) {
        $restore = $pdo->prepare('UPDATE license_keys SET revoked = 0, revoked_at = NULL WHERE code = ? AND revoked = 1');
        $restore->execute([$license['code']]);
        $licenseRestored = $restore->rowCount() === 1;
    }

    $platformRestored = false;
    $platformReached = false;
    $platformMessage = 'The platform was not reached.';
    try {
        $ch = curl_init(rtrim((string) $licenseConfig['platform_base_url'], '/') . '?action=admin_restore_device_by_device_id');
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Admin-Secret: ' . (string) $licenseConfig['admin_secret']],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            // Generous: a free-tier instance that has been idle can take the
            // better part of a minute to wake up.
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => json_encode(['device_id' => $deviceId]),
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($decoded)) {
            // Answered - even "not registered here" / "not disabled" is a real
            // answer, unlike a timeout, which leaves the outcome unknown.
            $platformReached = true;
            $platformRestored = ($decoded['success'] ?? false) === true;
            $platformMessage = $platformRestored ? 'Sync access re-enabled.' : (string) ($decoded['message'] ?? 'The platform did not restore it.');
        }
    } catch (\Throwable $e) {
        // Reported below rather than thrown: the license part already happened.
    }

    $expired = $license['valid_until'] !== null && strtotime((string) $license['valid_until'] . ' UTC') < time();
    $parts = [];
    $parts[] = $licenseRestored
        ? 'License ' . $license['code'] . ' is no longer revoked.'
        : 'License ' . $license['code'] . ' was not revoked, so nothing to restore there.';
    $parts[] = 'Platform: ' . $platformMessage;
    if ($expired) {
        $parts[] = 'Note: this license has also EXPIRED (' . $license['valid_until'] . ' UTC) - extend it before the device can use it.';
    } elseif ($licenseRestored) {
        $parts[] = 'If the device is showing the activation screen, enter its license key again.';
    }
    jsonResponse([
        'success' => true,
        'code' => $license['code'],
        'license_restored' => $licenseRestored,
        'platform_restored' => $platformRestored,
        'platform_reached' => $platformReached,
        'expired' => $expired,
        'valid_until' => $license['valid_until'],
        'message' => implode(' ', $parts),
    ]);
}

/**
 * Admin action - a renewal payment on an already-activated key. Extends
 * from whichever is later, the key's current valid_until or right now
 * (GREATEST in the UPDATE below) - stacks cleanly onto remaining time
 * if renewed early, but doesn't backdate onto a stale expiry if the
 * customer let it lapse first (they're paying for N more days of use
 * starting now, not N days tacked onto a date that's already passed).
 * The device picks this up on its own - LicenseService.backgroundVerify
 * already re-syncs valid_until from verify()'s response on its normal
 * periodic cycle, no reactivation needed on that end.
 */
if ($action === 'extend' && $method === 'POST') {
    requireAdmin($licenseConfig);
    $body = requestBody();
    $code = strtoupper(trim((string) ($body['code'] ?? '')));
    $extraDays = (int) ($body['extra_days'] ?? 0);
    if ($code === '' || $extraDays < 1) {
        jsonResponse(['success' => false, 'message' => 'code and a positive extra_days are required.'], 422);
    }

    $stmt = $pdo->prepare('SELECT activated_at, valid_until, revoked FROM license_keys WHERE code = ?');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'No license key with that code.'], 404);
    }
    if ($row['activated_at'] === null) {
        jsonResponse(['success' => false, 'message' => 'This key has not been activated yet - nothing to extend.'], 422);
    }
    if ((int) $row['revoked'] === 1) {
        jsonResponse(['success' => false, 'message' => 'This key has been revoked.'], 422);
    }
    if ($row['valid_until'] === null) {
        jsonResponse(['success' => false, 'message' => 'This license never expires - nothing to extend.'], 422);
    }

    $update = $pdo->prepare('UPDATE license_keys SET valid_until = DATE_ADD(GREATEST(valid_until, UTC_TIMESTAMP()), INTERVAL ? DAY) WHERE code = ?');
    $update->execute([$extraDays, $code]);

    $result = $pdo->prepare('SELECT valid_until FROM license_keys WHERE code = ?');
    $result->execute([$code]);
    jsonResponse(['success' => true, 'valid_until' => $result->fetchColumn()]);
}

/**
 * Admin correction tool - replaces an activated license's end date with an
 * exact instant. Unlike `extend`, this can move the date forwards or backwards
 * and can give an end date to a previously non-expiring license. That makes it
 * suitable for fixing an operator mistake, not for recording an ordinary
 * renewal. The app learns the corrected value on its next verify cycle.
 */
if ($action === 'set_expiry' && $method === 'POST') {
    requireAdmin($licenseConfig);
    $body = requestBody();
    $code = strtoupper(trim((string) ($body['code'] ?? '')));
    $rawExpiry = trim((string) ($body['valid_until'] ?? ''));
    if ($code === '' || $rawExpiry === '') {
        jsonResponse(['success' => false, 'message' => 'code and valid_until are required.'], 422);
    }

    // The generator sends an ISO-8601 instant with a timezone. Requiring the
    // timezone avoids silently interpreting an operator's local wall clock as
    // the server's timezone (which may differ on Render or a local install).
    if (strlen($rawExpiry) > 40 || preg_match('/(?:Z|[+-]\d{2}:\d{2})$/i', $rawExpiry) !== 1) {
        jsonResponse(['success' => false, 'message' => 'valid_until must be an ISO-8601 date and time with a timezone.'], 422);
    }
    try {
        $expiry = (new DateTimeImmutable($rawExpiry))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        jsonResponse(['success' => false, 'message' => 'Enter a valid expiry date and time.'], 422);
    }

    $stmt = $pdo->prepare('SELECT activated_at, revoked FROM license_keys WHERE code = ?');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'No license key with that code.'], 404);
    }
    if ($row['activated_at'] === null) {
        jsonResponse(['success' => false, 'message' => 'This key has not been activated yet - it has no license expiry to change.'], 422);
    }
    if ((int) $row['revoked'] === 1) {
        jsonResponse(['success' => false, 'message' => 'This key has been revoked. Unrevoke it before changing its expiry.'], 422);
    }

    $pdo->prepare('UPDATE license_keys SET valid_until = ? WHERE code = ?')->execute([$expiry, $code]);
    jsonResponse(['success' => true, 'valid_until' => $expiry]);
}

/**
 * Admin (owner, 2026-12-19): turns an activated license that has an end date into one that never expires. The other way
 * round - a never-expiring license given an end date - is set_expiry above. A free trial cannot be made a license this
 * way (it would stay a trial, cash sales only): issue a real license instead. The app learns it on its next check and
 * counts as never expiring from then on (its saved end date is cleared).
 */
if ($action === 'set_never_expires' && $method === 'POST') {
    requireAdmin($licenseConfig);
    $body = requestBody();
    $code = strtoupper(trim((string) ($body['code'] ?? '')));
    if ($code === '') {
        jsonResponse(['success' => false, 'message' => 'code is required.'], 422);
    }
    $stmt = $pdo->prepare('SELECT id, activated_at, revoked, valid_until FROM license_keys WHERE code = ?');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'No license key with that code.'], 404);
    }
    if ($row['activated_at'] === null) {
        jsonResponse(['success' => false, 'message' => 'This key has not been activated yet - it has no license expiry to change.'], 422);
    }
    if ((int) $row['revoked'] === 1) {
        jsonResponse(['success' => false, 'message' => 'This key has been revoked. Unrevoke it before changing its expiry.'], 422);
    }
    if (isset(Trials::trialKeyIds($pdo, [(int) $row['id']])[(int) $row['id']])) {
        jsonResponse(['success' => false, 'message' => 'This is a free trial. Issue a real license instead.'], 422);
    }
    if ($row['valid_until'] === null) {
        jsonResponse(['success' => true, 'valid_until' => null, 'never_expires' => true, 'unchanged' => true]);
    }
    $pdo->prepare('UPDATE license_keys SET valid_until = NULL, valid_days = NULL WHERE code = ?')->execute([$code]);
    jsonResponse(['success' => true, 'valid_until' => null, 'never_expires' => true]);
}

/**
 * Public - the app checks this (piggybacking on its existing periodic
 * sync timer, see nexapos_mobile's UpdateService) to see if a newer
 * build exists. No auth: version metadata isn't sensitive, and every
 * installed copy of the app needs to be able to ask this.
 */
if ($action === 'latest_version' && $method === 'GET') {
    try {
        try {
            $stmt = $pdo->query('SELECT version, windows_url, windows_installer_url, android_url, windows_sha256, windows_installer_sha256, android_sha256, windows_legacy_installer_url, windows_legacy_installer_sha256, patch_from_version, android_patch_url, android_patch_sha256, windows_installer_patch_url, windows_installer_patch_sha256, windows_legacy_installer_patch_url, windows_legacy_installer_patch_sha256, patch_applier_url, patch_applier_sha256, release_signature, release_notes, updated_at FROM app_version WHERE id = 1');
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1054) throw $e;
            $stmt = $pdo->query('SELECT version, windows_url, windows_installer_url, android_url, windows_sha256, windows_installer_sha256, android_sha256, windows_legacy_installer_url, windows_legacy_installer_sha256, patch_from_version, android_patch_url, android_patch_sha256, windows_installer_patch_url, windows_installer_patch_sha256, windows_legacy_installer_patch_url, windows_legacy_installer_patch_sha256, patch_applier_url, patch_applier_sha256, release_notes, updated_at FROM app_version WHERE id = 1');
        }
    } catch (\PDOException $e) {
        // Keep existing installs checking for updates while the one-time
        // column migrations are being applied to the live database.
        if (($e->errorInfo[1] ?? null) !== 1054) throw $e;
        try {
            $stmt = $pdo->query('SELECT version, windows_url, windows_installer_url, android_url, windows_sha256, windows_installer_sha256, android_sha256, windows_legacy_installer_url, windows_legacy_installer_sha256, release_notes, updated_at FROM app_version WHERE id = 1');
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1054) throw $e;
            try {
                $stmt = $pdo->query('SELECT version, windows_url, windows_installer_url, android_url, windows_sha256, windows_installer_sha256, android_sha256, release_notes, updated_at FROM app_version WHERE id = 1');
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? null) !== 1054) throw $e;
                $stmt = $pdo->query('SELECT version, windows_url, android_url, windows_sha256, android_sha256, release_notes, updated_at FROM app_version WHERE id = 1');
            }
        }
    }
    $row = $stmt->fetch();
    if (!$row) {
        jsonResponse(['success' => false, 'message' => 'No version has been published yet.'], 404);
    }
    $row['windows_installer_url'] = $row['windows_installer_url'] ?? null;
    $row['release_signature'] = $row['release_signature'] ?? null;
    $row['windows_installer_sha256'] = $row['windows_installer_sha256'] ?? null;
    $row['windows_legacy_installer_url'] = $row['windows_legacy_installer_url'] ?? null;
    $row['windows_legacy_installer_sha256'] = $row['windows_legacy_installer_sha256'] ?? null;
    $row['patch_from_version'] = $row['patch_from_version'] ?? null;
    $row['android_patch_url'] = $row['android_patch_url'] ?? null;
    $row['android_patch_sha256'] = $row['android_patch_sha256'] ?? null;
    $row['windows_installer_patch_url'] = $row['windows_installer_patch_url'] ?? null;
    $row['windows_installer_patch_sha256'] = $row['windows_installer_patch_sha256'] ?? null;
    $row['windows_legacy_installer_patch_url'] = $row['windows_legacy_installer_patch_url'] ?? null;
    $row['windows_legacy_installer_patch_sha256'] = $row['windows_legacy_installer_patch_sha256'] ?? null;
    $row['patch_applier_url'] = $row['patch_applier_url'] ?? null;
    $row['patch_applier_sha256'] = $row['patch_applier_sha256'] ?? null;
    jsonResponse(['success' => true] + $row);
}

/**
 * Admin action - run once per real release, from generator.html's
 * "Publish app update" section, right after the new build's
 * NexaPOS.apk/NexaPOS-Setup.exe are pushed to the download site.
 */
if ($action === 'set_latest_version' && $method === 'POST') {
    requireAdmin($licenseConfig);
    $body = requestBody();
    $version = trim((string) ($body['version'] ?? ''));
    // windows_url/windows_sha256 (the legacy pre-installer ZIP bridge)
    // are no longer collected from generator.html - every real Windows
    // install in the field is installer-aware by now, so the ZIP path
    // is retired. windows_url stays '' going forward; the column itself
    // is left in place (NOT NULL) rather than migrated, since old rows
    // still legitimately have real values in it.
    $windowsUrl = '';
    $windowsInstallerUrl = trim((string) ($body['windows_installer_url'] ?? ''));
    $androidUrl = trim((string) ($body['android_url'] ?? ''));
    $releaseNotes = trim((string) ($body['release_notes'] ?? ''));
    $windowsSha256 = null;
    $windowsInstallerSha256 = strtolower(trim((string) ($body['windows_installer_sha256'] ?? '')));
    $androidSha256 = strtolower(trim((string) ($body['android_sha256'] ?? '')));
    // Optional: the Windows 7/8 edition's installer. Always overwritten by a
    // publish (blank clears it) so a Windows 7/8 PC is never pointed at the
    // legacy installer of an OLDER version - it would install it, still be
    // behind the published version, and be offered the same update forever.
    $legacyInstallerUrl = trim((string) ($body['windows_legacy_installer_url'] ?? ''));
    $legacyInstallerSha256 = strtolower(trim((string) ($body['windows_legacy_installer_sha256'] ?? '')));
    if ($version === '' || $windowsInstallerUrl === '' || $androidUrl === '') {
        jsonResponse(['success' => false, 'message' => 'version, windows_installer_url, and android_url are required.'], 422);
    }
    if (!preg_match('/^https:\/\//i', $windowsInstallerUrl)) {
        jsonResponse(['success' => false, 'message' => 'windows_installer_url must use HTTPS.'], 422);
    }
    if (!preg_match('/^[0-9a-f]{64}$/', $windowsInstallerSha256)) {
        jsonResponse(['success' => false, 'message' => 'windows_installer_sha256 must be a 64-character hex SHA-256.'], 422);
    }
    if ($androidSha256 !== '' && !preg_match('/^[0-9a-f]{64}$/', $androidSha256)) {
        jsonResponse(['success' => false, 'message' => 'android_sha256 must be a 64-character hex SHA-256, or left blank.'], 422);
    }
    if ($legacyInstallerUrl !== '' && !preg_match('/^https:\/\//i', $legacyInstallerUrl)) {
        jsonResponse(['success' => false, 'message' => 'windows_legacy_installer_url must use HTTPS.'], 422);
    }
    if ($legacyInstallerUrl !== '' && !preg_match('/^[0-9a-f]{64}$/', $legacyInstallerSha256)) {
        jsonResponse(['success' => false, 'message' => 'windows_legacy_installer_sha256 must be a 64-character hex SHA-256 when a legacy installer URL is given.'], 422);
    }
    // Optional: a delta/incremental update built FROM patch_from_version -
    // see nexapos_mobile's UpdateService._tryAndroidPatch/_tryWindowsPatch.
    // Every field here is independent (a release can patch one platform but
    // not another) and, like the legacy installer above, always fully
    // overwritten by a publish - a patch left over from an earlier release
    // would claim to be built from a version pairing that no longer matches
    // what's actually being published.
    $patchFromVersion = trim((string) ($body['patch_from_version'] ?? ''));
    if ($patchFromVersion !== '' && $patchFromVersion === $version) {
        jsonResponse(['success' => false, 'message' => 'patch_from_version cannot be the same as the version being published.'], 422);
    }
    $patchPairs = [
        'android_patch' => ['android_patch_url', 'android_patch_sha256'],
        'windows_installer_patch' => ['windows_installer_patch_url', 'windows_installer_patch_sha256'],
        'windows_legacy_installer_patch' => ['windows_legacy_installer_patch_url', 'windows_legacy_installer_patch_sha256'],
        'patch_applier' => ['patch_applier_url', 'patch_applier_sha256'],
    ];
    // The release details signed on the vendor's own PC (release-tools/update-signing):
    // base64 of a 64-byte Ed25519 signature. Stored as given; the APP checks it against
    // the public keys built into it, so this server never needs (or holds) the key.
    $releaseSignature = trim((string) ($body['release_signature'] ?? ''));
    if ($releaseSignature !== '') {
        $raw = base64_decode($releaseSignature, true);
        if ($raw === false || strlen($raw) !== 64) {
            jsonResponse(['success' => false, 'message' => 'release_signature must be the base64 of a 64-byte signature, or left blank.'], 422);
        }
    }
    // A line break inside any signed value would make two different releases read the
    // same once joined into the signed text.
    foreach (['version', 'windows_installer_url', 'android_url', 'windows_legacy_installer_url', 'patch_from_version',
        'android_patch_url', 'windows_installer_patch_url', 'windows_legacy_installer_patch_url', 'patch_applier_url'] as $field) {
        if (preg_match('/[\x00-\x1F\x7F]/', (string) ($body[$field] ?? '')) === 1) {
            jsonResponse(['success' => false, 'message' => "$field must not contain line breaks or control characters."], 422);
        }
    }
    $patchValues = [];
    foreach ($patchPairs as $label => [$urlField, $shaField]) {
        $url = trim((string) ($body[$urlField] ?? ''));
        $sha256 = strtolower(trim((string) ($body[$shaField] ?? '')));
        if ($url !== '' && !preg_match('/^https:\/\//i', $url)) {
            jsonResponse(['success' => false, 'message' => "$urlField must use HTTPS."], 422);
        }
        if ($url !== '' && !preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            jsonResponse(['success' => false, 'message' => "$shaField must be a 64-character hex SHA-256 when $urlField is given."], 422);
        }
        $patchValues[$urlField] = $url !== '' ? $url : null;
        $patchValues[$shaField] = $url !== '' ? $sha256 : null;
    }
    try {
        $upsert = $pdo->prepare('
            INSERT INTO app_version (id, version, windows_url, windows_installer_url, android_url, windows_sha256, windows_installer_sha256, android_sha256, windows_legacy_installer_url, windows_legacy_installer_sha256, patch_from_version, android_patch_url, android_patch_sha256, windows_installer_patch_url, windows_installer_patch_sha256, windows_legacy_installer_patch_url, windows_legacy_installer_patch_sha256, patch_applier_url, patch_applier_sha256, release_signature, release_notes)
            VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE version = VALUES(version), windows_url = VALUES(windows_url),
                windows_installer_url = VALUES(windows_installer_url), android_url = VALUES(android_url),
                windows_sha256 = VALUES(windows_sha256), windows_installer_sha256 = VALUES(windows_installer_sha256),
                android_sha256 = VALUES(android_sha256),
                windows_legacy_installer_url = VALUES(windows_legacy_installer_url),
                windows_legacy_installer_sha256 = VALUES(windows_legacy_installer_sha256),
                patch_from_version = VALUES(patch_from_version),
                android_patch_url = VALUES(android_patch_url), android_patch_sha256 = VALUES(android_patch_sha256),
                windows_installer_patch_url = VALUES(windows_installer_patch_url),
                windows_installer_patch_sha256 = VALUES(windows_installer_patch_sha256),
                windows_legacy_installer_patch_url = VALUES(windows_legacy_installer_patch_url),
                windows_legacy_installer_patch_sha256 = VALUES(windows_legacy_installer_patch_sha256),
                patch_applier_url = VALUES(patch_applier_url), patch_applier_sha256 = VALUES(patch_applier_sha256),
                release_signature = VALUES(release_signature),
                release_notes = VALUES(release_notes)
        ');
        $upsert->execute([
            $version,
            $windowsUrl,
            $windowsInstallerUrl,
            $androidUrl,
            $windowsSha256,
            $windowsInstallerSha256,
            $androidSha256 !== '' ? $androidSha256 : null,
            $legacyInstallerUrl !== '' ? $legacyInstallerUrl : null,
            $legacyInstallerUrl !== '' ? $legacyInstallerSha256 : null,
            $patchFromVersion !== '' ? $patchFromVersion : null,
            $patchValues['android_patch_url'],
            $patchValues['android_patch_sha256'],
            $patchValues['windows_installer_patch_url'],
            $patchValues['windows_installer_patch_sha256'],
            $patchValues['windows_legacy_installer_patch_url'],
            $patchValues['windows_legacy_installer_patch_sha256'],
            $patchValues['patch_applier_url'],
            $patchValues['patch_applier_sha256'],
            $releaseSignature !== '' ? $releaseSignature : null,
            $releaseNotes !== '' ? $releaseNotes : null,
        ]);
    } catch (\PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1054) throw $e;
        // The installer columns are now always populated (required
        // above, since the ZIP path is retired) - unlike before, there's
        // no reduced-column fallback insert left that could ever
        // succeed without them, so a pre-migration database is a hard
        // stop here rather than a silently degraded publish.
        jsonResponse(['success' => false, 'message' => 'The database needs the Windows installer migration before this release can be published. Apply sql/migrations/20260906_002_app_version_installer.sql, then try again.'], 503);
    }
    jsonResponse(['success' => true]);
}

/**
 * Selling licenses from the activation screen (see app/Services/Purchases.php for
 * the whole flow and why each step is decided on this side). `plans` is public and
 * read-only; `checkout_start` and `checkout_status` are called by the app with the
 * device's own id; `paystack_webhook` is Paystack's, authenticated by its signature;
 * `list_purchases` is the vendor's, behind the admin secret.
 */
function purchasesService(PDO $pdo, array $licenseConfig): Purchases
{
    return new Purchases($pdo, $licenseConfig, new Paystack($licenseConfig));
}

/**
 * The caller's address, for rate limiting only: the socket's own address. No proxy
 * fronts this host (it was Cloudflare on the old hosting; on NameCrane clients
 * connect straight to it), so a CF-Connecting-IP or X-Forwarded-For header is just
 * text the caller chose - trusting it let anyone get round every per-address limit
 * by sending a different made-up address each time.
 */
function callerIp(): string
{
    return trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
}

/**
 * The vendor's plans: what is for sale, its price and how long it lasts (see
 * Services/Plans.php). All behind the admin secret; the public list is `plans`.
 */
if ($action === 'list_plans' && $method === 'GET') {
    requireAdmin($licenseConfig);
    jsonResponse(['success' => true, 'plans' => (new Plans($pdo, $licenseConfig))->all(), 'max_plans' => Plans::MAX_PLANS]);
}

if ($action === 'save_plan' && $method === 'POST') {
    requireAdmin($licenseConfig);
    [$payload, $status] = (new Plans($pdo, $licenseConfig))->save(requestBody());
    jsonResponse($payload, $status);
}

if ($action === 'delete_plan' && $method === 'POST') {
    requireAdmin($licenseConfig);
    [$payload, $status] = (new Plans($pdo, $licenseConfig))->delete((string) (requestBody()['id'] ?? ''));
    jsonResponse($payload, $status);
}

if ($action === 'plans' && $method === 'GET') {
    // ?v=2: the app understands `days` and `test` on a plan (see Purchases::plans).
    [$payload, $status] = purchasesService($pdo, $licenseConfig)->plans(($_GET['v'] ?? '') === '2');
    jsonResponse($payload, $status);
}

/*
 * "Confirm your email" before paying (app 2.1.8+): checkout_email_code emails a 4-digit
 * code to the receipt address, checkout_email_verify checks what the customer typed.
 * Both are the customer's own, like checkout_start: no admin secret.
 */
if ($action === 'checkout_email_code' && $method === 'POST') {
    [$payload, $status] = (new EmailCheck($pdo, $licenseConfig))->send(requestBody(), callerIp());
    jsonResponse($payload, $status);
}

if ($action === 'checkout_email_verify' && $method === 'POST') {
    [$payload, $status] = (new EmailCheck($pdo, $licenseConfig))->verify(requestBody());
    jsonResponse($payload, $status);
}

if ($action === 'checkout_start' && $method === 'POST') {
    [$payload, $status] = purchasesService($pdo, $licenseConfig)->start(requestBody(), callerIp());
    jsonResponse($payload, $status);
}

if ($action === 'checkout_status' && ($method === 'POST' || $method === 'GET')) {
    [$payload, $status] = purchasesService($pdo, $licenseConfig)->status($method === 'POST' ? requestBody() : $_GET);
    jsonResponse($payload, $status);
}

if ($action === 'paystack_webhook' && $method === 'POST') {
    // A shop payment (nxs-...): the same signature check, then the shop records it.
    $rawWebhook = (string) file_get_contents('php://input');
    $webhookEvent = json_decode($rawWebhook, true);
    if (is_array($webhookEvent) && preg_match('/^nxs-[0-9a-f]{20}$/', (string) ($webhookEvent['data']['reference'] ?? '')) === 1) {
        $paystackForShop = new Paystack($licenseConfig);
        if (!$paystackForShop->validSignature($rawWebhook, headerValue('X-Paystack-Signature'))) {
            jsonResponse(['success' => false, 'message' => 'Bad signature.'], 401);
        }
        (new Store($pdo, $licenseConfig, $paystackForShop, new Daraja($licenseConfig)))->webhookEvent($webhookEvent);
        jsonResponse(['success' => true]);
    }
    // The raw body, exactly as sent: the signature is over these bytes, not over
    // whatever json_decode makes of them.
    [$payload, $status] = purchasesService($pdo, $licenseConfig)->webhook(
        (string) file_get_contents('php://input'),
        headerValue('X-Paystack-Signature')
    );
    jsonResponse($payload, $status);
}

// Where Paystack sends the customer's browser after the payment page. A page for
// a person, not an API answer - and deliberately not claiming success: the app is
// the one that finds out (it is polling), and a cancelled payment lands here too.
if ($action === 'payment_done' && $method === 'GET') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $returnTarget = strtolower(trim((string) ($_GET['return'] ?? 'generic')));

    // Browser purchases deliberately use the same tab (popup blockers cannot
    // interfere), so send that tab straight back to the fixed NexaPOS web POS.
    // Never reflect a client-supplied arbitrary URL here.
    if ($returnTarget === 'web') {
        $webPos = trim((string) ($licenseConfig['web_pos_url'] ?? 'https://nexapos.cc/app/'));
        if (!preg_match('#^https://nexapos\.cc/app/?$#i', $webPos)) {
            $webPos = 'https://nexapos.cc/app/';
        }
        header('Location: ' . rtrim($webPos, '/') . '/?payment_return=1', true, 302);
        exit;
    }

    header('Content-Type: text/html; charset=utf-8');
    $nativeScript = $returnTarget === 'native'
        ? '<script>setTimeout(function(){location.replace("nexapos://checkout-return");},80);</script>'
        : '';
    $nativeButton = $returnTarget === 'native'
        ? '<p style="margin:18px 0 0;"><a href="nexapos://checkout-return" style="display:inline-block;background:#4f46e5;color:#fff;text-decoration:none;padding:11px 18px;border-radius:9px;font-weight:600;">Return to NexaPOS</a></p>'
        : '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>NexaPOS</title>' . $nativeScript . '</head><body style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;background:#f7f7fb;color:#14141f;margin:0;display:flex;min-height:100vh;align-items:center;justify-content:center;">'
        . '<div style="max-width:420px;margin:24px;background:#fff;border-radius:12px;padding:32px 24px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,.08);">'
        . '<div style="width:44px;height:44px;background:#4f46e5;border-radius:12px;color:#fff;font-size:20px;font-weight:700;line-height:44px;margin:0 auto 14px;">N</div>'
        . '<h1 style="font-size:20px;margin:0 0 10px;">Returning to NexaPOS</h1>'
        . '<p style="color:#55556b;font-size:15px;line-height:1.5;margin:0;">NexaPOS checks your payment automatically and activates as soon as it is confirmed.</p>'
        . $nativeButton . '</div></body></html>';
    exit;
}

if ($action === 'list_purchases' && $method === 'GET') {
    requireAdmin($licenseConfig);
    jsonResponse(['success' => true, 'purchases' => purchasesService($pdo, $licenseConfig)->recent()]);
}

/**
 * Getting a license onto a new device after a reinstall (see app/Services/Recovery.php).
 * restore_start / restore_confirm are the customer's own (proved by an emailed
 * code); find_license / transfer_license are the vendor's, behind the admin secret.
 */
function recoveryService(PDO $pdo, array $licenseConfig): Recovery
{
    return new Recovery($pdo, $licenseConfig, purchasesService($pdo, $licenseConfig));
}

if ($action === 'restore_start' && $method === 'POST') {
    [$payload, $status] = recoveryService($pdo, $licenseConfig)->restoreStart(requestBody(), callerIp());
    jsonResponse($payload, $status);
}

if ($action === 'restore_confirm' && $method === 'POST') {
    [$payload, $status] = recoveryService($pdo, $licenseConfig)->restoreConfirm(requestBody(), callerIp());
    jsonResponse($payload, $status);
}

if ($action === 'find_license' && ($method === 'POST' || $method === 'GET')) {
    requireAdmin($licenseConfig);
    $query = (string) ($method === 'POST' ? (requestBody()['query'] ?? '') : ($_GET['query'] ?? ''));
    [$payload, $status] = recoveryService($pdo, $licenseConfig)->find($query);
    jsonResponse($payload, $status);
}

if ($action === 'transfer_license' && $method === 'POST') {
    requireAdmin($licenseConfig);
    [$payload, $status] = recoveryService($pdo, $licenseConfig)->transfer(requestBody(), callerIp());
    jsonResponse($payload, $status);
}

/**
 * The nexapos.cc shop (Services/Store.php). The shop window and photos are public; a customer's own actions carry
 * "Authorization: Bearer <token>" from store_sign_in; the owner's actions (store_admin_*) need the admin secret.
 */
if (str_starts_with($action, 'store_')) {
    $store = new Store($pdo, $licenseConfig, new Paystack($licenseConfig), new Daraja($licenseConfig));
    $body = $method === 'POST' ? requestBody() : [];

    if (($action === 'store_image' || $action === 'store_admin_image' || $action === 'store_order_image') && $method === 'GET') {
        $owner = $action === 'store_admin_image';
        if ($owner) {
            requireAdmin($licenseConfig);
        }
        if ($action === 'store_order_image') {
            // (2026-12-21) a photo of an item in the customer's own order (a sale recorded with photos): theirs only
            $customer = $store->customerFor(headerValue('Authorization'));
            if ($customer === null) {
                jsonResponse(['success' => false, 'signed_out' => true, 'message' => 'Sign in again.'], 401);
            }
            $owner = true;   // never kept by anyone in between
            $image = $store->orderImage($customer, (int) ($_GET['id'] ?? 0));
        } else {
            // s=t: the small copy for cards and thumbnails (2026-12-21)
            $image = $store->image((int) ($_GET['id'] ?? 0), $owner, ($_GET['s'] ?? '') === 't');
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if ($image === null) {
            http_response_code(404);
            header('Cache-Control: no-store');
            header('Content-Type: text/plain');
            echo 'Not found';
            exit;
        }
        // a photo never changes under its id: the owner's photos are kept by browsers for a year; a customer's review photo
        // for an hour (a review the owner hides takes its photos away soon); one seen through the admin key is never kept
        // by anyone in between. Never run as anything but a picture.
        header_remove('Access-Control-Allow-Methods');
        header('Content-Type: ' . $image['mime']);
        header($owner ? 'Cache-Control: private, no-store' : ($image['customer'] ? 'Cache-Control: public, max-age=3600' : 'Cache-Control: public, max-age=31536000, immutable'));
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Content-Length: ' . strlen($image['bytes']));
        echo $image['bytes'];
        exit;
    }
    // Safaricom's notice that an M-Pesa PIN prompt ended (Daraja); the key in the address says it is ours to read
    if ($action === 'store_pay_notice' && $method === 'POST') {
        [$payload, $status] = $store->payNotice((string) ($_GET['k'] ?? ''), (string) file_get_contents('php://input'));
        jsonResponse($payload, $status);
    }
    if ($action === 'store_products' && $method === 'GET') {
        [$payload, $status] = $store->products();
        jsonResponse($payload, $status, 30);
    }
    // (owner 2026-12-28) what a receipt's QR code opens: is it a real receipt, and what does it say
    if ($action === 'store_receipt_check' && $method === 'GET') {
        [$payload, $status] = $store->receiptCheck($_GET['r'] ?? null, $_GET['c'] ?? null);
        jsonResponse($payload, $status);
    }
    if ($action === 'store_product' && $method === 'GET') {
        [$payload, $status] = $store->product((int) ($_GET['id'] ?? 0));
        jsonResponse($payload, $status, 30);
    }
    if ($action === 'store_sign_in_code' && $method === 'POST') {
        [$payload, $status] = $store->signInCode($body, callerIp());
        jsonResponse($payload, $status);
    }
    if ($action === 'store_sign_in' && $method === 'POST') {
        [$payload, $status] = $store->signIn($body);
        jsonResponse($payload, $status);
    }
    if ($action === 'store_sign_in_password' && $method === 'POST') {
        [$payload, $status] = $store->signInPassword($body, callerIp());
        jsonResponse($payload, $status);
    }
    if ($action === 'store_reset_password' && $method === 'POST') {
        [$payload, $status] = $store->resetPassword($body);
        jsonResponse($payload, $status);
    }
    if ($action === 'store_sign_out' && $method === 'POST') {
        [$payload, $status] = $store->signOut(headerValue('Authorization'));
        jsonResponse($payload, $status);
    }

    $customerActions = [
        'store_me' => 'GET', 'store_update_me' => 'POST', 'store_place_order' => 'POST', 'store_my_orders' => 'GET',
        'store_pay_order' => 'POST', 'store_check_order' => 'POST', 'store_cancel_order' => 'POST',
        'store_save_review' => 'POST', 'store_delete_review' => 'POST', 'store_pay_mpesa' => 'POST',
        'store_upload_review_image' => 'POST', 'store_mpesa_prompt' => 'POST', 'store_order_qr' => 'POST',
        'store_change_password' => 'POST', 'store_totp_begin' => 'POST', 'store_totp_enable' => 'POST', 'store_totp_disable' => 'POST',
        'store_backup_codes' => 'POST', 'store_sign_out_others' => 'POST', 'store_my_coupons' => 'GET', 'store_check_coupon' => 'POST',
        'store_agreement' => 'GET', 'store_sign_agreement' => 'POST',
    ];
    if (isset($customerActions[$action]) && $customerActions[$action] === $method) {
        $customer = $store->customerFor(headerValue('Authorization'));
        if ($customer === null) {
            jsonResponse(['success' => false, 'signed_out' => true, 'message' => 'Sign in again.'], 401);
        }
        [$payload, $status] = match ($action) {
            'store_me' => $store->me($customer),
            'store_update_me' => $store->updateMe($customer, $body),
            'store_place_order' => $store->placeOrder($customer, $body, callerIp()),
            'store_my_orders' => $store->myOrders($customer),
            'store_pay_order' => $store->payOrder($customer, $body),
            'store_check_order' => $store->checkOrder($customer, $body),
            'store_cancel_order' => $store->cancelOrder($customer, $body),
            'store_save_review' => $store->saveReview($customer, $body),
            'store_delete_review' => $store->deleteMyReview($customer, $body),
            'store_pay_mpesa' => $store->payWithMpesa($customer, $body),
            'store_my_coupons' => $store->myCoupons($customer),
            'store_check_coupon' => $store->checkCoupon($customer, $body),
            'store_upload_review_image' => $store->uploadReviewImage($customer, $body),
            'store_mpesa_prompt' => $store->promptOrder($customer, $body),
            'store_order_qr' => $store->orderQr($customer, $body),
            'store_change_password' => $store->changePassword($customer, $body, headerValue('Authorization')),
            'store_totp_begin' => $store->totpBegin($customer),
            'store_totp_enable' => $store->totpEnable($customer, $body, headerValue('Authorization')),
            'store_totp_disable' => $store->totpDisable($customer, $body),
            'store_backup_codes' => $store->newBackupCodes($customer, $body),
            'store_sign_out_others' => $store->signOutOthers($customer, headerValue('Authorization')),
            // (owner 2026-12-28) the sale and delivery agreement, signed on the website
            'store_agreement' => $store->agreement($customer, $_GET['number'] ?? null),
            'store_sign_agreement' => $store->signAgreement($customer, $body, callerIp(), (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
        };
        jsonResponse($payload, $status);
    }

    $adminActions = [
        'store_admin_overview' => 'GET', 'store_admin_orders' => 'GET', 'store_admin_update_order' => 'POST',
        'store_admin_products' => 'GET', 'store_admin_save_product' => 'POST', 'store_admin_delete_product' => 'POST',
        'store_admin_upload_image' => 'POST', 'store_admin_reviews' => 'GET', 'store_admin_review' => 'POST',
        'store_admin_customers' => 'GET', 'store_admin_mpesa_settings' => 'GET', 'store_admin_save_mpesa_settings' => 'POST',
        'store_admin_check_mpesa' => 'POST', 'store_admin_use_mpesa' => 'POST', 'store_admin_record_past_sale' => 'POST',
        'store_admin_save_daraja' => 'POST', 'store_admin_daraja_test' => 'POST', 'store_admin_daraja_test_check' => 'POST', 'store_admin_link_order' => 'POST', 'store_admin_delete_recorded_sale' => 'POST', 'store_admin_resend_review' => 'POST', 'store_admin_review_requests' => 'GET',
        'store_admin_till_phones' => 'GET', 'store_admin_add_till_phone' => 'POST', 'store_admin_remove_till_phone' => 'POST',
        'store_admin_daraja_qr_test' => 'POST', 'store_admin_delivery_fees' => 'GET', 'store_admin_save_delivery_fees' => 'POST',
        'store_admin_coupons' => 'GET', 'store_admin_send_coupon' => 'POST', 'store_admin_delete_coupon' => 'POST',
        'store_admin_signature' => 'GET', 'store_admin_save_signature' => 'POST', 'store_admin_agreement' => 'GET',
        'store_admin_send_invoice' => 'POST', 'store_admin_record_payment' => 'POST',
    ];
    if (isset($adminActions[$action]) && $adminActions[$action] === $method) {
        requireAdmin($licenseConfig);
        [$payload, $status] = match ($action) {
            'store_admin_overview' => $store->adminOverview(),
            'store_admin_orders' => $store->adminOrders($_GET),
            'store_admin_update_order' => $store->adminUpdateOrder($body),
            'store_admin_products' => $store->adminProducts(),
            'store_admin_save_product' => $store->adminSaveProduct($body),
            'store_admin_delete_product' => $store->adminDeleteProduct($body),
            'store_admin_upload_image' => $store->adminUploadImage($body),
            'store_admin_reviews' => $store->adminReviews(),
            'store_admin_review' => $store->adminReview($body),
            'store_admin_customers' => $store->adminCustomers(),
            'store_admin_mpesa_settings' => $store->adminMpesaSettings(),
            'store_admin_save_mpesa_settings' => $store->adminSaveMpesaSettings($body),
            'store_admin_check_mpesa' => $store->adminCheckMpesa(),
            'store_admin_use_mpesa' => $store->adminUseMpesa($body),
            'store_admin_record_past_sale' => $store->adminRecordPastSale($body),
            'store_admin_send_invoice' => $store->adminSendInvoice($body),
            'store_admin_record_payment' => $store->adminRecordPayment($body),
            'store_admin_save_daraja' => $store->adminSaveDaraja($body),
            'store_admin_daraja_test' => $store->adminDarajaTest($body),
            'store_admin_daraja_test_check' => $store->adminDarajaTestCheck($body),
            'store_admin_link_order' => $store->adminLinkOrder($body),
            'store_admin_delete_recorded_sale' => $store->adminDeleteRecordedSale($body),
            'store_admin_resend_review' => $store->adminResendReview($body),
            'store_admin_review_requests' => $store->adminReviewRequests(),
            'store_admin_till_phones' => $store->adminTillPhones($_GET),
            'store_admin_add_till_phone' => $store->adminAddTillPhone($body),
            'store_admin_remove_till_phone' => $store->adminRemoveTillPhone($body),
            'store_admin_daraja_qr_test' => $store->adminDarajaQrTest($body),
            'store_admin_delivery_fees' => $store->adminDeliveryFees(),
            'store_admin_save_delivery_fees' => $store->adminSaveDeliveryFees($body),
            'store_admin_coupons' => $store->adminCoupons(),
            'store_admin_send_coupon' => $store->adminSendCoupon($body),
            'store_admin_delete_coupon' => $store->adminDeleteCoupon($body),
            'store_admin_signature' => $store->adminSignature(),
            'store_admin_save_signature' => $store->adminSaveSignature($body),
            'store_admin_agreement' => $store->adminAgreement($_GET['number'] ?? null),
        };
        jsonResponse($payload, $status);
    }
}

jsonResponse(['success' => false, 'message' => 'Unknown action.'], 404);
