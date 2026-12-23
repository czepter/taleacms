<?php

declare(strict_types=1);

namespace Talea\Tests\Site\FormsHygiene;

use Talea\Core\Antispam;

/**
 * A site whose own proxy (127.0.0.1, the test server's only peer) is trusted: X-Forwarded-For says who connects, so a test can send a
 * request from a Cloudflare address (with the visitor in CF-Connecting-IP) or directly from any other one.
 */
trait BehindCloudflare
{
    private const string CLOUDFLARE_PEER = '162.158.1.1';
    private const string VISITOR_A = '203.0.113.10';
    private const string VISITOR_B = '203.0.113.20';

    protected static function siteOptions(): array
    {
        return ['env' => ['TALEA_TRUSTED_PROXIES' => '127.0.0.1']];
    }

    private function cloudflare(bool $on = true): void
    {
        $this->site()->setting('trusted_proxy', $on ? 'cloudflare' : '');
    }

    /** @return list<string> the headers of a visitor who comes through Cloudflare */
    private function through(string $visitor, string $peer = self::CLOUDFLARE_PEER): array
    {
        return ['X-Forwarded-For: ' . $peer, 'CF-Connecting-IP: ' . $visitor];
    }

    /** As if $address had already done $times actions of this kind (a time far ahead: counted whatever the clock of the database says). */
    private function usedUp(string $type, string $address, int $times): void
    {
        $this->site()->exec('DELETE FROM tl_ip_checks WHERE type = ?', [$type]);
        for ($i = 0; $i < $times; $i++) {
            $this->site()->exec("INSERT INTO tl_ip_checks (ip, type, target, checked_at) VALUES (?, ?, 0, '2037-01-01 00:00:00')", [Antispam::hash($address), $type]);
        }
    }

    /** The rows the site itself wrote (not the ones usedUp() made) are all counted under this address. */
    private function assertCountedUnder(string $address, string $type, string $message, int $rows = 1): void
    {
        $written = array_column($this->site()->rows("SELECT ip FROM tl_ip_checks WHERE type = ? AND checked_at < '2030-01-01 00:00:00'", [$type]), 'ip');
        $this->assertSame(array_fill(0, $rows, Antispam::hash($address)), $written, $message);
    }

    /** @return array<string, string> the signed time fields of a form */
    private function signedFields(string $purpose): array
    {
        $time = (string) (time() - 10);

        return ['as_time' => $time, 'as_signature' => hash_hmac('sha256', $purpose . '|' . $time, $this->site()->settingValue('secret_key'))];
    }
}
