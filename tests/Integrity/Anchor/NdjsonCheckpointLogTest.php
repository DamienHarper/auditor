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
        $log->publish($first);
        $log->publish($third);
        $this->assertTrue($log->exists());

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

    public function testTheLineOfACheckpointStartsOnALineOfItsOwn(): void
    {
        // the end of a line that a failed write left
        file_put_contents($this->path, '{"id":1,"audit_');
        new NdjsonCheckpointLog($this->path)->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 2));

        $lines = file($this->path, FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $this->assertCount(2, $lines);
        $this->assertSame('{"id":1,"audit_', $lines[0]);
        $this->assertStringStartsWith('{"id":2,', $lines[1]);
    }

    public function testAShortWriteFails(): void
    {
        stream_wrapper_register(ShortWriteStream::SCHEME, ShortWriteStream::class);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('cannot be written');

            new NdjsonCheckpointLog(ShortWriteStream::SCHEME.'://log')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
        } finally {
            $this->assertSame(10, mb_strlen(ShortWriteStream::$written), 'The first bytes were written.');
            stream_wrapper_unregister(ShortWriteStream::SCHEME);
        }
    }

    public function testAFileThatCannotBeWrittenFails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot be opened for writing');

        new NdjsonCheckpointLog(sys_get_temp_dir().'/missing-directory-'.bin2hex(random_bytes(4)).'/log.ndjson')->publish(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
    }
}
