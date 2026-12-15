<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Report\Platform;

/**
 * A named line in the pull request's builds panel ("FitCheck · Compatibility: Review · 0 errors"),
 * as other CI services post them: a commit build status (Bitbucket REST API, commit statuses). It needs
 * BITBUCKET_ACCESS_TOKEN: the Pipelines auth proxy answers commit statuses with HTTP 502 (seen on a
 * real store on 2026-12-15), so it is not tried. A failure is a notice and never changes the exit code.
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
        $token = $context->env('BITBUCKET_ACCESS_TOKEN');
        if ($token === null) {
            $context->notice(sprintf(
                '"%s" is not in the pull request\'s builds: Bitbucket needs a repository access token for that. Add one with Repositories: Read and Pull requests: Write as the secured variable FITCHECK_ACCESS_TOKEN and pass it as BITBUCKET_ACCESS_TOKEN. The check itself is not affected.',
                $name,
            ));

            return;
        }
        $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'Authorization' => 'Bearer ' . $token];
        $response = $context->http->request('POST', 'https://api.bitbucket.org' . $path, $headers, $json);
        if ($response->ok()) {
            return;
        }
        $context->notice(sprintf(
            'Could not add "%s" to the pull request\'s builds (%s).%s',
            $name,
            $response->status === 0 ? 'no answer' : 'HTTP ' . $response->status,
            in_array($response->status, [401, 403, 404], true) ? ' Check that BITBUCKET_ACCESS_TOKEN is a repository access token for this repository with Repositories: Read and Pull requests: Write.' : '',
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
