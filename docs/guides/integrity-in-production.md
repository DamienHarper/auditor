---
description: "Roll out audit integrity on a running application, step by step: choosing the tables, database settings and permissions, keys, adopting the existing entries, scheduled seals, timestamps, an anchored copy, scheduled verification, key rotation and incident response."
---

# Integrity in production

> **From an audited application to audit tables you can prove untouched, one step at a time**

This guide puts [integrity](../concepts/integrity.md) in place on an application that already writes audit entries.
Each step adds a layer and can wait: the chain works without the others, and nothing written is changed by adding one
later. The commands are those of auditor-bundle (`bin/console`) and auditor-laravel (`php artisan`); each integration
documents its configuration keys.

## 🎯 1. Choose the tables

Chain the tables whose history is evidence (money, access rights, consent, regulated records), not every audited
table: each chained table costs a lock and two statements per database transaction that writes to it, and its
writers wait for one another. See [When to use it](../concepts/integrity.md#-when-to-use-it).

Entities that share an audit table (single table inheritance) share its chain: enable integrity on all of them, or on
none.

## 🗄️ 2. Prepare the database

- **Platform**: MySQL, MariaDB, PostgreSQL or SQLite.
- **Isolation level**: `READ COMMITTED` on PostgreSQL, and on MariaDB 11.6 and later (or
  `innodb_snapshot_isolation=OFF`). MySQL works at any level.
- **Storage**: a chained audit table lives in the database of its entity, not in a dedicated one (see
  [Integrity and a dedicated storage](../concepts/integrity.md#integrity-and-a-dedicated-storage)).
- **Permissions**: the application role needs `INSERT` and `SELECT` on the audit tables, `DELETE` for the retention,
  and `UPDATE` on the table of the chain heads only. Give `UPDATE` on the audit tables to the role that runs the
  adoption (step 5) and the erasures, not to the application.
- **Clock**: synchronize the servers with NTP and keep auditor's `timezone` option on `UTC` (its default). The dates
  of the entries are those of the application server: the timestamps of step 7 prove the dates of the checkpoints,
  not the clock.

## 🔑 3. Generate the keys

```bash
bin/console audit:integrity:keygen     # or: php artisan audit:integrity:keygen
```

The command prints a key pair and stores nothing.

- The **signing key** is a secret of the machine that seals (an environment variable, a secrets vault, a Symfony
  secret). Never put it in the database, in the repository or in a literal configuration value.
- The **verify key** is public: give it to whoever checks the tables (the verification job, an auditor, a second
  team).

Signing needs `ext-sodium`. Without a signing key, the chain still detects changes made by hand; with one, rewriting
the chain entirely is detected too.

## 🔗 4. Enable integrity on the entities

Turn `integrity` on for each chosen entity (`#[Auditable(integrity: true)]`, or the entity options of the
integration), set the signing key, then add the columns and tables:

```bash
bin/console audit:schema:update --force     # or: php artisan audit:schema:update --force
```

From then on, each new entry of these tables is chained in the transaction that writes it. The entries written before
are out of the chain: `audit:verify` counts them as a notice (`entries_before_activation`).

## 📥 5. Adopt the existing entries (optional)

To verify the whole table, chain the old entries too, **before the first seal** (adoption is refused once a table has
a checkpoint):

```bash
bin/console audit:integrity:adopt --dry-run    # how many entries each table would chain
bin/console audit:integrity:adopt --seal       # chain them, then seal right away
```

Adoption freezes the old entries as they are when it runs: it proves that they do not change afterwards, not that
nobody changed them before. If that matters, keep a copy of the database taken before the adoption, and say so in
your records. It runs by batches while the application writes, and links the entries chained since step 4 last,
with the head of each table locked for a moment. Until it is finished, the scheduled seals are refused (a
verification reports the `adoption_in_progress` notice): adopt before scheduling them, and run the command again if it
was interrupted. A table still holding entries of an old schema (Doctrine provider 1.x)
is refused: migrate them first (`audit:schema:migrate --force --convert-all`). See
[Adopting existing entries](../concepts/integrity.md#-adopting-existing-entries).

## ✍️ 6. Seal on a schedule

A seal is a signed checkpoint of the end of each chain. Until the first one, someone who can write to the database
can rewrite a chain with its hashes; after it, only what was written since the last seal is exposed. Schedule
`audit:checkpoint` often: every 5 to 10 minutes is a good default, and the window you accept is the interval.

Both integrations schedule it (`integrity.checkpoint.schedule`); otherwise run `audit:checkpoint` from cron. A table
that cannot be sealed is reported, and the command exits with a non-zero code: alert on it.

## ⏰ 7. Timestamp the checkpoints

A signature proves what the holder of the key stated, at the date of its clock. An RFC 3161 timestamp authority (TSA)
proves that each checkpoint existed at a date, the date of the timestamp, independently of the application: neither a
stolen key nor a wrong clock can backdate a timestamp (checkpoints signed again lose their timestamps or get later
ones: alert on the `untimestamped_checkpoints`, `late_timestamps` and `misdated_checkpoints` notices when they outlast
your seal schedule, and on a `timestamped_afterwards` notice that appears or grows once the authorities are in place
(the checkpoints sealed before them give it for good), and
keep an [anchored copy](../concepts/integrity.md#-anchored-copy), which proves such a rewrite).

- For a proof against your own application, any RFC 3161 authority works (FreeTSA, the authorities of certificate
  vendors).
- For a date with legal weight in the EU, use a **qualified** authority, listed on the
  [EU Trust List](https://eidas.ec.europa.eu/efda/tl-browser/) (eIDAS, article 41: presumption of
  accuracy of the date).
- Configure the root certificates of the authorities, so that `audit:verify` checks their tokens; list two
  authorities if the checkpoints must stay provable after the certificate of one expires.

The authorities are called after each seal, outside any database transaction: one that is down never blocks the
application, and the next run timestamps what it missed. See [Timestamps](../concepts/integrity.md#-timestamps).

## 📌 8. Keep a copy of the checkpoints elsewhere

Someone who can write to the database can delete the last checkpoints, then rewrite the entries after the last one
left. A copy of the checkpoints where they cannot write finds it: an append-only file on a write-once volume (WORM, an
S3 bucket with Object Lock), a Git repository pushed elsewhere, or any `CheckpointPublisherInterface`. Verify against
it:

```bash
bin/console audit:verify --anchor=/mnt/worm/audit-checkpoints.ndjson
```

Create the file once, empty (`touch`), when you set the copy up: a checkpoint is never appended to a file that does
not exist, so that a copy that was deleted fails the next publication instead of being started again. The next
scheduled seal appends the checkpoints of the tables sealed before; until the file exists, the verification reports
`anchor_unavailable` for them.

The copy holds checkpoints, not entries. To keep the entries themselves outside the application (a SIEM, a log
collector), listen to `LifecycleEvent` or run `audit:export` on a schedule. See
[Anchored copy](../concepts/integrity.md#-anchored-copy).

### An S3 bucket with Object Lock

S3 objects cannot be appended to: publish one object per checkpoint, in a bucket created with Object Lock, a default
retention in `COMPLIANCE` mode (nobody, the account root included, can delete an object or shorten its retention
before it ends) as long as the audit entries are kept, and a bucket policy that refuses a `PutObject` without
`If-None-Match` (the `s3:if-none-match` condition key), so that an object is never overwritten. The application only
needs `s3:PutObject` on the prefix. A publisher, with `aws/aws-sdk-php`:

```php
use Aws\S3\S3Client;
use DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface;
use DH\Auditor\Integrity\Checkpoint;

final readonly class S3CheckpointPublisher implements CheckpointPublisherInterface
{
    public function __construct(private S3Client $s3, private string $bucket, private string $prefix = 'audit-checkpoints/') {}

    public function publish(Checkpoint $checkpoint): void
    {
        $this->s3->putObject([
            'Bucket' => $this->bucket,
            // a folder per table (the ids are those of the checkpoint table of its storage), ids padded: the keys
            // list in the order the checkpoints were written
            'Key' => $this->prefix.mb_strtolower($checkpoint->auditTable).'/'.str_pad((string) $checkpoint->id, 20, '0', STR_PAD_LEFT).'.ndjson',
            // the line NdjsonCheckpointLog writes
            'Body' => json_encode(['id' => $checkpoint->id, ...$checkpoint->toRow()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n",
            'ContentType' => 'application/x-ndjson',
            'IfNoneMatch' => '*',
            // Object Lock needs a checksum of the body
            'ChecksumAlgorithm' => 'SHA256',
        ]);
    }
}
```

Register it in the `anchor.publishers` of the integration. To verify, rebuild the file from the bucket, on the
machine that verifies, and check that no key has a second version (with Object Lock, versioning is on: an overwrite
that went through despite the policy leaves its former version, locked):

```bash
aws s3 cp s3://my-audit-bucket/audit-checkpoints/ ./checkpoints/ --recursive
cat ./checkpoints/*/*.ndjson > audit-checkpoints.ndjson
aws s3api list-object-versions --bucket my-audit-bucket --prefix audit-checkpoints/ \
  --query 'Versions[?IsLatest==`false`].Key'      # must be empty
bin/console audit:verify --anchor=audit-checkpoints.ndjson
```

A publication that failed (the bucket out of reach) makes the seal fail after the checkpoint is stored: the
checkpoint is then missing from the bucket, reported as `unanchored_checkpoints` by the verification; publish it again
by hand (`IntegrityManager::getCheckpoints()`, then `publish()`), the scheduled seal catches up only with a file.

## 🩺 9. Verify on a schedule, and alert

A chain nobody verifies proves nothing until someone looks. Schedule the verification (`integrity.verify.schedule` in
both integrations, or `audit:verify` from cron, which exits with a non-zero code on a violation) and route the result
to someone:

- the integrations dispatch a `ChainVerifiedEvent` per table, to turn into a message, a ticket or a page;
- `--from-last-seal` verifies only the entries written since the last seal, for a frequent run; verify everything,
  from the start, at least once a day or once a week;
- `--format=json` gives a report for monitoring tools;
- each run is recorded in `audit_verification` (signed with the signing key; `--no-record` to skip it): the history of
  the verifications, which the viewers and the MCP server show as the integrity status of each table. See
  [Verification records](../concepts/integrity.md#-verification-records).

Verification only reads, by pages, and can run while the application writes. Run it with the verify keys and the
anchored copy, ideally from another machine than the one that seals: such a host, without the signing key, cannot
record its runs, so it runs `audit:verify --no-record`, and the recorded verification (the one the viewers show) runs
where the signing key is.

## 🔄 10. Rotate the signing key

Generate a new pair, sign with the new key, and add the public key of the former one to the verify keys: the
checkpoints it signed stay valid. Rotate on a schedule (once a year, for instance), when someone who knew the key
leaves, and at once if it may have leaked.

If the signing key leaked, its holder can sign checkpoints that look genuine. Rotate it, seal right away with the new
key, and keep the former public key in the verify keys (otherwise every checkpoint it signed fails as `unknown_key`):
the checkpoints it signed before the leak are those that were timestamped or anchored before it. Treat the others as
unproven.

## 🧹 11. Retention and erasure

- **Retention** removes the start of a chained table only, and records a signed `prune` checkpoint: schedule it as
  usual.
- **Erasure** (GDPR): rewrite the entry, then record a `redaction` checkpoint through the `IntegrityManager` of the
  provider; `audit:verify` then counts the entry as redacted.

## ⚠️ 12. Prepare for a violation

Decide before it happens who receives the alerts and who may look at the database. When `audit:verify` reports a
violation, follow [What should I do when audit:verify reports a violation?](integrity-faq.md#what-should-i-do-when-auditverify-reports-a-violation).

Restoring a backup is an expected cause: the entries and checkpoints written after the backup are gone, so the
anchored copy names checkpoints the database lost (`anchor_mismatch`). Record the restore, keep the former copy as
evidence of what was lost, and start a new copy from the restored database.

## ✅ Checklist

1. Chained tables chosen, isolation level and permissions set, clocks on NTP, `timezone` on `UTC`.
2. Signing key in a secret, verify key given to whoever verifies.
3. Integrity enabled, schema updated, old entries adopted (or the notice accepted).
4. Seals scheduled every few minutes, with an alert on failure.
5. Timestamps from one or two authorities (qualified when the date must have legal weight), with their certificates.
6. Checkpoints copied outside the database, verification run against the copy.
7. Verification scheduled, alerts routed to a person.
8. Key rotation and the response to a violation written down.

## 🚀 Next Steps

- [Integrity FAQ](integrity-faq.md)
- [Integrity](../concepts/integrity.md): how it works, what is and is not detected
- [Compliance](../compliance.md): what auditor covers of the usual requirements
