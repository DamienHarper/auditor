<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Anchor;

/**
 * Where NdjsonCheckpointLog::publishMissing() stopped reading a file (its offset and the number of lines read), and
 * the checkpoints it read up to there: the next call reads the lines appended since.
 *
 * @internal
 */
final class LogPosition
{
    /**
     * @param array<string, true> $keys the checkpoints read, by NdjsonCheckpointLog::key()
     */
    public function __construct(
        public ?int $device = null,
        public ?int $inode = null,
        public int $offset = 0,
        public int $lines = 0,
        public array $keys = [],
    ) {}
}
