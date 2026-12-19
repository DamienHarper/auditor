<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity\Anchor;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Tests\Fixtures\Integrity\ShortWriteStream;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class NdjsonCheckpointLogTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir().'/dh_auditor_anchor_'.bin2hex(random_bytes(4)).'.ndjson';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testCheckpointsAreAppendedAndReadBack(): void
    {
        touch($this->path);
        $log = new NdjsonCheckpointLog($this->path);
        $first = new Checkpoint('post_audit', CheckpointKind::Seal, 3, str_repeat('a', 64), null, new \DateTimeImmutable('2026-12-17 21:00:00'), keyId: 'abcdef0123456789', signature: 'c2lnbmF0dXJl', id: 1, algorithm: 'ed25519');
        $second = new Checkpoint('comment_audit', CheckpointKind::Prune, null, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-18 08:00:00'), ['deleted' => 4], id: 2, timestamps: [new Timestamp(Timestamp::RFC3161, 'tsa', 'dG9rZW4=')]);

        $log->publish($first);
        new NdjsonCheckpointLog($this->path)->publish($second);

        $lines = file($this->path, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('{"id":1,"audit_table":"post_audit","kind":"seal"', $lines[0]);

        file_put_contents($this->path, "\n", FILE_APPEND);
        $read = $log->read();
        $this->assertCount(2, $read);
        $this->assertSame($first->toRow(), $read[0]->toRow());
        $this->assertSame(1, $read[0]->id);
        $this->assertSame($second->toRow(), $read[1]->toRow());
        $this->assertSame(2, $read[1]->id);
    }

    public function testAMissingFileCannotBeRead(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be read');

        new NdjsonCheckpointLog($this->path)->read();
    }

    public function testTheCheckpointsMissingFromTheFileArePublished(): void
    {
        $log = new NdjsonCheckpointLog($this->path);
        $this->assertFalse($log->exists());
        $first = new Checkpoint('post_audit', CheckpointKind::Seal, 3, str_repeat('a', 64), null, new \DateTimeImmutable('2026-12-17 21:00:00'), id: 1);
        $second = new Checkpoint('post_audit', CheckpointKind::Seal, 5, str_repeat('b', 64), $first->hash(), new \DateTimeImmutable('2026-12-17 22:00:00'), id: 2);
        $third = new Checkpoint('post_audit', CheckpointKind::Seal, 7, str_repeat('c', 64), $second->hash(), new \DateTimeImmutable('2026-12-17 23:00:00'), id: 3);
        // the same id in another table
        $other = new Checkpoint('Comment_Audit', CheckpointKind::Seal, 2, str_repeat('d', 64), null, new \DateTimeImmutable('2026-12-17 23:00:00'), id: 2);

        try {
            $log->publishMissing([$first]);
            $this->fail('A copy that does not exist must not be written again from the database.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('cannot be read', $invalidArgumentException->getMessage());
        }

        $this->assertFalse($log->exists());
        touch($this->path);
        $this->assertTrue($log->exists());
        $log->publish($first);
        $log->publish($third);

        $this->assertSame([$second, $other], $log->publishMissing([$first, $second, $third, $other, $second]));
        $this->assertSame([], $log->publishMissing([$first, $second, $third]));
        $this->assertSame([1, 3, 2, 2], array_map(static fn (Checkpoint $checkpoint): ?int => $checkpoint->id, $log->read()));
        $this->assertSame([], $log->publishMissing([new Checkpoint('COMMENT_AUDIT', CheckpointKind::Seal, 2, str_repeat('d', 64), null, new \DateTimeImmutable('2026-12-17 23:00:00'), id: 2)]));

        // without id, by hash
        $unsaved = new Checkpoint('post_audit', CheckpointKind::Seal, 9, str_repeat('e', 64), $third->hash(), new \DateTimeImmutable('2026-12-18 00:00:00'));
        $this->assertSame([$unsaved], $log->publishMissing([$unsaved]));
        $this->assertSame([], $log->publishMissing([$unsaved]));
    }

    public function testALineThatIsNotJsonIsRefused(): void
    {
        file_put_contents($this->path, "not json\n");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Line 1');

        new NdjsonCheckpointLog($this->path)->read();
    }

    public function testALineThatIsNotACheckpointIsRefused(): void
    {
        file_put_contents($this->path, "\n{\"id\":1}\n");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Line 2 of the checkpoint log');

        new NdjsonCheckpointLog($this->path)->read();
    }

    public function testAFileEndingWithAnIncompleteLineIsRefused(): void
    {
        // the end of a line that a failed write left, which could not be taken back: the copy cannot be read
        file_put_contents($this->path, '{"id":1,"audit_');
        $log = new NdjsonCheckpointLog($this->path);

        try {
            $log->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 2));
            $this->fail('A copy that cannot be read must not be appended to.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame(\sprintf('The checkpoint log "%s" ends with an incomplete line (a write failed and could not be taken back): keep the file as evidence, and publish to a new one.', $this->path), $runtimeException->getMessage());
        }

        $this->assertSame('{"id":1,"audit_', file_get_contents($this->path));
        $this->expectException(InvalidArgumentException::class);
        $log->read();
    }

    #[TestWith([true, 0])]
    #[TestWith([false, 10])]
    public function testAShortWriteFailsAndIsTakenBack(bool $truncates, int $left): void
    {
        stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);
        ShortWriteStream::$truncates = $truncates;

        try {
            new NdjsonCheckpointLog(ShortWriteStream::SCHEME.'://log')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
            $this->fail('A short write must fail.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertSame(\sprintf('The checkpoint log "%s://log" cannot be written.', ShortWriteStream::SCHEME), $runtimeException->getMessage());
            $this->assertSame($left, mb_strlen(ShortWriteStream::$written), 'The part written is taken back where the storage allows it.');
        } finally {
            ShortWriteStream::$truncates = true;
            stream_wrapper_unregister(ShortWriteStream::SCHEME);
        }
    }

    public function testAFileOfAStreamWrapperIsWritten(): void
    {
        // a stream wrapper cannot be synced: it reports a failed write on flush
        stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);
        ShortWriteStream::$capacity = 100_000;

        try {
            new NdjsonCheckpointLog(ShortWriteStream::SCHEME.'://log')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 3));
            $this->assertStringStartsWith('{"id":3,', ShortWriteStream::$written);
            $this->assertStringEndsWith("}\n", ShortWriteStream::$written);

            ShortWriteStream::$flushes = false;
            $this->expectExceptionObject(new \RuntimeException(\sprintf('The checkpoint log "%s://log" cannot be written.', ShortWriteStream::SCHEME)));
            new NdjsonCheckpointLog(ShortWriteStream::SCHEME.'://log')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 4));
        } finally {
            ShortWriteStream::$flushes = true;
            ShortWriteStream::$capacity = 10;
            stream_wrapper_unregister(ShortWriteStream::SCHEME);
        }
    }

    public function testAMissingFileIsNeverCreated(): void
    {
        try {
            new NdjsonCheckpointLog($this->path)->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
            $this->fail('A checkpoint must not be appended to a file that does not exist.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertStringContainsString('does not exist: create it empty once', $runtimeException->getMessage());
        }

        $this->assertFileDoesNotExist($this->path);
    }

    public function testAFileThatCannotBeOpenedFails(): void
    {
        stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);
        ShortWriteStream::$opens = false;

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('cannot be opened for writing');

            new NdjsonCheckpointLog(ShortWriteStream::SCHEME.'://log')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
        } finally {
            ShortWriteStream::$opens = true;
            stream_wrapper_unregister(ShortWriteStream::SCHEME);
        }
    }

    public function testAFileDeletedBeforeItIsOpenedIsNotCreatedAgain(): void
    {
        stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);
        ShortWriteStream::$recreated = true;
        ShortWriteStream::$unlinked = false;

        try {
            new NdjsonCheckpointLog(ShortWriteStream::SCHEME.'://log')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
            $this->fail('A checkpoint must not be appended to a file created by its opening.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertStringContainsString('does not exist: create it empty once', $runtimeException->getMessage());
            $this->assertSame('', ShortWriteStream::$written, 'Nothing is written.');
            $this->assertTrue(ShortWriteStream::$unlinked, 'The file created by the opening is taken away.');
        } finally {
            ShortWriteStream::$recreated = false;
            stream_wrapper_unregister(ShortWriteStream::SCHEME);
        }

        // another file, on another device, that another process wrote to meanwhile: not taken away
        stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);
        ShortWriteStream::$otherDevice = true;
        ShortWriteStream::$initial = '{"id":1}'."\n";
        ShortWriteStream::$unlinked = false;

        try {
            new NdjsonCheckpointLog(ShortWriteStream::SCHEME.'://log')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
            $this->fail('A checkpoint must not be appended to another file.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertStringContainsString('does not exist: create it empty once', $runtimeException->getMessage());
            $this->assertSame('{"id":1}'."\n", ShortWriteStream::$written, 'Nothing is written.');
            $this->assertFalse(ShortWriteStream::$unlinked, 'A file that holds something is left.');
        } finally {
            ShortWriteStream::$otherDevice = false;
            ShortWriteStream::$initial = '';
            stream_wrapper_unregister(ShortWriteStream::SCHEME);
        }

        // the same file: written
        stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);
        ShortWriteStream::$unlinked = false;

        try {
            new NdjsonCheckpointLog(ShortWriteStream::SCHEME.'://log')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
            $this->fail('The stream takes 10 bytes only.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertStringContainsString('cannot be written', $runtimeException->getMessage());
            $this->assertFalse(ShortWriteStream::$unlinked);
        } finally {
            stream_wrapper_unregister(ShortWriteStream::SCHEME);
        }
    }

    public function testAFileReplacedByAnotherProcessIsWritten(): void
    {
        touch($this->path);
        $log = new NdjsonCheckpointLog($this->path);
        $this->assertTrue($log->exists());
        // replaced by another process (a rotation): what this one read of it is stale
        $other = $this->path.'.new';
        touch($other);
        shell_exec(\sprintf('mv %s %s', escapeshellarg($other), escapeshellarg($this->path)));

        $log->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 1));

        $this->assertCount(1, $log->read());
    }
}
