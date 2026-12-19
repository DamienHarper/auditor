<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\KeyPair;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
#[RequiresPhpExtension('sodium')]
final class KeyPairTest extends TestCase
{
    public function testTheSecretKeysAreLeftOutOfTheStackTraces(): void
    {
        foreach ([
            new \ReflectionMethod(KeyPair::class, '__construct'),
            new \ReflectionMethod(KeyPair::class, 'fromSecretKey'),
            new \ReflectionMethod(CheckpointSigner::class, '__construct'),
        ] as $method) {
            $this->assertNotSame([], $method->getParameters()[0]->getAttributes(\SensitiveParameter::class), $method->class.'::'.$method->name.'() takes a secret key.');
        }
    }

    public function testGenerateGivesBase64Ed25519Keys(): void
    {
        $keyPair = KeyPair::generate();

        $this->assertSame(SODIUM_CRYPTO_SIGN_SECRETKEYBYTES, mb_strlen((string) base64_decode($keyPair->secretKey, true), '8bit'));
        $this->assertSame(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, mb_strlen((string) base64_decode($keyPair->publicKey, true), '8bit'));
        $this->assertNotSame(KeyPair::generate()->secretKey, $keyPair->secretKey);
    }

    public function testThePublicKeyIsDerivedFromTheSecretKey(): void
    {
        $keyPair = KeyPair::generate();

        $this->assertSame($keyPair->publicKey, KeyPair::fromSecretKey($keyPair->secretKey)->publicKey);
    }

    public function testKeyIdIsTheStartOfTheSha256OfThePublicKey(): void
    {
        $keyPair = KeyPair::generate();

        $this->assertSame(mb_substr(hash('sha256', (string) base64_decode($keyPair->publicKey, true)), 0, 16), KeyPair::keyId($keyPair->publicKey));
    }

    public function testAnInvalidSecretKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('audit:integrity:keygen');

        KeyPair::fromSecretKey(base64_encode('too short'));
    }

    public function testASecretKeyThatIsNotBase64IsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        KeyPair::fromSecretKey('not base64!');
    }

    public function testAnInvalidPublicKeyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('public key of 32 bytes');

        KeyPair::keyId(base64_encode(str_repeat('a', 31)));
    }
}
