<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

/**
 * Result of the verification of a chained audit table.
 *
 * At most self::MAX_FINDINGS violations and notices are kept; violationCount() counts them all.
 */
final class IntegrityReport
{
    public const int MAX_FINDINGS = 1_000;

    /**
     * When the verification started (UTC): the date of its record (see VerificationRecord::fromReport()).
     */
    public readonly \DateTimeImmutable $startedAt;

    /**
     * @var list<Violation>
     */
    private array $violations = [];

    /**
     * @var list<Violation>
     */
    private array $notices = [];

    private int $violationCount = 0;

    /**
     * @param string              $auditTable              name of the audit table
     * @param int                 $entries                 number of chained entries checked
     * @param int                 $entriesBeforeActivation number of entries written before the chain started
     * @param int                 $redactedEntries         number of entries rewritten under a redaction checkpoint
     * @param int                 $checkpoints             number of checkpoints checked
     * @param ?int                $lastEntryId             id of the last chained entry
     * @param string              $lastHash                hash of the last chained entry (EntryHasher::GENESIS when there is none)
     * @param int                 $timestampedCheckpoints  number of checkpoints with a valid timestamp
     * @param ?\DateTimeImmutable $lastTimestamp           date of the latest valid timestamp (UTC)
     * @param int                 $anchoredCheckpoints     number of checkpoints found identical in the anchored copy
     * @param ?int                $firstEntryId            id of the first entry of the chain; null when the
     *                                                     verification started from a seal, which does not see it,
     *                                                     or ran during an adoption, which moves it
     * @param bool                $fromSeal                whether the verification started from a seal (the entries
     *                                                     it covers were not read)
     * @param ?\DateTimeImmutable $startedAt               when the verification started (now by default)
     */
    public function __construct(
        public readonly string $auditTable,
        public int $entries = 0,
        public int $entriesBeforeActivation = 0,
        public int $redactedEntries = 0,
        public int $checkpoints = 0,
        public ?int $lastEntryId = null,
        public string $lastHash = EntryHasher::GENESIS,
        public int $timestampedCheckpoints = 0,
        public ?\DateTimeImmutable $lastTimestamp = null,
        public int $anchoredCheckpoints = 0,
        public ?int $firstEntryId = null,
        public bool $fromSeal = false,
        ?\DateTimeImmutable $startedAt = null,
    ) {
        $this->startedAt = ($startedAt ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone('UTC'));
    }

    public function add(Violation $violation): void
    {
        if ($violation->kind->isNotice()) {
            if (\count($this->notices) < self::MAX_FINDINGS) {
                $this->notices[] = $violation;
            }

            return;
        }

        ++$this->violationCount;
        if (\count($this->violations) < self::MAX_FINDINGS) {
            $this->violations[] = $violation;
        }
    }

    /**
     * Whether no violation was found (notices do not count).
     */
    public function isValid(): bool
    {
        return 0 === $this->violationCount;
    }

    /**
     * @return list<Violation>
     */
    public function getViolations(): array
    {
        return $this->violations;
    }

    /**
     * @return list<Violation>
     */
    public function getNotices(): array
    {
        return $this->notices;
    }

    public function violationCount(): int
    {
        return $this->violationCount;
    }

    /**
     * @return array{table: string, valid: bool, entries: int, entries_before_activation: int, redacted_entries: int, checkpoints: int, last_entry_id: ?int, last_hash: string, timestamped_checkpoints: int, last_timestamp: ?string, anchored_checkpoints: int, first_entry_id: ?int, from_seal: bool, violation_count: int, violations: list<array{kind: string, message: string, entry_id: ?int, checkpoint_id: ?int}>, notices: list<array{kind: string, message: string, entry_id: ?int, checkpoint_id: ?int}>}
     */
    public function toArray(): array
    {
        return [
            'table' => $this->auditTable,
            'valid' => $this->isValid(),
            'entries' => $this->entries,
            'entries_before_activation' => $this->entriesBeforeActivation,
            'redacted_entries' => $this->redactedEntries,
            'checkpoints' => $this->checkpoints,
            'last_entry_id' => $this->lastEntryId,
            'last_hash' => $this->lastHash,
            'timestamped_checkpoints' => $this->timestampedCheckpoints,
            'last_timestamp' => $this->lastTimestamp?->format(\DateTimeInterface::ATOM),
            'anchored_checkpoints' => $this->anchoredCheckpoints,
            'first_entry_id' => $this->firstEntryId,
            'from_seal' => $this->fromSeal,
            'violation_count' => $this->violationCount,
            'violations' => \array_map(static fn (Violation $violation): array => $violation->toArray(), $this->violations),
            'notices' => \array_map(static fn (Violation $violation): array => $violation->toArray(), $this->notices),
        ];
    }
}
