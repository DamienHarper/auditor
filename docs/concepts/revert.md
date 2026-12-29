---
description: "Revert a whole action from its audit entries: what a transaction created, changed, deleted and linked is put back together, after a plan that tells the conflicts with the changes made since."
---

# Reverting an action

A user deletes the wrong customer and its forty invoices go with it; an AI agent renames two hundred products. The
audit entries hold what was there before. Since auditor 5.4 they can be used to put it back: a **reverter** takes the
id of a transaction and reverts everything it wrote, all of it or nothing.

It is not a backup. It works from what the audit entries hold, on the objects that are audited, and it says so when that
is not enough.

## 🔁 What a revert does

| The action | The revert |
|---|---|
| changed fields | writes the values they had before |
| changed some keys of a JSON field | puts these keys back in the current document |
| created an object | deletes it |
| deleted an object | creates it again, with its identifier and its values |
| soft deleted an object | restores it |
| linked two objects (many-to-many) | removes the link |
| unlinked two objects | links them again |

- The unit is the **transaction**: the `transactionId` shared by the entries of one action. Several transactions can
  be reverted together, such as those of a whole [run of an AI agent](../configuration/blame-context.md#-ai-agents).
- The changes go through the ORM, in one database transaction: the listeners of the application run as for any other
  change. The values are written in the properties, without the setters nor the validation of the application.
- The revert is **audited as any other change**. Its entries carry a blame context of type `revert`, whose `data`
  holds the ids of the reverted transactions; the entries of the action stay as they are. A revert is an action too:
  it can be reverted. Its [origin](../history.md) is the one of the context it ran in (`data.origin`): a command, a
  message handler, or an AI agent, whose name and run are kept in `data` too.
- What happened outside of the database is not undone: an e-mail sent, a payment, a file deleted, a message
  dispatched by a listener.

## 🧭 The plan

`plan()` tells what the revert would do without writing anything, and what stands in the way:

```php
use DH\Auditor\Revert\ReverterInterface;

/** @var ReverterInterface $reverter */
$plan = $reverter->plan($entry->transactionId);

foreach ($plan->operations as $operation) {
    $operation->kind;       // OperationKind: Create, Restore, Update, Delete, Link, Unlink
    $operation->object;     // Reference: class and id
    $operation->values;     // values to write, by field
    $operation->previous;   // values they replace
}

foreach ($plan->obstacles as $obstacle) {
    $obstacle->kind;        // ObstacleKind: Conflict, ReferenceMissing…
    $obstacle->message;     // in English, for a log or a terminal
}

if ($plan->isExecutable()) {
    $reverter->revert($entry->transactionId, fingerprint: $plan->fingerprint());
}
```

`revert()` computes the plan again, with the rows locked, and throws a `RevertException` (whose `$plan` tells why) when
an obstacle appeared: nothing is written. A plan without operation (`isEmpty()`) means that everything is already as it
was before the action.

Time passes between the plan that a user reads and their confirmation. With the `fingerprint()` of the plan they saw,
`revert()` writes that plan or nothing: it throws the same exception, with the new plan, when it differs. Without it, a
strategy such as `Overwrite` applies to the changes made in between too.

## ⚔️ Conflicts

A value is put back when the current one is the one that the action wrote. When it was changed since, the revert would
lose that change: it is a **conflict**, and the strategy decides.

| `ConflictStrategy` | Effect |
|---|---|
| `Refuse` (default) | Nothing is reverted |
| `Skip` | What cannot be put back is left as it is, the rest of the action is reverted |
| `Overwrite` | The value from before the action is written over the change made since; the other obstacles still prevent the revert |

Changes made since on **other** fields of the same object, or on other keys of the same JSON object, are not conflicts.
An item added since to a JSON list from which the revert removes another one is a conflict: its place in the list
changes. An object that the action created and that
was changed since is one, whatever the field: deleting it would lose the change. So is an object that the action deleted,
that was put back since, then deleted again: the revert would undo a later deletion.

The date of the last update of an object is no conflict either, since every change moves it: a field written by the ORM
(`updated_at` of Eloquent, `Timestampable` of Gedmo, a Doctrine version), or a date that the application itself wrote at
the time of the action, within a minute. The revert leaves it as it is, or lets the ORM write it.

## 🚧 Obstacles

| `ObstacleKind` | Meaning | With `Skip` |
|---|---|---|
| `Conflict` | The value, or the created object, was changed since | left as it is |
| `ObjectMissing` | The changed object does not exist any more | left out |
| `Replaced` | The object that the action created was deleted since, and its identifier used again for another one | left as it is |
| `MaskedValue` | The entry holds a [masked](masking.md) value | left out |
| `UnreadableValue` | The value cannot be read from the entries: a binary field, a field that is not audited any more, a JSON document whose former content no entry tells | left out |
| `UnknownField` | The field or the relation does not exist any more | left out |
| `UnknownState` | The entries do not tell the values of the deleted object, or when it was put in the trash before that | left out |
| `ReferenceMissing` | An object that the value refers to does not exist any more | left out |
| `NotAudited` | A link to an object that is not audited | left out |
| `Unsupported` | An entry of an older format, a value that cannot be written, an object whose audit is disabled | left out, unless found by the provider |
| `MissingValue` | A deleted object needs a value that was never audited | prevents the revert |
| `Referenced` | Another object refers to the one to delete, or would be deleted with it | prevents the revert |
| `Altered` | An entry of a [chained](integrity.md) audit table was modified, or redacted, since it was written | prevents the revert |
| `Rejected` | The database (a unique value taken since) or a listener refused the changes, found by `revert()` | prevents the revert |

What is left out is in `$plan->notices`, and so are the ignored fields of an object created again: their values are not
in the audit entries, they come back empty. A notice of kind `UnknownState` also tells the nullable JSON fields that were
empty, when nothing tells whether they held `null` or an empty document: their audit entries write both the same way. An empty object or
list **inside** a JSON document that the action filled goes with its key, for the same reason.

> [!TIP]
> To create a deleted object again, the reverter reads the values in the `remove` entry when it holds them (the
> `full_snapshot_on_remove` option of the providers), and otherwise walks through the entries of the object. Turn the
> option on: an object whose creation is older than its audit entries can then be reverted too.

## 🔗 Reverts and integrity

A revert never breaks the [integrity](integrity.md) of the audit: it modifies and deletes no entry. What it writes is
audited by new entries, chained after the others, and the checkpoints stay valid.

The other way round, a revert writes what the audit entries hold in the data of the application: an entry falsified in
the database would be a way to change that data. In a chained audit table, each entry that the revert reads must
therefore give its hash. One that does not is an `Altered` obstacle, whatever the strategy; so is an entry redacted to
erase personal data, even with its `redaction` checkpoint: what was erased does not come back.

- **Without integrity, a falsified entry cannot be told from a genuine one.** The same goes for the entries written
  before integrity was enabled, until they are adopted. An entry without hash that was written after the first chained
  one is an `Altered` obstacle: it lost its hash.
- **While `audit:integrity:adopt` runs**, the entries it has not linked yet are taken for such entries: wait for its end
  before a revert.
- **Only the entries that the revert reads are checked**, each one alone. A hash takes no key: an entry modified and given
  the hash of its new content, one added by hand, or one that was deleted, is found by `audit:verify` only. Run it first
  when the audit itself is in doubt.

## 🚫 Limits

What a revert cannot do, whatever the provider:

- **Nothing outside of the database is undone**: e-mails, payments, files, calls to other services, messages already
  dispatched. The listeners of the application run again, for the changes of the revert.
- **What was not audited does not come back**: rows changed by a direct query or by the database itself
  (`ON DELETE CASCADE`), ignored, masked and binary fields, links lost with a deleted object. A field that is ignored
  today is not put back either, even when the entries of the action hold its former value.
- **A nullable JSON field that was emptied may come back `null` instead of `[]`**, or the other way round: some entries are
  the same for both. The plan has a notice when it cannot tell.
- **A deleted object must be known from its creation**, or its `remove` entry must hold its values
  (`full_snapshot_on_remove`). Entries removed by the retention are lost for the revert too. An object purged after it
  was put in the trash by an earlier action needs that snapshot as well.
- **An object that the action created, put in the trash since, stays there** as it is. Only its nullable references to the
  objects that the revert really deletes are emptied (an `update` in the plan).
- **An object is known by its class and its identifier only.** When an identifier was used again for another object, a
  creation is never undone (`Replaced`), but nothing tells that a change was made to the former object.
- **Two objects linked several times** (a join table without unique key): when there are more links than the action made,
  nothing tells which one to remove (`Unsupported`). Links that were removed together come back as one.
- **A deleted object whose `remove` entry does not hold its values** comes back with `null` in the nullable fields that
  no entry mentions: a field added to the class since, with a default value in the database, is one of them.
- **A value that the database transformed when it wrote it is taken for a value changed since**: the entry holds the one
  that the application gave. The decimals rounded to the scale of their column are recognized, not a text that was
  truncated, a number rounded to a single precision (`REAL`, `FLOAT`), nor what a trigger wrote: choose `Overwrite`.
- **What is not audited at the time of the revert is refused** (`Unsupported`): an object whose audit is disabled would be
  changed without a trace.
- **It is all or nothing for each action.** There is no way to choose the objects or the fields to revert; `Skip` only
  leaves out what cannot be put back.
- **The transactions reverted together belong to one entity manager, or one connection.** What an action wrote in several
  databases is several transactions.
- **The rules of the application are not checked**: no validation, no setter, no voter nor policy. The constraints of the
  database are.
- **An entry in the format of auditor 4 or before cannot be reverted.**
- **Two values that were exchanged between two objects cannot be put back** when they are unique in the database.
- **A date that the action set to the current time** (`approved_at`), and that was changed again since, is taken for a date
  of last update: it is left as it is, and the plan does not tell it.
- **`Rejected` and `Unsupported` obstacles have their reason in English**, from the database or the provider. The one
  of a listener is the message of its exception. A `Rejected` obstacle may name no object (`null`): the database does not
  always tell which one it refused.

The pages of the providers tell the limits of each: [Doctrine](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider/providers/doctrine/revert#-limits),
[Eloquent](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/revert#-limits).

## 🔐 Who may revert

A reverter reads the entries whatever the roles and the read scope of the current user: it needs all of an action to
revert it. Whoever calls it decides who may. The viewers of auditor-bundle and auditor-laravel leave the action off by
default, and only offer it to the users who hold a role of its own and may read every entry of the action.

## 🔌 Providers

`ReverterInterface` is optional: the Doctrine and Eloquent providers implement it. A provider of your own implements
`RevertStoreInterface` (the current state of the objects) and gives it to `RevertPlanner`, which computes the plan; it
then writes the operations.
