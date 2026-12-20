<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\KeyPairTest;

/**
 * An Ed25519 key pair for signing the checkpoints, keys encoded in base64 (ext-sodium).
 *
 * The secret key signs, on the machine that writes the checkpoints; the public key verifies, anywhere.
 *
 * @see KeyPairTest
 */
final readonly class KeyPair
{
    private function __construct(#[\SensitiveParameter] public string $secretKey, public string $publicKey) {}

    /**
     * Generates a new key pair.
     *
     * @throws \LogicException when ext-sodium is not installed
     */
    public static function generate(): self
    {
        self::assertSodium();
        $keyPair = sodium_crypto_sign_keypair();

        return new self(
            base64_encode(sodium_crypto_sign_secretkey($keyPair)),
            base64_encode(sodium_crypto_sign_publickey($keyPair)),
        );
    }

    /**
     * The key pair of a secret key (its public key is derived from it).
     *
     * @throws InvalidArgumentException when $secretKey is not a base64 encoded Ed25519 secret key
     * @throws \LogicException          when ext-sodium is not installed
     */
    public static function fromSecretKey(#[\SensitiveParameter] string $secretKey): self
    {
        self::assertSodium();
        $raw = base64_decode($secretKey, true);
        if (false === $raw || '' === $raw || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== mb_strlen($raw, '8bit')) {
            throw new InvalidArgumentException(\sprintf('The integrity signing key must be a base64 encoded Ed25519 secret key of %d bytes (see the "audit:integrity:keygen" command).', SODIUM_CRYPTO_SIGN_SECRETKEYBYTES));
        }

        return new self($secretKey, base64_encode(sodium_crypto_sign_publickey_from_secretkey($raw)));
    }

    /**
     * Identifier of a public key, stored with each signature: the first 16 hexadecimal characters of its SHA-256.
     *
     * @throws InvalidArgumentException when $publicKey is not a base64 encoded Ed25519 public key
     */
    public static function keyId(string $publicKey): string
    {
        return mb_substr(hash('sha256', self::rawPublicKey($publicKey)), 0, 16);
    }

    /**
     * @return non-empty-string
     *
     * @throws InvalidArgumentException when $publicKey is not a base64 encoded Ed25519 public key
     */
    public static function rawPublicKey(string $publicKey): string
    {
        $raw = base64_decode($publicKey, true);
        if (false === $raw || '' === $raw || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== mb_strlen($raw, '8bit')) {
            throw new InvalidArgumentException('An integrity verify key must be a base64 encoded Ed25519 public key of 32 bytes.');
        }

        return $raw;
    }

    /**
     * @throws \LogicException when ext-sodium is not installed
     */
    public static function assertSodium(): void
    {
        if (!\function_exists('sodium_crypto_sign_detached')) {
            throw new \LogicException('Signing or verifying the integrity checkpoints requires the sodium extension (ext-sodium).');
        }
    }
}
