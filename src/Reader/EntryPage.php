<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Model\Entry;
use DH\Auditor\Tests\Reader\EntryPageTest;

/**
 * A page of entries returned by AuditReaderInterface::find().
 *
 * @see EntryPageTest
 */
final readonly class EntryPage
{
    /**
     * @param list<Entry> $entries    entries of the page, most recent first
     * @param null|string $nextCursor cursor to pass to find() to read the next (older) page, null on the last page
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor = null,
    ) {}

    public function isEmpty(): bool
    {
        return [] === $this->entries;
    }

    public function hasMore(): bool
    {
        return null !== $this->nextCursor;
    }
}
