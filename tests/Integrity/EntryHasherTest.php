<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\EntryHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class EntryHasherTest extends TestCase
{
    /**
     * Reference vector: changing the canonical form changes this hash, and every chain already written.
     */
    private const string REFERENCE_HASH = '5c1e7edb46f1f9050a478855d629564397ff41fa411a15ddadd8711ebc003dc6';

    public static function row(): array
    {
        return [
            'id' => 12,
            'schema_version' => 2,
            'type' => 'update',
            'object_id' => '42',
            'discriminator' => null,
            'transaction_id' => '01JFQ3Z4N5V6W7X8Y9Z0A1B2C3',
            'diffs' => '{"source":{"id":42,"class":"App\\\Entity\\\Post","label":"Café","table":"post"},"changes":{"title":{"old":"Before","new":"After"},"price":{"old":1.0,"new":1.5}}}',
            'extra_data' => null,
            'blame_id' => '7',
            'blame' => '{"username":"jane@example.com","user_fqdn":"App\\\Entity\\\User","user_firewall":"main","ip":"10.0.0.1"}',
            'created_at' => '2026-12-17 21:00:00.000000',
        ];
    }

    public function testCanonicalFormIsDocumented(): void
    {
        $this->assertSame(
            '{"blame":{"ip":"10.0.0.1","user_firewall":"main","user_fqdn":"App\\\Entity\\\User","username":"jane@example.com"},"blame_id":"7","created_at":"2026-12-17 21:00:00.000000","diffs":{"changes":{"price":{"new":1.5,"old":1.0},"title":{"new":"After","old":"Before"}},"source":{"class":"App\\\Entity\\\Post","id":42,"label":"Café","table":"post"}},"discriminator":null,"extra_data":null,"object_id":"42","schema_version":2,"transaction_id":"01JFQ3Z4N5V6W7X8Y9Z0A1B2C3","type":"update","v":1}',
            EntryHasher::canonicalize(self::row()),
        );
    }

    public function testHashIsTheSha256OfThePreviousHashAndTheCanonicalForm(): void
    {
        $this->assertSame(hash('sha256', EntryHasher::GENESIS."\n".EntryHasher::canonicalize(self::row())), EntryHasher::hash(self::row(), EntryHasher::GENESIS));
        $this->assertSame(self::REFERENCE_HASH, EntryHasher::hash(self::row(), EntryHasher::GENESIS));
    }

    #[DataProvider('provideHashSurvivesWhatTheDatabasesReturnCases')]
    public function testHashSurvivesWhatTheDatabasesReturn(string $column, mixed $value): void
    {
        $row = self::row();
        if ('diffs' === $column && \is_string($value) && str_contains($value, 'App\/Entity')) {
            // the class name written with escaped slashes is the same string
            $value = str_replace('App\/Entity\/Post', 'App\\\Entity\\\Post', $value);
        }

        $row[$column] = $value;

        $this->assertSame(EntryHasher::hash(self::row(), EntryHasher::GENESIS), EntryHasher::hash($row, EntryHasher::GENESIS));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function provideHashSurvivesWhatTheDatabasesReturnCases(): iterable
    {
        yield 'MySQL reorders the keys of a JSON column' => ['diffs', '{"changes": {"price": {"new": 1.5, "old": 1.0}, "title": {"new": "After", "old": "Before"}}, "source": {"id": 42, "class": "App\\\Entity\\\Post", "label": "Café", "table": "post"}}'];

        yield 'SQLite and MariaDB keep the escapes of json_encode()' => ['diffs', '{"source":{"id":42,"class":"App\/Entity\/Post","label":"Caf\u00e9","table":"post"},"changes":{"title":{"old":"Before","new":"After"},"price":{"old":1.0,"new":1.5}}}'];

        yield 'PostgreSQL drops the trailing zeros of the microseconds' => ['created_at', '2026-12-17 21:00:00'];

        yield 'a DATETIME column without fraction' => ['created_at', '2026-12-17 21:00:00.0'];

        yield 'an integer read as a string' => ['schema_version', '2'];

        yield 'an integer key read as an integer' => ['blame_id', 7];

        yield 'a date object' => ['created_at', new \DateTimeImmutable('2026-12-17 21:00:00')];
    }

    public function testEscapedSlashesAndUnicodeAreTheSameStrings(): void
    {
        $row = self::row();
        $row['blame'] = '{"username":"jane@example.com","user_fqdn":"App\\\Entity\\\User","user_firewall":"main","ip":"10.0.0.1","via":{"label":"caf\u00e9 \/ bar"}}';
        $other = self::row();
        $other['blame'] = '{"via": {"label": "café / bar"}, "ip": "10.0.0.1", "username": "jane@example.com", "user_fqdn": "App\\\Entity\\\User", "user_firewall": "main"}';

        $this->assertSame(EntryHasher::hash($row, EntryHasher::GENESIS), EntryHasher::hash($other, EntryHasher::GENESIS));
    }

    #[DataProvider('provideAnyChangeChangesTheHashCases')]
    public function testAnyChangeChangesTheHash(string $column, mixed $value): void
    {
        $base = self::row();
        $base['extra_data'] = '[1,2]';
        $row = $base;
        $row[$column] = $value;

        $this->assertNotSame(EntryHasher::hash($base, EntryHasher::GENESIS), EntryHasher::hash($row, EntryHasher::GENESIS));
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function provideAnyChangeChangesTheHashCases(): iterable
    {
        yield 'a value of the diff' => ['diffs', str_replace('After', 'Forged', self::row()['diffs'])];

        yield 'the order of a list' => ['extra_data', '[2,1]'];

        yield 'the author' => ['blame_id', '8'];

        yield 'the date' => ['created_at', '2026-12-17 21:00:01'];

        yield 'a microsecond' => ['created_at', '2026-12-17 21:00:00.000001'];

        yield 'the type' => ['type', 'remove'];

        yield 'the object' => ['object_id', '43'];

        yield 'the transaction' => ['transaction_id', '01JFQ3Z4N5V6W7X8Y9Z0A1B2C4'];

        yield 'the discriminator' => ['discriminator', 'App\Entity\Post'];

        yield 'the schema version' => ['schema_version', 1];

        yield 'a float written as an integer' => ['diffs', str_replace('"old":1.0', '"old":1', self::row()['diffs'])];
    }

    public function testThePreviousHashIsPartOfTheHash(): void
    {
        $this->assertNotSame(EntryHasher::hash(self::row(), EntryHasher::GENESIS), EntryHasher::hash(self::row(), str_repeat('a', 64)));
    }

    public function testColumnsThatAreNotCoveredDoNotChangeTheHash(): void
    {
        $row = self::row();
        $row['id'] = 99;
        $row['hash'] = str_repeat('b', 64);
        $row['entity'] = 'App\Entity\Post';

        $this->assertSame(EntryHasher::hash(self::row(), EntryHasher::GENESIS), EntryHasher::hash($row, EntryHasher::GENESIS));
    }

    public function testAMissingColumnIsNull(): void
    {
        $row = self::row();
        unset($row['discriminator'], $row['extra_data']);

        $this->assertSame(EntryHasher::hash(self::row(), EntryHasher::GENESIS), EntryHasher::hash($row, EntryHasher::GENESIS));
    }

    public function testAStreamIsRead(): void
    {
        $stream = fopen('php://memory', 'r+');
        \assert(\is_resource($stream));
        fwrite($stream, self::row()['diffs']);
        rewind($stream);
        $row = self::row();
        $row['diffs'] = $stream;

        $this->assertSame(EntryHasher::hash(self::row(), EntryHasher::GENESIS), EntryHasher::hash($row, EntryHasher::GENESIS));
    }

    #[DataProvider('provideUnreadableValuesAreRefusedCases')]
    public function testUnreadableValuesAreRefused(string $column, mixed $value, string $message): void
    {
        $row = self::row();
        $row[$column] = $value;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        EntryHasher::canonicalize($row);
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function provideUnreadableValuesAreRefusedCases(): iterable
    {
        yield 'invalid JSON' => ['diffs', '{"source":', 'not valid JSON'];

        yield 'JSON that is not a string' => ['blame', ['username' => 'jane'], 'must be a JSON string'];

        yield 'an invalid date' => ['created_at', 'yesterday', 'must be a date'];

        yield 'a date of another type' => ['created_at', 1_734_469_200, 'must be a date'];

        yield 'a schema version that is not an integer' => ['schema_version', '2a', 'must be an integer'];

        yield 'a schema version of another type' => ['schema_version', 2.0, 'must be an integer'];

        yield 'an object id that is not a string' => ['object_id', 4.2, 'must be a string'];
    }

    public function testAStringableIsAString(): void
    {
        $row = self::row();
        $row['object_id'] = new class implements \Stringable {
            public function __toString(): string
            {
                return '42';
            }
        };

        $this->assertSame(EntryHasher::hash(self::row(), EntryHasher::GENESIS), EntryHasher::hash($row, EntryHasher::GENESIS));
    }

    public function testThePreviousHashMustBeAHash(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('64 hexadecimal characters');

        EntryHasher::hash(self::row(), 'ABC');
    }

    public function testIsHash(): void
    {
        $this->assertTrue(EntryHasher::isHash(EntryHasher::GENESIS));
        $this->assertTrue(EntryHasher::isHash(hash('sha256', 'x')));
        $this->assertFalse(EntryHasher::isHash(mb_strtoupper(hash('sha256', 'x'))));
        $this->assertFalse(EntryHasher::isHash(hash('sha256', 'x')."\n"));
        $this->assertFalse(EntryHasher::isHash(mb_substr(hash('sha256', 'x'), 1)));
        $this->assertFalse(EntryHasher::isHash(null));
    }

    public function testSortKeysKeepsListsInOrder(): void
    {
        $this->assertSame(['a' => [3, 1, 2], 'b' => ['x' => 1, 'y' => 2]], EntryHasher::sortKeys(['b' => ['y' => 2, 'x' => 1], 'a' => [3, 1, 2]]));
        $this->assertSame('{"a":1,"b":[2,1]}', EntryHasher::encode(['b' => [2, 1], 'a' => 1]));
    }
}
