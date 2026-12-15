# Set up a store

One command, run once per store, sets up MageKwik FitCheck. Commit what it writes and every pull request is checked from then on.

```bash
cd your-store-repository
docker run --rm -it -u "$(id -u):$(id -g)" -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 init
```

Then run the three `git` commands it prints (add, commit, push).

You need Docker, or PHP 8.1 or newer with the PHAR (`php magekwik-fitcheck.phar init`, see [usage](usage.md#install)). Nothing else, and no account.

## What init does

| Step | File | What happens |
| --- | --- | --- |
| 1. Config | `.magekwik-fitcheck.yml` in the Magento project | Records your local stack from files Git does not track, and the production versions you confirm |
| 2. CI | `.github/workflows/magekwik-fitcheck.yml`, `.gitlab-ci.yml` or `bitbucket-pipelines.yml` at the repository root | Adds the MageKwik FitCheck step for the platform it detects |
| 3. Update bot | `renovate.json` (or another Renovate config) | Adds the Magento preset when the store already uses Renovate. Never adds a bot |

It prints one line per file: `wrote`, `updated`, `kept` (already set up) or `to do` (a change you make yourself, with the text to add). At the end it prints the `git` commands for the files it changed, and the optional token for comments on your platform.

It runs on your machine and makes no network calls. Nothing is sent anywhere.

## 1. The config file

CI only sees what is in Git. Most Magento stores keep their local stack in a file Git ignores, usually Warden's `.env`, which also holds tokens. Without a version for PHP and the database, every pull request is Review, because the tool never reports Safe on missing data.

`init` reads that file on your machine and copies **the version numbers only** into the config:

```yaml
environments:
  # Your local stack, copied from .env, which Git does not track, so CI cannot read it.
  # Judged one severity level lower than production. Run init --force again after changing it.
  local:
    php: "8.4"
    opensearch: "3.1"
    mariadb: "11.4"
```

- Read from: Warden's `.env` (`PHP_VERSION`, `MYSQL_DISTRIBUTION_VERSION` or `MARIADB_VERSION`, `OPENSEARCH_VERSION`, `ELASTICSEARCH_VERSION`, `REDIS_VERSION`, `VALKEY_VERSION`, `RABBITMQ_VERSION`, `VARNISH_VERSION`, `COMPOSER_VERSION`), `.ddev/config.yaml`, `docker-compose.override.yml` and the other local files listed in [usage](usage.md#where-versions-are-read-from). Other keys, such as tokens and passwords, are never copied.
- Only files Git cannot see are copied. If your `.env` is committed, CI already reads it, and `init` says so instead of copying it. When Git cannot read the repository where `init` runs (for example a git worktree mounted into Docker, whose `.git` points outside the mount), `init` cannot tell: it copies the versions and says so in its output and in the file. If your `.env` is committed, delete `environments.local`.
- Local versions are judged one severity level lower than production, the same as when CI reads the file itself.

**Production versions** are written only when you confirm them. With `-it` (a terminal), `init` asks for each service and offers the value it found, with the file it came from:

```
Which versions does production run? Enter accepts the value in brackets; type "-" to skip a service.
  PHP [8.4, from .env]: 8.3
  MariaDB [11.4, from .env]:
```

Enter accepts the offer, a version replaces it, and `-` skips the service. Without a terminal (`docker run` without `-it`, or in a script), it asks nothing and leaves a commented `production:` block with what it found, for you to fill in. A guess about production is never written as a fact.

If `.magekwik-fitcheck.yml` exists, it is kept. `--force` replaces it.

## 2. The CI step

The platform comes from the CI files already in the repository (`.github/workflows/`, `.gitlab-ci.yml`, `bitbucket-pipelines.yml`), else from the host of the `origin` remote. `--platform=github|gitlab|bitbucket` overrides both.

| Platform | No CI file yet | CI file exists |
| --- | --- | --- |
| GitHub | Writes `.github/workflows/magekwik-fitcheck.yml` (the Action, `pull-requests: write` for the comment) | Writes its own workflow file next to yours, unless a workflow already uses MageKwik FitCheck |
| GitLab | Writes `.gitlab-ci.yml` with the CI/CD component | Adds the component to your `include:` list, or adds an `include:` block |
| Bitbucket | Writes `bitbucket-pipelines.yml` with a pull request pipeline running the pipe | Adds a `pull-requests` pipeline under `pipelines:` if there is none |

Edits to an existing file are made as text, so your comments and layout stay as they are. The result is parsed before it is saved. If it would not parse, or the file is laid out in a way `init` does not edit (an `include:` given as a single string, a Bitbucket file that already has `pull-requests` pipelines), the file is left alone and `init` prints the lines to add.

On a GitLab host other than gitlab.com, `init` includes the plain template from gitlab.com instead of the component, because components cannot be included across GitLab instances. Your runners need to reach gitlab.com and ghcr.io.

When the Magento project is in a folder of the repository, run `init` from the repository root with `-d`:

```bash
docker run --rm -it -u "$(id -u):$(id -g)" -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 init -d magento
```

The config goes in `magento/`, the CI file at the root, and the CI step gets `working-directory: magento` (`WORKING_DIR` on Bitbucket, `FITCHECK_WORKING_DIR` with the GitLab template).

`--no-ci` skips this step.

## 3. The update bot

If the store uses Renovate, `init` adds `github>magekwik/renovate-config-magento` to `extends`, so Renovate stops opening pull requests for single Magento modules and for database, search and PHP versions Magento does not support ([the preset](https://github.com/magekwik/renovate-config-magento)). It edits `renovate.json`, `.github/renovate.json`, `.gitlab/renovate.json`, `.renovaterc` and `.renovaterc.json`, keeping their indentation. JSON5 and JSONC files and the `renovate` key in `package.json` can hold comments a rewrite would lose, so for those it prints the line to add.

If the store uses Dependabot, it prints the link to the ignore rules to copy ([presets/dependabot/magento.yml](../presets/dependabot/magento.yml)). Dependabot has no shared presets, and rewriting its YAML would drop your comments.

## After you push

The first pull request shows the result: a check, and on GitHub one comment. For a comment on the other platforms, add one variable:

- **GitLab:** an access token with the `api` scope as the masked CI/CD variable `MAGEKWIK_GITLAB_TOKEN`. Leave Protected unticked: merge request branches are not protected. On GitLab.com Free, use a personal access token.
- **Bitbucket:** a repository access token with Repositories: Read and Pull requests: Write as the secured repository variable `FITCHECK_ACCESS_TOKEN`. The step `init` wrote already passes it, so the pull request's builds get a **FitCheck · Compatibility** line and one comment. Until the variable exists the step runs without them.

Run `init` again at any time. It keeps what is set up, adds what is missing, and changes nothing else. After you change your local stack, run `init --force` to refresh the config (this also replaces any edits you made to it).

## Options

| Option | Meaning |
| --- | --- |
| `-d, --working-dir=DIR` | The Magento project, if it is a folder inside the repository |
| `--platform=NAME` | `github`, `gitlab` or `bitbucket`, when it cannot be detected |
| `--dry-run` | Show what would change and write nothing |
| `--no-ci` | Do not add the CI step |
| `-f, --force` | Replace an existing `.magekwik-fitcheck.yml` |
| `-n, --no-interaction` | Ask nothing, even in a terminal |

## Many stores

For an agency with every client store checked out side by side, one loop sets them all up without questions:

```bash
for d in ~/Repos/*/; do
  [ -f "$d/composer.lock" ] || continue
  (cd "$d" && docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 init --dry-run)
done
```

Check the output, then run it again without `--dry-run`. Fill in `production:` in each config, or run `init` per store with `docker run -it` to be asked.

## Troubleshooting

- **Files owned by root on Linux:** the `-u "$(id -u):$(id -g)"` part runs the container as you. Keep it.
- **Windows PowerShell:** `docker run --rm -it -v "${PWD}:/app" ghcr.io/magekwik/fitcheck:1 init`.
- **"no CI found and the remote host is not GitHub, GitLab or Bitbucket":** the repository has no CI file and no recognisable `origin` remote. Add `--platform=github`, `gitlab` or `bitbucket`.
- **A pull request still says "No PHP runtime found":** the config has no `php` under any environment. Run `init --force` in a terminal (`docker run` with `-it`) and confirm production, or add it by hand.
- **Nothing asked, even with `-it`:** `-n` was passed, or stdin is not a terminal (for example inside a script). Fill in `production:` in the file.
