<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\Timestamp\TimestampTokenTest;

/**
 * The content of an RFC 3161 time-stamp token: what the authority signed (the TSTInfo). Reading it checks nothing:
 * TimestampVerifier checks the signature.
 *
 * @see TimestampTokenTest
 */
final readonly class TimestampToken
{
    public const string OID_SHA256 = '2.16.840.1.101.3.4.2.1';

    private const string OID_SIGNED_DATA = '1.2.840.113549.1.7.2';

    private const string OID_TST_INFO = '1.2.840.113549.1.9.16.1.4';

    private const string OID_SIGNING_CERTIFICATE = '1.2.840.113549.1.9.16.2.12';

    private const string OID_SIGNING_CERTIFICATE_V2 = '1.2.840.113549.1.9.16.2.47';

    /**
     * The hash algorithms an ESSCertIDv2 can name, by object identifier (hash() names).
     */
    private const array HASH_ALGORITHMS = [
        '1.3.14.3.2.26' => 'sha1',
        self::OID_SHA256 => 'sha256',
        '2.16.840.1.101.3.4.2.2' => 'sha384',
        '2.16.840.1.101.3.4.2.3' => 'sha512',
    ];

    /**
     * @param string                      $der                the token: a CMS ContentInfo, DER encoded
     * @param string                      $tstInfo            the signed TSTInfo, DER encoded
     * @param string                      $policy             policy of the authority (object identifier)
     * @param string                      $hashAlgorithm      algorithm of the message imprint (object identifier)
     * @param string                      $hashedMessage      the message imprint (raw bytes)
     * @param string                      $serialNumber       serial number of the token, in hexadecimal
     * @param \DateTimeImmutable          $genTime            date of the token (UTC)
     * @param null|string                 $nonce              nonce of the request, in hexadecimal
     * @param list<string>                $certificates       the certificates the token carries (DER encoded): the signer, often
     *                                                        its chain
     * @param null|array{?string, string} $signingCertificate the certificate that signed the token, as its signed
     *                                                        signingCertificate(V2) attribute names it (RFC 3161 §
     *                                                        2.4.1, RFC 5035): the hash() name of the algorithm (null
     *                                                        when unknown) and the hash; null without the attribute
     */
    private function __construct(
        public string $der,
        public string $tstInfo,
        public string $policy,
        public string $hashAlgorithm,
        public string $hashedMessage,
        public string $serialNumber,
        public \DateTimeImmutable $genTime,
        public ?string $nonce,
        public array $certificates = [],
        public ?array $signingCertificate = null,
    ) {}

    /**
     * @throws InvalidArgumentException when $der is not a time-stamp token
     */
    public static function fromDer(string $der): self
    {
        // ContentInfo ::= SEQUENCE { contentType OID, content [0] EXPLICIT SignedData }
        [, $contentInfo] = Der::readOne($der, Der::SEQUENCE);
        $contentInfo = Der::children($contentInfo);
        if (2 !== \count($contentInfo) || Der::OID !== $contentInfo[0][0] || self::OID_SIGNED_DATA !== Der::decodeOid($contentInfo[0][1])) {
            throw new InvalidArgumentException('A time-stamp token must be a CMS SignedData.');
        }

        Der::expect($contentInfo[1][0], Der::context(0));
        [, $signedData] = Der::readOne($contentInfo[1][1], Der::SEQUENCE);

        // SignedData ::= SEQUENCE { version, digestAlgorithms SET, encapContentInfo SEQUENCE, certificates [0] IMPLICIT SET OPTIONAL, … }
        $signedData = Der::children($signedData);
        if (\count($signedData) < 3) {
            throw new InvalidArgumentException('Truncated CMS SignedData.');
        }

        $certificates = [];
        if (isset($signedData[3]) && Der::context(0) === $signedData[3][0]) {
            foreach (Der::children($signedData[3][1]) as [$tag, , $encoding]) {
                // a Certificate; the other choices (attribute certificates) are left out
                if (Der::SEQUENCE === $tag) {
                    $certificates[] = $encoding;
                }
            }
        }

        Der::expect($signedData[2][0], Der::SEQUENCE);
        $encapsulated = Der::children($signedData[2][1]);
        if (2 !== \count($encapsulated) || Der::OID !== $encapsulated[0][0] || self::OID_TST_INFO !== Der::decodeOid($encapsulated[0][1])) {
            throw new InvalidArgumentException('The content of a time-stamp token must be a TSTInfo.');
        }

        Der::expect($encapsulated[1][0], Der::context(0));
        [, $tstInfo] = Der::readOne($encapsulated[1][1], Der::OCTET_STRING);

        // signerInfos SET OF SignerInfo, the last element: the attributes of the first signer
        [$tag, $signerInfos] = $signedData[array_key_last($signedData)];
        Der::expect($tag, Der::SET);
        $signers = Der::children($signerInfos);
        if ([] === $signers) {
            throw new InvalidArgumentException('A time-stamp token must have a signer.');
        }

        Der::expect($signers[0][0], Der::SEQUENCE);

        return self::fromTstInfo($der, $tstInfo, $certificates, self::signingCertificate($signers[0][1]));
    }

    /**
     * Whether the token is about $hash, the hexadecimal SHA-256 of what was timestamped.
     */
    public function covers(string $hash): bool
    {
        return self::OID_SHA256 === $this->hashAlgorithm && 1 === preg_match('/^[0-9a-f]{64}$/D', $hash) && hash_equals($this->hashedMessage, (string) hex2bin($hash));
    }

    /**
     * The first ESSCertID(v2) of the signingCertificate(V2) attribute of a SignerInfo: the one of the signer.
     *
     * @return null|array{?string, string}
     *
     * @throws InvalidArgumentException
     */
    private static function signingCertificate(string $signerInfo): ?array
    {
        // SignerInfo ::= SEQUENCE { version, sid, digestAlgorithm, signedAttrs [0] IMPLICIT SET OF Attribute OPTIONAL, … }
        foreach (Der::children($signerInfo) as [$tag, $attributes]) {
            if (Der::context(0) !== $tag) {
                continue;
            }

            // Attribute ::= SEQUENCE { attrType OID, attrValues SET }
            foreach (Der::children($attributes) as [$attributeTag, $attribute]) {
                Der::expect($attributeTag, Der::SEQUENCE);
                $parts = Der::children($attribute);
                if (2 !== \count($parts) || Der::OID !== $parts[0][0] || Der::SET !== $parts[1][0]) {
                    throw new InvalidArgumentException('Invalid signed attribute.');
                }

                $type = Der::decodeOid($parts[0][1]);
                if (self::OID_SIGNING_CERTIFICATE !== $type && self::OID_SIGNING_CERTIFICATE_V2 !== $type) {
                    continue;
                }

                // SigningCertificate(V2) ::= SEQUENCE { certs SEQUENCE OF ESSCertID(v2), policies OPTIONAL }
                $value = Der::children($parts[1][1]);
                $certificates = 1 === \count($value) && Der::SEQUENCE === $value[0][0] ? Der::children($value[0][1]) : [];
                $certificates = [] !== $certificates && Der::SEQUENCE === $certificates[0][0] ? Der::children($certificates[0][1]) : [];
                $ids = [] !== $certificates && Der::SEQUENCE === $certificates[0][0] ? Der::children($certificates[0][1]) : [];
                if ([] === $ids) {
                    throw new InvalidArgumentException('Invalid signingCertificate attribute.');
                }

                // ESSCertID ::= SEQUENCE { certHash OCTET STRING (SHA-1), issuerSerial OPTIONAL }
                // ESSCertIDv2 ::= SEQUENCE { hashAlgorithm AlgorithmIdentifier DEFAULT sha256, certHash, issuerSerial OPTIONAL }
                $algorithm = self::OID_SIGNING_CERTIFICATE === $type ? 'sha1' : 'sha256';
                if (self::OID_SIGNING_CERTIFICATE_V2 === $type && Der::SEQUENCE === $ids[0][0]) {
                    $identifier = Der::children($ids[0][1]);
                    $algorithm = [] !== $identifier && Der::OID === $identifier[0][0] ? self::HASH_ALGORITHMS[Der::decodeOid($identifier[0][1])] ?? null : null;
                    array_shift($ids);
                }

                if ([] === $ids || Der::OCTET_STRING !== $ids[0][0]) {
                    throw new InvalidArgumentException('Invalid signingCertificate attribute.');
                }

                return [$algorithm, $ids[0][1]];
            }
        }

        return null;
    }

    /**
     * @param list<string>                $certificates
     * @param null|array{?string, string} $signingCertificate
     *
     * @throws InvalidArgumentException
     */
    private static function fromTstInfo(string $der, string $tstInfo, array $certificates, ?array $signingCertificate): self
    {
        // TSTInfo ::= SEQUENCE { version, policy, messageImprint, serialNumber, genTime, accuracy?, ordering?, nonce?, tsa [0]?, extensions [1]? }
        [, $content] = Der::readOne($tstInfo, Der::SEQUENCE);
        $fields = Der::children($content);
        if (\count($fields) < 5) {
            throw new InvalidArgumentException('Truncated TSTInfo.');
        }

        Der::expect($fields[0][0], Der::INTEGER);
        Der::expect($fields[1][0], Der::OID);
        Der::expect($fields[2][0], Der::SEQUENCE);
        Der::expect($fields[3][0], Der::INTEGER);
        Der::expect($fields[4][0], Der::GENERALIZED_TIME);

        $imprint = Der::children($fields[2][1]);
        if (2 !== \count($imprint) || Der::SEQUENCE !== $imprint[0][0] || Der::OCTET_STRING !== $imprint[1][0]) {
            throw new InvalidArgumentException('Invalid message imprint.');
        }

        $algorithm = Der::children($imprint[0][1]);
        if ([] === $algorithm || Der::OID !== $algorithm[0][0]) {
            throw new InvalidArgumentException('Invalid message imprint algorithm.');
        }

        $nonce = null;
        foreach (\array_slice($fields, 5) as [$tag, $value]) {
            if (Der::INTEGER === $tag) {
                $nonce = bin2hex(mb_ltrim($value, "\0", '8bit'));
            }
        }

        return new self(
            $der,
            $tstInfo,
            Der::decodeOid($fields[1][1]),
            Der::decodeOid($algorithm[0][1]),
            $imprint[1][1],
            bin2hex(mb_ltrim($fields[3][1], "\0", '8bit')),
            self::date($fields[4][1]),
            $nonce,
            $certificates,
            $signingCertificate,
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function date(string $value): \DateTimeImmutable
    {
        // YYYYMMDDHHMMSS[.f+]Z (RFC 3161 § 2.4.2: always UTC, no trailing zero in the fraction)
        if (1 !== preg_match('/^(\d{14})(?:\.(\d{1,6})\d*)?Z$/D', $value, $matches)) {
            throw new InvalidArgumentException(\sprintf('Invalid time-stamp date "%s".', $value));
        }

        $date = \DateTimeImmutable::createFromFormat('!YmdHis.u', $matches[1].'.'.mb_str_pad($matches[2] ?? '', 6, '0'), new \DateTimeZone('UTC'));
        if (!$date instanceof \DateTimeImmutable) {
            throw new InvalidArgumentException(\sprintf('Invalid time-stamp date "%s".', $value));
        }

        return $date;
    }
}
