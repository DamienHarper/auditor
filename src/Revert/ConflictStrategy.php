<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * What to do with what cannot be put back as it was: a field changed since the action, a masked value….
 */
enum ConflictStrategy: string
{
    /** Nothing is reverted (default). */
    case Refuse = 'refuse';

    /** The rest of the action is reverted: what changed since then is left as it is. */
    case Skip = 'skip';

    /** What changed since then is lost: the values before the action are written over it. */
    case Overwrite = 'overwrite';
}
