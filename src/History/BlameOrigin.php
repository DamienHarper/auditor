<?php

declare(strict_types=1);

namespace DH\Auditor\History;

use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Model\Entry;

/**
 * Where a change came from, derived from the blame of an audit entry.
 */
enum BlameOrigin: string
{
    /** A web request made by an authenticated user: the blame holds a firewall. */
    case Http = 'http';

    /** A console command: blame context of type "console". */
    case Console = 'console';

    /** A message handler: blame context of type "messenger". */
    case Messenger = 'messenger';

    /** A tool called by an AI agent: blame context of type "agent" (see BlameContext::agent()). */
    case Agent = 'agent';

    /** Anything else: no firewall and no console, messenger or agent context. */
    case System = 'system';

    public const string CONSOLE_CONTEXT = self::Console->value;

    public const string MESSENGER_CONTEXT = self::Messenger->value;

    public const string AGENT_CONTEXT = self::Agent->value;

    /**
     * The blame context wins over the firewall: a message handled on behalf of a user carries that user, but the
     * change was made by the worker. In the same way, an agent acts for the user of the request. A revert has the origin
     * of the context it ran in (see BlameContext::revert()).
     */
    public static function fromEntry(Entry $entry): self
    {
        $type = $entry->via['type'] ?? null;

        return match (BlameContext::REVERT === $type ? $entry->via['data']['origin'] ?? null : $type) {
            self::CONSOLE_CONTEXT => self::Console,
            self::MESSENGER_CONTEXT => self::Messenger,
            self::AGENT_CONTEXT => self::Agent,
            default => null !== $entry->userFirewall && '' !== $entry->userFirewall ? self::Http : self::System,
        };
    }
}
