<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;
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
        // the token holds the time-stamping certificate, not the intermediate one that issued it
        $timestamp = new Timestamp(Timestamp::RFC3161, 'test', base64_encode(TestTsa::token($this->hash, 'chained-tsa')));
        $root = [TestTsa::DIRECTORY.'/root.crt'];
        $intermediate = [TestTsa::DIRECTORY.'/intermediate.crt'];

        $this->assertSame(TimestampStatus::Untrusted, new TimestampVerifier($root)->verify($timestamp, $this->hash));
        $this->assertSame(TimestampStatus::Valid, new TimestampVerifier($root, $intermediate)->verify($timestamp, $this->hash));
        // an untrusted certificate is not a root: the chain still needs a trusted one
        $this->assertSame(TimestampStatus::Untrusted, new TimestampVerifier([TestTsa::DIRECTORY.'/other-root.crt'], $intermediate)->verify($timestamp, $this->hash));
    }

    public function testAnUntrustedCertificateThatCannotBeReadIsAnError(): void
    {
        $timestamp = new Timestamp(Timestamp::RFC3161, 'test', base64_encode(TestTsa::token($this->hash, 'chained-tsa')));
        $temporary = glob(sys_get_temp_dir().'/dh_tsr*') ?: [];

        try {
            new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt'], [TestTsa::DIRECTORY.'/moved.crt'])->verify($timestamp, $this->hash);
            $this->fail('A certificate file that cannot be read must be an error.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertSame(\sprintf('The untrusted certificate file "%s/moved.crt" of the timestamp verifier cannot be read.', TestTsa::DIRECTORY), $invalidArgumentException->getMessage());
        }

        $this->assertSame($temporary, glob(sys_get_temp_dir().'/dh_tsr*') ?: [], 'No temporary file is left.');

        // a directory, not a file
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The untrusted certificate file "%s" of the timestamp verifier cannot be read.', TestTsa::DIRECTORY));

        new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt'], [TestTsa::DIRECTORY])->verify($timestamp, $this->hash);
    }

    public function testTheCertificatesOfTheTokenBuildTheChain(): void
    {
        // a token that carries the intermediate certificate: nothing to configure but the root
        $timestamp = new Timestamp(Timestamp::RFC3161, 'test', base64_encode(TestTsa::token($this->hash, 'chained-tsa', chain: true)));

        $this->assertCount(2, TimestampVerifier::read($timestamp)?->certificates ?? []);
        $this->assertSame(TimestampStatus::Valid, new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt'])->verify($timestamp, $this->hash));
        $this->assertSame(TimestampStatus::Untrusted, new TimestampVerifier([TestTsa::DIRECTORY.'/other-root.crt'])->verify($timestamp, $this->hash));
    }

    public function testATokenWithoutTheCertificateOfItsAuthority(): void
    {
        $timestamp = new Timestamp(Timestamp::RFC3161, 'test', base64_encode(TestTsa::token($this->hash, certificate: false)));
        $root = [TestTsa::DIRECTORY.'/root.crt'];

        $this->assertSame([], TimestampVerifier::read($timestamp)?->certificates);
        // the certificate of the authority, configured
        $this->assertSame(TimestampStatus::Valid, new TimestampVerifier($root, [TestTsa::DIRECTORY.'/tsa.crt'])->verify($timestamp, $this->hash));
        // not found: the token cannot be checked, which proves no change
        $this->assertSame(TimestampStatus::Untrusted, new TimestampVerifier($root)->verify($timestamp, $this->hash));
        $this->assertSame(TimestampStatus::Unverified, new TimestampVerifier()->verify($timestamp, $this->hash));
        // another certificate is not the signer: still not found
        $this->assertSame(TimestampStatus::Untrusted, new TimestampVerifier($root, [TestTsa::DIRECTORY.'/plain.crt'])->verify($timestamp, $this->hash));
        // found, but the token was changed
        $der = (string) base64_decode($timestamp->token, true);
        $der[mb_strlen($der, '8bit') - 1] = \chr(\ord($der[mb_strlen($der, '8bit') - 1]) ^ 0x01);
        $this->assertSame(TimestampStatus::Invalid, new TimestampVerifier($root, [TestTsa::DIRECTORY.'/tsa.crt'])->verify(new Timestamp(Timestamp::RFC3161, 'test', base64_encode($der)), $this->hash));
    }

    public function testTheErrorsLeftByAnotherUseOfOpenSslAreNotRead(): void
    {
        // a verification elsewhere that could not find its signer leaves its errors behind
        $input = tempnam(sys_get_temp_dir(), 'dh_tsr');
        \assert(\is_string($input));
        file_put_contents($input, TestTsa::token($this->hash, certificate: false));
        $this->assertFalse(openssl_cms_verify($input, OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY, null, [], null, null, null, null, OPENSSL_ENCODING_DER));
        unlink($input);

        // a token whose signature was changed: invalid, not a missing signer
        $der = (string) base64_decode($this->timestamp->token, true);
        $der[mb_strlen($der, '8bit') - 1] = \chr(\ord($der[mb_strlen($der, '8bit') - 1]) ^ 0x01);
        $this->assertSame(TimestampStatus::Invalid, new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt'])->verify(new Timestamp(Timestamp::RFC3161, 'test', base64_encode($der)), $this->hash));
    }

    public function testATokenSignedByACertificateThatIsNotATimeStampingOneIsUntrusted(): void
    {
        // a valid CMS signature, by a certificate of the trusted root, that has no time-stamping usage
        $timestamp = new Timestamp(Timestamp::RFC3161, 'test', base64_encode(TestTsa::tokenSignedByAnotherCertificate($this->hash)));
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']);

        $this->assertSame(TimestampStatus::Untrusted, $verifier->verify($timestamp, $this->hash));
        $this->assertSame(TimestampStatus::Unverified, new TimestampVerifier()->verify($timestamp, $this->hash), 'The signature itself is valid.');
    }

    public function testTheSigningCertificateAttributeMustNameTheSigner(): void
    {
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']);
        $timestamp = static fn (string $token): Timestamp => new Timestamp(Timestamp::RFC3161, 'test', base64_encode($token));

        // the attribute names the signer: by SHA-256 (version 2, algorithm by default or given), or by SHA-1 (version 1)
        foreach ([null, 'sha256', 'sha384', 'sha512', 'sha1'] as $algorithm) {
            $this->assertSame(TimestampStatus::Valid, $verifier->verify($timestamp(TestTsa::signedToken($this->hash, essAlgorithm: $algorithm)), $this->hash), (string) $algorithm);
        }

        // another certificate, no attribute, or an algorithm that is not known: the signer is not the one named
        $this->assertSame(TimestampStatus::Untrusted, $verifier->verify($timestamp(TestTsa::signedToken($this->hash, essCertificate: 'plain')), $this->hash));
        $this->assertSame(TimestampStatus::Untrusted, $verifier->verify($timestamp(TestTsa::signedToken($this->hash, essCertificate: 'plain', essAlgorithm: 'sha1')), $this->hash));
        $this->assertSame(TimestampStatus::Untrusted, $verifier->verify($timestamp(TestTsa::signedToken($this->hash, ess: false)), $this->hash));
        $this->assertSame(TimestampStatus::Untrusted, $verifier->verify($timestamp(TestTsa::signedToken($this->hash, essAlgorithm: '1.2.3.4')), $this->hash));
    }

    public function testATimeStampingUsageThatIsNotCriticalIsUntrusted(): void
    {
        $verifier = new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt']);
        $timestamp = new Timestamp(Timestamp::RFC3161, 'test', base64_encode(TestTsa::signedToken($this->hash, 'lax-tsa')));

        // RFC 3161 § 2.3: the extended key usage of the authority must be critical, time stamping its only usage
        $this->assertSame(TimestampStatus::Untrusted, $verifier->verify($timestamp, $this->hash));
    }
}
