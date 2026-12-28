<?php

namespace Tests\Feature;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Detection\GroundFindings;
use App\Application\Detection\RunDetectors;
use App\Application\Documents\Revisions;
use App\Jobs\AssessDocumentPii;
use App\Lib\LLM\AiProvider;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Contexts;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\PromptBuilder;
use App\Models\Document;
use App\Models\DocumentContent;
use App\Models\File;
use App\Models\Organisation;
use App\Models\PiiExtraction;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DetectionStagesTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organisation::create(['name' => 'SOM', 'slug' => 'som', 'registry_base_uri' => 'https://example.org/', 'fetcher_type' => 'delta-adr']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'url' => 'https://example.org/1', 'original_id' => '1',
            'title' => 'Kiri', 'reference' => 'R', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik',
        ]);
    }

    private function file(string $name, ?string $contents): File
    {
        Storage::disk('r2')->put("abc/$name", (string)$contents);
        return $this->doc->files()->create(['name' => $name, 'location' => "abc/$name", 'contents' => $contents]);
    }

    public function test_short_scans_stay_in_the_prompt_with_and_without_longer_files(): void
    {
        $this->file('scan.pdf', 'Mari Maasikas');
        $builder = new PromptBuilder($this->doc);
        $this->assertFalse($builder->needsOcr());
        $this->assertStringContainsString('Mari Maasikas', implode('', $builder->chunks()));
        $this->file('long.txt', str_repeat('Tere ', 60));
        $this->assertStringContainsString('Mari Maasikas', implode('', (new PromptBuilder($this->doc->fresh()))->chunks()));
    }

    public function test_large_single_file_is_split_within_the_total_budget_with_offsets(): void
    {
        $text = str_repeat('ä🌿', 210000).'Lõpp';
        $file = $this->file('file.txt', $text);
        config(['pii.max_input_chars' => 40000]);
        $builder = new PromptBuilder($this->doc);
        $chunks = $builder->chunks();
        $this->assertLessThanOrEqual(40000, max(array_map('mb_strlen', $chunks)));
        $this->assertFalse($builder->wasTruncated());
        $end = 0;
        foreach ($builder->ranges() as $index => $ranges) {
            foreach ($ranges as $range) {
                if ($range['source'] !== "body:$file->id") {
                    continue;
                }
                $offset = $range['offset'];
                $this->assertLessThanOrEqual($end, $offset);
                $this->assertGreaterThan($end, $offset + $range['length']);
                $this->assertStringContainsString(mb_substr($text, $offset, $range['length']), $chunks[$index]);
                $end = $offset + $range['length'];
            }
        }
        $this->assertSame(mb_strlen($text), $end);
        $this->assertStringContainsString('Lõpp', end($chunks));
    }

    public function test_overlap_preserves_a_split_name_and_does_not_consume_the_next_staged_page_budget(): void
    {
        $pages = ['page:-17:1' => str_repeat('õ', 100).' Mari Maasikas', 'page:-17:2' => 'Teine leht'];
        config(['pii.max_input_chars' => 128, 'pii.max_file_chars' => mb_strlen(implode('', $pages))]);
        $builder = new PromptBuilder(new DocumentContent(['surfaces' => $pages, 'coverage' => []]));
        $chunks = $builder->chunks();
        $this->assertStringContainsString('Mari', $chunks[0]);
        $this->assertStringNotContainsString('Maasikas', $chunks[0]);
        $this->assertStringContainsString('Mari Maasikas', $chunks[1]);
        $this->assertLessThan($builder->ranges()[0][0]['length'], $builder->ranges()[1][0]['offset']);
        $this->assertSame(['source' => 'page:-17:2', 'offset' => 0, 'length' => 10], $builder->ranges()[1][1]);
        $this->assertStringContainsString('Teine leht', $chunks[1]);
        $this->assertFalse($builder->wasTruncated());
    }

    public function test_one_character_chunks_advance_even_when_the_heading_cannot_fit(): void
    {
        config(['pii.max_input_chars' => 1]);
        $builder = new PromptBuilder(new DocumentContent(['surfaces' => ['body:-1' => 'Õ🌿ü'], 'coverage' => []]));
        $this->assertSame(['Õ', '🌿', 'ü'], $builder->chunks());
        $this->assertSame([0, 1, 2], collect($builder->ranges())->flatten(1)->pluck('offset')->all());
    }

    public function test_later_pages_receive_only_their_own_bounded_introduction_as_context(): void
    {
        config(['pii.max_input_chars' => 4096]);
        $input = new DocumentContent(['coverage' => [], 'surfaces' => [
            'title' => 'Minutes', 'body:10' => 'Unrelated attachment',
            'filename:-17' => 'Minutes.pdf', 'page:-17:1' => 'Committee chair: Mari Maasikas',
            'page:-17:2' => str_repeat('õ', 5000).'The end',
        ]]);
        $builder = new PromptBuilder($input);
        $chunks = $builder->chunks();
        $this->assertCount(2, $chunks);
        $this->assertLessThanOrEqual(4096, mb_strlen($chunks[1]));
        [$context, $text] = explode("## Text\n", $chunks[1], 2);
        $this->assertStringContainsString('Minutes.pdf', $context);
        $this->assertStringContainsString('Committee chair: Mari Maasikas', $context);
        $this->assertStringNotContainsString('Unrelated attachment', $context);
        $this->assertStringNotContainsString('Mari Maasikas', $text);
        $this->assertStringEndsWith('The end', $text);
        $this->assertSame(['page:-17:2'], array_column($builder->ranges()[1], 'source'));
    }

    public function test_scheduler_assesses_both_selected_extractions_and_never_queues_them_again(): void
    {
        Queue::fake();
        foreach ([1, 2] as $i) {
            $row = Extractor::request($this->doc, 'admin');
            $row->update(['status' => 'done']);
        }
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertPushed(AssessDocumentPii::class, 2);
        foreach (Queue::pushed(AssessDocumentPii::class) as $job) {
            $job->handle(app(Assessor::class));
            app(UniqueLock::class)->release($job);
        }
        $this->assertEqualsCanonicalizing([1, 2], $this->doc->piiAssessments()->pluck('extraction_id')->all());
        $this->assertSame(2, DB::table('pipeline_steps')->where('stage', 'assess')->where('status', 'done')->count());
        Queue::fake();
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertNotPushed(AssessDocumentPii::class);
    }

    public function test_scheduler_does_not_duplicate_a_waiting_assessment_and_recovers_a_lost_job(): void
    {
        config(['queue.default' => 'database', 'pii.requeue_after_minutes' => 3]);
        $row = Extractor::request($this->doc, 'worker');
        $row->update(['status' => 'done']);
        AssessDocumentPii::dispatch($this->doc->id, $row->id);

        $this->travel(1)->minute();
        $this->artisan('pii:enqueue')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);

        Queue::pop()->delete();
        $this->travel(3)->minutes();
        $this->artisan('pii:enqueue')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        Queue::pop()->fire();
        $this->assertDatabaseHas('pii_assessments', ['extraction_id' => $row->id]);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_failed_chunk_can_be_retried_without_repeating_the_first_request_or_recreating_subjects(): void
    {
        $this->file('scan.pdf', 'Mari Maasikas ' . str_repeat('xy', 350));
        config(['pii.max_input_chars' => 330]);
        $ai = new class implements AiProvider {
            public array $calls = [];
            public function getJson(string $systemPrompt, string $userPrompt, array $jsonSchema): array
            {
                throw new \LogicException();
            }
            public function getJsonWithUsage(string $systemPrompt, string $userPrompt, array $jsonSchema): array
            {
                $this->calls[] = $userPrompt;
                if (count($this->calls) === 2) {
                    throw new \RuntimeException('private payload');
                }
                return ['data' => ['subjects' => [['name' => 'Mari Maasikas']]], 'input_tokens' => 3, 'output_tokens' => 2, 'model' => 'fake'];
            }
        };
        $this->app->instance(AiProvider::class, $ai);
        $row = Extractor::request($this->doc, 'worker');
        $extractor = app(Extractor::class);
        $extractor->run($row);
        $this->assertSame(5, Extractor::tokensUsedToday());
        $this->assertDatabaseHas('pipeline_steps', ['stage' => 'detect', 'status' => 'failed', 'tokens' => 5]);
        $this->assertDatabaseHas('pipeline_runs', ['actor' => 'worker', 'status' => 'failed']);
        $history = json_encode(DB::table('pipeline_steps')->get());
        $this->assertStringNotContainsString('private payload', $history);
        $this->assertStringNotContainsString('Mari Maasikas', $history);
        $this->assertStringNotContainsString('private payload', $row->fresh()->error);
        $extractor->run($row);
        $this->assertSame('done', $row->refresh()->status);
        $this->assertSame($row->chunks + 1, count($ai->calls));
        $this->assertSame($row->chunks * 5, Extractor::tokensUsedToday());
        $this->assertSame($row->chunks * 5, DB::table('pipeline_steps')->sum('tokens'));
        $this->assertSame($row->chunks, DB::table('pii_model_requests')->where('status', 'done')->count());
        $original = $row->subjects()->sole();
        $original->update(['context_override' => Contexts::PUBLIC_OFFICIAL_WORK_MATTER, 'overridden_at' => now()]);
        $assessment = app(Assessor::class)->assessExtraction($row);
        $extractor->run($row);
        $this->assertSame($original->id, $row->subjects()->sole()->id);
        $this->assertSame($assessment->id, app(Assessor::class)->assessExtraction($row)->id);
        $again = Extractor::retry($row);
        $extractor->run($again);
        $this->assertNotSame($row->id, $again->id);
        $this->assertSame($original->effectiveContext(), $again->subjects()->sole()->effectiveContext());
        $this->assertDatabaseCount('pii_overrides', 1);
    }

    public function test_offline_detectors_record_occurrences_and_coverage_without_public_writes(): void
    {
        $this->app->bind(AiProvider::class, fn() => throw new \LogicException('offline'));
        $this->file('blank.pdf', null);
        $this->file('empty.docx', 'invalid zip');
        $this->file('message.eml', "From: person@example.com\r\nSubject: letter\r\n\r\nbody");
        $body = $this->file('codes.txt', 'Õ 49403136515 ja 49403136515');
        $revision = app(Revisions::class)->current($this->doc);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $this->assertContains('needs_ocr', $content->coverage);
        $this->assertContains('failed', $content->coverage);
        $this->artisan('pii:detect', ['document' => $this->doc->id, '--detector' => 'personal-code'])->assertSuccessful();
        $this->artisan('pii:detect', ['document' => $this->doc->id, '--detector' => 'contacts'])->assertSuccessful();
        $this->assertDatabaseCount('pii_extractions', 0);
        $hits = DB::table('pii_findings')->where('file_id', $body->id)->orderBy('offset')->pluck('offset')->all();
        $this->assertSame([2, 17], $hits);
        $offline = ['personal-code', 'contacts'];
        $this->artisan('pii:ground', ['document' => $this->doc->id, '--detector' => implode(',', $offline)])->assertSuccessful();
        $row = PiiExtraction::sole();
        $this->assertTrue($row->hasPartialEvidence());
        $this->assertSame(2, $row->subjects()->count());
        $this->artisan('pii:assess', ['document' => $this->doc->id, '--extraction' => $row->id])->assertSuccessful();
        $this->assertDatabaseCount('pii_assessments', 1);
        $this->assertNull($this->doc->fresh()->redacted_at);
        $this->assertSame($row->id, app(GroundFindings::class)->handle($content, app(RunDetectors::class)->latest($content, $offline))->id);
    }

    public function test_default_detection_and_grounding_ignore_contacts_and_codes_omitted_by_the_model(): void
    {
        $this->file('letter.txt', 'Mari Maasikas 49403136515 person@example.org');
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()->andReturn([
            'data' => ['subjects' => [['name' => 'Mari Maasikas']]], 'input_tokens' => 3, 'output_tokens' => 2, 'model' => 'fake',
        ]);
        $args = ['document' => $this->doc->id];
        $this->artisan('pii:detect', $args)->assertSuccessful();
        $this->assertSame(['llm'], DB::table('pii_detector_runs')->pluck('detector')->all());
        $this->assertSame(['Mari Maasikas'], DB::table('pii_findings')->pluck('evidence')->all());

        // Even when diagnostic results exist, default grounding must use just the model.
        $this->artisan('pii:detect', $args + ['--detector' => 'personal-code,contacts'])->assertSuccessful();
        $this->artisan('pii:ground', $args)->assertSuccessful();
        $full = PiiExtraction::sole();
        $this->assertTrue((bool)$full->full_run);
        $this->assertFalse($full->hasPartialEvidence());
        $this->assertSame(['llm'], array_keys($full->detector_ids));
        $subject = $full->subjects()->sole();
        $this->assertSame('Mari Maasikas', $subject->name);
        $this->assertNull($subject->personal_code);
        $this->assertSame([], $subject->identifiers);

        $this->artisan('pii:ground', $args + ['--detector' => implode(',', RunDetectors::ALL)])->assertSuccessful();
        $mixed = PiiExtraction::where('id', '!=', $full->id)->sole();
        $this->assertSame(3, $mixed->subjects()->count());
        $this->assertFalse((bool)$mixed->full_run);
        $this->assertContains('limited_detectors', $mixed->review_reasons);
        $this->assertSame($full->id, Assessor::latestUsableExtraction($this->doc)->id);
    }

    public function test_private_subsets_neither_block_full_work_nor_hide_an_existing_full_assessment(): void
    {
        Queue::fake();
        $this->file('codes.txt', 'Õ 49403136515');
        \App\Models\DocumentRemoteState::reconcile();
        \App\Models\DocumentRemoteState::where('document_id', $this->doc->id)->update(['personal_data_restriction' => true]);
        $revision = app(Revisions::class)->current($this->doc);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $detectors = app(RunDetectors::class);
        $ground = app(GroundFindings::class);
        $subset = $ground->handle($content, $detectors->handle($content, ['personal-code']));
        $this->assertTrue($subset->hasPartialEvidence());
        $this->assertSame(1, Extractor::selectionQuery()->count());
        $check = app(\App\Lib\Compliance\TakedownPiiCheck::class);
        $this->assertTrue($check->needed($this->doc));
        $full = $check->queue($this->doc);
        $this->assertNotNull($full);
        $this->assertFalse($check->needed($this->doc));
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()->andReturn([
            'data' => ['subjects' => []], 'input_tokens' => 3, 'output_tokens' => 2, 'model' => 'fake',
        ]);
        app(Extractor::class)->run($full);
        $this->assertFalse($full->refresh()->hasPartialEvidence());
        $assessment = app(Assessor::class)->assessExtraction($full);
        $laterSubset = $ground->handle($content, $detectors->handle($content, ['contacts']));
        app(Assessor::class)->assessExtraction($laterSubset);
        $this->assertSame($assessment->id, Assessor::currentAssessment($this->doc)->id);
        $this->assertSame(0, Extractor::selectionQuery()->count());
        $this->assertFalse($check->needed($this->doc));
        config(['pii.model' => 'model-changed']);
        $this->assertNotSame($assessment->id, Assessor::currentAssessment($this->doc)?->id);
        $this->assertSame(1, Extractor::selectionQuery()->count());
        $this->assertTrue($check->needed($this->doc));
    }

    public function test_scheduler_skips_superseded_manual_and_closed_publication_requests(): void
    {
        Queue::fake();
        $revision = app(Revisions::class)->current($this->doc);
        foreach (['manual', 'declined', 'reverted', 'superseded', 'requested'] as $outcome) {
            $decision = \App\Models\DocumentDecision::create([
                'document_id' => $this->doc->id, 'revision_id' => $revision->id,
                'actor' => 'admin', 'authority' => 'human', 'decision' => 'redact', 'reason' => 'reason',
                'outcome' => $outcome === 'superseded' ? 'requested' : $outcome,
                'superseded_at' => $outcome === 'superseded' ? now() : null,
            ]);
            $redaction = $this->doc->piiRedactions()->create([
                'revision_id' => $revision->id, 'decision_id' => $decision->id,
                'applied_by' => 'admin', 'plan' => [], 'updated_at' => now()->subHours(2),
            ]);
        }
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertPushed(\App\Jobs\RedactDocument::class, 1);
        Queue::assertPushed(\App\Jobs\RedactDocument::class, fn($job) => $job->redactionId === $redaction->id);
    }

    public function test_same_second_overrides_invalidate_cached_assessment_once(): void
    {
        Queue::fake();
        $this->freezeTime();
        $this->file('codes.txt', '49403136515');
        $revision = app(Revisions::class)->current($this->doc);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $run = app(RunDetectors::class)->handle($content, ['personal-code']);
        $row = app(GroundFindings::class)->handle($content, $run);
        $assessment = app(Assessor::class)->assessExtraction($row);
        $row->subjects()->sole()->update(['context_override' => Contexts::PUBLIC_OFFICIAL_WORK_MATTER, 'overridden_at' => now()]);
        $this->assertNull(Assessor::currentAssessment($this->doc));
        $this->artisan('pii:enqueue')->assertSuccessful();
        $job = Queue::pushed(AssessDocumentPii::class)->sole();
        $job->handle(app(Assessor::class));
        app(UniqueLock::class)->release($job);
        $this->assertNotSame($assessment->id, Assessor::currentAssessment($this->doc)->id);
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertPushed(AssessDocumentPii::class, 1);
    }

    public function test_busy_recheck_defers_assessment_until_the_scheduler_can_requeue_it(): void
    {
        Queue::fake();
        $this->file('codes.txt', '49403136515');
        $revision = app(Revisions::class)->current($this->doc);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $runs = app(RunDetectors::class)->handle($content, ['personal-code']);
        $row = app(GroundFindings::class)->handle($content, $runs);
        $lock = \Illuminate\Support\Facades\Cache::lock("document-processing:{$this->doc->id}", 60);
        $this->assertTrue($lock->get());
        try {
            (new AssessDocumentPii($this->doc->id, $row->id))->handle(app(Assessor::class));
            $this->assertDatabaseCount('pii_assessments', 0);
            $this->assertDatabaseCount('pipeline_tasks', 0);
        } finally {
            $lock->release();
        }
        $this->artisan('pii:enqueue')->assertSuccessful();
        $job = Queue::pushed(AssessDocumentPii::class)->sole();
        $this->assertSame($row->id, $job->extractionId);
        $job->handle(app(Assessor::class));
        $this->assertSame($row->id, Assessor::currentAssessment($this->doc)->extraction_id);
    }

    public function test_replacing_evidence_requires_a_new_override_and_keeps_historical_assessment_private(): void
    {
        $file = $this->file('old.txt', '49403136515');
        $revision = app(Revisions::class)->current($this->doc);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $runs = app(RunDetectors::class)->handle($content, ['personal-code']);
        $old = app(GroundFindings::class)->handle($content, $runs);
        $old->subjects()->sole()->update(['context_override' => Contexts::PUBLIC_OFFICIAL_WORK_MATTER, 'overridden_at' => now()]);
        $file->update(['contents' => '37605030299']);
        $next = app(Revisions::class)->current($this->doc);
        $nextContent = app(BuildDocumentContent::class)->handle($next);
        $runs = app(RunDetectors::class)->handle($nextContent, ['personal-code']);
        $new = app(GroundFindings::class)->handle($nextContent, $runs);
        $this->assertContains('unmatched_override', $new->review_reasons);
        $this->assertNull($new->subjects()->sole()->context_override);
        $this->artisan('pii:assess', ['document' => $this->doc->id, '--revision' => $next->id, '--extraction' => $old->id])->assertFailed();
        $this->artisan('pii:assess', ['document' => $this->doc->id, '--extraction' => $old->id])->assertSuccessful();
        $this->assertSame($old->id, $this->doc->piiAssessments()->sole()->extraction_id);
        $this->assertNull(Assessor::currentAssessment($this->doc));
        (new AssessDocumentPii($this->doc->id, $old->id))->handle(app(Assessor::class));
        $this->assertNotNull($old->fresh()->superseded_at);
        $this->assertSame($new->id, Assessor::latestUsableExtraction($this->doc)->id);
    }

    public function test_ambiguous_names_retain_distinct_evidence_and_trigger_review(): void
    {
        $this->file('two.txt', 'Mari Maasikas 49403136515, Mari Maasikas 37605030299');
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()->andReturn([
            'data' => ['subjects' => [
                ['name' => 'Mari Maasikas', 'personal_code' => '49403136515'],
                ['name' => 'Mari Maasikas', 'personal_code' => '37605030299'],
            ]], 'input_tokens' => 3, 'output_tokens' => 2, 'model' => 'fake',
        ]);
        $row = Extractor::request($this->doc, 'worker');
        app(Extractor::class)->run($row);
        $this->assertContains('ambiguous_identity', $row->refresh()->review_reasons);
        $this->assertTrue($row->hasPartialEvidence());
        $this->assertSame(2, $row->subjects()->count());
        foreach ($row->subjects as $subject) {
            $this->assertSame([['run' => $row->detector_ids['llm'], 'chunk' => 0]], $subject->provenance);
        }
    }

    public function test_billed_invalid_model_response_counts_towards_cap_without_offline_fallback(): void
    {
        $this->file('codes.txt', '49403136515');
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()
            ->andThrow(new \App\Lib\LLM\InvalidModelResponse(200, 30));
        $row = Extractor::request($this->doc, 'worker');
        app(Extractor::class)->run($row);
        $this->assertSame(230, Extractor::tokensUsedToday());
        $this->assertDatabaseHas('pii_model_requests', ['status' => 'failed', 'input_tokens' => 200, 'output_tokens' => 30]);
        $this->assertSame(['llm'], DB::table('pii_detector_runs')->pluck('detector')->all());
        $this->assertDatabaseCount('pii_findings', 0);
        $this->assertSame('pending', $row->refresh()->status);
    }

    public function test_split_markup_signature_and_office_comments_are_searchable_in_the_same_inventory(): void
    {
        $file = $this->file('office.docx', 'converted');
        $file->update(['html' => '<p>Mari Maa<b>si</b>kas</p>']);
        $signature = $file->signatures()->create(['name' => 'Jaan Kask', 'pno' => '37605030299', 'signing_time' => now()]);
        $path = tempnam(sys_get_temp_dir(), 'detector');
        try {
            $zip = new \ZipArchive();
            $zip->open($path, \ZipArchive::OVERWRITE);
            $zip->addFromString('word/comments.xml', '<w:p><w:t>mail@example.org</w:t></w:p>');
            $zip->addFromString('docProps/core.xml', '<dc:creator>Jaan Kask</dc:creator>');
            $zip->close();
            Storage::disk('r2')->put($file->location, file_get_contents($path));
        } finally {
            unlink($path);
        }
        $revision = app(Revisions::class)->current($this->doc);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $this->assertSame($file->id, $content->sources["signature:$signature->id"]['file_id']);
        $this->assertStringContainsString('Mari Maasikas', $content->surfaces["html:$file->id"]);
        $this->assertStringContainsString('Jaan Kask', $content->surfaces["extra:$file->id"]);
        $this->assertStringContainsString('mail@example.org', implode('', (new PromptBuilder($content))->chunks()));
        app(RunDetectors::class)->handle($content, ['contacts', 'personal-code']);
        $this->assertDatabaseHas('pii_findings', ['source' => "extra:$file->id", 'evidence' => 'mail@example.org']);
        $this->assertDatabaseHas('pii_findings', ['file_id' => $file->id, 'source' => "signature:$signature->id", 'evidence' => '37605030299']);
    }

    public function test_private_reparse_invalidates_pending_work_and_preserves_old_findings(): void
    {
        $file = $this->file('codes.txt', 'Õ 4940313 6515');
        Storage::disk('r2')->put($file->location, 'Uus 37605030299');
        $revision = app(Revisions::class)->current($this->doc);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $runs = app(RunDetectors::class)->handle($content, ['personal-code']);
        $old = app(GroundFindings::class)->handle($content, $runs);
        $subject = $old->subjects()->sole();
        $this->assertSame('49403136515', $subject->personal_code);
        $this->assertSame(['4940313 6515'], $subject->verifiedForms());
        $queued = Extractor::request($this->doc, 'worker');
        app(\App\Application\Parsing\ParseFile::class)->run($revision, $file->id);
        $this->assertNull(Assessor::latestUsableExtraction($this->doc));
        app(Extractor::class)->run($queued);
        $this->assertNotNull($queued->fresh()->superseded_at);
        $this->assertNotNull($subject->fresh());
        $this->assertSame('Õ 4940313 6515', $file->fresh()->contents);
        $this->assertDatabaseCount('pii_model_requests', 0);
    }
}
