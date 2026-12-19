<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Integrity\Timestamp;

use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Integrity\Timestamp\Der;
use DH\Auditor\Integrity\Timestamp\Rfc3161TimestampAuthority;
use DH\Auditor\Integrity\Timestamp\Timestamp;
use DH\Auditor\Integrity\Timestamp\TimestampStatus;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Tests\Fixtures\Integrity\TestTsa;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 */
#[Small]
final class Rfc3161TimestampAuthorityTest extends TestCase
{
    /**
     * @var list<RequestInterface>
     */
    private array $requests = [];

    protected function setUp(): void
    {
        if (!TestTsa::isAvailable()) {
            $this->markTestSkipped('The openssl extension and command line tool are needed.');
        }
    }

    public function testATimestampIsObtainedAndVerifies(): void
    {
        $hash = hash('sha256', 'checkpoint');
        $authority = $this->authority(static fn (RequestInterface $request): ResponseInterface => new Response(200, ['Content-Type' => 'application/timestamp-reply'], TestTsa::respond((string) $request->getBody())), headers: ['Authorization' => 'Bearer secret']);

        $timestamp = $authority->timestamp($hash);

        $this->assertSame(Timestamp::RFC3161, $timestamp->type);
        $this->assertSame('https://tsa.example/tsr', $timestamp->authority);
        $this->assertSame(TimestampStatus::Valid, new TimestampVerifier([TestTsa::DIRECTORY.'/root.crt'])->verify($timestamp, $hash));

        $request = $this->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('application/timestamp-query', $request->getHeaderLine('Content-Type'));
        $this->assertSame('application/timestamp-reply', $request->getHeaderLine('Accept'));
        $this->assertSame('Bearer secret', $request->getHeaderLine('Authorization'));
    }

    public function testThePolicyAndTheNameAreUsed(): void
    {
        $hash = hash('sha256', 'checkpoint');
        $authority = $this->authority(static fn (RequestInterface $request): ResponseInterface => new Response(200, [], TestTsa::respond((string) $request->getBody())), policy: '1.2.3.4.5', name: 'Test TSA');

        $timestamp = $authority->timestamp($hash);

        $this->assertSame('Test TSA', $authority->getName());
        $this->assertSame('Test TSA', $timestamp->authority);
        $this->assertSame('1.2.3.4.5', TimestampVerifier::read($timestamp)?->policy);
    }

    public function testTheNameByDefaultIsTheUrlWithoutItsCredentials(): void
    {
        $factory = new Psr17Factory();
        $client = $this->createStub(ClientInterface::class);

        $this->assertSame('https://tsa.example:8443/tsr', new Rfc3161TimestampAuthority('https://key:secret@tsa.example:8443/tsr#x', $client, $factory, $factory)->getName());
        $this->assertSame('http://tsa.example', new Rfc3161TimestampAuthority('http://tsa.example', $client, $factory, $factory)->getName());
        // a query string, which may hold a key, by a digest of it: two accounts are two authorities
        $this->assertSame('https://tsa.example/tsr#'.mb_substr(hash('sha256', 'api_key=secret'), 0, 12), new Rfc3161TimestampAuthority('https://tsa.example/tsr?api_key=secret', $client, $factory, $factory)->getName());
        $this->assertNotSame(new Rfc3161TimestampAuthority('https://tsa.example/tsr?account=A', $client, $factory, $factory)->getName(), new Rfc3161TimestampAuthority('https://tsa.example/tsr?account=B', $client, $factory, $factory)->getName());
        // a URL that cannot be read may be credentials alone
        $this->assertSame('tsa#'.mb_substr(hash('sha256', 'user:secret@tsa'), 0, 12), new Rfc3161TimestampAuthority('user:secret@tsa', $client, $factory, $factory)->getName());
    }

    public function testAnUnreachableAuthorityFails(): void
    {
        $authority = $this->authority(static fn (): never => throw new class('Connection refused') extends \RuntimeException implements ClientExceptionInterface {});

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('cannot be reached: Connection refused');

        $authority->timestamp(hash('sha256', 'checkpoint'));
    }

    public function testTheCredentialsOfTheUrlAreNotInTheMessages(): void
    {
        $url = 'https://key:s%40cret@tsa.example/tsr?api_key=token';
        $authority = $this->authority(static fn (RequestInterface $request): never => throw new class('cURL error 7 for '.$request->getUri().' (user key, password s@cret)') extends \RuntimeException implements ClientExceptionInterface {}, url: $url);

        try {
            $authority->timestamp(hash('sha256', 'checkpoint'));
            $this->fail('An unreachable authority must fail.');
        } catch (TimestampException $timestampException) {
            $this->assertSame('The timestamp authority https://tsa.example/tsr#'.mb_substr(hash('sha256', 'api_key=token'), 0, 12).' cannot be reached: cURL error 7 for https://***:***@tsa.example/tsr?*** (user ***, password ***)', $timestampException->getMessage());
            $this->assertNull($timestampException->getPrevious(), 'The exception of the client, which names them, is left out.');
        }

        // a credential inside another: the longest first
        try {
            $this->authority(static fn (): never => throw new class('Refused for user xabx') extends \RuntimeException implements ClientExceptionInterface {}, url: 'https://xabx:ab@tsa.example/tsr')->timestamp(hash('sha256', 'checkpoint'));
            $this->fail('An unreachable authority must fail.');
        } catch (TimestampException $timestampException) {
            $this->assertStringEndsWith('Refused for user ***', $timestampException->getMessage());
        }

        // without credentials (empty ones included), the exception of the client is kept
        foreach (['https://tsa.example/tsr', 'https://:@tsa.example/tsr'] as $url) {
            try {
                $this->authority(static fn (): never => throw new class('Connection refused') extends \RuntimeException implements ClientExceptionInterface {}, url: $url)->timestamp(hash('sha256', 'checkpoint'));
                $this->fail('An unreachable authority must fail.');
            } catch (TimestampException $timestampException) {
                $this->assertInstanceOf(ClientExceptionInterface::class, $timestampException->getPrevious(), $url);
            }
        }
    }

    public function testAnHttpErrorFails(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('HTTP status 503');

        $this->authority(static fn (): ResponseInterface => new Response(503))->timestamp(hash('sha256', 'checkpoint'));
    }

    public function testARefusalFails(): void
    {
        // TimeStampResp with the status "rejection" (2) and no token
        $refusal = Der::sequence(Der::sequence(Der::integer("\2")));

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('refused the request (status 2)');

        $this->authority(static fn (): ResponseInterface => new Response(200, [], $refusal))->timestamp(hash('sha256', 'checkpoint'));
    }

    public function testAnUnreadableAnswerFails(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('unreadable answer');

        $this->authority(static fn (): ResponseInterface => new Response(200, [], '<html>'))->timestamp(hash('sha256', 'checkpoint'));
    }

    public function testAGrantedAnswerWithoutTokenFails(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('Missing time-stamp token');

        $this->authority(static fn (): ResponseInterface => new Response(200, [], Der::sequence(Der::sequence(Der::integer("\0")))))->timestamp(hash('sha256', 'checkpoint'));
    }

    public function testATokenWhoseSignatureIsBrokenFails(): void
    {
        $authority = $this->authority(static function (RequestInterface $request): ResponseInterface {
            $answer = TestTsa::respond((string) $request->getBody());
            // the last byte belongs to the signature of the token
            $answer[mb_strlen($answer, '8bit') - 1] = \chr(\ord($answer[mb_strlen($answer, '8bit') - 1]) ^ 0x01);

            return new Response(200, [], $answer);
        });

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('answered with a token whose signature is invalid');

        $authority->timestamp(hash('sha256', 'checkpoint'));
    }

    public function testATokenUnderAnotherPolicyThanTheOneAskedForFails(): void
    {
        if (!TestTsa::isAvailable()) {
            $this->markTestSkipped('The openssl extension and command line tool are needed.');
        }

        // the authority answers the request without its policy: under its default one
        $authority = $this->authority(static function (RequestInterface $request): ResponseInterface {
            $inner = str_replace(Der::oid('1.2.3.4.5'), '', mb_substr((string) $request->getBody(), 2, null, '8bit'));

            return new Response(200, [], TestTsa::respond("\x30".\chr(mb_strlen($inner, '8bit')).$inner));
        }, policy: '1.2.3.4.5', name: 'Test TSA');

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('The timestamp authority Test TSA answered under the policy 1.2.3.4.1, not under the policy 1.2.3.4.5 asked for.');

        $authority->timestamp(hash('sha256', 'checkpoint'));
    }

    public function testATokenOfAnotherRequestFails(): void
    {
        // a replayed answer: the token of another request, for another hash and nonce
        $replayed = TestTsa::respond(TestTsa::request(hash('sha256', 'another checkpoint')));

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('token for another request');

        $this->authority(static fn (): ResponseInterface => new Response(200, [], $replayed))->timestamp(hash('sha256', 'checkpoint'));
    }

    public function testATokenWithAnotherNonceFails(): void
    {
        // the same hash, from another request: its nonce differs
        $hash = hash('sha256', 'checkpoint');
        $replayed = TestTsa::respond(TestTsa::request($hash));

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('token for another request');

        $this->authority(static fn (): ResponseInterface => new Response(200, [], $replayed))->timestamp($hash);
    }

    public function testATokenOfAnotherHashWithTheNonceOfTheRequestFails(): void
    {
        // the nonce of the request, the hash of another checkpoint
        $hash = hash('sha256', 'checkpoint');
        $other = hash('sha256', 'another checkpoint');
        $handler = static fn (RequestInterface $request): ResponseInterface => new Response(200, [], TestTsa::respond(str_replace((string) hex2bin($hash), (string) hex2bin($other), (string) $request->getBody())));

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('token for another request');

        $this->authority($handler)->timestamp($hash);
    }

    public function testOnlyAHashCanBeTimestamped(): void
    {
        $this->expectException(TimestampException::class);

        $this->authority(static fn (): ResponseInterface => new Response(200))->timestamp('checkpoint');
    }

    public function testAnInvalidPolicyFails(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('Invalid timestamp policy');

        $this->authority(static fn (): ResponseInterface => new Response(200), policy: 'policy')->timestamp(hash('sha256', 'checkpoint'));
    }

    /**
     * @param \Closure(RequestInterface): ResponseInterface $handler
     * @param array<string, string>                         $headers
     */
    private function authority(\Closure $handler, ?string $policy = null, ?string $name = null, array $headers = [], string $url = 'https://tsa.example/tsr'): Rfc3161TimestampAuthority
    {
        $factory = new Psr17Factory();
        $client = new class($handler, $this->requests) implements ClientInterface {
            /**
             * @param \Closure(RequestInterface): ResponseInterface $handler
             * @param list<RequestInterface>                        $requests
             */
            public function __construct(private readonly \Closure $handler, private array &$requests) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;

                return ($this->handler)($request);
            }
        };

        return new Rfc3161TimestampAuthority($url, $client, $factory, $factory, $policy, $name, $headers);
    }
}
