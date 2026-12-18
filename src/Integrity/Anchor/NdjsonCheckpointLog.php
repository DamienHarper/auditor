<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Anchor;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Tests\Integrity\Anchor\NdjsonCheckpointLogTest;

/**
 * A copy of the checkpoints in a file, one JSON object per line (the columns of the stored checkpoint and its id),
 * appended under an exclusive lock and never rewritten: the file can live on a write-once storage (a WORM volume, an
 * S3 bucket with Object Lock mounted as a file system) or be committed to a Git repository.
 *
 * `audit:verify --anchor=<file>` compares the checkpoints of the database with this copy.
 *
 * @see NdjsonCheckpointLogTest
 */
final readonly class NdjsonCheckpointLog implements CheckpointPublisherInterface
{
    public function __construct(private string $path) {}

    /**
     * @throws \RuntimeException when the file cannot be written
     * @throws \JsonException
     */
    public function publish(Checkpoint $checkpoint): void
    {
        $line = json_encode(['id' => $checkpoint->id, ...$checkpoint->toRow()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $handle = @fopen($this->path, 'a');
        if (false === $handle) {
            throw new \RuntimeException(\sprintf('The checkpoint log "%s" cannot be opened for writing.', $this->path));
        }

        try {
            if (!flock($handle, LOCK_EX) || false === fwrite($handle, $line) || !fflush($handle)) {
                throw new \RuntimeException(\sprintf('The checkpoint log "%s" cannot be written.', $this->path));
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The checkpoints of the file, of every audit table, in the order they were written.
     *
     * @return list<Checkpoint>
     *
     * @throws InvalidArgumentException when the file cannot be read, or a line is not a checkpoint
     */
    public function read(): array
    {
        $handle = @fopen($this->path, 'r');
        if (false === $handle) {
            throw new InvalidArgumentException(\sprintf('The checkpoint log "%s" cannot be read.', $this->path));
        }

        $checkpoints = [];
        $number = 0;

        try {
            while (false !== ($line = fgets($handle))) {
                ++$number;
                if ('' === mb_trim($line)) {
                    continue;
                }

                $row = json_decode($line, true);
                if (!\is_array($row)) {
                    throw new InvalidArgumentException(\sprintf('Line %d of the checkpoint log "%s" is not JSON.', $number, $this->path));
                }

                try {
                    /** @var array<string, mixed> $row */
                    $checkpoints[] = Checkpoint::fromRow($row);
                } catch (InvalidArgumentException $invalidArgumentException) {
                    throw new InvalidArgumentException(\sprintf('Line %d of the checkpoint log "%s" is not a checkpoint: %s', $number, $this->path, $invalidArgumentException->getMessage()), 0, $invalidArgumentException);
                }
            }
        } finally {
            fclose($handle);
        }

        return $checkpoints;
    }
}
