Security Policy
===============

## Supported Versions

Security fixes are released for the latest minor version of each supported major version:

| Version | Supported          |
|:--------|:-------------------|
| 5.x     | :white_check_mark: |
| 4.x     | :white_check_mark: |
| older   | :x:                |

## Reporting a Vulnerability

Please do not open a public issue, discussion or pull request for a security vulnerability.

Report it privately with the [GitHub form](https://github.com/DamienHarper/auditor/security/advisories/new)
("Report a vulnerability" in the "Security" tab of the repository). Tell us, as far as you can:

- the versions of `auditor` and of the provider (`auditor-doctrine-provider` or `auditor-eloquent-provider`),
- what an attacker can do, and with which access to the application,
- the steps or the code to reproduce it.

The report stays private while we look into it with you. Once a fixed version is released, the vulnerability is
published as a GitHub security advisory, with credit to you unless you prefer otherwise.

A vulnerability of a provider or of an integration (Symfony, Laravel) belongs to its own repository; when in doubt,
report it here.
