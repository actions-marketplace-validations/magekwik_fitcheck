<div align="center">

<a href="https://magekwik.com/fitcheck">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/fitcheck-logo-dark.png">
    <img src=".github/assets/fitcheck-logo-light.png" alt="FitCheck by MageKwik" width="460">
  </picture>
</a>

### Know before you merge.

**Every Magento 2 pull request, checked against Adobe's compatibility matrix.**<br>
One verdict: **Safe**, **Review** or **Blocked**, with the file, the line and the fix.

[![CI](https://github.com/magekwik/fitcheck/actions/workflows/ci.yml/badge.svg)](https://github.com/magekwik/fitcheck/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/magekwik/fitcheck?color=0B1F44&label=release)](https://github.com/magekwik/fitcheck/releases/latest)
[![License: MIT](https://img.shields.io/badge/license-MIT-0B1F44)](LICENSE)
[![PHP 8.1+](https://img.shields.io/badge/PHP-8.1%2B-0B1F44)](docs/usage.md#install)
[![Docker](https://img.shields.io/badge/docker-ghcr.io%2Fmagekwik%2Ffitcheck-0B1F44)](https://github.com/magekwik/fitcheck/pkgs/container/fitcheck)
[![GitHub Marketplace](https://img.shields.io/badge/GitHub%20Marketplace-MageKwik%20FitCheck-0B1F44?logo=github)](https://github.com/marketplace/actions/magekwik-fitcheck)

[Website](https://magekwik.com/fitcheck) ·
[Set up in one command](docs/setup.md) ·
[Live demo](https://github.com/magekwik/fitcheck-demo-github/pull/1) ·
[Checks](#what-it-checks) ·
[Usage reference](docs/usage.md) ·
[Changelog](CHANGELOG.md)

<br>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/pr-verdict-dark.png">
  <img src=".github/assets/pr-verdict-light.png" alt="A real pull request on the FitCheck demo store: Renovate moves MariaDB from 10.6.21 to 11.6 in docker-compose.yml line 7. FitCheck blocks it: MariaDB 11.6 is not supported by Magento 2.4.7-p3, supported is MariaDB 10.6. The fix: pin the image to a supported version, or upgrade Magento first." width="640">
</picture>

<sub>A real pull request on the <a href="https://github.com/magekwik/fitcheck-demo-github/pull/1">demo store</a>, opened by Renovate and blocked by FitCheck.</sub>

</div>

<br>

## Why FitCheck

Update bots treat every new release as safe. A Magento store only runs on the versions Adobe lists for its exact release, and that list changes between patches of the same line. So a routine pull request can move MariaDB to a version your Magento does not support, pull in a library that needs a newer PHP than production runs, or update one Magento module without the rest of the release. Your tests pass. The deploy fails, or worse, it works until it does not.

FitCheck reads the files in the pull request, compares every version with Adobe's requirements for your release, and tells you before you merge.

- **Magento-aware**: Knows Magento Open Source, Adobe Commerce (including Cloud) and Mage-OS, release by release, patch by patch.
- **Only what the change breaks**: Compares the pull request with its base branch. Problems already on `main` are listed, but never block someone else's change.
- **Honest verdicts**: It never reports Safe on missing data. An unknown version or stack is Review, with what to add.
- **Every finding is actionable**: What was found, where (file and line), what Adobe supports, and the exact fix.
- **Your code stays in your runner**: No account, no API key, nothing uploaded. It reads files and compares versions; it never runs `composer install`, boots Magento or executes your code.
- **Works where you work**: GitHub Actions, GitLab CI/CD and Bitbucket Pipelines, or any CI with Docker or PHP 8.1.

## Quick start

From your store's repository, once:

```bash
docker run --rm -it -u "$(id -u):$(id -g)" -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 init
```

`init` asks which versions production runs, writes `.magekwik-fitcheck.yml` (with your local Warden or DDEV stack, which CI cannot see), adds the step to your GitHub, GitLab or Bitbucket CI, and points Renovate at the Magento rules. Commit what it wrote, and every pull request gets a verdict. It runs on your machine and sends nothing. Full guide: [docs/setup.md](docs/setup.md).

Already using GitHub Actions? One step is enough:

```yaml
- uses: magekwik/fitcheck@v1
```

Or check a store right now, with no setup:

```bash
docker run --rm -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 scan
```

## How it works

```mermaid
flowchart LR
    A["Pull request<br>composer.lock, Dockerfiles,<br>Compose, CI, hosting config"] --> B["FitCheck<br>in your CI runner"]
    M[("Adobe's compatibility matrix<br>for your exact release")] --> B
    B --> S["Safe"]
    B --> R["Review"]
    B --> X["Blocked<br>file, line and fix"]
```

On GitHub you get a check, annotations on the diff and one comment that updates on every push. On GitLab, a Code Quality report and an optional merge request note. On Bitbucket, a Code Insights report and an optional comment.

## What it checks

| ID | Check | Example finding |
| --- | --- | --- |
| [MK001](docs/checks/MK001.md) | Platform matrix: PHP, MariaDB, MySQL, OpenSearch, Redis, Valkey, RabbitMQ, Varnish, Composer | MariaDB 11.6 in `docker-compose.yml` line 7 is not supported by Magento 2.4.7-p3. Supported: 10.6 |
| [MK002](docs/checks/MK002.md) | PHP runtime against the lock | 1 package does not allow PHP 8.4: `endroid/qr-code 6.2.0` needs PHP ^8.5 |
| [MK003](docs/checks/MK003.md) | Lock integrity | `composer.lock` is out of date with `composer.json` |
| [MK004](docs/checks/MK004.md) | Magento version change | `magento/module-catalog` moved without the Magento metapackage |
| [MK005](docs/checks/MK005.md) | Extension requirements | A module requires a `magento/framework` the lock does not have |
| [MK006](docs/checks/MK006.md) | Support status | Magento 2.4.7 standard support ends on 31 May 2027 |
| [MK007](docs/checks/MK007.md) | Patches at risk | A patch targets a package that this pull request changed |
| [MK009](docs/checks/MK009.md) | Security advisories and abandoned packages (optional) | A locked package has a published security advisory |
| [MK010](docs/checks/MK010.md) | Renovate and Dependabot rules | `renovate.json` has no rule for `magento/**` |

MK008 is reserved for a planned override diff. Notes about the data and your config appear as [DATA](docs/checks/DATA.md) and [CONFIG](docs/checks/CONFIG.md) findings.

### Verdicts

| Verdict | Meaning | Exit code |
| --- | --- | --- |
| **Blocked** | The change introduces an error, such as an unsupported database or a lock that PHP cannot install | 1 |
| **Review** | A warning, missing data, or a problem already on the base branch | 0 (1 with `--fail-on=review`) |
| **Safe** | Nothing found, and everything needed to say so was there | 0 |

When a finding is wrong for your store, ignore it with a written reason or change its severity in `.magekwik-fitcheck.yml`. See [Configuration](docs/usage.md#configuration).

## Security map and audit (preview)

New in 1.2.0, as a preview: rules, flags and output may change in minor releases.

- `security:map` lists every way into your custom and private modules (controllers, REST, GraphQL, routers, plugins, observers, cron, queue consumers, stray PHP files under `pub/`), the login each one needs, and known risky patterns: CSRF off, a missing admin ACL, a private record loaded with no owner check, TLS checks off, an open relay, path traversal and more.
- `security:audit` follows each entry point to risky calls. With `--baseline` and `--fail-on-new` it fails a pull request that adds a URL open to anyone or a new risky pattern. An optional stage sends one code path at a time to a model command you choose and run; it is off with `--offline`.

How far to trust it: on 18 disclosed bugs in open-source extensions that no rule was written for, the map caught 1 and listed 5 more as open entry points. It finds the patterns it knows and shows every open door; "no flag" does not mean no bug. Numbers in [docs/security-benchmark.md](docs/security-benchmark.md), usage in [docs/security-map.md](docs/security-map.md).

## Early field tests: 5 stores, 23 lock changes

Every recent `composer.lock` change from five real Magento stores was replayed through FitCheck, and each finding was checked by hand against Composer and Adobe's own tables.

| Stores | Lock changes replayed | False Blocked | Real problems it would have blocked |
| :---: | :---: | :---: | :---: |
| **5** | **23** | **0** | **2** |

Read every run, including what each store was told, in the [field test log](docs/field-tests.md).

## Trust and privacy

- **Open source, MIT licensed.** The matrix data is CC BY 4.0, generated from Adobe's own documentation source and reviewed by a person. Values not yet checked by hand are flagged in every report.
- **No code leaves your runner.** The only network calls are optional: newer matrix data, Packagist metadata by package name, and your CI platform's own API to post the result. `--offline` turns all of them off. The one exception is the security audit's optional model stage, which sends code paths only to a command you configure.
- **Static only.** FitCheck never installs packages, boots Magento or runs code from your repository.
- **Verifiable releases.** Every release ships a PHAR with a SHA-256 checksum, and multi-arch Docker images built in public CI.
- **Every decision is written down** in [docs/DECISIONS.md](docs/DECISIONS.md), with dates and sources.

Found a security issue? See [SECURITY.md](SECURITY.md).

## Install

| Option | Command |
| --- | --- |
| Docker (no PHP needed) | `docker run --rm -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 scan` |
| PHAR (PHP 8.1+) | `curl -fsSLO https://github.com/magekwik/fitcheck/releases/latest/download/magekwik-fitcheck.phar` |
| GitHub Actions | `uses: magekwik/fitcheck@v1` ([Marketplace](https://github.com/marketplace/actions/magekwik-fitcheck)) |
| GitLab CI/CD | `component: $CI_SERVER_FQDN/magekwik/fitcheck/check@1` |
| Bitbucket Pipelines | `pipe: docker://magekwik/fitcheck-pipe:1` |

Commands, options, configuration and per-platform setup are in the [usage reference](docs/usage.md).

## The MageKwik toolkit for Magento

| Project | What it does |
| --- | --- |
| [**MageKwik Scanner**](https://scan.magekwik.com) | A free, passive security test for any Magento 2 or Adobe Commerce store. Give it a store address and get a grade, a plain verdict and the fix for each problem. |
| [**renovate-config-magento**](https://github.com/magekwik/renovate-config-magento) | A Renovate preset that upgrades Magento as a whole and keeps PHP, database and search images on supported versions. |
| [**claude-magento**](https://github.com/magekwik/claude-magento) | Claude Code plugins that make Claude a capable Magento 2 developer: Magento-aware code review, local setup and audits. |
| [**MageKwik care plans**](https://magekwik.com/care-plans) | For store owners: security releases applied within 72 hours, monitoring, and small changes each month, for a fixed monthly fee. |

## Roadmap and contributing

See [ROADMAP.md](ROADMAP.md) for what comes next, and [CONTRIBUTING.md](CONTRIBUTING.md) for the project rules: every check is data-driven and ships with a passing and a failing fixture.

Found a false positive? [Open an issue](https://github.com/magekwik/fitcheck/issues/new/choose) with the report. Reports contain no code or secrets, so they are safe to share. Every confirmed false positive becomes a test.

If FitCheck saves you a broken deploy, a star helps other Magento teams find it.

## About

<a href="https://magekwik.com">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/magekwik-logo-dark.png">
    <img src=".github/assets/magekwik-logo-light.png" alt="MageKwik" width="180">
  </picture>
</a>

FitCheck is built and maintained by **[Kanaka Kishore Kandregula](https://www.linkedin.com/in/kanakakishore)**, a Magento developer in Manchester and the founder of **[MageKwik](https://magekwik.com)**, which looks after Magento stores through [care plans](https://magekwik.com/care-plans). More about MageKwik: [magekwik.com/about](https://magekwik.com/about).

<sub>Magento and Adobe Commerce are trademarks of Adobe. GitHub is a trademark of GitHub, Inc. GITLAB is a trademark of GitLab Inc. in the United States and other countries and regions. Bitbucket is a trademark of Atlassian. Docker is a trademark of Docker, Inc. FitCheck is independent and not affiliated with, endorsed or sponsored by any of them.</sub>
