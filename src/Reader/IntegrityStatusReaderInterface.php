<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\IntegrityStatus;

/**
 * State of the integrity of the chained audit tables, read from the stored verification records and checkpoints,
 * with the access rules of AuditReaderInterface. Nothing is verified: see IntegrityStatus. A status is the one of the
 * whole table: a read scope does not narrow it.
 *
 * A reader implements it next to AuditReaderInterface when its provider can chain audit tables (it returns no status
 * while none is chained). Code written for any provider checks it with instanceof.
 *
 * A reader that holds a key (the signing key, or verify keys) gives the signature status CheckpointSigner::verify()
 * finds, and never builds a status on an unsigned record nor on a seal whose signature does not verify: anyone who
 * can write to the database could write them.
 */
interface IntegrityStatusReaderInterface
{
    /**
     * The status of each entity the current user can read whose audit table is chained, by FQCN, sorted. A table whose
     * status cannot be read (a failed query) is left out, so that it does not hide the others.
     *
     * @return array<string, IntegrityStatus>
     */
    public function getIntegrityStatuses(): array;

    /**
     * The status of the audit table of $entity, null when it is not chained.
     *
     * @throws AccessDeniedException    when the current user cannot read the entity
     * @throws InvalidArgumentException when the entity is not audited, or its status cannot be read (its message may
     *                                  reach an agent: the error of the database belongs in the previous exception)
     */
    public function getIntegrityStatus(string $entity): ?IntegrityStatus;
}
