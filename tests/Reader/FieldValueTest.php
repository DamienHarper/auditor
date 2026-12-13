<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Reader\FieldValue;
use DH\Auditor\Reader\ValueSide;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class FieldValueTest extends TestCase
{
    public function testNewValueByDefault(): void
    {
        $value = new FieldValue('status', 'cancelled');

        $this->assertSame('status', $value->field);
        $this->assertSame('cancelled', $value->value);
        $this->assertSame(ValueSide::New, $value->side);
        $this->assertSame(ValueSide::Old, new FieldValue('total', 42, ValueSide::Old)->side);
    }

    public function testEmptyField(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be empty');

        new FieldValue('', 'x');
    }

    public function testNonFiniteValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot be NAN nor INF');

        new FieldValue('total', NAN);
    }
}
