<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Report\Platform;

use Magekwik\FitCheck\Report\Platform\BitbucketReporter;
use Magekwik\FitCheck\Report\Platform\BitbucketStatus;
use Magekwik\FitCheck\Report\Platform\PlatformContext;
use Magekwik\FitCheck\Tests\Http\ReplayHttpClient;
use Magekwik\FitCheck\Tests\ReportFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

final class BitbucketReporterTest extends TestCase
{
    private const TOKEN = 'bbat-faketoken0000000000';

    /**
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    private static function env(array $extra = []): array
    {
        return $extra + [
            'BITBUCKET_BUILD_NUMBER' => '12',
            'BITBUCKET_WORKSPACE' => 'acme',
            'BITBUCKET_REPO_SLUG' => 'store',
            'BITBUCKET_COMMIT' => 'abc123',
        ];
    }

    private function publish(string $fixture, array $env, ReplayHttpClient $http): PlatformContext
    {
        $output = new BufferedOutput();
        $env += ['BITBUCKET_CLONE_DIR' => ReportFactory::dir($fixture)];
        $context = new PlatformContext($env, $http, ReportFactory::dir($fixture));
        (new BitbucketReporter())->publish(ReportFactory::fixture($fixture), $context, $output);
        self::assertStringNotContainsString(self::TOKEN, $output->fetch());

        return $context;
    }

    public function testCodeInsightsThroughTheProxyAndStickyComment(): void
    {
        $http = ReplayHttpClient::fromFile('bitbucket-insights-and-comment');
        $context = $this->publish('os-2.4.7-renovate-mariadb-bump', self::env(['BITBUCKET_PR_ID' => '9', 'BITBUCKET_ACCESS_TOKEN' => self::TOKEN]), $http);
        $http->assertDone();
        self::assertSame([], $context->notices);
        self::assertArrayNotHasKey('Authorization', $http->sent[0]['headers'], 'the proxy adds credentials');
    }

    public function testReportBodyFitsTheApi(): void
    {
        $body = BitbucketReporter::reportBody(ReportFactory::fixture('os-2.4.7-renovate-mariadb-bump'));
        self::assertSame(['title', 'details', 'report_type', 'reporter', 'result', 'link', 'data'], array_keys($body));
        self::assertLessThanOrEqual(10, count($body['data']));
        foreach ($body['data'] as $item) {
            self::assertContains($item['type'], ['BOOLEAN', 'DATE', 'DURATION', 'LINK', 'NUMBER', 'PERCENTAGE', 'TEXT']);
        }
        self::assertSame('PASSED', BitbucketReporter::reportBody(ReportFactory::fixture('no-infra-detected'))['result'], 'Review passes the check');
    }

    public function testAnnotationsUseAllowedValues(): void
    {
        $context = new PlatformContext(self::env(), new ReplayHttpClient([]), ReportFactory::dir('os-2.4.7-to-2.4.8-upgrade'));
        $annotations = BitbucketReporter::annotations(ReportFactory::fixture('os-2.4.7-to-2.4.8-upgrade'), $context);
        self::assertNotEmpty($annotations);
        foreach ($annotations as $a) {
            self::assertContains($a['annotation_type'], ['VULNERABILITY', 'CODE_SMELL', 'BUG']);
            self::assertContains($a['severity'], ['CRITICAL', 'HIGH', 'MEDIUM', 'LOW']);
            self::assertContains($a['result'] ?? 'FAILED', ['PASSED', 'FAILED', 'SKIPPED', 'IGNORED']);
            self::assertLessThanOrEqual(450, mb_strlen($a['summary']));
        }
        self::assertSame(count($annotations), count(array_unique(array_column($annotations, 'external_id'))));
    }

    public function testInsidePipeUsesTheDockerHostProxyAndAFailureIsANotice(): void
    {
        $http = ReplayHttpClient::fromFile('bitbucket-proxy-down');
        $context = $this->publish('os-2.4.7-bad-mariadb', self::env(['BITBUCKET_PIPE_STORAGE_DIR' => '/opt/atlassian/pipelines/agent/build/.bitbucket/pipelines/generated/pipeline/pipes']), $http);
        $http->assertDone();
        self::assertStringContainsString('the Pipelines proxy did not answer', $context->notices[0]);
        self::assertStringContainsString('"FitCheck · Compatibility" is not in the pull request\'s builds: Bitbucket needs a repository access token', $context->notices[1]);
    }

    public function testNoTokenNoComment(): void
    {
        $http = new ReplayHttpClient([
            ['request' => ['method' => 'PUT', 'url' => 'http://api.bitbucket.org/2.0/repositories/acme/store/commit/abc123/reports/magekwik-fitcheck'], 'response' => ['status' => 200, 'body' => '{}']],
            ['request' => ['method' => 'POST', 'url' => 'http://api.bitbucket.org/2.0/repositories/acme/store/commit/abc123/reports/magekwik-fitcheck/annotations'], 'response' => ['status' => 200, 'body' => '[]']],
        ]);
        $this->publish('os-2.4.7-bad-mariadb', self::env(['BITBUCKET_PR_ID' => '9']), $http);
        $http->assertDone();
    }

    public function testForeignNextLinksAreNotFollowedWithTheToken(): void
    {
        $http = new ReplayHttpClient([
            ['request' => ['method' => 'PUT', 'url' => 'http://api.bitbucket.org/2.0/repositories/acme/store/commit/abc123/reports/magekwik-fitcheck'], 'response' => ['status' => 200, 'body' => '{}']],
            ['request' => ['method' => 'POST', 'url' => 'http://api.bitbucket.org/2.0/repositories/acme/store/commit/abc123/reports/magekwik-fitcheck/annotations'], 'response' => ['status' => 200, 'body' => '[]']],
            ['request' => ['method' => 'POST', 'url' => 'https://api.bitbucket.org/2.0/repositories/acme/store/commit/abc123/statuses/build', 'headers' => ['Authorization' => 'Bearer ' . self::TOKEN]], 'response' => ['status' => 201, 'body' => '{}']],
            ['request' => ['method' => 'GET', 'url' => 'https://api.bitbucket.org/2.0/repositories/acme/store/pullrequests/9/comments?pagelen=100'], 'response' => ['status' => 200, 'body' => ['values' => [], 'next' => 'https://evil.example/steal']]],
            ['request' => ['method' => 'POST', 'url' => 'https://api.bitbucket.org/2.0/repositories/acme/store/pullrequests/9/comments'], 'response' => ['status' => 201, 'body' => ['id' => 1]]],
        ]);
        $this->publish('os-2.4.7-bad-mariadb', self::env(['BITBUCKET_PR_ID' => '9', 'BITBUCKET_ACCESS_TOKEN' => self::TOKEN]), $http);
        $http->assertDone();
    }

    /** Like other CI services: a named line in the builds panel. The proxy answers commit statuses with 502, so the token is needed. */
    public function testNamedBuildLineIsPostedWithTheToken(): void
    {
        $http = new ReplayHttpClient([
            ['request' => ['method' => 'POST', 'url' => 'https://api.bitbucket.org/2.0/repositories/acme/store/commit/abc123/statuses/build', 'headers' => ['Authorization' => 'Bearer ' . self::TOKEN], 'body_contains' => ['"state":"SUCCESSFUL"', '"refname":"feature/x"', '"name":"FitCheck · Security"', '/pipelines/results/12/steps/%7Bstep%7D']], 'response' => ['status' => 201, 'body' => '{}']],
        ]);
        $context = new PlatformContext(self::env(['BITBUCKET_ACCESS_TOKEN' => self::TOKEN, 'BITBUCKET_BRANCH' => 'feature/x', 'BITBUCKET_STEP_UUID' => '{step}']), $http, '.');
        BitbucketStatus::post($context, 'fitcheck-security', 'FitCheck · Security', true, 'Passed · 0 new items need a decision');
        $http->assertDone();
        self::assertSame([], $context->notices);
    }

    public function testNamedBuildLineWithoutATokenIsOneNoticeAndNoRequest(): void
    {
        $http = new ReplayHttpClient([]);
        $context = new PlatformContext(self::env(), $http, '.');
        BitbucketStatus::post($context, 'fitcheck-security', 'FitCheck · Security', true, 'Passed');
        $http->assertDone();
        self::assertCount(1, $context->notices);
        self::assertStringContainsString('FITCHECK_ACCESS_TOKEN', $context->notices[0]);
    }

    public function testARefusedTokenSaysWhichPermissions(): void
    {
        $http = new ReplayHttpClient([
            ['request' => ['method' => 'POST', 'url' => 'https://api.bitbucket.org/2.0/repositories/acme/store/commit/abc123/statuses/build'], 'response' => ['status' => 403, 'body' => '{}']],
        ]);
        $context = new PlatformContext(self::env(['BITBUCKET_ACCESS_TOKEN' => self::TOKEN]), $http, '.');
        BitbucketStatus::post($context, 'fitcheck-security', 'FitCheck · Security', false, 'Failed');
        self::assertStringContainsString('(HTTP 403). Check that BITBUCKET_ACCESS_TOKEN', $context->notices[0]);
        self::assertStringNotContainsString(self::TOKEN, $context->notices[0]);
    }
}
