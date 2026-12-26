<?php

namespace Tests\Feature;

use App\Application\Detection\RunDetectors;
use App\Lib\LLM\AiProvider;
use App\Lib\LLM\Codex;
use App\Lib\LLM\InvalidModelResponse;
use App\Lib\LLM\OpenAI;
use App\Lib\Pii\Extractor;
use App\Lib\Summarizer;
use App\Models\Document;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CodexDriverTest extends TestCase
{
    use RefreshDatabase;

    private const SYSTEM = 'Identify subjects in the document.';

    private const DOCUMENT = 'Private document text with $variables and --flags.';

    private const SCHEMA = [
        'type' => 'object',
        'properties' => ['subjects' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['PUBLIC', 'PRIVATE']]]],
        'required' => ['subjects'],
        'additionalProperties' => false,
    ];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/codex driver '.bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->directory));
        config([
            'pii.driver' => 'codex',
            'pii.model' => 'test-model',
            'services.codex.binary' => $this->directory.'/codex',
            'services.codex.timeout' => 5,
        ]);
    }

    /** Exercise the process boundary without loading CLI credentials or contacting a model. */
    private function provider(string $scenario = 'success'): Codex
    {
        $script = <<<'STUB'
            $schema = $argv[array_search('--output-schema', $argv, true) + 1];
            $input = stream_get_contents(STDIN);
            file_put_contents(__DIR__.'/invocation', json_encode([
                'argv' => $argv, 'input' => $input, 'path' => realpath($schema),
                'inherited' => getenv('TEST_REGISTRY_PRIVATE_VALUE') !== false,
                'schema' => json_decode(file_get_contents($schema), true, flags: JSON_THROW_ON_ERROR),
            ], JSON_THROW_ON_ERROR));

            function event(array $data): void {
                echo json_encode($data, JSON_THROW_ON_ERROR)."\n";
            }

            event(['type' => 'thread.started', 'thread_id' => 'test-thread']);
            event(['type' => 'turn.started']);
            if ($scenario === 'timeout') {
                fwrite(STDERR, 'private diagnostic');
                sleep(20);
                exit(1);
            }
            if ($scenario === 'tool') {
                event(['type' => 'item.completed', 'item' => [
                    'id' => 'item_0', 'type' => 'command_execution',
                    'command' => 'private diagnostic', 'aggregated_output' => $input,
                    'exit_code' => 0, 'status' => 'completed',
                ]]);
            }
            $text = match ($scenario) {
                'summary' => '{"title":"Test","summary_content_html":"<ul><li>Summary</li></ul>"}',
                'extraction' => json_encode([
                    'subjects' => [], 'legal_entities' => [],
                    'document' => [
                        'matter' => 'PUBLIC_CONSULTATION', 'summary' => 'Consultation', 'flags' => [],
                        'restriction_stamp_holder' => null, 'restriction_stamp_basis' => null,
                        'public_interest' => 'HIGH', 'public_interest_reason' => 'Public document',
                    ],
                ], JSON_THROW_ON_ERROR),
                'malformed' => 'private diagnostic '.$input,
                'wrong-type' => '{"subjects":"private diagnostic"}',
                'wrong-item' => '{"subjects":[123]}',
                'wrong-enum' => '{"subjects":["private diagnostic"]}',
                'missing-key' => '{}',
                'extra-key' => '{"subjects":[],"extra":"private diagnostic"}',
                default => '{"subjects":[]}',
            };
            event(['type' => 'item.completed', 'item' => ['id' => 'item_1', 'type' => 'agent_message', 'text' => $text]]);
            $usage = ['input_tokens' => 112, 'cached_input_tokens' => 80, 'output_tokens' => 14];
            event(['type' => 'turn.completed', 'usage' => $scenario === 'missing-usage' ? null : $usage]);
            if ($scenario === 'failure') {
                fwrite(STDERR, 'private diagnostic '.$input);
                exit(42);
            }
            STUB;
        $binary = config('services.codex.binary');
        file_put_contents($binary, '#!'.PHP_BINARY."\n<?php\n\$scenario = ".var_export($scenario, true).";\n".$script);
        chmod($binary, 0700);

        return new Codex(config('pii.model'), $binary, config('services.codex.timeout'));
    }

    private function invocation(): array
    {
        $record = json_decode(file_get_contents($this->directory.'/invocation'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsString($record['path']);
        $this->assertFileDoesNotExist($record['path']);
        $this->assertDirectoryDoesNotExist(dirname($record['path']));

        return $record;
    }

    public function test_codex_uses_stdin_a_private_schema_and_the_cli_usage_counts(): void
    {
        $provider = $this->provider();
        $_ENV['TEST_REGISTRY_PRIVATE_VALUE'] = 'private diagnostic';
        try {
            $answer = $provider->getJsonWithUsage(self::SYSTEM, self::DOCUMENT, self::SCHEMA);
        } finally {
            unset($_ENV['TEST_REGISTRY_PRIVATE_VALUE']);
        }
        $this->assertSame(['subjects' => []], $answer['data']);
        $this->assertSame(112, $answer['input_tokens']);
        $this->assertSame(14, $answer['output_tokens']);
        $this->assertSame('test-model', $answer['model']);

        $record = $this->invocation();
        $this->assertFalse($record['inherited']);
        $this->assertSame(self::SCHEMA, $record['schema']);
        foreach ([self::SYSTEM, self::DOCUMENT] as $text) {
            $this->assertStringContainsString($text, $record['input']);
            $this->assertStringNotContainsString($text, implode(' ', $record['argv']));
        }
        foreach (['exec', '--json', '--ephemeral', '--output-schema', 'read-only', 'test-model'] as $argument) {
            $this->assertContains($argument, $record['argv']);
        }

        $this->assertSame($answer['data'], $provider->getJson(self::SYSTEM, self::DOCUMENT, self::SCHEMA));
        $this->assertNotSame($record['path'], $this->invocation()['path']);
    }

    public function test_worker_uses_the_cli_once_and_counts_tokens_when_grounding_is_replayed(): void
    {
        $this->provider('extraction');
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://example.test/']);
        $document = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://example.test/doc',
        ]);
        $row = Extractor::request($document, 'worker');
        app(Extractor::class)->run($row);
        $this->assertSame('done', $row->refresh()->status);
        $this->assertSame('PUBLIC_CONSULTATION', $row->matter);
        $this->assertSame(126, Extractor::tokensUsedToday());
        $this->assertSame('test-model', $row->model);
        $this->assertDatabaseHas('pii_model_requests', ['input_tokens' => 112, 'output_tokens' => 14, 'requested_by' => 'worker']);
        $this->assertStringContainsString('Kiri', $this->invocation()['input']);

        // If a second CLI request escapes the cache it will now fail.
        $this->provider('failure');
        $retry = Extractor::request($document, 'worker');
        app(Extractor::class)->run($retry);
        $this->assertSame('done', $retry->refresh()->status);
        $this->assertDatabaseCount('pii_model_requests', 1);
        $this->assertSame(126, Extractor::tokensUsedToday());
    }

    public function test_admin_summary_uses_the_same_driver_with_its_own_schema(): void
    {
        $this->provider('summary');
        $result = (new Summarizer())->summarize(self::DOCUMENT);
        $this->assertSame('Test', $result['title']);
        $this->assertSame('<ul><li>Summary</li></ul>', $result['summary_content_html']);
        $record = $this->invocation();
        $this->assertSame(['title', 'summary_content_html'], $record['schema']['required']);
        $this->assertStringContainsString(self::DOCUMENT, $record['input']);
    }

    public static function invalidResponses(): array
    {
        return [
            ['malformed'], ['wrong-type'], ['wrong-item'], ['wrong-enum'], ['missing-key'], ['extra-key'],
        ];
    }

    #[DataProvider('invalidResponses')]
    public function test_unusable_output_preserves_reported_usage_without_disclosing_the_response(string $scenario): void
    {
        try {
            $this->provider($scenario)->getJsonWithUsage(self::SYSTEM, self::DOCUMENT, self::SCHEMA);
            $this->fail('Invalid output must not become a successful extraction.');
        } catch (InvalidModelResponse $e) {
            $this->assertSame(112, $e->inputTokens);
            $this->assertSame(14, $e->outputTokens);
            $this->assertPrivate($e);
        }
        $this->invocation();
    }

    public static function failures(): array
    {
        return [
            ['missing-usage'], ['failure'], ['timeout'], ['tool'],
        ];
    }

    #[DataProvider('failures')]
    public function test_cli_failures_are_sanitized_and_the_schema_is_removed(string $scenario): void
    {
        if ($scenario === 'timeout') {
            config(['services.codex.timeout' => 1]);
        }
        try {
            $this->provider($scenario)->getJsonWithUsage(self::SYSTEM, self::DOCUMENT, self::SCHEMA);
            $this->fail('An unsuccessful CLI turn must not be trusted.');
        } catch (RuntimeException $e) {
            $this->assertPrivate($e);
        }
        $this->invocation();
    }

    private function assertPrivate(RuntimeException $exception): void
    {
        do {
            $this->assertStringNotContainsString('private diagnostic', $exception->getMessage());
            $this->assertStringNotContainsString(self::DOCUMENT, $exception->getMessage());
        } while ($exception = $exception->getPrevious());
    }

    public function test_unknown_provider_cannot_silently_send_documents_to_another_service(): void
    {
        config(['pii.driver' => 'unknown']);
        $this->expectException(\InvalidArgumentException::class);
        app(AiProvider::class);
    }

    public function test_switching_providers_invalidates_only_model_dependent_results(): void
    {
        config(['pii.driver' => 'openai']);
        $this->assertInstanceOf(OpenAI::class, app(AiProvider::class));
        $api = RunDetectors::configuration('llm');
        $extraction = Extractor::configuration();
        $offline = RunDetectors::configuration('contacts');

        config(['pii.driver' => 'codex']);
        $this->assertInstanceOf(Codex::class, app(AiProvider::class));
        $this->assertNotSame($api, RunDetectors::configuration('llm'));
        $this->assertNotSame($extraction, Extractor::configuration());
        $this->assertSame($offline, RunDetectors::configuration('contacts'));
    }
}
