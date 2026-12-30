<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Talea\Core\Antispam;
use Talea\Core\Db;

final class AntispamTest extends TestCase
{
    public function testClientAddress(): void
    {
        // the client address helper (issue #29, was Core\Firewall): networks, the address behind Cloudflare only from Cloudflare
        $this->assertSame([true, false, true, true, false, true, false, false, false], [Antispam::inList('198.51.100.77', ['198.51.100.0/24']), Antispam::inList('198.51.101.1', ['198.51.100.0/24']), Antispam::inList('203.0.113.7', ['203.0.113.7']),
            Antispam::inList('10.1.2.3', ['10.0.0.0/9']), Antispam::inList('10.200.0.1', ['10.0.0.0/9']), Antispam::inList('2001:db8::1', ['2001:db8::/32']), Antispam::inList('2001:db9::1', ['2001:db8::/32']),
            Antispam::inList('not-an-ip', ['0.0.0.0/8']), Antispam::inList('198.51.100.7', ['2001:db8::/32'])], 'Antispam::inList');
        $this->assertSame(['203.0.113.9', '203.0.113.50', '172.70.1.2', '172.70.1.2'], [
            Antispam::visitorIp(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], 'cloudflare'),
            Antispam::visitorIp(['REMOTE_ADDR' => '203.0.113.50', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1'], 'cloudflare'),
            Antispam::visitorIp(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], ''),
            Antispam::visitorIp(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => 'junk'], 'cloudflare')], 'Antispam::visitorIp – Cloudflare only from its addresses');
    }

    /** spam protection: IP hash */
    public function testIpHash(): void
    {
        $this->assertFalse(str_contains(\Talea\Core\Antispam::hash('203.0.113.7'), '203'), 'Antispam::hash: it is not the IP address');
        $this->assertSame(\Talea\Core\Antispam::hash('203.0.113.7'), \Talea\Core\Antispam::hash('203.0.113.7'), 'Antispam::hash: the same address = the same hash');
    }

    /** Multisite: with TALEA_SECRET_KEY every further site signs with its own key, site 1 keeps the plain one, so a link of one site is void on the others. */
    public function testEnvironmentSecretGivesEachSiteItsOwnKey(): void
    {
        $secret = str_repeat('s3cret', 8);
        putenv('TALEA_SECRET_KEY=' . $secret);
        try {
            $settings = \Talea\Tests\Support\FakeSettings::withSecretKey('');
            $key = fn (string $prefix): string => (new Antispam(new \Talea\Core\Db('x', '', '', $prefix, 'tl_'), $settings))->key();
            $this->assertSame(bin2hex(sodium_crypto_generichash('talea-signing|' . $secret, '', 32)), $key('tl_'), 'site 1 is unchanged');
            $this->assertNotSame($key('tl_'), $key('tl2_'));
            $this->assertNotSame($key('tl2_'), $key('tl3_'));
            $this->assertSame($key('tl2_'), $key('tl2_'));
        } finally {
            putenv('TALEA_SECRET_KEY');
        }
    }

    public function testMultisiteIsOffUnlessTheFlagIsSet(): void
    {
        $this->assertFalse(\Talea\Core\Sites::enabled());
        putenv('TALEA_MULTISITE=1');
        try {
            $this->assertTrue(\Talea\Core\Sites::enabled());
        } finally {
            putenv('TALEA_MULTISITE');
        }
    }

    public function testForwardedForOnlyFromTrustedProxy(): void
    {
        putenv('TALEA_TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12');
        try {
            $ip = fn (string $remote, ?string $xff) => Antispam::visitorIp(['REMOTE_ADDR' => $remote] + ($xff === null ? [] : ['HTTP_X_FORWARDED_FOR' => $xff]), '');
            $this->assertSame(['203.0.113.5', '198.51.100.8'], [$ip('172.18.0.2', '203.0.113.5'), $ip('172.18.0.2', '198.51.100.8')], 'visitors behind one proxy get their own address');
            $this->assertSame('203.0.113.9', $ip('172.18.0.2', '1.2.3.4, 203.0.113.9'), 'a spoofed left-most entry is ignored');
            $this->assertSame('203.0.113.9', $ip('172.18.0.2', '1.2.3.4, 203.0.113.9, 10.0.0.7'), 'inner trusted proxies are skipped');
            $this->assertSame('203.0.113.50', $ip('203.0.113.50', '1.2.3.4'), 'an untrusted peer cannot choose its address');
            $this->assertSame('172.18.0.2', $ip('172.18.0.2', '203.0.113.9, junk'), 'an invalid entry falls back to the peer');
            $this->assertSame('172.18.0.2', $ip('172.18.0.2', null), 'no header: the peer');
            $this->assertSame('203.0.113.5', (new \Talea\Core\Request([], [], ['REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5']))->ip(), 'Request::ip()');
        } finally {
            putenv('TALEA_TRUSTED_PROXIES');
        }
        $this->assertSame('172.18.0.2', Antispam::visitorIp(['REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'], ''), 'unset: the old behaviour');
    }

    public function testCloudflareBehindTrustedProxy(): void
    {
        putenv('TALEA_TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12');
        try {
            $ip = fn (string $xff) => Antispam::visitorIp(['REMOTE_ADDR' => '172.18.0.2', 'HTTP_X_FORWARDED_FOR' => $xff, 'HTTP_CF_CONNECTING_IP' => '198.51.100.7'], 'cloudflare');
            $this->assertSame('198.51.100.7', $ip('172.70.1.2'), 'Cloudflare IPv4 behind the proxy: the client');
            $this->assertSame('198.51.100.7', $ip('2606:4700::1111'), 'Cloudflare IPv6 behind the proxy: the client');
            $this->assertSame('203.0.113.9', $ip('203.0.113.9'), 'not a Cloudflare address: its header is not believed');
            $this->assertSame('172.18.0.2', $ip('1.2.3.4:5678'), 'an entry with a port is invalid: the peer');
            $this->assertSame('172.18.0.2', $ip('[2001:db8::1]:443'), 'brackets and port: the peer');
        } finally {
            putenv('TALEA_TRUSTED_PROXIES');
        }
    }

    /** The public site's limits: the /64 only for a visitor Cloudflare passed on, everybody else by the exact address as ever. */
    public function testLimitKey(): void
    {
        $key = fn (string $setting, string $remote, ?string $cf = null): string => Antispam::limitKey(new \Talea\Core\Request([], [], ['REMOTE_ADDR' => $remote] + ($cf === null ? [] : ['HTTP_CF_CONNECTING_IP' => $cf])),
            \Talea\Tests\Support\FakeSettings::site(['trusted_proxy' => $setting]));

        $this->assertSame('198.51.100.7', $key('cloudflare', '172.70.1.2', '198.51.100.7'), 'through Cloudflare: the visitor');
        $this->assertSame('2001:db8:1:2::/64', $key('cloudflare', '172.70.1.2', '2001:db8:1:2::9'), 'through Cloudflare over IPv6: the /64');
        $this->assertSame('2001:db8:1:2::9', $key('cloudflare', '2001:db8:1:2::9'), 'direct IPv6: the full address');
        $this->assertSame('203.0.113.50', $key('cloudflare', '203.0.113.50', '198.51.100.7'), 'a forged header');
        $this->assertSame('172.70.1.2', $key('cloudflare', '172.70.1.2', 'junk'));
        $this->assertSame('172.70.1.2', $key('', '172.70.1.2', '198.51.100.7'), 'without the setting');
    }

    /** A Cloudflare Tunnel: the peer is cloudflared, not Cloudflare, so only X-Forwarded-For of the trusted proxy can say who the visitor is. */
    public function testCloudflareTunnel(): void
    {
        $server = ['REMOTE_ADDR' => '172.18.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7'];
        $this->assertSame('172.18.0.5', Antispam::visitorIp($server, 'cloudflare'), 'the setting alone: everybody is cloudflared');
        putenv('TALEA_TRUSTED_PROXIES=172.16.0.0/12');
        try {
            $this->assertSame(['198.51.100.7', '198.51.100.7'], [Antispam::visitorIp($server, 'cloudflare'), Antispam::visitorIp($server, '')], 'the right-most entry is the one Cloudflare added');
        } finally {
            putenv('TALEA_TRUSTED_PROXIES');
        }
    }

    /**
     * No new limit counts by Request::ip() (behind Cloudflare that is one address for everybody): every other use is listed here with
     * its reason.
     */
    public function testNoLimitCountsByTheConnectionAddress(): void
    {
        $allowed = [
            'Core/Antispam.php' => 2, // limitKey() itself: compares it and returns it for a visitor without Cloudflare
            'Core/Captcha.php' => 1, // remoteip for the CAPTCHA provider, not a limit
            'Core/Conversions.php' => 1, // the daily statistics fingerprint
            'Front/Stats.php' => 1, // the daily statistics fingerprint
        ];
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(TALEA_ROOT . '/system/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $count = preg_match_all('/->ip\(\)/', (string) file_get_contents($file->getPathname()));
            if ($count > 0) {
                $found[substr($file->getPathname(), strlen(TALEA_ROOT . '/system/src/'))] = $count;
            }
        }
        ksort($found);
        $this->assertSame($allowed, $found, 'count a public limit by Antispam::limitKey()');
    }

    public function testScopedKey(): void
    {
        $site1 = new Db('sqlite::memory:', '', '', 'tl_', 'tl_', 'tl_');
        $site2 = new Db('sqlite::memory:', '', '', 'tl_s2_', 'tl_', 'tl_');
        $owner2 = new Db('sqlite::memory:', '', '', 'tl2_', 'tl2_', 'tl_');
        $this->assertSame(['k', 'k', 'k', 'tl_s2_|k', 'tl2_|k', 'tl2_|k'], [
            Antispam::scopedKey($site1, 'k'), Antispam::scopedKey($site1, 'k', true), Antispam::scopedKey($site2, 'k'),
            Antispam::scopedKey($site2, 'k', true), Antispam::scopedKey($owner2, 'k'), Antispam::scopedKey($owner2, 'k', true)]);
    }

    /** Multisite: owner 1 keeps storage/cache/limits, a further owner has a folder of its public id, anything else is refused. */
    public function testLimitCountersLiveInTheFolderOfTheOwnerServed(): void
    {
        $id = '7a2d0c9e-0b0e-4a53-9a58-3c1f6f0f2b0b';
        try {
            \Talea\Core\MediaFolder::useOwner('');
            $this->assertSame(TALEA_ROOT . '/storage/cache/limits', Antispam::limitsFolder(), 'owner 1: the path as ever');
            \Talea\Core\MediaFolder::useOwner($id);
            $this->assertSame(TALEA_ROOT . '/storage/cache/limits/' . $id, Antispam::limitsFolder(), 'owner n: under its public id');
            \Talea\Core\MediaFolder::useOwner('../x'); // not a UUID: ignored, owner 1
            $this->assertSame(TALEA_ROOT . '/storage/cache/limits', Antispam::limitsFolder());
        } finally {
            \Talea\Core\MediaFolder::useOwner('');
        }
        foreach (['../x', 'tlb_', '7A2D0C9E-0B0E-4A53-9A58-3C1F6F0F2B0B', $id . '/..'] as $bad) {
            try {
                Antispam::limitsFolder($bad);
                $this->fail('refused: ' . $bad);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** A page with a signed form leaves the page cache well before its signature runs out (TALEA-169): the limit follows MAX_SECONDS. */
    public function testACachedFormLeavesTheCacheLongBeforeItsSignatureRunsOut(): void
    {
        $this->assertSame(Antispam::MAX_SECONDS / 4, Antispam::CACHED_AT_MOST, 'a quarter of the signature\'s life');
        $this->assertGreaterThanOrEqual(3600, Antispam::MAX_SECONDS - Antispam::CACHED_AT_MOST, 'the oldest copy leaves an hour or more to fill the form in');
    }

    /** 10-second view-* counters expire after 120 seconds, 1-hour counters after 2 hours, and 24-hour search-term-* counters after 48 hours. */
    public function testCleanUpCountersExpiresOldViewFilesSoonerThanOtherCounters(): void
    {
        $root = TALEA_ROOT . '/storage/cache/limits';
        $ownerDir = $root . '/7a2d0c9e-0b0e-4a53-9a58-3c1f6f0f2b0b';
        @mkdir($ownerDir, 0775, true);
        $tag = bin2hex(random_bytes(6));
        $now = time();

        $files = [
            'viewOld' => [$root . '/view-1-' . $tag, $now - 180],
            'viewFresh' => [$root . '/view-2-' . $tag, $now - 60],
            'hourlyRecent' => [$root . '/oauth-refresh-1-' . $tag, $now - 180],
            'hourlyExpired' => [$root . '/oauth-refresh-2-' . $tag, $now - 7300],
            'searchTwoHours' => [$root . '/search-term-1-' . $tag, $now - 7300],
            'searchPrevDay' => [$root . '/search-term-2-' . $tag, $now - 90000],
            'searchExpired' => [$root . '/search-term-3-' . $tag, $now - 172900],
            'ownerViewOld' => [$ownerDir . '/view-3-' . $tag, $now - 180],
            'ownerSearchTwoHours' => [$ownerDir . '/search-term-4-' . $tag, $now - 7300],
            'ownerSearchExpired' => [$ownerDir . '/search-term-5-' . $tag, $now - 172900],
        ];

        try {
            foreach ($files as [$path, $mtime]) {
                file_put_contents($path, '.');
                touch($path, $mtime);
            }

            Antispam::cleanUpCounters();

            $this->assertFileDoesNotExist($files['viewOld'][0], '180s-old view-* file is removed');
            $this->assertFileExists($files['viewFresh'][0], '60s-old view-* file is kept');
            $this->assertFileExists($files['hourlyRecent'][0], '180s-old 1h counter file is kept');
            $this->assertFileDoesNotExist($files['hourlyExpired'][0], '2h+-old 1h counter file is removed');
            $this->assertFileExists($files['searchTwoHours'][0], '2h+-old search-term-* file must NOT be removed');
            $this->assertFileExists($files['searchPrevDay'][0], '25h-old search-term-* sliding-window bucket must be kept');
            $this->assertFileDoesNotExist($files['searchExpired'][0], '48h+-old search-term-* file is removed');
            $this->assertFileDoesNotExist($files['ownerViewOld'][0], '180s-old owner view-* file is removed');
            $this->assertFileExists($files['ownerSearchTwoHours'][0], '2h+-old owner search-term-* file must NOT be removed');
            $this->assertFileDoesNotExist($files['ownerSearchExpired'][0], '48h+-old owner search-term-* file is removed');
        } finally {
            foreach ($files as [$path]) {
                @unlink($path);
            }
            @rmdir($ownerDir);
        }
    }

    /** Daily search-term cap (86400s sliding window) survives cleanUpCounters() after more than two hours of inactivity. */
    public function testCleanUpCountersPreserves24HourSearchTermWindowBeyondTwoHours(): void
    {
        $key = 'search|tl_|198.51.100.' . random_int(1, 250) . '-' . bin2hex(random_bytes(4));
        $hash = substr(hash('sha256', $key), 0, 24);
        $folder = Antispam::limitsFolder();
        $now = (float) time();
        $bucket = intdiv((int) floor($now), 86400);
        $file = $folder . '/search-term-' . $bucket . '-' . $hash;

        try {
            for ($i = 0; $i < \Talea\Core\SearchStats::DAILY_CAP; $i++) {
                Antispam::tally($key, 'search-term', 86400, true, $now);
            }
            $this->assertFileExists($file);
            // Simulate 3 hours passing without new searches, followed by the hourly cleanUpCounters() job
            touch($file, (int) $now - 10800);
            Antispam::cleanUpCounters();

            $this->assertGreaterThan(\Talea\Core\SearchStats::DAILY_CAP, Antispam::tally($key, 'search-term', 86400, true, $now), 'daily search-term cap must not reset after 2h counter cleanup');
        } finally {
            foreach (glob($folder . '/search-term-*-' . $hash) ?: [] as $f) {
                @unlink($f);
            }
        }
    }

    /** A burst split across a fixed-window boundary must still reach the threshold within one sliding window. */
    public function testTallyCountsBurstAcrossWindowBoundary(): void
    {
        $key = 'burst-' . bin2hex(random_bytes(8));
        $hash = substr(hash('sha256', $key), 0, 24);
        $folder = Antispam::limitsFolder();
        try {
            // 7 requests right before a 10s boundary + 4 requests right after it = 11 requests in 0.4s
            for ($i = 0; $i < 7; $i++) {
                $this->assertSame($i + 1, Antispam::tally($key, 'view', 10, true, 1009.8));
            }
            $this->assertSame(7, Antispam::tally($key, 'view', 10, true, 1010.05));
            $this->assertSame(8, Antispam::tally($key, 'view', 10, true, 1010.10));
            $this->assertSame(9, Antispam::tally($key, 'view', 10, true, 1010.15));
            $this->assertGreaterThanOrEqual(10, Antispam::tally($key, 'view', 10, true, 1010.20), 'burst across a 10s boundary must reach 10');

            // After a full window elapses with no activity in the intervening bucket, old bursts no longer count
            $this->assertSame(1, Antispam::tally($key, 'view', 10, true, 1030.5));
        } finally {
            foreach (glob($folder . '/view-*-' . $hash) ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    /** Sliding window weighting must not round up and lock keys out longer than the window itself (TALEA-236). */
    public function testTallyDoesNotExtendLockoutBeyondWindowByRoundingUp(): void
    {
        $errKey = 'err-' . bin2hex(random_bytes(8));
        $errHash = substr(hash('sha256', $errKey), 0, 24);
        $resetKey = 'rst-' . bin2hex(random_bytes(8));
        $resetHash = substr(hash('sha256', $resetKey), 0, 24);
        $folder = Antispam::limitsFolder();
        try {
            // 1-per-60s limit (ErrorReport): 1 request at start of bucket 10 must not still block at 61s
            $this->assertSame(1, Antispam::tally($errKey, 'error-report', 60, true, 600.0));
            $this->assertSame(1, Antispam::tally($errKey, 'error-report', 60, true, 661.0), '1/60s limit must be free again after 61s, not blocked for ~119s');

            // 3-per-hour limit (PasswordReset / Reservation): 3 requests at start of hour 1 must be free after 65 min
            for ($i = 0; $i < 3; $i++) {
                $this->assertSame($i + 1, Antispam::tally($resetKey, 'reset-account', 3600, true, 3600.0));
            }
            $this->assertLessThanOrEqual(3, Antispam::tally($resetKey, 'reset-account', 3600, true, 7500.0), '3/h limit must not still block after 65 minutes');
        } finally {
            foreach (glob($folder . '/error-report-*-' . $errHash) ?: [] as $file) {
                @unlink($file);
            }
            foreach (glob($folder . '/reset-account-*-' . $resetHash) ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    /** Retry-After for a sliding window guarantees that retrying after the advertised delay succeeds (TALEA-234). */
    public function testRetryAfterMatchesSlidingWindowDecay(): void
    {
        $folder = Antispam::limitsFolder();
        $keys = [
            'boundary' => 'oa-b-' . bin2hex(random_bytes(8)),
            'overfull' => 'oa-o-' . bin2hex(random_bytes(8)),
            'mid' => 'oa-m-' . bin2hex(random_bytes(8)),
        ];
        try {
            // 1. 30 refreshes shortly before an hour boundary (t=3590), 31st refused at t=3595 -> untallied
            for ($i = 0; $i < 30; $i++) {
                $this->assertLessThanOrEqual(30, Antispam::tally($keys['boundary'], 'oauth-refresh', 3600, true, 3590.0));
            }
            $this->assertGreaterThan(30, Antispam::tally($keys['boundary'], 'oauth-refresh', 3600, true, 3595.0));
            Antispam::untally($keys['boundary'], 'oauth-refresh', 3600, 3595.0);
            $wait = Antispam::retryAfter($keys['boundary'], 'oauth-refresh', 3600, 30, 3595.0);
            $this->assertGreaterThanOrEqual(6, $wait, 'at exact boundary (t=3600) weight is still 1.0, so retry needs > 5s');
            $this->assertLessThanOrEqual(3600, $wait);
            $this->assertLessThanOrEqual(30, Antispam::tally($keys['boundary'], 'oauth-refresh', 3600, true, 3595.0 + $wait), 'retrying after Retry-After must succeed');

            // 2. Overfull previous bucket (>30 attempts without untally before boundary): Retry-After waits for decay in next hour
            for ($i = 0; $i < 35; $i++) {
                Antispam::tally($keys['overfull'], 'oauth-refresh', 3600, true, 3590.0);
            }
            $waitOver = Antispam::retryAfter($keys['overfull'], 'oauth-refresh', 3600, 30, 3595.0);
            $this->assertGreaterThan(5, $waitOver, 'must wait past the hour boundary for the previous bucket weight to decay');
            $this->assertLessThanOrEqual(30, Antispam::tally($keys['overfull'], 'oauth-refresh', 3600, true, 3595.0 + $waitOver), 'retrying after Retry-After succeeds even for an overfull bucket');

            // 3. Mid-window sliding overflow (20 in previous hour + 14 allowed in current hour, 15th refused at elapsed=600s)
            for ($i = 0; $i < 20; $i++) {
                Antispam::tally($keys['mid'], 'oauth-refresh', 3600, true, 1800.0);
            }
            for ($i = 0; $i < 14; $i++) {
                $this->assertLessThanOrEqual(30, Antispam::tally($keys['mid'], 'oauth-refresh', 3600, true, 4200.0));
            }
            $this->assertGreaterThan(30, Antispam::tally($keys['mid'], 'oauth-refresh', 3600, true, 4200.0));
            Antispam::untally($keys['mid'], 'oauth-refresh', 3600, 4200.0);
            $waitMid = Antispam::retryAfter($keys['mid'], 'oauth-refresh', 3600, 30, 4200.0);
            $this->assertGreaterThanOrEqual(1, $waitMid);
            $this->assertLessThan(300, $waitMid, 'mid-window wait reflects sliding decay (~121s), not the full remaining 3000s');
            $this->assertLessThanOrEqual(30, Antispam::tally($keys['mid'], 'oauth-refresh', 3600, true, 4200.0 + $waitMid), 'retrying after mid-window Retry-After must succeed');
        } finally {
            foreach ($keys as $key) {
                $hash = substr(hash('sha256', $key), 0, 24);
                foreach (glob($folder . '/oauth-refresh-*-' . $hash) ?: [] as $file) {
                    @unlink($file);
                }
            }
        }
    }
}
