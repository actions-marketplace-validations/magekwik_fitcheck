<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Baseline;

use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Data\SchemaValidator;
use Magekwik\FitCheck\Security\Audit\Finding;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Slice\SliceSet;
use Magekwik\FitCheck\Security\SurfaceMap;
use Magekwik\FitCheck\Support\Json;

/**
 * The store as it was on the main branch: custom and private entry points, a fingerprint and AI
 * verdict per slice, and the decisions people made. A pull request is compared with it, so only
 * what the pull request changed is audited and only something new can fail the check.
 */
final class Baseline
{
    public const SCHEMA_VERSION = 1;

    public const DEFAULT_PATH = '.fitcheck/security-baseline.json';

    public const VERDICT_FINDING = 'finding';
    public const VERDICT_NO_FINDING = 'no_finding';
    public const VERDICT_ERROR = 'error';
    public const VERDICT_NOT_AUDITED = 'not_audited';

    public const DECISIONS = ['accepted', 'false_positive', 'confirmed'];

    /**
     * @param array<string, array{entry: string, type: string, module: string, origin: string, auth: string, flags: list<string>}> $entries
     * @param array<string, array{hash: string, entry_id: string, entry: string, verdict: string, findings: list<array<string, mixed>>}> $slices
     * @param array<string, array{status: string, note: string}> $decisions
     */
    public function __construct(
        public readonly array $entries,
        public readonly array $slices,
        public readonly array $decisions,
        public readonly bool $vendorInstalled,
        public readonly int $catalogueVersion,
        public readonly int $promptVersion,
        public readonly int $depth,
        public readonly ?string $provider,
        public readonly string $created,
        public readonly string $toolVersion,
        public readonly int $mapRulesVersion = MapBuilder::RULES_VERSION,
    ) {}

    /**
     * Reads and validates a baseline file.
     *
     * @throws \RuntimeException with a plain-English message when the file is not a valid baseline
     */
    public static function load(string $file): self
    {
        $json = @file_get_contents($file);
        if ($json === false) {
            throw new \RuntimeException(sprintf('Cannot read the baseline %s.', $file));
        }
        $errors = SchemaValidator::errors($json, DataPaths::bundledDir() . '/security/baseline.schema.json');
        if ($errors !== []) {
            throw new \RuntimeException(sprintf('The baseline %s is not valid: %s. Fix it by hand, or delete it and run security:audit --update-baseline again.', $file, implode('; ', array_slice($errors, 0, 3))));
        }
        $data = Json::decodeObject($json) ?? [];

        $entries = [];
        foreach (Json::map($data['entries'] ?? null) as $id => $entry) {
            $entry = Json::map($entry);
            $entries[(string) $id] = [
                'entry' => (string) Json::string($entry['entry'] ?? null),
                'type' => (string) Json::string($entry['type'] ?? null),
                'module' => (string) Json::string($entry['module'] ?? null),
                'origin' => (string) Json::string($entry['origin'] ?? null),
                'auth' => (string) Json::string($entry['auth'] ?? null),
                'flags' => Json::stringList($entry['flags'] ?? null),
            ];
        }
        $slices = [];
        foreach (Json::map($data['slices'] ?? null) as $id => $slice) {
            $slice = Json::map($slice);
            $slices[(string) $id] = [
                'hash' => (string) Json::string($slice['hash'] ?? null),
                'entry_id' => (string) Json::string($slice['entry_id'] ?? null),
                'entry' => (string) Json::string($slice['entry'] ?? null),
                'verdict' => (string) Json::string($slice['verdict'] ?? null),
                'findings' => array_map(static fn(mixed $f): array => Json::map($f), Json::list($slice['findings'] ?? null)),
            ];
        }
        $decisions = [];
        foreach (Json::map($data['decisions'] ?? null) as $key => $decision) {
            $decision = Json::map($decision);
            $decisions[(string) $key] = ['status' => (string) Json::string($decision['status'] ?? null), 'note' => (string) Json::string($decision['note'] ?? null)];
        }

        return new self(
            $entries,
            $slices,
            $decisions,
            ($data['vendor_installed'] ?? false) === true,
            is_int($data['sink_catalogue_version'] ?? null) ? $data['sink_catalogue_version'] : 0,
            is_int($data['prompt_version'] ?? null) ? $data['prompt_version'] : 0,
            is_int($data['depth'] ?? null) ? $data['depth'] : 0,
            Json::string($data['provider'] ?? null),
            (string) Json::string($data['created'] ?? null),
            (string) Json::string($data['tool_version'] ?? null),
            // Baselines from FitCheck 1.2.0 have no map_rules_version: they were made with rules 1.
            is_int($data['map_rules_version'] ?? null) ? $data['map_rules_version'] : 1,
        );
    }

    /**
     * Builds a baseline from this run.
     *
     * @param array<string, array{verdict: string, findings: list<Finding>}> $verdicts by slice ID
     * @param array<string, array{status: string, note: string}> $decisions kept from the previous baseline
     */
    public static function fromRun(
        SurfaceMap $map,
        SliceSet $slices,
        array $verdicts,
        array $decisions,
        int $promptVersion,
        ?string $provider,
        string $created,
        string $toolVersion,
    ): self {
        $entries = [];
        foreach (self::audited($map) as $entry) {
            $entries[$entry->id()] = self::entryRecord($entry);
        }
        ksort($entries);
        $records = [];
        foreach ($slices->slices as $slice) {
            $verdict = $verdicts[$slice->id()] ?? ['verdict' => self::VERDICT_NOT_AUDITED, 'findings' => []];
            $records[$slice->id()] = [
                'hash' => $slice->hash(),
                'entry_id' => $slice->entry->id(),
                'entry' => $slice->entry->display(),
                'verdict' => $verdict['verdict'],
                'findings' => array_map(static fn(Finding $f): array => self::findingRecord($f), $verdict['findings']),
            ];
        }
        ksort($records);
        ksort($decisions);

        return new self($entries, $records, $decisions, $map->inventory->hasVendor, $slices->catalogueVersion, $promptVersion, $slices->depth, $provider, $created, $toolVersion);
    }

    /**
     * Entry points in custom and private modules: the ones a baseline tracks.
     *
     * @return list<EntryPoint>
     */
    public static function audited(SurfaceMap $map): array
    {
        return array_values(array_filter($map->entries, static fn(EntryPoint $e): bool => Origin::isAudited($e->origin)));
    }

    /**
     * @return array{entry: string, type: string, module: string, origin: string, auth: string, flags: list<string>}
     */
    public static function entryRecord(EntryPoint $entry): array
    {
        $flags = $entry->flags;
        sort($flags);

        return ['entry' => $entry->display(), 'type' => $entry->type, 'module' => $entry->module, 'origin' => $entry->origin, 'auth' => $entry->auth, 'flags' => $flags];
    }

    /** A verdict that can be reused while the slice is unchanged. */
    public static function reusable(string $verdict): bool
    {
        return $verdict === self::VERDICT_FINDING || $verdict === self::VERDICT_NO_FINDING;
    }

    /** Every finding fingerprint in the baseline. */
    public function hasFinding(string $fingerprint): bool
    {
        foreach ($this->slices as $slice) {
            foreach ($slice['findings'] as $finding) {
                if (($finding['fingerprint'] ?? null) === $fingerprint) {
                    return true;
                }
            }
        }

        return false;
    }

    public function decision(string $key): ?string
    {
        return $this->decisions[$key]['status'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'created' => $this->created,
            'tool_version' => $this->toolVersion,
            'provider' => $this->provider,
            'vendor_installed' => $this->vendorInstalled,
            'map_rules_version' => $this->mapRulesVersion,
            'sink_catalogue_version' => $this->catalogueVersion,
            'prompt_version' => $this->promptVersion,
            'depth' => $this->depth,
            'entries' => $this->entries === [] ? new \stdClass() : $this->entries,
            'slices' => $this->slices === [] ? new \stdClass() : $this->slices,
            'decisions' => $this->decisions === [] ? new \stdClass() : $this->decisions,
        ];
    }

    public function save(string $file): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0o777, true) && !is_dir($dir)) {
            throw new \RuntimeException(sprintf('Cannot create the directory %s for the baseline.', $dir));
        }
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        if (!@rename($tmp, $file)) {
            throw new \RuntimeException(sprintf('Cannot write the baseline %s.', $file));
        }
    }

    /**
     * The finding as the baseline keeps it: no excerpts, only what is needed to show it again.
     *
     * @return array<string, mixed>
     */
    private static function findingRecord(Finding $finding): array
    {
        return [
            'fingerprint' => $finding->fingerprint(),
            'class' => $finding->sinkClass,
            'sink' => ['file' => $finding->sinkFile, 'line' => $finding->sinkLine],
            'input_path' => $finding->inputPath,
            'hypothesis' => $finding->hypothesis,
            'proof_plan' => $finding->proofPlan,
            'confidence' => $finding->confidence,
            'fix' => $finding->fix,
        ];
    }
}
