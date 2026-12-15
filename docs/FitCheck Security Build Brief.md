# FitCheck Security: Build Brief

Dec 9, 2026 · @Kanaka Kishore Kandregula

**Status, 9 December 2026:** Phase 1 (Map) is built as `magekwik-fitcheck security:map` and `command: security:map` in the Action. Phase 2 (Audit) is built as `security:audit`: slicer, sink catalogue, auditor through a model command of the user's choice, `findings.json`, Markdown and SARIF ([docs/security-map.md](security-map.md), results in [docs/security-benchmark.md](security-benchmark.md)). Phases 3 and 4 wait on the decisions in [Review, 9 December 2026](#review-9-december-2026). **14 December 2026:** the Phase 4 pull request gate is built without billing (`security:audit --baseline --fail-on-new`, see [Decisions, 14 December 2026](#decisions-14-december-2026)); Phase 3 (reproducer) is deferred. Corrections made in this brief during the build are marked "(corrected)".

## Purpose and scope

FitCheck Security finds exploitable flaws in the part of a Magento 2 store that no public scanner can see: its custom `app/code` modules and its paid extensions from private vendor repositories. It maps every entry point an outsider can reach, audits only those paths with an AI model, and reports a finding as confirmed only after a working exploit runs against a throwaway instance.

It ships as a security mode inside the existing FitCheck GitHub Action (github.com/magekwik/fitcheck), so it reuses FitCheck's repo integration, PR comments and agency audience.

**Buyers**

- Agencies that maintain Magento 2 stores and carry the liability when one is breached. Primary buyer.
- Merchants who want a one-off audit after an Adobe bulletin or a public breach.
- Buyers and sellers of stores who need a due diligence report.

**In scope**

- Magento Open Source, Adobe Commerce and Mage-OS, 2.4.6 and later
- Custom modules in `app/code` and paid or private modules in `vendor/`
- Flaws reachable without login or with a normal customer account
- GitHub first, then Bitbucket and GitLab

**Out of scope for version 1**

- Magento core and public Packagist extensions, which Sansec already audits
- Malware and skimmer detection on live servers, which is eComscan's ground
- Admin-only flaws, reflected XSS, CSRF and open redirects
- Server and infrastructure hardening

## Evidence for the gap

Private code is where the audit coverage stops. The figures below come from search results gathered on 9 December 2026; the linked pages were not opened in full.

- Sansec's January 2026 AI audit covered the 5,000 most-downloaded Magento 2 extensions on Packagist and reproduced 353 flaws, all exploitable without admin access ([scandiweb summary](https://scandiweb.com/blog/magento-extension-vulnerabilities/), [Sansec write-up](https://sansec.io/research/claude-finds-353-zero-days-packagist)). Paid and custom code was not in that sample.
- `composer audit` reports on a paid extension only when the vendor's own repository publishes advisories ([scandiweb](https://scandiweb.com/blog/magento-extension-vulnerabilities/)).
- Adobe's free Security Scan Tool tests from outside on ports 80 and 443 and, per Sansec, covers core only ([scandiweb](https://scandiweb.com/blog/magento-security-plugins/)).
- Amasty Order Attributes (CVE-2026-53787, unauthenticated file upload) was attacked the day its fix shipped, 12 June 2026 ([Sansec](https://sansec.io/research/amasty-order-attributes-file-upload)).
- A Rootways Authorize.net CIM flaw (CVE-2026-130583) was used on 15 November 2026 to take over a store and plant a skimmer ([Sansec research](https://sansec.io/research)).

**Competition**

| Competitor | What it does | Where it stops |
| --- | --- | --- |
| Manual agency audits ([Mageplaza](https://www.mageplaza.com/services/magento-code-audit/) at $2,779, [Deploy](https://www.deploy.co.uk/magento/code-audit/) from £2,500) | Senior developer reads the code | Price, lead time, one-off |
| [miniOrange Extension Security Scanner](https://commercemarketplace.adobe.com/miniorange-inc-miniorange-magento-extensionscanner.html) | In-admin CVE matching plus static pattern checks on installed modules | Pattern-based, no exploit proof, runs on production |
| [Sansec eComscan](https://sansec.io/guides/sansec-vs-sucuri) (from EUR 99 a month) | Server-side malware and known-vulnerability monitoring | Detects known issues and intrusions, does not audit unknown custom code |
| Generic AI code review and SAST tools | Review any repo | Not Magento-aware: no knowledge of `webapi.xml`, ACL, plugins, GraphQL context |

The closest threat is Sansec, which has the audit pipeline and the brand but no route into private repos today.

## Architecture

The pipeline has seven stages. Stages 1 to 3 are deterministic and use no model; stages 4 and 5 use AI; stages 6 and 7 are delivery. Each stage writes a JSON file that the next stage reads, so any stage can be re-run or tested alone.

1. **Inventory.** Input: `composer.lock`, `app/etc/config.php`, `app/code`. Output: `inventory.json`, one record per module with name, version, path, enabled flag and origin (`core`, `public`, `paid`, `custom`). Origin rule (corrected): a `magento/*` or `mage-os/*` package is `core`; a package whose `notification-url` in `composer.lock` is packagist.org is `public`; any other package is `private` (paid, Marketplace or vendor portal); anything under `app/code` is `custom`. The download host cannot be used: Adobe Marketplace extensions (Stripe, PayPal Braintree on thingstoall) come from `repo.magento.com` like core.
2. **Entry-point map.** Input: `inventory.json` and module files. Output: `entrypoints.json`, one record per reachable entry point with type, URL or operation, required auth level, handler class and method, and owning module. Spec in the next section.
3. **Slice.** Input: `entrypoints.json`. For each entry point, walk the static call graph from the handler to a depth limit (start at 6) and collect every sink from the sink catalogue. Output: `slices.json`, each slice holding the ordered file excerpts on the path and the sinks reached. Entry points that reach no sink are recorded as `no_sink` and go no further.
4. **AI audit.** Input: one slice at a time. Output: `findings.json` with candidate findings. Contract in the AI audit section.
5. **Reproduce.** Input: candidate findings and a throwaway Magento instance built from the repo. Output: each finding marked `reproduced`, `false_positive` or `inconclusive`, with the exact request and evidence.
6. **Report and fix.** Input: reproduced findings. Output: Markdown and SARIF reports, a merchant summary, and one fix PR per finding where a safe patch exists.
7. **PR gate.** On each pull request, re-run stages 1 to 3 on base and head, diff the two `entrypoints.json` and `slices.json` files, and run stages 4 and 5 only on new or changed slices.

**Language and layout**

- Stages 1 to 3: PHP 8.1 CLI (corrected: the PHAR must run inside a 2.4.6 project) using `nikic/php-parser` for PHP and `DOMDocument` for Magento XML, packaged as a PHAR so it runs without `bin/magento` and without a database.
- Stages 4 to 7: orchestrated by the Action; model calls go through one provider interface so the model can be swapped.
- No stage requires a running Magento except stage 5.

## Entry-point map

The map is the product's core asset and the free tier. It must list every place where a request from outside reaches module code, and state the auth level each one needs: `anonymous`, `customer` or `admin`.

| Entry type | Where to read it | How to set auth level |
| --- | --- | --- |
| REST route | `etc/webapi.xml` | `<resource ref="anonymous">` is anonymous, `self` is customer, anything else is admin or integration |
| Frontend controller | `etc/frontend/routes.xml` plus `Controller/**` action classes | Anonymous unless the action or a parent stops logged-out visitors (`AccountInterface`, an `if` on `authenticate()`, or an `if (!isLoggedIn())` that exits). A plain `isLoggedIn()` call is not a gate |
| Custom router (added) | `Magento\Framework\App\RouterList` items in `di.xml` | Anonymous: `match()` reads every unclaimed URL |
| CSRF-exempt action | Classes implementing `CsrfAwareActionInterface` | Flag when `validateForCsrf` returns true unconditionally |
| GraphQL operation | `etc/schema.graphqls` plus the `@resolver` class | Anonymous unless the resolver checks the context user ID or customer flag |
| Admin controller | `etc/adminhtml/routes.xml` plus `Controller/Adminhtml/**` | Flag a missing `ADMIN_RESOURCE` or an `_isAllowed` that returns true. Flag a class that is not a `Magento\Backend\App\AbstractAction`: the admin login check is a plugin on that class, so it may not run (added) |
| Plugin on an anonymous service | `etc/**/di.xml` `<plugin>` entries whose target is a class behind an anonymous core route | Inherits the route's level |
| Observer on a guest event | `etc/**/events.xml` for events fired during guest checkout, registration, contact and newsletter flows | Anonymous |
| Webhook receiver | Controllers and REST routes matched by name and by payment or shipping module context | Anonymous; flag when no signature or secret is verified |
| Stray script | Any `.php` under `pub/` outside the core entry files | Anonymous |
| Second-order consumer | `etc/crontab.xml` jobs and `etc/queue_consumer.xml` consumers that read tables a guest request can write | Anonymous, marked `second_order` |
| Template directive use | Calls into the email or CMS template filter with request-derived input | Level of the calling entry point |

**Rules**

- Resolve every handler to a concrete class and method. An entry that cannot be resolved is written with `resolved: false`, never dropped.
- Honour `config.php`: skip disabled modules, but list them in a separate section.
- Handle `preference` and virtual types from `di.xml` when resolving interfaces to classes.
- Core entry points are counted but not expanded. A core route is expanded only when a custom or paid plugin, preference or observer is attached to it.

**Headline output**

A one-screen summary: total entry points, split by auth level and by origin, plus the list of anonymous entry points owned by paid and custom modules. This is what the free Action prints in the job summary.

## Sink catalogue

A slice is kept only when its call path reaches one of these sinks. The catalogue lives in one versioned YAML file so new sinks can be added without code changes.

| Class | Sink patterns to match | Typical flaw |
| --- | --- | --- |
| SQL injection | `getConnection()->query`, `fetchAll`, `fetchOne` with concatenated strings; `Zend_Db_Expr` built from input; `addFieldToFilter` with an input-built expression; raw `getSelect()->where` strings | Unauthenticated data read or write |
| Object injection | `unserialize`, serializer `unserialize` on request or database data without allowed classes | Remote code execution |
| File write and upload | `move_uploaded_file`, the Magento `Uploader` without `setAllowedExtensions`, `file_put_contents` and filesystem driver writes with input-built paths | Web shell upload, path traversal |
| File read and include | `file_get_contents`, `fopen`, `include`, `require`, driver reads with input-built paths | Local file disclosure |
| Server-side request | Curl and HTTP client calls where host or URL comes from input | SSRF, internal service access |
| Template injection | Template filter `filter()` or directive processing on input-derived strings | Remote code execution |
| Dynamic instantiation | `ObjectManager` `create` or `get`, `new $class`, `call_user_func` with input-derived names | Remote code execution |
| Mass assignment | `setData($request->getParams())`, `addData` from raw request arrays, then `save` | Privilege or price tampering |
| Missing ownership check | Loading an order, quote, customer, address or invoice by a request ID with no comparison to the session or token owner | Reading or changing other customers' data |
| Command execution | `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, backticks | Remote code execution |
| XML parsing | `simplexml_load_string`, `DOMDocument::loadXML` on input without entity loading disabled | XXE |
| Secret exposure | Responses or logs that include the encryption key, API tokens or `env.php` values | Key theft |

**Sources of attacker input**

`RequestInterface` getters, REST and GraphQL arguments, uploaded files, HTTP headers and cookies, and for second-order paths any column a guest request can write (quote, order, address, customer, review, newsletter and contact tables, plus the module's own tables written from anonymous entry points).

## AI audit and reproduction

Two separate agents do this work: an auditor that reads one slice and proposes findings, and a reproducer that tries to exploit each proposal. A finding is reported as confirmed only when the reproducer succeeds.

**Auditor contract**

- Input: one slice (entry point record, ordered code excerpts, sinks reached) and the sink catalogue entry for each sink. Never the whole repo.
- Task: decide whether attacker input reaches the sink without adequate validation, and describe the exact request that would prove it.
- Scope: flaws exploitable at `anonymous` or `customer` level only.
- The auditor must return `no_finding` when it cannot name the input, the path and the sink.

**Finding record**

```json
{
  "id": "FCS-0001",
  "module": "Vendor_Module",
  "origin": "paid",
  "entrypoint": "POST /rest/V1/vendor/upload",
  "auth_level": "anonymous",
  "class": "file_write",
  "sink": {"file": "Model/Upload.php", "line": 88},
  "input_path": ["request.files.file", "Upload::save", "Uploader::save"],
  "hypothesis": "No extension allowlist, file lands under pub/media",
  "proof_plan": "Upload a .php file, then request it",
  "confidence": "high",
  "status": "candidate"
}
```

**Reproducer contract**

- Build a throwaway instance with Docker from the repo's `composer.lock`, with sample data and the module enabled.
- Execute the proof plan with real HTTP requests. Use harmless markers only: write a text file with a random token, read a known canary row, call a canary URL on a local listener.
- Record the request, the response and the evidence that the marker was reached.
- Set `status` to `reproduced`, `false_positive` or `inconclusive`, with a one-line reason.
- Destroy the instance after the run.

**Severity**

| Level | Rule |
| --- | --- |
| Critical | Reproduced, anonymous, leads to code execution, file write, or bulk customer or order data |
| High | Reproduced, anonymous with limited impact, or customer-level with access to other customers' data |
| Medium | Reproduced, needs unusual configuration |
| Unconfirmed | Inconclusive; shown in a separate list, never in the headline count |

**Guardrails**

- The reproducer attacks only the throwaway instance, never a live or staging store.
- No exploit payload goes beyond a marker. No shells, no data exfiltration.
- Every model response is validated against the JSON schema; invalid output is retried once, then recorded as an error.

## Privacy and execution model

All code analysis runs inside the client's own CI runner, so source code and Composer credentials never reach Magekwik servers. This is the answer to the first objection every agency will raise.

- Stages 1 to 3 run fully offline in the runner.
- Stage 4 sends slices to the model provider directly from the runner. Two modes: bring-your-own-key, where the client's API key is a repo secret, and a Magekwik-proxied key for clients who do not have one. The proxy forwards requests and stores no slice content.
- Stage 5 builds its Docker instance in the runner using the client's existing Composer auth secrets.
- The Magekwik SaaS receives findings metadata only: finding ID, module name, class, severity, status, file path and line. No code excerpts unless the client turns on hosted reports.
- Licence check: one call from the runner with the repo identifier and licence key. Public repos need no key.
- No copies of paid vendor code are kept anywhere outside the client's repo and runner.

**Data the SaaS stores**

| Data | Stored | Notes |
| --- | --- | --- |
| Source code | No | Stays in the runner |
| Composer auth keys | No | Stay in repo secrets |
| Findings metadata | Yes | Needed for the dashboard and trend view |
| Code excerpts in reports | Opt-in | Off by default |
| Entry-point counts | Yes | Used for the headline numbers |

## Outputs

Every run produces machine-readable files first; the human reports are rendered from them.

- **`inventory.json`, `entrypoints.json`, `slices.json`, `findings.json`.** Uploaded as CI artefacts.
- **Job summary.** The headline numbers and the list of anonymous entry points in paid and custom modules.
- **SARIF file.** So findings appear in GitHub code scanning with file and line.
- **Developer report (Markdown).** Per finding: severity, entry point, the request that triggers it, file and line, evidence from the reproducer, and the recommended fix.
- **Merchant summary (Markdown or PDF).** One page, no code: how many doors, how many confirmed problems, what was fixed, what needs a decision.
- **Fix PRs.** One branch and PR per reproduced finding where the patch is mechanical: add an extension allowlist, bind a query parameter, add an ACL resource, add an ownership check. The reproducer re-runs against the patched branch and the PR states whether the exploit now fails.

**PR gate comment**

Posted once per pull request and updated in place:

- New entry points, with auth level
- Entry points whose auth level dropped (for example admin to anonymous)
- New sinks reachable from existing entry points
- Result of the audit on changed slices

The gate fails the check only on a reproduced Critical or High finding, or on a new anonymous entry point that has not been acknowledged in a `fitcheck-security.yml` allowlist. Everything else is a comment.

## Build phases

Four phases, about ten weeks of evening and weekend work. Each phase ships something usable on its own, and each has acceptance criteria that must pass before the next starts.

| Phase | Weeks | Deliverable | Acceptance criteria |
| --- | --- | --- | --- |
| 1. Map | 1 to 2 | Inventory and entry-point mapper as a PHAR and a free GitHub Action with job summary | On a clean Magento 2.4.8 install, REST and GraphQL counts match the running instance's `/rest/all/schema` and GraphQL introspection (corrected: `bin/magento` has no command that lists them; checked by hand, since the tool does not boot Magento); on the thingstoall repo, every custom controller and route appears; unit tests cover each entry type in the spec |
| 2. Audit | 3 to 5 | Slicer, sink catalogue, auditor agent, `findings.json`, Markdown and SARIF reports | Benchmark recall target below is met; every model output passes schema validation; a full run on thingstoall completes in under 30 minutes |
| 3. Proof | 6 to 8 | Reproducer with Docker harness, severity rules, fix PRs | Each benchmark flaw found in phase 2 is reproduced automatically; zero findings marked reproduced without recorded evidence |
| 4. Gate and billing | 9 to 10 | PR gate with diffing, allowlist file, licence check, Stripe, Bitbucket and GitLab runners | A test PR adding an anonymous route fails the check; a PR with no surface change runs in under 3 minutes and makes no model calls |

**Benchmark**

Build a fixed test corpus before writing the auditor, and run it on every change:

- Known-vulnerable public versions. First case: Mageplaza Blog before 4.3.4, unauthenticated SQL injection in the related-product block (CVE-2026-79322, per [magevulndb PR 151](https://github.com/sansecio/magevulndb/pull/151)).
- More cases drawn from Sansec's public magevulndb, choosing entries with public source.
- Ten deliberately vulnerable fixture modules written for the purpose, one per sink class.
- Ten safe fixture modules that look risky but are correctly guarded, to measure false positives.

Targets for version 1: recall of at least 80% on the vulnerable set, and no safe fixture reported as reproduced. Record cost and run time per repo from the first run.

## Packaging, pricing and go-to-market

Three tiers: a free map that costs nothing to run, a yearly licence per store, and a discounted yearly rate per store for agencies. The prices are proposals, not tested figures.

| Tier | Includes | Proposed price |
| --- | --- | --- |
| Free | Entry-point map and job summary, public and private repos, no AI stages | £0 |
| Audit | One store repo for 12 months: full audit at the start, PR gate on every pull request, a re-audit each quarter, developer report, merchant summary, fix PRs | £399 per store per year |
| Agency | Everything in Audit for each client store, one account across all repos | £299 per store per year, from 5 stores |

Model cost per audit is unmeasured. Treat tens of pounds per store as a working guess and replace it with the figure recorded in phase 2.

**Go to market**

1. Ship the free map and post the thingstoall result: how many anonymous entry points one small Hyvä store exposes, and how many come from paid modules.
2. When a reproduced finding sits in a paid extension, disclose it to the vendor privately, agree a fix date, obtain a CVE, then publish the write-up and submit the entry to Sansec's magevulndb. Each published CVE is the advertisement.
3. Add the entry-point count to scan.magekwik.com reports as the upsell from an outside scan to an inside audit.
4. Include one audit a year in the Magekwik care plan.
5. Offer agencies a free first audit on one client repo in exchange for a named or anonymised case study.

**Disclosure policy**

- Vendor flaws: report to the vendor first, 90 days to fix, earlier publication only if attacks are seen.
- Client-specific custom code flaws: reported to the client only, never published.
- Clients are told at onboarding that vendor flaws found in their repo will be reported to the vendor without naming them.

## Risks and kill criteria

The largest risks are trust and distribution, not technology.

| Risk | Why it matters | Mitigation |
| --- | --- | --- |
| False positives | One wrong Critical loses an agency | Only reproduced findings count; safe-fixture test must stay at zero |
| Employer conflict | The product sits in the same field as the HUB and CareCo day job | Build and test only on own repos and public code; check the employment contract on side work before launch |
| Extension licence terms | Some vendor licences restrict analysis or disclosure | Audit only inside the licensee's repo, keep no copies, get legal advice before the first vendor publication |
| Reproduction friction | The Docker build needs the client's Composer keys and can fail on unusual setups | Run in the client's runner with their secrets; fall back to Unconfirmed with a clear reason |
| Sansec extends into private repos | They have the pipeline and the brand | Move fast on the PR gate, which is a workflow product rather than a scan |
| Agencies use generic AI review | Skilled teams can run their own | Compete on the Magento-specific map, the proof step and the merchant-ready report |
| Distribution | Cold email for IDEA89 produced one reply | Lead with the free tool and published CVEs, not outbound |
| Model cost | Unmeasured | Slice-only prompts, no model calls when the surface is unchanged, measure from phase 2 |

**Kill criteria**

- Fewer than 10 outside repos run the free map within 6 weeks of release: demand is not there.
- No reproduced Critical or High finding in the first 5 real audits: the premise is weak.
- Fewer than 3 paid yearly licences within 90 days of phase 3: keep it as a free lead generator for Magekwik and stop building paid features.

**Open questions**

- [ ] Which model runs the auditor and the reproducer, and what does one thingstoall run cost?
- [ ] Does the HUB contract allow a commercial security product in the Magento space?
- [ ] Which CVE numbering authority will be used for vendor findings?

## Review, 9 December 2026

Read against the repo's hard rules (`CLAUDE.md`), `ROADMAP.md` and a real run on thingstoall. Decisions made during the build are in `docs/DECISIONS.md` under 2026-12-09.

**Decisions needed before Phase 2**

1. **Stage 4 breaks hard rule 2.** Sending code slices to a model provider is source code leaving the runner. Bring-your-own-key keeps the contract between the client and their provider, but the rule still has to change for the security mode, and the privacy page has to say so. The Magekwik-proxied key also makes MageKwik's backend call a model API on its own billing. **Partly decided, 9 December 2026:** Phase 2 was built at Kishore's request with stage 4 opt-in, through the user's own model command, slices only, off with `--offline`. Still open: a built-in bring-your-own-key provider (it means adding the Anthropic PHP SDK) and the proxied key.
2. **Stage 5 breaks hard rule 3.** The reproducer runs `composer install`, boots Magento and sends requests to it. That is the point of the proof step, so the rule needs a security-mode exception, scoped to a throwaway container in the client's runner.
3. **Roadmap order.** `ROADMAP.md` keeps every paid feature behind Gate 2 (50 repos or 10 agencies). Phase 4 here adds Stripe and licences for a second paid product. Either this brief gets its own gate, or Phases 2 to 4 wait for Gate 2.
4. **Employer contract** (already a risk below): settle it before the thingstoall post in go-to-market step 1, since that is the first public use.

**Gaps and corrections**

- **`vendor/` is not in the repo.** Paid code is only on disk after `composer install` with the client's auth. Stage 1 therefore needs a Composer step before the map in CI (documented in `docs/security-map.md`, with `--no-scripts --no-plugins`). Without it the map covers custom code only and says so.
- **SARIF reaches few buyers.** GitHub accepts SARIF on private repos only with a GitHub Code Security licence, so most agency repos will not show it. The Markdown report and job summary must carry the findings on their own.
- **Webhook and signature detection is by name.** It found a real-looking gap (PayPal Braintree `shipping/callback`) and, before a fix, one false flag (the Stripe webhook verifies in an injected helper). Treat it as a pointer for the auditor, not a finding.
- **Second-order and template entries cannot get an auth level in stage 2.** They are listed but kept out of the headline count until stage 3 traces the data.
- **Reproducer runtime.** A Magento instance with sample data, MySQL and OpenSearch inside a hosted runner takes many minutes per build. Budget it in the 30-minute Phase 2 target, and measure it in Phase 3.
- **Evidence section.** The sources were not opened in full. Before any public post, open each one and confirm the figures and CVE numbers (CVE-2026-53787, CVE-2026-130583, CVE-2026-79322).

**What the Phase 1 map found on thingstoall (with vendor/ installed)**

- 115 anonymous entry points in custom and private modules (20 custom, 95 private), plus 24 cron jobs and consumers.
- 7 CSRF-exempt actions, 2 of them in MageKwik's own modules (`/blog/hit/index`, `/followup/unsubscribe/index`).
- 2 admin URLs whose class is not a backend action (PayPal Braintree `getnonce`, Stripe Tax `classes`), and 2 Stripe admin actions with no `ADMIN_RESOURCE`.
- 1 custom router (`Magekwik\Blog\Controller\Router`) the brief's entry list did not cover.
- In a fresh clone (no `vendor/`, as in CI): 20 anonymous entry points in custom code, and 17 private modules listed as not mapped.

None of these is a confirmed flaw. They are the doors the audit stage would read first.

**Phase 2 acceptance, 9 December 2026**

- Benchmark recall: 12 of 12 vulnerable modules caught, 0 of 12 guarded modules reported (target: at least 80%, and none). The modules were written for the benchmark and are easier than real code; public known-vulnerable versions still need adding.
- Every model output passed schema validation: 0 errors in 24 benchmark calls and 14 thingstoall calls. Invalid output is retried once, then recorded as an error.
- thingstoall run time: 14 slices from the store's own modules, 0 candidates, 110 seconds of model time. With paid modules installed the map gives 27 slices, about 4 minutes at the same rate: well under 30. The paid-module slices were not sent to a model, because extension licence terms are an open risk (see Risks).
- Model: Claude Code CLI in print mode with no tools, as the user's model command. The built-in bring-your-own-key provider and the Magekwik-proxied key are not built (decision 1 above).

## Decisions, 14 December 2026

- **Phase 3 (reproducer) is deferred.** Booting every store is environment provisioning, not security analysis, and it breaks hard rule 3. Recorded for later: reproducing a candidate against the user's own staging URL (no booting by FitCheck), and a download-only `composer install --no-scripts --no-plugins` so the map sees paid code without `vendor/` in the repo.
- **Phase 4 gate built, without licence check or billing.** A baseline committed to the store repo (`.fitcheck/security-baseline.json`) replaces the allowlist file. Pull requests audit only new or changed slices and fail only on something new. Both Phase 4 acceptance checks pass (details in `docs/DECISIONS.md`, 14 December 2026).
- **Benchmark source:** magevulndb's terms forbid use in commercial products, so its entries are not bundled as a check. Using it for the real-world benchmark (picking cases, not shipping the data) also needs a reading of those terms or Sansec's permission; disclosed bugs with GitHub advisories are the safe source. Next step: 10 to 20 disclosed bugs in open-source extensions, vulnerable and fixed release each, to measure recall on code FitCheck did not write.
