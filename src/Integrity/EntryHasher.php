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
     * Columns of the schema v1, which Entry::fromArray() reads whenever a row has them (a table upgraded in place, or a
     * column added afterwards): covered by the hash when they hold a value, so that giving an entry an author, an IP or
     * a transaction through them is detected. An entry written in the schema v2 leaves them null: its canonical form
     * does not change.
     */
    public const array LEGACY_COLUMNS = ['transaction_hash', 'blame_user', 'blame_user_fqdn', 'blame_user_firewall', 'ip'];

    /**
     * Columns holding JSON: decoded, then encoded again with their objects sorted by key.
     */
    public const array JSON_COLUMNS = ['diffs', 'extra_data', 'blame'];

    private const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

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
     * Whether an entry of a chained audit table holds something else than what was hashed when it was written: it was
     * modified, or redacted, since. An entry without hash (written before the chain) is not told altered.
     *
     * Only the entry itself is checked: ChainVerifier tells the ones deleted, added or moved.
     *
     * @param array<string, mixed> $row the columns of the entry, "hash" and "previous_hash" included
     */
    public static function isAltered(array $row): bool
    {
        if (null === ($row['hash'] ?? null)) {
            return false;
        }

        try {
            return $row['hash'] !== self::hash($row, self::string('previous_hash', $row['previous_hash'] ?? ''));
        } catch (InvalidArgumentException) {
            return true;
        }
    }

    /**
     * Canonical form of an entry: a JSON object of the format version and the columns of self::COLUMNS, keys sorted.
     *
     * - a missing column is null
     * - a column of self::LEGACY_COLUMNS is added, as a string, when it holds a value; left out otherwise
     * - schema_version is an integer, the other plain columns are strings (or null)
     * - the JSON columns are decoded then encoded again, objects (empty ones included) sorted by key at every level,
     *   lists kept in order (integers beyond 64 bits are floats, as JSON columns store them)
     * - created_at is read as a date and written "Y-m-d H:i:s.u", without time zone conversion; a value with an offset
     *   is refused, digits beyond the microsecond must be zeros
     * - encoded with JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS (other control
     *   characters escaped, "\u001f" or "\n"), floats in their shortest round-trip form keeping a fractional part
     *   ("1.0", "0.1"), whatever the serialize_precision setting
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
                \in_array($column, self::JSON_COLUMNS, true) => self::normalize(self::decode($column, $value)),
                default => self::string($column, $value),
            };
        }

        foreach (self::LEGACY_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            if (null !== $value) {
                $canonical[$column] = self::string($column, $value);
            }
        }

        ksort($canonical, SORT_STRING);

        return self::json($canonical);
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
        return self::json(self::sortKeys($value));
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

    /**
     * JSON of a canonical structure: floats in their shortest round-trip form, whatever serialize_precision.
     *
     * @throws \JsonException
     */
    private static function json(mixed $value): string
    {
        $precision = \ini_get('serialize_precision');
        if ('-1' === $precision) {
            return json_encode($value, self::JSON_FLAGS);
        }

        ini_set('serialize_precision', '-1');

        try {
            return json_encode($value, self::JSON_FLAGS);
        } finally {
            ini_set('serialize_precision', false === $precision ? '-1' : $precision);
        }
    }

    /**
     * A decoded JSON value with the keys of its objects sorted at every level; objects stay objects (an empty object
     * or one with keys "0", "1"… is not a list), except those read as arrays, whose keys are sorted the same way.
     */
    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $items = [];
            foreach (get_object_vars($value) as $key => $item) {
                $items[(string) $key] = self::normalize($item);
            }

            ksort($items, SORT_STRING);

            return (object) $items;
        }

        if (\is_array($value)) {
            $value = \array_map(self::normalize(...), $value);
            if (!array_is_list($value)) {
                // an object read as an array (a key starting with a NUL byte): its keys are sorted too
                ksort($value, SORT_STRING);
            }

            return $value;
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
            return json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $jsonException) {
            // a key PHP cannot hold as a property (one starting with a NUL byte, as (array) gives private
            // properties): read as arrays, where only lists and objects of such keys can be told apart
            $decoded = json_decode($value, true, 512);
            if (null !== $decoded || 'null' === mb_trim($value)) {
                return $decoded;
            }

            throw new InvalidArgumentException(\sprintf('The "%s" column of an audit entry is not valid JSON: %s', $column, $jsonException->getMessage()), 0, $jsonException);
        }
    }

    private static function date(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s.u');
        }

        // "Y-m-d H:i:s" (or a "T"), a fraction of any length (PostgreSQL drops its trailing zeros, SQL Server writes 7
        // digits). No offset: the entries are written without time zone, a column with one would read them shifted.
        if (\is_string($value) && 1 === preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.(\d{1,6})0*)?$/D', mb_trim($value), $parts)) {
            // read as is: the time zone given here only avoids a conversion
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', \sprintf('%s %s.%s', $parts[1], $parts[2], mb_str_pad($parts[3] ?? '', 6, '0')), self::$utc ??= new \DateTimeZone('UTC'));
            if ($date instanceof \DateTimeImmutable && $parts[1].' '.$parts[2] === $date->format('Y-m-d H:i:s')) {
                return $date->format('Y-m-d H:i:s.u');
            }
        }

        throw new InvalidArgumentException('The "created_at" column of an audit entry must be a date without time zone ("Y-m-d H:i:s", with an optional fraction).');
    }
}
