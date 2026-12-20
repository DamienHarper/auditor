<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\VerificationRecordTest;

/**
 * The result of a verification of a chained audit table, as stored by the providers: when it ran, whether the chain
 * was valid, and the number of findings of each kind, so that a viewer or an agent can show the state of the table
 * without verifying it again.
 *
 * It is signed (see CheckpointSigner) when the signing key is available where the verification runs, so that a valid
 * result cannot be forged by writing to the database. Records are not chained: deleting the most recent ones (a
 * failed result) brings back an older one, which nothing shows but its date. A record follows the verification, it
 * proves nothing by itself: the proof is a new verification, with the verify keys and the anchored copy.
 *
 * The signed payload is the canonical JSON of every property but the id and the signature, keys sorted; it names
 * the kind of record, so that the signature of a checkpoint cannot be taken for the signature of a record.
 *
 * @see VerificationRecordTest
 */
final readonly class VerificationRecord
{
    /**
     * Date the verification started, in UTC, to the second.
     */
    public \DateTimeImmutable $verifiedAt;

    /**
     * @param string             $auditTable     name of the chained audit table
     * @param bool               $valid          whether the verification found no violation (notices do not count)
     * @param int                $violationCount number of violations found
     * @param int                $entries        number of entries verified
     * @param null|int           $lastEntryId    id of the last entry verified, null for a table without entries
     * @param string             $lastHash       hash of the chain after that entry
     * @param array<string, int> $violations     number of violations of each kind (ViolationKind values), among the
     *                                           findings the report kept (IntegrityReport::MAX_FINDINGS)
     * @param array<string, int> $notices        number of notices of each kind
     * @param bool               $fromLastSeal   whether the verification started from the last seal (it did not
     *                                           read the entries the seal covers)
     * @param bool               $anchored       whether the checkpoints were compared with an anchored copy
     * @param null|int           $firstEntryId   id of the first entry of the chain, as the last verification of the
     *                                           whole table saw it (null when none did)
     * @param null|string        $keyId          identifier of the signing key (KeyPair::keyId())
     * @param null|string        $signature      signature of the payload, base64 encoded
     * @param null|string        $algorithm      algorithm of the signature (CheckpointSigner::ALGORITHM)
     * @param null|int           $id             id of the stored record
     *
     * @throws InvalidArgumentException when the hash is not 64 hexadecimal characters, or a count is negative (or not
     *                                  an integer)
     */
    public function __construct(
        public string $auditTable,
        \DateTimeImmutable $verifiedAt,
        public bool $valid,
        public int $violationCount,
        public int $entries,
        public ?int $lastEntryId,
        public string $lastHash,
        public array $violations = [],
        public array $notices = [],
        public bool $fromLastSeal = false,
        public bool $anchored = false,
        public ?int $firstEntryId = null,
        public ?string $keyId = null,
        public ?string $signature = null,
        public ?string $algorithm = null,
        public ?int $id = null,
    ) {
        if (!EntryHasher::isHash($lastHash)) {
            throw new InvalidArgumentException('The hash of a verification record must be 64 hexadecimal characters.');
        }

        if ($violationCount < 0 || $entries < 0 || array_any([...array_values($violations), ...array_values($notices)], static fn (mixed $count): bool => !\is_int($count) || $count < 0)) {
            throw new InvalidArgumentException('The counts of a verification record must be integers of 0 or more.');
        }

        $verifiedAt = $verifiedAt->setTimezone(new \DateTimeZone('UTC'));
        $this->verifiedAt = $verifiedAt->setTime(
            (int) $verifiedAt->format('G'),
            (int) $verifiedAt->format('i'),
            (int) $verifiedAt->format('s'),
        );
    }

    /**
     * The record of a verification, unsigned.
     *
     * A verification that started from a seal does not see the start of the chain: the record keeps the one of
     * $previous, which the caller gives only when it trusts it (its signature verified), unless $previous found the
     * table broken (an entry before the seal may be the one changed: no entry is sealed until a full verification
     * passes; see prevailsOver()) or is the record of another table.
     *
     * @param null|\DateTimeImmutable $verifiedAt when the verification started (by default, IntegrityReport::$startedAt):
     *                                            the records are read by that date, so that a long run that read the
     *                                            table before a change does not hide a later run that found it (of
     *                                            two runs started in the same second, a failure wins)
     * @param bool                    $anchored   whether the checkpoints were compared with an anchored copy
     * @param null|VerificationRecord $previous   the last record of the table
     */
    public static function fromReport(IntegrityReport $report, ?\DateTimeImmutable $verifiedAt = null, bool $anchored = false, ?self $previous = null): self
    {
        return new self(
            $report->auditTable,
            $verifiedAt ?? $report->startedAt,
            $report->isValid(),
            $report->violationCount(),
            $report->entries,
            $report->lastEntryId,
            $report->lastHash,
            self::countKinds($report->getViolations()),
            self::countKinds($report->getNotices()),
            $report->fromSeal,
            $anchored,
            $report->firstEntryId ?? ($report->fromSeal && true === $previous?->valid && $previous->isOf($report->auditTable) ? $previous->firstEntryId : null),
        );
    }

    /**
     * Whether this record tells the state of the table rather than $older, a record whose verification did not start
     * after it (records walked back by the start of their verification). A failure is the state of the table (true).
     * A verification from the last seal that passed does not read the entries the seal covers, so it does not clear a
     * failure: a verification of the whole table that passed confirms it (true), one that found the table broken takes
     * its place (false), until a verification of the whole table passes. A verification of the whole table that
     * passed is the state of the table (true), unless a run started in the same second found it broken (false): the
     * dates are cut to the second, so the order of those runs is not known, and the failure wins. The others tell
     * nothing (null: another verification from the last seal that passed, a run of the same second that passed, a run
     * that could not read the table, the record of another table).
     */
    public function prevailsOver(self $older): ?bool
    {
        if (!$this->valid) {
            return true;
        }

        $sameSecond = $older->verifiedAt->getTimestamp() >= $this->verifiedAt->getTimestamp();
        if (!$this->fromLastSeal && !$sameSecond) {
            return true;
        }

        if (!$older->isOf($this->auditTable) || [ViolationKind::Unverifiable->value] === array_keys($older->violations)) {
            return null;
        }

        if (!$older->valid) {
            return false;
        }

        return $this->fromLastSeal && !$older->fromLastSeal ? true : null;
    }

    /**
     * Whether the record is the one of $auditTable (names compared without case, as the chain verifier does).
     */
    public function isOf(string $auditTable): bool
    {
        return mb_strtolower($this->auditTable) === mb_strtolower($auditTable);
    }

    /**
     * The payload the signature covers.
     *
     * @throws \JsonException
     */
    public function payload(): string
    {
        return EntryHasher::encode([
            'v' => EntryHasher::VERSION,
            'record' => 'verification',
            'table' => $this->auditTable,
            'verified_at' => $this->verifiedAt->format('Y-m-d H:i:s'),
            'valid' => $this->valid,
            'violation_count' => $this->violationCount,
            'last_entry_id' => $this->lastEntryId,
            'last_hash' => $this->lastHash,
            'data' => $this->data(),
            'key_id' => $this->keyId,
            'algorithm' => $this->algorithm,
        ]);
    }

    public function withSignature(string $keyId, string $signature, string $algorithm = CheckpointSigner::ALGORITHM): self
    {
        return new self($this->auditTable, $this->verifiedAt, $this->valid, $this->violationCount, $this->entries, $this->lastEntryId, $this->lastHash, $this->violations, $this->notices, $this->fromLastSeal, $this->anchored, $this->firstEntryId, $keyId, $signature, $algorithm, $this->id);
    }

    public function withId(int $id): self
    {
        return new self($this->auditTable, $this->verifiedAt, $this->valid, $this->violationCount, $this->entries, $this->lastEntryId, $this->lastHash, $this->violations, $this->notices, $this->fromLastSeal, $this->anchored, $this->firstEntryId, $this->keyId, $this->signature, $this->algorithm, $id);
    }

    /**
     * The columns of a stored record (without id). The date is written "Y-m-d H:i:s".
     *
     * @return array{audit_table: string, verified_at: string, valid: bool, from_last_seal: bool, violation_count: int, last_entry_id: ?int, last_hash: string, data: string, key_id: ?string, algorithm: ?string, signature: ?string}
     *
     * @throws \JsonException
     */
    public function toRow(): array
    {
        return [
            'audit_table' => $this->auditTable,
            'verified_at' => $this->verifiedAt->format('Y-m-d H:i:s'),
            'valid' => $this->valid,
            // also in the data, which the signature covers and fromRow() reads: the column only narrows the reads
            'from_last_seal' => $this->fromLastSeal,
            'violation_count' => $this->violationCount,
            'last_entry_id' => $this->lastEntryId,
            'last_hash' => $this->lastHash,
            'data' => EntryHasher::encode($this->data()),
            'key_id' => $this->keyId,
            'algorithm' => $this->algorithm,
            'signature' => $this->signature,
        ];
    }

    /**
     * A record read back from its columns.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidArgumentException when a column cannot be read
     */
    public static function fromRow(array $row): self
    {
        $verifiedAt = \is_string($row['verified_at'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', mb_substr($row['verified_at'], 0, 19), new \DateTimeZone('UTC')) : false;
        // the JSON column as read, or already decoded (a cast)
        $data = $row['data'] ?? null;
        $data = \is_string($data) ? json_decode($data, true) : $data;
        // a boolean column, read as a boolean or an integer
        $valid = $row['valid'] ?? null;
        $valid = \is_bool($valid) ? $valid : (\in_array($valid, [0, 1, '0', '1'], true) ? 1 === (int) $valid : null);
        if (!$verifiedAt instanceof \DateTimeImmutable || !\is_array($data) || null === $valid || !\is_string($row['audit_table'] ?? null) || !\is_string($row['last_hash'] ?? null) || !is_numeric($row['violation_count'] ?? null)) {
            throw new InvalidArgumentException('Unreadable verification record.');
        }

        return new self(
            $row['audit_table'],
            $verifiedAt,
            $valid,
            (int) $row['violation_count'],
            is_numeric($data['entries'] ?? null) ? (int) $data['entries'] : 0,
            is_numeric($row['last_entry_id'] ?? null) ? (int) $row['last_entry_id'] : null,
            mb_trim($row['last_hash']),
            self::counts($data['violations'] ?? []),
            self::counts($data['notices'] ?? []),
            true === ($data['from_last_seal'] ?? false),
            true === ($data['anchored'] ?? false),
            is_numeric($data['first_entry_id'] ?? null) ? (int) $data['first_entry_id'] : null,
            \is_string($row['key_id'] ?? null) ? mb_trim($row['key_id']) : null,
            \is_string($row['signature'] ?? null) ? $row['signature'] : null,
            \is_string($row['algorithm'] ?? null) ? mb_trim($row['algorithm']) : null,
            is_numeric($row['id'] ?? null) ? (int) $row['id'] : null,
        );
    }

    /**
     * @return array{entries: int, violations: array<string, int>, notices: array<string, int>, from_last_seal: bool, anchored: bool, first_entry_id: ?int}
     */
    private function data(): array
    {
        return [
            'entries' => $this->entries,
            'violations' => $this->violations,
            'notices' => $this->notices,
            'from_last_seal' => $this->fromLastSeal,
            'anchored' => $this->anchored,
            'first_entry_id' => $this->firstEntryId,
        ];
    }

    /**
     * @param list<Violation> $findings
     *
     * @return array<string, int>
     */
    private static function countKinds(array $findings): array
    {
        $counts = [];
        foreach ($findings as $finding) {
            $counts[$finding->kind->value] = ($counts[$finding->kind->value] ?? 0) + 1;
        }

        ksort($counts);

        return $counts;
    }

    /**
     * The counts of a column that was read, those that are not counts left out.
     *
     * @return array<string, int>
     */
    private static function counts(mixed $counts): array
    {
        if (!\is_array($counts)) {
            return [];
        }

        $read = [];
        foreach ($counts as $kind => $count) {
            if (\is_string($kind) && \is_int($count) && $count >= 0) {
                $read[$kind] = $count;
            }
        }

        return $read;
    }
}
