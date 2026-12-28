<?php

namespace Tests\Feature;

use App\Application\Decisions\EvaluatePolicy;
use App\Application\Documents\Revisions;
use App\Application\Pipeline\Automation;
use App\Application\Pipeline\PrepareAnalysis;
use App\Jobs\ExtractDocumentPii;
use App\Jobs\RunPipelineTask;
use App\Lib\Compliance\AutoRedaction;
use App\Lib\Compliance\TakedownPiiCheck;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\Rules;
use App\Models\Document;
use App\Models\DocumentRemoteState;
use App\Models\Organisation;
use App\Models\PiiAssessment;
use App\Models\PipelineTask;
use App\Models\TakedownRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class PipelineAutomationTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['pii.scan_from_id' => 0, 'pii.daily_token_cap' => 1000]);
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://example.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://example.test/doc',
        ]);
    }

    private function flag(bool $flagged = true): void
    {
        DocumentRemoteState::reconcile();
        DocumentRemoteState::where('document_id', $this->doc->id)->update(['personal_data_restriction' => $flagged]);
    }

    public function test_public_imports_require_opt_in_and_discovery_is_read_only_on_dry_run(): void
    {
        Queue::fake();
        $this->assertSame(0, Extractor::selectionQuery()->count());
        config(['pii.scan_from_id' => $this->doc->id + 1]);
        $this->assertSame(0, Extractor::selectionQuery()->count());
        config(['pii.scan_from_id' => $this->doc->id]);
        $this->assertSame([$this->doc->id], Extractor::selectionQuery()->pluck('id')->all());
        $this->artisan('pii:enqueue --dry-run')->expectsOutputToContain('new coverage checks: 1')->assertSuccessful();
        $this->assertDatabaseCount('pipeline_tasks', 0);
        $this->assertDatabaseCount('document_heads', 0);
        $this->doc->update(['visible' => false]);
        $this->assertSame(0, Extractor::selectionQuery()->count());
        Queue::assertNothingPushed();
    }

    public function test_unverified_takedown_cannot_start_analysis_and_confirmed_request_can_repair_even_at_budget_cap(): void
    {
        config(['pii.daily_token_cap' => 0]);
        $request = TakedownRequest::factory()->create(['document_id' => $this->doc->id]);
        $this->artisan('pii:enqueue')->assertSuccessful();
        $this->assertDatabaseCount('pipeline_tasks', 0);
        $request->update(['status' => TakedownRequest::STATUS_PENDING, 'verified_at' => now()]);
        $this->artisan('pii:enqueue')->assertSuccessful();
        $this->assertSame('coverage', PipelineTask::sole()->kind);
    }

    public function test_budget_paused_worker_can_be_promoted_without_duplicate_dispatch(): void
    {
        Queue::fake();
        config(['pii.daily_token_cap' => 0]);
        $pending = Extractor::request($this->doc, 'worker');
        $pending->update(['automatic' => true]);
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertNothingPushed();
        $check = app(TakedownPiiCheck::class);
        $this->assertTrue($check->needed($this->doc, true));
        $this->assertSame('worker', $pending->refresh()->requested_by);
        $this->assertSame($pending->id, $check->queue($this->doc)->id);
        $this->assertNull($check->queue($this->doc));
        $this->assertSame('takedown', $pending->refresh()->requested_by);
        $this->assertFalse($pending->automatic);
        Queue::assertPushed(ExtractDocumentPii::class, 1);
    }

    public function test_explicit_retry_promotes_an_automatic_request(): void
    {
        $row = Extractor::request($this->doc, 'worker');
        $row->update(['automatic' => true]);
        $retry = Extractor::retry($row);
        $this->assertSame($row->id, $retry->id);
        $this->assertSame('admin', $retry->requested_by);
        $this->assertFalse($retry->automatic);
    }

    public function test_a_withdrawn_flag_invalidates_queued_work_but_can_be_reinstated(): void
    {
        Queue::fake();
        $this->flag();
        $this->artisan('pii:enqueue')->assertSuccessful();
        $this->artisan('pipeline:coordinate')->assertSuccessful();
        $this->flag(false);
        $job = Queue::pushed(RunPipelineTask::class)->sole();
        $job->handle(app(Automation::class));
        $this->assertSame('superseded', PipelineTask::sole()->status);
        $this->assertDatabaseCount('document_heads', 0);
        $this->flag();
        $this->artisan('pii:enqueue')->assertSuccessful();
        $this->assertSame('pending', PipelineTask::sole()->status);
        $this->artisan('pipeline:coordinate')->assertSuccessful();
        Queue::pushed(RunPipelineTask::class)->last()->handle(app(Automation::class));
        $this->assertSame('done', PipelineTask::sole()->status);
        $this->assertTrue($this->doc->piiExtractions()->sole()->automatic);
        Queue::assertPushed(ExtractDocumentPii::class, 1);
    }

    public function test_lost_queue_claims_expire_and_delayed_delivery_cannot_repeat_or_bypass_review(): void
    {
        Queue::fake();
        $this->flag();
        $this->artisan('pii:enqueue')->assertSuccessful();
        for ($i = 0; $i < 3; $i++) {
            $this->artisan('pipeline:coordinate')->assertSuccessful();
            $this->artisan('pipeline:coordinate')->assertSuccessful();
            $this->artisan('pii:enqueue')->assertSuccessful();
            Queue::assertPushed(RunPipelineTask::class, $i + 1);
            $this->travel(71)->minutes();
        }
        $this->artisan('pipeline:coordinate')->assertSuccessful();
        $this->assertSame('review', PipelineTask::sole()->status);
        $this->assertSame(3, PipelineTask::sole()->attempts);
        foreach (Queue::pushed(RunPipelineTask::class) as $job) {
            $job->handle(app(Automation::class));
        }
        $this->artisan('pii:enqueue')->assertSuccessful();
        $this->assertDatabaseCount('pii_extractions', 0);
        $this->assertDatabaseCount('pipeline_tasks', 1);
        $this->assertSame(1, $this->doc->reviewItems()->open()->count());
    }

    public function test_failed_assessments_respect_backoff_and_require_an_explicit_retry_after_exhaustion(): void
    {
        $row = Extractor::request($this->doc, 'admin');
        $row->update(['status' => 'done']);
        $this->mock(Rules::class)->shouldReceive('assess')->times(3)
            ->andThrow(new \RuntimeException('private input'));
        $this->artisan('pii:enqueue')->assertSuccessful();
        $task = PipelineTask::sole();
        $this->assertSame('assessment', $task->kind);
        $this->assertSame(1, $task->attempts);
        $this->assertSame('retry', $task->status);
        $this->artisan('pipeline:retry', ['task' => $task->id])->assertFailed();
        foreach ([5, 30] as $minutes) {
            $this->artisan('pii:enqueue')->expectsOutputToContain('assessments: 0')->assertSuccessful();
            $this->travel($minutes)->minutes();
            $this->artisan('pipeline:coordinate')->assertSuccessful();
        }
        $this->assertSame('review', $task->refresh()->status);
        $this->assertSame(3, $task->attempts);
        $this->assertStringNotContainsString('private input', $task->toJson());
        $this->assertDatabaseCount('pii_assessments', 0);
        $this->app->forgetInstance(Rules::class);
        $this->artisan('pipeline:retry', ['task' => $task->id])->assertSuccessful();
        $this->artisan('pipeline:retry', ['task' => $task->id])->assertFailed();
        $this->artisan('pipeline:coordinate')->assertSuccessful();
        $this->assertSame('done', $task->refresh()->status);
        $this->assertSame(1, $task->attempts);
        $this->assertSame($row->id, PiiAssessment::sole()->extraction_id);
        $this->assertDatabaseHas('compliance_actions', ['effect' => 'pipeline_retry_requested']);
    }

    public function test_new_revision_can_be_discovered_after_pre_backfill_review(): void
    {
        $this->flag();
        $task = app(PrepareAnalysis::class)->request($this->doc->id);
        $task->update(['status' => 'review']);
        $this->assertSame(0, Extractor::selectionQuery()->count());
        $revisions = app(Revisions::class);
        $revisions->stage($this->doc, $revisions->current($this->doc), []);
        $this->assertSame('superseded', $task->refresh()->status);
        $this->assertSame(1, Extractor::selectionQuery()->count());
    }

    public function test_restoring_a_previous_configuration_must_match_the_latest_full_extraction(): void
    {
        $this->flag();
        config(['pii.model' => 'A']);
        Extractor::request($this->doc, 'admin')->update(['status' => 'done']);
        config(['pii.model' => 'B']);
        Extractor::request($this->doc, 'admin')->update(['status' => 'done']);
        $this->assertSame(0, Extractor::selectionQuery()->count());
        config(['pii.model' => 'A']);
        $this->assertSame(1, Extractor::selectionQuery()->count());
    }

    public function test_staging_automatically_replaces_obsolete_work_but_requires_human_release(): void
    {
        config(['compliance.auto_redact_after_days' => 1]);
        $revisions = app(Revisions::class);
        $original = $revisions->current($this->doc);
        $old = app(PrepareAnalysis::class)->request($this->doc->id);
        app(Automation::class)->schedule($this->doc->id, $original->id, 'exposure', 'before');
        $this->doc->update(['visible' => false]);
        $staged = $revisions->stage($this->doc, $original, []);
        $this->assertSame('superseded', $old->fresh()->status);
        $this->assertSame('pending', PipelineTask::where('kind', 'exposure')->sole()->status);
        $this->assertSame([$this->doc->id], Extractor::selectionQuery()->pluck('id')->all());
        $row = Extractor::request($this->doc, 'worker');
        $row->update(['status' => 'done']);
        $assessment = app(Assessor::class)->assessExtraction($row);
        $assessment->forceFill(['band' => PiiAssessment::BAND_HIGH, 'created_at' => now()->subDays(3)])->save();
        $this->assertSame($staged->id, $assessment->revision_id);
        $this->assertSame(0, AutoRedaction::due()->count());
        $this->assertSame('A staged replacement requires a human decision.',
            app(EvaluatePolicy::class)->rejection($this->doc, $assessment, 'policy', true));
        $this->assertNull(app(EvaluatePolicy::class)->rejection($this->doc, $assessment, 'human'));
        $this->assertSame($original->id, $revisions->head($this->doc->id)->published_id);
        $this->assertFalse($this->doc->fresh()->visible);
    }
}
