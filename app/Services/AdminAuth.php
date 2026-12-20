<?php

declare(strict_types=1);

namespace License\Services;

use PDO;

/**
 * Signing in to the admin pages (dashboard, generator, shop admin): email + password + a 6-digit code from an
 * authenticator app, or one of 10 one-time backup codes. (Owner's request 2026-12-19/20: "Replace secret everywhere",
 * "Authenticator app".)
 *
 * The admin secret is never typed into a browser again once an account exists: it only proves the owner while the
 * first account is set up (or a new one after a reset), and stays for servers calling servers (the sync server's
 * license_status). The session is an HttpOnly cookie the pages cannot read; every request also carries the
 * X-NexaPOS-Admin header, which a page on another site cannot add (the licence server's CORS answer does not allow it),
 * so no other page can act as the owner.
 *
 * Lost the phone: sign in with a backup code, then Security > "Move to a new phone". Lost everything: create the file
 * config/admin-reset.flag on the server (hosting access needed) - then the setup runs again with the admin secret and
 * replaces the old sign-in.
 */
final class AdminAuth
{
    public const COOKIE_SECURE = '__Host-nxadmin';
    public const COOKIE_PLAIN = 'nxadmin'; // plain http (local tests only)
    public const IDLE_SECONDS = 7200;      // signed out after 2 hours without using the pages...
    public const MAX_SECONDS = 43200;      // ...or 12 hours at most ("keep me signed in": 12 hours however idle)
    public const FAILS_BEFORE_LOCK = 5;    // right password, wrong code, this many times: the account waits 15 minutes
    public const LOCK_SECONDS = 900;
    public const IP_TRIES = 20;            // wrong tries from one address in 15 minutes
    public const BACKUP_CODES = 10;
    private const SETUP_MINUTES = 30;
    private const ISSUER = 'NexaPOS admin';
    // a real bcrypt hash of a random throw-away password: an unknown email takes as long as a known one
    private const DUMMY_HASH = '$2y$10$HInSqEmXWvXcWpJlDL4.zuyrEwm0LOPvjyhWVYhiJjcjP2SDG8vEu';

    private ?bool $exists = null;

    public function __construct(private PDO $pdo, private array $config, private string $resetFlag)
    {
    }

    public function ensureTables(): void
    {
        foreach ([
            'CREATE TABLE IF NOT EXISTS admin_users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(190) NOT NULL UNIQUE,
                password_hash VARCHAR(255) NOT NULL,
                totp_secret VARCHAR(64) NOT NULL,
                totp_pending VARCHAR(64) NULL,
                totp_pending_at DATETIME NULL,
                last_totp_step BIGINT NOT NULL DEFAULT 0,
                failed_count INT NOT NULL DEFAULT 0,
                locked_until DATETIME NULL,
                created_at DATETIME NOT NULL,
                last_login_at DATETIME NULL
            )',
            'CREATE TABLE IF NOT EXISTS admin_setup (
                id TINYINT PRIMARY KEY,
                email VARCHAR(190) NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                totp_secret VARCHAR(64) NOT NULL,
                created_at DATETIME NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS admin_backup_codes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                code_hash CHAR(64) NOT NULL,
                used_at DATETIME NULL,
                INDEX (user_id)
            )',
            'CREATE TABLE IF NOT EXISTS admin_sessions (
                token_hash CHAR(64) PRIMARY KEY,
                user_id INT NOT NULL,
                keep_signed_in TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                last_seen_at DATETIME NOT NULL,
                ip VARCHAR(45) NOT NULL DEFAULT \'\',
                agent VARCHAR(200) NOT NULL DEFAULT \'\',
                INDEX (user_id)
            )',
            'CREATE TABLE IF NOT EXISTS admin_attempts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                ip VARCHAR(45) NOT NULL,
                kind VARCHAR(10) NOT NULL,
                created_at DATETIME NOT NULL,
                INDEX (ip, kind, created_at)
            )',
        ] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /** Whether an admin account exists (then the admin secret no longer works in a browser). */
    public function accountsExist(): bool
    {
        if ($this->exists === null) {
            try {
                $this->exists = (bool) $this->pdo->query('SELECT 1 FROM admin_users LIMIT 1')->fetchColumn();
            } catch (\Throwable $e) {
                $this->exists = false; // the table is made with the first setup
            }
        }
        return $this->exists;
    }

    public function resetAllowed(): bool
    {
        return is_file($this->resetFlag);
    }

    /** What the sign-in box shows. */
    public function status(string $token): array
    {
        $user = $this->sessionUser($token);
        return [['success' => true, 'signed_in' => $user !== null, 'email' => $user['email'] ?? null,
            'setup_needed' => !$this->accountsExist() || $this->resetAllowed(), 'reset' => $this->accountsExist() && $this->resetAllowed(),
            'keep' => $user !== null && (int) $user['keep_signed_in'] === 1,
            'backup_codes_left' => $user !== null ? $this->codesLeft((int) $user['id']) : null], 200];
    }

    // ---- setting up the first account (or a new one after a reset) ---------------------------------------------------
    /** Step 1: the admin secret (one last time), email and password. Answers the authenticator key. */
    public function setupBegin(array $body, string $ip): array
    {
        $this->ensureTables();
        if (($stop = $this->setupGuard($body, $ip)) !== null) {
            return $stop;
        }
        $email = strtolower(trim(is_string($body['email'] ?? null) ? $body['email'] : ''));
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        if (strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::fail('Enter your email address.');
        }
        if (($problem = self::passwordProblem($password, $email)) !== null) {
            return self::fail($problem);
        }
        $secret = Totp::newSecret();
        $this->pdo->exec('DELETE FROM admin_setup');
        $this->pdo->prepare('INSERT INTO admin_setup (id, email, password_hash, totp_secret, created_at) VALUES (1, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$email, password_hash($password, PASSWORD_DEFAULT), $secret]);
        return [['success' => true, 'key' => $secret, 'key_words' => Totp::words($secret), 'uri' => Totp::uri(self::ISSUER, $email, $secret)], 200];
    }

    /** Step 2: a code from the authenticator proves it is set up. Answers the backup codes and signs in. */
    public function setupConfirm(array $body, string $ip, string $agent): array
    {
        $this->ensureTables();
        if (($stop = $this->setupGuard($body, $ip)) !== null) {
            return $stop;
        }
        $row = $this->pdo->query('SELECT * FROM admin_setup WHERE id = 1 AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::SETUP_MINUTES . ' MINUTE)')->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return self::fail('Start the setup again (it was not finished within ' . self::SETUP_MINUTES . ' minutes).');
        }
        $step = Totp::step((string) $row['totp_secret'], is_string($body['code'] ?? null) ? $body['code'] : '', 0);
        if ($step === null) {
            $this->attempt($ip, 'setup');
            return self::fail('That code is not right. Check the time on your phone is set automatically, then type the code shown now.');
        }
        $reset = $this->accountsExist();
        $codes = Totp::backupCodes(self::BACKUP_CODES);
        $this->pdo->beginTransaction();
        try {
            if ($reset) {
                $this->pdo->exec('DELETE FROM admin_sessions');
                $this->pdo->exec('DELETE FROM admin_backup_codes');
                $this->pdo->exec('DELETE FROM admin_users');
            }
            $this->pdo->prepare('INSERT INTO admin_users (email, password_hash, totp_secret, last_totp_step, created_at, last_login_at) VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())')
                ->execute([$row['email'], $row['password_hash'], $row['totp_secret'], $step]);
            $userId = (int) $this->pdo->lastInsertId();
            $this->storeCodes($userId, $codes);
            $this->pdo->exec('DELETE FROM admin_setup');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $this->exists = true;
        $flagRemoved = false;
        if ($this->resetAllowed()) {
            $flagRemoved = @unlink($this->resetFlag);
        }
        $this->notify((string) $row['email'], ($reset ? 'NexaPOS admin sign-in was reset' : 'NexaPOS admin sign-in was set up'),
            'The sign-in for the NexaPOS admin pages was ' . ($reset ? 'reset' : 'set up') . ' for ' . $row['email'] . ".\nFrom: $ip\nBrowser: $agent\n\n"
            . "From now on the admin pages need your email, password and the code from your authenticator app; the admin secret no longer works in a browser.\n"
            . 'If this was not you, create config/admin-reset.flag on the server at once and set it up again.');
        $token = $this->startSession($userId, false, $ip, $agent);
        return [['success' => true, 'backup_codes' => $codes, 'email' => (string) $row['email'], 'token' => $token,
            'reset_flag_left' => $this->resetAllowed() && !$flagRemoved], 200];
    }

    /** Setup only while no account exists (or after a reset on the server), only with the admin secret, not guessed. */
    private function setupGuard(array $body, string $ip): ?array
    {
        if ($this->accountsExist() && !$this->resetAllowed()) {
            return self::fail('The admin sign-in is already set up. Sign in with your email, password and code.', 403);
        }
        if ($this->tries($ip, 'setup') >= 10) {
            return self::fail('Too many tries. Wait 15 minutes.', 429);
        }
        $expected = (string) ($this->config['admin_secret'] ?? '');
        if ($expected === '' || !is_string($body['admin_secret'] ?? null) || !hash_equals($expected, trim($body['admin_secret']))) {
            $this->attempt($ip, 'setup');
            return self::fail('That admin secret is not right.', 401);
        }
        return null;
    }

    // ---- signing in -------------------------------------------------------------------------------------------------
    public function signIn(array $body, string $ip, string $agent): array
    {
        if (!$this->accountsExist()) {
            return self::fail('Set up the admin sign-in first.', 409);
        }
        if ($this->tries($ip, 'signin') >= self::IP_TRIES) {
            return self::fail('Too many wrong tries from this connection. Wait 15 minutes.', 429);
        }
        foreach (['email', 'password', 'code'] as $field) {
            if (!is_string($body[$field] ?? null) || strlen($body[$field]) > 300) {
                return self::fail('Enter your email, password and code.');
            }
        }
        $wrong = self::fail('The email, password or code is wrong.', 401);
        $find = $this->pdo->prepare('SELECT * FROM admin_users WHERE email = ?');
        $find->execute([strtolower(trim($body['email']))]);
        $user = $find->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            password_verify($body['password'], self::DUMMY_HASH); // same time as a real check
            $this->attempt($ip, 'signin');
            return $wrong;
        }
        if (!password_verify($body['password'], (string) $user['password_hash'])) {
            // a wrong password never locks the account (anyone could lock the owner out by guessing); the address limit applies
            $this->attempt($ip, 'signin');
            return $wrong;
        }
        if ($user['locked_until'] !== null && strtotime($user['locked_until'] . ' UTC') > time()) {
            $this->attempt($ip, 'signin');
            return self::fail('Too many wrong codes for this account. Wait 15 minutes, then try again.', 429);
        }
        $code = $body['code'];
        $step = null;
        $backupId = null;
        if (Totp::looksLikeBackup($code)) {
            $backupId = $this->backupCodeId((int) $user['id'], $code);
        } else {
            $step = Totp::step((string) $user['totp_secret'], $code, (int) $user['last_totp_step']);
        }
        if ($step === null && $backupId === null) {
            // the password was right: whoever this is knows it - count, lock after a few, tell the owner
            $fails = (int) $user['failed_count'] + 1;
            if ($fails >= self::FAILS_BEFORE_LOCK) {
                $this->pdo->prepare('UPDATE admin_users SET failed_count = 0, locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . self::LOCK_SECONDS . ' SECOND) WHERE id = ?')->execute([$user['id']]);
                $this->notify((string) $user['email'], 'NexaPOS admin: your password was used with wrong codes',
                    'Someone typed your RIGHT admin password with a wrong authenticator code ' . self::FAILS_BEFORE_LOCK . " times, so signing in is locked for 15 minutes.\nFrom: $ip\nBrowser: $agent\n\n"
                    . 'If this was not you, your password is known to someone: sign in and change it (Security > Change password).');
            } else {
                $this->pdo->prepare('UPDATE admin_users SET failed_count = ? WHERE id = ?')->execute([$fails, $user['id']]);
            }
            $this->attempt($ip, 'signin');
            return $wrong;
        }
        if ($backupId !== null) {
            $use = $this->pdo->prepare('UPDATE admin_backup_codes SET used_at = UTC_TIMESTAMP() WHERE id = ? AND used_at IS NULL');
            $use->execute([$backupId]);
            if ($use->rowCount() !== 1) {
                return $wrong; // used at the same moment by another sign-in
            }
        }
        if ($step !== null) {
            // a code is used once: the same code typed again (or seen over a shoulder) does not sign in a second time
            $mark = $this->pdo->prepare('UPDATE admin_users SET last_totp_step = ? WHERE id = ? AND last_totp_step < ?');
            $mark->execute([$step, $user['id'], $step]);
            if ($mark->rowCount() !== 1) {
                return $wrong;
            }
        }
        $this->pdo->prepare('UPDATE admin_users SET failed_count = 0, locked_until = NULL, last_login_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$user['id']]);
        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $this->pdo->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?')->execute([password_hash($body['password'], PASSWORD_DEFAULT), $user['id']]);
        }
        $keep = ($body['keep'] ?? false) === true;
        $token = $this->startSession((int) $user['id'], $keep, $ip, $agent);
        $left = $this->codesLeft((int) $user['id']);
        $this->notify((string) $user['email'], 'New sign-in to the NexaPOS admin pages',
            'You signed in to the NexaPOS admin pages' . ($backupId !== null ? " with a backup code ($left left)" : '') . ".\nFrom: $ip\nBrowser: $agent\n\n"
            . 'If this was not you, change your password and sign out everywhere (admin page > Security).');
        return [['success' => true, 'token' => $token, 'email' => (string) $user['email'], 'keep' => $keep, 'backup_codes_left' => $left], 200];
    }

    /** The signed-in admin of a session cookie, or null (unknown, signed out, idle too long or too old). */
    public function sessionUser(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1 || !$this->accountsExist()) {
            return null;
        }
        $find = $this->pdo->prepare(
            'SELECT u.*, s.token_hash, s.last_seen_at AS seen, s.keep_signed_in FROM admin_sessions s JOIN admin_users u ON u.id = s.user_id
             WHERE s.token_hash = ? AND s.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::MAX_SECONDS . ' SECOND)
               AND (s.keep_signed_in = 1 OR s.last_seen_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::IDLE_SECONDS . ' SECOND))'
        );
        $find->execute([hash('sha256', $token)]);
        $user = $find->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }
        if (strtotime($user['seen'] . ' UTC') < time() - 60) {
            $this->pdo->prepare('UPDATE admin_sessions SET last_seen_at = UTC_TIMESTAMP() WHERE token_hash = ?')->execute([$user['token_hash']]);
        }
        return $user;
    }

    public function signOut(string $token): array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) === 1 && $this->accountsExist()) {
            $this->pdo->prepare('DELETE FROM admin_sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
        }
        return [['success' => true], 200];
    }

    /** Signs out every browser (also this one). */
    public function signOutEverywhere(array $user): array
    {
        $this->pdo->prepare('DELETE FROM admin_sessions WHERE user_id = ?')->execute([$user['id']]);
        return [['success' => true], 200];
    }

    /** 10 new backup codes (the old ones stop working); needs a code from the authenticator. */
    public function newBackupCodes(array $user, array $body): array
    {
        if (!$this->freshCode($user, $body)) {
            return self::fail('That code from your authenticator app is not right.');
        }
        $codes = Totp::backupCodes(self::BACKUP_CODES);
        $this->pdo->prepare('DELETE FROM admin_backup_codes WHERE user_id = ?')->execute([$user['id']]);
        $this->storeCodes((int) $user['id'], $codes);
        return [['success' => true, 'backup_codes' => $codes], 200];
    }

    /** A new password (other browsers are signed out); needs the current password and a code from the authenticator. */
    public function changePassword(array $user, array $body, string $token): array
    {
        if (!is_string($body['current'] ?? null) || !password_verify($body['current'], (string) $user['password_hash'])) {
            return self::fail('Your current password is not right.');
        }
        $new = is_string($body['password'] ?? null) ? $body['password'] : '';
        if (($problem = self::passwordProblem($new, (string) $user['email'])) !== null) {
            return self::fail($problem);
        }
        if (!$this->freshCode($user, $body)) {
            return self::fail('That code from your authenticator app is not right.');
        }
        $this->pdo->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $user['id']]);
        $this->pdo->prepare('DELETE FROM admin_sessions WHERE user_id = ? AND token_hash <> ?')->execute([$user['id'], hash('sha256', $token)]);
        $this->notify((string) $user['email'], 'NexaPOS admin password changed', "The password for the NexaPOS admin pages was changed and other browsers were signed out.\n\nIf this was not you, create config/admin-reset.flag on the server at once.");
        return [['success' => true], 200];
    }

    /** Moving to a new phone, step 1 (the password again): a new key for the authenticator app. The old one still works. */
    public function authenticatorBegin(array $user, array $body): array
    {
        if (!is_string($body['password'] ?? null) || !password_verify($body['password'], (string) $user['password_hash'])) {
            return self::fail('Your password is not right.');
        }
        $secret = Totp::newSecret();
        $this->pdo->prepare('UPDATE admin_users SET totp_pending = ?, totp_pending_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$secret, $user['id']]);
        return [['success' => true, 'key' => $secret, 'key_words' => Totp::words($secret), 'uri' => Totp::uri(self::ISSUER, (string) $user['email'], $secret)], 200];
    }

    /** Step 2: a code from the NEW phone; from then on only it works. */
    public function authenticatorConfirm(array $user, array $body): array
    {
        $find = $this->pdo->prepare('SELECT totp_pending FROM admin_users WHERE id = ? AND totp_pending_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::SETUP_MINUTES . ' MINUTE)');
        $find->execute([$user['id']]);
        $pending = (string) $find->fetchColumn();
        if ($pending === '') {
            return self::fail('Start again (it was not finished within ' . self::SETUP_MINUTES . ' minutes).');
        }
        $step = Totp::step($pending, is_string($body['code'] ?? null) ? $body['code'] : '', 0);
        if ($step === null) {
            return self::fail('That code is not right. Type the code the NEW phone shows now.');
        }
        $this->pdo->prepare('UPDATE admin_users SET totp_secret = ?, last_totp_step = ?, totp_pending = NULL, totp_pending_at = NULL WHERE id = ?')->execute([$pending, $step, $user['id']]);
        $this->notify((string) $user['email'], 'NexaPOS admin: authenticator moved to a new phone', "The NexaPOS admin sign-in now takes the codes of the new phone only.\n\nIf this was not you, create config/admin-reset.flag on the server at once.");
        return [['success' => true], 200];
    }

    // ---- helpers ----------------------------------------------------------------------------------------------------
    private function freshCode(array $user, array $body): bool
    {
        $step = Totp::step((string) $user['totp_secret'], is_string($body['code'] ?? null) ? $body['code'] : '', (int) $user['last_totp_step']);
        if ($step === null) {
            return false;
        }
        $mark = $this->pdo->prepare('UPDATE admin_users SET last_totp_step = ? WHERE id = ? AND last_totp_step < ?');
        $mark->execute([$step, $user['id'], $step]);
        return $mark->rowCount() === 1;
    }

    private function startSession(int $userId, bool $keep, string $ip, string $agent): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO admin_sessions (token_hash, user_id, keep_signed_in, created_at, last_seen_at, ip, agent) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?)')
            ->execute([hash('sha256', $token), $userId, $keep ? 1 : 0, substr($ip, 0, 45), mb_substr($agent, 0, 200)]);
        // old sessions are cleared now and then
        $this->pdo->exec('DELETE FROM admin_sessions WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::MAX_SECONDS . ' SECOND)');
        $this->pdo->exec('DELETE FROM admin_attempts WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        return $token;
    }

    private function tries(string $ip, string $kind): int
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM admin_attempts WHERE ip = ? AND kind = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)');
        $count->execute([substr($ip, 0, 45), $kind]);
        return (int) $count->fetchColumn();
    }

    private function attempt(string $ip, string $kind): void
    {
        $this->pdo->prepare('INSERT INTO admin_attempts (ip, kind, created_at) VALUES (?, ?, UTC_TIMESTAMP())')->execute([substr($ip, 0, 45), $kind]);
    }

    private function codesLeft(int $userId): int
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM admin_backup_codes WHERE user_id = ? AND used_at IS NULL');
        $count->execute([$userId]);
        return (int) $count->fetchColumn();
    }

    private function backupCodeId(int $userId, string $code): ?int
    {
        $find = $this->pdo->prepare('SELECT id FROM admin_backup_codes WHERE user_id = ? AND code_hash = ? AND used_at IS NULL');
        $find->execute([$userId, Totp::backupHash($code)]);
        $id = $find->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function storeCodes(int $userId, array $codes): void
    {
        $insert = $this->pdo->prepare('INSERT INTO admin_backup_codes (user_id, code_hash) VALUES (?, ?)');
        foreach ($codes as $code) {
            $insert->execute([$userId, Totp::backupHash($code)]);
        }
    }

    private static function passwordProblem(string $password, string $email): ?string
    {
        if (strlen($password) < 10) {
            return 'Use a password of at least 10 characters.';
        }
        if (strlen($password) > 200) {
            return 'That password is too long.';
        }
        if (strcasecmp($password, $email) === 0 || in_array(strtolower($password), ['password123', '1234567890', 'nexapos1234', 'qwertyuiop', 'password1234'], true)) {
            return 'Choose a password that is harder to guess.';
        }
        return null;
    }

    private function notify(string $email, string $subject, string $text): void
    {
        try {
            (new Mailer($this->config))->send($email, $subject, $text);
        } catch (\Throwable $e) {
            error_log('[nexapos_license] Admin sign-in email failed: ' . $e->getMessage());
        }
    }

    /** @return array{0: array, 1: int} */
    private static function fail(string $message, int $status = 422): array
    {
        return [['success' => false, 'message' => $message], $status];
    }
}
