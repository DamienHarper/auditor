<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Reader\EntryCount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class EntryCountTest extends TestCase
{
    public function testCounts(): void
    {
        $count = new EntryCount(5, 3, ['App\Post' => ['entries' => 3, 'actions' => 2], 'App\Tag' => ['entries' => 2, 'actions' => 2]]);

        $this->assertSame(5, $count->entries);
        $this->assertSame(3, $count->actions);
        $this->assertSame(['entries' => 2, 'actions' => 2], $count->entities['App\Tag']);
        $this->assertSame([], new EntryCount(0, 0)->entities);
    }

    #[DataProvider('provideInvalidCountsCases')]
    public function testInvalidCounts(int $entries, int $actions): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EntryCount($entries, $actions);
    }

    #[DataProvider('provideInvalidCountsCases')]
    public function testInvalidCountsOfAnEntity(int $entries, int $actions): void
    {
        $this->expectException(InvalidArgumentException::class);

        new EntryCount(10, 5, ['App\Post' => ['entries' => 3, 'actions' => 2], 'App\Tag' => ['entries' => $entries, 'actions' => $actions]]);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideInvalidCountsCases(): iterable
    {
        yield 'negative entries' => [-1, 0];

        yield 'negative actions' => [1, -1];

        yield 'more actions than entries' => [1, 2];
    }

    public function testEntriesWithoutActionAreAccepted(): void
    {
        // a reader counts the actions first: entries written in the meantime have no action counted
        $this->assertSame(0, new EntryCount(1, 0)->actions);
    }
}
