<?php

declare(strict_types=1);

namespace Talea\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use Talea\Core\Settings;
use Talea\Core\Suppression;
use Talea\Core\Vault;
use Talea\Tests\Support\DatabaseTestCase;

/** The table of one-way fingerprints of erased, unsubscribed and bounced addresses (Core\Suppression). */
#[CoversClass(Suppression::class)]
final class SuppressionTest extends DatabaseTestCase
{
    public function testAnAddressIsStoredOnlyAsAFingerprint(): void
    {
        $db = $this->db();
        $this->assertTrue(Suppression::add($db, 'Jane.Doe@Example.com', Suppression::ERASED, '2026-12-01 10:00:00'));
        $rows = $db->all('SELECT * FROM {suppressions}');
        $this->assertCount(1, $rows);
        $this->assertSame(['fingerprint', 'reason', 'created_at'], array_keys($rows[0]), 'no column could hold an address');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $rows[0]['fingerprint']);
        $this->assertSame('erased', $rows[0]['reason']);
        $this->assertSame('2026-12-01 10:00:00', $rows[0]['created_at']);
        $this->assertStringNotContainsStringIgnoringCase('jane', (string) json_encode($rows), 'the address is nowhere in the row');
        $this->assertStringNotContainsStringIgnoringCase('example', (string) json_encode($rows));
    }

    public function testHasIgnoresCaseAndSpacesAndTellsAddressesApart(): void
    {
        $db = $this->db();
        Suppression::add($db, 'jane@example.com', Suppression::UNSUBSCRIBED);
        $this->assertTrue(Suppression::has($db, '  Jane@Example.COM '));
        $this->assertTrue(Suppression::has($db, 'jane@example.com', Suppression::UNSUBSCRIBED));
        $this->assertFalse(Suppression::has($db, 'jane@example.com', Suppression::ERASED), 'another reason');
        $this->assertFalse(Suppression::has($db, 'john@example.com'));
        $this->assertFalse(Suppression::has($db, 'not an address'));
        $this->assertFalse(Suppression::add($db, 'not an address', Suppression::ERASED), 'only an address can be kept');
        $this->assertSame(1, (int) $db->value('SELECT COUNT(*) FROM {suppressions}'));
    }

    public function testAnUnknownReasonIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Suppression::add($this->db(), 'jane@example.com', 'because');
    }

    public function testTheSameReasonTwiceKeepsOneRowWithTheLaterDate(): void
    {
        $db = $this->db();
        Suppression::add($db, 'jane@example.com', Suppression::ERASED, '2026-01-01 00:00:00');
        Suppression::add($db, 'jane@example.com', Suppression::ERASED, '2026-03-01 00:00:00');
        Suppression::add($db, 'jane@example.com', Suppression::BOUNCED, '2026-02-01 00:00:00');
        $this->assertSame(2, (int) $db->value('SELECT COUNT(*) FROM {suppressions}'), 'one row per reason');
        $this->assertSame(['erased' => '2026-03-01 00:00:00', 'bounced' => '2026-02-01 00:00:00'], array_map(strval(...), Suppression::entries($db, 'jane@example.com')));
    }

    public function testForgetRemovesOneReasonOrAll(): void
    {
        $db = $this->db();
        Suppression::add($db, 'jane@example.com', Suppression::UNSUBSCRIBED);
        Suppression::add($db, 'jane@example.com', Suppression::BOUNCED);
        Suppression::add($db, 'john@example.com', Suppression::UNSUBSCRIBED);
        $this->assertSame(1, Suppression::forget($db, 'jane@example.com', Suppression::UNSUBSCRIBED));
        $this->assertTrue(Suppression::has($db, 'jane@example.com', Suppression::BOUNCED));
        $this->assertSame(1, Suppression::forget($db, 'jane@example.com'));
        $this->assertFalse(Suppression::has($db, 'jane@example.com'));
        $this->assertTrue(Suppression::has($db, 'john@example.com'), 'another address is untouched');
        $this->assertSame(0, Suppression::forget($db, 'nonsense'));
    }

    public function testTheKeyIsCreatedOnceAndDecidesTheFingerprint(): void
    {
        $db = $this->db();
        $first = Suppression::fingerprint($db, 'jane@example.com');
        $this->assertSame($first, Suppression::fingerprint($db, 'JANE@example.com'), 'the same key, the same fingerprint');
        $this->assertNotSame('', (new Settings($db))->raw('suppression_key'), 'the key is kept in the settings (sealed while TALEA_SECRET_KEY is set)');
        (new Settings($db))->set('suppression_key', bin2hex(random_bytes(32)));
        $this->assertNotSame($first, Suppression::fingerprint($db, 'jane@example.com'), 'a fingerprint of another key does not match: the address cannot be recovered without the key');
        $this->assertNull(Suppression::fingerprint($db, 'x'));
    }

    public function testListedGivesTheFingerprintsOfOneReason(): void
    {
        $db = $this->db();
        Suppression::add($db, 'jane@example.com', Suppression::ERASED, '2026-05-01 00:00:00');
        Suppression::add($db, 'john@example.com', Suppression::UNSUBSCRIBED, '2026-06-01 00:00:00');
        $this->assertSame([Suppression::fingerprint($db, 'jane@example.com') => '2026-05-01 00:00:00'], Suppression::listed($db, Suppression::ERASED));
        $this->assertSame([Suppression::fingerprint($db, 'john@example.com') => '2026-06-01 00:00:00'], Suppression::listed($db, Suppression::UNSUBSCRIBED));
        $this->assertSame([], Suppression::listed($db, Suppression::BOUNCED));
    }

    public function testAKeyThatCannotBeOpenedIsNeverReplacedAndNothingBreaks(): void
    {
        $db = $this->db();
        (new Settings($db))->setStored('suppression_key', Vault::PREFIX . base64_encode(random_bytes(60))); // sealed with a key that is not in use
        $before = (new Settings($db))->raw('suppression_key');

        $this->assertNull(Suppression::fingerprint($db, 'jane@example.com'), 'no fingerprint without the key');
        $this->assertFalse(Suppression::add($db, 'jane@example.com', Suppression::ERASED), 'nothing is remembered, nothing is thrown');
        $this->assertFalse(Suppression::has($db, 'jane@example.com'));
        $this->assertSame([], Suppression::entries($db, 'jane@example.com'));
        $this->assertSame($before, (new Settings($db))->raw('suppression_key'), 'the stored key is not overwritten by a new one');
        $this->assertSame(0, (int) $db->value('SELECT COUNT(*) FROM {suppressions}'));
        $this->assertSame(1, (int) $db->value("SELECT COUNT(*) FROM {events} WHERE type = 'suppression.key_unreadable'"), 'the failure is logged once, not once per call');
        $this->assertSame('error', Vault::status(new Settings($db))[0], 'System status flags the secret that cannot be read');
    }

    public function testAKeyThatTheRowHoldsEmptyIsMadeAndAnExistingOneIsKeptByASecondReader(): void
    {
        $db = $this->db();
        $db->run("DELETE FROM {settings} WHERE name = 'suppression_key'");
        $db->run("INSERT INTO {settings} (name, value) VALUES ('suppression_key', '')");
        $first = Suppression::fingerprint($db, 'jane@example.com');
        $this->assertNotNull($first);
        $stored = (new Settings($db))->raw('suppression_key');
        $this->assertNotSame('', $stored, 'an empty row is filled');
        // a second process that read the setting as empty before the first one wrote it: its insert is ignored, it reads the first key
        $db->insertIgnore('settings', ['name' => 'suppression_key', 'value' => 'a key that lost the race']);
        $this->assertSame($first, Suppression::fingerprint($db, 'jane@example.com'));
        $this->assertSame($stored, (new Settings($db))->raw('suppression_key'));
    }
}
