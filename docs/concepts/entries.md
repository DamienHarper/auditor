---
description: "What an audit entry records: the operation, the object, the transaction, the diffs envelope of schema v2, the blame and the extra data, and how Entry reads them back."
---

# Audit entries

An **audit entry** is one row of an audit table: one change of one audited object (a Doctrine entity, an Eloquent
model). Providers write the entries in the same database transaction as the change, and read them back as
`DH\Auditor\Model\Entry` objects. This page describes what an entry holds, whatever the provider.

## 🧩 One table per audited class

Each audited class has its own audit table, named after its table: `post` is audited in `post_audit` (the prefix
and suffix are options of the provider). A provider can write the audit tables to another database than the
audited one (storage services and a storage mapper).

Every entry has:

| Column | Entry property | What it holds |
|---|---|---|
| `id` | `$entry->id` | Auto-increment key of the row |
| `schema_version` | `$entry->schemaVersion` | Format of the row: `2` for the current format, `1` for rows written before auditor 5 |
| `type` | `$entry->type` | The operation: `insert`, `update`, `remove`, `associate` or `dissociate` (a plain string, see `TransactionType`) |
| `object_id` | `$entry->objectId` | Identifier of the audited object, as a string |
| `discriminator` | `$entry->discriminator` | Class of the object in a single-table inheritance hierarchy, `null` otherwise |
| `transaction_id` | `$entry->transactionId` | ULID shared by every entry written by one transaction, across tables |
| `diffs` | `getDiffs()`, `getDiffSource()`, `getDiffTarget()` | What changed (see below) |
| `extra_data` | `$entry->extraData` | Data the application attached to the entry, already decoded (see [Extra data](../extra-data.md)) |
| `blame_id`, `blame` | `$entry->userId`, `$entry->blame` | Who made the change, from where (see below) |
| `created_at` | `$entry->createdAt` | When, in the timezone of the configuration (UTC by default) |

## 🔄 Operations

| `type` | Written when | Diffs |
|---|---|---|
| `insert` | An object is created | Every audited field that has a value, with `old` set to `null` |
| `update` | An object is changed | The changed fields, with their `old` and `new` values |
| `remove` | An object is deleted | Empty, or every audited field with its `old` value when the provider takes a full snapshot on removal |
| `associate` | An object is added to a many-to-many relation | The two objects of the relation |
| `dissociate` | An object is removed from a many-to-many relation | The two objects of the relation |

Compare `$entry->type` with a string or a constant of `TransactionType`, not with an enum case:

```php
use DH\Auditor\Model\TransactionType;

if (TransactionType::UPDATE === $entry->type) {
    // ...
}
```

## 📝 The diffs envelope

In schema v2, the `diffs` column holds a JSON envelope. `source` describes the object at the time of the change
(identifier, class, label, table); `changes` holds an `old` / `new` pair per field:

```json
{
  "source":  { "id": "42", "class": "App\\Entity\\Post", "label": "Hello World", "table": "post" },
  "changes": {
    "title":   { "old": "Hello World", "new": "Hello auditor!" },
    "content": { "old": null, "new": "My first post." }
  }
}
```

`getDiffs()` returns `changes`; `getDiffSource()` returns `source`.

An `associate` or `dissociate` entry has no `changes`: it describes both ends of the relation, read with
`getDiffSource()` and `getDiffTarget()`.

```json
{
  "source": { "id": "1", "class": "App\\Entity\\Post", "label": "Post #1", "table": "post", "field": "tags" },
  "target": { "id": "5", "class": "App\\Entity\\Tag", "label": "php", "table": "tag", "field": "posts" },
  "is_owning_side": true,
  "join_table": "post__tag"
}
```

### JSON deep diffs

The change of a JSON field (a Doctrine `json` column, an Eloquent `array` or `json` cast) is recorded as a **deep
diff**: a tree that only holds the keys that changed, whose leaves are `{old}`, `{new}` or `{old, new}`. The
envelope lists those fields in `deep_diffs`:

```json
{
  "source": { "id": "7", "class": "App\\Entity\\User", "label": "ada", "table": "user" },
  "changes": {
    "settings": {
      "theme": { "old": "dark", "new": "light" },
      "tz": { "new": "UTC" }
    }
  },
  "deep_diffs": ["settings"]
}
```

```php
use DH\Auditor\Model\Entry;

foreach ($entry->getDiffs() as $field => $change) {
    if ($entry->isDeepDiff($field)) {
        // a tree: walk it, Entry::isDiffLeaf($node) tells the leaves from the branches
    } else {
        // ['old' => …, 'new' => …]
    }
}
```

### Snapshots

The snapshot commands of the providers record the objects that existed before auditing started as `insert`
entries flagged with `"snapshot": true`. `$entry->isSnapshot()` tells them from real creations.

### Direct queries

A provider can audit the `INSERT`, `UPDATE` and `DELETE` statements that change the audited entities without the ORM
telling it (DQL, DBAL, query builder, SQL): the
[Doctrine provider](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/direct-queries) and the
[Eloquent provider](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/direct-queries) do with their
`direct_queries` option. The statements they refuse and their limits are on these pages. Their `insert`, `update` and
`remove` entries are those the ORM would have given, flagged with `"direct": true` in the diffs envelope: `$entry->isDirect()`
tells them apart. Entries written before auditor 5.4, and by providers that do not audit such statements, are never
direct.

### Labels and masked values

A field configured with `#[DiffLabel]` is recorded as `{"value": …, "label": …}` instead of a bare value, so that
the history can show a readable value (a category name rather than its id). A field with `#[Mask]` is recorded
without its values: see [Masking sensitive fields](masking.md).

## 👤 The blame

`blame_id` holds the identifier of the user, `blame` the rest as JSON. `Entry` exposes each key:

| Key | Property | What it holds |
|---|---|---|
| `username` | `$entry->username` | Name of the user, from the user provider |
| `user_fqdn` | `$entry->userFqdn` | Class of the user |
| `user_firewall` | `$entry->userFirewall` | Firewall (Symfony) or guard (Laravel) of the request |
| `ip` | `$entry->ip` | Client IP address, from the security provider (anonymized if configured) |
| `impersonator` | `$entry->impersonator` | `{id, username, fqdn}` of the user who impersonated the blamed one, when relevant |
| `via` | `$entry->via` | `{type, label, data}` of the [blame context](../configuration/blame-context.md) the change was made in, when set |

`blame_id` is `null` when there is no user; `blame` is `null` only when nothing is known (no user, IP, firewall
nor blame context): an anonymous request still records its IP. auditor-bundle and auditor-laravel blame a console
command under its name. See
[User provider](../configuration/user-provider.md) and [Security provider](../configuration/security-provider.md)
for where the values come from.

## 🗂️ Transactions

All the entries written by one database transaction share one `transaction_id` (a ULID), whatever their table. It is
what groups the changes of one action: the viewers show one action per transaction, and the
[`HistoryGrouper`](../history.md#-grouping-entries-into-actions) groups the entries of a history the same way.

## 🕰️ Legacy entries (schema v1)

Rows written before auditor 5 have `schema_version` `1`: a SHA-1 `transaction_hash`, four blame columns and a flat
diffs array with an `@source` key. `Entry::fromArray()` reads them into the same properties (`transactionId`,
`blame`, `getDiffs()`), so code written for v2 entries works on both. The providers migrate the tables to v2:
see the [upgrade guide](../upgrade/v5.md#schema-version-2-breaking-changes).

## Related

- [Masking sensitive fields](masking.md)
- [Histories](../history.md): roots, grouping and changes
- [API reference](../api/index.md#entry): every property and method of `Entry`
- [Querying audits](../querying/index.md)
