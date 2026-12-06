<?php

declare(strict_types=1);

namespace Talea\Core;

/**
 * One-time codes for two-factor login (TOTP, RFC 6238) - compatible with Google Authenticator,
 * Microsoft Authenticator, 1Password, Aegis and others. No libraries.
 */
final class Totp
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        $secret = '';
        foreach (str_split(random_bytes(32)) as $byte) { // 32 characters = 160 bits, as RFC 4226 recommends
            $secret .= self::ALPHABET[ord($byte) % 32];
        }

        return $secret;
    }

    /** Verifies a six-digit code; tolerates clock drift of one 30-second step. */
    public static function verify(string $secret, string $code, ?int $time = null): bool
    {
        return self::step($secret, $code, $time) !== null;
    }

    /**
     * The 30-second step a valid code belongs to, or null. The sign-in keeps the last one per account (users.totp_last_step),
     * so a code seen once – over a shoulder, by a phishing page – does not sign in again while it is within the drift.
     */
    public static function step(string $secret, string $code, ?int $time = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        // an account with only passkeys has no secret: a code computed from an empty key must never pass
        if ($secret === '' || !preg_match('/^\d{6}$/', $code)) {
            return null;
        }
        $step = intdiv($time ?? time(), 30);
        foreach ([0, -1, 1] as $offset) {
            if (hash_equals(self::code($secret, $step + $offset), $code)) {
                return $step + $offset;
            }
        }

        return null;
    }

    public static function code(string $secret, int $step): string
    {
        $hmac = hash_hmac('sha1', pack('J', $step), self::base32($secret), true);
        $from = ord($hmac[19]) & 0x0F;
        $number = ((ord($hmac[$from]) & 0x7F) << 24) | (ord($hmac[$from + 1]) << 16) | (ord($hmac[$from + 2]) << 8) | ord($hmac[$from + 3]);

        return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** URL for the app (most can open it directly from a link on the phone). */
    public static function uri(string $secret, string $account, string $siteSettings): string
    {
        return 'otpauth://totp/' . rawurlencode($siteSettings . ':' . $account) . '?secret=' . $secret . '&issuer=' . rawurlencode($siteSettings) . '&digits=6&period=30';
    }

    /**
     * Eight one-time backup codes in case the phone is lost: 64 bits each, written xxxx-xxxx-xxxx-xxxx. Codes made before were shorter
     * (xxxxx-xxxxx) and keep working: only the sha256 of the code is stored (useBackupCode).
     *
     * @return array{0: list<string>, 1: string} readable codes and the JSON of hashes to store
     */
    public static function backupCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $codes[] = implode('-', str_split(bin2hex(random_bytes(8)), 4));
        }

        return [$codes, (string) json_encode(array_map(fn (string $k): string => hash('sha256', $k), $codes))];
    }

    /**
     * The hashes a typed backup code may stand for. Whatever the person typed – lower or upper case, spaces, dashes of any kind or
     * none at all – is reduced to its letters and digits and written the way the codes are made: xxxx-xxxx-xxxx-xxxx (16 characters),
     * or xxxxx-xxxxx for the shorter ones made earlier (10); the text as typed (trimmed, lower case) is tried too.
     *
     * @return list<string>
     */
    private static function backupCodeHashes(string $code): array
    {
        $typed = strtolower(trim($code));
        $plain = (string) preg_replace('/[^a-z0-9]/', '', $typed);
        $forms = [$typed];
        if (strlen($plain) === 16) {
            $forms[] = implode('-', str_split($plain, 4));
        } elseif (strlen($plain) === 10) {
            $forms[] = implode('-', str_split($plain, 5));
        }

        return array_values(array_unique(array_map(static fn (string $form): string => hash('sha256', $form), $forms)));
    }

    /** Consumes a backup code; returns the new JSON of hashes, or null when the code is not valid. */
    public static function useBackupCode(?string $json, string $code): ?string
    {
        $hashes = json_decode((string) $json, true);
        if (!is_array($hashes)) {
            return null;
        }
        $used = array_values(array_intersect(self::backupCodeHashes($code), $hashes));
        if ($used === []) {
            return null;
        }

        return (string) json_encode(array_values(array_diff($hashes, $used)));
    }

    private static function base32(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper($text)) as $character) {
            $position = strpos(self::ALPHABET, $character);
            if ($position !== false) {
                $bits .= str_pad(decbin($position), 5, '0', STR_PAD_LEFT);
            }
        }
        $bytes = '';
        foreach (str_split($bits, 8) as $octet) {
            if (strlen($octet) === 8) {
                $bytes .= chr((int) bindec($octet));
            }
        }

        return $bytes;
    }
}
