# MageKwik FitCheck for GitLab

A CI/CD component that checks Magento 2 dependency and stack changes against Adobe's compatibility matrix and gives every merge request one verdict: Safe, Review or Blocked.

## Usage

```yaml
include:
  - component: $CI_SERVER_FQDN/magekwik/fitcheck/check@1
    inputs:
      fail-on: blocked
```

On GitLab.com `$CI_SERVER_FQDN` is `gitlab.com`. Components need GitLab 17.0 or later (16.10 or later for `$CI_SERVER_FQDN`); self-managed instances can mirror this project. For GitLab before 15.11, use the [legacy template](#older-gitlab).

The job runs in merge request pipelines and on the default branch. The default-branch run gives the Code Quality widget the baseline it compares with.

Or let `init` add it for you, with the config your store needs, from the repository root:

```bash
docker run --rm -it -u "$(id -u):$(id -g)" -v "$PWD:/app" ghcr.io/magekwik/fitcheck:1 init
```

See [docs/setup.md](https://github.com/magekwik/fitcheck/blob/main/docs/setup.md).

## What you get

- The text report in the job log.
- A Code Quality report (`gl-code-quality-report.json`) in the merge request widget. Available on every tier.
- With `MAGEKWIK_GITLAB_TOKEN` set: one merge request note, updated on every push. The CI job token cannot post notes, so this needs an access token with the `api` scope, added as a masked CI/CD variable. On GitLab.com, project and group access tokens need Premium or Ultimate; on Free, use a personal access token (ideally of a bot account that is a Reporter on the project). Safe merge requests without an earlier note get none.

## Inputs

| Input | Default | Meaning |
| --- | --- | --- |
| `stage` | `test` | Stage the job runs in |
| `fail-on` | `blocked` | `blocked`, `review` or `never` |
| `working-directory` | `.` | Magento project directory inside the repository |
| `command` | `check` | `check` compares the merge request with its base (scans on the default branch); `scan` always reports the repository as it stands |
| `args` | | Extra flags, for example `--strict --advisories` |
| `image` | `ghcr.io/magekwik/fitcheck:1` | Image to run |

## Older GitLab

For instances without components or inputs (before 15.11), include the plain template and set CI/CD variables instead of inputs:

```yaml
include:
  - remote: 'https://gitlab.com/magekwik/fitcheck/-/raw/1.2.2/legacy/magekwik-fitcheck.gitlab-ci.yml'

variables:
  FITCHECK_FAIL_ON: review
```

Variables: `FITCHECK_IMAGE`, `FITCHECK_COMMAND`, `FITCHECK_WORKING_DIR`, `FITCHECK_FAIL_ON`, `FITCHECK_ARGS`.

## Privacy

Runs in your runner. No code leaves it. More at https://github.com/magekwik/fitcheck.

Magento and Adobe Commerce are trademarks of Adobe. This project is independent.
