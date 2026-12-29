<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Revert;

use DH\Auditor\Revert\JsonDiff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class JsonDiffTest extends TestCase
{
    /**
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     * @param array<array-key, mixed> $diff
     */
    #[DataProvider('provideBothWaysCases')]
    public function testBothWays(array $before, array $after, array $diff): void
    {
        $conflict = false;

        $this->assertSame($before, JsonDiff::revert($diff, $after, $conflict));
        $this->assertSame($after, JsonDiff::apply($diff, $before, $conflict));
        $this->assertFalse($conflict);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, array<array-key, mixed>, array<array-key, mixed>}>
     */
    public static function provideBothWaysCases(): iterable
    {
        yield 'a value' => [['a' => 1, 'b' => 2], ['a' => 1, 'b' => 3], ['b' => ['old' => 2, 'new' => 3]]];

        yield 'a key added' => [['a' => 1], ['a' => 1, 'b' => null], ['b' => ['new' => null]]];

        yield 'a key removed' => [['a' => 1, 'b' => 2], ['a' => 1], ['b' => ['old' => 2]]];

        yield 'a nested value' => [['a' => ['b' => 1, 'c' => 2]], ['a' => ['b' => 1, 'c' => 3]], ['a' => ['c' => ['old' => 2, 'new' => 3]]]];

        yield 'a nested array added' => [['x' => 1], ['x' => 1, 'a' => ['b' => ['c' => 1]]], ['a' => ['b' => ['c' => ['new' => 1]]]]];

        yield 'a nested array removed' => [['x' => 1, 'a' => ['b' => 1]], ['x' => 1], ['a' => ['b' => ['old' => 1]]]];

        yield 'a nested key replaced' => [['a' => ['b' => 1]], ['a' => ['c' => 1]], ['a' => ['b' => ['old' => 1], 'c' => ['new' => 1]]]];

        yield 'an empty array added' => [['x' => 1], ['x' => 1, 'a' => []], ['a' => []]];

        yield 'an empty array removed' => [['x' => 1, 'a' => []], ['x' => 1], ['a' => []]];

        yield 'a scalar replaced by an array' => [['a' => 1], ['a' => [2]], ['a' => ['old' => 1, 'new' => [2]]]];

        yield 'the first item of a list' => [['x', 'y', 'z'], ['y', 'z'], [0 => ['old' => 'x', 'new' => 'y'], 1 => ['old' => 'y', 'new' => 'z'], 2 => ['old' => 'z']]];
    }

    public function testAnItemPutBackInAListIsInItsPlace(): void
    {
        $this->assertSame(['x', 'y'], JsonDiff::revert([0 => ['old' => 'x']], [1 => 'y']));
    }

    /**
     * @param array<array-key, mixed> $diff
     * @param list<string>            $value
     * @param list<string>            $expected
     */
    #[TestWith([[1 => ['new' => 'b']], ['a', 'b', 'c'], ['a', 'c'], true])]
    #[TestWith([['tags' => [0 => ['new' => 'b']]], ['tags' => ['b', 'c']], ['tags' => ['c']], true])]
    #[TestWith([[1 => ['new' => 'b']], ['a', 'b'], ['a'], false])]
    // the action closed the gap of [0 => 'a', 2 => 'c']
    #[TestWith([[1 => ['new' => 'c'], 2 => ['old' => 'c']], ['a', 'c'], [0 => 'a', 2 => 'c'], false])]
    public function testAnItemAddedToAListSinceIsAConflictAndTheListStaysAList(array $diff, array $value, array $expected, bool $isConflict): void
    {
        $conflict = false;

        $this->assertSame($expected, JsonDiff::revert($diff, $value, $conflict));
        $this->assertSame($isConflict, $conflict);
    }

    public function testTheHistoryKeepsTheGapsOfAList(): void
    {
        $this->assertSame([0 => 'a', 2 => 'c'], JsonDiff::apply([1 => ['old' => 'b']], ['a', 'b', 'c']));
    }

    public function testTheOtherKeysAreLeftAsTheyAre(): void
    {
        $conflict = false;

        $this->assertSame(['a' => 1, 'other' => 'since'], JsonDiff::revert(['a' => ['old' => 1, 'new' => 2]], ['a' => 2, 'other' => 'since'], $conflict));
        $this->assertFalse($conflict);
    }

    public function testAChangeAlreadyRevertedIsNoConflict(): void
    {
        $conflict = false;
        JsonDiff::revert(['a' => ['old' => 1, 'new' => 2], 'b' => ['new' => 1]], ['a' => 1], $conflict);

        $this->assertFalse($conflict);
    }

    /**
     * @param array<array-key, mixed> $diff
     * @param array<array-key, mixed> $value
     */
    #[DataProvider('provideAValueChangedSinceIsAConflictCases')]
    public function testAValueChangedSinceIsAConflict(array $diff, array $value): void
    {
        $conflict = false;
        JsonDiff::revert($diff, $value, $conflict);

        $this->assertTrue($conflict);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, array<array-key, mixed>}>
     */
    public static function provideAValueChangedSinceIsAConflictCases(): iterable
    {
        yield 'another value' => [['a' => ['old' => 1, 'new' => 2]], ['a' => 3]];

        yield 'a key gone' => [['a' => ['old' => 1, 'new' => 2]], []];

        yield 'a removed key set since' => [['a' => ['old' => 1]], ['a' => 2]];

        yield 'an added key changed since' => [['a' => ['new' => 1]], ['a' => 2]];

        yield 'an empty array filled since' => [['a' => []], ['a' => [1]]];

        yield 'a nested array replaced by a scalar' => [['a' => ['b' => ['old' => 1, 'new' => 2]]], ['a' => 'x']];

        yield 'not a diff' => [['a' => 1], ['a' => 1]];
    }

    public function testHasOnly(): void
    {
        $this->assertTrue(JsonDiff::hasOnly(['a' => ['new' => 1], 'b' => ['c' => ['new' => 2], 'd' => []]], 'new'));
        $this->assertFalse(JsonDiff::hasOnly(['a' => ['new' => 1], 'b' => ['c' => ['old' => 1, 'new' => 2]]], 'new'));
        $this->assertFalse(JsonDiff::hasOnly(['a' => ['old' => 1]], 'new'));
    }
}
