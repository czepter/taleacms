<?php

declare(strict_types=1);

namespace Talea\Tests\Support;

use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\BeforeClass;

/**
 * For test classes that write into the real media/ folder or copy it as a whole (export, clone of an owner). There is one such folder,
 * so under ParaTest these classes take turns: a file one of them deletes would otherwise vanish while another one archives it.
 */
trait SharedMediaFolder
{
    /** @var resource|null */
    private static $mediaFolderLock = null;

    #[BeforeClass(1000)]
    public static function lockMediaFolder(): void
    {
        $lock = fopen(sys_get_temp_dir() . '/talea-test-media-' . md5(TALEA_ROOT) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('The media folder of the tests could not be locked.');
        }
        self::$mediaFolderLock = $lock;
    }

    /** After the class removed its files. */
    #[AfterClass(-1000)]
    public static function unlockMediaFolder(): void
    {
        if (self::$mediaFolderLock !== null) {
            fclose(self::$mediaFolderLock);
            self::$mediaFolderLock = null;
        }
    }
}
