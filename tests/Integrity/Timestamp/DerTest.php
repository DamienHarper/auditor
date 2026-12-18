<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Timestamp\Der;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class DerTest extends TestCase
{
    public function testItEncodesTheElementsOfATimestampRequest(): void
    {
        $this->assertSame('300d06096086480165030402010500', bin2hex(Der::sequence(Der::oid('2.16.840.1.101.3.4.2.1'), Der::null())));
        $this->assertSame('020101', bin2hex(Der::integer("\1")));
        $this->assertSame('02020080', bin2hex(Der::integer("\x80")), 'a leading zero keeps the integer positive');
        $this->assertSame('020100', bin2hex(Der::integer("\0\0")));
        $this->assertSame('0101ff', bin2hex(Der::boolean(true)));
        $this->assertSame('010100', bin2hex(Der::boolean(false)));
        $this->assertSame('0403616263', bin2hex(Der::octetString('abc')));
    }

    public function testLongContentsHaveALongFormLength(): void
    {
        $element = Der::octetString(str_repeat('a', 300));

        $this->assertSame('0482012c', bin2hex(mb_substr($element, 0, 4, '8bit')));
        $this->assertSame([Der::OCTET_STRING, str_repeat('a', 300)], Der::readOne($element));
    }

    #[DataProvider('provideObjectIdentifiersRoundTripCases')]
    public function testObjectIdentifiersRoundTrip(string $oid): void
    {
        [$tag, $content] = Der::readOne(Der::oid($oid));

        $this->assertSame(Der::OID, $tag);
        $this->assertSame($oid, Der::decodeOid($content));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideObjectIdentifiersRoundTripCases(): iterable
    {
        yield ['2.16.840.1.101.3.4.2.1'];

        yield ['1.2.840.113549.1.9.16.1.4'];

        yield ['1.2.3.4.1'];

        yield ['2.999.3'];

        yield ['0.0'];
    }

    public function testChildrenAreReadInOrderWithTheirEncoding(): void
    {
        [, $content] = Der::readOne(Der::sequence(Der::integer("\5"), Der::null()));

        $this->assertSame([[Der::INTEGER, "\5", "\x02\x01\x05"], [Der::NULL, '', "\x05\x00"]], Der::children($content));
    }

    #[DataProvider('provideInvalidDataIsRefusedCases')]
    public function testInvalidDataIsRefused(string $data): void
    {
        $this->expectException(InvalidArgumentException::class);

        Der::readOne($data);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidDataIsRefusedCases(): iterable
    {
        yield 'empty' => [''];

        yield 'truncated content' => ["\x04\x05abc"];

        yield 'truncated length' => ["\x04\x82\x01"];

        yield 'indefinite length' => ["\x30\x80\x00\x00"];

        yield 'trailing bytes' => ["\x05\x00\x05"];

        yield 'multi-byte tag' => ["\x1F\x01\x00"];
    }

    public function testAnUnexpectedTagIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Der::readOne(Der::null(), Der::SEQUENCE);
    }

    public function testAnInvalidObjectIdentifierIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Der::oid('1.02');
    }

    public function testATruncatedObjectIdentifierContentIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Der::decodeOid("\x2A\x86");
    }
}
