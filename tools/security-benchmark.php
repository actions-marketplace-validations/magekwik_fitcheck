#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Runs the FitCheck Security benchmark: stages 1 to 4 on tests/fixtures/security/benchmark with a
 * real model, then scores the candidates against expected.json.
 *
 *   recall           vulnerable modules with a candidate of the expected sink class / vulnerable modules
 *   false positives  guarded modules with any candidate (target: none)
 *   schema errors    slices whose answer failed validation twice
 *
 * Usage:
 *   php tools/security-benchmark.php --ai-command='<model command>' [--out=FILE] [--only=Module,Module]
 *
 * The model command gets one prompt on stdin per slice. Every run costs model time: it is never
 * part of composer test.
 */

use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Security\Audit\Auditor;
use Magekwik\FitCheck\Security\Audit\CommandProvider;
use Magekwik\FitCheck\Security\Audit\Finding;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Slice\SinkCatalogue;
use Magekwik\FitCheck\Security\Slice\Slice;
use Magekwik\FitCheck\Security\Slice\Slicer;
use Magekwik\FitCheck\Support\Json;

require __DIR__ . '/../vendor/autoload.php';

$options = getopt('', ['ai-command:', 'out:', 'only:']);
$command = is_string($options['ai-command'] ?? null) ? $options['ai-command'] : null;
if ($command === null) {
    fwrite(STDERR, "Usage: php tools/security-benchmark.php --ai-command='<model command>' [--out=FILE] [--only=Module,...]\n");
    exit(2);
}
$only = is_string($options['only'] ?? null)
    ? array_map(static fn(string $m): string => 'Bench_' . trim($m), explode(',', $options['only']))
    : null;

$root = __DIR__ . '/../tests/fixtures/security/benchmark';
$expected = Json::map(Json::map(Json::decodeObject((string) file_get_contents($root . '/expected.json')))['modules'] ?? null);
$catalogue = SinkCatalogue::load(DataPaths::bundledDir() . '/security/sinks.yaml');
$map = (new MapBuilder())->build($root);
if ($map->context === null) {
    fwrite(STDERR, "The map has no context.\n");
    exit(3);
}
$slices = (new Slicer($map->context, $catalogue))->slice($map->entries)->slices;
if ($only !== null) {
    $slices = array_values(array_filter($slices, static fn(Slice $s): bool => in_array($s->entry->module, $only, true)));
}

$result = (new Auditor(new CommandProvider($command, 900), $catalogue, static function (string $line): void {
    fwrite(STDERR, $line . "\n");
}))->audit($slices);

$byModule = [];
foreach ($result->findings as $finding) {
    $byModule[$finding->slice->entry->module][] = $finding->sinkClass;
}
$rows = [];
$vulnerable = 0;
$caught = 0;
$falsePositives = 0;
foreach ($expected as $module => $case) {
    $case = Json::map($case);
    $key = 'Bench_' . $module;
    if ($only !== null && !in_array($key, $only, true)) {
        continue;
    }
    $classes = $byModule[$key] ?? [];
    $sinkClass = (string) Json::string($case['sink_class'] ?? null);
    $isVulnerable = ($case['vulnerable'] ?? false) === true;
    if ($isVulnerable) {
        ++$vulnerable;
        $ok = in_array($sinkClass, $classes, true);
        $caught += $ok ? 1 : 0;
    } else {
        $ok = $classes === [];
        $falsePositives += $ok ? 0 : 1;
    }
    $rows[] = ['module' => $module, 'sink_class' => $sinkClass, 'vulnerable' => $isVulnerable, 'reported' => $classes, 'pass' => $ok];
}

$summary = [
    'date' => gmdate('Y-m-d'),
    'provider' => $result->provider,
    'slices' => count($slices),
    'recall' => $vulnerable === 0 ? null : round($caught / $vulnerable, 3),
    'caught' => $caught,
    'vulnerable' => $vulnerable,
    'false_positives' => $falsePositives,
    'schema_errors' => count($result->errors),
    'model_calls' => $result->modelCalls,
    'seconds' => round($result->seconds, 1),
    'cost_usd' => $result->costUsd === null ? null : round($result->costUsd, 4),
    'modules' => $rows,
    'errors' => $result->errors,
    'no_finding' => $result->clean,
    'findings' => array_map(static fn(Finding $f): array => $f->toArray(), $result->findings),
];
$json = json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
if (is_string($options['out'] ?? null)) {
    file_put_contents($options['out'], $json);
}
fwrite(STDOUT, sprintf(
    "Recall %d/%d, false positives %d, schema errors %d, %d calls, %.0f s%s\n",
    $caught,
    $vulnerable,
    $falsePositives,
    count($result->errors),
    $result->modelCalls,
    $result->seconds,
    $result->costUsd === null ? '' : sprintf(', US$%.2f', $result->costUsd),
));
exit(0);
