<?php

declare(strict_types=1);

namespace DH\Auditor\Exception;

use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Tests\Exception\CheckpointDispatchExceptionTest;

/**
 * Thrown by a provider when a listener of CheckpointCreatedEvent fails: the checkpoint is stored (its transaction is
 * committed), only its publication failed. The listener's exception is the previous one.
 *
 * @see CheckpointDispatchExceptionTest
 */
final class CheckpointDispatchException extends \RuntimeException
{
    /**
     * @param list<string> $statements the SQL statements run with the checkpoint, by the operations that report them
     *                                 (a prune: the entries are deleted all the same)
     */
    public function __construct(public readonly Checkpoint $checkpoint, \Throwable $previous, public readonly array $statements = [])
    {
        parent::__construct(\sprintf(
            'The %s checkpoint%s of the audit table "%s" is stored, but a listener of CheckpointCreatedEvent failed: %s',
            $checkpoint->kind->value,
            null === $checkpoint->id ? '' : ' #'.$checkpoint->id,
            $checkpoint->auditTable,
            $previous->getMessage(),
        ), 0, $previous);
    }

    /**
     * The same failure, with the SQL statements run with the checkpoint.
     *
     * @param list<string> $statements
     */
    public function withStatements(array $statements): self
    {
        $previous = $this->getPrevious();
        \assert($previous instanceof \Throwable);

        return new self($this->checkpoint, $previous, $statements);
    }
}
