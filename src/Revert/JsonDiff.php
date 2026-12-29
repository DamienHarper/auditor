<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

use DH\Auditor\Model\Entry;
use DH\Auditor\Tests\Revert\JsonDiffTest;

/**
 * Applies the deep diff of a JSON column, forward or backward, to a value of that column.
 *
 * A deep diff only holds the keys that changed: the other ones are left as they are.
 *
 * @see JsonDiffTest
 */
final class JsonDiff
{
    /**
     * Value before the change, from the one after it.
     *
     * @param array<array-key, mixed>      $diff
     * @param null|array<array-key, mixed> $value
     * @param bool                         $conflict set to true when $value is not the one the change left
     *
     * @return array<array-key, mixed>
     */
    public static function revert(array $diff, ?array $value, bool &$conflict = false): array
    {
        return self::patch($diff, $value ?? [], 'new', 'old', $conflict, true);
    }

    /**
     * Value after the change, from the one before it.
     *
     * @param array<array-key, mixed>      $diff
     * @param null|array<array-key, mixed> $value
     * @param bool                         $conflict set to true when $value is not the one the change found
     *
     * @return array<array-key, mixed>
     */
    public static function apply(array $diff, ?array $value, bool &$conflict = false): array
    {
        return self::patch($diff, $value ?? [], 'old', 'new', $conflict, false);
    }

    /**
     * Whether the change replaced nothing: every leaf of the diff only holds $side ("new": all was added).
     *
     * @param array<array-key, mixed> $diff
     */
    public static function hasOnly(array $diff, string $side): bool
    {
        return array_all($diff, static fn (mixed $node): bool => \is_array($node)
            && (Entry::isDiffLeaf($node) ? [$side] === array_keys($node) : self::hasOnly($node, $side)));
    }

    /**
     * @param array<array-key, mixed> $diff
     * @param array<array-key, mixed> $value
     * @param bool                    $closeGaps whether a list stays a list when an item was added after the ones removed
     *
     * @return array<array-key, mixed>
     */
    private static function patch(array $diff, array $value, string $from, string $to, bool &$conflict, bool $closeGaps): array
    {
        $isList = [] !== $value && array_is_list($value);
        foreach ($diff as $key => $node) {
            $exists = \array_key_exists($key, $value);
            if (!\is_array($node)) {
                $conflict = true;

                continue;
            }

            if ([] === $node) {
                // an empty array, added or removed: the diff does not tell which
                if (!$exists) {
                    $value[$key] = [];
                } elseif ([] === $value[$key]) {
                    unset($value[$key]);
                } else {
                    $conflict = true;
                }

                continue;
            }

            if (Entry::isDiffLeaf($node)) {
                $isExpected = \array_key_exists($from, $node)
                    ? $exists && ValueComparator::sameInDocument($value[$key], $node[$from])
                    : !$exists;
                $isDone = \array_key_exists($to, $node)
                    ? $exists && ValueComparator::sameInDocument($value[$key], $node[$to])
                    : !$exists;
                $conflict = $conflict || (!$isExpected && !$isDone);
                if (\array_key_exists($to, $node)) {
                    $value[$key] = $node[$to];
                } else {
                    unset($value[$key]);
                }

                continue;
            }

            $child = $value[$key] ?? [];
            if (!\is_array($child)) {
                $conflict = true;
                $child = [];
            }

            $child = self::patch($node, $child, $from, $to, $conflict, $closeGaps);
            if ([] === $child && self::hasOnly($node, $from)) {
                unset($value[$key]);
            } else {
                $value[$key] = $child;
            }
        }

        // a list whose items come back is in order again
        if (array_all(array_keys($value), static fn (int|string $key): bool => \is_int($key))) {
            ksort($value);
        }

        // the items added since moved into the place of the ones removed: a gap would make an object of the list
        if ($closeGaps && $isList && !array_is_list($value) && !isset($diff[array_key_last($value)])) {
            $conflict = true;

            return array_values($value);
        }

        return $value;
    }
}
