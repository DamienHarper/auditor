---
description: "What auditor provides for the GDPR, the CNIL logging recommendation, ISO 27001, NIST SP 800-53, PCI DSS, NIS2 and DORA, requirement by requirement: built in, opt-in, partial or your process."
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

## 🇪🇺 GDPR (Regulation (EU) 2016/679)

| Article | Status | With auditor |
|---|---|---|
| 5(1)(c) Data minimisation | Opt-in | Ignored columns, `#[Ignore]`, `#[Mask]`, IP anonymization (`anonymize_ip`), extra data off by default |
| 5(1)(e) Storage limitation | Opt-in | Retention per entity (`maxAge`, `maxEntries`), `audit:clean`, scheduled pruning |
| 5(1)(f) and 32 Integrity and confidentiality | Opt-in | [Integrity](concepts/integrity.md) (hash chain, signed checkpoints, `audit:verify`), view roles, `read_scope`, masks |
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

## 🇫🇷 CNIL, logging recommendation (deliberation 2021-122)

| Paragraph | Status | With auditor |
|---|---|---|
| §6 Content of a record | Built in | Author, date, action, object, IP |
| §7 Separate storage | Opt-in | Audit tables in another database (`storage_mapper` and storage services). Not for a chained table: see [Integrity and a dedicated storage](concepts/integrity.md#integrity-and-a-dedicated-storage) |
| §8 Retention (6 months to 1 year for most cases) | Opt-in | Retention policies and scheduled pruning |
| §11 Access to the logs | Opt-in | View roles, `read_scope`, the access log of the viewer (`viewer.access_log`) |
| §12 "Timestamp and sign the logs as soon as they are created" | Partial | Integrity hashes each entry when it is written, checkpoints are signed with Ed25519. Dates come from the server clock: no qualified timestamp yet |

## 🔒 ISO/IEC 27001:2022, Annex A

| Control | Status | With auditor |
|---|---|---|
| A.5.28 Collection of evidence | Opt-in | Integrity: an altered entry is reported by `audit:verify` |
| A.5.33 Protection of records | Opt-in | Integrity, retention |
| A.8.10 Information deletion | Opt-in | Retention |
| A.8.11 Data masking | Opt-in | `#[Mask]` (hidden or keyed hash) |
| A.8.15 Logging | Built in | The audit trail; its protection (hashing, append-only writes) is opt-in |
| A.8.17 Clock synchronization | Your process | |

## 🇺🇸 NIST SP 800-53 rev. 5

| Control | Status | With auditor |
|---|---|---|
| AU-3 Content of audit records | Built in | Type of change, date, object, author, IP, diff |
| AU-9 Protection of audit information | Opt-in | Integrity detects modification and deletion; the view roles restrict reading |
| AU-9(3) Cryptographic protection | Opt-in | SHA-256 chain, Ed25519 checkpoints (not post-quantum: see [Keys](concepts/integrity.md#-keys)) |
| AU-10 Non-repudiation | Not covered | The author is the one the application authenticated; entries are not signed by the user |
| AU-11 Audit record retention | Opt-in | Retention policies |

## 💳 PCI DSS v4.0.1

| Requirement | Status | With auditor |
|---|---|---|
| 10.2 Audit logs capture changes | Partial | Changes to audited entities; logins and system events are other logs |
| 10.3.2 Audit logs protected from modification | Opt-in | Integrity detects modification; prevention is the database permissions (no `UPDATE` needed on the audit tables) |
| 10.3.4 Change-detection mechanisms on audit logs | Opt-in | `audit:verify` on a schedule, non-zero exit code on a violation |
| 10.5.1 Retention of at least 12 months | Opt-in | Retention policies |

## 🇪🇺 NIS2 and DORA

| Text | Status | With auditor |
|---|---|---|
| NIS2, Implementing Regulation (EU) 2024/2690, annex §3.2 (logging) | Opt-in | Retention, protection against unauthorised changes (integrity, roles) |
| DORA, Delegated Regulation (EU) 2024/1774, art. 12(1)(d): protect logs against tampering and deletion | Opt-in | Integrity |
| DORA art. 12(1)(f): synchronised clocks | Your process | |

## ✅ A checklist

1. Audit the entities that hold personal or financial data, and nothing else.
2. Mask what must not be copied (`#[Mask]`), anonymize IP addresses if you can.
3. Set a retention period per entity and schedule the pruning.
4. Enable [integrity](concepts/integrity.md#-when-to-use-it) on the entities whose history is evidence, schedule the checkpoints and
   `audit:verify`, and alert on failure.
5. Keep the signing key out of the database, and publish the checkpoints outside it if your threat model includes
   the application servers.
6. Restrict who can read the audit (roles, `read_scope`) and keep the access log of the viewer.
