<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\IntegrityStatusTest;

/**
 * What can be told of the integrity of a chained audit table without verifying it: its last verification record, its
 * last seal, the entries written since. Readers build it from the stored records and checkpoints (see
 * IntegrityStatusReaderInterface), for a viewer or an agent: it follows the verification, it proves nothing by itself.
 *
 * @see IntegrityStatusTest
 */
final readonly class IntegrityStatus
{
    /**
     * Entries written after the last seal that readers count at most: one more means "more than that" (see
     * hasMoreUnsealedEntries()), so that a table never sealed is not counted whole.
     */
    public const int UNSEALED_COUNT_LIMIT = 10_000;

    public ?SignatureStatus $verificationSignature;

    /**
     * When the latest recorded verification started: later than the last verification when that one is a failure that
     * the verifications from the last seal recorded since do not clear (see VerificationRecord::prevailsOver()).
     */
    public ?\DateTimeImmutable $lastRunAt;

    /**
     * @param string                  $entity                FQCN of the audited entity
     * @param string                  $auditTable            name of its audit table
     * @param null|VerificationRecord $lastVerification      last verification of the table, null when none was recorded
     * @param null|SignatureStatus    $verificationSignature signature of that record, checked with the verify keys;
     *                                                       null when it is signed and the reader has no key to check
     *                                                       it (by default: Unsigned for a record without signature,
     *                                                       null without record)
     * @param null|Checkpoint         $lastSeal              last seal of the table, null when it was never sealed
     * @param int                     $unsealedEntries       number of entries written after the last seal (all of
     *                                                       them when it was never sealed), up to
     *                                                       UNSEALED_COUNT_LIMIT + 1
     * @param bool                    $adoptionInProgress    whether an adoption of the existing entries is unfinished
     * @param null|\DateTimeImmutable $lastRunAt             when the latest recorded verification started (by
     *                                                       default, and at the earliest, the date of the last
     *                                                       verification)
     *
     * @throws InvalidArgumentException when the record or the seal is the one of another table, or the seal is a
     *                                  checkpoint of another kind
     */
    public function __construct(
        public string $entity,
        public string $auditTable,
        public ?VerificationRecord $lastVerification = null,
        ?SignatureStatus $verificationSignature = null,
        public ?Checkpoint $lastSeal = null,
        public int $unsealedEntries = 0,
        public bool $adoptionInProgress = false,
        ?\DateTimeImmutable $lastRunAt = null,
    ) {
        if (($lastVerification instanceof VerificationRecord && !$lastVerification->isOf($auditTable)) || ($lastSeal instanceof Checkpoint && mb_strtolower($lastSeal->auditTable) !== mb_strtolower($auditTable))) {
            throw new InvalidArgumentException(\sprintf('The verification record and the seal of an integrity status must be those of the "%s" table.', $auditTable));
        }

        if ($lastSeal instanceof Checkpoint && CheckpointKind::Seal !== $lastSeal->kind) {
            throw new InvalidArgumentException(\sprintf('The last seal of an integrity status must be a checkpoint of the "%s" kind.', CheckpointKind::Seal->value));
        }

        // unsigned as CheckpointSigner::verify() tells it
        $unsigned = $lastVerification instanceof VerificationRecord && (null === $lastVerification->signature || '' === $lastVerification->signature || null === $lastVerification->keyId);
        $this->verificationSignature = $verificationSignature ?? ($unsigned ? SignatureStatus::Unsigned : null);
        // never before the record that tells the state, which started a run too
        $lastRunAt = $lastRunAt?->setTimezone(new \DateTimeZone('UTC'));
        $this->lastRunAt = $lastVerification instanceof VerificationRecord && (!$lastRunAt instanceof \DateTimeImmutable || $lastRunAt < $lastVerification->verifiedAt) ? $lastVerification->verifiedAt : $lastRunAt;
    }

    /**
     * The state the last verification record tells, unless its signature cannot be trusted. A signature the reader
     * cannot check (no verify key) is not held against the record.
     */
    public function state(): IntegrityState
    {
        if (!$this->lastVerification instanceof VerificationRecord) {
            return IntegrityState::NotVerified;
        }

        if (\in_array($this->verificationSignature, [SignatureStatus::Invalid, SignatureStatus::UnknownKey, SignatureStatus::UnsupportedAlgorithm], true)) {
            return IntegrityState::Untrusted;
        }

        return $this->lastVerification->valid ? IntegrityState::Verified : IntegrityState::Failed;
    }

    /**
     * Whether more than UNSEALED_COUNT_LIMIT entries were written after the last seal: $unsealedEntries is a lower bound.
     */
    public function hasMoreUnsealedEntries(): bool
    {
        return $this->unsealedEntries > self::UNSEALED_COUNT_LIMIT;
    }

    /**
     * Whether the entry $entryId is covered by the last seal: chained (not before the first entry of the chain, as the
     * last verification record tells it) and not after the entry the seal is about, so that a change of it would break
     * the signed hash of that seal. False unless the last verification record is trusted and found the table intact
     * (it alone knows where the chain starts; after a violation, an entry of the range may be the one changed), and
     * while an adoption is unfinished (old entries are being chained).
     */
    public function isSealed(int $entryId): bool
    {
        $first = $this->lastVerification?->firstEntryId;

        return null !== $first && null !== $this->lastSeal?->entryId && !$this->adoptionInProgress && IntegrityState::Verified === $this->state()
            && $entryId >= $first && $entryId <= $this->lastSeal->entryId;
    }

    /**
     * The status without any hash, key or signature, for a page or an agent ("timestamped": the last seal carries a
     * timestamp token, not checked here). The counts by kind are PHP arrays: cast them to objects before encoding to
     * JSON, where an empty one would be a list.
     *
     * @return array{entity: string, table: string, state: string, last_verification: null|array{verified_at: string, valid: bool, violation_count: int, violations: array<string, int>, notices: array<string, int>, entries: int, from_last_seal: bool, anchored: bool, signature: ?string}, last_seal: null|array{sealed_at: string, entry_id: ?int, timestamped: bool}, unsealed_entries: int, more_unsealed_entries: bool, adoption_in_progress: bool, last_run_at: ?string}
     */
    public function toArray(): array
    {
        $verification = $this->lastVerification;

        return [
            'entity' => $this->entity,
            'table' => $this->auditTable,
            'state' => $this->state()->value,
            'last_verification' => $verification instanceof VerificationRecord ? [
                'verified_at' => $verification->verifiedAt->format(\DateTimeInterface::ATOM),
                'valid' => $verification->valid,
                'violation_count' => $verification->violationCount,
                'violations' => $verification->violations,
                'notices' => $verification->notices,
                'entries' => $verification->entries,
                'from_last_seal' => $verification->fromLastSeal,
                'anchored' => $verification->anchored,
                'signature' => $this->verificationSignature?->value,
            ] : null,
            'last_seal' => $this->lastSeal instanceof Checkpoint ? [
                'sealed_at' => $this->lastSeal->createdAt->format(\DateTimeInterface::ATOM),
                'entry_id' => $this->lastSeal->entryId,
                'timestamped' => [] !== $this->lastSeal->timestamps,
            ] : null,
            'unsealed_entries' => min($this->unsealedEntries, self::UNSEALED_COUNT_LIMIT),
            'more_unsealed_entries' => $this->hasMoreUnsealedEntries(),
            'adoption_in_progress' => $this->adoptionInProgress,
            'last_run_at' => $this->lastRunAt?->format(\DateTimeInterface::ATOM),
        ];
    }
}
