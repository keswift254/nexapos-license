<?php

declare(strict_types=1);

namespace License\Services;

/**
 * 6-digit codes from an authenticator app (Google Authenticator, Microsoft Authenticator...): RFC 6238, SHA-1, 30 s.
 * Used by the shop's customer accounts and the admin sign-in. A code is accepted for its own 30 s and one step either
 * side (a phone clock a little off), and only when its step is later than the last one used, so a code works once.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new secret (160 bits, base32 - what the app is given). */
    public static function newSecret(): string
    {
        return self::base32(random_bytes(20));
    }

    /** The otpauth:// address an authenticator app takes (also as a QR code). */
    public static function uri(string $issuer, string $account, string $secret): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    /** The secret in groups of 4, easier to type into the app. */
    public static function words(string $secret): string
    {
        return trim(chunk_split($secret, 4, ' '));
    }

    /** The time step [$code] belongs to (now, 30 s before or after), when later than [$after]; null if wrong. */
    public static function step(string $secret, string $code, int $after, ?int $now = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }
        $key = self::unbase32($secret);
        if ($key === '') {
            return null;
        }
        $current = intdiv($now ?? time(), 30);
        foreach ([$current, $current - 1, $current + 1] as $step) {
            if ($step > $after && hash_equals(self::hotp($key, $step), $code)) {
                return $step;
            }
        }
        return null;
    }

    /** The code of one step (RFC 4226 with the step as the counter). */
    public static function hotp(string $key, int $counter): string
    {
        $hash = hash_hmac('sha1', pack('N2', intdiv($counter, 4294967296), $counter % 4294967296), $key, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function unbase32(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper(preg_replace('/[\s=]/', '', $text) ?? '')) as $c) {
            $at = strpos(self::ALPHABET, $c);
            if ($at === false) {
                return '';
            }
            $bits .= str_pad(decbin($at), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    /**
     * One-time backup codes like "k7m2p-x9qr4" (no 0/o or 1/l/i to mix up). Store only backupHash() of each.
     * @return list<string>
     */
    public static function backupCodes(int $count): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $codes = [];
        while (count($codes) < $count) {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[substr($code, 0, 5) . '-' . substr($code, 5)] = true;
        }
        return array_keys($codes);
    }

    /** Whether [$text] looks like a backup code (with or without the dash, any case, spaces ignored). */
    public static function looksLikeBackup(string $text): bool
    {
        return preg_match('/^[a-z0-9]{5}-?[a-z0-9]{5}$/', strtolower(preg_replace('/\s+/', '', $text) ?? '')) === 1;
    }

    public static function backupHash(string $code): string
    {
        return hash('sha256', str_replace('-', '', strtolower(preg_replace('/\s+/', '', $code) ?? '')));
    }
}
