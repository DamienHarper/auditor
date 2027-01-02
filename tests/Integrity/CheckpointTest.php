<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class CheckpointTest extends TestCase
{
    public function testPayloadIsTheCanonicalJsonOfTheCheckpoint(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Prune, 10, str_repeat('a', 64), str_repeat('b', 64), new \DateTimeImmutable('2026-12-17 21:00:00.654321'), ['deleted' => 9], 'abcdef0123456789', 'c2lnbmF0dXJl', 3, 'ed25519');

        $this->assertSame(
            '{"algorithm":"ed25519","created_at":"2026-12-17 21:00:00","data":{"deleted":9},"entry_hash":"'.str_repeat('a', 64).'","entry_id":10,"key_id":"abcdef0123456789","kind":"prune","previous_hash":"'.str_repeat('b', 64).'","table":"post_audit","v":1}',
            $checkpoint->payload(),
        );
        $this->assertSame(hash('sha256', $checkpoint->payload()), $checkpoint->hash());
    }

    public function testTheDateIsKeptToTheSecond(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-17 21:00:00.654321'));

        $this->assertSame('2026-12-17 21:00:00.000000', $checkpoint->createdAt->format('Y-m-d H:i:s.u'));
    }

    public function testTheDateIsKeptInUtc(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-18 06:00:00', new \DateTimeZone('Asia/Tokyo')));

        $this->assertSame('UTC', $checkpoint->createdAt->getTimezone()->getName());
        $this->assertSame('2026-12-17 21:00:00', $checkpoint->toRow()['created_at']);
        $this->assertStringContainsString('"created_at":"2026-12-17 21:00:00"', $checkpoint->payload());
    }

    public function testARowIsReadInUtcWhateverTheDefaultTimeZone(): void
    {
        $default = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');

        try {
            $read = Checkpoint::fromRow(new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-17 21:00:00', new \DateTimeZone('UTC')))->toRow());
        } finally {
            date_default_timezone_set($default);
        }

        $this->assertSame(new \DateTimeImmutable('2026-12-17 21:00:00', new \DateTimeZone('UTC'))->getTimestamp(), $read->createdAt->getTimestamp());
    }

    public function testTheSignatureAndTheIdAreNotPartOfThePayload(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-17 21:00:00'), keyId: 'abcdef0123456789', algorithm: 'ed25519');

        $this->assertSame($checkpoint->payload(), $checkpoint->withSignature('abcdef0123456789', 'c2lnbmF0dXJl')->withId(4)->payload());
        $this->assertNotSame($checkpoint->payload(), $checkpoint->withSignature('0123456789abcdef', 'c2lnbmF0dXJl')->payload());
    }

    public function testARowGivesTheCheckpointBack(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Redaction, 5, str_repeat('a', 64), str_repeat('b', 64), new \DateTimeImmutable('2026-12-17 21:00:00'), ['redacted_hash' => str_repeat('c', 64)], 'abcdef0123456789', 'c2lnbmF0dXJl', algorithm: 'ed25519');

        $row = $checkpoint->toRow();
        $this->assertSame('{"redacted_hash":"'.str_repeat('c', 64).'"}', $row['data']);
        $this->assertSame('2026-12-17 21:00:00', $row['created_at']);

        // as a database returns it: strings, a padded CHAR column, microseconds
        $read = Checkpoint::fromRow(['id' => '7', 'entry_id' => '5', 'created_at' => '2026-12-17 21:00:00.000000', 'key_id' => 'abcdef0123456789  '] + \array_map(static fn (mixed $value): mixed => \is_int($value) ? (string) $value : $value, $row));

        $this->assertSame(7, $read->id);
        $this->assertSame('ed25519', $read->algorithm);
        $this->assertSame($checkpoint->toRow(), $read->toRow());
        $this->assertSame($checkpoint->payload(), $read->payload());
    }

    public function testTimestampsAreStoredBesideThePayload(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 5, str_repeat('a', 64), null, new \DateTimeImmutable('2026-12-17 21:00:00'), keyId: 'abcdef0123456789', signature: 'c2lnbmF0dXJl', algorithm: 'ed25519');
        $timestamped = $checkpoint->withTimestamp(new Timestamp(Timestamp::RFC3161, 'https://tsa.example', 'dG9rZW4='))->withId(7)->withSignature('abcdef0123456789', 'c2lnbmF0dXJl');

        $this->assertNull($checkpoint->toRow()['timestamps']);
        $this->assertFalse($checkpoint->isTimestampedBy('https://tsa.example'));
        $this->assertTrue($timestamped->isTimestampedBy('https://tsa.example'));
        $this->assertSame($checkpoint->payload(), $timestamped->payload(), 'timestamps are not part of the payload');
        $this->assertSame('[{"authority":"https://tsa.example","token":"dG9rZW4=","type":"rfc3161"}]', $timestamped->toRow()['timestamps']);

        $read = Checkpoint::fromRow($timestamped->toRow());
        $this->assertSame($timestamped->timestampsColumn(), $read->timestampsColumn());

        // a decoded JSON column (a cast)
        $this->assertSame($timestamped->timestampsColumn(), Checkpoint::fromRow(['timestamps' => [['type' => 'rfc3161', 'authority' => 'https://tsa.example', 'token' => 'dG9rZW4=']]] + $timestamped->toRow())->timestampsColumn());
    }

    /**
     * @param list<string> $tokens
     */
    #[DataProvider('provideUnreadableTimestampsAreKeptAsReadCases')]
    public function testUnreadableTimestampsAreKeptAsRead(mixed $column, array $tokens): void
    {
        $row = new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable())->toRow();

        $timestamps = Checkpoint::fromRow(['timestamps' => $column] + $row)->timestamps;

        $this->assertSame(\array_map(static fn (string $token): array => ['type' => Timestamp::UNREADABLE, 'authority' => '', 'token' => $token], $tokens), array_values(array_filter(\array_map(static fn (Timestamp $timestamp): array => $timestamp->toArray(), $timestamps), static fn (array $timestamp): bool => Timestamp::UNREADABLE === $timestamp['type'])));
    }

    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function provideUnreadableTimestampsAreKeptAsReadCases(): iterable
    {
        yield 'no type' => ['[{"authority":"https://tsa.example","token":"dG9rZW4="}]', ['{"authority":"https://tsa.example","token":"dG9rZW4="}']];

        yield 'no authority' => ['[{"type":"rfc3161","token":"dG9rZW4="}]', ['{"type":"rfc3161","token":"dG9rZW4="}']];

        yield 'no token, after one that is read (kept too)' => ['[{"type":"rfc3161","authority":"a","token":"dG9rZW4="},{"type":"rfc3161","authority":"https://tsa.example"}]', ['{"type":"rfc3161","authority":"https://tsa.example"}']];

        yield 'not an object' => ['["rfc3161"]', ['"rfc3161"']];

        yield 'not a list' => ['{"tsa":{"type":"rfc3161"}}', ['{"tsa":{"type":"rfc3161"}}']];

        yield 'not an array' => ['"rfc3161"', ['"rfc3161"']];

        yield 'not JSON' => ['[{', ['[{']];

        yield 'decoded, not an array' => [42, ['42']];
    }

    public function testANullEntryAndAFirstCheckpointAreRead(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Prune, null, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-17 21:00:00'));

        $read = Checkpoint::fromRow($checkpoint->toRow());

        $this->assertNull($read->entryId);
        $this->assertNull($read->previousHash);
        $this->assertSame($checkpoint->payload(), $read->payload());
    }

    public function testAnUnreadableRowIsRefused(): void
    {
        $row = new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable())->toRow();
        $row['kind'] = 'unknown';

        $this->expectException(InvalidArgumentException::class);

        Checkpoint::fromRow($row);
    }

    public function testDecodedDataIsRead(): void
    {
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Redaction, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-17 21:00:00'), ['redacted_hash' => EntryHasher::GENESIS]);
        $row = $checkpoint->toRow();
        $row['data'] = ['redacted_hash' => EntryHasher::GENESIS];

        $this->assertSame($checkpoint->payload(), Checkpoint::fromRow($row)->payload());

        $row['data'] = null;
        $this->assertSame([], Checkpoint::fromRow($row)->data);

        $row['data'] = 42;
        $this->expectException(InvalidArgumentException::class);
        Checkpoint::fromRow($row);
    }

    public function testHashesMustBeHashes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, 'not a hash', new \DateTimeImmutable());
    }
}
