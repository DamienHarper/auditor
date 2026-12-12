<?php

declare(strict_types=1);

namespace DH\Auditor\Attribute;

/**
 * Restricts who can read the audit entries of an entity.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class Security
{
    /**
     * Scope of the roles allowed to read the entries (key of the roles, and scope given to the role checker).
     */
    public const string VIEW_SCOPE = 'view';

    /**
     * @param array<string> $view roles allowed to read the entries (any one of them is enough), checked by the role checker
     */
    public function __construct(
        public array $view
    ) {}
}
