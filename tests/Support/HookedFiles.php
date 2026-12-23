<?php

declare(strict_types=1);

namespace Talea\Tests\Support;

/**
 * Stands in for the `file` stream wrapper and does what the real one does, but runs a competing action right before one chosen
 * file operation: a race between two requests, made deterministic. during() always puts the real wrapper back.
 */
final class HookedFiles
{
    private static ?\Closure $hook = null;

    /** @var resource */
    public $context;

    /** @var resource */
    private $handle;

    /** @param 'unlink'|'write' $operation the first one on a path matching $pattern runs $competitor, then goes ahead */
    public static function during(string $operation, string $pattern, \Closure $competitor, \Closure $action): void
    {
        self::$hook = function (string $done, string $path) use ($operation, $pattern, $competitor): void {
            if ($done === $operation && preg_match($pattern, $path) === 1) {
                self::$hook = null;
                $competitor();
            }
        };
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
        try {
            $action();
        } finally {
            self::$hook = null;
            stream_wrapper_restore('file');
        }
    }

    private static function real(\Closure $call): mixed
    {
        stream_wrapper_restore('file');
        try {
            return $call();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }

    public function stream_open(string $path, string $mode): bool
    {
        if ($mode[0] !== 'r') {
            (self::$hook ?? static fn () => null)('write', $path);
        }
        $handle = self::real(static fn () => @fopen($path, $mode));
        $this->handle = $handle ?: null;

        return $handle !== false;
    }

    public function stream_read(int $length): string|false
    {
        return fread($this->handle, $length);
    }

    public function stream_write(string $data): int
    {
        return (int) fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_truncate(int $size): bool
    {
        return ftruncate($this->handle, $size);
    }

    public function stream_lock(int $operation): bool
    {
        return $operation === 0 || flock($this->handle, $operation);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path): array|false
    {
        return self::real(static fn () => @stat($path));
    }

    public function unlink(string $path): bool
    {
        (self::$hook ?? static fn () => null)('unlink', $path);

        return self::real(static fn () => @unlink($path));
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return self::real(static fn () => @mkdir($path, $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0));
    }
}
