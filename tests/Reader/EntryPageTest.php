<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Reader;

use DH\Auditor\Model\Entry;
use DH\Auditor\Reader\EntryPage;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class EntryPageTest extends TestCase
{
    public function testEmptyLastPage(): void
    {
        $page = new EntryPage([]);

        $this->assertTrue($page->isEmpty());
        $this->assertFalse($page->hasMore());
    }

    public function testPageWithMore(): void
    {
        $entry = Entry::fromArray(['id' => 1, 'type' => 'insert']);
        $page = new EntryPage([$entry], 'cursor');

        $this->assertFalse($page->isEmpty());
        $this->assertTrue($page->hasMore());
        $this->assertSame([$entry], $page->entries);
        $this->assertSame('cursor', $page->nextCursor);
    }
}
