<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Audit;

use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Data\SchemaValidator;
use Magekwik\FitCheck\Security\Slice\SinkCatalogue;
use Magekwik\FitCheck\Security\Slice\Slice;
use Magekwik\FitCheck\Support\Json;

/**
 * Stage 4. Sends one slice at a time to the model, checks every answer against the response
 * schema and against the slice itself (the sink line must be one the model was shown), retries
 * once with the problems listed, then records an error. Findings stay candidates.
 */
final class Auditor
{
    /** @var \Closure(string): void */
    private \Closure $progress;

    /**
     * @param (\Closure(string): void)|null $progress
     */
    public function __construct(
        private readonly ModelProviderInterface $provider,
        private readonly SinkCatalogue $catalogue,
        ?\Closure $progress = null,
        private readonly ?string $schemaFile = null,
    ) {
        $this->progress = $progress ?? static function (string $line): void {};
    }

    /**
     * @param list<Slice> $slices
     */
    public function audit(array $slices): AuditResult
    {
        $findings = [];
        $clean = [];
        $errors = [];
        $calls = 0;
        $seconds = 0.0;
        $cost = null;
        $in = null;
        $out = null;
        foreach ($slices as $index => $slice) {
            ($this->progress)(sprintf('[%d/%d] %s', $index + 1, count($slices), $slice->entry->display()));
            $prompt = AuditPrompt::build($slice, $this->catalogue);
            $problems = [];
            $answer = null;
            for ($attempt = 1; $attempt <= 2 && $answer === null; ++$attempt) {
                $text = $attempt === 1 ? $prompt : $prompt . "\n## Your previous answer was rejected\n\n- " . implode("\n- ", $problems) . "\n\nAnswer again with one valid JSON object only.\n";
                try {
                    $response = $this->provider->complete($text);
                } catch (ProviderException $e) {
                    $problems = [$e->getMessage()];
                    ++$calls;
                    continue;
                }
                ++$calls;
                $seconds += $response->seconds;
                if ($response->costUsd !== null) {
                    $cost = ($cost ?? 0.0) + $response->costUsd;
                }
                if ($response->inputTokens !== null) {
                    $in = ($in ?? 0) + $response->inputTokens;
                }
                if ($response->outputTokens !== null) {
                    $out = ($out ?? 0) + $response->outputTokens;
                }
                [$answer, $problems] = $this->check($response->text, $slice);
            }
            if ($answer === null) {
                $errors[] = ['slice_id' => $slice->id(), 'entry' => $slice->entry->display(), 'error' => implode('; ', $problems)];
                continue;
            }
            if ($answer['findings'] === []) {
                $clean[] = ['slice_id' => $slice->id(), 'entry' => $slice->entry->display(), 'reason' => $answer['reason']];
                continue;
            }
            foreach ($answer['findings'] as $f) {
                $findings[] = new Finding(
                    sprintf('FCS-%04d', count($findings) + 1),
                    $slice,
                    $f['class'],
                    $f['file'],
                    $f['line'],
                    $f['input_path'],
                    $f['hypothesis'],
                    $f['proof_plan'],
                    $f['confidence'],
                    $this->catalogue->get($f['class'])->fix ?? '',
                );
            }
        }

        return new AuditResult($this->provider->name(), $findings, $clean, $errors, count($slices), $calls, $seconds, $cost, $in, $out);
    }

    /**
     * @return array{0: ?array{reason: string, findings: list<array{class: string, file: string, line: int, input_path: list<string>, hypothesis: string, proof_plan: string, confidence: string}>}, 1: list<string>}
     */
    public function check(string $text, Slice $slice): array
    {
        $json = self::extractJson($text);
        if ($json === null) {
            return [null, ['The answer did not contain a JSON object.']];
        }
        $errors = SchemaValidator::errors($json, $this->schemaFile ?? DataPaths::bundledDir() . '/security/audit-response.schema.json');
        if ($errors !== []) {
            return [null, $errors];
        }
        $data = Json::decodeObject($json) ?? [];
        $result = Json::string($data['result'] ?? null);
        $findings = [];
        $problems = [];
        foreach (Json::list($data['findings'] ?? null) as $item) {
            $item = Json::map($item);
            $sink = Json::map($item['sink'] ?? null);
            $file = (string) Json::string($sink['file'] ?? null);
            $line = is_int($sink['line'] ?? null) ? $sink['line'] : 0;
            if (!self::shown($slice, $file, $line)) {
                $problems[] = sprintf('sink %s:%d is not a line in the excerpts you were shown', $file, $line);
                continue;
            }
            $findings[] = [
                'class' => (string) Json::string($item['class'] ?? null),
                'file' => self::normalise($slice, $file),
                'line' => $line,
                'input_path' => Json::stringList($item['input_path'] ?? null),
                'hypothesis' => (string) Json::string($item['hypothesis'] ?? null),
                'proof_plan' => (string) Json::string($item['proof_plan'] ?? null),
                'confidence' => (string) Json::string($item['confidence'] ?? null),
            ];
        }
        if ($problems !== []) {
            return [null, $problems];
        }
        if (($result === 'finding') !== ($findings !== [])) {
            return [null, ['"result" must be "finding" exactly when "findings" is not empty']];
        }

        return [['reason' => (string) Json::string($data['reason'] ?? null), 'findings' => $findings], []];
    }

    /** The JSON object in a model answer, with code fences and surrounding prose removed. */
    public static function extractJson(string $text): ?string
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }
        $json = substr($text, $start, $end - $start + 1);

        return Json::decodeObject($json) === null ? null : $json;
    }

    private static function shown(Slice $slice, string $file, int $line): bool
    {
        $file = self::normalise($slice, $file);
        foreach ($slice->excerpts as $excerpt) {
            if ($excerpt['file'] === $file && $line >= $excerpt['start'] && $line <= $excerpt['end']) {
                return true;
            }
        }

        return false;
    }

    /** Accepts a path the model shortened, as long as it names exactly one file in the slice. */
    private static function normalise(Slice $slice, string $file): string
    {
        $file = ltrim($file, './');
        $matches = array_values(array_filter($slice->files(), static fn(string $f): bool => $f === $file || str_ends_with($f, '/' . $file)));

        return count($matches) === 1 ? $matches[0] : $file;
    }
}
