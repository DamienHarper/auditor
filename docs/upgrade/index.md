---
description: Choose the upgrade guide between auditor major versions, check which versions are supported with which PHP and Symfony releases, and update with Composer.
---

# Upgrade Guide

> **Navigate between major versions of auditor**

This guide helps you upgrade between major versions of auditor.

## 📚 Upgrade Paths

- [⬆️ Upgrading to 5.x from 4.x](v5.md)
- [⬆️ Upgrading to 4.x from 3.x](v4.md)
- [⬆️ Upgrading to 3.x from 2.x](v3.md)

**From 3.x on Symfony 7.4**, upgrade directly to 5.4 or later: 4.x needs Symfony 8. The code changes of both guides apply.
Follow the guide of
[auditor-bundle](https://github.com/DamienHarper/auditor-bundle/blob/master/docs/upgrade/index.md#-from-6x-on-symfony-74),
or of [auditor-doctrine-provider](https://github.com/DamienHarper/auditor-doctrine-provider/blob/main/docs/upgrade/v2.md)
without the bundle: the order of the steps matters.

## 📋 Version Support

| Version | Status                      | PHP       | Symfony   |
|:--------|:----------------------------|:----------|:----------|
| 5.x     | Active development 🚀       | >= 8.4    | 7.4 (since 5.4) or >= 8.1 |
| 4.x     | Bug and security fixes      | >= 8.4    | >= 8.1    |
| 3.x     | End of Life                 | >= 8.2    | >= 5.4    |
| 2.x     | End of Life                 | >= 7.4    | >= 4.4    |
| 1.x     | End of Life                 | >= 7.2    | >= 3.4    |

## ✅ General Upgrade Tips

> [!IMPORTANT]
> Always follow these steps when upgrading:

1. **Read the full changelog** before upgrading
2. **Backup your database** including audit tables
3. **Test in staging** before production
4. **Update dependencies first** - Symfony, Doctrine, PHP
5. **Run tests** after upgrading
6. **Check for deprecations** before the major version

## 🔍 Checking Your Version

```bash
composer show damienharper/auditor
```

## 📦 Updating

```bash
# Update to latest 5.x
composer require damienharper/auditor:^5.0

# Update to latest 4.x (if on 4.x)
composer require damienharper/auditor:^4.0
```
