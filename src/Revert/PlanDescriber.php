<?php

declare(strict_types=1);

namespace DH\Auditor\Revert;

use DH\Auditor\Tests\Revert\PlanDescriberTest;

/**
 * The operations of a plan as lines of text, for the commands.
 *
 * @see PlanDescriberTest
 */
final readonly class PlanDescriber
{
    /**
     * @param int $maxLength of a value, cut beyond
     */
    public function __construct(private int $maxLength = 60) {}

    /**
     * What is done, to which object, and the values it changes.
     *
     * @return list<array{string, string, string}>
     */
    public function rows(RevertPlan $plan): array
    {
        return \array_map(fn (RevertOperation $operation): array => [
            $operation->kind->value,
            $this->object($operation),
            $this->changes($operation),
        ], $plan->operations);
    }

    private function object(RevertOperation $operation): string
    {
        $name = (string) $operation->object;

        return '' === $operation->label || $operation->label === $name ? $name : \sprintf('%s (%s)', $name, $this->cut($operation->label));
    }

    private function changes(RevertOperation $operation): string
    {
        if (null !== $operation->field) {
            return \sprintf('%s: %s', $operation->field, $operation->target);
        }

        $lines = [];
        foreach ($operation->values as $name => $value) {
            $lines[] = OperationKind::Create === $operation->kind
                ? \sprintf('%s: %s', $name, $this->value($value))
                : \sprintf('%s: %s => %s', $name, $this->value($operation->previous[$name] ?? null), $this->value($value));
        }

        return implode("\n", $lines);
    }

    private function value(mixed $value): string
    {
        return $this->cut(match (true) {
            null === $value => 'null',
            $value instanceof \Stringable => (string) $value,
            \is_string($value) => '"'.$value.'"',
            default => self::json($value),
        });
    }

    private static function json(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return false === $json ? '?' : $json;
    }

    private function cut(string $text): string
    {
        // on one line, without the control characters a terminal would act on
        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? $text;

        return mb_strimwidth($text, 0, $this->maxLength, '…', 'UTF-8');
    }
}
