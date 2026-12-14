# FitCheck Security benchmark results

Run with `php tools/security-benchmark.php --ai-command='<model command>'`. One row per run, newest first. Details of each run are in its JSON output (not committed: it holds model text).

| Date | Model command | Prompt | Recall | False positives | Schema errors | Calls | Model time | Cost |
|---|---|---|---:|---:|---:|---:|---:|---:|
| 2026-12-09 | Claude Code CLI 2.1.333, print mode, no tools, default model (subscription) | v1 | 12/12 | 0/12 | 0 | 24 | 214 s | US$2.14 (as reported by the CLI) |

Targets from the build brief: recall of at least 80%, and no guarded module reported. Both met on this run.

**Read this with care.** The 24 modules were written for the benchmark, each with one short handler and the flaw in plain sight. They show the pipeline works end to end and that the guards in the prompt are respected; they do not show how the auditor does on large, indirect real code. The real-world benchmark below adds disclosed bugs in published extensions.

## Real-world benchmark, 2026-12-14

16 open-source Magento 2 extensions with 20 published security advisories, each audited at the last vulnerable release and at the first fixed one. The cases are in `tools/security-realworld/cases.tsv`; `tools/security-realworld/build.sh WORK` builds the stores and `FITCHECK_AI_COMMAND=... tools/security-realworld/run.sh WORK` audits them (model time, never part of `composer test`). The vulnerable release gets a full audit and a baseline; the fixed release is compared with that baseline, as an upgrade pull request would be.

**How the cases were chosen.** Every advisory on Packagist's security advisories API (read 14 December 2026) for a Magento 2 extension with public source, an open-source licence (MIT or OSL-3.0, from the repo or its `composer.json`) and tagged vulnerable and fixed releases. Magento core and OpenMage (Magento 1) were left out. Each extension sits in `app/code`, so it is audited as custom code: in a real store a public package is covered by the known-bug check (MK009 with `--advisories`), not by the AI.

Model command: Claude Code CLI 2.1.333, print mode, no tools, default model (subscription). Prompt v1, depth 6.

### Results

| Advisory | Extension | Bug | Needs | Free map (no AI) | AI audit | Result |
|---|---|---|---|---|---|---|
| GHSA-m4gh-976q-c537 | doofinder/doofinder-magento2 | callback flushes caches, no auth | nothing | flagged: CSRF off, webhook with no signature check | no slice | caught (map) |
| GHSA-qwv4-gh6w-xjp9 | doofinder/doofinder-magento2 | admin actions with no ACL resource leak integration tokens | any admin role | flagged: no ADMIN_RESOURCE | admin, not sliced | caught (map) |
| GHSA-6c8c-g5cx-4vp3 | doofinder/doofinder-magento2 | REST route discloses versions and store structure | nothing | listed as an anonymous REST route, no flag | no slice | listed only |
| GHSA-53xf-vx4x-pr96 | yireo/magento2-emailtester2 | admin email preview needs no login | nothing | missed, then fixed in this run: flagged "not a backend action" | 2 slices, no finding | caught (map, after the fix) |
| GHSA-cvx9-cq2w-3h3p | elgentos/magento2-inventory-log | admin pages skip the ACL check | any admin role | flagged | admin, not sliced | caught (map) |
| GHSA-wfv9-fj98-wjph | smile/module-custom-entity | mass delete has no ACL resource | any admin role | flagged: no ADMIN_RESOURCE | admin, not sliced | caught (map) |
| GHSA-4634-78fh-h7r8 | twint-ag/twint-magento-extension | four storefront actions act on other customers' payments | nothing | listed as anonymous controllers | found part 1 of 4 (`Regular/Payment.php`, any order loaded by ID); parts 2 to 4 reach no sink or were judged safe | partly caught (AI) |
| GHSA-3p4x-5jh6-3p5g | payone-gmbh/magento-2 | TLS checks off, unauthenticated forwarding endpoint, CSRF on saved payment data | nothing | listed as anonymous controllers, no flag | none of the three | missed |
| GHSA-g478-vjq4-75hf | mage-os/module-blog | GraphQL queries return drafts and other store views | nothing | listed as anonymous queries | 16 slices, no finding (a missing filter, not a sink) | listed only |
| GHSA-p4c3-c8wg-wjqm | smile/module-retailer | REST route returns inactive retailers | nothing | listed as an anonymous REST route | no slice | listed only |
| GHSA-f839-c954-vr6x | run-as-root/magento2-prometheus-exporter | `/metrics` readable without a token by default | nothing | listed as an anonymous controller | no slice (a config default) | listed only |
| GHSA-77c5-w5f2-x74r | yireo/magento2-next-gen-images | path traversal in image URLs found in page output | nothing | no entry point (a plugin on page output) | no slice | missed |
| GHSA-7j9j-4fph-828g | smile/elasticsuite | SQL injection through SKUs in a widget | admin or content editor | no entry point | not sliced | out of scope |
| GHSA-j4vw-mj39-fg2x | smile/elasticsuite | SQL injection in an admin grid filter | restricted admin | admin route, no flag | admin, not sliced | out of scope |
| GHSA-hrj3-88v2-6wjx | mage-os/module-pagebuilder-template-import-export | template import writes PHP files | admin | admin route, no flag | admin, not sliced | out of scope |
| GHSA-vvm4-v3qf-5q2v | yireo/magento2-taxratesmanager2 | ACL resource placed outside the tax tree | restricted admin | no flag | not sliced | out of scope |
| GHSA-rm45-rhgw-jrc2 | yireo/magento2-taxratesmanager2 | CSRF on admin GET actions | admin's browser | no flag | not sliced | out of scope |
| GHSA-w7pq-8cjj-9322 | yireo/magento2-taxratesmanager2 | SSRF through an admin-set feed URL | admin | cron job listed | 1 slice, judged safe (admin-set URL) | out of scope |
| GHSA-xxw5-438h-c6f2 | yireo/magento2-deleteanyorder2 | CSRF on admin delete actions | admin's browser | no flag | not sliced | out of scope |
| GHSA-5fjq-rgfw-37q4 | yireo/magento2-eav-attribute-manager | admin sets any model class and table | admin | no flag | not sliced | out of scope |

**In scope** (an attacker with no admin login, or any admin role where an ACL check is missing): 12 advisories. Caught: 5 by the free map (one only after the fix made in this run), 1 partly by the AI. Listed as an anonymous entry point but not flagged: 4. A pull request adding any of these 4 would fail `--fail-on-new` as a new URL open to anyone; on a store that already has them, they are in the map but not called out. Missed: 2.

**Out of scope by design:** 8 advisories need an admin login, an admin's browser (CSRF) or admin-entered settings. The AI step audits only entry points reachable without an admin login, and the map flags admin actions only when any admin role can call them.

**Found beyond the advisories.** In payone-gmbh/magento-2 3.18.0 the AI reported two candidates that the advisory does not mention, and both are fixed in the same 3.18.1 release (commit 3401c6f, "Improvements"): `Service/V1/EditAddress.php` let a logged-in customer edit any customer's address by ID (3.18.1 adds an owner check), and `Controller/Onepage/Returned.php` loaded any order by increment ID (3.18.1 adds a signature check).

**False positives: none.** The AI reported 3 candidates on the vulnerable releases (the TWINT bug and the two Payone bugs above, each fixed in the next release) and none on the fixed releases. Only 8 of the 16 extensions had a path the AI step audits. 90 model calls, 533 seconds of model time, US$9.92 as reported by the CLI.

**Upgrade pull requests.** Comparing each fixed release with its vulnerable baseline audited only the changed slices: 25 model calls instead of 63 for full audits. One false alarm was found and fixed: the Doofinder upgrade adds an observer on a storefront event, and the check failed it as "new, and anyone can call it". An observer or plugin adds no URL, so now only new URLs (controllers, routers, REST, GraphQL, stray scripts) fail the check for being open; observers and plugins fail it only with a risky flag or a finding.

### What this shows

- The free map does most of the work on real code: missing ACL resources, actions that skip the admin login, and unsigned webhooks, all without a model.
- The AI step earns its place on ownership bugs (an object loaded by an ID from the request with no owner check): it found the TWINT bug and two Payone bugs that the advisory left out, with no false positives.
- Gaps, in order of how many real bugs they cost (filled with static rules where possible; see the next section):
  1. Bugs with no sink: a query with no publication filter, a route that returns inactive records, a config default that leaves an endpoint open. The slicer only sends paths that reach a risky call to the AI. 4 advisories.
  2. State-changing GET actions without a form key (CSRF) are not flagged, on the storefront or in the admin. 3 advisories.
  3. Plugins on page output are not entry points. 1 advisory.
  4. Custom authorization helpers are not recognised: the map lists 12 Mage-OS Blog GraphQL mutations as anonymous although each calls `AdminAuthorization::assertAuthorized()`. The AI saw the check and reported nothing, but the map overstates the anonymous count.
- Fixed during this run: an admin controller whose class extends nothing is now flagged as not a backend action (the admin login check never runs), which is decidable without `vendor/`. Before, it was only flagged when Magento's classes were installed.

### Static rules added after the run (no AI)

The gaps above were then filled where a rule without a model could do it. Rules and their patterns are in `data/security/flag-rules.json`; each has a flagged and a guarded fixture (`tests/fixtures/security/store-flags`). Measured again on the same 32 stores, offline:

| Gap | Rule | Vulnerable release | Fixed release |
|---|---|---|---|
| No sink: endpoint open by default | `auth_off_by_default` | Prometheus `/metrics` flagged (setting `metric_configuration/security/enable_token` has no default) | clear (default 1) |
| No sink: record returned whatever its status | `unfiltered_read` | Smile Retailer `GET /V1/retailer/get/:retailerId` and Mage-OS Blog `query blogPosts` flagged | clear (a plugin on the repository; a read policy with a status filter) |
| No sink: version disclosure | `discloses_platform` | Doofinder `GET /V1/doofinder/config` flagged | clear (route no longer anonymous) |
| CSRF on GET | `state_change_on_get`, `admin_state_change_on_get` | Payone `payments/delete` and `payments/setdefault`, TWINT `payment/cancel`, DeleteAnyOrder2 `order/delete` and `order/massdelete` flagged | Payone and DeleteAnyOrder2 clear; TWINT `payment/cancel` still flagged (still a GET that cancels) |
| Page output plugins | page output entry points | NextGenImages' plugins on `LayoutInterface::getOutput()` and `Template::toHtml()` are anonymous entry points, so the slicer and the AI step now see them | same plugins, as expected |
| Custom auth helpers | GraphQL guard detection | Mage-OS Blog: the 12 mutations calling `AdminAuthorization::assertAuthorized()` are now admin, not anonymous | same |

**In scope, without AI** (12 advisories): 9 caught by the map (before: 5), 2 partly (TWINT: `payment/cancel` by the map and `Regular/Payment.php` by the AI; Payone: the CSRF part), 1 now an entry point the AI step can audit (NextGenImages, path traversal not flagged statically). The out-of-scope DeleteAnyOrder2 CSRF is now flagged too.

**As a pull request gate, without AI:** with the fixed release as the baseline and the vulnerable release as the pull request, `--fail-on-new` now fails 9 of the 16: Doofinder, Mage-OS Blog, Payone, EmailTester2, Inventory Log, Custom Entity, Retailer, Prometheus and DeleteAnyOrder2. The other 7 are TWINT, NextGenImages (its path traversal needs the AI step) and the 5 extensions whose bugs need an admin login (Elasticsuite twice, Page Builder import, Tax Rates Manager, EAV Attribute Manager). TWINT does not fail, because `payment/cancel` is flagged in both releases. The other way round, each upgrade from vulnerable to fixed passes: no false alarm on any of the 16 upgrades.

**Noise on the fixed releases:** 9 admin actions that delete on a GET request (`admin_state_change_on_get`; the admin secret URL key, on by default, still guards them), and 9 storefront GET actions (`state_change_on_get`): 7 Payone payment-return pages that place or cancel the visitor's order, the TWINT cancel action, and a Page Builder sync webhook. The payment-return pages are the same class of bug as OpenMage GHSA-5xfj-mgf7-27gm (cross-site requests placing orders through PayPal Express), so they stay flagged. `unfiltered_read`, `auth_off_by_default` and `discloses_platform` raised nothing on any fixed release.

**Still needs the AI step or is not covered** (after this round; closed in the second round below): Payone's TLS checks switched off and its unauthenticated forwarding endpoint, NextGenImages' path traversal, and three of the four TWINT bugs (ownership of pairings and orders).

### Second round of static rules: the bugs that still needed the AI (no AI)

Four more rules in `data/security/flag-rules.json`, each with a flagged and a guarded fixture:

| Rule | Vulnerable release | Fixed release |
|---|---|---|
| `tls_verify_off` | Payone: `transactionstatus/decouple`, `onepage/returned` and `payolution/draftdownload` (the three places the advisory lists) | `onepage/returned` still flagged: 3.18.1 keeps TLS checks off on purpose for a request to the shop itself, which it signs instead (commented in `Forwarding::forwardAsyncRequest()`) |
| `forwards_request` | Payone `transactionstatus/decouple` (posts any anonymous status on to the forwarding URLs) | clear (signature check added) |
| `path_from_url` | NextGenImages page output plugin (`UrlConvertor::getFilenameFromUrl()` replaces the store URL with the pub folder) | clear (`assertAllowedPath()` added) |
| `no_owner_check` | TWINT `regular/payment`, `regular/status`, `express/status` and `payment/cancel` (all four parts of the advisory); Payone `onepage/returned` and `carts/mine/payone-editAddress` (the two bugs the AI found that the advisory leaves out) | all clear (session order comparison, `isOwnedBySession()`, signature check, customer ID comparison) |

**In scope, without AI: 12 of 12 advisories caught** (first round: 9, before the static rules: 5), including every part of the TWINT and Payone advisories, and the two Payone bugs only the AI had found.

**As a pull request gate, without AI:** 11 of the 16 bug-introducing pull requests fail `--fail-on-new` (TWINT and NextGenImages added). The other 5 are the bugs that need an admin login (Elasticsuite twice, Page Builder import, Tax Rates Manager, EAV Attribute Manager), out of scope by design. None of the 16 upgrades to the fixed release fails it.

**Noise added on the fixed releases:** one flag, Payone's deliberate TLS exception above. Tuning that removed noise during this round: lookups count only when the ID is a plain variable, a request read or a request object's getter, not the session's own quote or order (this cleared Doofinder `addtocart` and TWINT `express/checkout`), and a key, signature or token validation call counts as an owner check (this cleared Payone's PAYONE status webhook).

What the AI step still adds on this benchmark: nothing that the map does not now flag. The AI's value is in judging a flagged path (the static rules say "check this", the AI says whether it is exploitable and how) and in bugs these patterns do not describe. The held-out set below shows how much the second part matters.

## Held-out set, 2026-12-14 (no AI)

The static rules above were written against the same 16 extensions they are scored on, so 12 of 12 shows that they fit those bugs, not that they generalise. This set measures that: 19 cases (20 advisories) in open-source Magento 2 extensions published on Packagist, none used to write or tune a rule. Licences: MIT, BSD-3-Clause, OSL-3.0, AFL-3.0 (Klaviyo's 2021 advisory was left out: no licence on Packagist). Cases: `tools/security-realworld/cases-heldout.tsv`; build with `build.sh WORK cases-heldout.tsv`, gate with `gate.sh WORK cases-heldout.tsv`.

Scope was decided from each advisory's text before any run, with the same rule as the tuning set (an attacker with no admin login, or any admin role where an ACL check is missing): 18 in scope, 2 out (Whoops' editor setting needs the configuration ACL; the other 6 out-of-scope advisories found in the same search were not built: Algolia needs a database write, Scoped EAV and EmailTester2's second advisory need the module's own admin ACL, Tax Rates Manager's XSS is admin-only, New Relic 2 leaks to the store's own New Relic account, and the two CSP modules weaken a defence without being a way in).

| Case | Bug | Map, vulnerable release |
|---|---|---|
| cardgate | anonymous IPN callback with no origin check overwrites the merchant settings | **caught**: `callback` flagged `no_signature_check`, `forwards_request`, `state_change_on_get` |
| bazaarvoice | pixel test controller puts any order ID from the URL into the checkout session and shows that order | listed (anonymous controller), no flag |
| giftsalesrule | `gift_rule` on the add-to-cart form prices any product at 0 | listed (`cart/add`), no flag |
| gtm2 | request values printed into inline scripts (XSS) | listed (page output plugin), no flag |
| lokicomponents | form key in cached HTML, replayable signed AJAX, open redirect | listed (3 anonymous controllers, a router), no flag |
| nextgensrcset | `srcset` descriptor printed unescaped (XSS) | listed (page output plugin), no flag for this bug |
| fastly | redirects of logged-in sessions cached | missed |
| disablelog2 | visitor ID derived from the session ID | missed |
| salesblockgeo, salesblockip | client IP taken from `X-Forwarded-For` | missed (2) |
| mspdevtools, whoops, lokidebugger | debug and error output shown to every visitor | missed (3) |
| syncgraphql | customer bearer token in customer section data | missed |
| lokiadmin, lokieav | Loki AJAX endpoint falls back to a generic ACL resource | missed (2) |
| lokibase | XSS in a JavaScript directive | missed (JavaScript only) |
| consentmode | cookie value printed into a JavaScript string in a template | missed |
| gqlratelimit | rate limit bypass with aliases and fragments | missed |

**In scope, without AI: 1 of 18 caught, 5 more listed as anonymous entry points, 12 missed.** On the tuning set it was 12 of 12. The held-out bugs are mostly classes the map does not model: output escaping in templates and inline scripts, plugins on core classes that are not entry points (remote address, visitor, error handler, customer section data), logic errors, and JavaScript.

**As a pull request gate, without AI:** 1 of 18 bug-introducing pull requests fails `--fail-on-new` (Bazaarvoice: the fixed release removed the pixel test controller, so adding it back is a new URL open to anyone). NextGenImages also fails, but for the path traversal from the tuning set, not for this case's XSS. None of the 19 upgrades fails it after the fix below; before it, Smile Gift Sales Rule's upgrade failed because the fix narrowed `cart/add` from any HTTP method to POST and the gate took the POST route for a new URL.

**CardGate's fixed release (2.0.33) is still flagged the same way.** Its callback still accepts a configuration pull from anyone; the fix only checks the result before saving it. The flags are right for that release too.

**What this changes:** the static rules catch the bug classes they were written for, and little else. The map is still useful on these 18 (6 of them are listed entry points that a person or the AI step can review), but "no flag" is not evidence of no bug.

**Fixed from this run:** a route that keeps its module and URL but changes its HTTP methods is matched to its baseline entry instead of being a new URL (`Comparison::sameRouteOtherMethod()`), with a test. The held-out numbers above were measured before that fix, except the upgrade count, which is stated both ways.

## Real stores, 2026-12-14 (no AI)

`security:audit --offline` on 9 real Magento 2.4 stores on this machine (the 5 field-test stores and 4 more, from a fresh 2.4.9 install with 40 custom and private entry points to a store with over 5,000). Store names are withheld; numbers are flags on custom and private entry points.

**Crash found and fixed:** the 2 largest stores ran out of memory at PHP's 512 MB limit (peak about 700 MB, parsing 150 or more modules). `bin/magekwik-fitcheck` now raises a lower `memory_limit` to 1536 MB, as Composer does; a store of that size now runs with PHP's default 128 MB setting. 13 to 18 seconds per store.

| Store | Custom and private entry points | `no_owner_check` before, after | `state_change_on_get` | `admin_state_change_on_get` | `auth_off_by_default` before, after |
|---|---:|---:|---:|---:|---:|
| 1 | 40 | 4, 0 | 3 | 0 | 2, 0 |
| 2 | 119 | 21, 1 | 7 | 3 | 2, 0 |
| 3 | 262 | 23, 3 | 9 | 6 | 2, 0 |
| 4 | 311 | 11, 7 | 5 | 5 | 2, 0 |
| 5 | 369 | 21, 11 | 18 | 85 | 2, 0 |
| 6 | 834 | 15, 9 | 11 | 153 | 1, 0 |
| 7 | 1062 | 37, 27 | 41 | 188 | 1, 1 |
| 8 | 1738 | 17, 1 | 5 | 3 | 0, 0 |
| 9 | 5224 | 18, 10 | 20 | 45 | 1, 0 |

**`no_owner_check` was mostly wrong, and is tuned.** Every flag that could be checked by hand (in open-source modules and the store owner's own code) was a false alarm: an ID read from the session or the logged-in user, a customer ID that `webapi.xml` forces from the token, a lookup that already passes the customer ID (`getByPublicHash($hash, $customerId)`), or a webhook that checks a signature. The rule now skips those cases (`safe_origin`, `owner_argument` and forced parameters in `flag-rules.json`, with fixtures) and records the matched lookup in `extra.owner_lookup`, so each flag shows the line it is about. The tuning set gives the same flags as before. Flags in paid modules were not read (their licences do not allow it), so the remaining count is not verified either way. One remaining flag in the owner's code is still a false alarm: the customer ID reaches the lookup as a method argument from the session, which the rule does not follow.

**GET state changes are the noisiest rule left.** The storefront flag (3 to 41 per store) mixes likely CSRF on GET (delete, cancel or save actions in paid modules) with GET by design (payment gateway returns, unsubscribe links in emails); none were verified. The admin flag (up to 188 per store) is low risk while the admin secret URL key is on, which is Magento's default.

**`auth_off_by_default`: 13 flags, 12 of them wrong, now fixed.** 12 were PayPal Braintree's two webhooks (`payment/braintree_webhook/enabled` is 0 by default). But the whole webhook sits inside that `if`: with the setting off it does nothing at all, so no check is skipped. The rule now needs the work to happen after the `if` (`StaticFlagger::doesWorkAfter()`, with a fixture of this shape); all 12 are gone, and the tuning set's Prometheus exporter is still flagged. The one left, a paid RMA module's guest form behind a "return policy enabled" setting, was not read.

**For pull requests these counts do not matter:** the gate fails only on new or weakened entry points, so a store's existing flags are accepted once in the baseline.

## 2026-12-09 by module

| Module | Sink class | Kind | Reported | Result |
|---|---|---|---|---|
| SqlVuln | `sql_injection` | vulnerable | sql_injection | pass |
| SqlSafe | `sql_injection` | guarded | none | pass |
| UnserializeVuln | `object_injection` | vulnerable | object_injection | pass |
| UnserializeSafe | `object_injection` | guarded | none | pass |
| UploadVuln | `file_write` | vulnerable | file_write | pass |
| UploadSafe | `file_write` | guarded | none | pass |
| FileReadVuln | `file_read` | vulnerable | file_read | pass |
| FileReadSafe | `file_read` | guarded | none | pass |
| SsrfVuln | `ssrf` | vulnerable | ssrf | pass |
| SsrfSafe | `ssrf` | guarded | none | pass |
| TemplateVuln | `template_injection` | vulnerable | template_injection | pass |
| TemplateSafe | `template_injection` | guarded | none | pass |
| DynamicVuln | `dynamic_instantiation` | vulnerable | dynamic_instantiation | pass |
| DynamicSafe | `dynamic_instantiation` | guarded | none | pass |
| MassAssignVuln | `mass_assignment` | vulnerable | mass_assignment | pass |
| MassAssignSafe | `mass_assignment` | guarded | none | pass |
| ShellVuln | `command_execution` | vulnerable | command_execution | pass |
| ShellSafe | `command_execution` | guarded | none | pass |
| XmlVuln | `xxe` | vulnerable | xxe | pass |
| XmlSafe | `xxe` | guarded | none | pass |
| SecretVuln | `secret_exposure` | vulnerable | secret_exposure | pass |
| SecretSafe | `secret_exposure` | guarded | none | pass |
| OwnershipVuln | `ownership` | vulnerable | ownership | pass |
| OwnershipSafe | `ownership` | guarded | none | pass |
