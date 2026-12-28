<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

enum OperationKind: string
{
    /** Creates again an object the action deleted, with its identifier. */
    case Create = 'create';

    /** Restores an object the action soft deleted. */
    case Restore = 'restore';

    /** Writes the values of the fields before the action. */
    case Update = 'update';

    /** Deletes an object the action created. */
    case Delete = 'delete';

    /** Links two objects again (many-to-many). */
    case Link = 'link';

    /** Removes a link between two objects (many-to-many). */
    case Unlink = 'unlink';
}
