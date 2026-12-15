<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Report;

use Magekwik\FitCheck\Security\Audit\AuditResult;
use Magekwik\FitCheck\Security\Slice\SinkCatalogue;

/**
 * SARIF 2.1.0 for code scanning. Candidates are "warning"; nothing is "error" until stage 5
 * reproduces it. Paths are relative to the repository root: pass the store's directory inside
 * the repository as the prefix when the store is not at the root.
 */
final class Sarif
{
    public function __construct(private readonly SinkCatalogue $catalogue) {}

    /**
     * @return array<string, mixed>
     */
    public function build(AuditResult $audit, string $toolVersion, string $pathPrefix = ''): array
    {
        // Absolute paths and "." mean the store is the repository root.
        $prefix = str_starts_with($pathPrefix, '/') ? '' : trim(preg_replace('#^(\./)+#', '', $pathPrefix) ?? '', '/');
        $prefix = $prefix === '.' ? '' : $prefix;
        $rules = [];
        foreach ($this->catalogue->rules as $rule) {
            $rules[] = [
                'id' => 'FCS/' . $rule->id,
                'name' => str_replace(' ', '', ucwords($rule->name)),
                'shortDescription' => ['text' => $rule->name],
                'fullDescription' => ['text' => $rule->flaw . '. ' . $rule->lookFor],
                'help' => ['text' => $rule->fix],
                'properties' => ['tags' => ['security', 'magento']],
            ];
        }
        $results = [];
        foreach ($audit->findings as $finding) {
            $results[] = [
                'ruleId' => 'FCS/' . $finding->sinkClass,
                'level' => 'warning',
                'message' => ['text' => sprintf('%s (candidate, not reproduced). Entry point %s, %s. %s', $finding->hypothesis, $finding->slice->entry->display(), $finding->slice->entry->auth, $finding->fix)],
                'locations' => [[
                    'physicalLocation' => [
                        'artifactLocation' => ['uri' => ($prefix === '' ? '' : $prefix . '/') . $finding->sinkFile],
                        'region' => ['startLine' => $finding->sinkLine],
                    ],
                ]],
                'partialFingerprints' => ['fitcheckSecurity/v1' => $finding->fingerprint()],
                'properties' => ['fitcheckId' => $finding->id, 'confidence' => $finding->confidence, 'status' => $finding->status],
            ];
        }

        return [
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [[
                'tool' => ['driver' => [
                    'name' => 'FitCheck Security',
                    'version' => $toolVersion,
                    'informationUri' => 'https://github.com/magekwik/fitcheck/blob/main/docs/security-map.md',
                    'rules' => $rules,
                ]],
                'results' => $results,
            ]],
        ];
    }
}
