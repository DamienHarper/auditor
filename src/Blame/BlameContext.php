<?php

declare(strict_types=1);

namespace DH\Auditor\Blame;

use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Tests\Blame\BlameContextTest;
use DH\Auditor\User\UserInterface;

/**
 * Describes how a change was made (an import, a console command, a message handler, an AI agent, an API token…).
 *
 * Pushed on the BlameContextStack, it is written in the `via` key of the `blame` JSON of every audit entry
 * of the flushes run while it is the current context.
 *
 * @see BlameContextTest
 */
final readonly class BlameContext
{
    /** Type of the context of a revert. */
    public const string REVERT = 'revert';

    /**
     * @param string               $type  kind of context, such as "import", "console", "messenger" or "api_token"
     * @param null|string          $label human readable label, such as "Import batch #42"
     * @param array<string, mixed> $data  additional JSON encodable data
     * @param null|UserInterface   $user  user to blame instead of the one returned by the user provider
     */
    public function __construct(
        public string $type,
        public ?string $label = null,
        public array $data = [],
        public ?UserInterface $user = null,
    ) {
        if ('' === mb_trim($type)) {
            throw new \InvalidArgumentException('The type of a blame context cannot be empty.');
        }
    }

    /**
     * Context of the changes made by an AI agent, through one of its tools. The blamed user stays the person the agent
     * acts for: the one of the user provider, unless a user is given here or by the enclosing context.
     *
     * The arguments of the tool are not taken: they may hold personal data.
     *
     * @param string             $name   name of the agent
     * @param null|string        $tool   name of the tool the agent called
     * @param null|string        $call   identifier of the tool call
     * @param null|string        $run    identifier of what the agent was asked to do (its run, or its conversation): the
     *                                   changes of all its tool calls are found by it. The changes of an agent called
     *                                   by another one keep the run of the first one
     * @param null|self          $within context the agent runs in, usually BlameContextStack::current(): only the
     *                                   innermost context is written, so its user and its run are taken over
     * @param null|UserInterface $user   user the agent acts for
     */
    public static function agent(
        string $name,
        ?string $tool = null,
        ?string $call = null,
        ?string $run = null,
        ?self $within = null,
        ?UserInterface $user = null,
    ): self {
        $enclosingRun = BlameOrigin::AGENT_CONTEXT === $within?->type ? $within->data['run'] ?? null : null;

        return new self(
            BlameOrigin::AGENT_CONTEXT,
            $name,
            array_filter(
                ['tool' => $tool, 'call' => $call, 'run' => $enclosingRun ?? $run],
                static fn (mixed $value): bool => null !== $value && '' !== $value,
            ),
            $user ?? $within?->user,
        );
    }

    /**
     * Context of the changes that revert an action.
     *
     * @param list<string> $transactionIds the transactions reverted
     * @param null|self    $within         context the revert runs in, usually BlameContextStack::current(): its user is
     *                                     taken over, and its type is written as the "origin" of the revert, with the
     *                                     name and the run of an AI agent
     */
    public static function revert(array $transactionIds, ?self $within = null): self
    {
        $data = ['transactions' => $transactionIds];
        if (self::REVERT === $within?->type) {
            $data += $within->data;
        } elseif ($within instanceof self) {
            $data['origin'] = $within->type;
            if (BlameOrigin::AGENT_CONTEXT === $within->type) {
                $data += ['agent' => $within->label] + $within->data;
            }
        }

        return new self(self::REVERT, $transactionIds[0] ?? null, $data, $within?->user);
    }

    /**
     * Returns the value of the `via` key of the `blame` JSON: the type, then the label and data when set.
     *
     * @return array{type: string, label?: string, data?: array<string, mixed>}
     */
    public function toArray(): array
    {
        $via = ['type' => $this->type];

        if (null !== $this->label) {
            $via['label'] = $this->label;
        }

        if ([] !== $this->data) {
            $via['data'] = $this->data;
        }

        return $via;
    }
}
