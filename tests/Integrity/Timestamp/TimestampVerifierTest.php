<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity\Timestamp;

use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampStatus;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Tests\Fixtures\Integrity\TestTsa;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class TimestampVerifierTest extends TestCase
{
    private string $hash;

    private Timestamp $timestamp;

    protected function setUp(): void
    {
        if (!TestTsa::isAvailable()) {
            $this->markTestSkipped('The openssl extension and command line tool are needed.');
        }

        $this->hash = hash('sha256', 'checkpoint');
        $this->timestamp = new Timestamp(Timestamp::RFC3161, 'test', base64_encode(TestTsa::token($this->hash)));
    }

    public function testATokenOfATrustedAuthorityIsValid(): void
    {
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']);

        $this->assertTrue($verifier->canVerifyAuthorities());
        $this->assertSame(TimestampStatus::Valid, $verifier->verify($this->timestamp, $this->hash));
    }

    public function testATokenOfAnotherCheckpointIsInvalid(): void
    {
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']);

        $this->assertSame(TimestampStatus::Invalid, $verifier->verify($this->timestamp, hash('sha256', 'another checkpoint')));
    }

    public function testATamperedTokenIsInvalid(): void
    {
        $der = (string) base64_decode($this->timestamp->token, true);
        // the last byte belongs to the signature
        $der[mb_strlen($der, '8bit') - 1] = \chr(\ord($der[mb_strlen($der, '8bit') - 1]) ^ 0x01);
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']);

        $this->assertSame(TimestampStatus::Invalid, $verifier->verify(new Timestamp(Timestamp::RFC3161, 'test', base64_encode($der)), $this->hash));
        $this->assertSame(TimestampStatus::Invalid, $verifier->verify(new Timestamp(Timestamp::RFC3161, 'test', 'not base64!'), $this->hash));
        $this->assertSame(TimestampStatus::Invalid, $verifier->verify(new Timestamp(Timestamp::RFC3161, 'test', base64_encode('not DER')), $this->hash));
    }

    public function testATokenOfAnotherRootIsUntrusted(): void
    {
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/other-root.crt']);

        $this->assertSame(TimestampStatus::Untrusted, $verifier->verify($this->timestamp, $this->hash));
    }

    public function testWithoutTrustedCertificateTheAuthorityIsNotChecked(): void
    {
        $verifier = new TimestampVerifier();

        $this->assertFalse($verifier->canVerifyAuthorities());
        $this->assertSame(TimestampStatus::Unverified, $verifier->verify($this->timestamp, $this->hash));
    }

    public function testAnotherKindOfTimestampIsUnsupported(): void
    {
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']);

        $this->assertSame(TimestampStatus::UnsupportedType, $verifier->verify(new Timestamp('opentimestamps', 'calendar', 'AAAA'), $this->hash));
        $this->assertNull(TimestampVerifier::read(new Timestamp('opentimestamps', 'calendar', 'AAAA')));
    }

    public function testIntermediateCertificatesCanBeGiven(): void
    {
        // the time-stamping certificate given as an untrusted one changes nothing: the chain still needs the root
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/other-root.crt'], [TestTsa::DIRECTORY.'/tsa.crt']);

        $this->assertSame(TimestampStatus::Untrusted, $verifier->verify($this->timestamp, $this->hash));
        $this->assertSame(TimestampStatus::Valid, new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt'], [TestTsa::DIRECTORY.'/tsa.crt'])->verify($this->timestamp, $this->hash));
    }
}
