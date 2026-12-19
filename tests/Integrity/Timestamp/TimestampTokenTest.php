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
        $der = TestTsa::certificate('tsa');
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

    public function testTheSigningCertificateOfTheSignerIsRead(): void
    {
        $tsa = TestTsa::certificate('tsa');
        $this->assertSame(['sha256', hash('sha256', $tsa, true)], TimestampToken::fromDer(TestTsa::token(hash('sha256', 'checkpoint')))->signingCertificate);

        $tstInfo = self::tstInfo(TimestampToken::OID_SHA256, str_repeat("\0", 32));
        $hash = Der::octetString('certificate hash');
        $other = Der::sequence(Der::oid('1.2.840.113549.1.9.3'), Der::element(Der::SET, Der::oid('1.2.840.113549.1.9.16.1.4')));
        $issuerSerial = Der::sequence(Der::sequence(), Der::integer("\1"));
        foreach ([
            'version 1: SHA-1' => [['sha1', 'certificate hash'], self::signerInfos($other, self::signingCertificate('1.2.840.113549.1.9.16.2.12', Der::sequence($hash, $issuerSerial)))],
            'version 2: SHA-256 by default' => [['sha256', 'certificate hash'], self::signerInfos(self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence($hash, $issuerSerial)), $other)],
            'version 2: SHA-1' => [['sha1', 'certificate hash'], self::signerInfos(self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence(Der::sequence(Der::oid('1.3.14.3.2.26')), $hash)))],
            'version 2: SHA-256' => [['sha256', 'certificate hash'], self::signerInfos(self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence(Der::sequence(Der::oid(TimestampToken::OID_SHA256), Der::null()), $hash)))],
            'version 2: SHA-384' => [['sha384', 'certificate hash'], self::signerInfos(self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence(Der::sequence(Der::oid('2.16.840.1.101.3.4.2.2')), $hash)))],
            'version 2: SHA-512' => [['sha512', 'certificate hash'], self::signerInfos(self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence(Der::sequence(Der::oid('2.16.840.1.101.3.4.2.3')), $hash)))],
            'version 2: an algorithm that is not known' => [[null, 'certificate hash'], self::signerInfos(self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence(Der::sequence(Der::oid('1.2.3.4')), $hash)))],
            'version 2: an algorithm identifier without object identifier' => [[null, 'certificate hash'], self::signerInfos(self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence(Der::sequence(Der::null()), $hash)))],
            'no signed attribute' => [null, self::signerInfos()],
            'no signingCertificate attribute' => [null, self::signerInfos($other)],
            'the first signer only' => [null, Der::element(Der::SET, Der::sequence(Der::integer("\1")).Der::sequence(Der::integer("\1"), Der::element(Der::context(0), self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence($hash)))))],
            'unsigned attributes' => [null, Der::element(Der::SET, Der::sequence(Der::integer("\1"), Der::element(Der::context(1), self::signingCertificate('1.2.840.113549.1.9.16.2.47', Der::sequence($hash)))))],
        ] as $case => [$expected, $signerInfos]) {
            $this->assertSame($expected, TimestampToken::fromDer(self::signedData($tstInfo, signerInfos: $signerInfos))->signingCertificate, $case);
        }
    }

    public function testAnInvalidSignerIsRefused(): void
    {
        $tstInfo = self::tstInfo(TimestampToken::OID_SHA256, str_repeat("\0", 32));
        $v2 = '1.2.840.113549.1.9.16.2.47';
        $hash = Der::octetString('certificate hash');
        foreach ([
            'no signer' => Der::element(Der::SET, ''),
            'signer infos that are not a set' => Der::sequence(Der::sequence(Der::integer("\1"))),
            'a signer that is not a sequence' => Der::element(Der::SET, Der::element(Der::SET, Der::integer("\1"))),
            'an attribute that is not a sequence' => self::signerInfos(Der::element(Der::SET, Der::oid($v2).Der::element(Der::SET, Der::sequence(Der::sequence(Der::sequence($hash)))))),
            'an attribute without values' => self::signerInfos(Der::sequence(Der::oid($v2))),
            'an attribute of three elements' => self::signerInfos(Der::sequence(Der::oid($v2), Der::element(Der::SET, Der::sequence(Der::sequence(Der::sequence($hash)))), Der::null())),
            'an attribute type that is not an object identifier' => self::signerInfos(Der::sequence(Der::element(Der::OCTET_STRING, Der::readOne(Der::oid($v2))[1]), Der::element(Der::SET, Der::sequence(Der::sequence(Der::sequence($hash)))))),
            'attribute values that are not a set' => self::signerInfos(Der::sequence(Der::oid($v2), Der::sequence(Der::sequence(Der::sequence(Der::sequence($hash)))))),
            'an empty value' => self::signerInfos(Der::sequence(Der::oid($v2), Der::element(Der::SET, ''))),
            'two values' => self::signerInfos(Der::sequence(Der::oid($v2), Der::element(Der::SET, Der::sequence(Der::sequence(Der::sequence($hash))).Der::sequence(Der::sequence(Der::sequence($hash)))))),
            'a value that is not a sequence' => self::signerInfos(Der::sequence(Der::oid($v2), Der::element(Der::SET, Der::element(Der::SET, Der::sequence(Der::sequence($hash)))))),
            'no certificate' => self::signerInfos(Der::sequence(Der::oid($v2), Der::element(Der::SET, Der::sequence(Der::sequence())))),
            'certificates that are not a sequence' => self::signerInfos(Der::sequence(Der::oid($v2), Der::element(Der::SET, Der::sequence(Der::element(Der::SET, Der::sequence($hash)))))),
            'a certificate that is not a sequence' => self::signerInfos(self::signingCertificate($v2, Der::element(Der::SET, $hash))),
            'an empty certificate' => self::signerInfos(self::signingCertificate($v2, Der::sequence())),
            'a certificate without hash' => self::signerInfos(self::signingCertificate($v2, Der::sequence(Der::sequence(Der::oid(TimestampToken::OID_SHA256))))),
            'a hash that is not an octet string' => self::signerInfos(self::signingCertificate($v2, Der::sequence(Der::integer("\1")))),
            'a version 1 hash that is not an octet string' => self::signerInfos(self::signingCertificate('1.2.840.113549.1.9.16.2.12', Der::sequence(Der::sequence(Der::oid('1.3.14.3.2.26')), $hash))),
        ] as $case => $signerInfos) {
            try {
                TimestampToken::fromDer(self::signedData($tstInfo, signerInfos: $signerInfos));
                $this->fail($case.' is read.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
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
     * A ContentInfo of a SignedData holding $tstInfo, with the signer infos $signerInfos (by default, one without
     * attributes nor signature: reading a token checks no signature).
     */
    private static function signedData(string $tstInfo, string $contentType = '1.2.840.113549.1.7.2', string $eContentType = '1.2.840.113549.1.9.16.1.4', string $certificates = '', ?string $signerInfos = null): string
    {
        $encapsulated = Der::sequence(Der::oid($eContentType), Der::element(Der::context(0), Der::octetString($tstInfo)));

        return Der::sequence(Der::oid($contentType), Der::element(Der::context(0), Der::sequence(Der::integer("\3"), Der::element(Der::SET, ''), $encapsulated, $certificates, $signerInfos ?? self::signerInfos())));
    }

    /**
     * A SET of one SignerInfo with the signed attributes $attributes (none when not given), without signature.
     */
    private static function signerInfos(string ...$attributes): string
    {
        $signed = [] === $attributes ? '' : Der::element(Der::context(0), implode('', $attributes));

        return Der::element(Der::SET, Der::sequence(Der::integer("\1"), Der::sequence(), Der::sequence(Der::oid(TimestampToken::OID_SHA256)), $signed));
    }

    /**
     * A signed attribute of $type holding the SigningCertificate(V2) whose first ESSCertID(v2) is $id.
     */
    private static function signingCertificate(string $type, string $id): string
    {
        return Der::sequence(Der::oid($type), Der::element(Der::SET, Der::sequence(Der::sequence($id))));
    }
}
