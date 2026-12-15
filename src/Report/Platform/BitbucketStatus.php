<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Report\Platform;

/**
 * A named line in the pull request's builds panel ("FitCheck · Compatibility: Review · 0 errors"),
 * as other CI services post them: a commit build status (Bitbucket REST API, commit statuses). It is
 * sent through the Pipelines auth proxy first, which needs no credentials; when Bitbucket refuses
 * that, with BITBUCKET_ACCESS_TOKEN if set. A failure is a notice and never changes the exit code.
 */
final class BitbucketStatus
{
    /** The API limits the description; keep it to one line in the panel. */
    private const DESCRIPTION_LENGTH = 140;

    public static function post(PlatformContext $context, string $key, string $name, bool $passed, string $description): void
    {
        $workspace = $context->env('BITBUCKET_WORKSPACE');
        $slug = $context->env('BITBUCKET_REPO_SLUG');
        $commit = $context->env('BITBUCKET_COMMIT');
        if ($workspace === null || $slug === null || $commit === null) {
            return;
        }
        $path = sprintf('/2.0/repositories/%s/%s/commit/%s/statuses/build', rawurlencode($workspace), rawurlencode($slug), rawurlencode($commit));
        $body = [
            'key' => $key,
            'state' => $passed ? 'SUCCESSFUL' : 'FAILED',
            'name' => $name,
            'description' => self::cut($description),
            'url' => self::url($context, $workspace, $slug),
        ];
        $branch = $context->env('BITBUCKET_BRANCH');
        if ($branch !== null) {
            $body['refname'] = $branch;
        }
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        $response = $context->http->request('POST', 'http://api.bitbucket.org' . $path, $headers, $json, BitbucketReporter::proxy($context));
        if ($response->ok()) {
            return;
        }
        $token = $context->env('BITBUCKET_ACCESS_TOKEN');
        if ($token !== null) {
            $response = $context->http->request('POST', 'https://api.bitbucket.org' . $path, $headers + ['Authorization' => 'Bearer ' . $token], $json);
            if ($response->ok()) {
                return;
            }
        }
        $context->notice(sprintf(
            'Could not add "%s" to the pull request\'s builds (%s). %s',
            $name,
            $response->status === 0 ? 'no answer' : 'HTTP ' . $response->status,
            $token === null
                ? 'Add a repository access token with Repositories: Read and Pull requests: Write as the secured variable FITCHECK_ACCESS_TOKEN and pass it as BITBUCKET_ACCESS_TOKEN.'
                : 'Check that the access token can read the repository.',
        ));
    }

    /** The pipeline run, or the step when Bitbucket gives its ID. */
    private static function url(PlatformContext $context, string $workspace, string $slug): string
    {
        $build = $context->env('BITBUCKET_BUILD_NUMBER');
        if ($build === null) {
            return 'https://magekwik.com/fitcheck';
        }
        $url = sprintf('https://bitbucket.org/%s/%s/pipelines/results/%s', rawurlencode($workspace), rawurlencode($slug), rawurlencode($build));
        $step = $context->env('BITBUCKET_STEP_UUID');

        return $step === null ? $url : $url . '/steps/' . rawurlencode($step);
    }

    private static function cut(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($chars) <= self::DESCRIPTION_LENGTH) {
            return $text;
        }

        return rtrim(implode('', array_slice($chars, 0, self::DESCRIPTION_LENGTH - 3))) . '...';
    }
}
