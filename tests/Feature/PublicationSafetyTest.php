<?php

namespace Tests\Feature;

use App\Application\Documents\Revisions;
use App\Application\Parsing\ParseFile;
use App\Application\Parsing\PersistTree;
use App\Application\Parsing\RunOcr;
use App\Application\Redaction\BuildRedactionPlan;
use App\Domain\Parsing\Attachment;
use App\Domain\Parsing\PageReader;
use App\Jobs\RedactDocument;
use App\Jobs\RevertRedaction;
use App\Lib\Compliance\AutoRedaction;
use App\Lib\Compliance\DocumentAdminData;
use App\Lib\Compliance\Decider;
use App\Lib\Compliance\ReviewQueue;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Contexts;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\LegitimateInterest;
use App\Lib\Pii\PdfRedactor;
use App\Lib\Pii\RedactionPlanner;
use App\Lib\Pii\Redactor;
use App\Models\Document;
use App\Models\DocumentContent;
use App\Models\DocumentRevision;
use App\Models\Organisation;
use App\Models\PiiAssessment;
use App\Models\PiiExtraction;
use App\Models\PiiRedaction;
use App\Models\ReviewItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicationSafetyTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://example.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://example.test/doc',
        ]);
        $this->addFile('letter.txt');
    }

    private function addFile(string $name)
    {
        $contents = 'Mari Maasikas mari@example.test';
        Storage::disk('r2')->put($name, $contents);
        return $this->doc->files()->create(['location' => $name, 'name' => $name, 'contents' => $contents]);
    }

    private function decide(string $decision = 'redact'): ReviewItem
    {
        $item = app(ReviewQueue::class)->flag($this->doc->fresh(), null, 'letter', 1);
        return app(Decider::class)->execute($item, $decision, 'human review', null, 'reviewer',
            $decision === 'redact' ? ['strings' => ['mari@example.test']] : []);
    }

    private function stagePagedPdf(): DocumentRevision
    {
        $files = app(PersistTree::class)->stage(new Attachment('pages.pdf', '%PDF-1.7', 'fixture'));
        $revisions = app(Revisions::class);
        $revision = $revisions->stage($this->doc, $revisions->current($this->doc), $files);
        $this->mock(PageReader::class)->shouldReceive('read')->andReturn(
            ['count' => 2, 'pages' => [
                1 => ['text' => 'First page', 'status' => 'ok', 'words' => []],
                2 => ['text' => '', 'status' => 'needs_ocr', 'words' => []],
            ]],
            ['count' => 2, 'pages' => [
                2 => ['text' => 'Contact mari@example.test', 'status' => 'ok', 'words' => []],
            ]],
            ['count' => 2, 'pages' => [
                2 => ['text' => 'Unreviewed OCR', 'status' => 'ok', 'words' => []],
            ]],
        );
        app(ParseFile::class)->run($revision);
        app(RunOcr::class)->run($revision, array_key_first($files), pages: [2]);
        return $revision;
    }

    public function test_keep_projects_the_verified_staged_pdf_pages_into_the_viewer_and_index(): void
    {
        $this->stagePagedPdf();
        $this->assertSame('letter.txt', $this->doc->files()->sole()->name);
        $this->decide('keep');
        $this->assertSame("First page\n\nContact mari@example.test", $this->doc->files()->sole()->contents);
        $this->assertStringContainsString('First page', $this->doc->fresh()->file_contents);
        $this->withoutVite()->get(route('document', $this->doc))->assertOk()->assertSee('Contact mari@example.test');
    }

    public function test_incomplete_pdf_and_withheld_image_never_gain_public_text_from_private_pages(): void
    {
        $files = app(PersistTree::class)->stage([
            new Attachment('scan.pdf', '%PDF-1.7', 'fixture'),
            new Attachment('photo.png', 'image', 'fixture'),
        ]);
        $revisions = app(Revisions::class);
        $revision = $revisions->stage($this->doc, $revisions->current($this->doc), $files);
        $this->mock(PageReader::class)->shouldReceive('read')->twice()->andReturn(
            ['count' => 2, 'pages' => [
                1 => ['text' => 'Private PDF', 'status' => 'ok', 'words' => []],
                2 => ['text' => '', 'status' => 'needs_ocr', 'words' => []],
            ]],
            ['count' => 1, 'pages' => [
                1 => ['text' => 'Private image mari@example.test', 'status' => 'ok', 'words' => []],
            ]],
        );
        app(ParseFile::class)->run($revision);
        $this->mock(PdfRedactor::class)->shouldReceive('redact')->once()->andThrow(new \RuntimeException());
        $this->decide();
        $this->assertSame(2, $this->doc->files()->count());
        foreach ($this->doc->files as $file) {
            $this->assertTrue($file->isWithheld());
            $this->assertNull($file->contents);
        }
        $this->assertNull($this->doc->fresh()->file_contents);
    }

    public static function mixedPageHits(): array
    {
        return ['all occurrences' => [6, false], 'one occurrence missed' => [5, true]];
    }

    #[DataProvider('mixedPageHits')]
    public function test_staged_pdf_counts_the_larger_layer_per_page_and_verifies_real_repetitions(int $hits, bool $withheld): void
    {
        $files = app(PersistTree::class)->stage(new Attachment('mixed.pdf', '%PDF-1.7', 'fixture'));
        $id = array_key_first($files);
        $revisions = app(Revisions::class);
        $revision = $revisions->stage($this->doc, $revisions->current($this->doc), $files);
        $email = 'mari@example.test';
        $page = fn (string $text) => ['text' => $text, 'status' => 'ok', 'words' => []];
        $this->mock(PageReader::class)->shouldReceive('read')->times(3)->andReturn(
            ['count' => 4, 'pages' => [
                1 => $page("Native $email $email"),
                2 => $page("Native $email"),
                3 => $page("Native only $email"),
                4 => ['text' => '', 'status' => 'needs_ocr', 'words' => []],
            ]],
            ['count' => 4, 'pages' => [
                1 => $page("OCR $email"),
                2 => $page("OCR $email $email $email"),
                4 => $page("OCR only $email"),
            ]],
            ['count' => 4, 'pages' => [2 => $page("Corrected $email $email")]],
        );
        app(ParseFile::class)->run($revision);
        app(RunOcr::class)->run($revision, $id, pages: [1, 2, 4]);
        $planner = app(BuildRedactionPlan::class);
        $initial = $planner->run($revision, strings: [$email]);
        $inventory = DocumentContent::findOrFail($initial['content_id']);
        $this->assertSame("Native $email $email\nOCR $email", $inventory->surfaces["page:$id:1"]);
        $this->assertSame(7, $initial['files'][$id]['expected'][$email]);

        app(RunOcr::class)->run($revision, $id, pages: [2]);
        $updated = $planner->run($revision, strings: [$email]);
        $this->assertSame(6, $updated['files'][$id]['expected'][$email]);
        $pinned = (new RedactionPlanner($inventory))->planFromStrings($revisions->snapshot($revision), [$email]);
        $this->assertSame(7, $pinned['files'][$id]['expected'][$email]);

        $pdf = $this->mock(PdfRedactor::class);
        $pdf->shouldReceive('redact')->once()->andReturnUsing(function ($input, $output) use ($email, $hits) {
            file_put_contents($output, '%PDF redacted');
            return ['pages' => 4, 'hits' => [$email => $hits], 'evidence' => []];
        });
        $pdf->shouldReceive('verify')->once();
        $this->decide();
        $file = $this->doc->files()->sole();
        $this->assertSame($withheld, $file->isWithheld());
        $this->assertSame($withheld, $file->redacted_location === null);
        if ($withheld) {
            $this->assertDatabaseHas('redaction_verifications', ['reason' => 'missing_expected_occurrences']);
        }
        $this->assertStringNotContainsString($email, (string)$this->doc->fresh()->file_contents);
    }

    public function test_mixed_pdf_preserves_stronger_body_evidence_and_uncertain_layer_boundary_matches(): void
    {
        $file = $this->addFile('mixed.pdf');
        $email = 'mari@example.test';
        $file->update(['contents' => "$email $email $email"]);
        $revision = app(Revisions::class)->current($this->doc);
        $this->mock(PageReader::class)->shouldReceive('read')->twice()->andReturn(
            ['count' => 1, 'pages' => [1 => ['text' => "$email Mari", 'status' => 'needs_ocr', 'words' => []]]],
            ['count' => 1, 'pages' => [1 => ['text' => "Maasikas $email", 'status' => 'ok', 'words' => []]]],
        );
        app(ParseFile::class)->run($revision, $file->id);
        app(RunOcr::class)->run($revision, $file->id);
        $plan = app(BuildRedactionPlan::class)->run($revision, strings: [$email, 'Mari Maasikas']);
        $this->assertSame(3, $plan['files'][$file->id]['expected'][$email]);
        $this->assertSame(1, $plan['files'][$file->id]['expected']['Mari Maasikas']);
    }

    public function test_staged_pdf_text_is_redacted_before_publication_and_revert_uses_only_the_approved_pages(): void
    {
        $revision = $this->stagePagedPdf();
        $plan = app(BuildRedactionPlan::class)->run($revision, strings: ['mari@example.test']);
        $preview = DocumentAdminData::preview($revision, $plan);
        $this->assertSame("First page\n\nContact mari@example.test", $preview[0]['before']);
        $this->assertSame("First page\n\nContact [eemaldatud]", $preview[0]['after']);
        $pdf = $this->mock(PdfRedactor::class);
        $pdf->shouldReceive('redact')->once()->andReturnUsing(function ($input, $output) {
            file_put_contents($output, '%PDF redacted');
            return ['pages' => 2, 'hits' => ['mari@example.test' => 1], 'evidence' => []];
        });
        $pdf->shouldReceive('verify')->once();
        $this->decide();
        $file = $this->doc->files()->sole();
        $this->assertNotNull($file->redacted_location);
        $this->assertSame("First page\n\nContact [eemaldatud]", $file->contents);
        $this->assertStringNotContainsString('mari@example.test', $this->doc->fresh()->file_contents);
        $this->withoutVite()->get(route('document', $this->doc))->assertOk()
            ->assertSee('Contact [eemaldatud]')->assertDontSee('mari@example.test');
        $row = PiiRedaction::sole();
        $this->assertSame("First page\n\nContact mari@example.test", $row->before['files'][$file->id]['contents']);

        app(RunOcr::class)->run($revision, $file->id, force: true, pages: [2]);
        (new RevertRedaction($row->id, 'reviewer'))->handle(app(Redactor::class));
        $this->assertSame("First page\n\nContact mari@example.test", $file->fresh()->contents);
        $this->assertStringNotContainsString('Unreviewed OCR', $this->doc->fresh()->file_contents);
    }

    private function assess(): PiiAssessment
    {
        $row = $this->doc->piiExtractions()->create([
            'status' => PiiExtraction::STATUS_DONE, 'model' => 'fake', 'prompt_version' => Extractor::PROMPT_VERSION,
            'schema_version' => 1, 'summary' => 'Kontakt mari@example.test', 'matter' => 'OTHER', 'public_interest' => 'HIGH',
        ]);
        $row->subjects()->create([
            'document_id' => $this->doc->id, 'name' => 'Mari Maasikas', 'context' => Contexts::PRIVATE_PERSON_APPLICANT,
            'surface_forms' => [['text' => 'Mari Maasikas', 'in' => ['body:1']]],
            'identifiers' => [['type' => 'EMAIL', 'value' => 'mari@example.test', 'nature' => 'PRIVATE', 'verified' => true]],
        ]);
        return app(Assessor::class)->assess($this->doc);
    }

    public function test_failed_followup_cannot_restore_an_active_publications_original(): void
    {
        $this->decide();
        $active = PiiRedaction::sole();
        $bad = PiiRedaction::create(['document_id' => $this->doc->id, 'applied_by' => 'admin', 'plan' => [],
            'text_status' => 'failed', 'files_status' => 'skipped']);
        (new RevertRedaction($bad->id, 'reviewer'))->handle(app(Redactor::class));
        Storage::disk('r2')->assertMissing('letter.txt');
        $this->assertSame($active->id, $this->doc->activePiiRedaction()?->id);
        $this->assertFalse($bad->fresh()->isReverted());
    }

    public function test_human_keep_outlives_reflag_and_standing_policy(): void
    {
        Queue::fake();
        config(['compliance.auto_redact_after_days' => 1]);
        $this->assess()->forceFill(['created_at' => now()->subDays(3)])->save();
        $this->decide('keep');
        app(ReviewQueue::class)->flag($this->doc, null, 'letter', 1, 'new evidence');
        $this->assertSame(0, app(AutoRedaction::class)->run(true)['counts']['redact']);
        Queue::assertNotPushed(RedactDocument::class);
    }

    public function test_public_explanation_cannot_repeat_removed_contact(): void
    {
        $assessment = $this->assess();
        $this->decide();
        $assessment->review(PiiAssessment::REVIEW_REDACTED, 'reviewer');
        $public = app(LegitimateInterest::class)->forPublic($this->doc->fresh());
        $this->assertNotNull($public);
        $this->assertStringNotContainsString('mari@example.test', json_encode($public));
    }

    public function test_replacing_a_redacted_file_preserves_live_copy_until_authorized(): void
    {
        $this->decide();
        $file = $this->doc->files()->sole();
        $this->assertNotNull($file->redacted_location);
        $path = sys_get_temp_dir().'/'.uniqid('stage-').'.txt';
        file_put_contents($path, 'Private replacement');
        try {
            [$new] = $file->replaceWith($path);
            Storage::disk('r2')->assertMissing($new->location);
            Storage::disk('r2')->assertExists($file->redacted_location);
            $this->assertSame($file->id, $this->doc->files()->sole()->id);
            $this->decide('keep');
            $this->assertSame('Private replacement', Storage::disk('r2')->get($new->location));
            $this->assertNull($this->doc->activePiiRedaction());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_staged_redaction_supersedes_only_after_verification_and_carries_forward_prior_removals(): void
    {
        $this->decide();
        $old = $this->doc->files()->sole();
        $input = Storage::fake('replacement-input');
        $input->put('updated.txt', 'Updated. Mari Maasikas mari@example.test');
        [$new] = $old->replaceWith($input->path('updated.txt'));
        $item = $this->doc->reviewItems()->latest('id')->firstOrFail();
        $decider = app(Decider::class);
        try {
            $decider->execute($item, 'keep', 'Checked', null, 'reviewer');
            $this->fail('The previous redaction still matches the replacement.');
        } catch (\App\Lib\Compliance\DecisionException $e) {
            $this->assertTrue($item->fresh()->isOpen());
        }
        Storage::disk('r2')->assertExists($old->redacted_location);
        Storage::disk('r2')->assertMissing($new->location);
        $decider->execute($item, 'redact', 'Additional replacement', null, 'reviewer', ['strings' => ['Mari Maasikas']]);
        $file = $this->doc->files()->sole();
        $this->assertSame($new->id, $file->id);
        Storage::disk('r2')->assertMissing($old->redacted_location);
        Storage::disk('r2')->assertMissing($new->location);
        foreach ([$this->doc->fresh()->file_contents, Storage::disk('r2')->get($file->redacted_location)] as $public) {
            $this->assertStringContainsString('Updated', $public);
            $this->assertStringNotContainsString('mari@example.test', $public);
            $this->assertStringNotContainsString('Mari Maasikas', $public);
        }
    }

    public function test_staging_a_new_revision_retires_unpublished_manual_authorization(): void
    {
        $item = app(ReviewQueue::class)->flag($this->doc, null, 'letter', 1);
        app(Decider::class)->execute($item, 'redact', 'Review', null, 'reviewer',
            ['manual' => true, 'strings' => ['mari@example.test']]);
        $row = PiiRedaction::sole();
        $input = Storage::fake('replacement-input');
        $input->put('new.txt', 'Updated mari@example.test');
        $this->doc->files()->sole()->replaceWith($input->path('new.txt'));
        $this->assertSame('superseded', $row->fresh()->decision->outcome);
        $this->artisan('redaction:generate', ['redaction' => $row->id])->assertFailed();
        $this->decide();
        $this->assertNotNull($this->doc->fresh()->activePiiRedaction());
        $this->assertStringNotContainsString('mari@example.test', $this->doc->fresh()->file_contents);
    }

    public function test_file_added_after_authorization_invalidates_the_entire_plan(): void
    {
        Queue::fake();
        $this->decide();
        $this->addFile('late.txt');
        (new RedactDocument(PiiRedaction::sole()->id))->handle(app(Redactor::class));
        $this->assertSame('failed', PiiRedaction::sole()->text_status);
        $this->assertNull($this->doc->fresh()->redacted_at);
        Storage::disk('r2')->assertExists('letter.txt');
    }

    public function test_signature_only_hit_is_owned_by_its_signed_container(): void
    {
        $container = $this->addFile('signed.asice');
        $container->signatures()->create(['name' => 'Signee Only', 'pno' => '123', 'signing_time' => now()]);
        $plan = app(RedactionPlanner::class)->planFromStrings($this->doc, ['Signee Only']);
        $this->assertSame(RedactionPlanner::ACTION_WITHHOLD, $plan['files'][$container->id]['action']);
    }

    public function test_manual_preview_authorizes_only_that_revision_and_publishes_only_after_verification(): void
    {
        Queue::fake();
        $revision = app(\App\Application\Documents\Revisions::class)->current($this->doc);
        $strings = ['mari@example.test'];
        $plan = app(\App\Application\Redaction\BuildRedactionPlan::class)->run($revision, strings: $strings);
        $hash = \App\Application\Documents\Revisions::digest($plan);
        $args = ['document' => $this->doc->id, '--string' => $strings];
        $this->artisan('redaction:plan', $args)->expectsOutputToContain($hash)->assertSuccessful();
        $this->assertDatabaseCount('document_decisions', 0);
        $args += ['--actor' => 'reviewer', '--reason' => 'Reviewed'];
        $this->artisan('redaction:plan', $args + ['--authorize' => 'stale'])->assertFailed();
        $this->artisan('redaction:plan', $args + ['--authorize' => $hash])->assertSuccessful();
        $row = PiiRedaction::sole();
        Queue::assertNotPushed(RedactDocument::class);
        $this->assertSame('manual', $row->decision->outcome);
        $redaction = ['redaction' => $row->id];
        $this->artisan('redaction:generate', $redaction)->assertSuccessful();
        $this->artisan('redaction:publish', $redaction)->assertFailed();
        $this->assertNull($this->doc->fresh()->redacted_at);
        $this->artisan('redaction:verify', $redaction)->assertSuccessful();
        $this->artisan('redaction:publish', $redaction)->assertSuccessful();
        $this->assertSame('applied', $row->fresh()->text_status);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'generate,verify,publish',
            '--redaction' => $row->id])->assertSuccessful();
        $this->assertSame(1, \App\Models\ComplianceAction::where('effect', 'revision_published')->count());
        $this->assertStringNotContainsString('mari@example.test', $this->doc->fresh()->file_contents);
    }

    public function test_removal_clears_staged_and_historical_objects_candidates_evidence_and_steps(): void
    {
        $this->mock(\App\Lib\LLM\AiProvider::class)->shouldReceive('getJsonWithUsage')->once()->andReturn([
            'data' => ['subjects' => [[
                'name' => 'Mari Maasikas', 'context' => Contexts::PRIVATE_PERSON_APPLICANT,
                'identifiers' => [['type' => 'EMAIL', 'value' => 'mari@example.test', 'nature' => 'PRIVATE']],
            ]]],
            'input_tokens' => 100, 'output_tokens' => 30, 'model' => 'fake',
        ]);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--from' => 'parse', '--to' => 'assess'])->assertSuccessful();
        $this->decide();
        $path = sys_get_temp_dir().'/'.uniqid('stage-').'.txt';
        file_put_contents($path, 'Private replacement');
        try {
            $this->doc->files()->sole()->replaceWith($path);
        } finally {
            unlink($path);
        }
        $this->assertGreaterThanOrEqual(3, count(Storage::disk('r2_private')->allFiles()));
        $this->decide('remove');
        $this->assertTrue($this->doc->fresh()->isRemoved());
        $this->assertEmpty(Storage::disk('r2_private')->allFiles());
        $this->assertEmpty(Storage::disk('r2')->allFiles());
        foreach (['document_revisions','document_heads','file_parse_results','pipeline_runs','pipeline_steps',
            'document_contents','pii_detector_runs','pii_model_requests','pii_overrides','pii_findings',
            'pii_assessments','pii_extractions','pii_subjects','pii_redactions','redaction_files',
            'redaction_verifications','document_decisions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_ambiguous_before_snapshot_is_flagged_and_never_used_as_original_text(): void
    {
        $this->doc->update(['redacted_at' => now(), 'title' => 'Masked']);
        $this->doc->files()->update(['contents' => 'Redacted display value']);
        $this->artisan('documents:backfill-revisions', ['document' => $this->doc->id])
            ->expectsOutputToContain('needs review')->assertSuccessful();
        $revision = \App\Models\DocumentRevision::sole();
        $this->assertTrue($revision->needs_review);
        $this->assertNull($revision->metadata['title']);
        $this->assertNull(array_values($revision->files)[0]['contents']);
        $this->assertSame('Masked', $this->doc->fresh()->title);
        $this->assertSame('Redacted display value', $this->doc->files()->sole()->contents);
    }

    public function test_document_lock_excludes_another_worker(): void
    {
        $lock = \Illuminate\Support\Facades\Cache::lock('document-processing:'.$this->doc->id, 60);
        app(\App\Application\Documents\DocumentLock::class)->run($this->doc->id, function () use ($lock) {
            $this->assertFalse($lock->get());
            $this->assertNotNull(app(\App\Application\Documents\Revisions::class)->current($this->doc));
        });
        $this->assertTrue($lock->get());
        $lock->release();
    }
}
