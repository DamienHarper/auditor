<?php

declare(strict_types=1);

namespace DH\Auditor\Reader;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Tests\Reader\FieldValueTest;

/**
 * Criterion of EntryCriteria::$fieldValues: the entries that changed a field from or to a value.
 *
 * The value is compared with the value recorded in the diff as text, the way the storage writes JSON: 42 and "42"
 * match the number 42 and the string "42", true matches the boolean true and the number 1 (the raw value of a boolean
 * column), false the boolean false and 0. A field labelled with #[DiffLabel] is compared with its raw value, a to-one
 * association with the id of the object. A masked field (#[Mask]) only matches its masked value. A null value cannot
 * be searched: use EntryCriteria::$changedFields.
 *
 * @see FieldValueTest
 */
final readonly class FieldValue
{
    /**
     * @param string                $field name of the field (property) in the diff
     * @param bool|float|int|string $value value compared with
     * @param ValueSide             $side  the value before or after the change
     */
    public function __construct(
        public string $field,
        public bool|float|int|string $value,
        public ValueSide $side = ValueSide::New,
    ) {
        if ('' === $field) {
            throw new InvalidArgumentException('The field of a field value criterion cannot be empty.');
        }

        if (\is_float($value) && !is_finite($value)) {
            throw new InvalidArgumentException('The value of a field value criterion cannot be NAN nor INF.');
        }
    }
}
