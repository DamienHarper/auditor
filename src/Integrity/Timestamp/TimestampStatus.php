<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Timestamp;

/**
 * Result of the verification of a timestamp.
 */
enum TimestampStatus: string
{
    /**
     * Signed by an authority whose certificate chains to a trusted certificate, for the timestamped checkpoint.
     */
    case Valid = 'valid';

    /**
     * Unreadable, about something else, or its signature is invalid: the timestamp or the checkpoint was modified.
     */
    case Invalid = 'invalid';

    /**
     * Correctly signed, by a certificate that does not chain to a trusted one or is not a time-stamping certificate.
     */
    case Untrusted = 'untrusted';

    /**
     * Correctly signed, but no trusted certificate is configured: the authority was not checked.
     */
    case Unverified = 'unverified';

    /**
     * A kind of proof this version cannot verify.
     */
    case UnsupportedType = 'unsupported_type';
}
