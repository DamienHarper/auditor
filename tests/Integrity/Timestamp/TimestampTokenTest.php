<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Timestamp\Der;
use DH\Auditor\Integrity\Timestamp\TimestampToken;
use DH\Auditor\Tests\Fixtures\Integrity\TestTsa;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class TimestampTokenTest extends TestCase
{
    protected function setUp(): void
    {
        if (!TestTsa::isAvailable()) {
            $this->markTestSkipped('The openssl extension and command line tool are needed.');
        }
    }

    public function testATokenIsRead(): void
    {
        $hash = hash('sha256', 'checkpoint');
        $before = new \DateTimeImmutable('-2 seconds');
        $token = TimestampToken::fromDer(TestTsa::token($hash));

        $this->assertTrue($token->covers($hash));
        $this->assertFalse($token->covers(hash('sha256', 'another checkpoint')));
        $this->assertFalse($token->covers('not a hash'));
        $this->assertSame(TimestampToken::OID_SHA256, $token->hashAlgorithm);
        $this->assertSame('1.2.3.4.1', $token->policy);
        $this->assertSame('UTC', $token->genTime->getTimezone()->getName());
        $this->assertGreaterThanOrEqual($before->getTimestamp(), $token->genTime->getTimestamp());
        $this->assertLessThanOrEqual(time() + 2, $token->genTime->getTimestamp());
        $this->assertMatchesRegularExpression('/^[0-9a-f]+$/', $token->serialNumber);
        $this->assertNotNull($token->nonce);
    }

    public function testTheCertificatesOfTheTokenAreRead(): void
    {
        $tsa = (string) file_get_contents(TestTsa::DIRECTORY.'/tsa.crt');
        $der = (string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', $tsa) ?? '', true);
        $this->assertSame([$der], TimestampToken::fromDer(TestTsa::token(hash('sha256', 'checkpoint')))->certificates);

        // an attribute certificate (another choice of the set) is left out
        $other = Der::element(Der::context(2), Der::integer("\1"));
        $token = self::signedData(self::tstInfo(TimestampToken::OID_SHA256, str_repeat("\0", 32)), certificates: Der::element(Der::context(0), $der.$other));
        $this->assertSame([$der], TimestampToken::fromDer($token)->certificates);
        $this->assertSame([], TimestampToken::fromDer(self::signedData(self::tstInfo(TimestampToken::OID_SHA256, str_repeat("\0", 32))))->certificates);
    }

    public function testSomethingElseIsNotAToken(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TimestampToken::fromDer(Der::sequence(Der::oid('1.2.840.113549.1.7.1'), Der::element(Der::context(0), Der::octetString('data'))));
    }

    public function testTheTypesOfTheContentAreChecked(): void
    {
        $tstInfo = self::tstInfo(TimestampToken::OID_SHA256, (string) hex2bin(hash('sha256', 'checkpoint')));
        $this->assertTrue(TimestampToken::fromDer(self::signedData($tstInfo))->covers(hash('sha256', 'checkpoint')));

        foreach ([
            'another content than SignedData' => self::signedData($tstInfo, contentType: '1.2.840.113549.1.7.1'),
            'SignedData of another content than TSTInfo' => self::signedData($tstInfo, eContentType: '1.2.840.113549.1.7.1'),
            'a TSTInfo without message imprint' => self::signedData(Der::sequence(Der::integer("\1"), Der::oid('1.2.3.4.1'), Der::sequence(Der::sequence(Der::oid(TimestampToken::OID_SHA256), Der::null())), Der::integer("\x2A"), Der::element(Der::GENERALIZED_TIME, '20261218120000Z'))),
        ] as $case => $der) {
            try {
                TimestampToken::fromDer($der);
                $this->fail($case.' is read as a token.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnImprintOfAnotherAlgorithmCoversNothing(): void
    {
        // the bytes of the SHA-256 of the checkpoint, given as a SHA-512 (2.16.840.1.101.3.4.2.3)
        $hash = hash('sha256', 'checkpoint');
        $token = TimestampToken::fromDer(self::signedData(self::tstInfo('2.16.840.1.101.3.4.2.3', (string) hex2bin($hash))));

        $this->assertFalse($token->covers($hash));
    }

    public function testATruncatedTokenIsRefused(): void
    {
        $token = TestTsa::token(hash('sha256', 'checkpoint'));

        $this->expectException(InvalidArgumentException::class);

        TimestampToken::fromDer(mb_substr($token, 0, -10, '8bit'));
    }

    /**
     * A TSTInfo of $imprint (DER), without nonce.
     */
    private static function tstInfo(string $algorithm, string $imprint): string
    {
        return Der::sequence(
            Der::integer("\1"),
            Der::oid('1.2.3.4.1'),
            Der::sequence(Der::sequence(Der::oid($algorithm), Der::null()), Der::octetString($imprint)),
            Der::integer("\x2A"),
            Der::element(Der::GENERALIZED_TIME, '20261218120000Z'),
        );
    }

    /**
     * A ContentInfo of a SignedData holding $tstInfo, without signer (reading a token checks no signature).
     */
    private static function signedData(string $tstInfo, string $contentType = '1.2.840.113549.1.7.2', string $eContentType = '1.2.840.113549.1.9.16.1.4', string $certificates = ''): string
    {
        $encapsulated = Der::sequence(Der::oid($eContentType), Der::element(Der::context(0), Der::octetString($tstInfo)));

        return Der::sequence(Der::oid($contentType), Der::element(Der::context(0), Der::sequence(Der::integer("\3"), Der::element(Der::SET, ''), $encapsulated, $certificates)));
    }
}
