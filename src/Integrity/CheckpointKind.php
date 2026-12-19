<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

/**
 * What a checkpoint of a chained audit table attests.
 */
enum CheckpointKind: string
{
    /**
     * The chain ended with the entry of entryId, whose hash was entryHash.
     */
    case Seal = 'seal';

    /**
     * The entries before entryId were deleted on purpose (retention): the chain now starts after entryHash, the hash
     * of the last deleted entry. entryId is null when no entry was kept.
     */
    case Prune = 'prune';

    /**
     * The entry of entryId, whose hash is entryHash, was rewritten on purpose (erasure): its content now hashes to the
     * "redacted_hash" of the data. The chain itself is not computed again.
     */
    case Redaction = 'redaction';
}
