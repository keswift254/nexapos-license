<?php
declare(strict_types=1);
namespace License\Core;

use PDO;

final class SupportRecovery
{
    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS device_security_recovery (
            device_id VARCHAR(190) PRIMARY KEY,
            authenticator_generation BIGINT NOT NULL DEFAULT 0,
            access_hash CHAR(64) NULL,
            access_expires_at DATETIME NULL,
            access_used_at DATETIME NULL,
            access_attempts INT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )');
        // Tables made before 2.1.6 lack the attempt counter.
        $has = $pdo->query("SHOW COLUMNS FROM device_security_recovery LIKE 'access_attempts'")->fetch();
        if (!$has) {
            $pdo->exec('ALTER TABLE device_security_recovery ADD COLUMN access_attempts INT NOT NULL DEFAULT 0 AFTER access_used_at');
        }
    }

    /** Letters and digits that cannot be mistaken for one another when read out (no 0/O, 1/I/L). */
    public const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    public const CODE_LENGTH = 6;
    /** Wrong tries before the code is cancelled; support then issues a new one. */
    public const MAX_ATTEMPTS = 5;

    /** A one-time support code: 6 characters from [CODE_ALPHABET] (31^6, about 887 million). */
    public static function newCode(): string
    {
        $code = '';
        $last = strlen(self::CODE_ALPHABET) - 1;
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, $last)];
        }
        return $code;
    }

    /**
     * What the person typed, as the code is stored: capitals, no spaces or dashes. Returns null for anything that
     * cannot be a code - a 6-character code, or the 48-hex password issued before 2.1.6 (valid 15 minutes, so only
     * during the deploy).
     */
    public static function normalize(string $typed): ?string
    {
        $plain = preg_replace('/[\s-]+/', '', trim($typed)) ?? '';
        if (preg_match('/^[a-f0-9]{48}$/D', $plain)) {
            return $plain;
        }
        $upper = strtoupper($plain);
        return preg_match('/^[' . self::CODE_ALPHABET . ']{' . self::CODE_LENGTH . '}$/D', $upper) ? $upper : null;
    }

    /** Stored hash, tied to the device so a code can never be checked against another device's row. */
    public static function hash(string $deviceId, string $code): string
    {
        return hash('sha256', $deviceId . '|' . $code);
    }

    public static function generation(PDO $pdo, string $deviceId): int
    {
        self::ensureSchema($pdo);
        $stmt = $pdo->prepare('SELECT authenticator_generation FROM device_security_recovery WHERE device_id = ?');
        $stmt->execute([$deviceId]);
        return (int) $stmt->fetchColumn();
    }
}
