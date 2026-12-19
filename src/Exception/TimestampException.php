<?php

declare(strict_types=1);

namespace DH\Auditor\Exception;

/**
 * Thrown when a timestamp authority cannot be reached, refuses the request or answers with a token that does not match
 * it. The checkpoint is left as it is: a later run can timestamp it.
 */
final class TimestampException extends \RuntimeException {}
