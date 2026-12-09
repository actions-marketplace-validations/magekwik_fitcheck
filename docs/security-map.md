# FitCheck Security: entry-point map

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
| Frontend controller | `etc/frontend/routes.xml` and `Controller/**` | Anonymous unless the class or a parent stops logged-out visitors: implements `Magento\Customer\Controller\AccountInterface`, calls `authenticate()`, or has `if (!...isLoggedIn())` that returns, throws or redirects. Calling `isLoggedIn()` to pick a branch does not count |
| Custom router | `Magento\Framework\App\RouterList` items in `di.xml` | Anonymous: `match()` runs on every unclaimed storefront URL |
| GraphQL operation | `type Query` and `type Mutation` in `etc/schema.graphqls`, with `@resolver` | Customer when the resolver or a parent calls `getUserId()`, `getIsCustomer()` or `getUserType()`, or throws `GraphQlAuthorizationException`; otherwise anonymous; unknown when the resolver source is not available |
| Admin controller | `etc/adminhtml/routes.xml` and `Controller/Adminhtml/**` | Admin when the class extends `Magento\Backend\App\AbstractAction`. Unknown when it is known not to, because Magento's admin login check is a plugin on that class |
| Plugin | `<plugin>` in `di.xml` (global, frontend, webapi_rest, graphql) on a handler an anonymous or customer request reaches | The level of that route. Core routes come from the map itself, or from `data/security/core-surface.json` when `vendor/` is not installed |
| Observer | `events.xml` (global, frontend, webapi_rest, graphql) on an event in `data/security/guest-events.json` | Anonymous |
| Script under pub/ | Any `.php` under `pub/` that Magento does not ship | Anonymous |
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
| `not_backend_action` | Under an admin URL but not a backend action, so the admin login check may not run |
| `upload_dir_php` | PHP file in `pub/media` or `pub/static` |
| `customer_bound` | REST route that forces the customer ID from the token |
| `extended` | Core entry point with custom or private plugins attached |
| `preference_override` | Core handler replaced by a custom or private preference |

An entry whose handler cannot be resolved to a class and method is kept with `resolved: false` and the reason. Disabled modules (`0` in `app/etc/config.php`) are listed separately and not mapped. A module missing from `config.php` is mapped, because `setup:upgrade` enables it on the next deploy.

## Limits

- Auth levels are decided from code patterns, not by running the store. When in doubt the map reports more exposure, not less.
- The webhook signature check is a name search; read the flagged class before acting on it.
- Routes added at runtime (URL rewrites, CMS pages, routers that dispatch to other modules' actions) are reached through the routers listed in the map, not listed one by one.

## Data files

- `data/security/core-surface.json`: generated by `php tools/sync-core-surface.php <magento-project-with-vendor>`. Regenerate it for each new Magento minor release.
- `data/security/guest-events.json`: hand-kept list; each event name was found in Magento 2.4.9 source before it was added.
