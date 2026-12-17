<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\CheckpointSignerTest;

/**
 * Signs and verifies the checkpoints with Ed25519 (ext-sodium).
 *
 * Verifying needs only the public keys: an auditor can check the checkpoints without being able to forge one.
 * Several public keys are accepted, so that the signing key can be replaced without invalidating older checkpoints.
 *
 * @see CheckpointSignerTest
 */
final readonly class CheckpointSigner
{
    private ?KeyPair $keyPair;

    /**
     * @var array<string, non-empty-string> raw public keys by key id
     */
    private array $publicKeys;

    /**
     * @param null|string  $signingKey base64 encoded Ed25519 secret key, null to verify only
     * @param list<string> $verifyKeys base64 encoded Ed25519 public keys accepted when verifying, besides the one of
     *                                 the signing key
     *
     * @throws InvalidArgumentException when a key is invalid
     * @throws \LogicException          when ext-sodium is not installed
     */
    public function __construct(?string $signingKey = null, array $verifyKeys = [])
    {
        KeyPair::assertSodium();
        $this->keyPair = null === $signingKey || '' === $signingKey ? null : KeyPair::fromSecretKey($signingKey);

        $publicKeys = [];
        foreach ([...$verifyKeys, ...($this->keyPair instanceof KeyPair ? [$this->keyPair->publicKey] : [])] as $publicKey) {
            $publicKeys[KeyPair::keyId($publicKey)] = KeyPair::rawPublicKey($publicKey);
        }

        $this->publicKeys = $publicKeys;
    }

    public function canSign(): bool
    {
        return $this->keyPair instanceof KeyPair;
    }

    public function canVerify(): bool
    {
        return [] !== $this->publicKeys;
    }

    /**
     * @throws \LogicException when there is no signing key
     * @throws \JsonException
     */
    public function sign(Checkpoint $checkpoint): Checkpoint
    {
        if (!$this->keyPair instanceof KeyPair) {
            throw new \LogicException('Signing an integrity checkpoint requires the integrity signing key.');
        }

        $keyId = KeyPair::keyId($this->keyPair->publicKey);
        $raw = base64_decode($this->keyPair->secretKey, true);
        \assert(\is_string($raw) && '' !== $raw);
        $unsigned = $checkpoint->withSignature($keyId, '');

        return $unsigned->withSignature($keyId, base64_encode(sodium_crypto_sign_detached($unsigned->payload(), $raw)));
    }

    /**
     * @throws \JsonException
     */
    public function verify(Checkpoint $checkpoint): SignatureStatus
    {
        if (null === $checkpoint->signature || '' === $checkpoint->signature || null === $checkpoint->keyId) {
            return SignatureStatus::Unsigned;
        }

        $publicKey = $this->publicKeys[$checkpoint->keyId] ?? null;
        if (null === $publicKey) {
            return SignatureStatus::UnknownKey;
        }

        $signature = base64_decode($checkpoint->signature, true);
        if (false === $signature || '' === $signature || SODIUM_CRYPTO_SIGN_BYTES !== mb_strlen($signature, '8bit')) {
            return SignatureStatus::Invalid;
        }

        return sodium_crypto_sign_verify_detached($signature, $checkpoint->payload(), $publicKey)
            ? SignatureStatus::Valid
            : SignatureStatus::Invalid;
    }
}
