<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * Something the action changed that cannot be put back as it was.
 */
final readonly class Obstacle
{
    /**
     * @param null|Reference $object null when the whole action is concerned: nothing tells which of its objects the
     *                               database or a listener refused
     */
    public function __construct(
        public ObstacleKind $kind,
        public ?Reference $object,
        public string $message,
        public ?string $field = null,
    ) {}
}
