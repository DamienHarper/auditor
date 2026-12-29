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
  it can be reverted.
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
was changed since is one, whatever the field: deleting it would lose the change.

The date of the last update of an object is no conflict either, since every change moves it: a field written by the ORM
(`updated_at` of Eloquent, `Timestampable` of Gedmo, a Doctrine version), or a date that the application itself wrote at
the time of the action. The revert leaves it as it is, or lets the ORM write it.

## 🚧 Obstacles

| `ObstacleKind` | Meaning | With `Skip` |
|---|---|---|
| `Conflict` | The value, or the created object, was changed since | left as it is |
| `ObjectMissing` | The changed object does not exist any more | left out |
| `MaskedValue` | The entry holds a [masked](masking.md) value | left out |
| `UnreadableValue` | The entry does not hold the value (a binary field) | left out |
| `UnknownField` | The field or the relation does not exist any more | left out |
| `UnknownState` | The entries do not tell the values of the deleted object, or when it was put in the trash before that | left out |
| `ReferenceMissing` | An object that the value refers to does not exist any more | left out |
| `NotAudited` | A link to an object that is not audited | left out |
| `Unsupported` | An entry of an older format, a value that cannot be written | left out, unless found while writing |
| `MissingValue` | A deleted object needs a value that was never audited | prevents the revert |
| `Referenced` | Another object refers to the one to delete, or would be deleted with it | prevents the revert |
| `Rejected` | The database (a unique value taken since) or a listener refused the changes, found by `revert()` | prevents the revert |

What is left out is in `$plan->notices`, and so are the ignored fields of an object created again: their values are not
in the audit entries, they come back empty. A notice of kind `UnknownState` also tells the nullable JSON fields that come
back `null` when they may have held an empty document: their audit entries write both the same way. An empty object or
list **inside** a JSON document that the action filled goes with its key, for the same reason.

> [!TIP]
> To create a deleted object again, the reverter reads the values in the `remove` entry when it holds them (the
> `full_snapshot_on_remove` option of the providers), and otherwise walks through the entries of the object. Turn the
> option on: an object whose creation is older than its audit entries can then be reverted too.

## 🔐 Who may revert

A reverter reads the entries whatever the roles and the read scope of the current user: it needs all of an action to
revert it. Whoever calls it decides who may. The viewers of auditor-bundle and auditor-laravel leave the action off by
default, and only offer it to the users who hold a role of its own and may read every entry of the action.

## 🔌 Providers

`ReverterInterface` is optional: the Doctrine and Eloquent providers implement it. A provider of your own implements
`RevertStoreInterface` (the current state of the objects) and gives it to `RevertPlanner`, which computes the plan; it
then writes the operations.
