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
 * The file is created once, empty, by the person who sets the copy up: a checkpoint is never appended to a file
 * that does not exist, so that a copy that was deleted is noticed (the publication fails, the verification reports
 * the table) instead of being written again from the database, whose checkpoints may have been deleted too.
 *
 * `audit:verify --anchor=<file>` compares the checkpoints of the database with this copy.
 *
 * @see NdjsonCheckpointLogTest
 */
final readonly class NdjsonCheckpointLog implements CheckpointPublisherInterface
{
    private LogPosition $position;

    public function __construct(private string $path)
    {
        $this->position = new LogPosition();
    }

    /**
     * @throws \RuntimeException when the file does not exist or cannot be written
     * @throws \JsonException
     */
    public function publish(Checkpoint $checkpoint): void
    {
        $line = json_encode(['id' => $checkpoint->id, ...$checkpoint->toRow()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

        $missing = \sprintf('The checkpoint log "%s" does not exist: create it empty once, when the copy is set up (a copy that was deleted is not written again from the database).', $this->path);
        clearstatcache(true, $this->path);
        $before = $this->exists() ? @stat($this->path) : false;
        if (false === $before) {
            throw new \RuntimeException($missing);
        }

        // appended to (an append-only file accepts nothing else), which creates a file that does not exist
        $handle = @fopen($this->path, 'a');
        if (false === $handle) {
            throw new \RuntimeException(\sprintf('The checkpoint log "%s" cannot be opened for writing.', $this->path));
        }

        // deleted since: the file this opening created is taken away, so that an empty copy does not pass for the
        // copy that was deleted
        $opened = fstat($handle);
        if (\is_array($opened) && ($opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev'])) {
            fclose($handle);
            if (0 === $opened['size']) {
                @unlink($this->path);
            }

            throw new \RuntimeException($missing);
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException(\sprintf('The checkpoint log "%s" cannot be locked.', $this->path));
            }

            // the end of a line that a failed write left (one that could not be taken back) makes the copy unreadable:
            // refused, as its reading is, rather than appended to as if it were whole
            $stat = fstat($handle);
            $size = \is_array($stat) ? max(0, $stat['size']) : null;
            if ($size > 0 && "\n" !== self::lastByte($this->path)) {
                throw new \RuntimeException(\sprintf('The checkpoint log "%s" ends with an incomplete line (a write failed and could not be taken back): keep the file as evidence, and publish to a new one.', $this->path));
            }

            // every byte, or a failure: a short write (a full disk) must not pass for a published checkpoint, and the
            // part written is taken back where the storage allows it, so that the file stays readable
            for ($written = 0, $length = mb_strlen($line, '8bit'); $written < $length; $written += $bytes) {
                $bytes = fwrite($handle, mb_substr($line, $written, null, '8bit'));
                if (false === $bytes || 0 === $bytes) {
                    if (null !== $size && $written > 0) {
                        @ftruncate($handle, $size);
                    }

                    throw new \RuntimeException(\sprintf('The checkpoint log "%s" cannot be written.', $this->path));
                }
            }

            // written to the storage, not only to the buffers of PHP and of the system: a write error of a network
            // file system often shows only then (fsync() is for local files, a stream wrapper reports on flush)
            if (!fflush($handle) || ('plainfile' === stream_get_meta_data($handle)['wrapper_type'] && !fsync($handle))) {
                throw new \RuntimeException(\sprintf('The checkpoint log "%s" cannot be written.', $this->path));
            }
        } finally {
            flock($handle, LOCK_UN);
            $closed = fclose($handle);
        }

        // or on close
        if (!$closed) {
            throw new \RuntimeException(\sprintf('The checkpoint log "%s" cannot be written.', $this->path));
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

        try {
            // a checkpoint being appended is read once it is written whole
            if (!flock($handle, LOCK_SH)) {
                throw new InvalidArgumentException(\sprintf('The checkpoint log "%s" cannot be locked.', $this->path));
            }

            return iterator_to_array($this->checkpoints($handle, new LogPosition()), false);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Whether the file exists: it is created once, empty, when the copy is set up.
     */
    public function exists(): bool
    {
        return is_file($this->path);
    }

    /**
     * Appends the checkpoints that the file does not hold yet (those whose publication failed), and returns them. The
     * file must exist: a copy that was deleted is not written again from the database, whose checkpoints may have
     * been deleted too.
     *
     * @param iterable<Checkpoint> $checkpoints
     *
     * @return list<Checkpoint>
     *
     * @throws InvalidArgumentException when the file cannot be read
     * @throws \RuntimeException        when it cannot be written
     * @throws \JsonException
     */
    public function publishMissing(iterable $checkpoints): array
    {
        $this->readAppended();
        $published = [];
        foreach ($checkpoints as $checkpoint) {
            if (!isset($this->position->keys[self::key($checkpoint)])) {
                $this->publish($checkpoint);
                $this->position->keys[self::key($checkpoint)] = true;
                $published[] = $checkpoint;
            }
        }

        return $published;
    }

    /**
     * Reads the lines appended since the last call (of the same instance): the whole file at the first call, or once
     * it was replaced (another file) or truncated, so that a run that publishes the missing checkpoints of each table
     * reads the file once.
     *
     * @throws InvalidArgumentException when the file cannot be read, or a line is not a checkpoint
     */
    private function readAppended(): void
    {
        $handle = @fopen($this->path, 'r');
        if (false === $handle) {
            throw new InvalidArgumentException(\sprintf('The checkpoint log "%s" cannot be read.', $this->path));
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                throw new InvalidArgumentException(\sprintf('The checkpoint log "%s" cannot be locked.', $this->path));
            }

            $stat = fstat($handle);
            $position = $this->position;
            if (!\is_array($stat) || $stat['dev'] !== $position->device || $stat['ino'] !== $position->inode || $stat['size'] < $position->offset) {
                $position->device = \is_array($stat) ? $stat['dev'] : null;
                $position->inode = \is_array($stat) ? $stat['ino'] : null;
                $position->offset = 0;
                $position->lines = 0;
                $position->keys = [];
            }

            // read from a copy, kept once every line is read: a line that is not a checkpoint is refused at each call
            $read = clone $position;
            foreach ($this->checkpoints($handle, $read) as $checkpoint) {
                $read->keys[self::key($checkpoint)] = true;
            }

            [$position->offset, $position->lines, $position->keys] = [$read->offset, $read->lines, $read->keys];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The checkpoints of the lines from the offset of $position, which follows them (offset and number of lines).
     *
     * @param resource $handle
     *
     * @return \Generator<int, Checkpoint>
     *
     * @throws InvalidArgumentException when a line is not a checkpoint
     */
    private function checkpoints(mixed $handle, LogPosition $position): \Generator
    {
        if ($position->offset > 0 && 0 !== fseek($handle, $position->offset)) {
            throw new InvalidArgumentException(\sprintf('The checkpoint log "%s" cannot be read.', $this->path));
        }

        while (false !== ($line = fgets($handle))) {
            $number = ++$position->lines;
            $position->offset = (int) ftell($handle);
            if ('' === mb_trim($line)) {
                continue;
            }

            $row = json_decode($line, true);
            if (!\is_array($row)) {
                throw new InvalidArgumentException(\sprintf('Line %d of the checkpoint log "%s" is not JSON: it was changed, or a write failed. Keep the file as evidence, and publish to a new one.', $number, $this->path));
            }

            try {
                /** @var array<string, mixed> $row */
                $checkpoint = Checkpoint::fromRow($row);
            } catch (InvalidArgumentException $invalidArgumentException) {
                throw new InvalidArgumentException(\sprintf('Line %d of the checkpoint log "%s" is not a checkpoint: %s', $number, $this->path, $invalidArgumentException->getMessage()), 0, $invalidArgumentException);
            }

            yield $checkpoint;
        }
    }

    /**
     * A checkpoint as the verification matches it with its copy: its table and id.
     */
    private static function key(Checkpoint $checkpoint): string
    {
        return mb_strtolower($checkpoint->auditTable).'#'.($checkpoint->id ?? $checkpoint->hash());
    }

    private static function lastByte(string $path): ?string
    {
        $handle = @fopen($path, 'r');
        if (false === $handle) {
            return null;
        }

        try {
            return 0 === fseek($handle, -1, SEEK_END) && false !== ($byte = fread($handle, 1)) ? $byte : null;
        } finally {
            fclose($handle);
        }
    }
}
