---
id: index
title: Introduction
slug: /
description: "Overview of auditor, a provider-based PHP audit log library: features, architecture and data flow, available providers, supported databases and versions."
---
# auditor

> **The missing audit log library for PHP**

[![Latest Stable Version](https://poser.pugx.org/damienharper/auditor/v/stable)](https://packagist.org/packages/damienharper/auditor)
[![License](https://poser.pugx.org/damienharper/auditor/license)](https://packagist.org/packages/damienharper/auditor)
[![Total Downloads](https://poser.pugx.org/damienharper/auditor/downloads)](https://packagist.org/packages/damienharper/auditor)

## What is auditor?

**auditor** is a PHP library that provides an easy and standardized way to collect audit logs. It is designed to track changes made to your entities and persist them as audit trails.

### Key Features

- 📝 **Automatic change tracking** — Captures inserts, updates, and deletes automatically
- 👤 **User attribution** — Records who made the changes and their IP address
- 🎯 **Flexible configuration** — Choose which entities and fields to audit
- 🔐 **Security controls** — Define who can view audit logs
- 🔌 **Provider-based architecture** — Storage and query layer are fully delegated to providers

## Architecture Overview

The library is architected around two core concepts:

1. **Auditing Services** — Responsible for collecting audit events when changes occur
2. **Storage Services** — Responsible for persisting audit traces to the database

These services are implemented by **Providers**. Each provider handles a specific storage
technology (Doctrine ORM, Eloquent, etc.).

```mermaid
flowchart TD
    APP["Your Application"] --> AUDITOR

    subgraph AUDITOR["AUDITOR"]
        direction TB

        subgraph CONFIG["Configuration"]
            direction LR
            enabled
            timezone
            userProvider
            securityProvider
            roleChecker
        end

        subgraph PROVIDER["Provider (e.g. DoctrineProvider)"]
            direction TB

            subgraph AUDITING["AuditingService(s)"]
                EMA["EntityManager A
                (source data)"]
            end

            subgraph STORAGE["StorageService(s)"]
                EMX["EntityManager X
                (audit storage)"]
            end

            AUDITING --> TP
            STORAGE --> TP

            TP["TransactionProcessor
            Track inserts, updates, deletes, relations
            Build payload (diffs, blame, extra_data)"]
        end

        subgraph EVENTS["EventDispatcher"]
            direction TB
            TP --> LE

            LE["LifecycleEvent
            payload (diffs, blame, extra_data)
            entity (the audited object)"]

            LE --> LISTENER

            LISTENER["Your Listener(s) — optional
            Enrich extra_data from entity state"]:::optional
        end
    end

    LISTENER --> DB

    DB[("Audit Tables
    users_audit, posts_audit, ...
    Columns: type, diffs, extra_data, blame, ...")]

    classDef optional stroke-dasharray: 5 5
```

### Data Flow

1. **Entity Change** → Your application modifies data
2. **Detection** → The provider's `AuditingService` detects the change
3. **Processing** → `TransactionProcessor` computes diffs and prepares audit data (`extra_data` comes from the [extra data provider](extra-data.md) when one is set, `null` otherwise)
4. **Event** → A `LifecycleEvent` is dispatched with the audit payload and the entity object
5. **Enrichment** *(optional)* → Your listener(s) inspect the entity and populate `extra_data` in the payload
6. **Persistence** → The provider's `StorageService` persists the audit entry to the database

## Available Providers

| Provider | Package | Storage technology |
|----------|---------|-------------------|
| DoctrineProvider | [auditor-doctrine-provider](https://damienharper.github.io/auditor-docs/auditor-doctrine-provider) | Doctrine ORM / DBAL |
| EloquentProvider | [auditor-eloquent-provider](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider) | Eloquent ORM (Laravel or standalone Illuminate Database) |

> Need a different backend? See [Building a Custom Provider](providers/custom-provider.md).

## Database Support

Database support depends on the provider used. Via **DoctrineProvider**:

| Database   | Support Level |
|------------|---------------|
| MySQL      | ✅ Full       |
| MariaDB    | ✅ Full       |
| PostgreSQL | ✅ Full       |
| SQLite     | ✅ Full       |

> [!NOTE]
> DoctrineProvider should work with any database supported by Doctrine DBAL, though only the above are actively tested.

## Version Compatibility

| Version | Status                     | Requirements                                                           |
|---------|----------------------------|------------------------------------------------------------------------|
| 5.x     | Active development 🚀      | PHP >= 8.4, Symfony 7.4 or >= 8.1                                      |
| 4.x     | Bug and security fixes     | PHP >= 8.4, Symfony >= 8.1, Doctrine DBAL >= 4.0, Doctrine ORM >= 3.2 |
| 3.x     | End of Life                | PHP >= 8.2, Symfony >= 5.4                                             |
| 2.x     | End of Life                | PHP >= 7.4, Symfony >= 4.4                                             |
| 1.x     | End of Life                | PHP >= 7.2, Symfony >= 3.4                                             |

## Quick Links

- [Installation Guide](getting-started/installation.md)
- [Quick Start](getting-started/quick-start.md)
- [Audit entries](concepts/entries.md): what an entry records
- [Masking sensitive fields](concepts/masking.md)
- [Configuration Reference](configuration/index.md)
- [DoctrineProvider](providers/doctrine/index.md)
- [Building a Custom Provider](providers/custom-provider.md)
- [Querying Audits](querying/index.md)
- [Histories](history.md)
- [Reverting an action](concepts/revert.md)
- [Extra Data](extra-data.md)
- [API Reference](api/index.md)

## Related Projects

- **[auditor-doctrine-provider](https://github.com/DamienHarper/auditor-doctrine-provider)** - Doctrine ORM provider
- **[auditor-eloquent-provider](https://github.com/DamienHarper/auditor-eloquent-provider)** - Eloquent ORM provider
- **[auditor-bundle](https://github.com/DamienHarper/auditor-bundle)** - Symfony bundle for seamless integration
- **[auditor-laravel](https://github.com/DamienHarper/auditor-laravel)** - Laravel integration, with the Eloquent provider
- **[auditor-mcp](https://github.com/DamienHarper/auditor-mcp)** - Read-only MCP server of the audit log, for AI assistants

## License

This library is released under the [MIT License](https://opensource.org/licenses/MIT).
