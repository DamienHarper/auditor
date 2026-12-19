<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Anchor;

use DH\Auditor\Integrity\Checkpoint;

/**
 * Copies each checkpoint outside the database as soon as it is stored (a file on a write-once storage, a Git
 * repository, a transparency log…), so that checkpoints deleted or rewritten in the database can be found again.
 *
 * The integrations call the publishers from a listener of CheckpointCreatedEvent: a publisher that throws makes the
 * provider throw a CheckpointDispatchException, the checkpoint stays stored.
 */
interface CheckpointPublisherInterface
{
    public function publish(Checkpoint $checkpoint): void;
}
