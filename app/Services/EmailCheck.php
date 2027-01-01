<?php

declare(strict_types=1);

namespace License\Services;

use License\Core\Database;
use PDO;

/**
 * "Confirm your email" before paying on the activation screen.
 *
 * The receipt address is also the key to the license later: restoring after a
 * reinstall emails a code to it. A typo there used to be found out only when the
 * customer needed it. So before a checkout page is opened the app asks for a
 * 4-digit code sent to that address (send()), and the customer types it back
 * (verify()). A correct code marks this email as confirmed ON THIS DEVICE for a day,
 * so trying again after cancelling the payment page does not need another code.
 *
 * Purchases::start() asks confirmedRecently() only while config/require_email_code.flag
 * exists: apps older than 2.1.8 have no code step, and must keep working until they
 * have updated.
 *
 * The website uses the same codes (owner, 2026-12-13): before nexapos.cc shows the
 * download links, the visitor confirms the email they register or look up with. There
 * the "device" is the browser: index.php passes "site-" + a random id the page keeps,
 * so a confirmation on the website never counts for the app's payments or the other
 * way round, and the email says to type the code on the website.
 */
final class EmailCheck
{
    private const CODE_MINUTES = 15;
    private const MAX_ATTEMPTS = 5;
    private const CODES_PER_EMAIL_PER_HOUR = 3;
    /**
     * (security check 2026-12-30) A day's cap per email as well: 3 codes an hour at 5 tries each would otherwise allow about
     * 360 guesses a day at one account's 4-digit code (3.6% a day); 10 codes a day is 50 guesses (0.5%).
     */
    private const CODES_PER_EMAIL_PER_DAY = 10;
    private const CODES_PER_DEVICE_PER_HOUR = 5;
    private const CODES_PER_IP_PER_HOUR = 10;
    /** How long a confirmed address stays confirmed on the device that confirmed it. */
    public const CONFIRMED_HOURS = 24;

    public function __construct(
        private PDO $pdo,
        private array $config,
    ) {
    }

    /** @return array{0: array, 1: int} */
    public function send(array $body, string $ip, bool $forWebsite = false, bool $shopSignIn = false): array
    {
        [$deviceId, $email, $problem] = $this->who($body);
        if ($problem !== null) {
            return $problem;
        }
        Database::ensureEmailCodeTable();

        // signing in to the shop always takes a fresh code: an earlier one on this browser never lets anyone in again
        if (!$shopSignIn && $this->confirmedRecently($email, $deviceId)) {
            return [[
                'success' => true,
                'confirmed' => true,
                'message' => 'This email is already confirmed on this device.',
            ], 200];
        }

        if (
            $this->countSince('email', $email) >= self::CODES_PER_EMAIL_PER_HOUR
            || $this->countSince('device_id', $deviceId) >= self::CODES_PER_DEVICE_PER_HOUR
            || ($ip !== '' && $this->countSince('ip_address', $ip) >= self::CODES_PER_IP_PER_HOUR)
        ) {
            return [['success' => false, 'message' => 'Too many codes asked for. Wait a little while, then try again.'], 429];
        }
        if ($this->countSince('email', $email, 24) >= self::CODES_PER_EMAIL_PER_DAY) {
            return [['success' => false, 'message' => $shopSignIn
                ? 'Too many codes were asked for this email today. Sign in with your password if you have set one, or try again tomorrow.'
                : 'Too many codes were asked for this email today. Try again tomorrow.'], 429];
        }

        $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $this->pdo->prepare(
            'INSERT INTO license_email_codes (email, device_id, code_hash, ip_address, created_at, expires_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . self::CODE_MINUTES . ' MINUTE))'
        )->execute([$email, $deviceId, $this->hashCode($email, $code), $ip !== '' ? $ip : null]);
        $id = (int) $this->pdo->lastInsertId();

        // $shopSignIn: signing in to the nexapos.cc shop and account (Store), its own words
        $whatNext = $shopSignIn
            ? 'Type it on nexapos.cc to sign in to your NexaPOS account.'
            : ($forWebsite
                ? 'Type it on nexapos.cc to confirm this is your email, then you get the NexaPOS download.'
                : 'Type it into NexaPOS to confirm this is your email, then you can pay.');
        try {
            (new Mailer($this->config))->send(
                $email,
                'Your NexaPOS code: ' . $code,
                "Your NexaPOS code is: $code\n\n$whatNext\n" .
                    'It works for ' . self::CODE_MINUTES . " minutes.\n\n" .
                    "If you did not ask for this, ignore this email - nothing happens unless the code is entered.",
                self::codeEmailHtml($code, $forWebsite, $shopSignIn)
            );
        } catch (\Throwable $e) {
            error_log('[nexapos_license] Could not send a checkout email code: ' . $e->getMessage());
            // A code nobody received must not count against the customer's next try.
            $this->pdo->prepare('DELETE FROM license_email_codes WHERE id = ?')->execute([$id]);
            return [['success' => false, 'message' => 'The code could not be emailed just now. Check the address, or try again in a minute.'], 502];
        }

        return [[
            'success' => true,
            'confirmed' => false,
            'message' => 'We sent a 4-digit code to ' . $email . '. Check your spam folder too.',
            'expires_minutes' => self::CODE_MINUTES,
        ], 200];
    }

    /** @return array{0: array, 1: int} */
    public function verify(array $body): array
    {
        [$deviceId, $email, $problem] = $this->who($body);
        if ($problem !== null) {
            return $problem;
        }
        $entered = preg_replace('/\D/', '', (string) ($body['code'] ?? '')) ?? '';
        if (strlen($entered) !== 4) {
            return [['success' => false, 'message' => 'Enter the 4-digit code from the email.'], 422];
        }
        Database::ensureEmailCodeTable();

        // Only the newest code for this email on this device counts: asking again
        // cancels the earlier one.
        $find = $this->pdo->prepare(
            'SELECT id, code_hash FROM license_email_codes
             WHERE email = ? AND device_id = ? AND used = 0 AND expires_at > UTC_TIMESTAMP()
             ORDER BY id DESC LIMIT 1'
        );
        $find->execute([$email, $deviceId]);
        $row = $find->fetch();
        $wrong = [['success' => false, 'message' => 'That code is not right, or it has expired. Check the email, or send a new code.'], 422];
        if (!$row) {
            return $wrong;
        }
        // Count the attempt BEFORE comparing, atomically, so racing requests cannot
        // try more codes than the limit.
        $spend = $this->pdo->prepare('UPDATE license_email_codes SET attempts = attempts + 1 WHERE id = ? AND used = 0 AND attempts < ' . self::MAX_ATTEMPTS);
        $spend->execute([$row['id']]);
        if ($spend->rowCount() !== 1) {
            return [['success' => false, 'message' => 'Too many wrong codes. Send a new code.'], 429];
        }
        if (!hash_equals((string) $row['code_hash'], $this->hashCode($email, $entered))) {
            return $wrong;
        }
        $use = $this->pdo->prepare('UPDATE license_email_codes SET used = 1, verified_at = UTC_TIMESTAMP() WHERE id = ? AND used = 0');
        $use->execute([$row['id']]);
        if ($use->rowCount() !== 1) {
            return $wrong;
        }
        return [['success' => true, 'confirmed' => true, 'message' => 'Email confirmed.'], 200];
    }

    /**
     * (security review 2026-12-25) Uses up one try of the newest live code for this email on this device, without
     * comparing it: a shop sign-in spends one before it even looks at an authenticator code, so authenticator codes can
     * only be guessed as fast as emailed codes can (MAX_ATTEMPTS per code, CODES_PER_EMAIL_PER_HOUR) - not without end.
     * Null when a try was spent; otherwise the refusal (no live code, or its tries are used up).
     *
     * @return array{0: array, 1: int}|null
     */
    public function spendAttempt(array $body): ?array
    {
        [$deviceId, $email, $problem] = $this->who($body);
        if ($problem !== null) {
            return $problem;
        }
        Database::ensureEmailCodeTable();
        $find = $this->pdo->prepare(
            'SELECT id FROM license_email_codes
             WHERE email = ? AND device_id = ? AND used = 0 AND expires_at > UTC_TIMESTAMP()
             ORDER BY id DESC LIMIT 1'
        );
        $find->execute([$email, $deviceId]);
        $id = $find->fetchColumn();
        if ($id === false) {
            return [['success' => false, 'message' => 'That code is not right, or it has expired. Check the email, or send a new code.'], 422];
        }
        $spend = $this->pdo->prepare('UPDATE license_email_codes SET attempts = attempts + 1 WHERE id = ? AND used = 0 AND attempts < ' . self::MAX_ATTEMPTS);
        $spend->execute([(int) $id]);
        if ($spend->rowCount() !== 1) {
            return [['success' => false, 'message' => 'Too many wrong codes. Send a new code.'], 429];
        }
        return null;
    }

    /** Was [$email] confirmed on [$deviceId] within the last CONFIRMED_HOURS? */
    public function confirmedRecently(string $email, string $deviceId): bool
    {
        Database::ensureEmailCodeTable();
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM license_email_codes
             WHERE email = ? AND device_id = ? AND verified_at IS NOT NULL
               AND verified_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::CONFIRMED_HOURS . ' HOUR)
             LIMIT 1'
        );
        $stmt->execute([strtolower(trim($email)), trim($deviceId)]);
        return (bool) $stmt->fetchColumn();
    }

    /** @return array{0: string, 1: string, 2: ?array} */
    private function who(array $body): array
    {
        $deviceId = trim((string) ($body['device_id'] ?? ''));
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        if (preg_match('/^[\x21-\x7E]{1,64}$/', $deviceId) !== 1) {
            return [$deviceId, $email, [['success' => false, 'message' => 'A valid device_id is required.'], 422]];
        }
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return [$deviceId, $email, [['success' => false, 'message' => 'Enter a valid email address.'], 422]];
        }
        return [$deviceId, $email, null];
    }

    private function countSince(string $column, string $value, int $hours = 1): int
    {
        // $column is one of three fixed names below, never caller input.
        if (!in_array($column, ['email', 'device_id', 'ip_address'], true)) {
            throw new \InvalidArgumentException('Unknown column.');
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM license_email_codes WHERE $column = ? AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . max(1, $hours) . ' HOUR)');
        $stmt->execute([$value]);
        return (int) $stmt->fetchColumn();
    }

    private function hashCode(string $email, string $code): string
    {
        return hash_hmac('sha256', $email . '|' . $code, 'checkout-email:' . (string) ($this->config['admin_secret'] ?? ''));
    }

    private static function codeEmailHtml(string $code, bool $forWebsite = false, bool $shopSignIn = false): string
    {
        $spaced = htmlspecialchars(implode(' ', str_split($code)), ENT_QUOTES);
        $whatNext = $shopSignIn
            ? 'Type this code on nexapos.cc to sign in to your NexaPOS account.'
            : ($forWebsite
                ? 'Type this code on nexapos.cc, then you get the NexaPOS download.'
                : 'Type this code into NexaPOS, then you can pay for your license.');
        $minutes = self::CODE_MINUTES;
        return <<<HTML
        <div style="font-family: -apple-system, 'Segoe UI', Roboto, Arial, sans-serif; background: #f7f7fb; padding: 32px 16px;">
          <div style="max-width: 460px; margin: 0 auto; background: #ffffff; border-radius: 12px; padding: 32px 28px; text-align: center;">
            <div style="width: 44px; height: 44px; background: #4f46e5; border-radius: 12px; color: #ffffff; font-size: 20px; font-weight: 700; line-height: 44px; margin: 0 auto 14px;">N</div>
            <h1 style="font-size: 20px; color: #14141f; margin: 0 0 8px;">Confirm your email</h1>
            <p style="color: #55556b; font-size: 15px; line-height: 1.5; margin: 0 0 20px;">$whatNext</p>
            <div style="font-size: 34px; font-weight: 700; letter-spacing: 8px; color: #4f46e5; background: #f0efff; border-radius: 10px; padding: 14px 0; margin: 0 0 20px;">$spaced</div>
            <p style="color: #999999; font-size: 12px; line-height: 1.5; margin: 0;">It works for {$minutes} minutes. If you did not ask for it, ignore this email - nothing happens unless the code is entered.</p>
          </div>
        </div>
        HTML;
    }
}
