<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

/**
 * State of a chained audit table, as its last verification record tells it (see IntegrityStatus::state()).
 */
enum IntegrityState: string
{
    /**
     * The last verification found no violation.
     */
    case Verified = 'verified';

    /**
     * The last verification found violations.
     */
    case Failed = 'failed';

    /**
     * No verification was recorded.
     */
    case NotVerified = 'not_verified';

    /**
     * The signature of the last verification record is invalid, made with a key the reader does not know, or with an
     * algorithm it cannot check: the record was not written by the application, or was changed.
     */
    case Untrusted = 'untrusted';
}
