<?php

declare(strict_types=1);

namespace DH\Auditor\Blame;

use DH\Auditor\Tests\Blame\BlameContextStackTest;

/**
 * Stack of the blame contexts currently in force: the top one is written in the `via` key of the `blame` JSON.
 *
 * Prefer run(), which pops the context even when the callback throws: a context left on the stack would be written
 * in the audit entries of the following flushes. Long-running processes (Messenger workers, FrankenPHP or RoadRunner
 * workers) must call reset() between two units of work.
 *
 * The contexts pushed in a fiber are only seen by that fiber: the tools an AI agent runs concurrently, one per fiber,
 * do not get the context of one another. A fiber that pushed none sees the contexts pushed outside of any fiber, not
 * those of the fiber that started it (PHP does not tell which one it is).
 *
 * @see BlameContextStackTest
 */
final class BlameContextStack
{
    /**
     * Contexts pushed outside of any fiber.
     *
     * @var list<BlameContext>
     */
    private array $contexts = [];

    /**
     * Contexts pushed in each fiber.
     *
     * @var null|\WeakMap<\Fiber<mixed, mixed, mixed, mixed>, list<BlameContext>>
     */
    private ?\WeakMap $fiberContexts = null;

    public function push(BlameContext $context): void
    {
        $fiber = \Fiber::getCurrent();
        $this->set($fiber, [...$this->get($fiber), $context]);
    }

    /**
     * Removes and returns the current context, or returns null when the stack is empty.
     */
    public function pop(): ?BlameContext
    {
        $fiber = $this->currentFiber();
        $contexts = $this->get($fiber);
        $context = array_pop($contexts);
        $this->set($fiber, $contexts);

        return $context;
    }

    /**
     * Pops the given context, and the contexts pushed after it and left on the stack: ends the context of a unit of work
     * told by two events (a command, a job, a tool). Returns false, and pops nothing, when it is no longer on the stack
     * (the stack was reset meanwhile).
     */
    public function popTo(BlameContext $context): bool
    {
        $fiber = $this->currentFiber();
        $contexts = $this->get($fiber);
        $key = array_search($context, $contexts, true);
        if (false === $key) {
            return false;
        }

        $this->set($fiber, \array_slice($contexts, 0, $key));

        return true;
    }

    /**
     * Returns the current context (the last pushed one), or null when the stack is empty.
     */
    public function current(): ?BlameContext
    {
        $contexts = $this->get($this->currentFiber());

        return [] === $contexts ? null : $contexts[array_key_last($contexts)];
    }

    /**
     * Runs the callback with the given context pushed on the stack, and pops it afterwards, even on failure.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function run(BlameContext $context, callable $callback): mixed
    {
        $fiber = \Fiber::getCurrent();
        $this->push($context);
        $depth = \count($this->get($fiber));

        try {
            return $callback();
        } finally {
            // contexts pushed and not popped by the callback are dropped together with this one
            $this->set($fiber, \array_slice($this->get($fiber), 0, $depth - 1));
        }
    }

    public function isEmpty(): bool
    {
        return !$this->current() instanceof BlameContext;
    }

    /**
     * Empties the stack, for every fiber.
     */
    public function reset(): void
    {
        $this->contexts = [];
        $this->fiberContexts = null;
    }

    /**
     * The running fiber when it pushed contexts, null (outside of any fiber) otherwise.
     *
     * @return null|\Fiber<mixed, mixed, mixed, mixed>
     */
    private function currentFiber(): ?\Fiber
    {
        $fiber = \Fiber::getCurrent();

        return [] === $this->get($fiber) ? null : $fiber;
    }

    /**
     * @param null|\Fiber<mixed, mixed, mixed, mixed> $fiber
     *
     * @return list<BlameContext>
     */
    private function get(?\Fiber $fiber): array
    {
        return $fiber instanceof \Fiber ? $this->fiberContexts[$fiber] ?? [] : $this->contexts;
    }

    /**
     * @param null|\Fiber<mixed, mixed, mixed, mixed> $fiber
     * @param list<BlameContext>                      $contexts
     */
    private function set(?\Fiber $fiber, array $contexts): void
    {
        if (!$fiber instanceof \Fiber) {
            $this->contexts = $contexts;

            return;
        }

        $this->fiberContexts ??= new \WeakMap();
        $this->fiberContexts[$fiber] = $contexts;
    }
}
