<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;

/**
 * Provider-agnostic read contract of the audit log: the entries matching some criteria, across the audit tables of
 * the audited entities, most recent first, by pages.
 *
 * A provider implements it on top of its own reader, which keeps its richer, storage-specific API. The access rules
 * of the provider apply: the "view" role of each entity (role checker) and the read scope, when the provider has one.
 */
interface AuditReaderInterface
{
    /**
     * FQCNs of the audited entities whose entries the current user can read, sorted.
     *
     * @return list<string>
     */
    public function getReadableEntities(): array;

    /**
     * A page of the entries matching $criteria, most recent first (created_at, then transaction and id, descending).
     *
     * A page holds at least $limit entries unless it is the last one, and more when needed to keep the transaction of
     * its last entry whole: an action is never split between two pages.
     *
     * Without entities in the criteria, the entities the current user cannot read are skipped.
     *
     * @param int         $limit minimum number of entries of the page (unless it is the last one), at least 1
     * @param null|string $after cursor of the previous page (EntryPage::$nextCursor), to read older entries
     *
     * @throws AccessDeniedException    when the criteria name an entity the current user cannot read
     * @throws InvalidArgumentException when the criteria name an entity that is not audited, when the cursor is not
     *                                  one this reader returned, when $limit is lower than 1, or when a criterion is
     *                                  not supported by the storage
     */
    public function find(EntryCriteria $criteria, int $limit = 50, ?string $after = null): EntryPage;
}
