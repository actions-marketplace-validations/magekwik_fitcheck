<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Report;

use Magekwik\FitCheck\Security\Audit\Finding;
use Magekwik\FitCheck\Security\Baseline\Comparison;
use Magekwik\FitCheck\Security\Slice\Slice;

/** The top of the pull request report: what is new compared with the baseline, and what fails the check. */
final class BaselineMarkdown
{
    /**
     * @param list<Finding> $findings every finding of this run, reused ones included
     * @param list<Slice> $notReviewed changed slices the AI did not review
     */
    public function render(Comparison $comparison, array $findings, array $notReviewed): string
    {
        $entries = $comparison->blockingEntries();
        $blockingFindings = $comparison->blockingFindings($findings);
        $blocking = count($entries) + count($blockingFindings);
        $lines = ['## FitCheck Security: compared with the baseline', ''];
        $lines[] = $blocking === 0
            ? '**Nothing new that needs a decision.**'
            : sprintf('**%d new %s a decision.**', $blocking, $blocking === 1 ? 'item needs' : 'items need');
        $lines[] = '';
        $lines[] = sprintf('Baseline from %s. Entry points: %d new, %d weakened, %d removed. Slices: %d new or changed, %d unchanged.', $comparison->baseline->created, count($comparison->newEntries), count($comparison->weakened), count($comparison->removed), count($comparison->changed), $comparison->unchanged());
        $lines[] = '';
        foreach ($comparison->notes as $note) {
            $lines[] = '> ' . $note;
            $lines[] = '';
        }

        if ($entries !== []) {
            $lines[] = '### New or weakened entry points';
            $lines[] = '';
            foreach ($entries as $item) {
                $e = $item['entry'];
                $lines[] = sprintf('- `%s` in %s (%s): %s. `%s`', $e->display(), $e->module, $e->id(), $item['reason'], $e->handler());
            }
            $lines[] = '';
        }
        if ($comparison->ruleChanges !== []) {
            $lines[] = '### Rated lower by newer map rules (not failing)';
            $lines[] = '';
            foreach ($comparison->ruleChanges as $item) {
                $e = $item['entry'];
                $lines[] = sprintf('- `%s` in %s (%s): %s. `%s`', $e->display(), $e->module, $e->id(), implode('; ', $item['reasons']), $e->handler());
            }
            $lines[] = '';
        }
        if ($blockingFindings !== []) {
            $lines[] = '### New candidate findings';
            $lines[] = '';
            foreach ($blockingFindings as $f) {
                $lines[] = sprintf('- %s `%s` at `%s:%d`, reached from `%s` (fingerprint %s)', $f->id, $f->sinkClass, $f->sinkFile, $f->sinkLine, $f->slice->entry->display(), $f->fingerprint());
            }
            $lines[] = '';
        }
        if ($notReviewed !== []) {
            $lines[] = '### Changed code the AI did not review';
            $lines[] = '';
            $lines[] = 'These paths reach a risky operation and are new or changed in this branch. Review them by hand, or run with a model command.';
            $lines[] = '';
            foreach ($notReviewed as $slice) {
                $lines[] = sprintf('- `%s` in %s reaches %s', $slice->entry->display(), $slice->entry->module, implode(', ', $slice->sinkClasses()));
            }
            $lines[] = '';
        }
        if ($blocking > 0) {
            $lines[] = 'If a new item is intended, accept it: run `security:audit --update-baseline` and commit the baseline file in this branch, so the reviewer sees it. To record why, add `"<id>": {"status": "accepted", "note": "..."}` under `decisions` (use `false_positive` for a finding that is wrong).';
            $lines[] = '';
        }

        return implode("\n", $lines) . "\n";
    }
}
