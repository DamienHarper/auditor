<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

/**
 * Why something the action changed cannot be put back as it was.
 */
enum ObstacleKind: string
{
    /** The field, or the object, was changed since the action. */
    case Conflict = 'conflict';

    /** The object the action changed does not exist any more. */
    case ObjectMissing = 'object_missing';

    /** The object that the action created was deleted since, another one has its identifier. */
    case Replaced = 'replaced';

    /** The audit entry holds a masked value (#[Mask]). */
    case MaskedValue = 'masked_value';

    /** The audit entry does not hold the value itself (a binary field). */
    case UnreadableValue = 'unreadable_value';

    /** The field does not exist any more. */
    case UnknownField = 'unknown_field';

    /** The audit entries do not tell the state of the deleted object. */
    case UnknownState = 'unknown_state';

    /** A value the object needs was not audited (an ignored field…). */
    case MissingValue = 'missing_value';

    /** An object that the values refer to does not exist any more. */
    case ReferenceMissing = 'reference_missing';

    /** Another object, which the action did not create, refers to the object to delete. */
    case Referenced = 'referenced';

    /** The change was made to an object that is not audited. */
    case NotAudited = 'not_audited';

    /** An entry of a chained audit table no longer gives its hash: it was modified, or redacted, since it was written. */
    case Altered = 'altered';

    /** The database (a constraint), or a listener of the application, refused the changes. */
    case Rejected = 'rejected';

    /** What the entry tells cannot be reverted (an entry of an older format, a relation of an unknown kind…). */
    case Unsupported = 'unsupported';
}
