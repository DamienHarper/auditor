<?php

declare(strict_types=1);

namespace DH\Auditor\Event;

use DH\Auditor\Integrity\IntegrityReport;

/**
 * Dispatched by the integrations after a scheduled verification of a chained audit table, valid or not, so that an
 * application can alert on a violation (a message, a ticket, a page).
 *
 * It cannot be stopped: every listener hears it, so that one alert does not silence another.
 */
final readonly class ChainVerifiedEvent
{
    public function __construct(public IntegrityReport $report) {}
}
