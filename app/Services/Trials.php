<?php

namespace License\Services;

use PDO;
use PDOException;

/**
 * The free trial (owner, 2026-12-04): a few hours of NexaPOS, once per device, before buying.
 *
 * A trial IS a license key - an ordinary license_keys row bound to the device and activated at once, whose valid_until
 * is a few hours ahead - so the app holds it, counts it down, has it checked and locks when it ends exactly as it does
 * with a bought license (the same tamper-proof count, the same tested lock). What makes it a trial is its row in
 * license_trials, which is also the record that a device (and the phone or PC behind it) has had its one trial.
 *
 * Refused, in words the app shows as they are:
 *  - a device that already had its trial (after it ends; while it is running the same trial is simply handed out again,
 *    so a till that lost the answer to a dropped connection is not locked out of its own trial);
 *  - a device that has held a license before (the trial is for new devices, and it must never replace a license);
 *  - a phone or PC that already had a trial under another device ID (the app sends a hash of the device's own
 *    hardware ID, which survives reinstalling the app - the device ID does not);
 *  - more than a few trials from one internet address in a day for the web version, which has no hardware ID. Phones
 *    and PCs do have one, and many shops share one mobile-network address (carrier NAT), so their cap per address is
 *    much looser - it only stops a script, never a real shop that happens to share an address.
 * While a trial runs the shop is limited to one device and to cash (the sync server enforces both, see its
 * generate_invite and payment actions, from license_status's 'trial').
 */
final class Trials
{
    public const CODE_PREFIX = 'TRIAL-';
    private const DEVICE_ID = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/';
    private const MACHINE_KEY = '/^[a-f0-9]{64}$/';
    private const PLATFORMS = ['android', 'windows', 'web', 'ios', 'macos', 'linux'];

    private PDO $pdo;
    private int $hours;
    private int $perAddressPerDay;
    private int $keyedPerAddressPerDay;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
        $hours = getenv('LICENSE_TRIAL_HOURS');
        $this->hours = $hours !== false && (int) $hours > 0 ? min(72, (int) $hours) : 3;
        $limit = getenv('LICENSE_TRIALS_PER_ADDRESS_PER_DAY');
        $this->perAddressPerDay = $limit !== false && (int) $limit > 0 ? (int) $limit : 3;
        $keyed = getenv('LICENSE_KEYED_TRIALS_PER_ADDRESS_PER_DAY');
        $this->keyedPerAddressPerDay = $keyed !== false && (int) $keyed > 0 ? (int) $keyed : 20;
    }

    public function hours(): int
    {
        return $this->hours;
    }

    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS license_trials (
            id INT AUTO_INCREMENT PRIMARY KEY,
            device_id VARCHAR(64) NOT NULL,
            machine_hash CHAR(64) NULL,
            platform VARCHAR(16) NOT NULL DEFAULT \'\',
            ip_address VARCHAR(45) NOT NULL DEFAULT \'\',
            license_key_id INT NOT NULL,
            started_at DATETIME NOT NULL,
            ends_at DATETIME NOT NULL,
            UNIQUE KEY uq_license_trials_device (device_id),
            INDEX idx_license_trials_machine (machine_hash),
            INDEX idx_license_trials_address (ip_address, started_at),
            UNIQUE KEY uq_license_trials_key (license_key_id)
        )');
    }

    /**
     * Starts (or hands out again) this device's trial.
     *
     * @return array{activation_token:string, valid_until:string, trial:bool, trial_hours:int, resumed:bool}
     * @throws TrialRefused
     */
    public function start(string $deviceId, string $machineKey, string $platform, string $ip): array
    {
        $deviceId = trim($deviceId);
        $machineKey = strtolower(trim($machineKey));
        $platform = strtolower(trim($platform));
        if (!preg_match(self::DEVICE_ID, $deviceId)) {
            throw new TrialRefused('invalid', 'This device could not be identified. Close NexaPOS, open it again and try again.', 422);
        }
        if ($machineKey !== '' && !preg_match(self::MACHINE_KEY, $machineKey)) {
            throw new TrialRefused('invalid', 'This device could not be identified. Close NexaPOS, open it again and try again.', 422);
        }
        if (!in_array($platform, self::PLATFORMS, true)) {
            $platform = '';
        }
        self::ensureSchema($this->pdo);

        for ($attempt = 0; ; $attempt++) {
            $this->pdo->beginTransaction();
            try {
                $result = $this->startLocked($deviceId, $machineKey, $platform, $ip);
                $this->pdo->commit();
                return $result;
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                // Two requests for the same device racing: the second one's insert hits the unique device_id (or the two
                // deadlock on it). Going round again finds the first one's trial and hands it out.
                if ($attempt === 0 && in_array($e->errorInfo[1] ?? null, [1062, 1213], true)) {
                    continue;
                }
                throw $e;
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }
    }

    private function startLocked(string $deviceId, string $machineKey, string $platform, string $ip): array
    {
        $mine = $this->pdo->prepare('SELECT t.license_key_id, t.ends_at, k.revoked, (t.ends_at > UTC_TIMESTAMP()) AS running
            FROM license_trials t JOIN license_keys k ON k.id = t.license_key_id
            WHERE t.device_id = ? FOR UPDATE');
        $mine->execute([$deviceId]);
        $trial = $mine->fetch(PDO::FETCH_ASSOC);
        if ($trial) {
            if ((int) $trial['running'] !== 1 || (int) $trial['revoked'] === 1) {
                throw new TrialRefused('trial_used', 'This device has already used its free trial. Buy a license to keep using NexaPOS - everything you entered is still here.', 409);
            }
            // Still running: the same trial, the same end, with a fresh token (the old one may never have arrived).
            $token = bin2hex(random_bytes(32));
            $this->pdo->prepare('UPDATE license_keys SET activation_token_hash = ? WHERE id = ?')
                ->execute([hash('sha256', $token), (int) $trial['license_key_id']]);
            return $this->answer($token, (string) $trial['ends_at'], true);
        }

        $licensed = $this->pdo->prepare('SELECT 1 FROM license_keys WHERE device_id = ? AND activated_at IS NOT NULL LIMIT 1');
        $licensed->execute([$deviceId]);
        if ($licensed->fetchColumn()) {
            throw new TrialRefused('licensed', 'This device has had a NexaPOS license before, so the free trial is not available on it. Buy or renew a license instead.', 409);
        }

        if ($machineKey !== '') {
            $same = $this->pdo->prepare('SELECT 1 FROM license_trials WHERE machine_hash = ? LIMIT 1');
            $same->execute([$machineKey]);
            if ($same->fetchColumn()) {
                throw new TrialRefused('trial_used', 'This phone or computer has already used its free trial. Buy a license to keep using NexaPOS.', 409);
            }
        }

        // Counted apart: trials without a hardware ID (the web) and with one (phones and PCs), see above.
        $recent = $this->pdo->prepare('SELECT COUNT(*) FROM license_trials WHERE ip_address = ? AND machine_hash IS '
            . ($machineKey === '' ? 'NULL' : 'NOT NULL') . ' AND started_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        $recent->execute([$ip]);
        if ((int) $recent->fetchColumn() >= ($machineKey === '' ? $this->perAddressPerDay : $this->keyedPerAddressPerDay)) {
            throw new TrialRefused('too_many', 'Too many free trials have been started from this internet connection today. Try again tomorrow, or buy a license.', 429);
        }

        $token = bin2hex(random_bytes(32));
        $code = $this->newCode();
        // Activated at once and bound to this device, with an end a few hours ahead. valid_days 0 (not NULL, which
        // means "never expires" everywhere licenses are shown); expires_at only matters to a code waiting to be
        // activated, and this one never waits.
        $this->pdo->prepare('INSERT INTO license_keys (code, expires_at, activated_at, device_id, activation_token_hash, valid_days, valid_until)
            VALUES (?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), ?, ?, 0, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? HOUR))')
            ->execute([$code, $deviceId, hash('sha256', $token), $this->hours]);
        $keyId = (int) $this->pdo->lastInsertId();
        $endsAt = $this->pdo->prepare('SELECT valid_until FROM license_keys WHERE id = ?');
        $endsAt->execute([$keyId]);
        $validUntil = (string) $endsAt->fetchColumn();
        $this->pdo->prepare('INSERT INTO license_trials (device_id, machine_hash, platform, ip_address, license_key_id, started_at, ends_at)
            VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)')
            ->execute([$deviceId, $machineKey === '' ? null : $machineKey, $platform, substr($ip, 0, 45), $keyId, $validUntil]);
        return $this->answer($token, $validUntil, false);
    }

    private function answer(string $token, string $validUntil, bool $resumed): array
    {
        return [
            'activation_token' => $token,
            'valid_until' => $validUntil,
            'trial' => true,
            'trial_hours' => $this->hours,
            'resumed' => $resumed,
        ];
    }

    private function newCode(): string
    {
        $check = $this->pdo->prepare('SELECT 1 FROM license_keys WHERE code = ?');
        for ($i = 0; $i < 10; $i++) {
            $code = self::CODE_PREFIX . strtoupper(bin2hex(random_bytes(6)));
            $check->execute([$code]);
            if (!$check->fetchColumn()) {
                return $code;
            }
        }
        throw new \RuntimeException('Could not make a trial code.');
    }

    /** Ids (license_keys.id) of the given keys that are trials. */
    public static function trialKeyIds(PDO $pdo, array $keyIds): array
    {
        $keyIds = array_values(array_unique(array_map('intval', $keyIds)));
        if ($keyIds === []) {
            return [];
        }
        self::ensureSchema($pdo);
        $stmt = $pdo->prepare('SELECT license_key_id FROM license_trials WHERE license_key_id IN (' . implode(',', array_fill(0, count($keyIds), '?')) . ')');
        $stmt->execute($keyIds);
        return array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }
}
