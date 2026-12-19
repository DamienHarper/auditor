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
     * A timestamp of a checkpoint is unreadable, about something else, or its signature is invalid: the timestamp or
     * the checkpoint was modified.
     */
    case InvalidTimestamp = 'invalid_timestamp';

    /**
     * A timestamp of a checkpoint is signed by a certificate that does not chain to a trusted one (or has expired since,
     * or cannot be found), or that is not a time-stamping certificate; and no other timestamp proves the checkpoint.
     */
    case UntrustedTimestamp = 'untrusted_timestamp';

    /**
     * A checkpoint of the copy kept outside the database (the anchor) is missing from the database, or differs:
     * checkpoints were deleted or rewritten.
     */
    case AnchorMismatch = 'anchor_mismatch';

    /**
     * The copy kept outside the database (the anchor) cannot be read, or does not exist although the table has
     * checkpoints: the table was verified without it.
     */
    case AnchorUnavailable = 'anchor_unavailable';

    /**
     * The table could not be verified (its entries or its checkpoints could not be read): nothing is proven about it.
     * Added by the integrations, so that a verification that did not run alerts as a violation does.
     */
    case Unverifiable = 'unverifiable';

    /**
     * Notice: no verify key is configured, the signatures of the checkpoints were not checked.
     */
    case UnverifiedCheckpoints = 'unverified_checkpoints';

    /**
     * Notice: entries written before integrity was enabled on the table are not part of the chain.
     */
    case EntriesBeforeActivation = 'entries_before_activation';

    /**
     * Notice: timestamps were not fully checked (no timestamp verifier or no trusted certificate configured, or a kind
     * of timestamp this version cannot verify).
     */
    case UnverifiedTimestamps = 'unverified_timestamps';

    /**
     * Notice: checkpoints of the database are not in the anchored copy (written after it, or not published).
     */
    case UnanchoredCheckpoints = 'unanchored_checkpoints';

    /**
     * Notice: timestamps are not signed by a trusted certificate (it has expired, most of the time), on checkpoints
     * that another valid timestamp proves.
     */
    case SupersededTimestamps = 'superseded_timestamps';

    /**
     * Notice: the old entries of the table are being adopted (audit:integrity:adopt): those not chained yet are
     * counted as written before the activation, and the chain since the activation starts from the genesis, until the
     * adoption is finished.
     */
    case AdoptionInProgress = 'adoption_in_progress';

    /**
     * Notice: checkpoints written after the first timestamped one have no timestamp: an authority failed (the next
     * seal timestamps them), or they were signed again (with a stolen key) and lost their timestamps.
     */
    case UntimestampedCheckpoints = 'untimestamped_checkpoints';

    /**
     * Notice: checkpoints written after the first one timestamped on time were timestamped more than a day after their
     * date (ChainVerifier::LATE_TIMESTAMP): they are proven at the date of their timestamp only. An authority that was down gives it (the next seal timestamps the
     * checkpoints it missed), and so does a checkpoint signed again with a stolen key, with its date, then timestamped
     * anew.
     */
    case LateTimestamps = 'late_timestamps';

    /**
     * Notice: checkpoints written before the first one timestamped on time were timestamped more than a day after their
     * date: they are proven at the date of their timestamp only. Timestamps added to existing checkpoints give it (an
     * authority configured since, or added once the certificate of another one expired), and so does a rewrite, with a
     * stolen key, of every checkpoint from the first one: only the anchored copy tells them apart.
     */
    case TimestampedAfterwards = 'timestamped_afterwards';

    /**
     * Notice: checkpoints are dated after their earliest valid timestamp, or before the checkpoint they follow (beyond
     * ChainVerifier::CLOCK_SKEW): a clock was wrong, or they were signed again with a stolen key and another date.
     */
    case MisdatedCheckpoints = 'misdated_checkpoints';

    /**
     * Whether this is a notice, which does not make the verification fail.
     */
    public function isNotice(): bool
    {
        return \in_array($this, [self::UnverifiedCheckpoints, self::EntriesBeforeActivation, self::UnverifiedTimestamps, self::UnanchoredCheckpoints, self::SupersededTimestamps, self::AdoptionInProgress, self::UntimestampedCheckpoints, self::LateTimestamps, self::TimestampedAfterwards, self::MisdatedCheckpoints], true);
    }
}
