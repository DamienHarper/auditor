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
     * @param null|Field $field the field that holds the values, whose texts may be numbers
     */
    public static function same(mixed $a, mixed $b, ?Field $field = null): bool
    {
        if ($a instanceof Reference || $b instanceof Reference) {
            // the class may differ: a parent class, or a subclass
            return $a instanceof Reference && $b instanceof Reference && $a->id === $b->id;
        }

        if (\is_array($a) || \is_array($b)) {
            return self::sameInDocument($a, $b);
        }

        if (null === $a || null === $b || !\is_scalar($a) || !\is_scalar($b)) {
            return $a === $b;
        }

        if (\is_string($a) && \is_string($b) && true !== $field?->numeric) {
            return $a === $b;
        }

        if ((\is_float($a) || \is_float($b)) && is_numeric($a) && is_numeric($b) && \sprintf('%.13e', $a) === \sprintf('%.13e', $b)) {
            // PDO sends a float with the 14 digits of the "precision" setting of PHP, an entry holds them all
            return true;
        }

        [$a, $b] = [self::canonical($a), self::canonical($b)];
        if (true === $field?->numeric) {
            [$a, $b] = [self::number($a), self::number($b)];
        }

        return $a === $b || null !== $field?->scale && self::rounded($a, $field->scale) === self::rounded($b, $field->scale);
    }

    /**
     * Compares two values of a JSON document, where the type is a part of the value: only 60.0 and 60 are the same.
     */
    public static function sameInDocument(mixed $a, mixed $b): bool
    {
        if (\is_array($a) && \is_array($b)) {
            return \count($a) === \count($b)
                && array_all($a, static fn (mixed $value, int|string $key): bool => \array_key_exists($key, $b) && self::sameInDocument($value, $b[$key]));
        }

        if ((\is_int($a) || \is_float($a)) && (\is_int($b) || \is_float($b))) {
            return self::canonical($a) === self::canonical($b);
        }

        return $a === $b;
    }

    /**
     * A number as a column with this scale holds it. One that has no more decimals is left as it is: a float would lose
     * the last digits of a long one.
     */
    private static function rounded(string $value, int $scale): string
    {
        if (!is_numeric($value) || 1 !== preg_match('/\.\d{'.($scale + 1).'}|e/i', $value)) {
            return $value;
        }

        return self::canonical(number_format(round((float) $value, $scale), $scale, '.', ''));
    }

    /**
     * The text of a number as a database gives it back: ".5", "05" and "+5" are "0.5" and "5".
     */
    private static function number(string $value): string
    {
        if (!is_numeric($value) || 1 !== preg_match('/^\s*([+-]?)0*(\d*)\.?(\d*?)0*\s*$/D', str_contains($value, '.') ? $value : mb_rtrim($value).'.', $parts)) {
            return $value;
        }

        $number = ('' === $parts[2] ? '0' : $parts[2]).('' === $parts[3] ? '' : '.'.$parts[3]);

        return '-' === $parts[1] && '0' !== $number ? '-'.$number : $number;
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
