<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Baseline;

use Magekwik\FitCheck\Security\Audit\Finding;
use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Slice\Slice;
use Magekwik\FitCheck\Security\Slice\SliceSet;
use Magekwik\FitCheck\Security\SurfaceMap;

/**
 * This run compared with the baseline. Entry points and slices are matched by ID. A slice whose
 * code fingerprint changed (or that is new) is audited in the pull request; an unchanged one keeps
 * its baseline verdict. Unchanged slices the baseline never audited, or audited under other rules,
 * are stale: they are audited when the baseline is next updated, not in every pull request.
 */
final class Comparison
{
    /** Flags that make an entry point riskier. Gaining one counts as a weakening. */
    public const RISKY_FLAGS = ['csrf_exempt', 'no_signature_check', 'missing_admin_resource', 'not_backend_action', 'isallowed_true', 'upload_dir_php', 'state_change_on_get', 'admin_state_change_on_get', 'auth_off_by_default', 'unfiltered_read', 'discloses_platform', 'tls_verify_off', 'forwards_request', 'path_from_url', 'no_owner_check'];

    /** Entry types that are a URL of their own. A new one open to anyone fails the check. */
    public const DOORS = [EntryPoint::CONTROLLER, EntryPoint::ROUTER, EntryPoint::REST, EntryPoint::GRAPHQL, EntryPoint::STRAY_SCRIPT, EntryPoint::BUNDLED_APP];

    /** Entry types added in a later map rules version: with an older baseline, a new one of these is listed, not failed. */
    private const TYPES_SINCE = [EntryPoint::BUNDLED_APP => 2];

    /** Higher is harder to reach. */
    private const AUTH_RANK = [AuthLevel::ANONYMOUS => 0, AuthLevel::UNKNOWN => 1, AuthLevel::CUSTOMER => 2, AuthLevel::ADMIN => 3];

    /**
     * @param list<EntryPoint> $newEntries in custom and private modules, not in the baseline
     * @param list<array{entry: EntryPoint, reasons: list<string>}> $weakened
     * @param list<array{id: string, entry: string, module: string}> $removed
     * @param list<Slice> $changed new slices, and slices whose code changed
     * @param list<Slice> $stale unchanged slices with no usable verdict, or one made under other rules
     * @param array<string, array{slice: Slice, verdict: string, findings: list<array<string, mixed>>}> $reused unchanged slices with a verdict, by slice ID
     * @param list<string> $notes
     * @param list<array{entry: EntryPoint, reasons: list<string>}> $ruleChanges entry points rated lower only because the map rules changed since the baseline; listed, never blocking
     */
    public function __construct(
        public readonly Baseline $baseline,
        public readonly array $newEntries,
        public readonly array $weakened,
        public readonly array $removed,
        public readonly array $changed,
        public readonly array $stale,
        public readonly array $reused,
        public readonly array $notes,
        public readonly int $sliceCount = 0,
        public readonly array $ruleChanges = [],
    ) {}

    public function unchanged(): int
    {
        return $this->sliceCount - count($this->changed);
    }

    public static function compare(Baseline $baseline, SurfaceMap $map, SliceSet $slices, int $promptVersion): self
    {
        $notes = [];
        $vendorNow = $map->inventory->hasVendor;
        $skipPrivate = $vendorNow !== $baseline->vendorInstalled;
        if ($skipPrivate) {
            $notes[] = $vendorNow
                ? 'The baseline was made without vendor/, so private modules are not compared. Update the baseline from a run with vendor/ installed.'
                : 'This run has no vendor/ but the baseline was made with it, so private modules are not compared.';
        }
        $compared = static fn(string $origin): bool => !$skipPrivate || $origin !== Origin::PRIVATE;

        // With other map rules, an entry point rated lower may only reflect the new rules (a new
        // flag, a login check no longer trusted). Those are listed, not failed, until the baseline
        // is updated on the main branch; new entry points still fail as usual.
        $sameMapRules = $baseline->mapRulesVersion === MapBuilder::RULES_VERSION;
        $ruleChanges = [];
        $new = [];
        $weakened = [];
        $seen = [];
        $current = [];
        foreach (Baseline::audited($map) as $entry) {
            $current[$entry->id()] = true;
        }
        foreach (Baseline::audited($map) as $entry) {
            if (!$compared($entry->origin)) {
                continue;
            }
            $id = $entry->id();
            $before = $baseline->entries[$id] ?? null;
            if ($before === null) {
                $id = self::sameRouteOtherMethod($baseline, $entry, $current) ?? $id;
                $before = $baseline->entries[$id] ?? null;
            }
            $seen[$id] = true;
            if ($before === null && $baseline->mapRulesVersion < (self::TYPES_SINCE[$entry->type] ?? 0)) {
                $ruleChanges[] = ['entry' => $entry, 'reasons' => ['now listed as its own entry point under the new rules']];
                continue;
            }
            if ($before === null) {
                $new[] = $entry;
                continue;
            }
            $reasons = [];
            if ((self::AUTH_RANK[$entry->auth] ?? 1) < (self::AUTH_RANK[$before['auth']] ?? 1)) {
                $reasons[] = sprintf('it was %s only and is now %s', $before['auth'], $entry->auth === AuthLevel::ANONYMOUS ? 'open to anyone' : $entry->auth);
            }
            foreach (self::RISKY_FLAGS as $flag) {
                if ($entry->has($flag) && !in_array($flag, $before['flags'], true)) {
                    $reasons[] = EntryPoint::FLAG_TEXT[$flag];
                }
            }
            if ($reasons !== [] && $sameMapRules) {
                $weakened[] = ['entry' => $entry, 'reasons' => $reasons];
            } elseif ($reasons !== []) {
                $ruleChanges[] = ['entry' => $entry, 'reasons' => $reasons];
            }
        }
        $removed = [];
        foreach ($baseline->entries as $id => $before) {
            if (!isset($seen[$id]) && $compared($before['origin'])) {
                $removed[] = ['id' => $id, 'entry' => $before['entry'], 'module' => $before['module']];
            }
        }

        $sameRules = $baseline->catalogueVersion === $slices->catalogueVersion && $baseline->promptVersion === $promptVersion && $baseline->depth === $slices->depth;
        if (!$sameRules) {
            $notes[] = sprintf(
                'The baseline was made with different audit rules (sink catalogue %d, prompt %d, depth %d; now %d, %d, %d), so its verdicts may be out of date. Update the baseline on the main branch to audit them again.',
                $baseline->catalogueVersion,
                $baseline->promptVersion,
                $baseline->depth,
                $slices->catalogueVersion,
                $promptVersion,
                $slices->depth,
            );
        }
        $changed = [];
        $stale = [];
        $reused = [];
        foreach ($slices->slices as $slice) {
            $before = $baseline->slices[$slice->id()] ?? null;
            if ($before === null || $before['hash'] !== $slice->hash()) {
                $changed[] = $slice;
                continue;
            }
            if (Baseline::reusable($before['verdict'])) {
                $reused[$slice->id()] = ['slice' => $slice, 'verdict' => $before['verdict'], 'findings' => $before['findings']];
            }
            if (!$sameRules || !Baseline::reusable($before['verdict'])) {
                $stale[] = $slice;
            }
        }

        if (!$sameMapRules) {
            $notes[] = sprintf(
                'The baseline was made with map rules %d and this FitCheck uses %d. %s Update the baseline on the main branch (--update-baseline) to compare with the new rules.',
                $baseline->mapRulesVersion,
                MapBuilder::RULES_VERSION,
                $ruleChanges === []
                    ? 'No existing entry point is rated differently.'
                    : sprintf('%d existing %s rated lower or listed differently under the new rules; %s listed but %s not fail the check.', count($ruleChanges), count($ruleChanges) === 1 ? 'entry point is' : 'entry points are', count($ruleChanges) === 1 ? 'it is' : 'they are', count($ruleChanges) === 1 ? 'does' : 'do'),
            );
        }

        return new self($baseline, $new, $weakened, $removed, $changed, $stale, $reused, $notes, count($slices->slices), $ruleChanges);
    }

    /**
     * The baseline ID of the same route in the same module under other HTTP methods, when that
     * entry is gone from this run: a route narrowed from ANY to POST is the same door, not a new one.
     *
     * @param array<string, true> $current
     */
    private static function sameRouteOtherMethod(Baseline $baseline, EntryPoint $entry, array $current): ?string
    {
        if ($entry->httpMethod === null) {
            return null;
        }
        foreach ($baseline->entries as $id => $before) {
            if (!isset($current[$id]) && $before['type'] === $entry->type && $before['module'] === $entry->module
                && preg_match('/^[A-Z|]+ (.*)$/', $before['entry'], $m) === 1 && $m[1] === $entry->route) {
                return $id;
            }
        }

        return null;
    }

    /**
     * New or weakened entry points that fail the check: a new URL (see DOORS) open to anyone,
     * any new entry point with a risky flag, and every weakening. An entry point accepted in the
     * baseline's decisions does not fail it.
     *
     * @return list<array{entry: EntryPoint, reason: string}>
     */
    public function blockingEntries(): array
    {
        $out = [];
        foreach ($this->newEntries as $entry) {
            if ($this->baseline->decision($entry->id()) === 'accepted') {
                continue;
            }
            $risky = array_values(array_intersect($entry->flags, self::RISKY_FLAGS));
            // A new URL. Plugins and observers attach to an existing one: they fail the check only
            // through a risky flag or a finding, as every new slice is still audited.
            $door = in_array($entry->type, self::DOORS, true);
            if ($door && $entry->auth === AuthLevel::ANONYMOUS) {
                $out[] = ['entry' => $entry, 'reason' => 'new, and anyone can call it without logging in' . ($risky === [] ? '' : '; ' . EntryPoint::FLAG_TEXT[$risky[0]])];
            } elseif ($risky !== []) {
                $out[] = ['entry' => $entry, 'reason' => 'new, and ' . EntryPoint::FLAG_TEXT[$risky[0]]];
            }
        }
        foreach ($this->weakened as $item) {
            if ($this->baseline->decision($item['entry']->id()) !== 'accepted') {
                $out[] = ['entry' => $item['entry'], 'reason' => implode('; ', $item['reasons'])];
            }
        }

        return $out;
    }

    /** True when the finding was not in the baseline. */
    public function isNew(Finding $finding): bool
    {
        return !$this->baseline->hasFinding($finding->fingerprint());
    }

    /**
     * New findings that fail the check: not in the baseline, and not marked false_positive or
     * accepted there.
     *
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    public function blockingFindings(array $findings): array
    {
        return array_values(array_filter($findings, fn(Finding $f): bool => $this->isNew($f) && !in_array($f->status, ['false_positive', 'accepted'], true)));
    }
    /**
     * For comparison.json.
     *
     * @param list<Finding> $findings every finding of this run, reused ones included
     * @param list<Slice> $notReviewed new or changed slices the AI did not review
     *
     * @return array<string, mixed>
     */
    public function toArray(array $findings, array $notReviewed): array
    {
        $blockingEntries = $this->blockingEntries();
        $blockingFindings = $this->blockingFindings($findings);

        return [
            'baseline_created' => $this->baseline->created,
            'blocking' => count($blockingEntries) + count($blockingFindings),
            'blocking_entries' => array_map(static fn(array $b): array => ['id' => $b['entry']->id(), 'entry' => $b['entry']->display(), 'module' => $b['entry']->module, 'reason' => $b['reason']], $blockingEntries),
            'blocking_findings' => array_map(static fn(Finding $f): string => $f->fingerprint(), $blockingFindings),
            'new_entries' => array_map(static fn(EntryPoint $e): string => $e->id(), $this->newEntries),
            'weakened' => array_map(static fn(array $w): array => ['id' => $w['entry']->id(), 'reasons' => $w['reasons']], $this->weakened),
            'map_rule_changes' => array_map(static fn(array $w): array => ['id' => $w['entry']->id(), 'entry' => $w['entry']->display(), 'reasons' => $w['reasons']], $this->ruleChanges),
            'removed' => $this->removed,
            'slices_changed' => array_map(static fn(Slice $s): string => $s->id(), $this->changed),
            'slices_stale' => array_map(static fn(Slice $s): string => $s->id(), $this->stale),
            'slices_reused' => array_keys($this->reused),
            'slices_not_reviewed' => array_map(static fn(Slice $s): string => $s->id(), $notReviewed),
            'notes' => $this->notes,
        ];
    }
}
