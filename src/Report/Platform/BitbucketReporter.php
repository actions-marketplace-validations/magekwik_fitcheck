<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Report\Platform;

use Magekwik\FitCheck\Check\Finding;
use Magekwik\FitCheck\Check\Severity;
use Magekwik\FitCheck\Report\MarkdownReporter;
use Magekwik\FitCheck\Report\Report;
use Magekwik\FitCheck\Report\TextReporter;
use Magekwik\FitCheck\Support\Json;
use Magekwik\FitCheck\Verdict\Verdict;
use Magekwik\FitCheck\Verdict\VerdictEngine;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Bitbucket Pipelines (docs/05-platforms.md, Bitbucket Cloud):
 * - no-token path: text report in the log, and a Code Insights report with annotations on the commit,
 *   sent through the Pipelines auth proxy (no credentials; http://api.bitbucket.org through
 *   localhost:29418 from a step, host.docker.internal:29418 from inside a pipe);
 * - a named line in the pull request's builds panel (BitbucketStatus), proxy first, then the token;
 * - comment path: one sticky pull request comment with BITBUCKET_ACCESS_TOKEN (pullrequest:write).
 */
final class BitbucketReporter implements PlatformReporter
{
    public const REPORT_ID = 'magekwik-fitcheck';
    public const MAX_ANNOTATIONS = 1000;
    public const ANNOTATIONS_PER_REQUEST = 100;
    /** No documented limit; 450 keeps well inside what the UI shows (see docs/DECISIONS.md). */
    private const SUMMARY_LENGTH = 450;
    private const DETAILS_LENGTH = 2000;
    private const PAGES = 10;

    public function name(): string
    {
        return 'bitbucket';
    }

    public function publish(Report $report, PlatformContext $context, OutputInterface $output): void
    {
        $output->write((new TextReporter())->render($report, $output->isDecorated()), false, $output->isDecorated() ? OutputInterface::OUTPUT_NORMAL : OutputInterface::OUTPUT_RAW);
        $this->insights($report, $context);
        BitbucketStatus::post(
            $context,
            self::REPORT_ID,
            'FitCheck · Compatibility',
            (new VerdictEngine())->exitCode($report->verdict, $context->failOn) === 0,
            sprintf('%s · %s', Verdict::label($report->verdict), $report->summaryParts()),
        );
        $this->comment($report, $context);
    }

    public static function proxy(PlatformContext $context): string
    {
        return $context->env('FITCHECK_BITBUCKET_PROXY')
            ?? ($context->env('BITBUCKET_PIPE_STORAGE_DIR') !== null ? 'http://host.docker.internal:29418' : 'http://localhost:29418');
    }

    private function insights(Report $report, PlatformContext $context): void
    {
        $workspace = $context->env('BITBUCKET_WORKSPACE');
        $slug = $context->env('BITBUCKET_REPO_SLUG');
        $commit = $context->env('BITBUCKET_COMMIT');
        if ($workspace === null || $slug === null || $commit === null) {
            return;
        }
        $base = sprintf('http://api.bitbucket.org/2.0/repositories/%s/%s/commit/%s/reports/%s', rawurlencode($workspace), rawurlencode($slug), rawurlencode($commit), self::REPORT_ID);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
        $proxy = self::proxy($context);

        $response = $context->http->request('PUT', $base, $headers, (string) json_encode(self::reportBody($report)), $proxy);
        if (!$response->ok()) {
            $context->notice(sprintf('Could not create the Code Insights report (%s). The report is in the log above.', $response->status === 0 ? 'the Pipelines proxy did not answer' : 'HTTP ' . $response->status));

            return;
        }
        $annotations = self::annotations($report, $context);
        foreach (array_chunk($annotations, self::ANNOTATIONS_PER_REQUEST) as $batch) {
            $response = $context->http->request('POST', $base . '/annotations', $headers, (string) json_encode($batch), $proxy);
            if (!$response->ok()) {
                $context->notice(sprintf('Could not add Code Insights annotations (HTTP %d).', $response->status));

                return;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function reportBody(Report $report): array
    {
        $data = [
            ['title' => 'Verdict', 'type' => 'TEXT', 'value' => Verdict::label($report->verdict)],
            ['title' => 'Errors', 'type' => 'NUMBER', 'value' => $report->count(Severity::ERROR)],
            ['title' => 'Warnings', 'type' => 'NUMBER', 'value' => $report->count(Severity::WARNING)],
            ['title' => 'Magento', 'type' => 'TEXT', 'value' => $report->magento->label()],
            ['title' => 'Matrix data', 'type' => 'TEXT', 'value' => $report->matrixGenerated],
        ];
        if ($report->mode === 'check') {
            $data[] = ['title' => 'New errors', 'type' => 'NUMBER', 'value' => $report->introducedErrors()];
        }

        return [
            'title' => 'FitCheck',
            'details' => self::cut(sprintf('%s · %s', Verdict::label($report->verdict), $report->summaryParts()), self::DETAILS_LENGTH),
            'report_type' => 'BUG',
            'reporter' => 'FitCheck',
            'result' => $report->verdict === Verdict::BLOCKED ? 'FAILED' : 'PASSED',
            'link' => 'https://magekwik.com/fitcheck',
            'data' => $data,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function annotations(Report $report, PlatformContext $context): array
    {
        $out = [];
        foreach ($report->primaryFindings() as $finding) {
            if ($finding->location === null || count($out) >= self::MAX_ANNOTATIONS) {
                continue;
            }
            $annotation = [
                'external_id' => 'fitcheck-' . substr($finding->fingerprint(), 0, 32),
                'annotation_type' => $finding->severity === Severity::INFO ? 'CODE_SMELL' : 'BUG',
                'summary' => self::cut($finding->check . ': ' . $finding->title, self::SUMMARY_LENGTH),
                'details' => self::cut($finding->message . "\nFix: " . $finding->fix, self::DETAILS_LENGTH),
                'path' => $context->repoPath($finding->location['file'], $context->env('BITBUCKET_CLONE_DIR')),
                'severity' => self::severity($finding),
                'link' => $finding->docsUrl(),
            ];
            if ($finding->location['line'] !== null) {
                $annotation['line'] = $finding->location['line'];
            }
            if ($finding->severity !== Severity::INFO) {
                $annotation['result'] = 'FAILED';
            }
            $out[] = $annotation;
        }

        return $out;
    }

    private static function severity(Finding $finding): string
    {
        return match ($finding->severity) {
            Severity::ERROR => 'HIGH',
            Severity::WARNING => 'MEDIUM',
            default => 'LOW',
        };
    }

    private static function cut(string $text, int $length): string
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text) <= $length ? $text : mb_substr($text, 0, $length - 3) . '...';
        }

        return strlen($text) <= $length ? $text : substr($text, 0, $length - 3) . '...';
    }

    private function comment(Report $report, PlatformContext $context): void
    {
        $pr = $context->env('BITBUCKET_PR_ID');
        $workspace = $context->env('BITBUCKET_WORKSPACE');
        $slug = $context->env('BITBUCKET_REPO_SLUG');
        if ($pr === null || $workspace === null || $slug === null) {
            return;
        }
        $token = $context->env('BITBUCKET_ACCESS_TOKEN');
        if ($token === null) {
            return; // optional: Code Insights is the default path
        }
        $api = 'https://api.bitbucket.org/2.0';
        $base = sprintf('%s/repositories/%s/%s/pullrequests/%s/comments', $api, rawurlencode($workspace), rawurlencode($slug), rawurlencode($pr));
        $headers = ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Accept' => 'application/json'];

        $existing = null;
        $url = $base . '?pagelen=100';
        for ($page = 1; $page <= self::PAGES && $url !== null && $existing === null; $page++) {
            $response = $context->http->request('GET', $url, $headers);
            if (!$response->ok()) {
                $this->failed($context, $response->status, 'read the pull request comments');

                return;
            }
            $data = $response->json();
            foreach (Json::list($data['values'] ?? null) as $comment) {
                if (Json::at($comment, 'deleted') !== true && MarkdownReporter::isOwnComment(Json::string(Json::at($comment, 'content', 'raw')) ?? '')) {
                    $existing = Json::string(Json::at($comment, 'id'));
                    break;
                }
            }
            $next = Json::string($data['next'] ?? null);
            // Only follow links back to the API host: the token must never go anywhere else.
            $url = $next !== null && str_starts_with($next, $api . '/') ? $next : null;
        }
        $body = (string) json_encode(['content' => ['raw' => (new MarkdownReporter(false))->render($report, false)]]);
        if ($existing !== null) {
            $response = $context->http->request('PUT', $base . '/' . rawurlencode($existing), $headers, $body);
        } elseif ($report->verdict === Verdict::SAFE) {
            return;
        } else {
            $response = $context->http->request('POST', $base, $headers, $body);
        }
        if (!$response->ok()) {
            $this->failed($context, $response->status, $existing !== null ? 'update the pull request comment' : 'post the pull request comment');
        }
    }

    private function failed(PlatformContext $context, int $status, string $what): void
    {
        $hint = in_array($status, [401, 403], true) ? ' Check that BITBUCKET_ACCESS_TOKEN is a repository access token with the pullrequest:write scope.' : '';
        $context->notice(sprintf('Could not %s (%s).%s The Code Insights report is on the commit.', $what, $status === 0 ? 'no response' : 'HTTP ' . $status, $hint));
    }
}
