<?php

declare(strict_types=1);

namespace DH\Auditor\Event;

use DH\Auditor\Integrity\Checkpoint;

/**
 * Dispatched by a provider after it has stored an integrity checkpoint: a listener can publish it outside the
 * database (object storage with a retention lock, a timestamping authority…), which is what protects the chain
 * against someone who can also rewrite the checkpoints.
 *
 * It cannot be stopped: every listener hears it, so that a listener of the application cannot keep a checkpoint from
 * a copy, nor hide that a copy failed.
 */
final readonly class CheckpointCreatedEvent
{
    public function __construct(public Checkpoint $checkpoint) {}
}
