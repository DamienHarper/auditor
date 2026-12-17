<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

/**
 * Result of the verification of the signature of a checkpoint.
 */
enum SignatureStatus: string
{
    case Valid = 'valid';

    case Invalid = 'invalid';

    /**
     * Signed with a key that is not among the public keys of the verifier.
     */
    case UnknownKey = 'unknown_key';

    case Unsigned = 'unsigned';
}
