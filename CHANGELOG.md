# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/). The JSON report schema and the CLI
flags are the public API.

## [Unreleased]

## [1.3.1] - 2026-12-15

### Fixed

- Bitbucket: the **FitCheck · Compatibility** and **FitCheck · Security** lines in the pull request's builds need `BITBUCKET_ACCESS_TOKEN`. The Pipelines proxy answers them with HTTP 502, so FitCheck no longer tries it; without the token each step prints one notice saying what to add, and the check runs as before. A refused token (401, 403, 404) gets a notice naming the permissions it needs.
- `init` on Bitbucket writes `BITBUCKET_ACCESS_TOKEN: $FITCHECK_ACCESS_TOKEN` as an active line, so adding the secured variable is the only step left. An unset variable is ignored.
- Notices start with "FitCheck:" instead of "MageKwik FitCheck:".

## [1.3.0] - 2026-12-15

### Added

- Bitbucket: named lines in the pull request's builds panel, like other CI services post: **FitCheck · Compatibility** with the verdict and counts, and **FitCheck · Security** from `security:audit` (for example `Passed · 0 new items need a decision · 19 paths unchanged`), each linking to its pipeline step. Sent through the Pipelines proxy, with `BITBUCKET_ACCESS_TOKEN` as the fallback; a failure is one notice and never changes the exit code.

## [1.2.2] - 2026-12-15

### Fixed

- `init` in a repository that Git cannot read where it runs (a git worktree mounted into Docker, whose `.git` points outside the mount) wrote "copied from .env, which Git does not track", even when `.env` was committed, so every stack finding then appeared twice. It now says that it could not tell, in its output and in the config file, and to delete `environments.local` if `.env` is committed. In a normal clone nothing changes: a committed `.env` is still not copied.

## [1.2.1] - 2026-12-15

### Changed

- Security map: a web application committed under `pub/` (WordPress so far) is one entry point with its version, instead of one per PHP file. On a real store a WordPress install made 1,605 of 1,683 entries. PHP files in its upload folder are still listed one by one. Map rules version 2.
- Security baseline: records the map rules version (`map_rules_version`). After a FitCheck upgrade that changes how entry points are rated, existing entry points rated lower are listed but no longer fail an unrelated pull request until the baseline is updated on the main branch. Baselines from 1.2.0 keep working and count as version 1.

## [1.2.0] - 2026-12-14

### Added

- `security:map` (preview): every entry point into custom and private modules, with the login it needs and flags for known risky patterns (CSRF off, missing admin ACL, admin URLs that skip the login check, webhooks with no signature check, private records loaded with no owner check, access checks off by default, unfiltered anonymous reads, version disclosure, TLS checks off, open relays, path traversal, PHP files under `pub/media` and `pub/static`). Writes `inventory.json`, `entrypoints.json` and `summary.md`. Rules in `data/security/flag-rules.json`.
- `security:audit` (preview): follows each entry point to risky calls (`data/security/sinks.json`) and writes `slices.json`. An optional stage sends one slice at a time to a model command you name (`--ai-command` or `FITCHECK_AI_COMMAND`), never the repository; `--offline` turns it off. Writes `findings.json`, `report.md` and `findings.sarif`.
- Pull request gate for security: `--baseline`, `--update-baseline` and `--fail-on-new` fail a pull request that adds a URL open to anyone, a new risky flag, or a weaker login on an existing entry point. Existing entry points are accepted once in the committed baseline.
- The CLI raises a PHP `memory_limit` below 1536 MB to 1536 MB, as Composer does: the security map needs about 700 MB on a store with 150 or more modules.

### Known limits

- Preview: rules, flags and output formats may change in minor releases.
- On 18 disclosed bugs in open-source extensions not used to write any rule, the map caught 1 and listed 5 more as open entry points. See `docs/security-benchmark.md`.
- A FitCheck upgrade that changes a map rule can make the next pull request report weakened entry points; run `--update-baseline` on the main branch after upgrading.

## [1.1.3] - 2026-12-08

### Changed

- The bundled matrix is checked by hand: all 71 Magento releases (2.4.4 to 2.4.9) were compared with Adobe's live system requirements page. Reports no longer carry the "not yet checked by hand" note.
- Elasticsearch is treated as not supported on Magento 2.4.7-p5 to 2.4.7-p10 (on-premises), although Adobe's table still lists it: Elasticsearch 7.17 reached end of support on 15 January 2026, and Adobe validates OpenSearch for these releases. A store on these releases that runs Elasticsearch now gets `MK001.unsupported` (error). The message names what Adobe's table lists and why FitCheck differs.

### Added

- `data/matrix.overrides.json` holds the few places where FitCheck differs from Adobe's table on purpose. The matrix carries a `notes` entry for each, and the data sync flags any later change on Adobe's side for review.
- `data:update` has a data release to download: `data-2026.12.08` in magekwik/fitcheck-data. FitCheck 1.1.2 and older refuse it (it carries `notes`) and keep their bundled matrix.

## [1.1.2] - 2026-12-04

### Changed

- Pull request comments, job summaries and the Bitbucket Code Insights report are headed "FitCheck" instead of "MageKwik FitCheck", and the footer reads "Checked by FitCheck". The CLI, the Action's Marketplace name and the config file name are unchanged.

### Fixed

- Bitbucket pull request comments (and their notification emails) showed raw HTML: the hidden marker, `<details>`, `<summary>` and `<sub>`. Bitbucket does not render HTML in Markdown, so its comment now uses plain Markdown. Existing comments are still found and updated.

## [1.1.1] - 2026-12-03

### Changed

- The name is written "MageKwik" everywhere: CLI output, the pull request comment heading ("MageKwik FitCheck: Blocked"), the Bitbucket report title, the CI step names `init` writes, the Action's name and author, and the docs. Existing comments are still found and updated, because they are matched on the hidden `<!-- magekwik-fitcheck -->` marker, not the heading. Package, image, binary and file names stay lowercase.

### Fixed

- `init` no longer crashes in the Docker image on GitHub stores ("Undefined constant GLOB_BRACE"): the image's PHP is built on musl, which lacks that flag. CI now runs `init` in the image for every platform, and a test keeps musl-missing constants out of `src/`.

## [1.1.0] - 2026-12-02

### Added

- `init` is now the one-time setup ([docs/setup.md](docs/setup.md)). In one run it writes `.magekwik-fitcheck.yml`, adds the CI step for the platform it detects, and adds the Magento preset to a plain JSON Renovate config. Run it with Docker, no PHP needed: `docker run --rm -it -u "$(id -u):$(id -g)" -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 init`.
- `init` copies the local stack from files Git ignores (Warden's `.env`, which often holds tokens) into `environments.local`, version keys only, so CI can judge it. Before, such stores got "No PHP runtime found" and Review on every pull request.
- `init` options `--dry-run` and `--no-ci`; `-d` may point at a Magento folder inside the repository (config there, CI file at the root with `working-directory`).
- `init` detects the platform from the `origin` remote when the repository has no CI file yet, and uses the plain GitLab template on GitLab hosts other than gitlab.com.

### Changed

- `init` writes the CI file instead of printing a snippet, and its snippets are the published wrappers (the Action, the GitLab component, the Bitbucket pipe) instead of raw image steps.
- `init` asks for production versions only when stdin is a terminal. Before, `docker run` without `-it` reached end of input and took every offered value as production.
- `init` offers the local value when production has none, naming the file it came from; `-` skips a service.
- The `MK001.no-stack` fix names the `init` command.
- A service declared in two environments of the config now points at the line in each block.
- Workflows, the README examples and the GitHub demo use `actions/checkout@v7` (Node.js 24). v4 ran on Node.js 20, which GitHub now flags as deprecated.
- The Renovate preset moved to its own repository, `github>magekwik/renovate-config-magento`, and MK010's fix text names it. `github>magekwik/fitcheck//presets/renovate/magento` still works: it now extends the new preset.

## [1.0.2] - 2026-12-02

### Fixed

- The Bitbucket pipe repository's `bitbucket-pipelines.yml` is valid again: two script lines contained `: ` and were read as YAML maps, so Bitbucket refused to run the pipeline and the pipe image was never pushed to Docker Hub. A test now checks every script entry in the shipped CI files.

## [1.0.1] - 2026-12-02

### Fixed

- The GitLab component project's own pipeline now passes the Code Quality report to its verify job, so the 1.0.x tag creates the CI/CD Catalog release. The component itself is unchanged.

## [1.0.0] - 2026-12-02

### Added

- Project scaffold: Composer package, `bin/magekwik-fitcheck` (alias `bin/fitcheck`), PHPUnit, PHPStan and PHP-CS-Fixer setup, CI on PHP 8.1 to 8.5.
- Compatibility matrix generated from Adobe's system requirements source (`tools/sync-matrix.php`), with lifecycle dates, PHP and service end of life dates, the Mage-OS mapping, and metapackage data from mirror.mage-os.org (`tools/sync-metapackages.php`). JSON Schemas for the matrix and the end of life data.
- Detectors: Magento version and edition from `composer.lock` (Open Source, Adobe Commerce, Adobe Commerce on Cloud, Mage-OS); stack versions from Dockerfiles, Compose files, GitHub Actions, GitLab CI, Bitbucket Pipelines, `.magento.app.yaml` and `.magento/services.yaml`, DDEV, Warden, `composer.json`, `.php-version`, `.tool-versions` and declared environments.
- Checks MK001 to MK007 and MK010, MK005 readiness mode, and MK009 behind `--advisories`.
- Base against head diff from Git (`--base-ref`), a lock file (`--base-lock`) or a directory (test only).
- Verdict engine, exit codes, `.magekwik-fitcheck.yml` with ignore rules, expiry, severity overrides and declared environments.
- Reporters: text, Markdown and JSON, with `docs/report.schema.json`.
- Commands: `check`, `scan`, `readiness`, `matrix:show`, `data:update`, `init`.
- PHAR build (Box), Docker image, release workflow.
- Platform reporters `github` (annotations, job summary, step outputs, sticky PR comment with a read-only token fallback), `gitlab` (Code Quality report, optional MR note) and `bitbucket` (Code Insights report and annotations through the Pipelines proxy, optional PR comment), and `--reporter=auto`.
- `fitcheck-ci` entrypoint in the image, shared by all wrappers: makes the base ref available and runs `check` (or `scan` outside a PR).
- GitHub Action (`wrappers/github`, root `action.yml`), Bitbucket Pipe (`wrappers/bitbucket`), GitLab CI/CD component and legacy template (`wrappers/gitlab`), and a dogfood workflow.
- Renovate preset (`presets/renovate/magento.json`) and Dependabot snippet (`presets/dependabot/magento.yml`), linked from MK010.
- Demo repository builder (`tools/demo-repo.sh`, `docs/demo-repos.md`) and wrapper releases in the release workflow (`tools/set-version.php`).

[Unreleased]: https://github.com/magekwik/fitcheck/compare/v1.3.1...HEAD
[1.3.1]: https://github.com/magekwik/fitcheck/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/magekwik/fitcheck/compare/v1.2.2...v1.3.0
[1.2.2]: https://github.com/magekwik/fitcheck/compare/v1.2.1...v1.2.2
[1.2.1]: https://github.com/magekwik/fitcheck/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/magekwik/fitcheck/compare/v1.1.3...v1.2.0
[1.1.3]: https://github.com/magekwik/fitcheck/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/magekwik/fitcheck/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/magekwik/fitcheck/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/magekwik/fitcheck/compare/v1.0.2...v1.1.0
[1.0.2]: https://github.com/magekwik/fitcheck/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/magekwik/fitcheck/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/magekwik/fitcheck/releases/tag/v1.0.0
