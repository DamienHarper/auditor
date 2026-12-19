<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Fixtures\Integrity;

/**
 * A file that takes 10 bytes, then no more (a full disk); it can be truncated, or refuse to be opened. As a stream
 * wrapper (an object storage mounted by a library), it cannot be synced.
 */
final class ShortWriteStream
{
    public const string SCHEME = 'dhshortwrite';

    public static string $written = '';

    public static bool $opens = true;

    /**
     * Bytes the file takes before it is full.
     */
    public static int $capacity = 10;

    /**
     * Whether the storage accepts what was written (an object storage uploads on flush).
     */
    public static bool $flushes = true;

    public static bool $truncates = true;

    /**
     * Whether the file is deleted between its stat and its opening (which creates another one).
     */
    public static bool $recreated = false;

    public static bool $unlinked = false;

    /**
     * Whether the file opened is on another device (same inode number).
     */
    public static bool $otherDevice = false;

    /**
     * What the file holds when it is opened.
     */
    public static string $initial = '';

    /**
     * @var resource
     */
    public $context;

    public function stream_open(string $path, string $mode): bool
    {
        self::$written = self::$initial;

        return self::$opens;
    }

    /**
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0o100_644, 'size' => 0, 'ino' => 1, 'dev' => 1];
    }

    public function unlink(string $path): bool
    {
        self::$unlinked = true;

        return true;
    }

    public function stream_truncate(int $size): bool
    {
        if (self::$truncates) {
            self::$written = mb_substr(self::$written, 0, $size);
        }

        return self::$truncates;
    }

    public function stream_lock(int $operation): bool
    {
        return true;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return ['size' => mb_strlen(self::$written), 'ino' => self::$recreated ? 2 : 1, 'dev' => self::$otherDevice ? 2 : 1];
    }

    public function stream_write(string $data): int
    {
        $bytes = mb_substr($data, 0, max(0, self::$capacity - mb_strlen(self::$written)));
        self::$written .= $bytes;

        return mb_strlen($bytes);
    }

    public function stream_flush(): bool
    {
        return self::$flushes;
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_close(): void {}
}
