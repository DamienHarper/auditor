---
description: Record how a change was made (an import, a console command, a Messenger message, an AI agent) with BlameContext and BlameContextStack, written in the via key of the blame.
---

# Blame Context

> **Record how a change was made, not only who made it**

The [user provider](user-provider.md) tells *who* made a change. A blame context tells *how*: an import,
a console command, a Messenger message, an API token, a cron job… It is written in the `via` key of the
`blame` JSON of every audit entry, next to the user.

```json
{
  "username": "alice",
  "user_fqdn": "App\\Entity\\User",
  "user_firewall": "main",
  "ip": "10.0.0.1",
  "via": { "type": "import", "label": "Import batch #42", "data": { "file": "products.csv" } }
}
```

No schema change is needed: `via` is one more key of the `blame` JSON column (schema v2).

## 🧩 The blame context

```php
use DH\Auditor\Blame\BlameContext;

new BlameContext(
    type: 'import',                    // required: kind of context
    label: 'Import batch #42',         // optional: human readable label
    data: ['file' => 'products.csv'],  // optional: JSON encodable data
    user: null,                        // optional: user to blame instead of the user provider's one
);
```

| Property | Written in `via` | Purpose |
|----------|------------------|---------|
| `type`   | ✅ always         | Kind of context, such as `import`, `console`, `messenger`, `api_token` |
| `label`  | ✅ when set       | What the viewer shows next to the type |
| `data`   | ✅ when not empty | Anything else worth keeping |
| `user`   | ❌                | Blamed instead of the user returned by the user provider (`blame_id`, `username`, `user_fqdn`, `impersonator`) |

The `user` lets a background process blame the person it acts for, such as the user who dispatched a message,
instead of the process itself. The IP address and firewall still come from the security provider.

## 🤖 AI agents

A change made by a tool that an AI agent called has two authors: the agent, and the person it acts for.
`BlameContext::agent()` (auditor 5.4) writes the first in `via` and leaves the second in the blame:

```php
use DH\Auditor\Blame\BlameContext;

$context = BlameContext::agent(
    name: 'support',
    tool: 'refund_order',        // optional: the tool the agent called
    call: 'call_8f2',            // optional: identifier of the tool call
    run: $conversationId,        // optional: identifier of what the agent was asked to do
    within: $stack->current(),   // optional: the context the agent runs in
);

$stack->run($context, fn () => $tool->refund($order));
```

```json
{
  "username": "julie",
  "via": { "type": "agent", "label": "support", "data": { "tool": "refund_order", "call": "call_8f2", "run": "0197…" } }
}
```

- `within` hands over what the innermost context would hide: the user of a message handled by a worker, and the `run`
  of the agent that called this one. All the changes started by one request to an agent share one `run`.
- The arguments of the tool are not written: they may hold personal data.
- `BlameOrigin::Agent` is the origin of these entries, and `$historyItem->agent` the name of the agent.

`auditor-bundle` pushes this context around the tools of Symfony AI, and `auditor-laravel` around those of Laravel AI.
For any other way in (your own MCP server, another agent library), push it yourself where the tool runs.

### Limits of the attribution

- **Only audited changes are attributed.** A tool that sends an `UPDATE` or a `DELETE` query of its own leaves no audit
  entry, so nothing tells it. What an agent read is not recorded either.
- **The context applies while the tool runs.** What a job or a message dispatched by the tool changes later is not
  attributed to the agent, nor is what the application writes after the tool returned.
- **The innermost context is the only one written.** Code that pushes its own context inside a tool (an import) hides the
  agent, unless it uses `BlameContext::agent()`.
- **An approval is not recorded.** The entry tells which agent called the tool, not whether the person approved it, nor
  what they asked for.
- **The name of the agent is what the application gives.** It does not come from the model, nor from a proof of
  identity: for an agent outside of your application, it is worth what your authentication is worth.
- **There is no filter by agent.** The `agent` origin filters the changes of all the agents together, in the readers,
  the viewers and the MCP server. The `JsonFilter` of the providers finds one agent from the code
  (`new JsonFilter('blame', 'via.label', 'support')`).
- **Past entries stay as they are.** A change made by an agent before this context was pushed is told as a web request,
  a command or a worker.

## 📚 The blame context stack

Contexts are pushed on a stack held by the auditor configuration; the audit entries get the **current** one
(the last pushed). Nested contexts are not chained: only the innermost is written.

```php
$stack = $auditor->getConfiguration()->getBlameContextStack();

$stack->run(new BlameContext('import', 'Import batch #42'), function () use ($entityManager): void {
    // ... create or update entities ...
    $entityManager->flush();
});
```

| Method | Description |
|--------|-------------|
| `run(BlameContext $context, callable $callback): mixed` | Pushes the context, runs the callback and pops the context, even if the callback throws |
| `push(BlameContext $context): void` | Pushes a context |
| `pop(): ?BlameContext` | Pops the current context |
| `popTo(BlameContext $context): bool` | Pops a context and the ones left on the stack after it; returns `false`, and pops nothing, when it is no longer there |
| `current(): ?BlameContext` | Returns the current context, or `null` |
| `isEmpty(): bool` | Whether no context is set |
| `reset(): void` | Empties the stack |

> [!TIP]
> Prefer `run()`: a context pushed and never popped (because of an exception) would be written in the audit
> entries of every following flush. In long-running processes (Messenger workers, FrankenPHP or RoadRunner
> workers), call `reset()` between two units of work. `auditor-bundle` does it for you.

Contexts pushed in a [fiber](https://www.php.net/fiber) are only seen by that fiber: tools that run concurrently, one per
fiber, do not get the context of one another. A fiber that pushed none sees the contexts pushed outside of any fiber.

The context is captured **when the entities are flushed**, not when the audit entries are written: a context
popped before the database transaction is committed still applies to the flushes made while it was current.

## 📖 Reading it back

```php
$entry->via;               // ['type' => 'import', 'label' => 'Import batch #42', 'data' => [...]] or null
$entry->blame['via'];      // same value, from the decoded blame
$entry->toArray()['blame_via']; // exports
```

Entries written without a blame context have no `via` key (`$entry->via` is `null`).
