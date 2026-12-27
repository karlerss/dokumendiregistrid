<?php

namespace Tests\Feature;

use App\Application\Detection\RunDetectors;
use App\Domain\Parsing\PageReader;
use App\Jobs\ExtractDocumentPii;
use App\Lib\LLM\AiProvider;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\Flags;
use App\Lib\Pii\PromptBuilder;
use App\Models\Document;
use App\Models\DocumentContent;
use App\Models\DocumentRemoteState;
use App\Models\File;
use App\Models\FileParseResult;
use App\Models\Organisation;
use App\Models\PiiExtraction;
use App\Models\PipelineTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PipelineCoverageTest extends TestCase
{
    use RefreshDatabase;

    private Document $document;
    private PageReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        config(['queue.default' => 'sync', 'pii.scan_from_id' => 0, 'pii.daily_token_cap' => 10_000]);
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://example.test/']);
        $this->document = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://example.test/doc', 'visible' => true,
        ]);
        DocumentRemoteState::reconcile();
        $this->document->remoteState()->update(['personal_data_restriction' => true]);
        $this->reader = new class implements PageReader {
            public bool $readable = false;
            public array $calls = [];

            public function read(string $path, array $pages = [], array $languages = []): array
            {
                $this->calls[] = [$languages ? 'ocr' : 'parse', $pages];
                if (!$languages) {
                    return ['count' => 3, 'pages' => [
                        1 => ['text' => 'Native text', 'status' => 'ok', 'words' => []],
                        2 => ['text' => 'Letterhead', 'status' => 'needs_ocr', 'words' => []],
                        3 => ['text' => '', 'status' => 'needs_ocr', 'words' => []],
                    ]];
                }
                $result = [];
                foreach ($pages as $page) {
                    $text = $page === 2 ? 'First scan' : ($this->readable ? 'Mari Maasikas' : '');
                    $result[$page] = ['text' => $text, 'status' => $text === '' ? 'empty' : 'ok', 'words' => []];
                }
                return ['count' => 3, 'pages' => $result];
            }
        };
        $this->app->instance(PageReader::class, $this->reader);
    }

    private function file(string $name = 'mixed.pdf', ?string $contents = 'Stored heading'): File
    {
        Storage::disk('r2')->put($name, 'Original bytes');
        return $this->document->files()->create(['name' => $name, 'location' => $name, 'contents' => $contents]);
    }

    private function tick(): void
    {
        $this->artisan('pii:enqueue')->assertSuccessful();
        $this->artisan('pipeline:coordinate')->assertSuccessful();
    }

    public function test_codex_worker_resumes_one_chunk_per_tick_and_assesses_the_whole_file_once(): void
    {
        config(['pii.driver' => 'codex', 'pii.max_input_chars' => 40000, 'pii.daily_token_cap' => 10]);
        $text = str_repeat('Tere õhtust! ', 32000).'Mari Maasikas';
        $file = $this->file('large.txt', $text);
        $chunks = (new PromptBuilder($this->document->fresh()))->chunks();
        $this->assertGreaterThan(PiiExtraction::MAX_ATTEMPTS, count($chunks));
        $sent = [];
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->times(count($chunks))
            ->andReturnUsing(function ($system, $prompt) use (&$sent) {
                $sent[] = $prompt;
                $last = str_contains($prompt, 'Mari Maasikas');
                return [
                    'data' => [
                        'subjects' => $last ? [['name' => 'Mari Maasikas']] : [],
                        'document' => ['restriction_stamp_basis' => $last ? 'test-basis' : null],
                    ],
                    'input_tokens' => 4, 'output_tokens' => 1, 'model' => 'fake',
                ];
            });

        foreach ($chunks as $i => $chunk) {
            if ($i === 2) {
                $this->tick();
                $this->assertCount(2, $sent);
                $this->travel(1)->day();
                config(['pii.daily_token_cap' => 10000]);
            }
            $this->tick();
            $this->assertCount($i + 1, $sent);
            $row = PiiExtraction::sole();
            if ($i < count($chunks) - 1) {
                $this->assertSame('pending', $row->status);
                $this->assertSame(0, $row->attempts);
                $this->assertNull($row->queued_at);
                $this->assertDatabaseCount('pii_assessments', 0);
            }
        }
        $this->tick();
        $this->assertSame($chunks, $sent);
        $this->assertSame('done', $row->status);
        $this->assertSame(count($chunks), $row->chunks);
        $this->assertSame('Mari Maasikas', $row->subjects()->sole()->name);
        $this->assertContains(Flags::RESTRICTION_STAMP_PRESENT, $row->flags);
        $this->assertSame('test-basis', $row->raw_response['restriction_stamp_basis']);
        $this->assertDatabaseHas('pii_findings', [
            'file_id' => $file->id, 'offset' => mb_strlen($text) - mb_strlen('Mari Maasikas'), 'evidence' => 'Mari Maasikas',
        ]);
        $this->assertDatabaseCount('pii_assessments', 1);
        $this->assertDatabaseCount('pii_model_requests', count($chunks));
    }

    public function test_manual_codex_detection_finishes_all_chunks_in_one_command(): void
    {
        config(['pii.driver' => 'codex', 'pii.max_input_chars' => 330, 'pii.daily_token_cap' => 0]);
        $this->file('large.txt', str_repeat('Tere ', 300));
        $count = count((new PromptBuilder($this->document->fresh()))->chunks());
        $this->assertGreaterThan(1, $count);
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->times($count)
            ->andReturn(['data' => ['subjects' => []], 'input_tokens' => 4, 'output_tokens' => 1, 'model' => 'fake']);
        $this->artisan('pii:detect', ['document' => $this->document->id, '--detector' => 'llm'])->assertSuccessful();
        $this->assertDatabaseCount('pii_model_requests', $count);
        $this->assertSame(0, Extractor::tokensUsedToday());
    }

    public function test_direct_takedown_extraction_with_a_readable_heading_still_gets_page_inspection(): void
    {
        $this->file();
        $this->reader->readable = true;
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->twice()
            ->andReturn(['data' => ['subjects' => []], 'input_tokens' => 2, 'output_tokens' => 1, 'model' => 'fake']);
        $row = Extractor::request($this->document, 'takedown');
        ExtractDocumentPii::dispatchSync($row->id);
        $this->assertTrue($row->refresh()->page_check_required);
        $this->assertSame('pending', PipelineTask::sole()->status);
        $this->tick();
        $this->assertSame('done', PipelineTask::sole()->status);
        $this->assertSame([['parse', []], ['ocr', [2, 3]]], $this->reader->calls);
        $this->assertFalse(Assessor::currentAssessment($this->document)->extraction->page_check_required);
        $this->tick();
        $this->assertDatabaseCount('pii_extractions', 2);
    }

    public function test_final_worker_interruption_after_saving_pages_cannot_restart_a_fresh_retry_budget(): void
    {
        $this->file();
        $this->tick();
        $task = PipelineTask::sole();
        $task->update(['status' => 'running', 'attempts' => 3, 'parse_cursor' => 0, 'available_at' => now()]);
        $this->tick();
        $this->assertSame('review', $task->refresh()->status);
        $this->assertSame(FileParseResult::max('id'), $task->parse_cursor);
        $this->tick();
        $this->assertDatabaseCount('pipeline_tasks', 1);
    }

    public function test_scheduler_repairs_needs_ocr_then_extracts_grounds_and_assesses_once(): void
    {
        $file = $this->file();
        $old = Extractor::request($this->document, 'worker');
        $old->update(['status' => 'needs_ocr', 'full_run' => true, 'finished_at' => now()]);
        $prompts = [];
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()
            ->andReturnUsing(function ($system, $prompt) use (&$prompts) {
                $prompts[] = $prompt;
                return [
                    'data' => ['subjects' => [['name' => 'Mari Maasikas']]],
                    'input_tokens' => 12, 'output_tokens' => 7, 'model' => 'fake',
                ];
            });

        $this->artisan('pii:enqueue')->assertSuccessful();
        $task = PipelineTask::sole();
        $this->assertSame('pending', $task->status);
        $this->assertSame([], $this->reader->calls);
        $this->artisan('pipeline:coordinate')->assertSuccessful();
        $this->assertSame('retry', $task->refresh()->status);
        $this->assertSame(1, $task->attempts);
        $this->assertDatabaseCount('pii_model_requests', 0);
        $this->assertDatabaseCount('pii_assessments', 0);
        $this->assertDatabaseCount('pii_extractions', 1);
        $this->assertFalse(DocumentContent::sole()->complete);
        $this->tick();
        $this->assertSame(1, $task->refresh()->attempts);

        $this->reader->readable = true;
        $this->travel(5)->minutes();
        $this->tick();
        $this->assertSame('done', $task->refresh()->status);
        $this->assertSame(2, $task->attempts);
        $this->assertSame('needs_ocr', $old->fresh()->status);
        $row = PiiExtraction::done()->sole();
        $this->assertSame($old->revision_id, $row->revision_id);
        $this->assertSame('worker', $row->requested_by);
        $this->assertTrue((bool)$row->full_run);
        $this->assertFalse($row->hasPartialEvidence());
        $this->assertSame(RunDetectors::DEFAULTS, array_keys($row->detector_ids));
        $this->assertSame(['llm'], DB::table('pii_detector_runs')->pluck('detector')->all());
        $this->assertSame(FileParseResult::max('id'), $row->parse_cursor);
        $this->assertTrue(DocumentContent::findOrFail($row->content_id)->complete);
        $this->assertSame('Mari Maasikas', $row->subjects()->sole()->name);
        $this->assertSame($row->id, Assessor::currentAssessment($this->document)->extraction_id);
        $this->assertSame(19, Extractor::tokensUsedToday());
        foreach (['Stored heading', 'Native text', 'Letterhead', 'First scan', 'Mari Maasikas'] as $text) {
            $this->assertStringContainsString($text, $prompts[0]);
        }

        $this->tick();
        $this->travel(1)->day();
        $this->tick();
        $this->assertSame([['parse', []], ['ocr', [2, 3]], ['ocr', [3]]], $this->reader->calls);
        $this->assertSame(['parse', 'ocr', 'ocr', 'content', 'detect', 'ground', 'assess'],
            DB::table('pipeline_steps')->orderBy('id')->pluck('stage')->all());
        $this->assertDatabaseCount('pipeline_tasks', 1);
        $this->assertDatabaseCount('pii_model_requests', 1);
        $this->assertDatabaseCount('pii_extractions', 2);
        $this->assertDatabaseCount('pii_assessments', 1);
        $this->assertSame('Stored heading', $file->fresh()->contents);
        $this->assertSame('Original bytes', Storage::disk('r2')->get($file->location));
        Http::assertNothingSent();
    }

    public function test_empty_ocr_exhaustion_creates_one_review_and_never_redispatches_its_own_evidence(): void
    {
        $this->file();
        $this->mock(AiProvider::class)->shouldNotReceive('getJsonWithUsage');
        $this->tick();
        $task = PipelineTask::sole();
        $this->assertSame('retry', $task->status);
        $this->travel(5)->minutes();
        $this->tick();
        $this->assertSame('retry', $task->refresh()->status);
        $this->assertDatabaseCount('review_items', 0);
        $this->travel(30)->minutes();
        $this->tick();
        $this->assertSame('review', $task->refresh()->status);
        $this->assertSame(3, $task->attempts);
        $this->assertSame(FileParseResult::max('id'), $task->parse_cursor);
        $this->travel(1)->day();
        $this->tick();
        $this->tick();
        $this->assertSame([['parse', []], ['ocr', [2, 3]], ['ocr', [3]], ['ocr', [3]]], $this->reader->calls);
        $this->assertOneReview($task);
    }

    public function test_unsupported_file_goes_directly_to_review_without_creating_a_retry_loop(): void
    {
        $this->file('binary.bin', null);
        $this->mock(AiProvider::class)->shouldNotReceive('getJsonWithUsage');
        $this->tick();
        $task = PipelineTask::sole();
        $this->assertSame('review', $task->status);
        $this->assertSame(1, $task->attempts);
        $this->travel(1)->day();
        $this->tick();
        $this->assertSame([], $this->reader->calls);
        $this->assertSame('unsupported', FileParseResult::sole()->status);
        $this->assertOneReview($task);
    }

    private function assertOneReview(PipelineTask $task): void
    {
        $this->assertDatabaseCount('pipeline_tasks', 1);
        $this->assertDatabaseCount('review_items', 1);
        $item = $this->document->reviewItems()->open()->sole();
        $this->assertCount(1, $item->flags);
        $this->assertSame($task->id, $item->flags[0]['pipeline_task_id']);
        $this->assertDatabaseCount('pii_model_requests', 0);
        $this->assertDatabaseCount('pii_extractions', 0);
        $this->assertDatabaseCount('pii_assessments', 0);
    }
}
