<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Tests\Integrity\Timestamp\Rfc3161TimestampAuthorityTest;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Timestamps with an RFC 3161 time-stamping authority (TSA) over HTTP, through any PSR-18 client.
 *
 * The request asks for the certificate of the authority in the token (certReq), so that the token can be verified
 * with the root certificates alone, and carries a nonce, checked in the answer with the message imprint.
 *
 * @see Rfc3161TimestampAuthorityTest
 */
final readonly class Rfc3161TimestampAuthority implements TimestampAuthorityInterface
{
    /**
     * @param string                $url     URL of the authority
     * @param null|string           $policy  policy to ask for (object identifier), null for the default one
     * @param null|string           $name    name stored with the timestamps, the URL (without its credentials) by
     *                                       default
     * @param array<string, string> $headers additional HTTP headers (an authorization, for a paid authority)
     */
    public function __construct(
        private string $url,
        private ClientInterface $client,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private ?string $policy = null,
        private ?string $name = null,
        private array $headers = [],
    ) {}

    /**
     * The name, or the URL without its credentials (user, password, query string): the name is stored with each
     * timestamp and shown in the messages. A query string, which may hold a key, is named by a digest of it, so that
     * two authorities that differ only by it keep their own timestamps; a URL that cannot be read, by a digest of it.
     */
    public function getName(): string
    {
        if (null !== $this->name) {
            return $this->name;
        }

        $parts = parse_url($this->url);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return 'tsa#'.mb_substr(hash('sha256', $this->url), 0, 12);
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '')
            .(isset($parts['query']) ? '#'.mb_substr(hash('sha256', $parts['query']), 0, 12) : '');
    }

    public function timestamp(string $hash): Timestamp
    {
        if (1 !== preg_match('/^[0-9a-f]{64}$/D', $hash)) {
            throw new TimestampException('Only a hexadecimal SHA-256 can be timestamped.');
        }

        $nonce = random_bytes(8);
        $request = $this->requestFactory->createRequest('POST', $this->url)
            ->withHeader('Content-Type', 'application/timestamp-query')
            ->withHeader('Accept', 'application/timestamp-reply')
            ->withBody($this->streamFactory->createStream($this->request($hash, $nonce)))
        ;
        foreach ($this->headers as $header => $value) {
            $request = $request->withHeader($header, $value);
        }

        try {
            $response = $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $clientException) {
            // the message of a client names the URL: without its credentials, which the logs must not hold (nor the
            // exception of the client, then)
            $secrets = $this->secrets();
            $message = [] === $secrets ? $clientException->getMessage() : str_replace($secrets, '***', $clientException->getMessage());

            throw new TimestampException(\sprintf('The timestamp authority %s cannot be reached: %s', $this->getName(), $message), 0, [] === $secrets ? $clientException : null);
        }

        if (200 !== $response->getStatusCode()) {
            throw new TimestampException(\sprintf('The timestamp authority %s answered with HTTP status %d.', $this->getName(), $response->getStatusCode()));
        }

        try {
            $token = $this->token((string) $response->getBody());
            $parsed = TimestampToken::fromDer($token);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new TimestampException(\sprintf('The timestamp authority %s gave an unreadable answer: %s', $this->getName(), $invalidArgumentException->getMessage()), 0, $invalidArgumentException);
        }

        if (!$parsed->covers($hash) || $parsed->nonce !== bin2hex(mb_ltrim($nonce, "\0", '8bit'))) {
            throw new TimestampException(\sprintf('The timestamp authority %s answered with a token for another request.', $this->getName()));
        }

        // the policy asked for (a qualified one, say) is what the token is kept for: another one would never be asked
        // for again
        if (null !== $this->policy && $parsed->policy !== $this->policy) {
            throw new TimestampException(\sprintf('The timestamp authority %s answered under the policy %s, not under the policy %s asked for.', $this->getName(), $parsed->policy, $this->policy));
        }

        // a token whose signature is broken (on the way, or by the authority) would be kept as the timestamp of this
        // authority, and the checkpoint never timestamped by it again: refused, so that the next run asks again
        $timestamp = new Timestamp(Timestamp::RFC3161, $this->getName(), base64_encode($token));
        if (\extension_loaded('openssl') && TimestampStatus::Invalid === new TimestampVerifier()->verify($timestamp, $hash)) {
            throw new TimestampException(\sprintf('The timestamp authority %s answered with a token whose signature is invalid.', $this->getName()));
        }

        return $timestamp;
    }

    /**
     * The credentials of the URL (password, user, query string), the longest first.
     *
     * @return list<string>
     */
    private function secrets(): array
    {
        $parts = parse_url($this->url);
        if (!\is_array($parts)) {
            return [];
        }

        $secrets = [];
        foreach (['query', 'pass', 'user'] as $part) {
            if (isset($parts[$part]) && '' !== $parts[$part]) {
                $secrets[] = $parts[$part];
                $secrets[] = rawurldecode($parts[$part]);
            }
        }

        usort($secrets, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $secrets;
    }

    /**
     * TimeStampReq ::= SEQUENCE { version 1, messageImprint, reqPolicy?, nonce, certReq TRUE }.
     *
     * @throws TimestampException when the policy is not an object identifier
     */
    private function request(string $hash, string $nonce): string
    {
        try {
            $policy = null === $this->policy ? '' : Der::oid($this->policy);
            $algorithm = Der::sequence(Der::oid(TimestampToken::OID_SHA256), Der::null());
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new TimestampException(\sprintf('Invalid timestamp policy: %s', $invalidArgumentException->getMessage()), 0, $invalidArgumentException);
        }

        return Der::sequence(
            Der::integer("\1"),
            Der::sequence($algorithm, Der::octetString((string) hex2bin($hash))),
            $policy,
            Der::integer($nonce),
            Der::boolean(true),
        );
    }

    /**
     * The token of a TimeStampResp ::= SEQUENCE { status PKIStatusInfo, timeStampToken? }.
     *
     * @throws InvalidArgumentException when the answer cannot be read
     * @throws TimestampException       when the authority refused the request
     */
    private function token(string $response): string
    {
        [, $content] = Der::readOne($response, Der::SEQUENCE);
        $parts = Der::children($content);
        if ([] === $parts || Der::SEQUENCE !== $parts[0][0]) {
            throw new InvalidArgumentException('Missing status.');
        }

        $status = Der::children($parts[0][1]);
        if ([] === $status || Der::INTEGER !== $status[0][0]) {
            throw new InvalidArgumentException('Missing status.');
        }

        // 0 granted, 1 granted with modifications; anything else is a refusal
        $bytes = mb_ltrim($status[0][1], "\0", '8bit');
        $code = match (mb_strlen($bytes, '8bit')) {
            0 => 0,
            1 => \ord($bytes),
            default => -1,
        };
        if (0 !== $code && 1 !== $code) {
            throw new TimestampException(\sprintf('The timestamp authority %s refused the request (status %d).', $this->getName(), $code));
        }

        if (!isset($parts[1])) {
            throw new InvalidArgumentException('Missing time-stamp token.');
        }

        return $parts[1][2];
    }
}
