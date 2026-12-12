<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Reader\EntryCountTest;

/**
 * Number of entries and of actions matching some criteria, returned by AuditStatisticsInterface::count().
 *
 * An action is a transaction: the entries one flush wrote. An action that wrote the entries of several entities is
 * counted once in $actions and once for each of these entities in $entities.
 *
 * @see EntryCountTest
 */
final readonly class EntryCount
{
    /**
     * @param int                                              $entries  number of entries
     * @param int                                              $actions  number of actions (transactions)
     * @param array<string, array{entries: int, actions: int}> $entities counts of each entity read, by FQCN (the
     *                                                                   entities without any entry included), sorted
     */
    public function __construct(
        public int $entries,
        public int $actions,
        public array $entities = [],
    ) {
        // a negative number of entries is below the number of actions; no action for some entries is not refused: a
        // reader that counts the actions first sees the entries written in the meantime
        foreach ([['entries' => $entries, 'actions' => $actions], ...array_values($entities)] as $counts) {
            if ($counts['actions'] < 0 || $counts['actions'] > $counts['entries']) {
                throw new InvalidArgumentException('Counts cannot be negative, and there cannot be more actions than entries.');
            }
        }
    }
}
