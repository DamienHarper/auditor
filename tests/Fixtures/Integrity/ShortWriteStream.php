<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Fixtures\Integrity;

/**
 * A file that takes 10 bytes, then no more (a full disk); it can be truncated, or refuse to be opened.
 */
final class ShortWriteStream
{
    public const string SCHEME = 'dhshortwrite';

    public static string $written = '';

    public static bool $opens = true;

    public static bool $truncates = true;

    /**
     * @var resource
     */
    public $context;

    public function stream_open(string $path, string $mode): bool
    {
        self::$written = '';

        return self::$opens;
    }

    /**
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0o100_644, 'size' => 0];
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
        return ['size' => mb_strlen(self::$written)];
    }

    public function stream_write(string $data): int
    {
        $bytes = mb_substr($data, 0, max(0, 10 - mb_strlen(self::$written)));
        self::$written .= $bytes;

        return mb_strlen($bytes);
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void {}
}
