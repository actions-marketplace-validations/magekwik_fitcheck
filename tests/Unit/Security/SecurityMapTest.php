<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Security;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\SurfaceMap;
use PHPUnit\Framework\TestCase;

/**
 * One test per entry type in the build brief, against two fixture stores: store-exposed has a
 * door of every kind, store-guarded has the same kinds correctly guarded.
 */
final class SecurityMapTest extends TestCase
{
    private const EXPOSED = __DIR__ . '/../../fixtures/security/store-exposed';
    private const GUARDED = __DIR__ . '/../../fixtures/security/store-guarded';

    /** @var array<string, SurfaceMap> */
    private static array $maps = [];

    private static function map(string $dir): SurfaceMap
    {
        return self::$maps[$dir] ??= (new MapBuilder())->build($dir);
    }

    private static function entry(string $type, string $route, string $dir = self::EXPOSED): EntryPoint
    {
        foreach (self::map($dir)->entries as $entry) {
            if ($entry->type === $type && $entry->route === $route) {
                return $entry;
            }
        }
        self::fail(sprintf('No %s entry for %s', $type, $route));
    }

    private static function hasEntry(string $type, string $route, string $dir = self::EXPOSED): bool
    {
        foreach (self::map($dir)->entries as $entry) {
            if ($entry->type === $type && $entry->route === $route) {
                return true;
            }
        }

        return false;
    }

    public function testInventoryOriginsComeFromTheLockNotTheDownloadHost(): void
    {
        $inventory = self::map(self::EXPOSED)->inventory;
        $origins = [];
        foreach ($inventory->modules as $module) {
            $origins[$module->package ?? $module->label()] = $module->origin;
        }
        self::assertSame(Origin::CORE, $origins['magento/module-newsletter']);
        // Served from repo.magento.com like core, but it is a Marketplace extension.
        self::assertSame(Origin::PRIVATE, $origins['acme/module-pay']);
        self::assertSame(Origin::PRIVATE, $origins['vendorx/module-missing']);
        self::assertSame(Origin::PUBLIC, $origins['open/module-reviews']);
        self::assertSame(Origin::CUSTOM, $origins['Shop_Blog']);
    }

    public function testDisabledModulesAreListedButNotMapped(): void
    {
        $map = self::map(self::EXPOSED);
        self::assertSame(['Shop_Old'], array_map(static fn($m) => $m->label(), $map->inventory->disabled()));
        self::assertFalse(self::hasEntry(EntryPoint::REST, '/rest/V1/old'));
    }

    public function testPrivateModulesWithoutSourceAreReportedNotDropped(): void
    {
        $map = self::map(self::EXPOSED);
        self::assertSame(['vendorx/module-missing'], array_map(static fn($m) => $m->label(), $map->inventory->unmappedAudited()));
        self::assertStringContainsString('1 private module listed in composer.lock is not on disk', implode("\n", $map->notes));
    }

    public function testRestRoutesTakeTheirLevelFromWebapiResources(): void
    {
        $anonymous = self::entry(EntryPoint::REST, '/rest/V1/blog/posts/:id');
        self::assertSame(AuthLevel::ANONYMOUS, $anonymous->auth);
        self::assertSame('Shop\Blog\Model\PostRepository', $anonymous->handlerClass, 'interface resolved through the di.xml preference');
        self::assertSame('get', $anonymous->handlerMethod);
        self::assertSame(8, $anonymous->line);

        $customer = self::entry(EntryPoint::REST, '/rest/V1/blog/mine/comments');
        self::assertSame(AuthLevel::CUSTOMER, $customer->auth);
        self::assertTrue($customer->has('customer_bound'));

        self::assertSame(AuthLevel::ADMIN, self::entry(EntryPoint::REST, '/rest/V1/blog/posts')->auth);
    }

    public function testAnInterfaceWithNoPreferenceIsUnresolvedNotDropped(): void
    {
        $entry = self::entry(EntryPoint::REST, '/rest/V1/blog/stats');
        self::assertFalse($entry->resolved);
        self::assertStringContainsString('no preference in di.xml', (string) $entry->unresolvedReason);
    }

    public function testFrontendControllersAreAnonymousUnlessTheyStopLoggedOutVisitors(): void
    {
        $view = self::entry(EntryPoint::CONTROLLER, '/blog/post/view');
        self::assertSame(AuthLevel::ANONYMOUS, $view->auth);
        self::assertSame('GET', $view->httpMethod);

        self::assertSame(AuthLevel::CUSTOMER, self::entry(EntryPoint::CONTROLLER, '/blog/account/index')->auth);
        // Calls isLoggedIn() only to pick a branch: still open to guests.
        self::assertSame(AuthLevel::ANONYMOUS, self::entry(EntryPoint::CONTROLLER, '/blog/subscribe/index')->auth);
        self::assertSame(AuthLevel::CUSTOMER, self::entry(EntryPoint::CONTROLLER, '/safeshop/orders/history', self::GUARDED)->auth);
        // Found by the AI step in a local test: authenticate() with its result ignored stops nothing.
        self::assertSame(AuthLevel::ANONYMOUS, self::entry(EntryPoint::CONTROLLER, '/blog/account/orders')->auth);
    }

    public function testCustomRoutersAreAnonymousEntryPoints(): void
    {
        $router = self::entry(EntryPoint::ROUTER, 'router shop_blog');
        self::assertSame(AuthLevel::ANONYMOUS, $router->auth);
        self::assertSame('Shop\Blog\Controller\Router', $router->handlerClass);
        self::assertSame('match', $router->handlerMethod);
        self::assertFalse(self::hasEntry(EntryPoint::ROUTER, 'router shop_blog_off'), 'disabled routers are left out');
        self::assertFalse(self::hasEntry(EntryPoint::CONTROLLER, '/blog//router'), 'a router class is not an action');
    }

    public function testCsrfExemptActionsAreFlagged(): void
    {
        self::assertTrue(self::entry(EntryPoint::CONTROLLER, '/blog/post/like')->has('csrf_exempt'));
        self::assertFalse(self::entry(EntryPoint::CONTROLLER, '/blog/post/view')->has('csrf_exempt'));
    }

    public function testGraphQlOperationsTakeTheirLevelFromTheResolver(): void
    {
        $post = self::entry(EntryPoint::GRAPHQL, 'query blogPost');
        self::assertSame(AuthLevel::ANONYMOUS, $post->auth);
        self::assertSame('Shop\Blog\Model\Resolver\Post', $post->handlerClass);
        self::assertSame(AuthLevel::CUSTOMER, self::entry(EntryPoint::GRAPHQL, 'query blogDrafts')->auth);
        self::assertSame(AuthLevel::CUSTOMER, self::entry(EntryPoint::GRAPHQL, 'mutation addBlogComment')->auth);
        self::assertSame(AuthLevel::CUSTOMER, self::entry(EntryPoint::GRAPHQL, 'query safeOrders', self::GUARDED)->auth);

        $typeOnly = self::entry(EntryPoint::GRAPHQL, 'query blogTypeOnly');
        self::assertFalse($typeOnly->resolved);
        self::assertSame(AuthLevel::UNKNOWN, $typeOnly->auth);
        self::assertFalse(self::hasEntry(EntryPoint::GRAPHQL, 'query title'), 'fields of other types are not operations');
    }

    public function testAdminControllersAreFlaggedWhenAnyAdminCanCallThem(): void
    {
        self::assertTrue(self::entry(EntryPoint::ADMIN_CONTROLLER, '/admin/blogadmin/post/export')->has('missing_admin_resource'));
        self::assertTrue(self::entry(EntryPoint::ADMIN_CONTROLLER, '/admin/blogadmin/post/purge')->has('isallowed_true'));
        self::assertSame([], self::entry(EntryPoint::ADMIN_CONTROLLER, '/admin/blogadmin/post/save')->flags);
        self::assertSame([], self::entry(EntryPoint::ADMIN_CONTROLLER, '/admin/acmepay/order/refund')->flags);
    }

    public function testAdminControllersThatExtendNoClassAreNotBackendActions(): void
    {
        // Decidable without vendor/: the class extends nothing, so it cannot be a backend action.
        $preview = self::entry(EntryPoint::ADMIN_CONTROLLER, '/admin/blogadmin/post/preview');
        self::assertSame(['not_backend_action'], $preview->flags);
        self::assertSame(AuthLevel::UNKNOWN, $preview->auth);
        // A parent outside the project files (Magento\Backend\App\Action here) is not judged.
        self::assertNotContains('not_backend_action', self::entry(EntryPoint::ADMIN_CONTROLLER, '/admin/blogadmin/post/save')->flags);
    }

    public function testPluginsOnAnonymousCoreRoutesInheritTheRouteLevel(): void
    {
        $plugin = self::entry(EntryPoint::PLUGIN, 'POST /newsletter/subscriber/newaction');
        self::assertSame(AuthLevel::ANONYMOUS, $plugin->auth);
        self::assertSame('Shop\Blog\Plugin\NewsletterPlugin', $plugin->handlerClass);
        self::assertSame('afterExecute', $plugin->handlerMethod);
        // A plugin on a class no route reaches is not an entry point.
        self::assertCount(1, array_filter(self::map(self::EXPOSED)->entries, static fn(EntryPoint $e) => $e->type === EntryPoint::PLUGIN));
    }

    public function testObserversOnGuestEventsOnly(): void
    {
        self::assertSame(AuthLevel::ANONYMOUS, self::entry(EntryPoint::OBSERVER, 'event checkout_submit_all_after')->auth);
        self::assertTrue(self::hasEntry(EntryPoint::OBSERVER, 'event controller_action_predispatch_checkout_index_index'), 'prefix pattern');
        self::assertFalse(self::hasEntry(EntryPoint::OBSERVER, 'event admin_system_config_changed_section_blog'));
    }

    public function testWebhookReceiversWithoutASignatureCheckAreFlagged(): void
    {
        $notify = self::entry(EntryPoint::CONTROLLER, '/acmepay/webhook/notify');
        self::assertTrue($notify->has('webhook'));
        self::assertTrue($notify->has('no_signature_check'));

        $signed = self::entry(EntryPoint::CONTROLLER, '/acmepay/webhook/signed');
        self::assertTrue($signed->has('webhook'));
        self::assertFalse($signed->has('no_signature_check'), 'the injected verifier checks the signature');
    }

    public function testStrayScriptsUnderPub(): void
    {
        self::assertFalse(self::hasEntry(EntryPoint::STRAY_SCRIPT, '/index.php'), 'Magento ships pub/index.php');
        self::assertTrue(self::hasEntry(EntryPoint::STRAY_SCRIPT, '/tools/info.php'));
        self::assertTrue(self::entry(EntryPoint::STRAY_SCRIPT, '/media/catalog/cache.php')->has('upload_dir_php'));
    }

    /** Found on a real store: a WordPress install under pub/ listed as 1,606 separate scripts. */
    public function testAWebApplicationUnderPubIsOneEntryWithItsVersion(): void
    {
        $blog = self::entry(EntryPoint::BUNDLED_APP, '/blog/');
        self::assertSame(['bundled_app'], $blog->flags);
        self::assertSame(['app' => 'WordPress', 'version' => '7.1.2', 'php_files' => 4], $blog->extra);
        self::assertFalse(self::hasEntry(EntryPoint::STRAY_SCRIPT, '/blog/index.php'), 'Its files are not listed one by one.');
        self::assertTrue(self::entry(EntryPoint::STRAY_SCRIPT, '/blog/wp-content/uploads/2026/12/cache.php')->has('upload_dir_php'), 'PHP in its upload folder still is.');
    }

    public function testCronJobsAndConsumersAreSecondOrderAndKeptOutOfTheHeadline(): void
    {
        $cron = self::entry(EntryPoint::CRON, 'cron shop_blog_digest');
        self::assertTrue($cron->has('second_order'));
        self::assertSame('Shop\Blog\Cron\Digest', $cron->handlerClass);
        $consumer = self::entry(EntryPoint::CONSUMER, 'consumer shop.blog.comments');
        self::assertSame('process', $consumer->handlerMethod);
        self::assertNotContains($cron, self::map(self::EXPOSED)->anonymousAudited());
    }

    public function testTemplateFilterCallsAreFound(): void
    {
        $entry = self::entry(EntryPoint::TEMPLATE_DIRECTIVE, 'Shop\Blog\Model\Renderer::render()');
        self::assertSame(AuthLevel::UNKNOWN, $entry->auth);
        self::assertSame(14, $entry->line);
    }

    public function testFilesThatDoNotParseAreReported(): void
    {
        self::assertSame(['vendor/acme/module-pay/Controller/Adminhtml/Report/Broken.php'], self::map(self::EXPOSED)->parseErrors);
    }

    public function testGuardedStoreHasNoAnonymousEntryPointsAndNoFlags(): void
    {
        $map = self::map(self::GUARDED);
        self::assertSame([], $map->anonymousAudited());
        foreach ($map->listed() as $entry) {
            self::assertSame([], array_diff($entry->flags, ['customer_bound']), $entry->display());
        }
        self::assertSame(['anonymous' => 0, 'customer' => 3, 'admin' => 1, 'unknown' => 0], $map->counts()[Origin::CUSTOM]);
    }

    public function testCountsAndHeadlineOnTheExposedStore(): void
    {
        $map = self::map(self::EXPOSED);
        self::assertCount(18, $map->anonymousAudited());
        self::assertSame(15, $map->counts()[Origin::CUSTOM][AuthLevel::ANONYMOUS]);
        self::assertSame(3, $map->counts()[Origin::PRIVATE][AuthLevel::ANONYMOUS]);
    }
}
