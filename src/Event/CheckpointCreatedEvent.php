<?php

declare(strict_types=1);

namespace DH\Auditor\Event;

use DH\Auditor\Integrity\Checkpoint;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched by a provider after it has stored an integrity checkpoint: a listener can publish it outside the
 * database (object storage with a retention lock, a timestamping authority…), which is what protects the chain
 * against someone who can also rewrite the checkpoints.
 */
final class CheckpointCreatedEvent extends Event
{
    public function __construct(public readonly Checkpoint $checkpoint) {}
}
