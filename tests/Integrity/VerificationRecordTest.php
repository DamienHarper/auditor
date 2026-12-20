<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\ChainVerifier;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\IntegrityReport;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Integrity\Violation;
use DH\Auditor\Integrity\ViolationKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class VerificationRecordTest extends TestCase
{
    private const string HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testAReportGivesItsRecord(): void
    {
        $report = new IntegrityReport('post_audit', entries: 7, lastEntryId: 9, lastHash: self::HASH, firstEntryId: 3);
        $report->add(new Violation(ViolationKind::ModifiedEntry, 'm', 4));
        $report->add(new Violation(ViolationKind::ModifiedEntry, 'm', 5));
        $report->add(new Violation(ViolationKind::BrokenLink, 'b', 6));
        $report->add(new Violation(ViolationKind::EntriesBeforeActivation, 'n'));

        $record = VerificationRecord::fromReport($report, new \DateTimeImmutable('2026-12-20 10:00:00.75', new \DateTimeZone('Europe/Paris')), anchored: true);

        $this->assertSame('post_audit', $record->auditTable);
        $this->assertSame('2026-12-20 09:00:00.000000 UTC', $record->verifiedAt->format('Y-m-d H:i:s.u T'));
        $this->assertFalse($record->valid);
        $this->assertSame(3, $record->violationCount);
        $this->assertSame(7, $record->entries);
        $this->assertSame(9, $record->lastEntryId);
        $this->assertSame(self::HASH, $record->lastHash);
        $this->assertSame(['broken_link' => 1, 'modified_entry' => 2], $record->violations);
        $this->assertSame(['entries_before_activation' => 1], $record->notices);
        $this->assertFalse($record->fromLastSeal);
        $this->assertTrue($record->anchored);
        $this->assertSame(3, $record->firstEntryId);
        $this->assertNull($record->signature);
    }

    public function testAVerificationFromASealKeepsTheStartOfTheChainOfThePreviousRecord(): void
    {
        // started from a seal: the report does not know the start of the chain
        $report = new IntegrityReport('post_audit', entries: 2, lastEntryId: 9, lastHash: self::HASH, fromSeal: true);
        $previous = new VerificationRecord('post_audit', new \DateTimeImmutable(), true, 0, 9, 9, self::HASH, firstEntryId: 1);

        $record = VerificationRecord::fromReport($report, new \DateTimeImmutable(), previous: $previous);
        $this->assertTrue($record->fromLastSeal);
        $this->assertSame(1, $record->firstEntryId);
        $this->assertNull(VerificationRecord::fromReport($report, new \DateTimeImmutable())->firstEntryId, 'no previous record');
        $failed = new VerificationRecord('post_audit', new \DateTimeImmutable(), false, 1, 9, 9, self::HASH, firstEntryId: 1);
        $this->assertNull(VerificationRecord::fromReport($report, new \DateTimeImmutable(), previous: $failed)->firstEntryId, 'an entry before the seal may be the one changed');
        $other = new VerificationRecord('comment_audit', new \DateTimeImmutable(), true, 0, 9, 9, self::HASH, firstEntryId: 1);
        $this->assertNull(VerificationRecord::fromReport($report, new \DateTimeImmutable(), previous: $other)->firstEntryId, 'the record of another table');
        $upper = new VerificationRecord('POST_AUDIT', new \DateTimeImmutable(), true, 0, 9, 9, self::HASH, firstEntryId: 1);
        $this->assertSame(1, VerificationRecord::fromReport($report, new \DateTimeImmutable(), previous: $upper)->firstEntryId, 'names compared without case');

        // the whole chain was read (no seal to start from), or the table is empty, or an adoption is in progress
        $whole = new IntegrityReport('post_audit', entries: 9, lastEntryId: 9, lastHash: self::HASH, firstEntryId: 2);
        $record = VerificationRecord::fromReport($whole, new \DateTimeImmutable(), previous: $previous);
        $this->assertFalse($record->fromLastSeal);
        $this->assertSame(2, $record->firstEntryId);
        $this->assertNull(VerificationRecord::fromReport(new IntegrityReport('post_audit'), new \DateTimeImmutable(), previous: $previous)->firstEntryId);
    }

    public function testAVerificationFromASealThatPassedDoesNotClearAFailure(): void
    {
        $at = new \DateTimeImmutable('2026-12-20 04:00:00', new \DateTimeZone('UTC'));
        $partial = new VerificationRecord('post_audit', $at, true, 0, 3, 9, self::HASH, fromLastSeal: true, firstEntryId: 1);

        $this->assertFalse($partial->prevailsOver(new VerificationRecord('post_audit', $at, false, 1, 9, 9, self::HASH, ['modified_entry' => 1])), 'a failed verification of the whole table');
        $this->assertFalse($partial->prevailsOver(new VerificationRecord('POST_AUDIT', $at, false, 1, 3, 9, self::HASH, ['modified_entry' => 1], fromLastSeal: true)), 'a failed verification from a seal, names without case');
        $this->assertFalse($partial->prevailsOver(new VerificationRecord('post_audit', $at, false, 2, 9, 9, self::HASH, ['unverifiable' => 1, 'modified_entry' => 1])), 'found a violation too');
        $this->assertTrue($partial->prevailsOver(new VerificationRecord('post_audit', $at, true, 0, 9, 9, self::HASH, firstEntryId: 1)), 'a verification of the whole table that passed');
        $this->assertNull($partial->prevailsOver(new VerificationRecord('post_audit', $at, true, 0, 3, 9, self::HASH, fromLastSeal: true)), 'another one from a seal that passed');
        $this->assertNull($partial->prevailsOver(new VerificationRecord('post_audit', $at, false, 1, 0, null, self::HASH, ['unverifiable' => 1])), 'could not read the table');
        $this->assertNull($partial->prevailsOver(new VerificationRecord('comment_audit', $at, false, 1, 9, 9, self::HASH, ['modified_entry' => 1])), 'another table');
        $earlier = $at->modify('-1 hour');
        $this->assertNull($partial->prevailsOver(new VerificationRecord('post_audit', $earlier, true, 0, 3, 9, self::HASH, fromLastSeal: true)), 'one from a seal of an earlier hour');
        $this->assertFalse($partial->prevailsOver(new VerificationRecord('post_audit', $earlier, false, 1, 9, 9, self::HASH, ['modified_entry' => 1])), 'a failure of an earlier hour');

        $failed = new VerificationRecord('post_audit', $at, false, 1, 9, 9, self::HASH, ['modified_entry' => 1]);
        $this->assertTrue(new VerificationRecord('post_audit', $at->modify('+1 second'), true, 0, 9, 9, self::HASH)->prevailsOver($failed), 'a verification of the whole table that started after');
        $this->assertTrue(new VerificationRecord('post_audit', $at, false, 1, 3, 9, self::HASH, ['modified_entry' => 1], fromLastSeal: true)->prevailsOver($failed), 'a failure');
        $this->assertTrue(new VerificationRecord('post_audit', $at, false, 1, 3, 9, self::HASH, ['modified_entry' => 1])->prevailsOver($failed), 'a failure of the same second');
    }

    public function testOfTwoRunsStartedInTheSameSecondAFailureWins(): void
    {
        $at = new \DateTimeImmutable('2026-12-20 04:00:00.900000', new \DateTimeZone('UTC'));
        $whole = new VerificationRecord('post_audit', $at, true, 0, 9, 9, self::HASH, firstEntryId: 1);

        // the dates are cut to the second: the run recorded last may be the one that read the table before the change
        $this->assertFalse($whole->prevailsOver(new VerificationRecord('post_audit', new \DateTimeImmutable('2026-12-20 04:00:00', new \DateTimeZone('UTC')), false, 1, 3, 9, self::HASH, ['modified_entry' => 1], fromLastSeal: true)), 'a failure of the same second');
        $this->assertFalse($whole->prevailsOver(new VerificationRecord('post_audit', $at, false, 1, 9, 9, self::HASH, ['modified_entry' => 1])));
        $this->assertNull($whole->prevailsOver(new VerificationRecord('post_audit', $at, true, 0, 9, 9, self::HASH, firstEntryId: 1)), 'another one that passed: a failure may come before it');
        $this->assertNull($whole->prevailsOver(new VerificationRecord('post_audit', $at, true, 0, 3, 9, self::HASH, fromLastSeal: true)));
        $this->assertNull($whole->prevailsOver(new VerificationRecord('post_audit', $at, false, 1, 0, null, self::HASH, ['unverifiable' => 1])), 'could not read the table');
        $this->assertNull($whole->prevailsOver(new VerificationRecord('comment_audit', $at, false, 1, 9, 9, self::HASH, ['modified_entry' => 1])), 'another table');

        $before = new \DateTimeImmutable('2026-12-20 03:59:59.999999', new \DateTimeZone('UTC'));
        $this->assertTrue($whole->prevailsOver(new VerificationRecord('post_audit', $before, false, 1, 9, 9, self::HASH, ['modified_entry' => 1])), 'a failure of an earlier second');
        $this->assertTrue($whole->prevailsOver(new VerificationRecord('post_audit', $before, true, 0, 9, 9, self::HASH)));
    }

    public function testARecordIsDatedWhenItsVerificationStarted(): void
    {
        $report = new IntegrityReport('post_audit', startedAt: new \DateTimeImmutable('2026-12-20 10:00:00', new \DateTimeZone('Europe/Paris')));

        $this->assertSame('2026-12-20 09:00:00 UTC', $report->startedAt->format('Y-m-d H:i:s T'));
        $this->assertSame('2026-12-20 09:00:00', VerificationRecord::fromReport($report)->verifiedAt->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', new IntegrityReport('post_audit')->startedAt->getTimezone()->getName());
        $this->assertEqualsWithDelta(time(), new IntegrityReport('post_audit')->startedAt->getTimestamp(), 5);
    }

    public function testACountThatIsNotAnIntegerIsRefused(): void
    {
        /** @var array<string, int> $violations */
        $violations = json_decode('{"modified_entry": "2"}', true, flags: JSON_THROW_ON_ERROR);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The counts of a verification record must be integers of 0 or more.');

        new VerificationRecord('post_audit', new \DateTimeImmutable(), true, 0, 0, null, self::HASH, $violations);
    }

    public function testAValidChainGivesAValidRecord(): void
    {
        $record = VerificationRecord::fromReport(new ChainVerifier()->verify('post_audit', []), new \DateTimeImmutable());

        $this->assertTrue($record->valid);
        $this->assertSame(0, $record->violationCount);
        $this->assertSame([], $record->violations);
        $this->assertNull($record->lastEntryId);
        $this->assertSame(EntryHasher::GENESIS, $record->lastHash);
    }

    public function testThePayloadNamesTheRecordAndLeavesTheIdAndTheSignatureOut(): void
    {
        $record = self::record();

        $this->assertSame(
            '{"algorithm":null,"data":{"anchored":false,"entries":10,"first_entry_id":1,"from_last_seal":true,"notices":{"entries_before_activation":2},"violations":{"modified_entry":1}},"key_id":null,"last_entry_id":12,"last_hash":"'.self::HASH.'","record":"verification","table":"post_audit","v":1,"valid":false,"verified_at":"2026-12-20 09:00:00","violation_count":1}',
            $record->payload(),
        );
        $this->assertSame($record->payload(), $record->withId(4)->payload());
        $this->assertSame(str_replace('"key_id":null', '"key_id":"k"', str_replace('"algorithm":null', '"algorithm":"ed25519"', $record->payload())), $record->withSignature('k', 'signature')->payload());
    }

    public function testARowGivesTheRecordBack(): void
    {
        $record = self::record()->withSignature('k', 'c2lnbmF0dXJl');
        $row = ['id' => '5', ...$record->toRow()];

        $this->assertSame('2026-12-20 09:00:00', $row['verified_at']);
        $this->assertFalse($row['valid']);
        $this->assertTrue($row['from_last_seal']);

        $read = VerificationRecord::fromRow($row);

        $this->assertSame(5, $read->id);
        $this->assertSame($record->payload(), $read->payload());
        $this->assertSame('c2lnbmF0dXJl', $read->signature);
        $this->assertSame(['modified_entry' => 1], $read->violations);
        $this->assertSame(10, $read->entries);
        $this->assertTrue($read->fromLastSeal);
    }

    /**
     * @param array<string, mixed> $columns
     */
    #[DataProvider('provideARowIsReadAsTheDatabasesGiveItCases')]
    public function testARowIsReadAsTheDatabasesGiveIt(array $columns): void
    {
        $read = VerificationRecord::fromRow([...self::record()->toRow(), ...$columns]);

        $this->assertSame(self::record()->payload(), $read->payload());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideARowIsReadAsTheDatabasesGiveItCases(): iterable
    {
        yield 'integer boolean' => [['valid' => 0, 'violation_count' => '1', 'last_entry_id' => '12']];

        yield 'string boolean' => [['valid' => '0']];

        // the data, which the signature covers, tells it
        yield 'from the last seal by the column only' => [['from_last_seal' => false]];

        yield 'microseconds and padded hash' => [['verified_at' => '2026-12-20 09:00:00.000000', 'last_hash' => self::HASH.'  ']];

        yield 'decoded JSON, keys reordered' => [['data' => ['violations' => ['modified_entry' => 1], 'notices' => ['entries_before_activation' => 2], 'from_last_seal' => true, 'first_entry_id' => 1, 'entries' => 10, 'anchored' => false]]];
    }

    public function testCountsThatAreNotCountsAreLeftOut(): void
    {
        $row = [...self::record()->toRow(), 'data' => '{"entries":"x","violations":{"modified_entry":"1","broken_link":-1,"0":2},"notices":[3]}'];

        $read = VerificationRecord::fromRow($row);

        $this->assertSame(0, $read->entries);
        $this->assertSame([], $read->violations);
        $this->assertSame([], $read->notices);
        $this->assertFalse($read->fromLastSeal);
        $this->assertNull($read->firstEntryId);
        $this->assertNotSame(self::record()->payload(), $read->payload());
    }

    /**
     * @param array<string, mixed> $columns
     */
    #[DataProvider('provideAnUnreadableRowIsRefusedCases')]
    public function testAnUnreadableRowIsRefused(array $columns): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unreadable verification record.');

        VerificationRecord::fromRow([...self::record()->toRow(), ...$columns]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideAnUnreadableRowIsRefusedCases(): iterable
    {
        yield 'date' => [['verified_at' => 'yesterday']];

        yield 'no date' => [['verified_at' => null]];

        yield 'data' => [['data' => '{']];

        yield 'table' => [['audit_table' => null]];

        yield 'hash' => [['last_hash' => null]];

        yield 'valid' => [['valid' => 'yes']];

        yield 'no valid' => [['valid' => null]];

        yield 'violation count' => [['violation_count' => null]];
    }

    /**
     * @param array<string, int> $violations
     * @param array<string, int> $notices
     */
    #[DataProvider('provideAnInvalidRecordIsRefusedCases')]
    public function testAnInvalidRecordIsRefused(string $hash, int $violationCount, int $entries, array $violations, array $notices = []): void
    {
        $this->expectException(InvalidArgumentException::class);

        new VerificationRecord('post_audit', new \DateTimeImmutable(), true, $violationCount, $entries, null, $hash, $violations, $notices);
    }

    /**
     * @return iterable<string, array{0: string, 1: int, 2: int, 3: array<string, int>, 4?: array<string, int>}>
     */
    public static function provideAnInvalidRecordIsRefusedCases(): iterable
    {
        yield 'hash' => ['nope', 0, 0, []];

        yield 'violation count' => [self::HASH, -1, 0, []];

        yield 'entries' => [self::HASH, 0, -1, []];

        yield 'kind count' => [self::HASH, 0, 0, ['modified_entry' => -1]];

        yield 'notice count' => [self::HASH, 0, 0, [], ['late_timestamps' => -1]];

        yield 'kind count hidden by a notice of the same kind' => [self::HASH, 0, 0, ['modified_entry' => -1], ['modified_entry' => 2]];
    }

    private static function record(): VerificationRecord
    {
        return new VerificationRecord('post_audit', new \DateTimeImmutable('2026-12-20 09:00:00', new \DateTimeZone('UTC')), false, 1, 10, 12, self::HASH, ['modified_entry' => 1], ['entries_before_activation' => 2], true, false, 1);
    }
}
