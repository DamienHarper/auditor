<?php

declare(strict_types=1);

namespace DH\Auditor\Event;

use DH\Auditor\Integrity\IntegrityReport;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched by the integrations after a scheduled verification of a chained audit table, valid or not, so that an
 * application can alert on a violation (a message, a ticket, a page).
 */
final class ChainVerifiedEvent extends Event
{
    public function __construct(public readonly IntegrityReport $report) {}
}
