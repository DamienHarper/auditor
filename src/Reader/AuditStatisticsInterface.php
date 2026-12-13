<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;

/**
 * Counts of the audit log, for the criteria of AuditReaderInterface::find(), with the same access rules.
 *
 * A reader implements it next to AuditReaderInterface when its storage can count without reading every entry. Code
 * written for any provider checks it with instanceof.
 */
interface AuditStatisticsInterface
{
    /**
     * Number of entries and of actions matching $criteria, in all and for each entity read.
     *
     * @throws AccessDeniedException    when the criteria name an entity the current user cannot read
     * @throws InvalidArgumentException when the criteria name an entity that is not audited, or when a criterion is
     *                                  not supported by the storage
     */
    public function count(EntryCriteria $criteria): EntryCount;

    /**
     * Number of actions matching $criteria by day of their entries ("Y-m-d", in the timezone of the audit log, days in
     * ascending order, the days without any action left out). An action whose entries span midnight counts on each
     * of its days.
     *
     * @return array<string, int>
     *
     * @throws AccessDeniedException    when the criteria name an entity the current user cannot read
     * @throws InvalidArgumentException when the criteria name an entity that is not audited, or when a criterion is
     *                                  not supported by the storage
     */
    public function countActionsByDay(EntryCriteria $criteria): array;
}
