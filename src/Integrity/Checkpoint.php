<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Tests\Integrity\CheckpointTest;

/**
 * A checkpoint of a chained audit table: a statement on its chain (see CheckpointKind), linked to the previous
 * checkpoint of the table by its hash and signed (see CheckpointSigner).
 *
 * The signed payload is the canonical JSON of every property but the id and the signature, keys sorted; the date is
 * kept to the second, the precision of every database. The algorithm of the signature is part of it, so that another
 * one (a post-quantum or hybrid signature) can be added without changing the format, nor be used to forge a checkpoint
 * signed with the first.
 *
 * The timestamps are proofs given by authorities outside the application that the checkpoint existed at a date: they
 * are about its hash, so they are not part of the payload, and can be added once the checkpoint is stored.
 *
 * @see CheckpointTest
 */
final readonly class Checkpoint
{
    /**
     * Date of the checkpoint, in UTC, to the second: the providers store it so, and the timestamps are compared with it.
     */
    public \DateTimeImmutable $createdAt;

    /**
     * @param string               $auditTable   name of the chained audit table
     * @param null|int             $entryId      id of the entry the checkpoint is about (see CheckpointKind)
     * @param string               $entryHash    hash of that entry (or of the last deleted one, for a prune)
     * @param null|string          $previousHash hash of the previous checkpoint of the table, null for the first one
     * @param array<string, mixed> $data         details of the checkpoint (number of deleted entries, redacted hash…)
     * @param null|string          $keyId        identifier of the signing key (KeyPair::keyId())
     * @param null|string          $signature    signature of the payload, base64 encoded
     * @param null|int             $id           id of the stored checkpoint
     * @param null|string          $algorithm    algorithm of the signature (CheckpointSigner::ALGORITHM)
     * @param list<Timestamp>      $timestamps   proofs of existence of the checkpoint, outside the signed payload
     *
     * @throws InvalidArgumentException when a hash is not 64 hexadecimal characters
     */
    public function __construct(
        public string $auditTable,
        public CheckpointKind $kind,
        public ?int $entryId,
        public string $entryHash,
        public ?string $previousHash,
        \DateTimeImmutable $createdAt,
        public array $data = [],
        public ?string $keyId = null,
        public ?string $signature = null,
        public ?int $id = null,
        public ?string $algorithm = null,
        public array $timestamps = [],
    ) {
        if (!EntryHasher::isHash($entryHash) || (null !== $previousHash && !EntryHasher::isHash($previousHash))) {
            throw new InvalidArgumentException('The hashes of a checkpoint must be 64 hexadecimal characters.');
        }

        $createdAt = $createdAt->setTimezone(new \DateTimeZone('UTC'));
        $this->createdAt = $createdAt->setTime(
            (int) $createdAt->format('G'),
            (int) $createdAt->format('i'),
            (int) $createdAt->format('s'),
        );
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
            'table' => $this->auditTable,
            'kind' => $this->kind->value,
            'entry_id' => $this->entryId,
            'entry_hash' => $this->entryHash,
            'previous_hash' => $this->previousHash,
            'data' => $this->data,
            'created_at' => $this->createdAt->format('Y-m-d H:i:s'),
            'key_id' => $this->keyId,
            'algorithm' => $this->algorithm,
        ]);
    }

    /**
     * Hash of the checkpoint: SHA-256 of its payload, in hexadecimal. The next checkpoint of the table carries it.
     *
     * @throws \JsonException
     */
    public function hash(): string
    {
        return hash('sha256', $this->payload());
    }

    public function withSignature(string $keyId, string $signature, string $algorithm = CheckpointSigner::ALGORITHM): self
    {
        return new self($this->auditTable, $this->kind, $this->entryId, $this->entryHash, $this->previousHash, $this->createdAt, $this->data, $keyId, $signature, $this->id, $algorithm, $this->timestamps);
    }

    public function withId(int $id): self
    {
        return new self($this->auditTable, $this->kind, $this->entryId, $this->entryHash, $this->previousHash, $this->createdAt, $this->data, $this->keyId, $this->signature, $id, $this->algorithm, $this->timestamps);
    }

    /**
     * The checkpoint with one more timestamp. The signature stays valid: timestamps are not part of the payload.
     */
    public function withTimestamp(Timestamp $timestamp): self
    {
        return new self($this->auditTable, $this->kind, $this->entryId, $this->entryHash, $this->previousHash, $this->createdAt, $this->data, $this->keyId, $this->signature, $this->id, $this->algorithm, [...$this->timestamps, $timestamp]);
    }

    /**
     * Whether the checkpoint holds a timestamp of the authority named $authority.
     */
    public function isTimestampedBy(string $authority): bool
    {
        return array_any($this->timestamps, static fn (Timestamp $timestamp): bool => $timestamp->authority === $authority);
    }

    /**
     * The timestamps as stored (a JSON list), null when there is none.
     *
     * @throws \JsonException
     */
    public function timestampsColumn(): ?string
    {
        return [] === $this->timestamps ? null : EntryHasher::encode(\array_map(static fn (Timestamp $timestamp): array => $timestamp->toArray(), $this->timestamps));
    }

    /**
     * The columns of a stored checkpoint (without id). The date is written "Y-m-d H:i:s".
     *
     * @return array{audit_table: string, kind: string, entry_id: ?int, entry_hash: string, previous_hash: ?string, data: string, key_id: ?string, algorithm: ?string, signature: ?string, timestamps: ?string, created_at: string}
     *
     * @throws \JsonException
     */
    public function toRow(): array
    {
        return [
            'audit_table' => $this->auditTable,
            'kind' => $this->kind->value,
            'entry_id' => $this->entryId,
            'entry_hash' => $this->entryHash,
            'previous_hash' => $this->previousHash,
            'data' => EntryHasher::encode($this->data),
            'key_id' => $this->keyId,
            'algorithm' => $this->algorithm,
            'signature' => $this->signature,
            'timestamps' => $this->timestampsColumn(),
            'created_at' => $this->createdAt->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * A checkpoint read back from its columns.
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidArgumentException when a column cannot be read
     */
    public static function fromRow(array $row): self
    {
        $kind = \is_string($row['kind'] ?? null) ? CheckpointKind::tryFrom($row['kind']) : null;
        $createdAt = \is_string($row['created_at'] ?? null) ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', mb_substr($row['created_at'], 0, 19), new \DateTimeZone('UTC')) : false;
        // the JSON column as read, or already decoded (a cast); null is no data
        $data = $row['data'] ?? [];
        $data = \is_string($data) ? json_decode($data, true) : $data;
        if (!$kind instanceof CheckpointKind || !$createdAt instanceof \DateTimeImmutable || !\is_array($data) || !\is_string($row['audit_table'] ?? null) || !\is_string($row['entry_hash'] ?? null)) {
            throw new InvalidArgumentException('Unreadable integrity checkpoint.');
        }

        /** @var array<string, mixed> $data */
        return new self(
            $row['audit_table'],
            $kind,
            self::nullableInt($row['entry_id'] ?? null),
            mb_trim($row['entry_hash']),
            \is_string($row['previous_hash'] ?? null) ? mb_trim($row['previous_hash']) : null,
            $createdAt,
            $data,
            \is_string($row['key_id'] ?? null) ? mb_trim($row['key_id']) : null,
            \is_string($row['signature'] ?? null) ? $row['signature'] : null,
            self::nullableInt($row['id'] ?? null),
            \is_string($row['algorithm'] ?? null) ? mb_trim($row['algorithm']) : null,
            self::timestamps($row['timestamps'] ?? null),
        );
    }

    /**
     * The timestamps of the column; one that cannot be read (a column that was changed) is kept as read, as an
     * unreadable timestamp, which the verification reports.
     *
     * @return list<Timestamp>
     */
    private static function timestamps(mixed $column): array
    {
        // the JSON column as read, or already decoded (a cast); null is no timestamp
        $timestamps = \is_string($column) ? json_decode($column, true) : $column ?? [];
        if (!\is_array($timestamps) || !array_is_list($timestamps)) {
            return [new Timestamp(Timestamp::UNREADABLE, '', \is_string($column) ? $column : (string) json_encode($column))];
        }

        return \array_map(static function (mixed $timestamp): Timestamp {
            try {
                return Timestamp::fromArray(\is_array($timestamp) ? $timestamp : []);
            } catch (InvalidArgumentException) {
                return new Timestamp(Timestamp::UNREADABLE, '', (string) json_encode($timestamp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
        }, $timestamps);
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
