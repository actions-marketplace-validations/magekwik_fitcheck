<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Report;

use Magekwik\FitCheck\Security\Audit\AuditResult;
use Magekwik\FitCheck\Security\Audit\Finding;
use Magekwik\FitCheck\Security\Slice\SinkCatalogue;
use Magekwik\FitCheck\Security\Slice\SliceSet;

/** Developer report for stages 3 and 4: what was sliced, what the auditor proposes, how to fix it. */
final class FindingsMarkdown
{
    public function __construct(private readonly SinkCatalogue $catalogue) {}

    public function render(SliceSet $slices, ?AuditResult $audit, ?string $skippedReason = null): string
    {
        $lines = ['## FitCheck Security: audit', ''];
        $lines[] = sprintf(
            '%d entry %s reached a sink and %s sliced; %d reached none; %d could not be sliced.',
            count($slices->slices),
            count($slices->slices) === 1 ? 'point' : 'points',
            count($slices->slices) === 1 ? 'was' : 'were',
            count($slices->noSink),
            count($slices->skipped),
        );
        $lines[] = '';
        if ($audit === null) {
            $lines[] = '**The AI audit did not run.** ' . ($skippedReason ?? '') . ' slices.json holds what it would read.';
            $lines[] = '';

            return implode("\n", $lines) . "\n";
        }

        $count = count($audit->findings);
        $lines[] = $count === 0
            ? '**No candidate findings.**'
            : sprintf('**%d candidate %s.** None is confirmed yet: a candidate stays one until it is reproduced, or a person confirms it in the baseline.', $count, $count === 1 ? 'finding' : 'findings');
        $lines[] = '';
        foreach ($audit->findings as $finding) {
            $lines = array_merge($lines, $this->finding($finding));
        }
        if ($audit->errors !== []) {
            $lines[] = sprintf('### %d %s not audited', count($audit->errors), count($audit->errors) === 1 ? 'slice was' : 'slices were');
            $lines[] = '';
            foreach ($audit->errors as $error) {
                $lines[] = sprintf('- `%s`: %s', $error['entry'], $error['error']);
            }
            $lines[] = '';
        }
        $stats = [sprintf('%d slices audited', $audit->slicesAudited), sprintf('%d model calls', $audit->modelCalls), sprintf('%.0f seconds of model time', $audit->seconds)];
        if ($audit->costUsd !== null) {
            $stats[] = sprintf('US$%.2f reported by the provider', $audit->costUsd);
        }
        $lines[] = sprintf('Model: %s. %s.', $audit->provider, implode(', ', $stats));
        $lines[] = '';

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return list<string>
     */
    private function finding(Finding $f): array
    {
        $rule = $this->catalogue->get($f->sinkClass);

        return [
            sprintf('### %s: %s in %s', $f->id, $rule->name ?? $f->sinkClass, $f->slice->entry->module),
            '',
            sprintf('- **Entry point:** `%s` (%s, %s)', $f->slice->entry->display(), $f->slice->entry->auth, $f->slice->entry->origin),
            sprintf('- **Sink:** `%s:%d`', $f->sinkFile, $f->sinkLine),
            sprintf('- **Input path:** %s', implode(' → ', array_map(static fn(string $s): string => '`' . $s . '`', $f->inputPath))),
            sprintf('- **Problem:** %s', $f->hypothesis),
            sprintf('- **How it would be proved:** %s', $f->proofPlan),
            sprintf('- **Fix:** %s', $f->fix),
            sprintf('- **Status:** %s', match ($f->status) {
                'confirmed' => 'confirmed by a person (baseline decision)',
                'false_positive' => 'marked false positive in the baseline',
                'accepted' => 'accepted in the baseline',
                default => sprintf('candidate, %s confidence, not reproduced', $f->confidence),
            }),
            '',
        ];
    }
}
