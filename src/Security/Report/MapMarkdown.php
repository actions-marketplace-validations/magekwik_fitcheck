<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Report;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\SurfaceMap;

/** The one-screen headline for a CI job summary: counts, then the anonymous doors in custom and private code. */
final class MapMarkdown
{
    private const ORIGIN_LABELS = [
        Origin::CUSTOM => 'Custom (app/code)',
        Origin::PRIVATE => 'Private (paid or Marketplace)',
        Origin::PUBLIC => 'Public (Packagist)',
        Origin::CORE => 'Core',
    ];

    private const MAX_ROWS = 100;

    public function render(SurfaceMap $map): string
    {
        $counts = $map->counts();
        $anonymous = $map->anonymousAudited();
        $audited = array_sum($counts[Origin::CUSTOM]) + array_sum($counts[Origin::PRIVATE]);
        $lines = ['## FitCheck Security: entry-point map', ''];
        $lines[] = sprintf(
            '**%d %s in custom and private modules, %d anonymous.**%s',
            $audited,
            $audited === 1 ? 'entry point' : 'entry points',
            count($anonymous),
            $anonymous === [] ? '' : ' Anyone on the internet can reach the anonymous ones without logging in.',
        );
        $unmapped = count($map->inventory->unmappedAudited());
        if ($unmapped > 0) {
            $lines[count($lines) - 1] .= sprintf(' %d private %s not mapped because vendor/ is not installed, so the real numbers are higher.', $unmapped, $unmapped === 1 ? 'module was' : 'modules were');
        }
        $lines[] = '';
        $lines[] = '| Origin | Anonymous | Customer | Admin | Unknown | Total |';
        $lines[] = '|---|---:|---:|---:|---:|---:|';
        foreach (self::ORIGIN_LABELS as $origin => $label) {
            $row = $counts[$origin];
            if ($origin === Origin::CORE && !$map->inventory->hasVendor) {
                $lines[] = sprintf('| %s | not counted | | | | |', $label);
                continue;
            }
            $unmapped = $origin === Origin::PRIVATE ? count($map->inventory->unmappedAudited()) : 0;
            if ($unmapped > 0) {
                $label .= sprintf(', %d %s not mapped', $unmapped, $unmapped === 1 ? 'module' : 'modules');
            }
            if ($origin === Origin::PUBLIC && !$map->inventory->hasVendor) {
                $lines[] = sprintf('| %s | not counted | | | | |', $label);
                continue;
            }
            $lines[] = sprintf('| %s | %d | %d | %d | %d | %d |', $label, $row[AuthLevel::ANONYMOUS], $row[AuthLevel::CUSTOMER], $row[AuthLevel::ADMIN], $row[AuthLevel::UNKNOWN], array_sum($row));
        }
        $lines[] = '';

        $lines[] = '### Anonymous entry points in custom and private modules';
        $lines[] = '';
        if ($anonymous === []) {
            $lines[] = 'None found.';
        } else {
            $lines[] = '| Entry point | Type | Module | Handler | Notes |';
            $lines[] = '|---|---|---|---|---|';
            foreach (array_slice($anonymous, 0, self::MAX_ROWS) as $entry) {
                $lines[] = sprintf(
                    '| `%s` | %s | %s (%s) | %s | %s |',
                    self::cell($entry->display()),
                    EntryPoint::LABELS[$entry->type],
                    self::cell($entry->module),
                    $entry->origin,
                    match (true) {
                        !$entry->resolved => 'not resolved: ' . self::cell((string) $entry->unresolvedReason),
                        $entry->handlerClass === null => '`' . self::cell((string) $entry->file) . '`',
                        default => '`' . self::cell($entry->handler()) . '`',
                    },
                    self::cell(implode('; ', self::flagTexts($entry))),
                );
            }
            if (count($anonymous) > self::MAX_ROWS) {
                $lines[] = '';
                $lines[] = sprintf('%d more in entrypoints.json.', count($anonymous) - self::MAX_ROWS);
            }
        }
        $lines[] = '';

        $attention = $this->attention($map);
        if ($attention !== []) {
            $lines[] = '### Worth a look';
            $lines[] = '';
            foreach ($attention as $line) {
                $lines[] = '- ' . $line;
            }
            $lines[] = '';
        }

        $review = $this->toReview($map);
        if ($review !== []) {
            $lines[] = '<details><summary>To review: actions that change data on a GET request</summary>';
            $lines[] = '';
            $lines[] = 'Often by design (payment gateway returns, unsubscribe links in emails), sometimes a cross-site request forgery. Check that each one is meant to run from a plain link.';
            $lines[] = '';
            foreach ($review as $line) {
                $lines[] = '- ' . $line;
            }
            $lines[] = '';
            $lines[] = '</details>';
            $lines[] = '';
        }

        $secondOrder = $map->ofType(EntryPoint::CRON, EntryPoint::CONSUMER);
        $templates = $map->ofType(EntryPoint::TEMPLATE_DIRECTIVE);
        if ($secondOrder !== [] || $templates !== []) {
            $lines[] = sprintf(
                'Also found: %d cron %s and queue %s (second order) and %d template filter %s in custom and private code. Their exposure depends on what data reaches them, which the audit stage traces.',
                count($secondOrder),
                count($secondOrder) === 1 ? 'job' : 'jobs',
                count($secondOrder) === 1 ? 'consumer' : 'consumers',
                count($templates),
                count($templates) === 1 ? 'call' : 'calls',
            );
            $lines[] = '';
        }

        $disabled = $map->inventory->disabled();
        if ($disabled !== []) {
            $lines[] = sprintf('<details><summary>%d disabled %s, not mapped</summary>', count($disabled), count($disabled) === 1 ? 'module' : 'modules');
            $lines[] = '';
            $lines[] = implode(', ', array_map(static fn($m): string => self::cell($m->label()), $disabled));
            $lines[] = '';
            $lines[] = '</details>';
            $lines[] = '';
        }

        if ($map->notes !== []) {
            $lines[] = '**Notes**';
            $lines[] = '';
            foreach ($map->notes as $note) {
                $lines[] = '- ' . $note;
            }
            $lines[] = '';
        }
        $lines[] = 'Static map only: no code was run and nothing left the runner. Full detail in entrypoints.json and inventory.json.';

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return list<string>
     */
    private function attention(SurfaceMap $map): array
    {
        $out = [];
        $groups = [
            'csrf_exempt' => ['entry point with the CSRF check switched off', 'entry points with the CSRF check switched off'],
            'no_signature_check' => ['webhook-like entry point with no visible signature or secret check', 'webhook-like entry points with no visible signature or secret check'],
            'upload_dir_php' => ['PHP file in pub/media or pub/static, a common web shell location', 'PHP files in pub/media or pub/static, a common web shell location'],
            'not_backend_action' => ['admin URL whose class is not a backend action, so the admin login check may not run', 'admin URLs whose class is not a backend action, so the admin login check may not run'],
            'missing_admin_resource' => ['admin controller with no ADMIN_RESOURCE (any admin user can call it)', 'admin controllers with no ADMIN_RESOURCE (any admin user can call them)'],
            'isallowed_true' => ['admin controller whose _isAllowed() returns true', 'admin controllers whose _isAllowed() returns true'],
            'auth_off_by_default' => ['entry point whose access check is off by default', 'entry points whose access check is off by default'],
            'unfiltered_read' => ['anonymous read with no visible status, active or store filter', 'anonymous reads with no visible status, active or store filter'],
            'discloses_platform' => ['anonymous API that returns the Magento or module version', 'anonymous APIs that return the Magento or module version'],
            'no_owner_check' => ['entry point that loads a private record by a request ID with no visible owner check', 'entry points that load a private record by a request ID with no visible owner check'],
            'forwards_request' => ['anonymous entry point that forwards the request body to another server with no signature check', 'anonymous entry points that forward the request body to another server with no signature check'],
            'path_from_url' => ['anonymous path that turns a URL into a file path with no folder check (path traversal)', 'anonymous paths that turn a URL into a file path with no folder check (path traversal)'],
            'tls_verify_off' => ['entry point whose outgoing requests skip TLS certificate checks', 'entry points whose outgoing requests skip TLS certificate checks'],
            'extended' => ['core entry point with custom or private plugins attached', 'core entry points with custom or private plugins attached'],
            'preference_override' => ['core handler replaced by a custom or private preference', 'core handlers replaced by a custom or private preference'],
        ];
        foreach ($groups as $flag => [$one, $many]) {
            $entries = $map->flagged($flag);
            if ($entries !== []) {
                $out[] = sprintf('%d %s: %s', count($entries), count($entries) === 1 ? $one : $many, self::examples($entries));
            }
        }
        foreach ($map->ofType(EntryPoint::BUNDLED_APP) as $app) {
            $out[] = sprintf(
                '%s %s is installed under `pub%s` (%d PHP files anyone can request). It has its own security releases: check it is on the latest one. FitCheck does not check versions online.',
                is_string($app->extra['app'] ?? null) ? $app->extra['app'] : 'A web application',
                is_string($app->extra['version'] ?? null) ? $app->extra['version'] : '(version not found)',
                rtrim($app->route, '/'),
                is_int($app->extra['php_files'] ?? null) ? $app->extra['php_files'] : 0,
            );
        }
        $strays = array_filter($map->ofType(EntryPoint::STRAY_SCRIPT), static fn(EntryPoint $e): bool => !$e->has('upload_dir_php'));
        if ($strays !== []) {
            $out[] = sprintf('%d PHP %s under pub/ that Magento does not ship: %s', count($strays), count($strays) === 1 ? 'file' : 'files', self::examples(array_values($strays)));
        }
        $unresolved = $map->unresolved();
        if ($unresolved !== []) {
            $out[] = sprintf('%d entry %s could not be resolved to a class and method; each is listed with the reason in entrypoints.json.', count($unresolved), count($unresolved) === 1 ? 'point' : 'points');
        }
        if ($map->parseErrors !== []) {
            $out[] = sprintf('%d PHP %s did not parse and %s skipped: %s', count($map->parseErrors), count($map->parseErrors) === 1 ? 'file' : 'files', count($map->parseErrors) === 1 ? 'was' : 'were', implode(', ', array_map(static fn(string $f): string => '`' . $f . '`', array_slice($map->parseErrors, 0, 5))));
        }

        return $out;
    }

    /**
     * Lower-priority groups: on real stores these run to dozens or hundreds and are often by design.
     *
     * @return list<string>
     */
    private function toReview(SurfaceMap $map): array
    {
        $out = [];
        $groups = [
            'state_change_on_get' => ['storefront action with no form key check', 'storefront actions with no form key check'],
            'admin_state_change_on_get' => ['admin action with no form key check (the admin secret URL key, on by default, still stops CSRF)', 'admin actions with no form key check (the admin secret URL key, on by default, still stops CSRF)'],
        ];
        foreach ($groups as $flag => [$one, $many]) {
            $entries = $map->flagged($flag);
            if ($entries !== []) {
                $out[] = sprintf('%d %s: %s', count($entries), count($entries) === 1 ? $one : $many, self::examples($entries));
            }
        }

        return $out;
    }

    /**
     * @param list<EntryPoint> $entries
     */
    private static function examples(array $entries): string
    {
        $shown = array_map(static fn(EntryPoint $e): string => '`' . self::cell($e->display()) . '`', array_slice($entries, 0, 5));

        return implode(', ', $shown) . (count($entries) > 5 ? sprintf(' and %d more', count($entries) - 5) : '');
    }

    /**
     * @return list<string>
     */
    public static function flagTexts(EntryPoint $entry): array
    {
        return array_map(static fn(string $f): string => EntryPoint::FLAG_TEXT[$f] ?? $f, array_values(array_filter($entry->flags, static fn(string $f): bool => $f !== 'second_order')));
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }
}
