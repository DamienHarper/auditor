<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\Timestamp\DerTest;

/**
 * The few DER (ASN.1) encodings an RFC 3161 request and token need: no dependency, nothing more.
 *
 * @internal
 *
 * @see DerTest
 */
final class Der
{
    public const int BOOLEAN = 0x01;

    public const int INTEGER = 0x02;

    public const int OCTET_STRING = 0x04;

    public const int NULL = 0x05;

    public const int OID = 0x06;

    public const int SEQUENCE = 0x30;

    public const int SET = 0x31;

    public const int GENERALIZED_TIME = 0x18;

    /**
     * Tag of the context-specific, constructed element [$number].
     */
    public static function context(int $number): int
    {
        return 0xA0 | $number;
    }

    public static function sequence(string ...$elements): string
    {
        return self::element(self::SEQUENCE, implode('', $elements));
    }

    /**
     * A non-negative INTEGER from its big-endian bytes.
     */
    public static function integer(string $bytes): string
    {
        $bytes = mb_ltrim($bytes, "\0", '8bit');
        if ('' === $bytes || \ord($bytes[0]) >= 0x80) {
            $bytes = "\0".$bytes;
        }

        return self::element(self::INTEGER, $bytes);
    }

    public static function octetString(string $bytes): string
    {
        return self::element(self::OCTET_STRING, $bytes);
    }

    public static function null(): string
    {
        return self::element(self::NULL, '');
    }

    public static function boolean(bool $value): string
    {
        return self::element(self::BOOLEAN, $value ? "\xFF" : "\0");
    }

    /**
     * An OBJECT IDENTIFIER from its dotted form.
     *
     * @throws InvalidArgumentException when $oid is not a dotted object identifier
     */
    public static function oid(string $oid): string
    {
        if (1 !== preg_match('/^[0-2]\.(0|[1-9]\d*)(\.(0|[1-9]\d*))*$/D', $oid)) {
            throw new InvalidArgumentException(\sprintf('"%s" is not an object identifier.', $oid));
        }

        $arcs = \array_map(\intval(...), explode('.', $oid));
        $bytes = self::base128($arcs[0] * 40 + $arcs[1]);
        foreach (\array_slice($arcs, 2) as $arc) {
            $bytes .= self::base128($arc);
        }

        return self::element(self::OID, $bytes);
    }

    /**
     * Reads the element at $offset.
     *
     * @return array{int, string, int} the tag, the content and the offset of the next element
     *
     * @throws InvalidArgumentException when the data is not DER
     */
    public static function read(string $data, int $offset = 0): array
    {
        $size = mb_strlen($data, '8bit');
        if ($offset + 2 > $size) {
            throw new InvalidArgumentException('Truncated DER data.');
        }

        $tag = \ord($data[$offset]);
        if (0x1F === ($tag & 0x1F)) {
            throw new InvalidArgumentException('DER tags of more than one byte are not supported.');
        }

        $length = \ord($data[$offset + 1]);
        $offset += 2;
        if ($length > 0x80) {
            $count = $length & 0x7F;
            if ($count > 4 || $offset + $count > $size) {
                throw new InvalidArgumentException('Invalid DER length.');
            }

            $length = 0;
            for ($i = 0; $i < $count; ++$i) {
                $length = ($length << 8) | \ord($data[$offset + $i]);
            }

            $offset += $count;
        } elseif (0x80 === $length) {
            throw new InvalidArgumentException('Indefinite DER lengths are not allowed.');
        }

        if ($offset + $length > $size) {
            throw new InvalidArgumentException('Truncated DER data.');
        }

        return [$tag, mb_substr($data, $offset, $length, '8bit'), $offset + $length];
    }

    /**
     * Reads a single element that spans the whole of $data.
     *
     * @return array{int, string} the tag and the content
     *
     * @throws InvalidArgumentException when the data is not one DER element, or not of tag $expected
     */
    public static function readOne(string $data, ?int $expected = null): array
    {
        [$tag, $content, $next] = self::read($data);
        if ($next !== mb_strlen($data, '8bit')) {
            throw new InvalidArgumentException('Trailing bytes after a DER element.');
        }

        self::expect($tag, $expected);

        return [$tag, $content];
    }

    /**
     * The elements a constructed content holds, in order, each with its encoding.
     *
     * @return list<array{int, string, string}> tag, content and encoding of each element
     *
     * @throws InvalidArgumentException when the content is not DER
     */
    public static function children(string $content): array
    {
        $children = [];
        $offset = 0;
        while ($offset < mb_strlen($content, '8bit')) {
            [$tag, $value, $next] = self::read($content, $offset);
            $children[] = [$tag, $value, mb_substr($content, $offset, $next - $offset, '8bit')];
            $offset = $next;
        }

        return $children;
    }

    /**
     * The dotted form of an OBJECT IDENTIFIER content.
     *
     * @throws InvalidArgumentException when the content is not an object identifier
     */
    public static function decodeOid(string $content): string
    {
        $arcs = [];
        $value = 0;
        $length = mb_strlen($content, '8bit');
        for ($i = 0; $i < $length; ++$i) {
            $byte = \ord($content[$i]);
            if ($value > (PHP_INT_MAX >> 7)) {
                throw new InvalidArgumentException('Object identifier arc too large.');
            }

            $value = ($value << 7) | ($byte & 0x7F);
            if (0 === ($byte & 0x80)) {
                $arcs[] = $value;
                $value = 0;
            }
        }

        if ([] === $arcs || 0 !== (\ord($content[$length - 1]) & 0x80)) {
            throw new InvalidArgumentException('Invalid object identifier.');
        }

        $first = min(2, intdiv($arcs[0], 40));

        return implode('.', [$first, $arcs[0] - $first * 40, ...\array_slice($arcs, 1)]);
    }

    /**
     * @throws InvalidArgumentException when $tag is not $expected
     */
    public static function expect(int $tag, ?int $expected): void
    {
        if (null !== $expected && $tag !== $expected) {
            throw new InvalidArgumentException(\sprintf('Unexpected DER element: tag 0x%02X instead of 0x%02X.', $tag, $expected));
        }
    }

    public static function element(int $tag, string $content): string
    {
        $length = mb_strlen($content, '8bit');
        if ($length < 0x80) {
            return \chr($tag & 0xFF).\chr($length).$content;
        }

        $bytes = mb_ltrim(pack('N', $length), "\0", '8bit');

        return \chr($tag & 0xFF).\chr(0x80 | (mb_strlen($bytes, '8bit') & 0x7F)).$bytes.$content;
    }

    private static function base128(int $value): string
    {
        $bytes = \chr($value & 0x7F);
        $value >>= 7;
        while ($value > 0) {
            $bytes = \chr(0x80 | ($value & 0x7F)).$bytes;
            $value >>= 7;
        }

        return $bytes;
    }
}
