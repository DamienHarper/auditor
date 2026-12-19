<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity\Timestamp;

use DH\Auditor\Exception\TimestampException;

/**
 * An authority outside the application that proves a checkpoint existed at a date (see Timestamp).
 *
 * Rfc3161TimestampAuthority asks an RFC 3161 time-stamping authority (TSA); an application can provide its own.
 */
interface TimestampAuthorityInterface
{
    /**
     * Name stored with each timestamp: a checkpoint is timestamped once per authority.
     */
    public function getName(): string;

    /**
     * Timestamps $hash, the hexadecimal SHA-256 of what is timestamped (Checkpoint::hash()).
     *
     * @throws TimestampException when no timestamp can be obtained
     */
    public function timestamp(string $hash): Timestamp;
}
