<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampStatus;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Tests\Integrity\ChainVerifierTest;

/**
 * Verifies the chain of an audit table and its checkpoints, whatever the provider that wrote them.
 *
 * The provider gives the entries in id order (with their "id", "hash" and "previous_hash" columns), the checkpoints of
 * the table in the order they were written, and the hash its chain head holds. Every entry is checked once, without
 * keeping the entries in memory.
 *
 * The head is read before the entries: entries written in between continue the chain after it, the head is then the
 * hash of one of the entries read instead of the last one.
 *
 * The timestamps of the checkpoints are checked with the timestamp verifier, and the checkpoints against the copy kept
 * outside the database (the anchor) when one is given: a checkpoint of the copy must be in the database, unchanged.
 *
 * @see ChainVerifierTest
 */
final readonly class ChainVerifier
{
    /**
     * Seconds after its checkpoint beyond which the earliest timestamp of a checkpoint is late (late_timestamps).
     */
    public const int LATE_TIMESTAMP = 86_400;

    /**
     * Seconds a date of a checkpoint may be ahead of its timestamp, or behind the checkpoint before it: the clocks of
     * the hosts that write the checkpoints and of the authorities differ a little.
     */
    public const int CLOCK_SKEW = 300;

    /**
     * @param null|CheckpointSigner  $signer            verifies the signatures of the checkpoints; null when no verify key is set
     * @param null|TimestampVerifier $timestampVerifier verifies the timestamps of the checkpoints; null not to check them
     */
    public function __construct(
        private ?CheckpointSigner $signer = null,
        private ?TimestampVerifier $timestampVerifier = null,
    ) {}

    /**
     * @param iterable<array<string, mixed>> $entries     entries of the table, in id order (from the one after $from)
     * @param list<Checkpoint>               $checkpoints every checkpoint of the table, in the order they were written
     * @param null|string                    $head        hash held by the chain head of the table, read before the entries, null not to check it
     * @param null|Checkpoint                $from        seal from which to verify: the entries given follow it
     * @param null|list<Checkpoint>          $anchored    the checkpoints of the copy kept outside the database (of every table), null when there is none
     * @param null|int                       $adoption    the last old entry of an adoption in progress, null when there is none (ignored once the table has checkpoints, which an adoption refuses)
     */
    public function verify(string $auditTable, iterable $entries, array $checkpoints = [], ?string $head = null, ?Checkpoint $from = null, ?array $anchored = null, ?int $adoption = null): IntegrityReport
    {
        $report = new IntegrityReport($auditTable);
        // while old entries are adopted, they are chained from the genesis in id order: those not chained yet are still
        // written before the activation, and the chain started at the activation, after them, starts from the genesis
        // until the adoption links it after them. A table with checkpoints has no adoption in progress
        $adoption = [] === $checkpoints ? $adoption : null;
        $restart = null !== $adoption;
        // the adoption may chain more old entries while they are read: from the first one read unchained, the old
        // entries are counted as written before the activation, chained or not (they follow entries read unchained)
        $unchainedOld = false;

        // a checkpoint only names chained entries: an entry from the first one it names on cannot be unchained
        [$prunes, $redactions, $seals, $firstCheckpointedId] = $this->checkCheckpoints($report, $auditTable, $checkpoints);
        $this->checkTimestamps($report, $auditTable, $checkpoints);
        if (null !== $anchored) {
            $this->checkAnchor($report, $auditTable, $checkpoints, $anchored);
        }

        $started = $from instanceof Checkpoint;
        $report->fromSeal = null !== $from?->entryId;
        $expected = $from?->entryHash;
        $lastHash = $from?->entryHash;
        $firstEntryId = null;
        $sealSeen = [];
        $head = null === $head ? null : mb_trim($head);
        $headSeen = null !== $head && $head === $from?->entryHash;

        foreach ($entries as $entry) {
            $id = is_numeric($entry['id'] ?? null) ? (int) $entry['id'] : null;
            $hash = \is_string($entry['hash'] ?? null) ? mb_trim($entry['hash']) : '';
            $previous = \is_string($entry['previous_hash'] ?? null) ? mb_trim($entry['previous_hash']) : '';

            $old = null !== $adoption && null !== $id && $id <= $adoption;
            $unchainedOld = $old && ($unchainedOld || '' === $hash && '' === $previous);
            if ($unchainedOld || '' === $hash && '' === $previous && !$started && (null === $id || null === $firstCheckpointedId || $id < $firstCheckpointedId)) {
                ++$report->entriesBeforeActivation;

                continue;
            }

            if (!EntryHasher::isHash($hash) || !EntryHasher::isHash($previous)) {
                $report->add(new Violation(ViolationKind::UnchainedEntry, \sprintf('Entry #%s has no readable hash although the chain had started.', $id ?? '?'), $id));
                $started = true;
                $expected = null;

                continue;
            }

            if ($restart && !$old) {
                // the first entry after the old ones: the start of the chain written since the activation, not linked yet
                $restart = false;
                $started = $started && EntryHasher::GENESIS !== $previous;
            }

            if (!$started) {
                if (EntryHasher::GENESIS !== $previous && !$this->startsAfterPrune($prunes, $previous, $id)) {
                    $report->add(new Violation(ViolationKind::BrokenLink, \sprintf('The chain starts at entry #%s, which follows neither the start of the chain nor a prune checkpoint: entries were deleted.', $id ?? '?'), $id));
                }

                $started = true;
            } elseif (null !== $expected && $previous !== $expected && !(null === $firstEntryId && $expected === $from?->entryHash && $this->startsAfterPrune($this->prunesAfter($prunes, $from), $previous, $id))) {
                // (the first entry after the seal verified from may start a chain pruned since)
                $report->add(new Violation(ViolationKind::BrokenLink, \sprintf('Entry #%s does not follow the entry before it: entries were deleted, inserted or reordered.', $id ?? '?'), $id));
            }

            try {
                $computed = EntryHasher::hash($entry, $previous);
            } catch (InvalidArgumentException $invalidArgumentException) {
                $computed = null;
                $report->add(new Violation(ViolationKind::ModifiedEntry, \sprintf('Entry #%s cannot be read: %s', $id ?? '?', $invalidArgumentException->getMessage()), $id));
            }

            if (null !== $computed && $computed !== $hash) {
                if (\in_array([$hash, $computed], $redactions[$id ?? -1] ?? [], true)) {
                    ++$report->redactedEntries;
                } else {
                    $report->add(new Violation(ViolationKind::ModifiedEntry, \sprintf('Entry #%s was modified: its content no longer gives its hash.', $id ?? '?'), $id));
                }
            }

            foreach (null === $id ? [] : $seals[$id] ?? [] as $seal) {
                $sealSeen[spl_object_id($seal)] = true;
                if ($seal->entryHash !== $hash) {
                    $report->add(new Violation(ViolationKind::CheckpointMismatch, \sprintf('Checkpoint #%s sealed entry #%d with another hash: the entry or the checkpoint was modified.', $seal->id ?? '?', $id), $id, $seal->id));
                }
            }

            $firstEntryId ??= $id;
            if (null === $from?->entryId && null === $adoption) {
                // the start of the chain: a verification from a seal does not see it, nor one during an adoption, which
                // moves it
                $report->firstEntryId ??= $id;
            }
            $headSeen = $headSeen || $hash === $head;
            $expected = $hash;
            $lastHash = $hash;
            $report->lastEntryId = $id;
            ++$report->entries;
        }

        if ($report->entriesBeforeActivation > 0) {
            $report->add(new Violation(ViolationKind::EntriesBeforeActivation, \sprintf('%d entries were written before integrity was enabled: they are not part of the chain.', $report->entriesBeforeActivation)));
        }

        foreach ($seals as $entryId => $tableSeals) {
            foreach ($tableSeals as $seal) {
                if (isset($sealSeen[spl_object_id($seal)]) || $this->isBefore($seal, $from) || $this->isPruned($prunes, $seal, $firstEntryId)) {
                    continue;
                }

                $report->add(new Violation(ViolationKind::CheckpointMismatch, \sprintf('Checkpoint #%s sealed entry #%d, which is missing: entries were deleted.', $seal->id ?? '?', $entryId), $entryId, $seal->id));
            }
        }

        // An adoption in progress with no entry chained since the activation: that chain, empty, is at the genesis.
        if ($restart) {
            $lastHash = EntryHasher::GENESIS;
        }

        // Without entries, the chain ends where the last prune left it; from a stored checkpoint, where the last prune
        // stored since left it when it kept no entry (one that kept an entry deleted entries before the checkpoint)
        if (null !== $from?->id && null === $firstEntryId) {
            $emptied = array_filter($prunes, static fn (Checkpoint $prune): bool => null === $prune->entryId && $prune->id > $from->id);
            $lastHash = [] === $emptied ? $lastHash : $emptied[array_key_last($emptied)]->entryHash;
        }

        $lastHash ??= [] === $prunes ? EntryHasher::GENESIS : $prunes[array_key_last($prunes)]->entryHash;
        $report->lastHash = $lastHash;
        if (null !== $head && $head !== $lastHash && !$headSeen) {
            $report->add(new Violation(ViolationKind::HeadMismatch, 'The chain does not end with the hash of its head: entries at its end were deleted, or the head was modified.'));
        }

        return $report;
    }

    /**
     * Of the checkpoints of an audit table, in the order they were written, those that can be timestamped, and why the
     * others cannot: a timestamp would otherwise date a checkpoint modified since it was written. Each must belong to
     * the table, follow the checkpoint before it, and carry a valid signature when verify keys are set.
     *
     * @param list<Checkpoint> $checkpoints
     *
     * @return array{list<Checkpoint>, list<string>} the checkpoints to timestamp, and a message for each of the others
     */
    public function timestampable(string $auditTable, array $checkpoints): array
    {
        $canVerify = $this->signer instanceof CheckpointSigner && $this->signer->canVerify();
        $previousHash = null;
        $timestampable = [];
        $refused = [];
        foreach ($checkpoints as $checkpoint) {
            $reason = match (true) {
                mb_strtolower($checkpoint->auditTable) !== mb_strtolower($auditTable) => \sprintf('it belongs to the audit table "%s"', $checkpoint->auditTable),
                $checkpoint->previousHash !== $previousHash => 'it does not follow the checkpoint before it',
                $canVerify && SignatureStatus::Valid !== $this->signer?->verify($checkpoint) => 'its signature does not verify',
                default => null,
            };
            $previousHash = $checkpoint->hash();
            if (null === $reason) {
                $timestampable[] = $checkpoint;
            } else {
                $refused[] = \sprintf('Checkpoint #%s is not timestamped: %s. Run audit:verify.', $checkpoint->id ?? '?', $reason);
            }
        }

        return [$timestampable, $refused];
    }

    /**
     * Checks the chain and the signatures of the checkpoints, and sorts those of the table by kind (a checkpoint of
     * another table is reported, and otherwise ignored).
     *
     * @param list<Checkpoint> $checkpoints
     *
     * @return array{list<Checkpoint>, array<int, list<array{string, mixed}>>, array<int, list<Checkpoint>>, ?int} prunes, redactions, seals, first entry id a checkpoint names
     */
    private function checkCheckpoints(IntegrityReport $report, string $auditTable, array $checkpoints): array
    {
        $canVerify = $this->signer instanceof CheckpointSigner && $this->signer->canVerify();
        $previousHash = null;
        $prunes = [];
        $redactions = [];
        $seals = [];
        $firstEntryId = null;

        foreach ($checkpoints as $checkpoint) {
            ++$report->checkpoints;
            $ofTable = mb_strtolower($checkpoint->auditTable) === mb_strtolower($auditTable);
            if (!$ofTable) {
                $report->add(new Violation(ViolationKind::BrokenCheckpointChain, \sprintf('Checkpoint #%s belongs to the audit table "%s": checkpoints were copied from another table.', $checkpoint->id ?? '?', $checkpoint->auditTable), checkpointId: $checkpoint->id));
            }

            if ($checkpoint->previousHash !== $previousHash) {
                $report->add(new Violation(ViolationKind::BrokenCheckpointChain, \sprintf('Checkpoint #%s does not follow the checkpoint before it: checkpoints were deleted or modified.', $checkpoint->id ?? '?'), checkpointId: $checkpoint->id));
            }

            $previousHash = $checkpoint->hash();

            if ($canVerify) {
                \assert($this->signer instanceof CheckpointSigner);
                $violation = match ($this->signer->verify($checkpoint)) {
                    SignatureStatus::Valid => null,
                    SignatureStatus::Invalid => new Violation(ViolationKind::InvalidSignature, \sprintf('The signature of checkpoint #%s is invalid: the checkpoint was modified.', $checkpoint->id ?? '?'), checkpointId: $checkpoint->id),
                    SignatureStatus::UnknownKey => new Violation(ViolationKind::UnknownKey, \sprintf('Checkpoint #%s is signed with key "%s", which is not a verify key.', $checkpoint->id ?? '?', $checkpoint->keyId ?? ''), checkpointId: $checkpoint->id),
                    SignatureStatus::UnsupportedAlgorithm => new Violation(ViolationKind::UnsupportedAlgorithm, \sprintf('Checkpoint #%s is signed with the "%s" algorithm, which this version cannot verify: written by a newer version, or tampered with.', $checkpoint->id ?? '?', $checkpoint->algorithm ?? ''), checkpointId: $checkpoint->id),
                    SignatureStatus::Unsigned => new Violation(ViolationKind::UnsignedCheckpoint, \sprintf('Checkpoint #%s is not signed.', $checkpoint->id ?? '?'), checkpointId: $checkpoint->id),
                };
                if ($violation instanceof Violation) {
                    $report->add($violation);
                }
            }

            if (!$ofTable) {
                continue;
            }

            if (null !== $checkpoint->entryId && (null === $firstEntryId || $checkpoint->entryId < $firstEntryId)) {
                $firstEntryId = $checkpoint->entryId;
            }

            match ($checkpoint->kind) {
                CheckpointKind::Prune => $prunes[] = $checkpoint,
                CheckpointKind::Redaction => null === $checkpoint->entryId ?: $redactions[$checkpoint->entryId][] = [$checkpoint->entryHash, $checkpoint->data['redacted_hash'] ?? null],
                CheckpointKind::Seal => null === $checkpoint->entryId ?: $seals[$checkpoint->entryId][] = $checkpoint,
            };
        }

        if (!$canVerify && [] !== $checkpoints) {
            $report->add(new Violation(ViolationKind::UnverifiedCheckpoints, 'No verify key is configured: the signatures of the checkpoints were not checked.'));
        }

        return [$prunes, $redactions, $seals, $firstEntryId];
    }

    /**
     * Checks the timestamps of the checkpoints of the table.
     *
     * @param list<Checkpoint> $checkpoints
     *
     * @throws \JsonException
     */
    private function checkTimestamps(IntegrityReport $report, string $auditTable, array $checkpoints): void
    {
        $unverified = 0;
        $superseded = 0;
        // once a checkpoint is timestamped, the next ones are expected to be: a checkpoint re-signed with a stolen key
        // has lost its timestamps
        $timestamping = false;
        $untimestamped = [];
        // a timestamp proves its own date: one obtained long after its checkpoint proves nothing about the date of the
        // checkpoint (an authority that was down, or a checkpoint signed again and timestamped anew); before the first
        // checkpoint timestamped on time, timestamps added to existing checkpoints (an authority configured, or added
        // once the certificate of another one expired) are expected: told apart
        $late = [];
        $afterwards = [];
        $onTime = false;
        // a checkpoint signed again with another date (to escape the late timestamps): dated after its own timestamp,
        // or before the checkpoint it follows
        $misdated = [];
        $previousDate = null;
        $ordered = array_values(array_filter($checkpoints, static fn (Checkpoint $checkpoint): bool => mb_strtolower($checkpoint->auditTable) === mb_strtolower($auditTable)));
        usort($ordered, static fn (Checkpoint $a, Checkpoint $b): int => ($a->id ?? PHP_INT_MAX) <=> ($b->id ?? PHP_INT_MAX));
        foreach ($ordered as $checkpoint) {
            if ($previousDate instanceof \DateTimeImmutable && $previousDate->getTimestamp() - $checkpoint->createdAt->getTimestamp() > self::CLOCK_SKEW) {
                $misdated[] = $checkpoint;
            }

            $previousDate = $checkpoint->createdAt;

            if ([] === $checkpoint->timestamps) {
                if ($timestamping) {
                    $untimestamped[] = $checkpoint;
                }

                continue;
            }

            $timestamping = true;
            $timestamps = [];
            foreach ($checkpoint->timestamps as $timestamp) {
                if (Timestamp::UNREADABLE === $timestamp->type) {
                    $report->add(new Violation(ViolationKind::InvalidTimestamp, \sprintf('A timestamp of checkpoint #%s cannot be read: the timestamps of the checkpoint were modified.', $checkpoint->id ?? '?'), checkpointId: $checkpoint->id));
                } else {
                    $timestamps[] = $timestamp;
                }
            }

            if (!$this->timestampVerifier instanceof TimestampVerifier) {
                $unverified += \count($timestamps);

                continue;
            }

            $valid = false;
            $earliest = null;
            $untrusted = [];
            foreach ($timestamps as $timestamp) {
                $violation = match ($this->timestampVerifier->verify($timestamp, $checkpoint->hash())) {
                    TimestampStatus::Valid => null,
                    TimestampStatus::Invalid => new Violation(ViolationKind::InvalidTimestamp, \sprintf('The timestamp of checkpoint #%s by %s is invalid: the timestamp or the checkpoint was modified.', $checkpoint->id ?? '?', $timestamp->authority), checkpointId: $checkpoint->id),
                    TimestampStatus::Untrusted => new Violation(ViolationKind::UntrustedTimestamp, \sprintf('The timestamp of checkpoint #%s by %s is not signed by a trusted time-stamping certificate (or the certificate has expired, or is missing).', $checkpoint->id ?? '?', $timestamp->authority), checkpointId: $checkpoint->id),
                    TimestampStatus::Unverified, TimestampStatus::UnsupportedType => false,
                };

                if (false === $violation) {
                    ++$unverified;
                } elseif ($violation instanceof Violation && ViolationKind::UntrustedTimestamp === $violation->kind) {
                    $untrusted[] = $violation;
                } elseif ($violation instanceof Violation) {
                    $report->add($violation);
                } else {
                    $valid = true;
                    $genTime = TimestampVerifier::read($timestamp)?->genTime;
                    if ($genTime instanceof \DateTimeImmutable && (!$report->lastTimestamp instanceof \DateTimeImmutable || $genTime > $report->lastTimestamp)) {
                        $report->lastTimestamp = $genTime;
                    }

                    if ($genTime instanceof \DateTimeImmutable && (!$earliest instanceof \DateTimeImmutable || $genTime < $earliest)) {
                        $earliest = $genTime;
                    }
                }
            }

            if ($valid) {
                if ($earliest instanceof \DateTimeImmutable && $earliest->getTimestamp() - $checkpoint->createdAt->getTimestamp() > self::LATE_TIMESTAMP) {
                    if ($onTime) {
                        $late[] = $checkpoint;
                    } else {
                        $afterwards[] = $checkpoint;
                    }
                } else {
                    $onTime = true;
                }

                if ($earliest instanceof \DateTimeImmutable && $checkpoint->createdAt->getTimestamp() - $earliest->getTimestamp() > self::CLOCK_SKEW && !\in_array($checkpoint, $misdated, true)) {
                    $misdated[] = $checkpoint;
                }

                // proven by another timestamp: an authority whose certificate has expired since is no violation
                ++$report->timestampedCheckpoints;
                $superseded += \count($untrusted);

                continue;
            }

            foreach ($untrusted as $violation) {
                $report->add($violation);
            }
        }

        if ($superseded > 0) {
            $report->add(new Violation(ViolationKind::SupersededTimestamps, \sprintf('%d timestamps are not signed by a trusted certificate (expired, most of the time), on checkpoints that another timestamp proves.', $superseded)));
        }

        if ([] !== $untimestamped) {
            $report->add(new Violation(ViolationKind::UntimestampedCheckpoints, \sprintf('%d checkpoints written after the first timestamped one have no timestamp (the first, #%s, on %s UTC): an authority failed (the next seal timestamps them), or they were signed again.', \count($untimestamped), $untimestamped[0]->id ?? '?', $untimestamped[0]->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'))));
        }

        if ([] !== $late) {
            $report->add(new Violation(ViolationKind::LateTimestamps, \sprintf('%d checkpoints were timestamped more than a day after their date (the first, #%s, on %s UTC): they are proven at the date of their timestamp only. An authority that was down gives it; otherwise they were signed again (compare with the anchored copy).', \count($late), $late[0]->id ?? '?', $late[0]->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'))));
        }

        if ([] !== $afterwards) {
            $report->add(new Violation(ViolationKind::TimestampedAfterwards, \sprintf('%d checkpoints written before the first one timestamped on time were timestamped more than a day after their date (the first, #%s, on %s UTC): they are proven at the date of their timestamp only. Timestamps added to existing checkpoints give it (an authority configured since, or added once the certificate of another one expired), and so does a rewrite of every checkpoint from the first one (compare with the anchored copy).', \count($afterwards), $afterwards[0]->id ?? '?', $afterwards[0]->createdAt->format('Y-m-d H:i:s'))));
        }

        if ([] !== $misdated) {
            $report->add(new Violation(ViolationKind::MisdatedCheckpoints, \sprintf('%d checkpoints are dated after their timestamp, or before the checkpoint they follow (the first, #%s, on %s UTC): a clock was wrong, or they were signed again with another date (compare with the anchored copy).', \count($misdated), $misdated[0]->id ?? '?', $misdated[0]->createdAt->format('Y-m-d H:i:s'))));
        }

        if ($unverified > 0) {
            $report->add(new Violation(ViolationKind::UnverifiedTimestamps, \sprintf('%d timestamps were not verified: no trusted certificate is configured, or their kind is not supported.', $unverified)));
        }
    }

    /**
     * Checks that every checkpoint of the table in the anchored copy is in the database, unchanged.
     *
     * @param list<Checkpoint> $checkpoints
     * @param list<Checkpoint> $anchored
     *
     * @throws \JsonException
     */
    private function checkAnchor(IntegrityReport $report, string $auditTable, array $checkpoints, array $anchored): void
    {
        $stored = [];
        foreach ($checkpoints as $checkpoint) {
            if (mb_strtolower($checkpoint->auditTable) === mb_strtolower($auditTable)) {
                $stored[$checkpoint->id ?? $checkpoint->hash()] = $checkpoint;
            }
        }

        $matched = [];
        foreach ($anchored as $copy) {
            if (mb_strtolower($copy->auditTable) !== mb_strtolower($auditTable)) {
                continue;
            }

            $checkpoint = $stored[$copy->id ?? $copy->hash()] ?? null;
            if (!$checkpoint instanceof Checkpoint || $checkpoint->payload() !== $copy->payload() || $checkpoint->signature !== $copy->signature) {
                $report->add(new Violation(ViolationKind::AnchorMismatch, \sprintf('Checkpoint #%s of the anchored copy is %s the database: checkpoints were deleted or rewritten.', $copy->id ?? '?', $checkpoint instanceof Checkpoint ? 'different in' : 'missing from'), checkpointId: $copy->id));

                continue;
            }

            // a checkpoint published twice is counted once
            if (!isset($matched[$copy->id ?? $copy->hash()])) {
                ++$report->anchoredCheckpoints;
            }

            $matched[$copy->id ?? $copy->hash()] = true;
        }

        // every stored checkpoint missing from the copy: the last ones, and one whose publication failed
        $unanchored = \count(array_diff_key($stored, $matched));
        if ($unanchored > 0) {
            $report->add(new Violation(ViolationKind::UnanchoredCheckpoints, \sprintf('%d checkpoints are not in the anchored copy: written after it, or not published.', $unanchored)));
        }
    }

    /**
     * @param list<Checkpoint> $prunes
     */
    private function startsAfterPrune(array $prunes, string $previousHash, ?int $entryId): bool
    {
        return array_any($prunes, static fn (Checkpoint $prune): bool => $prune->entryHash === $previousHash && (null === $prune->entryId || $prune->entryId === $entryId));
    }

    /**
     * The prunes written after $from.
     *
     * @param list<Checkpoint> $prunes
     *
     * @return list<Checkpoint>
     */
    private function prunesAfter(array $prunes, ?Checkpoint $from): array
    {
        return array_values(array_filter($prunes, static fn (Checkpoint $prune): bool => null === $from?->id || null === $prune->id || $prune->id > $from->id));
    }

    private function isBefore(Checkpoint $seal, ?Checkpoint $from): bool
    {
        return $from instanceof Checkpoint && null !== $from->entryId && null !== $seal->entryId && $seal->entryId <= $from->entryId;
    }

    /**
     * Whether a prune written after $seal removed its entry.
     *
     * @param list<Checkpoint> $prunes
     */
    private function isPruned(array $prunes, Checkpoint $seal, ?int $firstEntryId): bool
    {
        foreach ($prunes as $prune) {
            if (null !== $seal->id && null !== $prune->id && $prune->id < $seal->id) {
                continue;
            }

            if (null === $prune->entryId || (null !== $seal->entryId && $seal->entryId < $prune->entryId && (null === $firstEntryId || $seal->entryId < $firstEntryId))) {
                return true;
            }
        }

        return false;
    }
}
