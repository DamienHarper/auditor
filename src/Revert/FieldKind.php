<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

enum FieldKind: string
{
    case Value = 'value';

    /** A JSON column, whose changes may be recorded as a deep diff. */
    case Json = 'json';

    /** A to-one association: its values are references to an object. */
    case Association = 'association';

    /** A field that the ORM writes itself at each change (date of the last update, version): the revert leaves it to it. */
    case Automatic = 'automatic';

    /** A masked field: its values are not in the audit entries. */
    case Masked = 'masked';

    /** A field whose values the audit entries do not hold (binary). */
    case Unreadable = 'unreadable';
}
