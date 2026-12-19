<?php

declare(strict_types=1);

namespace DH\Auditor\Integrity;

/**
 * A finding of the verification of a chained audit table.
 */
final readonly class Violation
{
    /**
     * @param null|int $entryId      id of the entry concerned, if any
     * @param null|int $checkpointId id of the checkpoint concerned, if any
     */
    public function __construct(
        public ViolationKind $kind,
        public string $message,
        public ?int $entryId = null,
        public ?int $checkpointId = null,
    ) {}

    /**
     * @return array{kind: string, message: string, entry_id: ?int, checkpoint_id: ?int}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'message' => $this->message,
            'entry_id' => $this->entryId,
            'checkpoint_id' => $this->checkpointId,
        ];
    }
}
