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

    public function testSomethingElseIsNotAToken(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TimestampToken::fromDer(Der::sequence(Der::oid('1.2.840.113549.1.7.1'), Der::element(Der::context(0), Der::octetString('data'))));
    }

    public function testATruncatedTokenIsRefused(): void
    {
        $token = TestTsa::token(hash('sha256', 'checkpoint'));

        $this->expectException(InvalidArgumentException::class);

        TimestampToken::fromDer(mb_substr($token, 0, -10, '8bit'));
    }
}
