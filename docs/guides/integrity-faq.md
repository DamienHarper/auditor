---
description: "Questions about audit integrity: an already audited database, enabling checkpoints later, keys and their rotation, post-quantum signatures, turning it off, a dedicated database, cost, RFC 3161 and qualified timestamps, backups, and what to do with a violation."
---

# Integrity FAQ

> **Short answers about [integrity](../concepts/integrity.md), with links to the details**

## 🚀 Getting started

### My audit tables already hold entries. Can I enable integrity?

Yes. The chain of a table starts with its first entry written after you enable it; the entries written before are
left out, and `audit:verify` counts them as a notice (`entries_before_activation`), not as a violation. To verify them
too, run `audit:integrity:adopt` before the first seal: it chains them in id order, then links the entries written
since. It freezes them as they are when it runs, so it cannot tell whether someone changed them before. See
[Adopting existing entries](../concepts/integrity.md#-adopting-existing-entries).

### Do I need the checkpoints from the start?

No. The chain works without a key: it detects an entry changed, deleted or inserted by hand. What it cannot detect
alone is a chain rewritten with its hashes recomputed, and that is what a signed checkpoint prevents, for every entry
it seals. You can add a signing key and a schedule later: the first seal covers the whole chain as it is then, so a
rewrite made before it goes unnoticed. The sooner you seal, the shorter that window.

### Can I adopt the old entries after the first seal?

No: the seals and the `prune` checkpoints name entries by their hash, which adoption would change. The old entries
then stay out of the chain, reported as a notice. Adopt right after enabling integrity, or with `--seal`: until the
first seal, someone who can write the database can rewrite the adopted entries with their hashes recomputed, as any
entry of the chain.

### What if the adoption is interrupted?

Run the command again: it goes on where it stopped, with the old entries the first run recorded. Meanwhile, no
checkpoint can be written (seals, prunes and redactions are refused: they would name hashes that the adoption is
changing), and `audit:verify` reports the old entries not chained yet as written before integrity was enabled, with
the `adoption_in_progress` notice: the old entries chained so far and the entries chained since the activation are
verified, each as a chain from the genesis. The run that goes on checks the old entries chained so far first. When it
cannot finish (the chain was changed meanwhile, the database refuses a write), abandon it (`audit:integrity:adopt --abandon`): the old entries it chained
are out of the chain again, as before the adoption.

### Which tables should I chain?

Those whose history is evidence: payments, invoices, access rights, consent, regulated records. Leave out the
high-volume tables nobody will ever have to prove (sessions, counters, activity feeds). See
[When to use it](../concepts/integrity.md#-when-to-use-it).

### What does it cost?

About 0.5 to 0.8 ms per database transaction that writes to a chained table on a database server (0.05 to 0.1 ms on
SQLite), whatever the number of entries, plus 10 to 50 µs per entry. Transactions that write to the same chained table
write their entries one after the other. The tables that are not chained cost nothing more.

## 🔑 Keys

### Where do I keep the signing key?

In a secret of the machine that seals: an environment variable, a vault, a Symfony secret. Never in the database
(someone who can rewrite the chain could then sign it) nor in the repository. The verify key is public.

### How do I change the signing key?

Generate a new pair, sign with the new key, and add the public key of the former one to the verify keys: the
checkpoints it signed stay valid. Nothing is signed again.

### What if the signing key leaked?

Its holder can sign checkpoints that look genuine, from the leak on. Rotate the key, seal at once with the new one, and
keep the former public key in the verify keys (otherwise its checkpoints fail as `unknown_key`). The checkpoints it
signed before the leak are proven by their [timestamps](../concepts/integrity.md#-timestamps) or their
[anchored copy](../concepts/integrity.md#-anchored-copy): this is what they are for.

### Is it post-quantum?

The chain is: SHA-256 is not threatened in practice. The Ed25519 signatures are not: a large quantum computer, which
does not exist today, could forge checkpoints. The algorithm is part of each signed checkpoint, so that a hybrid
signature (Ed25519 with ML-DSA) can be added once PHP provides ML-DSA, without changing the format; timestamps and
anchored copies keep their value meanwhile. See [Keys](../concepts/integrity.md#-keys).

## ⏰ Timestamps and copies

### Why timestamp the checkpoints, if they are signed?

A signature proves what the holder of the key stated, at the date of its clock. A timestamp authority proves that the
checkpoint existed at a date, the date of the timestamp, without trusting the application: a stolen key or a wrong
clock cannot backdate a timestamp. Checkpoints signed again with a stolen key have lost their timestamps
(`untimestamped_checkpoints`) or got new ones, dated from the rewrite (`late_timestamps` when the rewrite kept their
date, `misdated_checkpoints` when it dated them after their timestamps or before the checkpoints they follow):
notices that an authority down, or a wrong clock, also gives, so alert on them when they last. The checkpoints sealed
before an authority was configured are timestamped late too, once: that is the `timestamped_afterwards` notice, kept
apart so that it does not raise the alert. A rewrite that dates again every checkpoint from the first one it changes,
or that rewrites every checkpoint from the first one, leaves none of the others: against someone who holds the key and the
database, the [anchored copy](../concepts/integrity.md#-anchored-copy) is what proves the rewrite.

### Which timestamp authority should I use?

Any RFC 3161 authority protects against your own application: FreeTSA, or the free authority of a certificate vendor.
When the date must have legal weight in the EU, use a **qualified** authority (eIDAS, article 41: its date is presumed
accurate), listed on the [EU Trust List](https://eidas.ec.europa.eu/efda/tl-browser/); qualified authorities are paid
services. Two authorities keep the checkpoints provable when the certificate of one expires: its tokens are then the
`superseded_timestamps` notice, not a violation. The chain of a token is checked at the date of the verification, not
at the date of the token: an authority added before the certificate of the other expires timestamps the checkpoints
sealed before it, at the next run.

### What happens when the timestamp authority is down?

Nothing for the application: the authorities are called after each seal, outside any database transaction. The seal
is stored, the failure is reported, and the next run timestamps every checkpoint the authority has not timestamped
yet.

### Why keep a copy of the checkpoints outside the database?

Everything else is in the database: someone who can write to it can delete the last checkpoints and rewrite the
entries after the last one left. A copy on a write-once storage, or in a Git repository pushed elsewhere, shows what
was removed (`audit:verify --anchor`).

## 🛡️ Operations

### Can I turn integrity off?

Not quietly: the schema update refuses to turn `integrity` off for a chained table, whose new entries would be reported
as unchained. To stop chaining a table, seal it, keep a copy of its checkpoints and verification records, then drop
its `hash` and `previous_hash` columns, its row of the chain heads table and its verification records. The providers
document the steps.

### Can a chained table live in a dedicated database?

No: its chain is written in the transaction of the change, and a second database would commit the data and the chain
separately. Give the audit tables their own permissions in the application database, and copy the checkpoints
outside it. The tables that are not chained can be stored elsewhere. See
[Integrity and a dedicated storage](../concepts/integrity.md#integrity-and-a-dedicated-storage).

### Can an application with several databases chain its audit tables?

Yes, when each chained audit table is stored in the database of the entities it audits: each database then holds the
chain heads and the checkpoints of its own tables, and `audit:verify` and `audit:checkpoint` handle each table on its
connection; one signing key and one anchored copy can serve them all. Two databases cannot both have a chained audit
table of the same name (two `Author` entities with an `author` table, for instance): a chained table is named by its
name alone, so the schema update refuses it, and so do the integrity commands for that table, until one of them is
renamed (before turning integrity on). See
[Integrity and a dedicated storage](../concepts/integrity.md#integrity-and-a-dedicated-storage).

### Does the retention break the chain?

No: on a chained table, it removes the start of the chain only, and records a signed `prune` checkpoint that becomes
the new start.

### Does a GDPR erasure break the chain?

No, if it is recorded: rewrite the entry, then record a `redaction` checkpoint through the `IntegrityManager` of the
provider. `audit:verify` then counts the entry as redacted, and the chain is not recomputed.

### What happens when I restore a backup?

The entries and checkpoints written after the backup are gone. The chain of the restored database verifies, but the
anchored copy names checkpoints it lost (`anchor_mismatch`). Record the restore, keep the former copy as evidence of
what was lost, and start a new copy.

### Does integrity prove that nothing is missing?

No. It proves that the entries written were not changed, deleted or reordered afterwards. A change that was never
audited (raw SQL, auditing disabled, an entity not audited) leaves no entry to verify.

### Does it make my application compliant?

It covers the protection of the audit trail that most texts ask for; compliance also depends on your processes and
your hosting. See [Compliance](../compliance.md).

## ⚠️ Violations

### What should I do when `audit:verify` reports a violation?

1. **Do not repair it.** Do not recompute hashes, rewrite entries or delete checkpoints: the state of the table is
   the evidence, and auditor never repairs a chain. The scheduled seals can go on: they only add checkpoints.
2. **Keep a copy.** Dump the audit table, its checkpoints and the anchored copy, with the report
   (`audit:verify --format=json`), and restrict access to the database.
3. **Read the report.** Each violation names the table, the entry or the checkpoint, and its kind:
   - `modified_entry`: the content of an entry changed;
   - `broken_link`: entries were deleted, inserted or reordered;
   - `head_mismatch`: entries at the end of the chain were deleted;
   - `unchained_entry`: an entry was written around the chain (integrity off for a while, or by hand);
   - `checkpoint_mismatch`, `broken_checkpoint_chain`, `anchor_mismatch`: checkpoints were changed or deleted;
   - `anchor_unavailable`: the anchored copy cannot be read, or does not exist although the table has checkpoints (it
     was deleted, or never published): the table was verified without it;
   - `unverifiable`: the table could not be verified at all (a read failed): nothing is proven about it, run the
     verification again;
   - `invalid_signature`, `unknown_key`, `unsupported_algorithm`, `unsigned_checkpoint`: a checkpoint is not signed
     by a known key (or the verify keys are incomplete);
   - `invalid_timestamp`, `untrusted_timestamp`: a timestamp does not match (or cannot be read), or its certificate
     cannot be trusted (an expired certificate gives the latter, unless another authority timestamped the
     checkpoint);
   - `untimestamped_checkpoints` (a notice): checkpoints after the first timestamped one have none. Lasting past the
     next seal, they may have been signed again;
   - `late_timestamps` (a notice): checkpoints written after the first one timestamped on time were timestamped more
     than a day after their date. Without an outage of the authority at the time, they were signed again: compare with
     the anchored copy;
   - `timestamped_afterwards` (a notice): checkpoints written before the first one timestamped on time were timestamped
     late. Expected once an authority is configured on a table already sealed (or added once the certificate of
     another has expired); a count that grows, or that appears without such a change, is a rewrite of every
     checkpoint: compare with the anchored copy;
   - `misdated_checkpoints` (a notice): checkpoints are dated after their timestamp, or before the checkpoint they
     follow. Without a wrong clock on the host that sealed them, they were signed again with another date: compare
     with the anchored copy.
4. **Rule out the expected causes**: a restored backup, a missing verify key after a rotation, a manual fix or an
   erasure that was not recorded, integrity turned off then on again, an expired certificate of a timestamp authority.
   Each leaves a trace in your records; write it down.
5. **Otherwise, treat it as a security incident**: find who could write to the database at the time (database logs,
   access to the servers), and follow your incident process, including the notifications your obligations require
   (GDPR article 33 for a breach of personal data, for instance).
6. **Close it in writing.** Keep the report with the conclusion of the incident. The full verification keeps
   reporting the violation, as it should; `--from-last-seal` verifies what was written since the last seal, for the
   frequent runs.

## 🚀 Next Steps

- [Integrity in production](integrity-in-production.md): the rollout, step by step
- [Integrity](../concepts/integrity.md): how it works, what is and is not detected
- [Compliance](../compliance.md)
