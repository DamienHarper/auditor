<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\EntryHasherTest;

/**
 * Hashes the audit entries of a chained audit table: each entry carries the hash of its canonical form and of the
 * entry written before it in the same table.
 *
 * The canonical form is computed from the values a database returns, not from the text written: MySQL and MariaDB
 * reorder the keys of a JSON column, PostgreSQL (jsonb) adds spaces and reorders them too, SQLite and MariaDB keep the
 * escapes of json_encode(), PostgreSQL drops the trailing zeros of the microseconds. The hash of an entry survives all
 * of these. The format is versioned and documented, so that a third party can compute the same hashes.
 *
 * @see EntryHasherTest
 */
final class EntryHasher
{
    /**
     * Version of the canonical form, part of every hash.
     */
    public const int VERSION = 1;

    /**
     * Previous hash of the first entry of a chain.
     */
    public const string GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /**
     * Columns of an audit table covered by the hash.
     */
    public const array COLUMNS = [
        'schema_version',
        'type',
        'object_id',
        'discriminator',
        'transaction_id',
        'diffs',
        'extra_data',
        'blame_id',
        'blame',
        'created_at',
    ];

    /**
     * Columns holding JSON: decoded, then encoded again with their objects sorted by key.
     */
    public const array JSON_COLUMNS = ['diffs', 'extra_data', 'blame'];

    private const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    private static ?\DateTimeZone $utc = null;

    /**
     * Hash of an entry: SHA-256, in hexadecimal, of the previous hash, a line feed and the canonical form of the entry.
     *
     * @param array<string, mixed> $row the columns of the entry, as written or as read back from the database
     *
     * @throws InvalidArgumentException when a value cannot be read (invalid JSON, invalid date) or the previous hash
     *                                  is not 64 hexadecimal characters
     */
    public static function hash(array $row, string $previousHash): string
    {
        if (!self::isHash($previousHash)) {
            throw new InvalidArgumentException(\sprintf('The previous hash of an audit entry must be 64 hexadecimal characters, "%s" given.', $previousHash));
        }

        return hash('sha256', $previousHash."\n".self::canonicalize($row));
    }

    /**
     * Canonical form of an entry: a JSON object of the format version and the columns of self::COLUMNS, keys sorted.
     *
     * - a missing column is null
     * - schema_version is an integer, the other plain columns are strings (or null)
     * - the JSON columns are decoded then encoded again, objects sorted by key at every level, lists kept in order
     * - created_at is read as a date and written "Y-m-d H:i:s.u", without time zone conversion
     * - strings unescaped (JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), floats keep their fractional part
     *
     * @param array<string, mixed> $row
     *
     * @throws InvalidArgumentException when a value cannot be read
     */
    public static function canonicalize(array $row): string
    {
        $canonical = ['v' => self::VERSION];
        foreach (self::COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $canonical[$column] = match (true) {
                null === $value => null,
                'schema_version' === $column => self::integer($column, $value),
                'created_at' === $column => self::date($value),
                \in_array($column, self::JSON_COLUMNS, true) => self::sortKeys(self::decode($column, $value)),
                default => self::string($column, $value),
            };
        }

        ksort($canonical, SORT_STRING);

        return json_encode($canonical, self::JSON_FLAGS);
    }

    /**
     * Whether $value is a hash: 64 lowercase hexadecimal characters.
     */
    public static function isHash(mixed $value): bool
    {
        return \is_string($value) && 1 === preg_match('/^[0-9a-f]{64}$/D', $value);
    }

    /**
     * Encodes a canonical structure (keys sorted at every level) with the flags of the canonical form.
     *
     * @throws \JsonException
     */
    public static function encode(mixed $value): string
    {
        return json_encode(self::sortKeys($value), self::JSON_FLAGS);
    }

    /**
     * Sorts the keys of the objects (arrays that are not lists) of $value, at every level.
     */
    public static function sortKeys(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            if (\is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }

        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    private static function integer(string $column, mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }

        if (\is_string($value) && 1 === preg_match('/^-?\d+$/D', mb_trim($value))) {
            return (int) $value;
        }

        throw new InvalidArgumentException(\sprintf('The "%s" column of an audit entry must be an integer.', $column));
    }

    private static function string(string $column, mixed $value): string
    {
        if (\is_string($value) || \is_int($value)) {
            return (string) $value;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        throw new InvalidArgumentException(\sprintf('The "%s" column of an audit entry must be a string.', $column));
    }

    private static function decode(string $column, mixed $value): mixed
    {
        if (\is_resource($value)) {
            $value = stream_get_contents($value);
        }

        if (!\is_string($value)) {
            throw new InvalidArgumentException(\sprintf('The "%s" column of an audit entry must be a JSON string.', $column));
        }

        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $jsonException) {
            throw new InvalidArgumentException(\sprintf('The "%s" column of an audit entry is not valid JSON: %s', $column, $jsonException->getMessage()), 0, $jsonException);
        }
    }

    private static function date(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s.u');
        }

        if (\is_string($value)) {
            // A string without time zone, read as is: the time zone given here only avoids a conversion. The fraction
            // may have fewer than 6 digits: PostgreSQL drops its trailing zeros ("12:00:00.5").
            $utc = self::$utc ??= new \DateTimeZone('UTC');
            $date = 19 === mb_strlen($value)
                ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $utc)
                : \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, $utc);
            if ($date instanceof \DateTimeImmutable) {
                return $date->format('Y-m-d H:i:s.u');
            }
        }

        throw new InvalidArgumentException('The "created_at" column of an audit entry must be a date ("Y-m-d H:i:s" or "Y-m-d H:i:s.u").');
    }
}
