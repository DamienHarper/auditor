<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Exception;

use DH\Auditor\Exception\CheckpointDispatchException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\EntryHasher;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class CheckpointDispatchExceptionTest extends TestCase
{
    public function testTheStoredCheckpointAndTheListenerFailureAreKept(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 7, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 3);
        $failure = new \RuntimeException('Unreachable storage.');

        $exception = new CheckpointDispatchException($checkpoint, $failure);

        $this->assertSame($checkpoint, $exception->checkpoint);
        $this->assertSame($failure, $exception->getPrevious());
        $this->assertSame('The seal checkpoint #3 of the audit table "post_audit" is stored, but a listener of CheckpointCreatedEvent failed: Unreachable storage.', $exception->getMessage());
    }

    public function testACheckpointWithoutIdIsNamedByItsTable(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Prune, 7, EntryHasher::GENESIS, null, new \DateTimeImmutable());

        $this->assertStringStartsWith('The prune checkpoint of the audit table "post_audit" is stored', new CheckpointDispatchException($checkpoint, new \LogicException('x'))->getMessage());
    }

    public function testTheStatementsRunWithTheCheckpointAreKept(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Prune, 7, EntryHasher::GENESIS, null, new \DateTimeImmutable(), id: 3);
        $failure = new \RuntimeException('Unreachable storage.');
        $exception = new CheckpointDispatchException($checkpoint, $failure);
        $this->assertSame([], $exception->statements);

        $withStatements = $exception->withStatements(['DELETE FROM post_audit WHERE id < 7']);

        $this->assertSame(['DELETE FROM post_audit WHERE id < 7'], $withStatements->statements);
        $this->assertSame([$checkpoint, $failure, $exception->getMessage()], [$withStatements->checkpoint, $withStatements->getPrevious(), $withStatements->getMessage()]);
    }
}
