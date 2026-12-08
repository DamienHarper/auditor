<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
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
     *                                (an empty page is always the last one)
     */
    public function __construct(
        public array $entries,
        public ?string $nextCursor = null,
    ) {
        if ([] === $entries && null !== $nextCursor) {
            throw new InvalidArgumentException('An empty page is the last one: it cannot have a next cursor.');
        }
    }

    public function isEmpty(): bool
    {
        return [] === $this->entries;
    }

    public function hasMore(): bool
    {
        return null !== $this->nextCursor;
    }
}
