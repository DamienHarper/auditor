<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\Timestamp\TimestampVerifierTest;

/**
 * Verifies the RFC 3161 timestamps of the checkpoints (ext-openssl): the token is about the checkpoint, its CMS
 * signature is valid, its signed signingCertificate(V2) attribute names the certificate that signed it, and that
 * certificate is a time-stamping one (extended key usage critical, time stamping only) that chains to one of the
 * trusted certificates (the root certificates of the authorities, PEM files).
 *
 * The chain is built with the certificates the token carries and the untrusted certificates configured (intermediate
 * certificates missing from the tokens, or the certificate of an authority that does not send it). It is checked at
 * the date of the verification: once the certificate of an authority has expired, its tokens are reported as
 * untrusted. Timestamping a checkpoint with a second authority keeps it provable.
 *
 * @see TimestampVerifierTest
 */
final readonly class TimestampVerifier
{
    /**
     * X509_PURPOSE_TIMESTAMP_SIGN of OpenSSL, which PHP does not define: an extended key usage marked critical whose
     * only usage is time stamping (RFC 3161 § 2.3), on top of the chain.
     */
    private const int PURPOSE_TIME_STAMP_SIGN = 9;

    /**
     * @param list<string> $trustedCertificates   PEM files of the certificates trusted as roots
     * @param list<string> $untrustedCertificates PEM files of certificates missing from the tokens (intermediate
     *                                            certificates, or the certificate of the authority)
     *
     * @throws \LogicException when ext-openssl is not installed
     */
    public function __construct(
        private array $trustedCertificates = [],
        private array $untrustedCertificates = [],
    ) {
        if (!\extension_loaded('openssl')) {
            throw new \LogicException('Verifying the timestamps of the integrity checkpoints requires the openssl PHP extension.');
        }
    }

    public function canVerifyAuthorities(): bool
    {
        return [] !== $this->trustedCertificates;
    }

    /**
     * @param string $hash the hexadecimal SHA-256 that was timestamped (Checkpoint::hash())
     *
     * @throws InvalidArgumentException when an untrusted certificate file cannot be read
     */
    public function verify(Timestamp $timestamp, string $hash): TimestampStatus
    {
        if (Timestamp::RFC3161 !== $timestamp->type) {
            return TimestampStatus::UnsupportedType;
        }

        $token = self::read($timestamp);
        if (!$token instanceof TimestampToken || !$token->covers($hash)) {
            return TimestampStatus::Invalid;
        }

        // the certificates the token carries (the signer, often its chain), then the configured ones: to find the
        // signer of a token that does not carry it, and to build the chain up to a trusted root
        $untrusted = $this->untrustedBundle($token);
        $directory = sys_get_temp_dir();
        $input = tempnam($directory, 'dh_tsr');
        $signer = tempnam($directory, 'dh_tsr');
        $content = tempnam($directory, 'dh_tsr');
        \assert(\is_string($input) && \is_string($signer) && \is_string($content));

        try {
            file_put_contents($input, $token->der);
            while (false !== openssl_error_string()) {
                // errors left by another use of OpenSSL: they would be read as those of this verification
            }

            // the signature only: the purpose of a time-stamping certificate is not one CMS checks. The content it
            // covers must be the TSTInfo read above, so that a difference between the two parsers cannot make a token
            // cover a hash it did not sign (a defence: no token known to the tests reaches it)
            if (!openssl_cms_verify($input, OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY, $signer, [], $untrusted, $content, null, null, OPENSSL_ENCODING_DER)) {
                // without the certificate of its signer, the token cannot be checked: that is no proof of a change
                if (self::signerIsMissing()) {
                    return $this->canVerifyAuthorities() ? TimestampStatus::Untrusted : TimestampStatus::Unverified;
                }

                return TimestampStatus::Invalid;
            }

            if (file_get_contents($content) !== $token->tstInfo) {
                return TimestampStatus::Invalid;
            }

            if (!$this->canVerifyAuthorities()) {
                return TimestampStatus::Unverified;
            }

            return $this->isTrusted((string) file_get_contents($signer), $untrusted, $token) ? TimestampStatus::Valid : TimestampStatus::Untrusted;
        } finally {
            while (false !== openssl_error_string()) {
                // drop the errors of a failed verification, so that they do not show up in a later call
            }

            @unlink($input);
            @unlink($signer);
            @unlink($content);
            if (null !== $untrusted) {
                @unlink($untrusted);
            }
        }
    }

    /**
     * The token of an RFC 3161 timestamp, null when it cannot be read.
     */
    public static function read(Timestamp $timestamp): ?TimestampToken
    {
        $der = base64_decode($timestamp->token, true);
        if (Timestamp::RFC3161 !== $timestamp->type || false === $der) {
            return null;
        }

        try {
            return TimestampToken::fromDer($der);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Whether the last CMS verification failed because the certificate of the signer was not found (OpenSSL error
     * "signer certificate not found"); reads the errors of OpenSSL, the caller drops the rest.
     */
    private static function signerIsMissing(): bool
    {
        while (false !== $error = openssl_error_string()) {
            if (str_contains(mb_strtolower($error), 'signer certificate not found')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A PEM file of the certificates of the token and of the configured untrusted certificates, null when there are
     * none.
     */
    private function untrustedBundle(TimestampToken $token): ?string
    {
        $pems = \array_map(static fn (string $der): string => "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n", $token->certificates);
        foreach ($this->untrustedCertificates as $file) {
            $pem = is_file($file) ? @file_get_contents($file) : false;
            if (false === $pem) {
                throw new InvalidArgumentException(\sprintf('The untrusted certificate file "%s" of the timestamp verifier cannot be read.', $file));
            }

            $pems[] = $pem;
        }

        if ([] === $pems) {
            return null;
        }

        $file = tempnam(sys_get_temp_dir(), 'dh_tsr');
        \assert(\is_string($file));
        file_put_contents($file, implode("\n", $pems));

        return $file;
    }

    private function isTrusted(string $pem, ?string $untrusted, TimestampToken $token): bool
    {
        // the signer, as openssl_cms_verify() wrote it (the first certificate of the file)
        $certificate = @openssl_x509_read($pem);
        if (false === $certificate) {
            return false;
        }

        // the signingCertificate(V2) attribute, covered by the signature, names the certificate of the authority
        // (RFC 3161 § 2.4.1): another certificate of the same key cannot stand for it (a certificate that cannot be
        // exported is named by no hash)
        openssl_x509_export($certificate, $exported);
        $der = \is_string($exported) ? (string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', $exported) ?? '', true) : '';
        [$algorithm, $hash] = $token->signingCertificate ?? [null, ''];
        if (null === $algorithm || !hash_equals($hash, hash($algorithm, $der, true))) {
            return false;
        }

        return true === openssl_x509_checkpurpose($certificate, self::PURPOSE_TIME_STAMP_SIGN, $this->trustedCertificates, $untrusted);
    }
}
