<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Fixtures\Integrity;

/**
 * A file that takes 10 bytes, then no more (a full disk).
 */
final class ShortWriteStream
{
    public const string SCHEME = 'dhshortwrite';

    public static string $written = '';

    /**
     * @var resource
     */
    public $context;

    public function stream_open(string $path, string $mode): bool
    {
        self::$written = '';

        return true;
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
