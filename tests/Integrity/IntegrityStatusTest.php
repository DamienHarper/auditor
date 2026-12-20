<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\IntegrityState;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\VerificationRecord;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class IntegrityStatusTest extends TestCase
{
    public function testWithoutRecordTheTableIsNotVerified(): void
    {
        $status = new IntegrityStatus('App\Post', 'post_audit');

        $this->assertSame(IntegrityState::NotVerified, $status->state());
        $this->assertFalse($status->isSealed(1));
    }

    #[TestWith([true, SignatureStatus::Valid, IntegrityState::Verified])]
    #[TestWith([true, SignatureStatus::Unsigned, IntegrityState::Verified])]
    #[TestWith([false, SignatureStatus::Valid, IntegrityState::Failed])]
    #[TestWith([false, SignatureStatus::Unsigned, IntegrityState::Failed])]
    #[TestWith([true, SignatureStatus::Invalid, IntegrityState::Untrusted])]
    #[TestWith([true, SignatureStatus::UnknownKey, IntegrityState::Untrusted])]
    #[TestWith([true, SignatureStatus::UnsupportedAlgorithm, IntegrityState::Untrusted])]
    #[TestWith([false, SignatureStatus::Invalid, IntegrityState::Untrusted])]
    #[TestWith([true, null, IntegrityState::Verified])]
    #[TestWith([false, null, IntegrityState::Failed])]
    public function testTheStateIsTheOneOfTheLastRecordWhenItsSignatureCanBeTrusted(bool $valid, ?SignatureStatus $signature, IntegrityState $expected): void
    {
        $status = new IntegrityStatus('App\Post', 'post_audit', self::record($valid), $signature);

        $this->assertSame($expected, $status->state());
    }

    public function testTheEntriesOfTheChainUpToTheLastSealAreSealed(): void
    {
        $status = new IntegrityStatus('App\Post', 'post_audit', self::record(firstEntryId: 3), SignatureStatus::Valid, self::seal(8));

        $this->assertFalse($status->isSealed(2), 'written before the chain started');
        $this->assertTrue($status->isSealed(3));
        $this->assertTrue($status->isSealed(8));
        $this->assertFalse($status->isSealed(9), 'written after the seal');
    }

    public function testNothingIsSealedWithoutTheStartOfTheChain(): void
    {
        $this->assertFalse(new IntegrityStatus('App\Post', 'post_audit', self::record(firstEntryId: null), SignatureStatus::Valid, self::seal(8))->isSealed(5));
        $this->assertFalse(new IntegrityStatus('App\Post', 'post_audit', null, SignatureStatus::Unsigned, self::seal(8))->isSealed(5));
    }

    public function testNothingIsSealedWithAnUntrustedOrFailedRecordOrDuringAnAdoption(): void
    {
        $this->assertFalse(new IntegrityStatus('App\Post', 'post_audit', self::record(), SignatureStatus::Invalid, self::seal(8))->isSealed(5));
        $this->assertFalse(new IntegrityStatus('App\Post', 'post_audit', self::record(), SignatureStatus::Valid, self::seal(8), adoptionInProgress: true)->isSealed(5));
        $this->assertFalse(new IntegrityStatus('App\Post', 'post_audit', self::record(false), SignatureStatus::Unsigned, self::seal(8))->isSealed(5), 'the entry may be the one changed');
    }

    public function testTheSignatureOfAnUnsignedRecordIsUnsignedByDefault(): void
    {
        $this->assertSame(SignatureStatus::Unsigned, new IntegrityStatus('App\Post', 'post_audit', self::record())->verificationSignature);
        $this->assertNull(new IntegrityStatus('App\Post', 'post_audit')->verificationSignature, 'no record');
        $this->assertSame(SignatureStatus::Unsigned, new IntegrityStatus('App\Post', 'post_audit', self::record()->withSignature('k', ''))->verificationSignature, 'an empty signature');
        $keyless = self::record();
        $this->assertSame(SignatureStatus::Unsigned, new IntegrityStatus('App\Post', 'post_audit', new VerificationRecord($keyless->auditTable, $keyless->verifiedAt, true, 0, 10, 10, EntryHasher::GENESIS, signature: 'c2lnbmF0dXJl'))->verificationSignature, 'a signature without key, as CheckpointSigner::verify() tells it');
        $signed = self::record()->withSignature('k', 'c2lnbmF0dXJl');
        $this->assertNull(new IntegrityStatus('App\Post', 'post_audit', $signed)->verificationSignature, 'not checked');
        $this->assertSame(SignatureStatus::Valid, new IntegrityStatus('App\Post', 'post_audit', $signed, SignatureStatus::Valid)->verificationSignature);
    }

    public function testNothingIsSealedWithoutSealOrWithASealOfNoEntry(): void
    {
        $this->assertFalse(new IntegrityStatus('App\Post', 'post_audit', self::record(), SignatureStatus::Valid)->isSealed(1));
        $this->assertFalse(new IntegrityStatus('App\Post', 'post_audit', self::record(), SignatureStatus::Valid, self::seal(null))->isSealed(1));
    }

    public function testTheArrayHoldsNoHashKeyNorSignature(): void
    {
        $record = new VerificationRecord('post_audit', new \DateTimeImmutable('2026-12-20 09:00:00', new \DateTimeZone('UTC')), false, 2, 10, 12, EntryHasher::GENESIS, ['modified_entry' => 2], ['entries_before_activation' => 1], true, true, 1, 'key', 'signature', 'ed25519');
        $seal = self::seal(8)->withTimestamp(new Timestamp('rfc3161', 'https://tsa.example', 'token'));

        $this->assertSame([
            'entity' => 'App\Post',
            'table' => 'post_audit',
            'state' => 'failed',
            'last_verification' => [
                'verified_at' => '2026-12-20T09:00:00+00:00',
                'valid' => false,
                'violation_count' => 2,
                'violations' => ['modified_entry' => 2],
                'notices' => ['entries_before_activation' => 1],
                'entries' => 10,
                'from_last_seal' => true,
                'anchored' => true,
                'signature' => 'valid',
            ],
            'last_seal' => ['sealed_at' => '2026-12-19T23:00:00+00:00', 'entry_id' => 8, 'timestamped' => true],
            'unsealed_entries' => 4,
            'more_unsealed_entries' => false,
            'adoption_in_progress' => false,
            'last_run_at' => '2026-12-20T09:00:00+00:00',
        ], new IntegrityStatus('App\Post', 'post_audit', $record, SignatureStatus::Valid, $seal, 4)->toArray());
        $this->assertNull(new IntegrityStatus('App\Post', 'post_audit', $record, null)->toArray()['last_verification']['signature'] ?? null);
    }

    public function testTheArrayOfATableNeverVerifiedNorSealed(): void
    {
        $array = new IntegrityStatus('App\Post', 'post_audit', unsealedEntries: 3, adoptionInProgress: true)->toArray();

        $this->assertSame('not_verified', $array['state']);
        $this->assertNull($array['last_verification']);
        $this->assertNull($array['last_seal']);
        $this->assertSame(3, $array['unsealed_entries']);
        $this->assertTrue($array['adoption_in_progress']);
        $this->assertNull($array['last_run_at']);
        $this->assertSame(['sealed_at' => '2026-12-19T23:00:00+00:00', 'entry_id' => 1, 'timestamped' => false], new IntegrityStatus('App\Post', 'post_audit', lastSeal: self::seal(1))->toArray()['last_seal']);
    }

    public function testTheLastRunMayBeLaterThanTheLastVerification(): void
    {
        $status = new IntegrityStatus('App\Post', 'post_audit', self::record(false), lastRunAt: new \DateTimeImmutable('2026-12-21 05:00:00', new \DateTimeZone('Europe/Paris')));

        $this->assertSame('2026-12-21T04:00:00+00:00', $status->toArray()['last_run_at']);
        $this->assertSame('2026-12-20T09:00:00+00:00', new IntegrityStatus('App\Post', 'post_audit', self::record(false))->lastRunAt?->format(\DateTimeInterface::ATOM), 'the last verification by default');
        $this->assertSame('2026-12-20T09:00:00+00:00', new IntegrityStatus('App\Post', 'post_audit', self::record(false), lastRunAt: new \DateTimeImmutable('2026-12-19 09:00:00', new \DateTimeZone('UTC')))->lastRunAt?->format(\DateTimeInterface::ATOM), 'never before the last verification');
        $this->assertSame('2026-12-19T09:00:00+00:00', new IntegrityStatus('App\Post', 'post_audit', lastRunAt: new \DateTimeImmutable('2026-12-19 09:00:00', new \DateTimeZone('UTC')))->lastRunAt?->format(\DateTimeInterface::ATOM), 'a run whose record cannot be read');
    }

    public function testUnsealedEntriesAreCountedUpToALimit(): void
    {
        $status = new IntegrityStatus('App\Post', 'post_audit', unsealedEntries: IntegrityStatus::UNSEALED_COUNT_LIMIT);
        $more = new IntegrityStatus('App\Post', 'post_audit', unsealedEntries: IntegrityStatus::UNSEALED_COUNT_LIMIT + 1);

        $this->assertFalse($status->hasMoreUnsealedEntries());
        $this->assertTrue($more->hasMoreUnsealedEntries());
        $this->assertSame(IntegrityStatus::UNSEALED_COUNT_LIMIT, $more->toArray()['unsealed_entries']);
        $this->assertTrue($more->toArray()['more_unsealed_entries']);
    }

    public function testTheRecordAndTheSealMustBeThoseOfTheTable(): void
    {
        $this->assertSame('POST_AUDIT', new IntegrityStatus(self::class, 'POST_AUDIT', self::record(), null, self::seal(5))->auditTable, 'names compared without case');

        try {
            new IntegrityStatus(self::class, 'comment_audit', self::record());
            $this->fail('the record of another table');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('The verification record and the seal of an integrity status must be those of the "comment_audit" table.', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        new IntegrityStatus(self::class, 'comment_audit', null, null, self::seal(5));
    }

    public function testTheLastSealMustBeASeal(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The last seal of an integrity status must be a checkpoint of the "seal" kind.');

        new IntegrityStatus(self::class, 'post_audit', self::record(), null, new Checkpoint('post_audit', CheckpointKind::Redaction, 5, EntryHasher::GENESIS, null, new \DateTimeImmutable()));
    }

    private static function record(bool $valid = true, ?int $firstEntryId = 1): VerificationRecord
    {
        return new VerificationRecord('post_audit', new \DateTimeImmutable('2026-12-20 09:00:00', new \DateTimeZone('UTC')), $valid, $valid ? 0 : 1, 10, 10, EntryHasher::GENESIS, firstEntryId: $firstEntryId);
    }

    private static function seal(?int $entryId): Checkpoint
    {
        return new Checkpoint('post_audit', CheckpointKind::Seal, $entryId, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-19 23:00:00', new \DateTimeZone('UTC')));
    }
}
