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

- Pages are read by cursor (`nextCursor`), most recent first. A page is extended past `limit`
  to keep its last transaction whole.
- The access rules of the provider apply: an entity named in `entities` that the current user
  cannot read throws `AccessDeniedException`; without `entities`, such entities are skipped.
- The criteria are checked when they are built: contradictory or empty values (an empty string, an
  object id with several entities, root paths with only the root class…) throw an
  `InvalidArgumentException`, and so does a `limit` lower than 1.
- Requires `damienharper/auditor` 5.1. The `Reader` of `auditor-doctrine-provider` implements it
  from its first release that requires auditor 5.1.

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
