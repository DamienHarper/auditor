<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Revert;

use DH\Auditor\Revert\Field;
use DH\Auditor\Revert\FieldKind;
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

        yield 'a code and a number' => ['007', 7, false];

        yield 'an exponent is a text' => ['1e3', '1000', false];

        yield 'a document whose text became a number' => [['code' => '5'], ['code' => 5], false];

        yield 'a document whose boolean became a number' => [[['on' => true]], [['on' => 1]], false];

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
    #[TestWith(['.5', '0.50', true])]
    #[TestWith(['05', '5', true])]
    #[TestWith(['+5', '5.00', true])]
    #[TestWith(['5.', '5', true])]
    #[TestWith(['-0', '0', true])]
    #[TestWith(['-5', '5', false])]
    #[TestWith(['500', '5', false])]
    #[TestWith(['5a', '5', false])]
    #[TestWith([100 / 3, '33.333333333333', true])]
    #[TestWith([100 / 3, '33.33333333333', false])]
    #[TestWith(['33.333333333333336', '33.333333333333', false])]
    public function testTheTextsOfANumericFieldAreNumbers(float|string $a, string $b, bool $expected): void
    {
        $this->assertSame($expected, ValueComparator::same($a, $b, new Field(FieldKind::Value, numeric: true)));
    }

    #[TestWith([100 / 3, '33.33', true])]
    #[TestWith(['2.675', '2.68', true])]
    #[TestWith([0.000_01, '0.00', true])]
    #[TestWith(['-1.999', -2, true])]
    #[TestWith(['33.339', '33.33', false])]
    #[TestWith(['33.34', '33.33', false])]
    #[TestWith(['12345678901234567.89', '12345678901234567.88', false])]
    public function testADecimalIsRoundedByTheDatabase(float|int|string $a, float|int|string $b, bool $expected): void
    {
        $this->assertSame($expected, ValueComparator::same($a, $b, new Field(FieldKind::Value, numeric: true, scale: 2)));
        $this->assertSame($expected, ValueComparator::same($b, $a, new Field(FieldKind::Value, numeric: true, scale: 2)));
    }

    public function testTheTypeIsAPartOfTheValuesOfADocument(): void
    {
        $this->assertFalse(ValueComparator::sameInDocument('5', 5));
        $this->assertFalse(ValueComparator::sameInDocument(true, 1));
        $this->assertTrue(ValueComparator::sameInDocument(60.0, 60));
    }
}
