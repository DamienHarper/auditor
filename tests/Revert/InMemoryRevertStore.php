<?php

declare(strict_types=1);

namespace DH\Auditor\Tests\Revert;

use DH\Auditor\Model\Entry;
use DH\Auditor\Revert\Field;
use DH\Auditor\Revert\FieldKind;
use DH\Auditor\Revert\ObjectState;
use DH\Auditor\Revert\Reference;
use DH\Auditor\Revert\RevertStoreInterface;

/**
 * A store of posts, authors and tags.
 *
 * @internal
 */
final class InMemoryRevertStore implements RevertStoreInterface
{
    /** @var array<string, ObjectState> */
    public array $objects = [];

    /** @var list<Entry> */
    public array $entries = [];

    /** @var list<string> "Post#1.tags.Tag#2" */
    public array $links = [];

    public function load(Reference $object): ?ObjectState
    {
        return $this->objects[(string) $object] ?? null;
    }

    public function field(string $class, string $field): ?Field
    {
        return match ($field) {
            'title', 'status', 'date', 'deleted' => new Field(FieldKind::Value),
            'price' => new Field(FieldKind::Value, numeric: true),
            'amount' => new Field(FieldKind::Value, numeric: true, scale: 2),
            'state' => new Field(FieldKind::Value, false, hasDefault: true),
            'points' => new Field(FieldKind::Value, hasDefault: true),
            'updated' => new Field(FieldKind::Automatic),
            'meta' => new Field(FieldKind::Json),
            'options' => new Field(FieldKind::Json, false),
            'author' => new Field(FieldKind::Association),
            'owner' => new Field(FieldKind::Association, false),
            'secret' => new Field(FieldKind::Masked),
            'picture' => new Field(FieldKind::Unreadable),
            default => null,
        };
    }

    public function readValue(string $class, string $field, mixed $value): mixed
    {
        return 'author' === $field ? Reference::fromSummary($value) : $value;
    }

    public function instant(string $class, string $field, mixed $value): ?\DateTimeInterface
    {
        return 'date' === $field && \is_string($value) ? new \DateTimeImmutable($value) : null;
    }

    public function softDeleteField(string $class): ?string
    {
        return 'Post' === $class ? 'deleted' : null;
    }

    public function countLinks(Reference $object, string $field, Reference $target): ?int
    {
        return 'tags' === $field ? \count(array_keys($this->links, $object.'.'.$field.'.'.$target, true)) : null;
    }

    public function isAudited(string $class): bool
    {
        return 'Comment' !== $class;
    }

    public function history(Reference $object): iterable
    {
        foreach ($this->entries as $entry) {
            if ($entry->objectId === $object->id && ($entry->getDiffSource()['class'] ?? $entry->entity) === $object->class) {
                yield $entry;
            }
        }
    }
}
