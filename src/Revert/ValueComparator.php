<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

use DH\Auditor\Tests\Revert\ValueComparatorTest;

/**
 * Compares a value read from an audit entry with a value read from the database, which may differ in type only: a JSON
 * document writes 60.0 as 60, a driver returns a boolean as 1, a decimal comes back with trailing zeros.
 *
 * Two texts are the same when they are identical ("1.1" and "1.10" are two versions), unless they are numbers.
 *
 * @see ValueComparatorTest
 */
final class ValueComparator
{
    /**
     * @param bool $numeric whether the values are those of a numeric field, whose texts are numbers
     */
    public static function same(mixed $a, mixed $b, bool $numeric = false): bool
    {
        if ($a instanceof Reference || $b instanceof Reference) {
            // the class may differ: a parent class, or a subclass
            return $a instanceof Reference && $b instanceof Reference && $a->id === $b->id;
        }

        if (\is_array($a) || \is_array($b)) {
            if (!\is_array($a) || !\is_array($b) || \count($a) !== \count($b)) {
                return false;
            }

            return array_all($a, static fn (mixed $value, int|string $key): bool => \array_key_exists($key, $b) && self::same($value, $b[$key]));
        }

        if (null === $a || null === $b || !\is_scalar($a) || !\is_scalar($b)) {
            return $a === $b;
        }

        if (\is_string($a) && \is_string($b) && !$numeric) {
            return $a === $b;
        }

        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(bool|float|int|string $value): string
    {
        $value = match (true) {
            \is_bool($value) => $value ? '1' : '0',
            \is_float($value) => (string) json_encode($value),
            default => (string) $value,
        };

        // a decimal without its trailing zeros; "007" and "1e3" are texts
        return 1 === preg_match('/^-?(?:0|[1-9]\d*)\.\d+$/D', $value) ? mb_rtrim(mb_rtrim($value, '0'), '.') : $value;
    }
}
