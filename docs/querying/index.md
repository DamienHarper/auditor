---
description: "Querying audit log entries: the provider-agnostic AuditReaderInterface of the core (criteria, cursor pages) and the richer readers, queries and filters of each provider."
---

# Querying Audits

Each provider implements its own reader and filter system, adapted to its storage. On top of
them, the core defines a small **provider-agnostic read contract**, `AuditReaderInterface`, for
code that must work with any provider (such as an MCP server).

## The read contract (`AuditReaderInterface`)

```php
use DH\Auditor\Reader\AuditReaderInterface;
use DH\Auditor\Reader\EntryCriteria;

/** @var AuditReaderInterface $reader */
$reader->getReadableEntities();   // FQCNs of the audited entities the current user can read

$criteria = new EntryCriteria(
    entities: [Post::class],
    objectId: '42',
    types: ['update'],
    since: new \DateTimeImmutable('-7 days'),
);
$page = $reader->find($criteria, limit: 20);

foreach ($page->entries as $entry) { /* DH\Auditor\Model\Entry, most recent first */ }

if ($page->hasMore()) {
    $next = $reader->find($criteria, limit: 20, after: $page->nextCursor);
}
```

| `EntryCriteria` | Meaning |
|---|---|
| `entities` | FQCNs to read; `null` reads every entity the current user can read |
| `objectId` | One object; needs exactly one entity |
| `rootClass`, `rootId`, `rootPaths` | History of an audit root (`#[AuditRoot]`): the root and the entities indexed under it |
| `types` | Operations (`insert`, `update`, `remove`, `associate`, `dissociate`) |
| `blameIds` | Users who made the changes |
| `changedFields` | Fields changed by the entries (may need storage support) |
| `transactionId` | Entries of one transaction |
| `since` / `until` | Creation date, `since` inclusive, `until` exclusive |
| `origins` | Where the changes came from (`BlameOrigin` values: `http`, `console`, `messenger`, `agent`, `system`) |
| `anonymous` | Only the entries made without user |
| `impersonated`, `impersonatorId` | Only the entries made while a user impersonated another one, by anyone or by that impersonator |
| `fieldValues` | Entries that changed a field from or to a value: `new FieldValue('status', 'cancelled')`, `new FieldValue('total', 42, ValueSide::Old)` |
| `extraData` | Entries whose extra data hold these values, by key (`['route' => 'app_order', 'user.role' => 'admin']`) |

- Pages are read by cursor (`nextCursor`), most recent first. A page is extended past `limit`
  to keep its last transaction whole.
- The access rules of the provider apply: an entity named in `entities` that the current user
  cannot read throws `AccessDeniedException`; without `entities`, such entities are skipped.
- The criteria are checked when they are built: contradictory or empty values (an empty string, an
  object id with several entities, root paths with only the root class…) throw an
  `InvalidArgumentException`, and so does a `limit` lower than 1.
- Criteria on the content of the JSON columns (`changedFields`, impersonation, `fieldValues`,
  `extraData`) need a storage that supports JSON search. A `FieldValue` compares the raw value of a
  `#[DiffLabel]` field and the id of a to-one association, as text (`42` matches `42` and `"42"`; `true`
  also matches `1`, the raw value of a boolean column); a `#[Mask]` field only matches its masked value. A
  `FieldValue` cannot hold `NAN` nor `INF`, nor `null` (find the changes of a field with `changedFields`). An
  `extraData` key cannot be made of digits only nor hold double quotes, backslashes or brackets.
- `origins`, `anonymous`, impersonation, `fieldValues` and `extraData` require `damienharper/auditor` 5.2.
- Requires `damienharper/auditor` 5.1. The `Reader` of `auditor-doctrine-provider` implements it
  from its first release that requires auditor 5.1.

### Counting (`AuditStatisticsInterface`)

A reader that can count without reading every entry also implements `AuditStatisticsInterface`
(auditor 5.2), with the same criteria and access rules:

```php
use DH\Auditor\Reader\AuditStatisticsInterface;
use DH\Auditor\Reader\EntryCriteria;

if ($reader instanceof AuditStatisticsInterface) {
    $criteria = new EntryCriteria(entities: [Post::class], since: new \DateTimeImmutable('-30 days'));

    $count = $reader->count($criteria);
    $count->entries;                      // entries
    $count->actions;                      // actions (transactions), each counted once
    $count->entities[Post::class];        // ['entries' => …, 'actions' => …]

    $reader->countActionsByDay($criteria); // ['2026-12-01' => 4, '2026-12-03' => 1, …]
}
```

An action that wrote the entries of several entities counts once in `actions` and once for each of
these entities in `entities`. Days are those of the audit log timezone; an action whose entries span
midnight counts on each of its days.

### Integrity status (`IntegrityStatusReaderInterface`)

A reader whose provider chains audit tables ([Integrity](../concepts/integrity.md)) also implements
`IntegrityStatusReaderInterface` (auditor 5.3): what can be told of each chained table without verifying it, read
from the stored [verification records](../concepts/integrity.md#-verification-records) and checkpoints, with the same
access rules.

```php
use DH\Auditor\Integrity\IntegrityState;
use DH\Auditor\Reader\IntegrityStatusReaderInterface;

if ($reader instanceof IntegrityStatusReaderInterface) {
    foreach ($reader->getIntegrityStatuses() as $entity => $status) {   // readable entities with a chained table
        $status->state();                         // IntegrityState::Verified, Failed, NotVerified or Untrusted
        $status->lastVerification?->verifiedAt;   // start of the verification that tells the state (UTC)
        $status->lastRunAt;                       // start of the latest recorded one (later after a failure not cleared)
        $status->lastVerification?->violations;   // ['modified_entry' => 2, …]
        $status->lastSeal?->createdAt;            // date of the last seal
        $status->unsealedEntries;                 // entries written since
    }

    $status = $reader->getIntegrityStatus(Post::class); // null when the table of Post is not chained
    null !== $entry->id && $status?->isSealed($entry->id); // whether the entry is covered by the last seal
}
```

`IntegrityStatus::toArray()` gives the same without any hash, key or signature, for a page or an agent. The status
follows the last verification: it proves nothing by itself. It is the status of the whole table: a read scope does not
narrow it (the entries written since the last seal are those of every user), and a table whose status cannot be read
(a failed query) is left out of `getIntegrityStatuses()`.

## What providers typically offer

Providers that implement a reader expose at minimum:

- A **Reader** — factory for queries, pagination, cross-entity transaction lookups
- A **Query** builder — filters, ordering, limit/offset
- A set of **Filters** — narrow results by field value, date range, numeric range, JSON content, etc.

## DoctrineProvider

The **auditor-doctrine-provider** package ships a full Reader and filter system backed by
Doctrine DBAL.

→ **[Querying Audits (auditor-doctrine-provider)](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/querying)**

Highlights:

| Feature | Class |
|---------|-------|
| Reader factory + pagination | `Reader` |
| Query builder | `Query` |
| Exact value match | `SimpleFilter` |
| Date range | `DateRangeFilter` |
| Numeric range | `RangeFilter` |
| NULL check | `NullFilter` |
| JSON column content | `JsonFilter` |
| History of a root and its satellites | `Reader::createRootQuery()` |
| Last change of fields | `Reader::getLastChanges()` |

The core turns the entries a reader returns into actions and changes: see [Histories](../history.md).

## Other providers

Refer to your provider's own documentation for its querying capabilities.
