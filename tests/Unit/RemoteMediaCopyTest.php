<?php

declare(strict_types=1);

namespace Talea\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Talea\Core\RemoteBackup;

/** The rules of the incremental media copy: which files go next, which failures belong to a file and what the stored status says. */
#[CoversClass(RemoteBackup::class)]
final class RemoteMediaCopyTest extends TestCase
{
    public function testAFailedFileGoesLastAndALeftOutOneWaitsADay(): void
    {
        $pending = ['media/a' => '1:1', 'media/b' => '2:2', 'media/c' => '3:3'];
        $manifest = ['failed' => ['media/a' => ['signature' => '1:1', 'tries' => 1, 'last' => 1000], 'media/b' => ['signature' => '2:2', 'tries' => RemoteBackup::COPY_TRIES, 'last' => 1000],
            'media/c' => ['signature' => 'changed since', 'tries' => 3, 'last' => 1000], 'media/gone' => ['signature' => '9:9', 'tries' => 3, 'last' => 1000]]];
        $notes = RemoteBackup::failedNotes($manifest, $pending);
        $this->assertSame(['media/a', 'media/b'], array_keys($notes), 'a changed or deleted file starts again');

        $this->assertSame(['media/c', 'media/a'], array_keys(RemoteBackup::copyOrder($pending, $notes, 1000 + 60)));
        $this->assertSame(['media/c', 'media/a', 'media/b'], array_keys(RemoteBackup::copyOrder($pending, $notes, 1000 + RemoteBackup::GIVEN_UP_PAUSE)));
    }

    public function testOnlyARefusalOfTheFileCountsAgainstIt(): void
    {
        $this->assertSame([true, true, true, true], [RemoteBackup::s3FileRefused(403, 'AccessDenied', 0, false), RemoteBackup::s3FileRefused(400, 'KeyTooLongError', 0, false),
            RemoteBackup::s3FileRefused(500, 'InternalError', 0, false), RemoteBackup::s3FileRefused(0, '', 28, true)]);
        $this->assertSame([false, false, false, false], [RemoteBackup::s3FileRefused(0, '', 7, false), RemoteBackup::s3FileRefused(429, 'SlowDown', 0, false),
            RemoteBackup::s3FileRefused(503, 'SlowDown', 0, false), RemoteBackup::s3FileRefused(403, 'QuotaExceeded', 0, false)]);
        $this->assertSame([true, true, false, false, false], [RemoteBackup::ftpsFileRefused(25, 553, true), RemoteBackup::ftpsFileRefused(28, 0, true),
            RemoteBackup::ftpsFileRefused(25, 552, true), RemoteBackup::ftpsFileRefused(67, 530, false), RemoteBackup::ftpsFileRefused(28, 0, false)]);
    }

    public function testTheStatusSaysWhatHappened(): void
    {
        $this->assertSame(['ok', 0], [RemoteBackup::copyState('2026-10-01 10:00|ok|0')['result'], RemoteBackup::copyState('2026-10-01 10:00|ok|0')['waiting']]);
        $this->assertSame(['skipped', 2], [RemoteBackup::copyState('2026-10-01 10:00|ok, 2 file(s) could not be copied|0')['result'], RemoteBackup::copyState('2026-10-01 10:00|ok, 2 file(s) could not be copied|0')['skipped']]);
        $this->assertSame(['failed', 3], [RemoteBackup::copyState('2026-10-01 10:00|The storage rejected the upload (code 403).|3')['result'], RemoteBackup::copyState('2026-10-01 10:00|x|3')['waiting']]);
        $this->assertSame('', RemoteBackup::copyState('')['result']);
    }
}
