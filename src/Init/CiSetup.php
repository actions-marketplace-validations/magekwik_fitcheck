<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Init;

/**
 * Adds the MageKwik FitCheck wrapper to the store's CI: the GitHub Action, the GitLab component (or
 * the plain template on GitLab hosts other than gitlab.com) or the Bitbucket pipe. It writes a new file
 * when there is none, adds to an existing one only when the result still parses with the step in place,
 * and otherwise leaves the file alone and returns the snippet to paste.
 */
final class CiSetup
{
    /** Pinned by tools/set-version.php, like the URLs in wrappers/gitlab. */
    public const GITLAB_TEMPLATE = 'https://gitlab.com/magekwik/fitcheck/-/raw/1.3.1/legacy/magekwik-fitcheck.gitlab-ci.yml';

    private const HEADER = '# MageKwik FitCheck: checks every %s against Adobe\'s compatibility matrix for your Magento version.';

    /**
     * @param string $root the repository root, where CI files live
     * @param string $subdir the Magento project folder relative to $root ('' when it is the root)
     */
    public function __construct(private readonly string $root, private readonly string $subdir, private readonly bool $write = true) {}

    public function apply(Platform $platform): ?Step
    {
        return match ($platform->name) {
            Platform::GITHUB => $this->github(),
            Platform::GITLAB => $this->gitlab($platform->isGitLabDotCom()),
            Platform::BITBUCKET => $this->bitbucket(),
            default => null,
        };
    }

    public function github(): Step
    {
        $dir = $this->root . '/.github/workflows';
        // Two globs, not GLOB_BRACE: musl (the Alpine Docker image) does not define it.
        foreach (array_merge(glob($dir . '/*.yml') ?: [], glob($dir . '/*.yaml') ?: []) as $file) {
            if (self::mentionsUs((string) file_get_contents($file))) {
                return new Step(Step::PRESENT, '.github/workflows/' . basename($file), 'already runs MageKwik FitCheck');
            }
        }
        $with = ['          fail-on: blocked'];
        if ($this->subdir !== '') {
            $with[] = '          working-directory: ' . $this->subdir;
        }
        $content = implode("\n", [
            sprintf(self::HEADER, 'pull request'),
            '# Docs: https://github.com/magekwik/fitcheck/blob/main/wrappers/github/README.md',
            'name: MageKwik FitCheck',
            'on: pull_request',
            'permissions:',
            '  contents: read',
            '  pull-requests: write',
            'jobs:',
            '  fitcheck:',
            '    runs-on: ubuntu-latest',
            '    steps:',
            '      - uses: actions/checkout@v7',
            '      - uses: magekwik/fitcheck@v1',
            '        with:',
            ...$with,
        ]) . "\n";

        return $this->create('.github/workflows/magekwik-fitcheck.yml', $content, 'runs on every pull request');
    }

    public function gitlab(bool $component = true): Step
    {
        $path = '.gitlab-ci.yml';
        $file = $this->root . '/' . $path;
        $items = $component
            ? array_merge(
                ['  - component: $CI_SERVER_FQDN/magekwik/fitcheck/check@1', '    inputs:', '      fail-on: blocked'],
                $this->subdir !== '' ? ['      working-directory: ' . $this->subdir] : [],
            )
            : ["  - remote: '" . self::GITLAB_TEMPLATE . "'"];
        $variables = !$component && $this->subdir !== '' ? ['  FITCHECK_WORKING_DIR: ' . $this->subdir] : [];
        $what = $component ? 'the CI/CD component' : 'the plain template (this GitLab is not gitlab.com)';

        if (!is_file($file)) {
            $content = implode("\n", array_merge(
                [sprintf(self::HEADER, 'merge request'), '# Docs: https://github.com/magekwik/fitcheck/blob/main/wrappers/gitlab/README.md', 'include:'],
                $items,
                $variables === [] ? [] : ['variables:', ...$variables],
            )) . "\n";

            return $this->create($path, $content, 'runs ' . $what . ' on merge requests and the default branch');
        }
        $content = (string) file_get_contents($file);
        if (self::mentionsUs($content)) {
            return new Step(Step::PRESENT, $path, 'already includes MageKwik FitCheck');
        }
        $snippet = implode("\n", array_merge(['include:'], $items, $variables === [] ? [] : ['variables:', ...$variables]));
        $updated = YamlInsert::hasTopKey($content, 'include')
            ? YamlInsert::underTopKey($content, 'include', $items)
            : rtrim($content, "\n") . "\n\ninclude:\n" . implode("\n", $items) . "\n";
        if ($updated !== null && $variables !== []) {
            $updated = YamlInsert::hasTopKey($updated, 'variables')
                ? YamlInsert::underTopKey($updated, 'variables', $variables)
                : rtrim($updated, "\n") . "\n\nvariables:\n" . implode("\n", $variables) . "\n";
        }
        $parsed = $updated === null ? null : YamlInsert::parse($updated);
        if ($parsed === null || !is_array($parsed['include'] ?? null) || !self::includesUs($parsed['include'])) {
            return new Step(Step::MANUAL, $path, 'could not be changed safely; add this to it', $snippet);
        }

        return $this->update($path, (string) $updated, 'now includes ' . $what);
    }

    public function bitbucket(): Step
    {
        $path = 'bitbucket-pipelines.yml';
        $file = $this->root . '/' . $path;
        $step = array_merge([
            '      - step:',
            '          name: MageKwik FitCheck',
            '          script:',
            '            - pipe: docker://magekwik/fitcheck-pipe:1',
        ], $this->subdir !== '' ? [
            '              variables:',
            "                WORKING_DIR: '" . $this->subdir . "'",
            '                # A repository access token (Repositories: Read, Pull requests: Write) as the secured',
            '                # variable FITCHECK_ACCESS_TOKEN adds the result to the pull request\'s builds and one comment.',
            '                BITBUCKET_ACCESS_TOKEN: $FITCHECK_ACCESS_TOKEN',
        ] : [
            '              # A repository access token (Repositories: Read, Pull requests: Write) as the secured',
            '              # variable FITCHECK_ACCESS_TOKEN adds the result to the pull request\'s builds and one comment.',
            '              variables:',
            '                BITBUCKET_ACCESS_TOKEN: $FITCHECK_ACCESS_TOKEN',
        ]);
        $block = array_merge(['  pull-requests:', "    '**':"], $step);

        if (!is_file($file)) {
            $content = implode("\n", array_merge(
                [sprintf(self::HEADER, 'pull request'), '# Docs: https://github.com/magekwik/fitcheck/blob/main/wrappers/bitbucket/README.md', 'pipelines:'],
                $block,
            )) . "\n";

            return $this->create($path, $content, 'runs on every pull request');
        }
        $content = (string) file_get_contents($file);
        if (self::mentionsUs($content)) {
            return new Step(Step::PRESENT, $path, 'already runs MageKwik FitCheck');
        }
        $parsed = YamlInsert::parse($content);
        $hasPullRequests = is_array($parsed) && is_array($parsed['pipelines'] ?? null) && array_key_exists('pull-requests', $parsed['pipelines']);
        $updated = $parsed === null || $hasPullRequests ? null : YamlInsert::underTopKey($content, 'pipelines', $block);
        $check = $updated === null ? null : YamlInsert::parse($updated);
        $pipelines = is_array($check) && is_array($check['pipelines'] ?? null) ? $check['pipelines'] : [];
        $pullRequests = is_array($pipelines['pull-requests'] ?? null) ? $pipelines['pull-requests'] : [];
        $ok = is_array($pullRequests['**'] ?? null);
        if (!$ok) {
            $message = $hasPullRequests
                ? 'already has pull-requests pipelines; add this step to the one that should run it'
                : 'could not be changed safely; add this under pipelines:';

            return new Step(Step::MANUAL, $path, $message, implode("\n", $hasPullRequests ? $step : $block));
        }

        return $this->update($path, (string) $updated, 'now runs on every pull request');
    }

    private function create(string $path, string $content, string $message): Step
    {
        if ($this->write) {
            $file = $this->root . '/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0o777, true);
            }
            file_put_contents($file, $content);
        }

        return new Step(Step::WRITTEN, $path, $message, $content);
    }

    private function update(string $path, string $content, string $message): Step
    {
        if ($this->write) {
            file_put_contents($this->root . '/' . $path, rtrim($content, "\n") . "\n");
        }

        return new Step(Step::UPDATED, $path, $message);
    }

    private static function mentionsUs(string $content): bool
    {
        return preg_match('#magekwik/fitcheck|magekwik-fitcheck|fitcheck-pipe#', $content) === 1;
    }

    /** @param array<mixed> $include */
    private static function includesUs(array $include): bool
    {
        foreach ($include as $item) {
            $target = is_array($item) ? ($item['component'] ?? $item['remote'] ?? null) : null;
            if (is_string($target) && self::mentionsUs($target)) {
                return true;
            }
        }

        return false;
    }
}
