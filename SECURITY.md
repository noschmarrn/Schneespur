# Security Policy

Wintertrace / Schneespur is self-hosted software that handles customer data, proof-of-service records and driver GPS positions. We take security reports seriously and appreciate responsible disclosure.

## Supported versions

Only the latest minor release receives security fixes.

| Version | Supported |
| ------- | --------- |
| 1.4.x   | ✅        |
| < 1.4   | ❌        |

Operators update with the built-in updater (*Settings → Update*) or by uploading the release package. If you run an older version, please update before reporting.

## Reporting a vulnerability

**Please do not open a public issue for security problems.**

Report privately through one of these channels:

- **GitHub:** use [Report a vulnerability](https://github.com/noschmarrn/Schneespur/security/advisories/new) in the *Security* tab (preferred).
- **E-mail:** support@noschmarrn.dev

Please include:

- the affected version,
- steps to reproduce,
- the impact you expect (what an attacker could read, change or do),
- a proof of concept, if you have one.

## What to expect

Wintertrace is maintained by a small team, so please allow some time:

- We acknowledge your report within **7 days**.
- We then assess it and tell you whether we consider it a vulnerability and when we expect a fix.
- We fix it in a new release and publish a GitHub Security Advisory. On request we credit you in the advisory and the changelog.

Please keep the details private until the fix is released.

## Scope

**In scope:** the core application in this repository, including the installer, the updater, the driver app and the customer portal.

**Out of scope:**

- Modules from the module catalog. Please report those to the module's author.
- Problems caused by the operator's own setup, such as running without HTTPS, weak passwords, an exposed `.env` file or an outdated PHP version.
- Reports from automated scanners without a demonstrated impact.

There is no bug bounty, but we are grateful for every report and say so publicly if you like.
