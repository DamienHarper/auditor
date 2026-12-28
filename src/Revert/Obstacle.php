<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * Something the action changed that cannot be put back as it was.
 */
final readonly class Obstacle
{
    public function __construct(
        public ObstacleKind $kind,
        public Reference $object,
        public string $message,
        public ?string $field = null,
    ) {}
}
