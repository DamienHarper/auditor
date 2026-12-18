<?php

declare(strict_types=1);

namespace DH\Auditor\Exception;

use DH\Auditor\Integrity\Checkpoint;

/**
 * Thrown by a provider when a listener of CheckpointCreatedEvent fails: the checkpoint is stored (its transaction is
 * committed), only its publication failed. The listener's exception is the previous one.
 */
final class CheckpointDispatchException extends \RuntimeException
{
    public function __construct(public readonly Checkpoint $checkpoint, \Throwable $previous)
    {
        parent::__construct(\sprintf(
            'The %s checkpoint%s of the audit table "%s" is stored, but a listener of CheckpointCreatedEvent failed: %s',
            $checkpoint->kind->value,
            null === $checkpoint->id ? '' : ' #'.$checkpoint->id,
            $checkpoint->auditTable,
            $previous->getMessage(),
        ), 0, $previous);
    }
}
