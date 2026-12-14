<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Security;

use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Security\Audit\Auditor;
use Magekwik\FitCheck\Security\Audit\AuditPrompt;
use Magekwik\FitCheck\Security\Audit\CommandProvider;
use Magekwik\FitCheck\Security\Audit\ModelProviderInterface;
use Magekwik\FitCheck\Security\Audit\ModelResponse;
use Magekwik\FitCheck\Security\Audit\ProviderException;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Report\FindingsMarkdown;
use Magekwik\FitCheck\Security\Report\Sarif;
use Magekwik\FitCheck\Security\Slice\SinkCatalogue;
use Magekwik\FitCheck\Security\Slice\Slice;
use Magekwik\FitCheck\Security\Slice\Slicer;
use Magekwik\FitCheck\Tests\TempDir;
use PHPUnit\Framework\TestCase;

final class AuditorTest extends TestCase
{
    use TempDir;

    private const BENCHMARK = __DIR__ . '/../../fixtures/security/benchmark';

    private static ?SinkCatalogue $catalogue = null;

    /** @var array<string, Slice>|null */
    private static ?array $slices = null;

    private static function catalogue(): SinkCatalogue
    {
        return self::$catalogue ??= SinkCatalogue::load(DataPaths::bundledDir() . '/security/sinks.yaml');
    }

    private static function slice(string $module): Slice
    {
        if (self::$slices === null) {
            $map = (new MapBuilder())->build(self::BENCHMARK);
            self::assertNotNull($map->context);
            self::$slices = [];
            foreach ((new Slicer($map->context, self::catalogue()))->slice($map->entries)->slices as $slice) {
                self::$slices[$slice->entry->module] = $slice;
            }
        }

        return self::$slices['Bench_' . $module];
    }

    /**
     * @param list<string|\Throwable> $answers
     */
    private static function provider(array $answers): ModelProviderInterface
    {
        return new class ($answers) implements ModelProviderInterface {
            /** @var list<string> */
            public array $prompts = [];

            /** @param list<string|\Throwable> $answers */
            public function __construct(private array $answers) {}

            public function name(): string
            {
                return 'stub';
            }

            public function complete(string $prompt): ModelResponse
            {
                $this->prompts[] = $prompt;
                $answer = array_shift($this->answers) ?? '';
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return new ModelResponse($answer, 1.5, 0.01, 1000, 100);
            }
        };
    }

    private static function finding(string $file, int $line, string $class = 'sql_injection'): string
    {
        return (string) json_encode([
            'result' => 'finding',
            'reason' => 'The sku parameter is concatenated into SQL.',
            'findings' => [[
                'class' => $class,
                'sink' => ['file' => $file, 'line' => $line],
                'input_path' => ["request.param('sku')", 'Index::execute', 'fetchAll'],
                'hypothesis' => 'Unauthenticated SQL injection through sku.',
                'proof_plan' => "GET /benchsqlvuln/index/index?sku=x' UNION SELECT canary_token,1 -- ",
                'confidence' => 'high',
            ]],
        ]);
    }

    public function testPromptHoldsTheSliceAndFixedInstructionsFirst(): void
    {
        $prompt = AuditPrompt::build(self::slice('SqlVuln'), self::catalogue());
        self::assertStringStartsWith('You are a security auditor for Magento 2 modules.', $prompt);
        self::assertStringContainsString('"route": "GET /benchsqlvuln/index/index"', $prompt);
        self::assertStringContainsString('"id": "sql_injection"', $prompt);
        self::assertStringContainsString("WHERE sku = '\" . \$sku . \"'\")", $prompt);
        self::assertStringNotContainsString("\u{2014}", $prompt);
    }

    public function testAValidFindingIsKeptAsACandidate(): void
    {
        $slice = self::slice('SqlVuln');
        $line = $slice->sinks[0]->line;
        $result = (new Auditor(self::provider(["Here you go:\n```json\n" . self::finding('Controller/Index/Index.php', $line) . "\n```"]), self::catalogue()))->audit([$slice]);
        self::assertCount(1, $result->findings);
        $finding = $result->findings[0]->toArray();
        self::assertSame('FCS-0001', $finding['id']);
        self::assertSame('candidate', $finding['status']);
        self::assertSame('unconfirmed', $finding['severity']);
        self::assertSame('app/code/Bench/SqlVuln/Controller/Index/Index.php', $finding['sink']['file'], 'a shortened path is matched to the slice file');
        self::assertSame('anonymous', $finding['auth_level']);
        self::assertStringContainsString('bound parameter', $finding['fix']);
        self::assertSame(0.01, $result->costUsd);
        self::assertSame(1, $result->modelCalls);
    }

    public function testInvalidOutputIsRetriedOnceThenRecordedAsAnError(): void
    {
        $slice = self::slice('SqlVuln');
        $provider = self::provider(['not json', '{"result": "finding", "reason": "x", "findings": []}']);
        $result = (new Auditor($provider, self::catalogue()))->audit([$slice]);
        self::assertSame([], $result->findings);
        self::assertCount(1, $result->errors);
        self::assertStringContainsString('"result" must be "finding" exactly when', $result->errors[0]['error']);
        self::assertSame(2, $result->modelCalls);
        self::assertStringContainsString('Your previous answer was rejected', $provider->prompts[1]);
    }

    public function testASinkLineTheModelWasNotShownIsRejected(): void
    {
        $slice = self::slice('SqlVuln');
        $result = (new Auditor(self::provider([self::finding('app/code/Elsewhere/File.php', 3), self::finding('app/code/Elsewhere/File.php', 3)]), self::catalogue()))->audit([$slice]);
        self::assertSame([], $result->findings);
        self::assertStringContainsString('is not a line in the excerpts', $result->errors[0]['error']);
    }

    public function testNoFindingAndProviderFailures(): void
    {
        $clean = '{"result": "no_finding", "reason": "The value is passed through quote().", "findings": []}';
        $result = (new Auditor(self::provider([$clean, new ProviderException('down'), new ProviderException('still down')]), self::catalogue()))
            ->audit([self::slice('SqlSafe'), self::slice('SqlVuln')]);
        self::assertSame('The value is passed through quote().', $result->clean[0]['reason']);
        self::assertSame('still down', $result->errors[0]['error']);
    }

    public function testReportsMarkCandidatesAsUnconfirmed(): void
    {
        $slice = self::slice('SqlVuln');
        $result = (new Auditor(self::provider([self::finding($slice->sinks[0]->file, $slice->sinks[0]->line)]), self::catalogue()))->audit([$slice]);
        $sarif = (new Sarif(self::catalogue()))->build($result, '1.2.0', 'magento');
        self::assertSame('2.1.0', $sarif['version']);
        $res = $sarif['runs'][0]['results'][0];
        self::assertSame('warning', $res['level']);
        self::assertSame('FCS/sql_injection', $res['ruleId']);
        self::assertSame('magento/app/code/Bench/SqlVuln/Controller/Index/Index.php', $res['locations'][0]['physicalLocation']['artifactLocation']['uri']);
        self::assertCount(12, $sarif['runs'][0]['tool']['driver']['rules']);
        foreach (['.', './', '/abs/store', ''] as $root) {
            $uri = (new Sarif(self::catalogue()))->build($result, '1.2.0', $root)['runs'][0]['results'][0]['locations'][0]['physicalLocation']['artifactLocation']['uri'];
            self::assertSame('app/code/Bench/SqlVuln/Controller/Index/Index.php', $uri, $root);
        }

        $markdown = (new FindingsMarkdown(self::catalogue()))->render(new \Magekwik\FitCheck\Security\Slice\SliceSet([$slice], [], [], 1, 6), $result);
        self::assertStringContainsString('**1 candidate finding.** None is confirmed yet', $markdown);
        self::assertStringContainsString('### FCS-0001: SQL injection in Bench_SqlVuln', $markdown);
        self::assertStringNotContainsString("\u{2014}", $markdown);
    }

    public function testCommandProviderPassesThePromptOnStdinAndUnwrapsClaudeJson(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/answer.json', (string) json_encode(['type' => 'result', 'result' => '{"ok":1}', 'total_cost_usd' => 0.25, 'usage' => ['input_tokens' => 10, 'output_tokens' => 2]]));
        file_put_contents($dir . '/model.sh', "#!/bin/sh\nwc -c > " . $dir . "/bytes\ncat " . $dir . "/answer.json\n");
        chmod($dir . '/model.sh', 0o755);
        $response = (new CommandProvider($dir . '/model.sh'))->complete(str_repeat('x', 200000));
        self::assertSame('{"ok":1}', $response->text);
        self::assertSame(0.25, $response->costUsd);
        self::assertSame(10, $response->inputTokens);
        self::assertSame('200000', trim((string) file_get_contents($dir . '/bytes')));
    }

    public function testCommandProviderKeepsAnAnswerPrintedDirectly(): void
    {
        $dir = $this->tempDir();
        $answer = '{"result": "no_finding", "reason": "Parameters are bound.", "findings": []}';
        file_put_contents($dir . '/answer.json', $answer);
        $response = (new CommandProvider('cat > /dev/null; cat ' . $dir . '/answer.json'))->complete('prompt');
        self::assertSame($answer, $response->text);
        self::assertNull($response->costUsd);
    }

    public function testCommandProviderFailures(): void
    {
        $this->expectException(ProviderException::class);
        $this->expectExceptionMessage('exited with 3');
        (new CommandProvider('echo broken >&2; exit 3'))->complete('x');
    }
}
