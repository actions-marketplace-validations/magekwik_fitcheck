# Roadmap

Decision (1 Dec 2026): build the free checker now. Agency validation runs in parallel and only gates the paid layer. Worst case, the free tool stays a lead generator for MageKwik.

Week numbers assume 10 to 12 hours a week. Each phase has a gate. Do not start the next phase until the gate is met.

## Phase 0: Scaffold (week 1)

Goal: an empty but real project that builds, tests and ships.

- [x] Repo `magekwik/fitcheck`, licence (MIT for code, CC BY 4.0 for data), `CONTRIBUTING.md`, docs from this pack
- [x] `composer.json` (PHP >=8.1, `symfony/console`, `symfony/yaml`, `composer/semver`), PSR-4 `Magekwik\FitCheck\`
- [x] PHPUnit, PHPStan (max level that passes), PHP-CS-Fixer, GitHub Actions CI on PHP 8.1 to 8.5
- [x] Fixture stores in `tests/fixtures/stores/` (see `docs/08-testing-release.md`)
- [x] `data/matrix.json` v1 generated from Adobe's requirements page by `tools/sync-matrix.php`, reviewed by hand against the page
- [x] `bin/magekwik-fitcheck` with `--version` and `matrix:show`
- [x] Box config that produces `magekwik-fitcheck.phar`; Dockerfile that produces the image

**Gate 0:** CI green on all fixtures; `matrix:show 2.4.8-p5` prints values that match Adobe's page.

## Phase 1: CLI core (weeks 1 to 3)

Goal: correct verdicts on real stores, from the command line.

- [x] Detectors: Magento version and edition from `composer.lock`; stack versions from every source in `docs/02-architecture.md`
- [x] Checks MK001, MK002, MK003, MK004, MK005, MK006, MK007, MK010 (specs in `docs/03-checks.md`)
- [x] Verdict engine and exit codes
- [x] Reporters: `text`, `markdown`, `json` (contract in `docs/06-output-contract.md`)
- [x] `check` (diff mode), `scan`, `readiness`, `data:update`, `init`
- [x] `.magekwik-fitcheck.yml` config with ignore rules and declared environments
- [x] Stale-data and unknown-version handling: never report Safe on missing data
- [x] PHAR and Docker image published from CI on tag

**Gate 1:** right verdict on 5 real store repos (thingstoall, the d89 demo store, and 3 others), with zero false Blocked. Record each run in `docs/field-tests.md`.

Met on 2026-12-02: 5 stores, 0 false Blocked (`docs/field-tests.md`).

## Phase 2: Wrappers and launch (weeks 3 to 5)

Goal: three-line install on each platform, and people finding it.

- [x] GitHub Action (Docker container action), job summary, sticky PR comment, annotations; Marketplace listing
- [x] Bitbucket Pipe, Code Insights report through the Pipelines proxy, optional PR comment
- [x] GitLab CI/CD component, Code Quality artifact, optional MR note; CI/CD Catalog listing
- [x] Renovate preset `magekwik/renovate-config-magento` and a Dependabot snippet, linked from MK010
- [x] Docs site (one page per check with the fix), demo repo with a bad PR on purpose
- [x] Open data repo `magekwik/fitcheck-data` with the matrix JSON and its schema
- [ ] Launch: magekwik.com post, LinkedIn, Mage-OS Discord, Magento Stack Exchange answers, awesome-magento2 PR
- [ ] Agency calls with the working tool (script in `docs/09-launch-validation.md`)

**Gate 2 (the money gate):** 50 repos running it, or 10 agencies using it. Count with opt-in pings only, plus Marketplace installs and Docker pulls.

## Phase 3: Hosted MVP, MageKwik FitCheck Cloud (weeks 6 to 10)

Goal: first paying agencies.

- [ ] `MAGEKWIK_API_KEY` upload of findings JSON from the CLI
- [ ] API and Postgres store for orgs, stores, runs and findings
- [ ] Readiness score per store for the next patch and the next minor
- [ ] Release radar: alert when Adobe or a used module ships a release, with the verdict attached
- [ ] Agency dashboard: all client stores, version, support end date, blockers
- [ ] White-label monthly PDF report
- [ ] Stripe billing: Store and Agency plans; private repo gating (1 free private repo)
- [ ] Run every MageKwik care plan store on it

**Gate 3:** 5 paying agencies and £1,500 MRR.

## Phase 4: Builds and AI

Goal: prove a change, then fix it.

- [ ] MK008 override diff: plugins, preferences and template overrides on core files that changed between two Magento versions
- [ ] Build runners on Hetzner: `composer install`, `setup:upgrade`, `setup:di:compile`, Playwright smoke tests
- [ ] AI fix PRs for Blocked and Review findings, built on the MageKwik Magento toolkit
- [ ] Forge app for Bitbucket and a GitHub App for one-click onboarding
- [ ] Security scanner findings in the same dashboard
- [x] FitCheck Security Phase 1, entry-point map (`security:map`), built 2026-12-09 ahead of this phase because it is static and free
- [x] FitCheck Security Phase 2, slicer and AI audit (`security:audit`), built 2026-12-09 at Kishore's request; the model is the user's own command
- [x] FitCheck Security pull request gate (`--baseline`, `--fail-on-new`), built 2026-12-14 without billing. The reproducer (brief Phase 3) is deferred; next is a real-world benchmark of disclosed bugs
- [x] FitCheck Security real-world benchmark, 2026-12-14: 20 advisories in 16 open-source extensions (`docs/security-benchmark.md`). Its gaps were then filled with static rules (`data/security/flag-rules.json`): after two rounds, 12 of 12 in-scope advisories are caught without AI, and 11 of 16 bug-introducing pull requests fail the gate without a model call (the other 5 need an admin login)

**Gate 4:** fix PRs merged without edits in at least half of cases.

## Not doing (for now)

- A Magento module. This is a CI tool, not something installed in the store.
- Auto-merge. The tool gives a verdict; people merge.
- WordPress. Separate product.
- Self-hosted Bitbucket Data Center and GitLab self-managed specifics beyond what works out of the box.
