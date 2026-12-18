<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

/**
 * What the verification of a chained audit table found.
 */
enum ViolationKind: string
{
    /**
     * The content of an entry no longer gives its hash: the entry was modified.
     */
    case ModifiedEntry = 'modified_entry';

    /**
     * The previous hash of an entry is not the hash of the entry before it: entries were deleted, inserted or
     * reordered.
     */
    case BrokenLink = 'broken_link';

    /**
     * An entry has no hash, or an unreadable one, although the chain had started: it was written around the chain.
     */
    case UnchainedEntry = 'unchained_entry';

    /**
     * The chain does not end with the hash of its head (the last hash written): entries at its end were deleted.
     */
    case HeadMismatch = 'head_mismatch';

    /**
     * A checkpoint names an entry that is missing, or whose hash differs.
     */
    case CheckpointMismatch = 'checkpoint_mismatch';

    /**
     * A checkpoint does not carry the hash of the previous checkpoint of the table: checkpoints were deleted or
     * modified.
     */
    case BrokenCheckpointChain = 'broken_checkpoint_chain';

    case InvalidSignature = 'invalid_signature';

    /**
     * A checkpoint is signed with a key that is not among the verify keys.
     */
    case UnknownKey = 'unknown_key';

    /**
     * A checkpoint is signed with an algorithm this version cannot verify: it was written by a newer version, or
     * tampered with.
     */
    case UnsupportedAlgorithm = 'unsupported_algorithm';

    /**
     * A checkpoint is not signed although verify keys are configured.
     */
    case UnsignedCheckpoint = 'unsigned_checkpoint';

    /**
     * Notice: no verify key is configured, the signatures of the checkpoints were not checked.
     */
    case UnverifiedCheckpoints = 'unverified_checkpoints';

    /**
     * Notice: entries written before integrity was enabled on the table are not part of the chain.
     */
    case EntriesBeforeActivation = 'entries_before_activation';

    /**
     * Whether this is a notice, which does not make the verification fail.
     */
    public function isNotice(): bool
    {
        return self::UnverifiedCheckpoints === $this || self::EntriesBeforeActivation === $this;
    }
}
