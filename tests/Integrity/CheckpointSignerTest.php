<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\EntryHasher;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\VerificationRecord;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
#[RequiresPhpExtension('sodium')]
final class CheckpointSignerTest extends TestCase
{
    public function testASignedCheckpointIsVerifiedWithThePublicKeyOnly(): void
    {
        $keyPair = KeyPair::generate();
        $signed = new CheckpointSigner($keyPair->secretKey)->sign(self::checkpoint());

        $this->assertSame(KeyPair::keyId($keyPair->publicKey), $signed->keyId);
        $this->assertSame(CheckpointSigner::ALGORITHM, $signed->algorithm);
        $this->assertStringContainsString('"algorithm":"ed25519"', $signed->payload());
        $this->assertSame(SignatureStatus::Valid, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($signed));
        $this->assertSame(SignatureStatus::Valid, new CheckpointSigner($keyPair->secretKey)->verify($signed));
    }

    public function testAModifiedCheckpointIsInvalid(): void
    {
        $keyPair = KeyPair::generate();
        $signed = new CheckpointSigner($keyPair->secretKey)->sign(self::checkpoint());
        $forged = new Checkpoint($signed->auditTable, $signed->kind, 2, $signed->entryHash, $signed->previousHash, $signed->createdAt, $signed->data, $signed->keyId, $signed->signature);

        $this->assertSame(SignatureStatus::Invalid, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($forged));
    }

    public function testACheckpointWhosePayloadCannotBeEncodedIsInvalid(): void
    {
        $keyPair = KeyPair::generate();
        $signed = new CheckpointSigner($keyPair->secretKey)->sign(self::checkpoint());
        // {"x": 1e999} in the database is read back as INF, which JSON cannot encode
        $forged = new Checkpoint($signed->auditTable, $signed->kind, $signed->entryId, $signed->entryHash, $signed->previousHash, $signed->createdAt, ['x' => INF], $signed->keyId, $signed->signature);

        $this->assertSame(SignatureStatus::Invalid, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($forged));
    }

    public function testTheAlgorithmIsCoveredByTheSignature(): void
    {
        $keyPair = KeyPair::generate();
        $signed = new CheckpointSigner($keyPair->secretKey)->sign(self::checkpoint());
        $withoutAlgorithm = new Checkpoint($signed->auditTable, $signed->kind, $signed->entryId, $signed->entryHash, $signed->previousHash, $signed->createdAt, $signed->data, $signed->keyId, $signed->signature);

        $this->assertSame(SignatureStatus::Invalid, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($withoutAlgorithm));
    }

    public function testAnotherAlgorithmIsUnsupported(): void
    {
        $keyPair = KeyPair::generate();
        $signed = new CheckpointSigner($keyPair->secretKey)->sign(self::checkpoint());

        $this->assertSame(SignatureStatus::UnsupportedAlgorithm, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($signed->withSignature((string) $signed->keyId, (string) $signed->signature, 'ml-dsa-65')));
    }

    public function testASignatureThatIsNotOneIsInvalid(): void
    {
        $keyPair = KeyPair::generate();
        $signed = new CheckpointSigner($keyPair->secretKey)->sign(self::checkpoint());

        $this->assertSame(SignatureStatus::Invalid, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($signed->withSignature((string) $signed->keyId, 'c2hvcnQ=')));
    }

    public function testAnotherKeyIsUnknown(): void
    {
        $signed = new CheckpointSigner(KeyPair::generate()->secretKey)->sign(self::checkpoint());

        $this->assertSame(SignatureStatus::UnknownKey, new CheckpointSigner(verifyKeys: [KeyPair::generate()->publicKey])->verify($signed));
    }

    public function testOlderKeysStillVerify(): void
    {
        $old = KeyPair::generate();
        $new = KeyPair::generate();
        $signed = new CheckpointSigner($old->secretKey)->sign(self::checkpoint());

        $this->assertSame(SignatureStatus::Valid, new CheckpointSigner($new->secretKey, [$old->publicKey])->verify($signed));
    }

    public function testAnUnsignedCheckpointIsUnsigned(): void
    {
        $this->assertSame(SignatureStatus::Unsigned, new CheckpointSigner(verifyKeys: [KeyPair::generate()->publicKey])->verify(self::checkpoint()));
    }

    public function testSigningNeedsTheSigningKey(): void
    {
        $signer = new CheckpointSigner(verifyKeys: [KeyPair::generate()->publicKey]);

        $this->assertFalse($signer->canSign());
        $this->assertTrue($signer->canVerify());
        $this->assertFalse(new CheckpointSigner()->canVerify());
        $this->assertFalse(new CheckpointSigner('')->canVerify());

        $this->expectException(\LogicException::class);

        $this->expectExceptionMessage('Signing an integrity checkpoint requires the integrity signing key.');

        $signer->sign(self::checkpoint());
    }

    public function testAVerificationRecordIsSignedAndVerified(): void
    {
        $keyPair = KeyPair::generate();
        $signed = new CheckpointSigner($keyPair->secretKey)->sign(self::record());

        $this->assertSame(KeyPair::keyId($keyPair->publicKey), $signed->keyId);
        $this->assertSame(CheckpointSigner::ALGORITHM, $signed->algorithm);
        $this->assertSame(SignatureStatus::Valid, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($signed));
        $this->assertSame(SignatureStatus::Unsigned, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify(self::record()));
    }

    public function testAForgedVerificationRecordIsInvalid(): void
    {
        $keyPair = KeyPair::generate();
        $failed = new CheckpointSigner($keyPair->secretKey)->sign(new VerificationRecord('post_audit', new \DateTimeImmutable('2026-12-20 09:00:00', new \DateTimeZone('UTC')), false, 3, 10, 10, EntryHasher::GENESIS));
        $forged = new VerificationRecord($failed->auditTable, $failed->verifiedAt, true, 0, $failed->entries, $failed->lastEntryId, $failed->lastHash, keyId: $failed->keyId, signature: $failed->signature, algorithm: $failed->algorithm);

        $this->assertSame(SignatureStatus::Invalid, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($forged));
        $this->assertSame(SignatureStatus::UnknownKey, new CheckpointSigner(verifyKeys: [KeyPair::generate()->publicKey])->verify($failed));
        $this->assertSame(SignatureStatus::UnsupportedAlgorithm, new CheckpointSigner(verifyKeys: [$keyPair->publicKey])->verify($failed->withSignature((string) $failed->keyId, (string) $failed->signature, 'ml-dsa-65')));
    }

    public function testTheSignatureOfACheckpointIsNotOneOfARecord(): void
    {
        $keyPair = KeyPair::generate();
        $signer = new CheckpointSigner($keyPair->secretKey);
        $checkpoint = $signer->sign(self::checkpoint());
        $record = self::record()->withSignature((string) $checkpoint->keyId, (string) $checkpoint->signature);

        $this->assertSame(SignatureStatus::Invalid, $signer->verify($record));
    }

    public function testSigningARecordNeedsTheSigningKey(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Signing a verification record requires the integrity signing key.');

        new CheckpointSigner(verifyKeys: [KeyPair::generate()->publicKey])->sign(self::record());
    }

    public function testAnInvalidVerifyKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CheckpointSigner(verifyKeys: ['not a key']);
    }

    private static function checkpoint(): Checkpoint
    {
        return new Checkpoint('post_audit', CheckpointKind::Seal, 1, EntryHasher::GENESIS, null, new \DateTimeImmutable('2026-12-17 21:00:00'));
    }

    private static function record(): VerificationRecord
    {
        return new VerificationRecord('post_audit', new \DateTimeImmutable('2026-12-20 09:00:00', new \DateTimeZone('UTC')), true, 0, 10, 10, EntryHasher::GENESIS, firstEntryId: 1);
    }
}
