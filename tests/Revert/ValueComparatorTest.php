<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Revert;

use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\ValueComparator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ValueComparatorTest extends TestCase
{
    #[DataProvider('provideSameCases')]
    public function testSame(mixed $a, mixed $b, bool $expected): void
    {
        $this->assertSame($expected, ValueComparator::same($a, $b));
        $this->assertSame($expected, ValueComparator::same($b, $a));
    }

    /**
     * @return iterable<string, array{mixed, mixed, bool}>
     */
    public static function provideSameCases(): iterable
    {
        yield 'a float written as an integer' => [60.0, 60, true];

        yield 'a boolean of a driver' => [true, 1, true];

        yield 'false and "0"' => [false, '0', true];

        yield 'an integer of a driver' => ['42', 42, true];

        yield 'a decimal of a driver' => ['1.50', 1.5, true];

        yield 'two texts' => ['1.10', '1.1', false];

        yield 'a document that holds two texts' => [['version' => '1.10'], ['version' => '1.1'], false];

        yield 'an integer keeps its zeros' => ['100', '1', false];

        yield 'a code is a text' => ['007', '7', false];

        yield 'an exponent is a text' => ['1e3', '1000', false];

        yield 'null and empty' => [null, '', false];

        yield 'null and false' => [false, null, false];

        yield 'two nulls' => [null, null, true];

        yield 'the order of the keys' => [['a' => 1, 'b' => [2]], ['b' => [2.0], 'a' => 1], true];

        yield 'another key' => [['a' => null], ['b' => null], false];

        yield 'one more key' => [['a' => 1], ['a' => 1, 'b' => 1], false];

        yield 'an array and a scalar' => [[], '', false];

        yield 'the same reference' => [new Reference('Post', '1'), new Reference('SpecialPost', '1'), true];

        yield 'another reference' => [new Reference('Post', '1'), new Reference('Post', '2'), false];

        yield 'a reference and nothing' => [new Reference('Post', '1'), null, false];
    }

    #[TestWith(['1.50', '1.5', true])]
    #[TestWith(['60.00', '60', true])]
    #[TestWith(['100', '1', false])]
    #[TestWith(['1.51', '1.5', false])]
    public function testTheTextsOfANumericFieldAreNumbers(string $a, string $b, bool $expected): void
    {
        $this->assertSame($expected, ValueComparator::same($a, $b, true));
    }
}
