# Bitbucket Pipelines Pipe:  MageKwik FitCheck

Check Magento 2 dependency and stack changes against Adobe's compatibility matrix, and report Safe, Review or Blocked on every pull request in Code Insights.

## YAML Definition

Add the following snippet to the script section of your `bitbucket-pipelines.yml` file:

```yaml
- pipe: magekwik-hq/fitcheck-pipe:1.3.1
  variables:
    # FAIL_ON: '<string>' # Optional
    # WORKING_DIR: '<string>' # Optional
    # COMMAND: '<string>' # Optional
    # EXTRA_ARGS: '<string>' # Optional
    # BITBUCKET_ACCESS_TOKEN: '<string>' # Optional
    # DEBUG: '<boolean>' # Optional
```

## Variables

| Variable | Usage |
| --- | --- |
| FAIL_ON | When the step fails: `blocked`, `review` or `never`. Default: `blocked`. |
| WORKING_DIR | The Magento project directory inside the repository. Default: `.`. |
| COMMAND | `check` compares the pull request with its destination branch (and scans outside a pull request); `scan` reports the repository as it stands. Default: `check`. |
| EXTRA_ARGS | Extra flags, for example `--strict --advisories`. Default: none. |
| BITBUCKET_ACCESS_TOKEN | A repository access token with Repositories: Read and Pull requests: Write, for the **FitCheck · Compatibility** line in the pull request's builds and one sticky pull request comment. Default: none (Code Insights only). |
| DEBUG | Turn on extra output. Default: `false`. |

## Details

MageKwik FitCheck reads `composer.lock`, Dockerfiles, Compose files, CI config and hosting config, and compares them with Adobe's published system requirements for the exact Magento version the repository runs. It works with Magento Open Source, Adobe Commerce and Mage-OS.

In a `pull-requests` pipeline the pipe fetches the destination branch and judges only what the pull request changes: problems that are already on the destination branch make the result Review, never Blocked.

Results appear as a Code Insights report on the commit, with annotations on the files that need a change. The report is sent through the Pipelines proxy, so no credentials are needed. With `BITBUCKET_ACCESS_TOKEN` the pipe also keeps one comment on the pull request up to date.

With `BITBUCKET_ACCESS_TOKEN` the pipe also adds a named line to the pull request's builds, **FitCheck · Compatibility**, with the verdict and counts (for example `Review · Magento Open Source 2.4.9 · 0 errors, 1 warning`), linking to the pipeline step. `security:audit` adds **FitCheck · Security** the same way when it runs in Bitbucket Pipelines with the token set (`BITBUCKET_ACCESS_TOKEN="$FITCHECK_ACCESS_TOKEN" magekwik-fitcheck security:audit ...`). The Pipelines proxy does not accept these lines, so without the token each step prints one notice; the check itself runs and passes or fails the same.

Everything runs inside your pipeline. No code leaves it.

## Prerequisites

- A Magento 2 repository with `composer.lock` committed.
- For the builds line and the pull request comment: a repository access token with Repositories: Read and Pull requests: Write, stored as the secured repository variable `FITCHECK_ACCESS_TOKEN`. An unset variable is ignored.

Fastest setup: from the repository root, `docker run --rm -it -u "$(id -u):$(id -g)" -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 init` adds this step to `bitbucket-pipelines.yml` and writes the config your store needs. See [docs/setup.md](https://github.com/magekwik/fitcheck/blob/main/docs/setup.md).

## Examples

Basic example, in a pull request pipeline:

```yaml
pipelines:
  pull-requests:
    '**':
      - step:
          name: MageKwik FitCheck
          script:
            - pipe: magekwik-hq/fitcheck-pipe:1.3.1
```

Advanced example, with all variables:

```yaml
pipelines:
  pull-requests:
    '**':
      - step:
          name: MageKwik FitCheck
          script:
            - pipe: magekwik-hq/fitcheck-pipe:1.3.1
              variables:
                FAIL_ON: 'review'
                WORKING_DIR: 'src'
                COMMAND: 'check'
                EXTRA_ARGS: '--strict'
                BITBUCKET_ACCESS_TOKEN: $FITCHECK_ACCESS_TOKEN
                DEBUG: 'true'
```

Until the pipe is listed by Atlassian, use the Docker form, which works for everyone:

```yaml
            - pipe: docker://magekwik/fitcheck-pipe:1.3.1
```

## Support

Report problems and false results at https://github.com/magekwik/fitcheck/issues with the pipeline log (the report contains no code or secrets). Magento and Adobe Commerce are trademarks of Adobe; this project is independent.
