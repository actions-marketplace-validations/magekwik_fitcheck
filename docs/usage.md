# Usage reference

Everything about installing and running MageKwik FitCheck: install options, CI setup per platform, commands, options, configuration and where versions are read from. For the one-command setup, start with [setup.md](setup.md). Back to the [README](../README.md).

## Install

### PHAR

Needs PHP 8.1 or newer with the `zlib` extension (any Magento 2.4.6+ environment has both).

```bash
curl -fsSLO https://github.com/magekwik/fitcheck/releases/latest/download/magekwik-fitcheck.phar
curl -fsSLO https://github.com/magekwik/fitcheck/releases/latest/download/magekwik-fitcheck.phar.sha256
sha256sum -c magekwik-fitcheck.phar.sha256
php magekwik-fitcheck.phar scan
```

### Docker

```bash
docker run --rm -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 scan
docker run --rm -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 check --base-ref=origin/main
```

### From source

```bash
git clone https://github.com/magekwik/fitcheck.git && cd fitcheck
composer install
bin/magekwik-fitcheck scan --working-dir=/path/to/store
```

`bin/fitcheck` is a short alias for `bin/magekwik-fitcheck`.

## CI

`init` adds the right one of these for you ([docs/setup.md](setup.md)). Each wrapper fetches the base branch itself, runs `check` on pull requests (and `scan` elsewhere), and reports on the platform. Reporter problems (a read-only token, an API that is down) never change the verdict or the exit code.

### GitHub Actions

```yaml
name: MageKwik FitCheck
on: pull_request
permissions:
  contents: read
  pull-requests: write
jobs:
  fitcheck:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
      - uses: magekwik/fitcheck@v1
        with:
          fail-on: blocked
```

Annotations on the diff, the report in the job summary, one sticky PR comment, and outputs `verdict`, `errors`, `warnings`, `introduced-errors`. Dependabot PRs need the `permissions` block above for the comment; fork PRs fall back to the summary. Details: [wrappers/github/README.md](../wrappers/github/README.md).

### GitLab CI/CD

```yaml
include:
  - component: $CI_SERVER_FQDN/magekwik/fitcheck/check@1
    inputs:
      fail-on: blocked
```

A Code Quality report in the merge request widget, and with `MAGEKWIK_GITLAB_TOKEN` (an access token with `api` scope; a personal access token on GitLab.com Free) one merge request note. GitLab before 15.11 has a plain template. Details: [wrappers/gitlab/README.md](../wrappers/gitlab/README.md).

### Bitbucket Pipelines

```yaml
pipelines:
  pull-requests:
    '**':
      - step:
          name: MageKwik FitCheck
          script:
            - pipe: docker://magekwik/fitcheck-pipe:1
```

A Code Insights report with annotations on the commit (no credentials needed), and with `BITBUCKET_ACCESS_TOKEN` (`pullrequest:write`) one pull request comment. Details: [wrappers/bitbucket/README.md](../wrappers/bitbucket/README.md).

### Any other CI

Run the image or the PHAR with `--reporter=auto` (it picks `github`, `gitlab` or `bitbucket` from the environment, else `text`), after fetching the base branch:

```bash
git fetch origin main
docker run --rm -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 check --base-ref=origin/main
```

### Keep the bots in line

Renovate: `"extends": ["github>magekwik/renovate-config-magento"]` ([magekwik/renovate-config-magento](https://github.com/magekwik/renovate-config-magento)). Dependabot: copy the ignore rules from [presets/dependabot/magento.yml](../presets/dependabot/magento.yml). See [MK010](checks/MK010.md).

## Commands

| Command | Use |
| --- | --- |
| `check` | Compare a PR (head) with its base and report what the change breaks |
| `scan` | Report on the repo as it stands, with no diff |
| `readiness --target=2.4.9` | How far the store is from a target Magento version: stack, third-party modules, support status |
| `matrix:show [version]` | Print the requirements the tool knows for a version (`--cloud` for the Cloud table); no version lists them all |
| `data:update` | Fetch the latest matrix data into the cache (`--url` to use another source, `--offline` to do nothing) |
| `security:map` | FitCheck Security: list every entry point an outsider can reach in custom and private modules, with its auth level (`--reporter=text\|markdown\|json`, `--output-dir`). Static and offline; never fails. See [docs/security-map.md](security-map.md) |
| `security:audit` | FitCheck Security stages 1 to 4: map, slice each reachable path to a sink, and with `--ai-command` (or `FITCHECK_AI_COMMAND`) ask a model about each slice. Writes `slices.json`, `findings.json`, `report.md`, `findings.sarif`. With `--baseline=FILE` only new or changed slices are audited, and `--fail-on-new` exits 1 when the branch adds something new; `--update-baseline` writes the baseline. See [docs/security-map.md](security-map.md) |
| `init` | One-time setup: write `.magekwik-fitcheck.yml`, add the CI step, point Renovate at the Magento rules (`-d`, `--platform`, `--dry-run`, `--no-ci`, `--force`). See [docs/setup.md](setup.md) |

## Options for check, scan and readiness

| Option | Meaning |
| --- | --- |
| `-d, --working-dir=DIR` | The store repository (default: current directory) |
| `-r, --reporter=NAME` | `text` (default), `markdown`, `json`, `github`, `gitlab`, `bitbucket` or `auto`. Repeat for several. `text`, `markdown` and `json` take `NAME:FILE` to write to a file |
| `-o, --output=FILE` | Write the last reporter without a file of its own to `FILE` |
| `--fail-on=blocked\|review\|never` | When to exit 1 (default `blocked`) |
| `--strict` | In `check`, count problems already on the base branch in full |
| `--offline` | Make no network calls |
| `--advisories` | Also run MK009: abandoned packages, and Packagist security advisories unless `--offline` |
| `--no-ansi` | No colours (`NO_COLOR` is respected too) |
| `--base-ref=REF` | `check` only: Git ref of the base, for example `origin/main` |
| `--base-lock=FILE` | `check` only: the base `composer.lock`, to compare without Git (stack files are then not compared) |
| `-t, --target=VERSION` | `readiness` only: the Magento version to check against |

## Configuration

Optional `.magekwik-fitcheck.yml` in the repo root. Unknown keys are an error, so typos never switch a rule off silently.

```yaml
fail-on: blocked            # blocked | review | never
strict: false
offline: false
magento:
  version: "2.4.7-p3"       # override detection
  edition: open-source      # open-source | commerce | mage-os
environments:
  production:               # what production runs, when infra is not in the repo
    php: "8.3"
    mariadb: "10.11"
    opensearch: "2.19"
    valkey: "8.1"
  local:                    # your dev stack, when it lives in a file Git ignores (init copies it)
    php: "8.4"              # names local, dev, development, ci, test and testing are judged as such;
    mariadb: "11.4"         # any other name counts as production
ignore:
  - check: MK001
    service: nginx
    reason: "Served by the hosting provider"     # reason is required
  - check: MK005
    package: "acme/module-x"
    reason: "Vendor confirmed support by email"
    until: "2027-03-01"                          # after this date the finding comes back as a warning
paths:
  exclude:
    - dev/tools/**
severity:
  MK006: warning            # per check, or per rule (MK006.php-eol)
```

Command line flags win over the file.

## Where versions are read from

`composer.lock` (Magento version and edition, all packages), `composer.json`, `Dockerfile`s, `docker-compose*.yml` and `compose*.yml`, `.github/workflows/*.yml`, `.gitlab-ci.yml` and its local includes, `bitbucket-pipelines.yml`, `.magento.app.yaml` and `.magento/services.yaml` (Adobe Commerce on Cloud), `.ddev/config.yaml`, Warden's `.env`, `.php-version`, `.tool-versions`, and `environments:` in the config file (production, or local for `local`/`dev`/`development`). Files in `docker-compose.override.yml`, `.ddev/`, Warden and version files count as local development and are judged one severity level lower.

## Data

The compatibility matrix (`data/matrix.json`) is generated from the Markdown source of Adobe's system requirements page by `tools/sync-matrix.php` and is bundled in the PHAR and image. `data:update` stores a newer copy in `$XDG_CACHE_HOME/magekwik-fitcheck` (or `.magekwik-fitcheck-cache/` in the repo). Data older than 120 days makes every report Review until it is updated. Data files are CC BY 4.0.

## Privacy

All checks run in your runner. The only network calls are: `data:update`; Packagist (and the Mage-OS mirror) metadata for `readiness`; Packagist's advisories API with `--advisories`; and, with a platform reporter, the CI platform's own API for comments and reports. They send package names only, and `--offline` turns all of them off. `security:map` makes no network calls at all. `security:audit` sends code slices only to the model command you name, and never with `--offline`. Nothing is uploaded. Reports never contain file contents, secrets or environment variables.
