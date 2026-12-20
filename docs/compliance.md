---
description: "What auditor provides for the GDPR, the CNIL logging recommendation, the ANSSI logging guide, ISO 27001, NIST SP 800-53, PCI DSS, NIS2, DORA and eIDAS, requirement by requirement: built in, opt-in, partial or your process."
---

# Compliance

auditor gives you an audit trail that these texts ask for, and the means to protect it. It does not make an
application compliant or certified: most requirements also depend on your processes, your hosting and your other
logs. This page lists, requirement by requirement, what the auditor packages provide.

| Status | Meaning |
|---|---|
| **Built in** | Works as soon as an entity is audited |
| **Opt-in** | Provided, to enable or configure |
| **Partial** | Part of the requirement is provided, the rest is yours |
| **Your process** | Outside the scope of a library |

The features named below exist in the Doctrine and Eloquent providers and in their integrations (auditor-bundle,
auditor-laravel), unless the line says otherwise.

## 🔐 GDPR (Regulation (EU) 2016/679)

| Article | Status | With auditor |
|---|---|---|
| 5(1)(c) Data minimisation | Opt-in | Ignored columns, `#[Ignore]`, `#[Mask]`, IP anonymization (`anonymize_ip`), extra data off by default |
| 5(1)(e) Storage limitation | Opt-in | Retention per entity (`maxAge`, `maxEntries`), `audit:clean`, scheduled pruning |
| 5(1)(f) and 32 Integrity and confidentiality | Opt-in | [Integrity](concepts/integrity.md) (hash chain, signed checkpoints, timestamps, an anchored copy, scheduled `audit:verify`), view roles, `read_scope`, masks |
| 5(2) Accountability | Built in | Who changed what and when, with the user, the IP, the impersonator and the [blame context](configuration/blame-context.md) |
| 15 Right of access | Partial | The entries of a person can be read through the reader (blame criteria) and exported (`audit:export`); answering the request is yours |
| 17 Right to erasure | Partial | Retention deletes entries; an entry rewritten to erase data stays verifiable through a signed `redaction` checkpoint. There is no command yet to erase one person across every table |
| 25 Data protection by design and by default | Partial | Auditing, extra data and integrity are opt-in per entity; masks and IP anonymization |
| 30 Records of processing activities | Your process | |
| 33 Notification of a personal data breach | Your process | `audit:verify` can be part of the detection |

The [EDPB guidelines 02/2025](https://www.edpb.europa.eu/documents/guideline/guidelines-022025-on-processing-of-personal-data-through-blockchain_en)
(on blockchains, the closest guidance for hash chains) recall that immutability never justifies refusing an erasure,
and that a hash of personal data is still personal data. The integrity chain of auditor keeps the data in the audit
rows, which retention and erasure can delete or rewrite: the chain holds hashes only, computed over whole entries
(identifiers, dates, diffs), which cannot be reversed in practice.

## 📜 CNIL, logging recommendation (deliberation 2021-122)

| Paragraph | Status | With auditor |
|---|---|---|
| §6 Content of a record | Built in | Author, date, action, object, IP |
| §7 Separate storage | Opt-in | Audit tables in another database (`storage_mapper` and storage services). Not for a chained table: see [Integrity and a dedicated storage](concepts/integrity.md#integrity-and-a-dedicated-storage) |
| §8 Retention (6 months to 1 year for most cases) | Opt-in | Retention policies and scheduled pruning |
| §11 Access to the logs | Opt-in | View roles, `read_scope`, the access log of the viewer (`viewer.access_log`) |
| §12 "Timestamp and sign the logs as soon as they are created" | Opt-in | Integrity hashes each entry when it is written; the checkpoints, every few minutes, are signed with Ed25519 and timestamped by RFC 3161 authorities (qualified ones under eIDAS if needed). An entry is signed and timestamped through the next checkpoint, not one by one |

## 🛡️ ANSSI, logging architecture guide (v2.0, 2022)

The [recommendations of the French cybersecurity agency](https://messervices.cyber.gouv.fr/guides/recommandations-de-securite-pour-larchitecture-dun-systeme-de-journalisation)
for a logging system. Only those that concern an application log are listed: the others are about the network, the
collectors and the infrastructure. The guide does not require a hash chain nor signatures: it names them as what
strengthens the evidential value of logs (appendix D.1).

| Recommendation | Status | With auditor |
|---|---|---|
| R3, R4 Timestamp the events, in one format | Built in | `created_at` to the microsecond (to the second on the chained tables of the Doctrine provider), in the `timezone` of auditor (`UTC` by default); exports in ISO 8601 |
| R5 Synchronized time sources | Your process | NTP on the servers; the [timestamps](concepts/integrity.md#-timestamps) of the checkpoints prove their dates independently of the clock |
| R9 Export the logs to another system | Opt-in | An [anchored copy](concepts/integrity.md#-anchored-copy) of the checkpoints; the entries through a `LifecycleEvent` listener (a SIEM) or `audit:export` |
| R12 Check the logging regularly | Opt-in | [Scheduled verification](concepts/integrity.md#-scheduled-verification), with an event to alert; each run kept as a signed [verification record](concepts/integrity.md#-verification-records), shown by the viewers |
| R13 Keep the native format | Partial | The verification reads the audit tables themselves; an export that can be verified offline is not provided yet |
| R21, R22 Dedicated storage, monitored space | Partial | A dedicated database for the tables that are not chained; the space is yours |
| R24, R25 Retention, automatic deletion | Opt-in | Retention policies, scheduled pruning, `prune` checkpoints on chained tables |
| R26 Restricted write and delete rights | Your process | The application needs `INSERT` and `SELECT` on the audit tables (`DELETE` for the retention); integrity detects what the rights do not prevent |
| R27 Restricted read rights | Opt-in | View roles, `read_scope` |
| C.2 Log the access to the log tools | Partial | The access log of the viewer (`viewer.access_log`); the MCP server has none yet |
| D.1 Integrity mechanisms for evidential value | Opt-in | Hash chain, signed checkpoints, timestamps |

## 🔒 ISO/IEC 27001:2022, Annex A

| Control | Status | With auditor |
|---|---|---|
| A.5.28 Collection of evidence | Opt-in | Integrity: an altered entry is reported by `audit:verify` |
| A.5.33 Protection of records | Opt-in | Integrity, retention |
| A.8.10 Information deletion | Opt-in | Retention |
| A.8.11 Data masking | Opt-in | `#[Mask]` (hidden or keyed hash) |
| A.8.15 Logging | Built in | The audit trail; its protection (hashing, append-only writes) is opt-in |
| A.8.17 Clock synchronization | Your process | The timestamps of the checkpoints prove their dates |

## 📚 NIST SP 800-53 rev. 5

| Control | Status | With auditor |
|---|---|---|
| AU-3 Content of audit records | Built in | Type of change, date, object, author, IP, diff |
| AU-6 Audit record review | Partial | Scheduled verification of the chains; reviewing the content is yours |
| AU-8 Time stamps | Partial | `created_at` in UTC by default; the clock is yours; RFC 3161 timestamps of the checkpoints |
| AU-9 Protection of audit information | Opt-in | Integrity detects modification and deletion; the view roles restrict reading |
| AU-9(2) Store on separate systems | Partial | An anchored copy of the checkpoints; the entries themselves through a `LifecycleEvent` listener or `audit:export` |
| AU-9(3) Cryptographic protection | Opt-in | SHA-256 chain, Ed25519 checkpoints (not post-quantum: see [Keys](concepts/integrity.md#-keys)), RFC 3161 timestamps |
| AU-10 Non-repudiation | Not covered | The author is the one the application authenticated; entries are not signed by the user |
| AU-11 Audit record retention | Opt-in | Retention policies |

## 💾 PCI DSS v4.0.1

| Requirement | Status | With auditor |
|---|---|---|
| 10.2 Audit logs capture changes | Partial | Changes to audited entities; logins and system events are other logs |
| 10.3.2 Audit logs protected from modification | Opt-in | Integrity detects modification; prevention is the database permissions (no `UPDATE` needed on the audit tables) |
| 10.3.3 Audit logs backed up to a central server or media difficult to modify | Partial | An anchored copy of the checkpoints on a write-once storage; the entries through your backups or a `LifecycleEvent` listener |
| 10.3.4 Change-detection mechanisms on audit logs | Opt-in | Scheduled verification (`integrity.verify.schedule`, or `audit:verify` from cron: non-zero exit code on a violation) |
| 10.5.1 Retention of at least 12 months | Opt-in | Retention policies |
| 10.6 Time synchronization | Your process | The timestamps of the checkpoints prove their dates |

## 🌐 NIS2, DORA and eIDAS

| Text | Status | With auditor |
|---|---|---|
| NIS2, Implementing Regulation (EU) 2024/2690, annex §3.2 (logging) | Opt-in | Retention, protection against unauthorised changes (integrity, roles) |
| DORA, Delegated Regulation (EU) 2024/1774, art. 12(1)(d): protect logs against tampering and deletion | Opt-in | Integrity |
| DORA art. 12(1)(f): synchronised clocks | Your process | The timestamps of the checkpoints prove their dates |
| eIDAS, Regulation (EU) 910/2014, art. 41: qualified electronic time stamps | Opt-in | Timestamps of the checkpoints by a qualified authority (EU Trust List): their date and integrity are presumed |

## ✅ A checklist

1. Audit the entities that hold personal or financial data, and nothing else.
2. Mask what must not be copied (`#[Mask]`), anonymize IP addresses if you can.
3. Set a retention period per entity and schedule the pruning.
4. Enable [integrity](concepts/integrity.md#-when-to-use-it) on the entities whose history is evidence (and adopt
   their existing entries), schedule the checkpoints and the verification, and alert on failure.
5. Keep the signing key out of the database, timestamp the checkpoints (a qualified authority when the date must have
   legal weight) and keep a copy of them outside the database.
6. Synchronize the clocks of the servers (NTP) and keep the `timezone` of auditor on `UTC`.
7. Restrict who can read the audit (roles, `read_scope`) and keep the access log of the viewer.

[Integrity in production](guides/integrity-in-production.md) walks through steps 4 to 6.
