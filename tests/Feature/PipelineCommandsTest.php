<?php

namespace Tests\Feature;

use App\Application\Documents\Revisions;
use App\Domain\Parsing\PageReader;
use App\Lib\LLM\AiProvider;
use App\Lib\Pii\Contexts;
use App\Lib\Pii\Extractor;
use App\Models\Document;
use App\Models\File;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PipelineCommandsTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    private File $file;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://example.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://example.test/doc',
        ]);
        $contents = 'Mari Maasikas, person@example.test. Registry mailbox info@example.test. Code 37605030299';
        Storage::disk('r2')->put('input', $contents);
        $this->file = $this->doc->files()->create(['location' => 'input', 'name' => 'input.txt', 'contents' => $contents]);
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->andReturn([
            'data' => ['subjects' => [[
                'name' => 'Mari Maasikas', 'context' => Contexts::PRIVATE_PERSON_APPLICANT,
                'identifiers' => [['type' => 'EMAIL', 'value' => 'person@example.test', 'nature' => 'PRIVATE']],
            ]]],
            'input_tokens' => 100, 'output_tokens' => 30, 'model' => 'fake',
        ]);
    }

    public function test_run_range_and_status_show_result_ids_without_private_text(): void
    {
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--from' => 'parse', '--to' => 'assess'])
            ->expectsOutputToContain('parse -> ocr -> content -> detect -> ground -> assess')
            ->expectsOutputToContain('assessment_id')->assertSuccessful();
        $run = DB::table('pipeline_runs')->sole();
        $this->assertSame('done', $run->status);
        $this->assertSame(['parse', 'ocr', 'content', 'detect', 'ground', 'assess'],
            DB::table('pipeline_steps')->orderBy('id')->pluck('stage')->all());
        $this->assertDatabaseCount('pii_assessments', 1);
        $this->assertDatabaseCount('pii_model_requests', 1);
        $this->assertSame(['llm'], DB::table('pii_detector_runs')->pluck('detector')->all());
        $extraction = $this->doc->piiExtractions()->sole();
        $this->assertSame(Extractor::PROMPT_VERSION, $extraction->prompt_version);
        $this->assertTrue((bool)$extraction->full_run);
        $subject = $extraction->subjects()->sole();
        $this->assertSame('Mari Maasikas', $subject->name);
        $this->assertSame(Contexts::PRIVATE_PERSON_APPLICANT, $subject->context);
        $this->assertNull($subject->personal_code);
        $this->assertSame(['person@example.test'], array_column($subject->identifiers, 'value'));
        $this->assertDatabaseCount('pii_redactions', 0);
        $this->artisan('pipeline:status', ['document' => $this->doc->id])
            ->expectsOutputToContain("Run #{$run->id}")
            ->doesntExpectOutputToContain('person@example.test')->assertSuccessful();
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--resume' => true])->assertSuccessful();
        $this->assertDatabaseCount('pipeline_steps', 6);
        $this->assertDatabaseCount('pii_model_requests', 1);
    }

    public function test_explicit_offline_detectors_only_produce_limited_diagnostics(): void
    {
        $this->artisan('pipeline:run', [
            'document' => $this->doc->id, '--only' => 'detect,ground', '--detector' => 'personal-code,contacts',
        ])->assertSuccessful();
        $this->assertDatabaseCount('pii_model_requests', 0);
        $diagnostic = $this->doc->piiExtractions()->sole();
        $this->assertFalse((bool)$diagnostic->full_run);
        $this->assertContains('limited_detectors', $diagnostic->review_reasons);
        $this->assertEqualsCanonicalizing(['personal-code', 'contacts'], array_keys($diagnostic->detector_ids));
        $this->assertDatabaseHas('pii_findings', ['detector' => 'contacts', 'evidence' => 'info@example.test']);
        $this->assertDatabaseHas('pii_findings', ['detector' => 'personal-code', 'evidence' => '37605030299']);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'ground'])->assertFailed();
        $this->assertDatabaseCount('pii_extractions', 1);
    }

    public function test_selected_stages_expand_dependencies_and_can_reuse_a_pinned_extraction(): void
    {
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'ocr,detect,assess'])
            ->expectsOutputToContain('ocr -> content -> detect -> ground -> assess')->assertSuccessful();
        $first = $this->doc->piiExtractions()->sole();
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'assess', '--extraction' => $first->id])
            ->expectsOutputToContain("Extraction #{$first->id}")->assertSuccessful();
        $this->assertDatabaseCount('pii_assessments', 1);
        $this->assertDatabaseCount('pii_extractions', 1);
        $this->assertDatabaseCount('pii_detector_runs', 1);
    }

    public function test_reparse_invalidates_implicit_assessment_but_allows_explicit_private_analysis(): void
    {
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'detect,ground'])->assertSuccessful();
        $row = $this->doc->piiExtractions()->sole();
        $this->artisan('documents:parse', ['document' => $this->doc->id, '--force' => true])->assertSuccessful();
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'assess'])->assertFailed();
        $this->assertDatabaseCount('pii_assessments', 0);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'assess', '--extraction' => $row->id])
            ->assertSuccessful();
        $this->assertDatabaseHas('pii_assessments', ['extraction_id' => $row->id]);
        $this->assertDatabaseCount('document_decisions', 0);
    }

    public function test_resume_reuses_success_and_retries_a_failed_file_without_replacing_evidence(): void
    {
        $this->file->update(['name' => 'scan.pdf']);
        $reader = new class implements PageReader {
            public int $calls = 0;
            public function read(string $path, array $pages = [], array $languages = []): array
            {
                if (++$this->calls === 2) {
                    throw new \RuntimeException('person@example.test');
                }
                return ['count' => 1, 'pages' => [1 => [
                    'status' => $languages ? 'ok' : 'needs_ocr', 'text' => $languages ? 'Mari' : '', 'words' => [],
                ]]];
            }
        };
        $this->app->instance(PageReader::class, $reader);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--to' => 'ocr'])
            ->doesntExpectOutputToContain('person@example.test')->assertFailed();
        $run = DB::table('pipeline_runs')->sole();
        $this->assertSame('failed', $run->status);
        $this->assertStringNotContainsString('person@example.test', DB::table('pipeline_steps')->get()->toJson());
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--resume' => true])->assertSuccessful();
        $this->assertSame('done', DB::table('pipeline_runs')->sole()->status);
        $this->assertSame(3, $reader->calls);
        $this->assertDatabaseCount('file_parse_results', 3);
        $this->assertDatabaseHas('pipeline_steps', ['stage' => 'ocr', 'status' => 'failed']);
        $this->assertDatabaseHas('pipeline_steps', ['stage' => 'ocr', 'status' => 'done']);
    }

    public function test_historical_analysis_is_private_and_publication_requires_authorized_inputs(): void
    {
        $old = app(Revisions::class)->current($this->doc);
        $this->doc->update(['title' => 'Updated']);
        $current = app(Revisions::class)->current($this->doc);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--revision' => $old->id, '--only' => 'parse'])
            ->assertSuccessful();
        $this->assertDatabaseHas('file_parse_results', ['revision_id' => $old->id]);
        $this->assertSame($current->id, app(Revisions::class)->current($this->doc)->id);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--revision' => $old->id, '--only' => 'publish', '--force' => true])
            ->assertExitCode(2);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'publish'])->assertExitCode(2);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'unknown'])->assertExitCode(2);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--from' => 'verify', '--to' => 'parse'])->assertExitCode(2);
        $this->artisan('pipeline:run', ['document' => $this->doc->id, '--only' => 'ground'])->assertFailed();
        $this->assertDatabaseCount('pii_redactions', 0);
        $this->assertDatabaseCount('pii_extractions', 0);
    }
}
