<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Timestamp;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Integrity\Timestamp\TimestampVerifierTest;

/**
 * Verifies the RFC 3161 timestamps of the checkpoints (ext-openssl): the token is about the checkpoint, its CMS
 * signature is valid, and the certificate that signed it is a time-stamping certificate that chains to one of the
 * trusted certificates (the root certificates of the authorities, PEM files).
 *
 * The certificate chain is checked at the date of the verification: once the certificate of an authority has expired,
 * its tokens are reported as untrusted. Timestamping a checkpoint with a second authority keeps it provable.
 *
 * @see TimestampVerifierTest
 */
final readonly class TimestampVerifier
{
    private const string EKU_TIME_STAMPING = 'Time Stamping';

    /**
     * @param list<string> $trustedCertificates   PEM files of the certificates trusted as roots
     * @param list<string> $untrustedCertificates PEM files of intermediate certificates missing from the tokens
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

        $directory = sys_get_temp_dir();
        $input = tempnam($directory, 'dh_tsr');
        $signer = tempnam($directory, 'dh_tsr');
        $content = tempnam($directory, 'dh_tsr');
        \assert(\is_string($input) && \is_string($signer) && \is_string($content));

        try {
            file_put_contents($input, $token->der);

            // the signature only: the purpose of a time-stamping certificate is not one CMS checks. The content it
            // covers must be the TSTInfo read above, so that a difference between the two parsers cannot make a token
            // cover a hash it did not sign (a defence: no token known to the tests reaches it)
            if (!openssl_cms_verify($input, OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY, $signer, [], null, $content, null, null, OPENSSL_ENCODING_DER)
                || file_get_contents($content) !== $token->tstInfo) {
                return TimestampStatus::Invalid;
            }

            if (!$this->canVerifyAuthorities()) {
                return TimestampStatus::Unverified;
            }

            return $this->isTrusted((string) file_get_contents($signer)) ? TimestampStatus::Valid : TimestampStatus::Untrusted;
        } finally {
            while (false !== openssl_error_string()) {
                // drop the errors of a failed verification, so that they do not show up in a later call
            }

            @unlink($input);
            @unlink($signer);
            @unlink($content);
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

    private function isTrusted(string $pem): bool
    {
        // the signer, as openssl_cms_verify() wrote it (the first certificate of the file)
        $certificate = @openssl_x509_read($pem);
        if (false === $certificate) {
            return false;
        }

        $parsed = openssl_x509_parse($certificate);
        $extensions = \is_array($parsed) && \is_array($parsed['extensions'] ?? null) ? $parsed['extensions'] : [];
        $extendedKeyUsage = \is_string($extensions['extendedKeyUsage'] ?? null) ? $extensions['extendedKeyUsage'] : '';
        if (!\in_array(self::EKU_TIME_STAMPING, array_map(mb_trim(...), explode(',', $extendedKeyUsage)), true)) {
            return false;
        }

        $untrusted = null;
        if ([] !== $this->untrustedCertificates) {
            $untrusted = tempnam(sys_get_temp_dir(), 'dh_tsr');
            \assert(\is_string($untrusted));
            file_put_contents($untrusted, implode("\n", array_map(static fn (string $file): string => (string) file_get_contents($file), $this->untrustedCertificates)));
        }

        try {
            return true === openssl_x509_checkpurpose($certificate, X509_PURPOSE_ANY, $this->trustedCertificates, $untrusted);
        } finally {
            if (null !== $untrusted) {
                @unlink($untrusted);
            }
        }
    }
}
