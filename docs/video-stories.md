# Video stories

Storylines for ads and short videos, one per real store in `docs/field-tests.md`. Each tells only what happened in that run. Record against a public replay (a demo repository with the same lock change), never the store's private code.

## 1. Built for the wrong PHP (thingstoall)

**Length:** 45 to 60 seconds. **Format:** screen recording with captions, voice-over optional. **Source:** field test 1.

**What really happened:** the store's first Magento 2.4.9 lock was resolved with `endroid/qr-code` 6.2.0, which requires PHP 8.5. The store runs PHP 8.4. The lock did not install, and it was found by hand three days later and fixed by pinning `endroid/qr-code` below 6.2. Run through FitCheck, that first lock is **Blocked** (`MK002`, the package named). After the fix it is **Review**, not Safe: Adobe lists only PHP 8.5 for Magento 2.4.9, so PHP 8.4 is outside the supported matrix even though Composer installs.

| # | Time | On screen | Caption / voice-over |
|---|---|---|---|
| 1 | 0 to 4 s | A Magento storefront | "A new Magento 2.4.9 store. Our own." |
| 2 | 4 to 10 s | `composer.lock` scrolling, stopping on `endroid/qr-code` 6.2.0 and its `"php": "^8.5"` | "Hidden in the lock: a QR code library that needs PHP 8.5." |
| 3 | 10 to 15 s | A terminal: `composer install` failing on PHP 8.4 | "The server runs 8.4. Install fails." |
| 4 | 15 to 19 s | Black card, white text | "We found it by hand. Three days later." |
| 5 | 19 to 30 s | The same repository with MageKwik FitCheck: red check, comment "MageKwik FitCheck: Blocked", the MK002 line | "FitCheck reads the lock on every run. Blocked: endroid/qr-code 6.2.0 needs PHP ^8.5." |
| 6 | 30 to 38 s | The fix commit, `"endroid/qr-code": "<6.2"`; the check turns green, the comment changes to Review | "Pin it. The build passes." |
| 7 | 38 to 46 s | The comment's MK001 warning: "PHP 8.4 is not supported by Magento 2.4.9. Supported: 8.5" | "But it still will not say Safe. Adobe supports 2.4.9 on PHP 8.5 only." |
| 8 | 46 to 52 s | The three-line install for GitHub, GitLab and Bitbucket | "Free. Runs in your CI. No code leaves your runner." |
| 9 | 52 to 56 s | Logo and URL | "MageKwik FitCheck. Know before you merge." |

**To record it**

1. Build a public replay repository from `tests/fixtures/stores/`: a 2.4.9 lock with `endroid/qr-code` 6.2.0, and `.magekwik-fitcheck.yml` declaring `php: "8.4"`. Push it, so `main` shows Blocked. Do not use the thingstoall repository: it is private.
2. Open a PR that pins `endroid/qr-code` to 6.1.3, record the check passing and the comment showing Review with the MK001 warning.

**Claims to keep true:** "found by hand" and "three days later" (first lock 2026-11-23, fixed 2026-11-26); Blocked before the fix and Review after, with PHP 8.4 declared; the versions above. The failure was at install, not in production: do not say the store went down. FitCheck was not running on this store then; this is a replay, so say "would have" in any written copy.

## 2. The upgrade that left the database behind (magekwik.com)

**Length:** 30 to 45 seconds. **Source:** field test 2.

**What really happened:** the store's Magento 2.4.8-p3 to 2.4.9 upgrade changed the code and the lock, but the Warden stack stayed on MariaDB 11.4 and PHP 8.4. Adobe lists MariaDB 12.3 and PHP 8.5 only for 2.4.9. Run on that upgrade commit, FitCheck says **Review** and names both as introduced by the change, with the line in `.env`.

| # | Time | On screen | Caption / voice-over |
|---|---|---|---|
| 1 | 0 to 5 s | A PR: "Upgrade Magento 2.4.8-p3 to 2.4.9", diff of `composer.json` and `composer.lock` | "Magento upgraded. Tests pass." |
| 2 | 5 to 12 s | The `.env` file, unchanged: `MYSQL_DISTRIBUTION_VERSION=11.4`, `PHP_VERSION=8.4` | "But nobody touched the stack." |
| 3 | 12 to 25 s | The FitCheck comment: Review; "Introduced by this change": MariaDB 11.4 and PHP 8.4 not supported by 2.4.9, the line numbers | "FitCheck knows 2.4.9 wants MariaDB 12.3 and PHP 8.5. It points at the line." |
| 4 | 25 to 32 s | Black card | "The code moved. The database did not. Now you know before production does." |
| 5 | 32 to 38 s | Install snippet, logo | "MageKwik FitCheck. Free, in your CI." |

**Claims to keep true:** the verdict is Review, not Blocked (the stack file is a local Warden file, so severity is one level lower). Say "flags", not "blocks". The upgrade happened; whether production ran on the old stack is not known, so do not claim an outage.

## 5. The lock nobody updated (a client store)

**Length:** 30 to 40 seconds. **Source:** field test 5.

**What really happened:** during a 2.4.6 patch upgrade on a client's B2B store, a commit changed `composer.json` and committed a `composer.lock` that no longer matched it. `composer validate` on that commit says the lock is not up to date. FitCheck gives **Blocked** (`MK003.stale-hash`). The next commits put it right.

| # | Time | On screen | Caption / voice-over |
|---|---|---|---|
| 1 | 0 to 5 s | A PR: "Apply the 2.4.6-p13 patch", composer.json and a large composer.lock diff | "A security patch. A thousand lines of lock file." |
| 2 | 5 to 12 s | Terminal: `composer install` printing "The lock file is not up to date with the latest changes in composer.json" | "Composer warns, then installs the old versions anyway." |
| 3 | 12 to 24 s | FitCheck: red check, "Blocked: composer.lock is out of date with composer.json", the fix line | "FitCheck blocks it: the lock does not match what you asked for." |
| 4 | 24 to 32 s | The fix commit, check turns green | "Re-run the update, commit the lock, merge." |
| 5 | 32 to 38 s | Install snippet, logo | "MageKwik FitCheck." |

**Before using it:** this is a client's store. Do not name or show the client, its repository or its commit messages; record on a public replay (any fixture with a `composer.json` change and the old lock). Ask the client before saying "a client store" in public copy, or say "a real Magento store".

## 6. The doors nobody counted (thingstoall, FitCheck Security map)

**Length:** 30 to 40 seconds. **Source:** `security:map` on thingstoall, 2026-12-09 (`docs/FitCheck Security Build Brief.md`, review section).

**What really happened:** one small Hyvä store. The map found 115 places a logged-out visitor reaches custom or private module code (20 in the store's own modules, 95 in paid and Marketplace ones), 7 actions with the CSRF check switched off (2 in MageKwik's own modules), and 2 admin URLs in Marketplace payment modules whose class skips Magento's admin login check. No flaw is confirmed: these are doors, not break-ins.

| # | Time | On screen | Caption / voice-over |
|---|---|---|---|
| 1 | 0 to 5 s | A storefront, then the `app/code` and `vendor/` folders | "Public scanners see the core. Who reads the rest?" |
| 2 | 5 to 14 s | The job summary table: 115 anonymous entry points | "One small store: 115 doors anyone can open without logging in." |
| 3 | 14 to 24 s | The "Worth a look" list: CSRF off, admin URL with no login check | "Some of them skip checks you assumed were there." |
| 4 | 24 to 32 s | The fix in our own module: CSRF back on | "We started with our own code." |
| 5 | 32 to 38 s | Install snippet, logo | "FitCheck Security map. Free, in your CI, nothing leaves the runner." |

**Claims to keep true:** say "doors" or "entry points", never "vulnerabilities". The admin-URL finding says the login check "may not run"; do not claim it is exploitable. Do not show or name the vendor modules or file paths: they are paid code inside a private repo. Step 4 only once the two CSRF-exempt MageKwik actions are actually reviewed and changed. Settle the employer-contract question in the brief's risks before publishing.

## Not used for a story

- **Field test 3 (d89 demo):** six routine module updates, nothing introduced. Good for a "stays quiet" line in a longer cut, not a story on its own.
- **Field test 4 (local instance):** the same finding as story 2 (stack behind 2.4.9), with no change to show it on.
