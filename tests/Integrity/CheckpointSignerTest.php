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

        $signer->sign(self::checkpoint());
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
}
