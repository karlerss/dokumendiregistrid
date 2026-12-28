<?php

namespace Tests\Feature;

use App\Application\Documents\Revisions;
use App\Jobs\AssessDocumentPii;
use App\Jobs\ExtractDocumentPii;
use App\Lib\LLM\AiProvider;
use App\Lib\Pii\Extractor;
use App\Models\Document;
use App\Models\Organisation;
use App\Models\PiiExtraction;
use App\Models\PipelineTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AutomaticModelBudgetTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['pii.scan_from_id' => 0, 'pii.daily_token_cap' => 10_000]);
        $org = Organisation::create(['name' => 'SOM', 'slug' => 'som', 'registry_base_uri' => 'https://example.org/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'url' => 'https://example.org/1', 'original_id' => '1',
            'title' => 'Kiri', 'reference' => 'R', 'registration_date' => '2024-01-01',
            'type' => 'Kiri', 'restriction' => 'Avalik',
        ]);
    }

    private function file(string $text): void
    {
        Storage::disk('r2')->put('a/text.txt', $text);
        $this->doc->files()->create(['name' => 'text.txt', 'location' => 'a/text.txt', 'contents' => $text]);
    }

    private function process(PiiExtraction $row): void
    {
        (new ExtractDocumentPii($row->id))->handle(app(Extractor::class));
        $row->refresh();
    }

    private function response(array $subjects = []): array
    {
        return ['data' => ['subjects' => $subjects], 'input_tokens' => 3, 'output_tokens' => 2, 'model' => 'fake'];
    }

    public function test_worker_pauses_between_chunks_without_failing_or_billing_a_retry_and_resumes_next_day(): void
    {
        $this->file(str_repeat('Sample text ', 100));
        config(['pii.daily_token_cap' => 5, 'pii.max_input_chars' => 330]);
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->andReturn($this->response());
        $row = Extractor::request($this->doc, 'worker');
        $row->update(['attempts' => 2, 'queued_at' => now()]);
        $this->process($row);
        $this->assertSame('pending', $row->status);
        $this->assertSame(2, $row->attempts);
        $this->assertNull($row->queued_at);
        $this->assertNull($row->started_at);
        $this->assertNull($row->error);
        $this->assertSame(5, Extractor::tokensUsedToday());
        $this->assertDatabaseHas('pipeline_steps', ['stage' => 'detect', 'status' => 'deferred', 'tokens' => 5]);
        $this->assertDatabaseHas('pipeline_runs', ['status' => 'deferred']);
        $this->assertDatabaseHas('pii_detector_runs', ['detector' => 'llm', 'status' => 'deferred']);
        $this->process($row);
        $this->assertSame(2, $row->attempts);
        $this->assertDatabaseCount('pii_model_requests', 1);
        $this->assertDatabaseCount('pipeline_tasks', 0);
        Queue::assertNothingPushed();

        $this->travel(1)->day();
        config(['pii.daily_token_cap' => 10000]);
        $this->assertSame(0, Extractor::tokensUsedToday());
        $this->process($row);
        $this->assertSame('done', $row->status);
        $this->assertSame(3, $row->attempts);
        $this->assertGreaterThan(1, $row->chunks);
        $this->assertDatabaseCount('pii_model_requests', $row->chunks);
        $this->assertSame(1, DB::table('pii_model_requests')->where('chunk', 0)->count());
        $this->assertSame(($row->chunks - 1) * 5, Extractor::tokensUsedToday());
        Queue::assertPushed(AssessDocumentPii::class, 1);
    }

    public function test_competing_worker_does_not_spend_the_same_remaining_budget(): void
    {
        $this->file('Sample text');
        $this->mock(AiProvider::class)->shouldNotReceive('getJsonWithUsage');
        $row = Extractor::request($this->doc, 'worker');
        Cache::lock('pii:worker-model-budget', 900)->get(fn () => $this->process($row));
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertDatabaseCount('pii_model_requests', 0);
    }

    public function test_admin_and_takedown_exemptions_and_cached_worker_results_do_not_spend_budget(): void
    {
        config(['pii.daily_token_cap' => 0]);
        $this->file('Sample text');
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->twice()->andReturn($this->response());
        foreach (['admin', 'takedown'] as $actor) {
            config(['pii.model' => 'fake-'.$actor]);
            $row = Extractor::request($this->doc, $actor);
            $this->process($row);
            $this->assertSame('done', $row->status);
            $this->assertDatabaseHas('pii_model_requests', ['requested_by' => $actor, 'status' => 'done']);
        }
        $cached = Extractor::request($this->doc, 'worker');
        $this->process($cached);
        $this->assertSame('done', $cached->status);
        $this->assertDatabaseCount('pii_model_requests', 2);
        $this->assertSame(0, Extractor::tokensUsedToday());
    }

    public function test_only_worker_chunks_count_when_a_takedown_resumes_an_interrupted_document(): void
    {
        config(['pii.daily_token_cap' => 5, 'pii.max_input_chars' => 330]);
        $this->file(str_repeat('Sample text ', 100));
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->andReturn($this->response());
        $row = Extractor::request($this->doc, 'worker');
        $this->process($row);
        $this->assertSame('pending', $row->status);
        $promoted = Extractor::request($this->doc, 'takedown');
        $this->process($promoted);
        $this->assertSame('done', $promoted->status);
        $this->assertSame(5, Extractor::tokensUsedToday());
        $this->assertSame(1, DB::table('pii_model_requests')->where('requested_by', 'worker')->count());
        $this->assertSame($promoted->chunks - 1, DB::table('pii_model_requests')->where('requested_by', 'takedown')->count());
    }

    public function test_utc_budget_boundaries_are_converted_to_the_database_timezone(): void
    {
        config(['app.timezone' => 'Europe/Tallinn']);
        $this->travelTo(now('UTC')->setDate(2026, 12, 26)->startOfDay());
        foreach (['2026-12-26 01:59:59', '2026-12-26 02:00:00', '2026-12-27 01:59:59'] as $date) {
            PiiExtraction::create([
                'document_id' => $this->doc->id, 'model' => 'legacy', 'prompt_version' => 1,
                'schema_version' => 1, 'status' => 'done', 'requested_by' => 'worker',
                'input_tokens' => 3, 'output_tokens' => 1, 'created_at' => $date,
            ]);
        }
        $this->assertSame(8, Extractor::tokensUsedToday());
    }

    public function test_only_coordinator_rows_are_superseded_when_no_longer_eligible(): void
    {
        $this->file('Sample text');
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()->andReturn($this->response());
        $row = Extractor::request($this->doc, 'worker');
        $row->update(['automatic' => true]);
        $this->process($row);
        $this->assertSame('superseded', $row->status);
        $this->assertNotNull($row->superseded_at);
        $this->assertSame(0, $row->attempts);
        $this->assertDatabaseCount('pii_model_requests', 0);
        $this->assertDatabaseCount('pipeline_tasks', 0);
        $legacy = Extractor::request($this->doc, 'worker');
        $this->process($legacy);
        $this->assertSame('done', $legacy->status);
    }

    public function test_only_terminal_failure_escalates_and_complete_retry_resolves_its_own_detection_review(): void
    {
        $this->file('Sample text');
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->times(3)
            ->andThrow(new \RuntimeException('private upstream text'));
        $row = Extractor::request($this->doc, 'worker');
        $this->process($row);
        $this->process($row);
        $this->assertDatabaseCount('pipeline_tasks', 0);
        $this->process($row);
        $this->process($row);
        $this->assertSame('failed', $row->status);
        $task = PipelineTask::sole();
        $this->assertSame('review', $task->status);
        $this->assertSame('detection', $task->kind);
        $this->assertSame('failed', $task->error);
        $this->assertSame(PiiExtraction::MAX_ATTEMPTS, $task->attempts);
        $this->assertSame(1, $this->doc->reviewItems()->open()->count());
        $this->assertStringNotContainsString('private upstream text', $this->doc->reviewItems()->get()->toJson());

        $other = $task->replicate();
        $other->fill(['kind' => 'coverage', 'task_key' => 'coverage'])->save();
        $prior = $task->replicate();
        $prior->fill(['revision_id' => $row->revision_id + 1, 'task_key' => 'prior'])->save();
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()->andReturn($this->response());
        $retry = Extractor::retry($row);
        $this->process($retry);
        $this->assertSame('done', $retry->status);
        $this->assertSame('done', $task->fresh()->status);
        $this->assertSame('review', $other->fresh()->status);
        $this->assertSame('review', $prior->fresh()->status);
    }

    public function test_interruption_on_last_attempt_escalates_instead_of_spending_again(): void
    {
        $this->file('Sample text');
        $this->mock(AiProvider::class)->shouldNotReceive('getJsonWithUsage');
        $row = Extractor::request($this->doc, 'worker');
        $row->update(['attempts' => PiiExtraction::MAX_ATTEMPTS, 'started_at' => now()->subHour()]);
        $this->process($row);
        $this->assertSame('failed', $row->status);
        $this->assertSame('interrupted', $row->error);
        $this->assertDatabaseCount('pii_model_requests', 0);
        $this->assertDatabaseHas('pipeline_tasks', [
            'kind' => 'detection', 'status' => 'review', 'attempts' => PiiExtraction::MAX_ATTEMPTS,
        ]);
    }

    public function test_interrupted_extraction_of_a_replaced_revision_does_not_open_a_new_review(): void
    {
        $this->file('Sample text');
        $this->mock(AiProvider::class)->shouldNotReceive('getJsonWithUsage');
        $row = Extractor::request($this->doc, 'worker');
        $row->update(['attempts' => PiiExtraction::MAX_ATTEMPTS, 'started_at' => now()->subHour()]);
        $revisions = app(Revisions::class);
        $base = $revisions->current($this->doc);
        $revisions->stage($this->doc, $base, $base->files, ['title' => 'Updated'] + $base->metadata);
        $this->process($row);
        $this->assertSame('superseded', $row->status);
        $this->assertDatabaseCount('pipeline_tasks', 0);
    }

    public function test_truncation_and_ambiguity_have_distinct_review_reasons(): void
    {
        $this->file('Mari Maasikas 49403136515, Mari Maasikas 37605030299');
        config(['pii.max_file_chars' => 8]);
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->twice()
            ->andReturn($this->response(), $this->response([
                ['name' => 'Mari Maasikas', 'personal_code' => '49403136515'],
                ['name' => 'Mari Maasikas', 'personal_code' => '37605030299'],
            ]));
        $large = Extractor::request($this->doc, 'worker');
        $this->process($large);
        $this->assertSame('too_large', $large->status);
        $this->assertDatabaseHas('pipeline_tasks', ['status' => 'review', 'kind' => 'detection', 'error' => 'too_large']);

        config(['pii.max_file_chars' => 10000]);
        $ambiguous = Extractor::request($this->doc, 'worker');
        $this->process($ambiguous);
        $this->assertContains('ambiguous_identity', $ambiguous->review_reasons);
        $this->assertDatabaseHas('pipeline_tasks', ['status' => 'review', 'kind' => 'detection', 'error' => 'ambiguous']);
        Queue::assertPushed(AssessDocumentPii::class, 2);
    }

    public function test_missing_source_coverage_is_left_to_coverage_repair(): void
    {
        $this->file('Sample text');
        $this->doc->files()->create(['name' => 'missing.txt', 'location' => 'missing.txt', 'contents' => null]);
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()->andReturn($this->response());
        $row = Extractor::request($this->doc, 'worker');
        $this->process($row);
        $this->assertContains('incomplete_coverage', $row->review_reasons);
        $this->assertDatabaseCount('pipeline_tasks', 0);
    }
}
