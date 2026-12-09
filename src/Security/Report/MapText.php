<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Report;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\SurfaceMap;

/** Terminal output for security:map. */
final class MapText
{
    public function render(SurfaceMap $map): string
    {
        $counts = $map->counts();
        $anonymous = $map->anonymousAudited();
        $lines = ['FitCheck Security: entry-point map', ''];
        $lines[] = sprintf('%-30s %9s %9s %9s %9s', 'Origin', 'Anonymous', 'Customer', 'Admin', 'Unknown');
        foreach (Origin::ALL as $origin) {
            if (($origin === Origin::CORE || $origin === Origin::PUBLIC) && !$map->inventory->hasVendor) {
                $lines[] = sprintf('%-30s %s', $origin, 'not counted (no vendor/)');
                continue;
            }
            $row = $counts[$origin];
            $unmapped = $origin === Origin::PRIVATE ? count($map->inventory->unmappedAudited()) : 0;
            if ($unmapped > 0 && array_sum($row) === 0) {
                $lines[] = sprintf('%-30s %d modules not mapped (no vendor/)', $origin, $unmapped);
                continue;
            }
            $lines[] = sprintf('%-30s %9d %9d %9d %9d', $origin, $row[AuthLevel::ANONYMOUS], $row[AuthLevel::CUSTOMER], $row[AuthLevel::ADMIN], $row[AuthLevel::UNKNOWN]);
        }
        $lines[] = '';
        $lines[] = sprintf('Anonymous entry points in custom and private modules: %d', count($anonymous));
        foreach ($anonymous as $entry) {
            $lines[] = sprintf('  %s  [%s, %s]', $entry->display(), $entry->type, $entry->module);
            $where = $entry->file === null ? '' : sprintf('%s:%d', $entry->file, $entry->line ?? 0);
            $lines[] = '    ' . match (true) {
                !$entry->resolved => 'not resolved: ' . $entry->unresolvedReason,
                $entry->handlerClass === null => $where,
                default => $entry->handler() . ($where === '' ? '' : ' (' . $where . ')'),
            };
            foreach (MapMarkdown::flagTexts($entry) as $flag) {
                $lines[] = '    ! ' . $flag;
            }
        }
        $other = array_filter($map->listed(), static fn(EntryPoint $e): bool => $e->auth !== AuthLevel::ANONYMOUS || $e->isSecondOrder() || $e->type === EntryPoint::TEMPLATE_DIRECTIVE);
        $flagged = array_filter($other, static fn(EntryPoint $e): bool => MapMarkdown::flagTexts($e) !== []);
        if ($flagged !== []) {
            $lines[] = '';
            $lines[] = 'Other flagged entry points:';
            foreach ($flagged as $entry) {
                $lines[] = sprintf('  %s  [%s, %s, %s]: %s', $entry->display(), $entry->type, $entry->auth, $entry->module, implode('; ', MapMarkdown::flagTexts($entry)));
            }
        }
        $disabled = $map->inventory->disabled();
        if ($disabled !== []) {
            $lines[] = '';
            $lines[] = sprintf('Disabled modules, not mapped (%d): %s', count($disabled), implode(', ', array_map(static fn($m): string => $m->label(), $disabled)));
        }
        foreach ($map->notes as $note) {
            $lines[] = '';
            $lines[] = 'Note: ' . $note;
        }
        if ($map->parseErrors !== []) {
            $lines[] = '';
            $lines[] = 'Did not parse (skipped): ' . implode(', ', $map->parseErrors);
        }

        return implode("\n", $lines) . "\n";
    }
}
