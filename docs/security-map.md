# FitCheck Security: entry-point map and audit

`security:map` lists every place where a request from outside reaches code in a store's custom modules (`app/code`) and private modules (paid extensions, Adobe Marketplace, vendor portals), with the auth level each one needs. It is stages 1 and 2 of the [FitCheck Security build brief](FitCheck%20Security%20Build%20Brief.md) and the free tier of that product.

It is static and offline: files are read and parsed, never run, and nothing goes over the network. It never fails a build.

## Run it

```bash
magekwik-fitcheck security:map --working-dir=magento
magekwik-fitcheck security:map -d magento --reporter=markdown       # the job summary
magekwik-fitcheck security:map -d magento --reporter=json           # entrypoints.json on stdout
magekwik-fitcheck security:map -d magento --output-dir=fitcheck-security
```

`--output-dir` writes `inventory.json` (stage 1), `entrypoints.json` (stage 2) and `summary.md`.

**Private modules are only mapped when `vendor/` is installed.** Most store repos do not commit `vendor/`, so in CI run Composer first, with your own auth secrets and without running any package code:

```yaml
- run: composer install --no-scripts --no-plugins --no-interaction
  working-directory: magento
  env:
    COMPOSER_AUTH: ${{ secrets.COMPOSER_AUTH }}
- uses: magekwik/fitcheck@v1
  with:
    command: security:map
    working-directory: magento
- uses: actions/upload-artifact@v4
  with:
    name: fitcheck-security
    path: fitcheck-security/
```

Without `vendor/`, custom modules are still mapped, the private modules are listed by name as "not mapped", and core and public entry points are not counted. The summary says so; it never shows a missing module as zero exposure.

## Origins

| Origin | Rule |
| --- | --- |
| custom | Anything under `app/code` |
| private | A Composer package not from packagist.org and not a `magento/*` or `mage-os/*` package. This includes Adobe Marketplace extensions, which come from repo.magento.com like core does |
| public | A package whose `notification-url` in `composer.lock` is packagist.org |
| core | A `magento/*` or `mage-os/*` package |

Custom and private entry points are listed one by one. Core and public ones are counted. A core entry point is also listed when a custom or private plugin or preference is attached to it.

## Entry types and auth levels

| Type | Read from | Auth level |
| --- | --- | --- |
| REST route | `etc/webapi.xml` | The lowest any listed resource allows: `anonymous`, then `self` (customer), else admin. Handler resolved through `di.xml` preferences |
| Frontend controller | `etc/frontend/routes.xml` and `Controller/**` | Anonymous unless the class or a parent stops logged-out visitors: implements `Magento\Customer\Controller\AccountInterface`, has an `if` on `authenticate()`, or has `if (!...isLoggedIn())` that returns, throws or redirects. Calling `isLoggedIn()` to pick a branch does not count, and neither does `authenticate()` with its result ignored (it only sets a redirect; the action goes on) |
| Custom router | `Magento\Framework\App\RouterList` items in `di.xml` | Anonymous: `match()` runs on every unclaimed storefront URL |
| GraphQL operation | `type Query` and `type Mutation` in `etc/schema.graphqls`, with `@resolver` | Customer when the resolver or a parent calls `getUserId()`, `getIsCustomer()` or `getUserType()`, or throws `GraphQlAuthorizationException`. When the resolver calls a public method of a constructor dependency that throws an `*AuthorizationException` (a custom guard such as `assertAuthorized()`), the level is admin if that class calls `isAllowed()` or `getIsAdmin()` or names an admin user type, else customer. Otherwise anonymous; unknown when the resolver source is not available |
| Admin controller | `etc/adminhtml/routes.xml` and `Controller/Adminhtml/**` | Admin when the class extends `Magento\Backend\App\AbstractAction`. Unknown when it is known not to, because Magento's admin login check is a plugin on that class |
| Plugin | `<plugin>` in `di.xml` (global, frontend, webapi_rest, graphql) on a handler an anonymous or customer request reaches | The level of that route. Core routes come from the map itself, or from `data/security/core-surface.json` when `vendor/` is not installed |
| Page output plugin | `<plugin>` in `di.xml` (global, frontend) on a core method that builds or sends the storefront page, listed in `data/security/flag-rules.json` (`output_hooks`), such as `LayoutInterface::getOutput()` or `AbstractBlock::toHtml()` | Anonymous: it runs for every visitor, on HTML that can hold visitor-supplied text |
| Observer | `events.xml` (global, frontend, webapi_rest, graphql) on an event in `data/security/guest-events.json` | Anonymous |
| Script under pub/ | Any `.php` under `pub/` that Magento does not ship | Anonymous |
| Web application under pub/ | A known application committed under `pub/` (`bundled_apps` in `flag-rules.json`; WordPress so far), found by a marker file and listed once with its version and flag `bundled_app`. Its own PHP files are not listed one by one, except in its upload folders (`wp-content/uploads`), where they get `upload_dir_php`. FitCheck does not check online whether the version is the latest | Anonymous |
| Cron job, queue consumer | `etc/crontab.xml`, `etc/queue_consumer.xml` | Second order: listed, not in the headline count. Which tables they read is traced in stage 3 |
| Template filter call | `->filter()` on the CMS, email or widget template filter | Unknown until stage 3 links it to its caller |

Flags on an entry:

| Flag | Meaning |
| --- | --- |
| `csrf_exempt` | `validateForCsrf()` returns `true` unconditionally |
| `webhook` | Anonymous route whose URL or class looks like a webhook or payment callback |
| `no_signature_check` | Webhook whose class, parents and constructor dependencies show no HMAC, signature or secret check |
| `missing_admin_resource` | Admin controller with no `ADMIN_RESOURCE` of its own, so any admin user can call it |
| `isallowed_true` | `_isAllowed()` returns `true` |
| `not_backend_action` | Under an admin URL but not a backend action, so the admin login check may not run. Found without `vendor/` when the class and its parents extend nothing |
| `upload_dir_php` | PHP file in `pub/media` or `pub/static` |
| `state_change_on_get` | Storefront controller that accepts GET (or any method) and calls a method that changes data (`delete…`, `save…`, `cancel…`, `place…` and others in `flag-rules.json`) with no form key check in the class. Magento checks the form key only on POST, so a link can make a logged-in visitor do it (CSRF) |
| `admin_state_change_on_get` | The same on an admin controller. The admin secret URL key, on by default, is then the only CSRF guard |
| `auth_off_by_default` | Anonymous handler whose access check (token, 401, "not allowed") sits inside an `if` on a setting, the action's work comes after that `if`, and that setting is missing or `0` in the module's `etc/config.xml` defaults. When the whole action is inside the `if`, the setting switches the action off too, so it is not flagged. `extra.setting` names it |
| `unfiltered_read` | Anonymous REST GET on a repository, or GraphQL query that reads records, with no status, active, published, visibility or store filter in the methods it reaches (three calls deep) and no plugin on the service. A check-this flag: some public reads are meant to return everything |
| `discloses_platform` | Anonymous REST or GraphQL handler that reads the Magento version or edition, or module versions |
| `tls_verify_off` | A path from the entry point (four calls deep, constructors included) sets `CURLOPT_SSL_VERIFYPEER` or `CURLOPT_SSL_VERIFYHOST` to a literal false or 0, or `verify => false`. A value from config is not flagged |
| `forwards_request` | Anonymous controller or REST route that reads the whole request body (`getPostValue()`, `getParams()`, `getContent()` with no argument) and, within four calls, sends data to another server, with no signature or secret check on the way |
| `path_from_url` | Anonymous entry point, page output plugins included, that builds a file path by prefixing or replacing a URL with a folder (six calls deep), with no `realpath()`, `basename()`, `..` check or `assert…Path()` on the way |
| `no_owner_check` | Anonymous or customer entry point that loads an order, cart, customer, address, payment, pairing or similar record by an ID from the request or a request object (two calls deep), with no owner comparison (`getCustomerId()` against the caller), owner check method, masked ID, or key or signature check. IDs taken from the session's own quote or order do not count, nor a variable whose every assignment reads the session or the logged-in user, a parameter that `webapi.xml` forces from the token, or a lookup that also passes a customer or owner ID. `extra.owner_lookup` shows the call that was flagged |
| `customer_bound` | REST route that forces the customer ID from the token |
| `extended` | Core entry point with custom or private plugins attached |
| `preference_override` | Core handler replaced by a custom or private preference |

In the markdown summary, flagged entries are grouped under **Worth a look**, except `state_change_on_get` and `admin_state_change_on_get`, which sit in a collapsed **To review** list below it: on real stores they ran to dozens (storefront) and up to 188 (admin) per store, many by design (payment gateway returns, unsubscribe links). They are still risky flags for the pull request gate, so a new one fails it.

An entry whose handler cannot be resolved to a class and method is kept with `resolved: false` and the reason. Disabled modules (`0` in `app/etc/config.php`) are listed separately and not mapped. A module missing from `config.php` is mapped, because `setup:upgrade` enables it on the next deploy.

## Limits

- Auth levels are decided from code patterns, not by running the store. When in doubt the map reports more exposure, not less.
- The webhook signature check is a name search; read the flagged class before acting on it.
- Routes added at runtime (URL rewrites, CMS pages, routers that dispatch to other modules' actions) are reached through the routers listed in the map, not listed one by one.

## Audit: slices and the AI auditor (stages 3 and 4)

```bash
magekwik-fitcheck security:audit -d magento                                  # stages 1 to 3, offline: writes slices.json
FITCHECK_AI_COMMAND='<model command>' magekwik-fitcheck security:audit -d magento --max-slices=50   # adds stage 4
```

Files in `--output-dir` (default `fitcheck-security/`): `inventory.json`, `entrypoints.json`, `summary.md`, `slices.json`, and after stage 4 `findings.json`, `report.md` and `findings.sarif`.

**Stage 3, the slicer**, is static and offline. For each custom or private entry point that an anonymous or customer request reaches (admin entry points are out of scope), it follows calls from the handler for up to 6 levels (`--depth`): `$this->method()`, calls on typed properties and parameters, Magento factories (`FooFactory::create()` builds `Foo`), declared return types, static calls, and `di.xml` preferences. It only follows calls into custom and private code. Every method on the way is checked against the sink catalogue in `data/security/sinks.yaml`; the methods on a path to a sink become the slice, with line numbers. Entry points that reach no sink are listed as `no_sink`; unresolved ones as `skipped`.

**Stage 4, the auditor**, runs only when you give it a model command (`--ai-command` or `FITCHECK_AI_COMMAND`) and `--offline` is not set. It sends **one slice at a time**, never the repository, to that command on stdin and reads one JSON answer on stdout. Every answer is checked against `data/security/audit-response.schema.json`, and its sink line must be a line the model was shown; a bad answer is retried once with the problems listed, then recorded as an error. Findings are **candidates**: severity stays `unconfirmed` until a finding is reproduced, or a person marks it `confirmed` in the baseline (below).

The model command is yours to choose: any CLI that reads a prompt on stdin and prints the model's answer works. The Claude Code CLI in print mode with no tools (`--output-format json --tools ""`) is one option; with its JSON output, `findings.json` also records the cost per run. Install and authenticate the CLI in your job as its own documentation describes. The Docker image does not include a model CLI, so the Action runs stages 1 to 3 only; run the PHAR in a normal job for stage 4.

**Sending code to a model is your decision.** Only the slice text leaves the runner, and only to the command you named. Check that your model provider's terms and your extension licences allow it.

SARIF upload to GitHub code scanning works on public repositories and on private ones with a GitHub Code Security licence. `report.md` carries the same content for everyone else.

## Pull requests: baseline and gate

Running every slice through a model on every pull request is slow and costly. A baseline avoids it.

1. **Once, on the main branch**, write the baseline and commit it:

   ```bash
   FITCHECK_AI_COMMAND='<model command>' magekwik-fitcheck security:audit -d magento --update-baseline
   git add .fitcheck/security-baseline.json
   ```

   Without a model command (or with `--offline`) the baseline still records the entry points and slice fingerprints, and the AI verdicts are filled in the next time it is updated with one.

2. **On each pull request**, compare with it:

   ```bash
   magekwik-fitcheck security:audit -d magento --baseline=.fitcheck/security-baseline.json --fail-on-new
   ```

   The map and slicer run in full (seconds, no model). Each slice has a fingerprint of its code; an unchanged slice keeps its baseline verdict, and only new or changed slices go to the model. A pull request that touches no reachable path makes no model calls.

3. **Update the baseline** on a schedule (weekly, or when `composer.lock` changes) with `--update-baseline`. That run also audits unchanged slices the baseline never audited, and every slice when the sink catalogue, prompt or depth changed.

**What fails the check** (exit 1, only with `--fail-on-new`):

- a new URL (controller, router, REST route, GraphQL operation, stray script or web application under `pub/`) in a custom or private module that anyone can call without logging in. A new plugin or observer adds no URL, so it fails the check only with a risky flag or a finding;
- a new entry point of any kind with a risky flag (CSRF switched off, no `ADMIN_RESOURCE`, `_isAllowed()` returning true, an admin URL that is not a backend action, a webhook with no visible signature check, a PHP file in `pub/media` or `pub/static`, a GET action that changes data without a form key, an access check off by default, an anonymous read with no visibility filter, a version disclosure, TLS checks switched off, an open relay, a file path from a URL, a private record loaded with no owner check);
- an existing entry point that got weaker: a lower auth level (admin or customer to anyone) or a new risky flag;
- a new candidate finding.

Everything already in the baseline is listed but does not fail. Changed slices the AI did not review (no model command, or `--max-slices` reached) are listed under "Changed code the AI did not review" and do not fail: review them by hand.

**Accepting a change.** If the new entry point or finding is intended, run `--update-baseline` in the branch and commit the file, so the reviewer sees the change to the baseline in the pull request. To record a decision, edit `decisions` in the baseline by hand, keyed by a finding fingerprint or an entry point ID (both are in the report):

```json
"decisions": {
    "8b9e4d771ab83fa6": {"status": "false_positive", "note": "id is cast to int in the repository"},
    "ep-77ff7b944ddc": {"status": "accepted", "note": "public search endpoint"}
}
```

`false_positive` and `accepted` stop an item failing the check; `confirmed` marks a finding as real (its severity in `findings.json` becomes `confirmed`). Decisions are kept when the baseline is updated.

**What the baseline holds:** entry point IDs, routes, modules, auth levels and flags; a fingerprint per slice; the AI verdict and finding text (class, file, line, explanation, fix). No source code. It does list the store's weak spots, so keep it in a private repository. It must be made the same way as the pull request runs: if one has `vendor/` installed and the other does not, private modules are not compared and the report says so.

**After upgrading FitCheck.** The baseline records the map rules version it was made with (`map_rules_version`; baselines from 1.2.0 have none and count as version 1). When a newer FitCheck rates an existing entry point lower because its rules changed (a new flag, a login check it no longer trusts), the pull request lists it under "Rated lower by newer map rules" but does not fail on it. New entry points and new findings still fail as usual. Run `--update-baseline` on the main branch after upgrading to compare with the new rules.

Output: `comparison.json` in `--output-dir`, and the comparison at the top of `report.md` (which the Action writes to the job summary). In the Action, pass the flags with `args: --baseline=.fitcheck/security-baseline.json --fail-on-new`; the job fails only when the CLI exits 1.

## Benchmark

`tests/fixtures/security/benchmark` has 24 modules: for each of the 12 sink classes, one vulnerable module and one guarded module that looks risky. `expected.json` says which is which. The unit tests check that the slicer reaches the right sink class in all 24 (no model needed). `php tools/security-benchmark.php --ai-command='...'` runs the auditor on them and reports recall, false positives and schema errors; it costs model time, so it is not part of `composer test`. Results are recorded in `docs/security-benchmark.md`.

## Data files

- `data/security/core-surface.json`: generated by `php tools/sync-core-surface.php <magento-project-with-vendor>`. Regenerate it for each new Magento minor release.
- `data/security/sinks.yaml`: the sink catalogue, versioned. New sinks need no code change when an existing matcher kind fits.
- `data/security/audit-response.schema.json`: the shape every auditor answer must have.
- `data/security/baseline.schema.json`: the shape of `.fitcheck/security-baseline.json`; a baseline that does not match is refused with the reason.
- `data/security/guest-events.json`: hand-kept list; each event name was found in Magento 2.4.9 source before it was added.
- `data/security/flag-rules.json`: the patterns behind `state_change_on_get`, `auth_off_by_default`, `unfiltered_read`, `discloses_platform`, `tls_verify_off`, `forwards_request`, `path_from_url`, `no_owner_check` and the page output plugins. Hand-kept; the page output methods were checked in magento/framework 103.0.9.
