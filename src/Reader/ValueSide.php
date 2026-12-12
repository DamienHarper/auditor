<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

/**
 * Which value of a change a FieldValue criterion compares with.
 */
enum ValueSide: string
{
    /** The value before the change. */
    case Old = 'old';

    /** The value after the change. */
    case New = 'new';
}
