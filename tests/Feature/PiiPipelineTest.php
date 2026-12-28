<?php

namespace Tests\Feature;

use App\Application\Documents\Revisions;
use App\Application\Redaction\BuildRedactionPlan;
use App\Jobs\AssessDocumentPii;
use App\Jobs\ExtractDocumentPii;
use App\Lib\LLM\AiProvider;
use App\Lib\Parser\DoclingParser;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Contexts;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\Flags;
use App\Lib\Pii\PdfRedactor;
use App\Lib\Pii\PromptBuilder;
use App\Lib\Pii\RedactionPlanner;
use App\Lib\Pii\Redactor;
use App\Lib\Pii\Schema;
use App\Models\Document;
use App\Models\DocumentRemoteState;
use App\Models\File;
use App\Models\Organisation;
use App\Models\PiiAssessment;
use App\Models\PiiExtraction;
use App\Models\PiiRedaction;
use App\Models\Signature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PiiPipelineTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organisation::create(['name' => 'Transpordiamet', 'slug' => 'ta', 'registry_base_uri' => 'https://adr.rik.ee/ta/', 'fetcher_type' => 'delta-adr']);
        Storage::fake('r2');
        Storage::fake('r2_private');
    }

    /** A document with one PDF whose text names a private person and an official. */
    private function document(): Document
    {
        $doc = Document::create([
            'organisation_id' => $this->org->id,
            'url' => 'https://adr.rik.ee/ta/dokument/1',
            'original_id' => '1',
            'title' => 'Vastus M. M. pöördumisele',
            'reference' => '1-2/3',
            'registration_date' => '2025-05-05',
            'type' => 'Väljaminev kiri',
            'restriction' => 'Avalik',
            'to' => 'M. M.',
            'responsible' => 'Ants Ametnik',
        ]);
        Storage::disk('r2')->put('abc/vastus.pdf', '%PDF-1.4 fake');
        $file = File::create([
            'document_id' => $doc->id,
            'name' => 'Vastus_M.Maasikas.pdf',
            'location' => 'abc/vastus.pdf',
            'contents' => "Austatud Mari Maasikas\n\nTeie 01.05.2025 pöördumine (isikukood 49403136515) on läbi vaadatud. Elate aadressil Pihlaka tn 3, Tammsaare küla. Vt ka Mari Maasikase varasem kiri ja Tammsaare muuseum.\n\nLugupidamisega\nAnts Ametnik\nants.ametnik@transpordiamet.ee\ninfo@example.test\nTeine isik 37605030299 mainitud.",
            'html' => '<p>Austatud <b>Mari</b> Maasikas</p><p>isikukood 49403136515</p><p>Ants Ametnik</p><p>37605030299</p>',
            'parsed_with' => \App\Lib\Parser\PdfParser::class,
        ]);
        Signature::create(['file_id' => $file->id, 'name' => 'Ants Ametnik', 'pno' => '37605030299', 'signing_time' => now()]);
        DocumentRemoteState::reconcile();
        DocumentRemoteState::where('document_id', $doc->id)->update(['personal_data_restriction' => true, 'remote_status' => 'restricted']);
        $doc->ftsIndexSingle();
        return $doc->fresh();
    }

    private function fakeAi(array $response): void
    {
        $this->app->bind(AiProvider::class, fn() => new class($response) implements AiProvider {
            public array $calls = [];

            public function __construct(private array $response)
            {
            }

            public function getJson(string $systemPrompt, string $userPrompt, array $jsonSchema): array
            {
                return $this->response;
            }

            public function getJsonWithUsage(string $systemPrompt, string $userPrompt, array $jsonSchema): array
            {
                $this->calls[] = $userPrompt;
                return ['data' => $this->response, 'input_tokens' => 1000, 'output_tokens' => 100, 'model' => 'fake'];
            }
        });
    }

    private function modelResponse(): array
    {
        return [
            'subjects' => [
                [
                    'name' => 'Mari Maasikas', 'personal_code' => '4940313 6515',
                    'surface_forms' => ['Mari Maasikas', 'M. M.', 'M.Maasikas', 'Maasikale'],
                    'linked_metadata_initials' => 'M. M.',
                    'context' => Contexts::PRIVATE_PERSON_APPLICANT, 'role' => 'ADDRESSEE', 'organisation' => null,
                    'identifiers' => [
                        ['type' => 'POSTAL_ADDRESS', 'value' => 'Pihlaka tn 3, Tammsaare küla', 'nature' => 'PRIVATE'],
                        ['type' => 'PHONE', 'value' => '+372 5555 5555', 'nature' => 'PRIVATE'],
                    ],
                    'subject_flags' => [Flags::HOME_LOCATION_DETAIL],
                    'evidence' => 'Austatud Mari Maasikas', 'confidence' => 'HIGH',
                ],
                [
                    'name' => 'Ants Ametnik', 'personal_code' => null,
                    'surface_forms' => ['Ants Ametnik', 'ants.ametnik'],
                    'linked_metadata_initials' => null,
                    'context' => Contexts::PUBLIC_OFFICIAL_WORK_MATTER, 'role' => 'SIGNATORY', 'organisation' => 'Transpordiamet',
                    'identifiers' => [['type' => 'EMAIL', 'value' => 'ants.ametnik@transpordiamet.ee', 'nature' => 'WORK']],
                    'subject_flags' => [], 'evidence' => 'Lugupidamisega Ants Ametnik', 'confidence' => 'HIGH',
                ],
                [
                    'name' => 'Väljamõeldud Isik', 'personal_code' => null,
                    'surface_forms' => ['Väljamõeldud Isik'], 'linked_metadata_initials' => null,
                    'context' => Contexts::PRIVATE_PERSON_THIRD_PARTY, 'role' => 'MENTIONED', 'organisation' => null,
                    'identifiers' => [], 'subject_flags' => [], 'evidence' => 'x', 'confidence' => 'LOW',
                ],
            ],
            'legal_entities' => [['name' => 'Transpordiamet', 'registry_code' => '70001490', 'kind' => 'PUBLIC_BODY']],
            'document' => [
                'matter' => 'INFORMATION_REQUEST', 'summary' => 'Vastus eraisiku pöördumisele.', 'flags' => [Flags::CONFLICT_OR_DISPUTE],
                'restriction_stamp_holder' => null, 'restriction_stamp_basis' => null,
                'public_interest' => 'MEDIUM', 'public_interest_reason' => 'Rutiinne kirjavahetus.',
            ],
        ];
    }

    public function test_worker_grounds_only_model_subjects_and_never_touches_visibility(): void
    {
        Queue::fake();
        $doc = $this->document();
        $this->fakeAi($this->modelResponse());

        $this->assertSame(1, Extractor::selectionQuery()->count());
        $row = Extractor::request($doc, PiiExtraction::REQUESTED_BY_WORKER);
        (new ExtractDocumentPii($row->id))->handle(app(Extractor::class));

        $row->refresh();
        $this->assertSame(PiiExtraction::STATUS_DONE, $row->status);
        $this->assertSame(Extractor::PROMPT_VERSION, $row->prompt_version);
        $this->assertSame(['llm'], array_keys($row->detector_ids));
        $this->assertTrue((bool)$row->full_run);
        $this->assertSame(1100, $row->input_tokens + $row->output_tokens);
        $this->assertSame('INFORMATION_REQUEST', $row->matter);
        $this->assertSame(0, Extractor::selectionQuery()->count(), 'extracted documents leave the selection');
        Queue::assertPushed(AssessDocumentPii::class);

        $subjects = $row->subjects()->orderBy('id')->get();
        $this->assertEqualsCanonicalizing(['Mari Maasikas', 'Ants Ametnik'], $subjects->pluck('name')->all());
        $this->assertNotContains('37605030299', $subjects->pluck('personal_code')->all());
        $this->assertNotContains('info@example.test', $subjects->pluck('identifiers')->collapse()->pluck('value')->all());

        $mari = $subjects->firstWhere('name', 'Mari Maasikas');
        $this->assertSame(Contexts::PRIVATE_PERSON_APPLICANT, $mari->context);
        $this->assertSame('49403136515', $mari->personal_code, 'code normalised');
        $this->assertEqualsCanonicalizing(['Mari Maasikas', 'M. M.', 'M.Maasikas', '49403136515'], $mari->verifiedForms());
        $this->assertSame(['Maasikale'], $mari->unverified_forms);
        $ids = collect($mari->identifiers);
        $this->assertTrue($ids->firstWhere('type', 'POSTAL_ADDRESS')['verified']);
        $this->assertFalse($ids->firstWhere('type', 'PHONE')['verified']);

        $this->assertCount(1, $row->raw_response['dropped_subjects']);
        $this->assertTrue($doc->fresh()->visible, 'extraction never changes visibility');
    }

    public function test_extraction_prompt_covers_the_current_classification_schema_on_every_chunk(): void
    {
        $prompt = PromptBuilder::systemPrompt();
        $this->assertStringStartsWith($prompt, PromptBuilder::systemPrompt(true));
        foreach ([...Schema::MATTERS, ...Contexts::ALL, ...Schema::ROLES, ...Schema::IDENTIFIER_TYPES, ...Flags::MODEL_FLAGS] as $choice) {
            $this->assertMatchesRegularExpression('/\b'.$choice.'\b/', $prompt, "Missing guidance for $choice");
        }
    }

    public function test_worker_preserves_distinct_inflected_forms_and_email_only_work_contacts(): void
    {
        Queue::fake();
        $doc = $this->document();
        $file = $doc->files()->sole();
        $file->update(['contents' => $file->contents."\nM. Maasika vaie. M. Maasikas palub vastust.\n"
            .'Koopia: info@example.test, ametnik.nimi@vald.example.test, kantselei@example.test']);
        $response = $this->modelResponse();
        $response['subjects'][0]['surface_forms'][] = 'M. Maasikas';
        $response['subjects'][0]['surface_forms'][] = 'M. Maasika';
        $response['subjects'][] = [
            'name' => null, 'personal_code' => null, 'surface_forms' => ['ametnik.nimi'],
            'linked_metadata_initials' => null, 'context' => Contexts::PUBLIC_OFFICIAL_WORK_MATTER,
            'role' => 'ADDRESSEE', 'organisation' => 'Vallavalitsus',
            'identifiers' => [['type' => 'EMAIL', 'value' => 'ametnik.nimi@vald.example.test', 'nature' => 'WORK']],
            'subject_flags' => [], 'evidence' => 'ametnik.nimi@vald.example.test', 'confidence' => 'MEDIUM',
        ];
        $this->mock(AiProvider::class)->shouldReceive('getJsonWithUsage')->once()
            ->with(PromptBuilder::systemPrompt(), \Mockery::on(fn($text) => str_contains($text, 'M. Maasika vaie')
                && str_contains($text, 'ametnik.nimi@vald.example.test')), \Mockery::type('array'))
            ->andReturn(['data' => $response, 'input_tokens' => 1000, 'output_tokens' => 100, 'model' => 'fake']);
        $row = Extractor::request($doc, PiiExtraction::REQUESTED_BY_WORKER);
        app(Extractor::class)->run($row);

        $contact = $row->subjects()->whereNull('name')->sole();
        $this->assertSame(['ametnik.nimi@vald.example.test'], array_column($contact->identifiers, 'value'));
        $this->assertTrue($contact->identifiers[0]['verified']);
        $assessment = app(Assessor::class)->assess($doc);
        $plan = (new RedactionPlanner())->plan($doc->fresh(), $assessment, $row->subjects()->get());
        $surfaces = array_column($plan['replacements'], 'surface');
        $this->assertContains('M. Maasikas', $surfaces);
        $this->assertContains('M. Maasika', $surfaces);
        $this->assertNotContains('ametnik.nimi@vald.example.test', $surfaces);
        $this->assertNotContains('ametnik.nimi', $surfaces);
    }

    public function test_preview_covers_an_omitted_abbreviation_only_for_the_same_verified_private_name(): void
    {
        Queue::fake();
        $doc = $this->document();
        $file = $doc->files()->sole();
        $file->update(['contents' => 'Mari Kuke kiri. Mari Kukk palub vastust. M. Kukk esitas vaide. M. Kuke soov. M. Kukesaar jääb.']);
        $response = $this->modelResponse();
        $response['subjects'][0]['name'] = 'Mari Kukk';
        $response['subjects'][0]['surface_forms'] = ['Mari Kukk', 'Mari Kuke', 'M. Kukk'];
        $this->fakeAi($response);
        $row = Extractor::request($doc, PiiExtraction::REQUESTED_BY_WORKER);
        app(Extractor::class)->run($row);
        $assessment = app(Assessor::class)->assess($doc);
        $revision = app(Revisions::class)->current($doc);
        $plan = app(BuildRedactionPlan::class)->run($revision, $assessment);
        $person = $row->subjects()->where('name', 'Mari Kukk')->sole();
        $this->assertNotContains('M. Kuke', $person->verifiedForms());
        $additional = collect($plan['replacements'])->sole('kind', 'exact_name');
        $this->assertSame($person->id, $additional['subject_id']);
        $this->assertSame('M. Kuke', $additional['surface']);
        $this->assertSame(1, $plan['files'][$file->id]['expected']['M. Kuke']);
        $this->assertSame('M. K. kiri. M. K. palub vastust. M. K. esitas vaide. M. K. soov. M. Kukesaar jääb.',
            RedactionPlanner::replaceAll($file->contents, $plan['replacements']));

        $previous = new PiiRedaction(['plan' => ['replacements' => [
            ['surface' => 'M. Kuke', 'kind' => 'name', 'replacement' => 'X'],
        ]]]);
        $continued = (new RedactionPlanner())->supersede($plan, $previous);
        $this->assertSame('M. K.', RedactionPlanner::replaceAll('M. Kukele', $continued['replacements']));
    }

    private function authorized(Document $doc, array $plan): PiiRedaction
    {
        $item = app(\App\Lib\Compliance\ReviewQueue::class)->flag($doc, null, 'letter', 1);
        $revision = app(\App\Application\Documents\Revisions::class)->current($doc);
        $bound = app(\App\Application\Redaction\BuildRedactionPlan::class)->run($revision,
            $plan['assessment_id'] ? PiiAssessment::findOrFail($plan['assessment_id']) : null,
            $plan['assessment_id'] ? [] : array_column($plan['replacements'], 'surface'));
        $decision = app(\App\Application\Decisions\RecordDecision::class)->run($revision, $item, 'redact', 'admin', 'review', 'human', $bound);
        return PiiRedaction::create(['document_id' => $doc->id, 'applied_by' => 'admin', 'plan' => $bound,
            'assessment_id' => $bound['assessment_id'], 'revision_id' => $revision->id, 'decision_id' => $decision->id]);
    }

    public function test_assessment_planning_redaction_and_revert(): void
    {
        Queue::fake();
        $doc = $this->document();
        $response = $this->modelResponse();
        $response['subjects'][1]['context'] = Contexts::UNKNOWN;
        $response['subjects'][1]['personal_code'] = '37605030299';
        $this->fakeAi($response);
        $row = Extractor::request($doc, PiiExtraction::REQUESTED_BY_ADMIN);
        app(Extractor::class)->run($row);

        // Assessment: private person with re-id flag but sensitivity is only doc-level CONFLICT → HIGH (reid + sensitive)
        $assessment = (new Assessor())->assess($doc);
        $this->assertSame(PiiAssessment::BAND_HIGH, $assessment->band);
        $this->assertSame($assessment->id, (new Assessor())->assess($doc)->id, 'idempotent');

        // An admin confirms the model's unclassified signatory is an official.
        $official = $row->subjects()->where('personal_code', '37605030299')->sole();
        $official->forceFill(['context_override' => Contexts::PUBLIC_OFFICIAL_WORK_MATTER, 'overridden_at' => now()->addSecond()])->save();
        $assessment2 = (new Assessor())->assess($doc);
        $this->assertNotSame($assessment->id, $assessment2->id);
        $this->assertTrue($doc->fresh()->visible);

        // Plan
        $subjects = $row->subjects()->get();
        $plan = (new RedactionPlanner())->plan($doc->fresh(), $assessment2, $subjects);
        $surfaces = array_column($plan['replacements'], 'surface');
        $this->assertContains('Mari Maasikas', $surfaces);
        $this->assertContains('49403136515', $surfaces);
        $this->assertContains('Pihlaka tn 3, Tammsaare küla', $surfaces);
        $this->assertNotContains('Ants Ametnik', $surfaces, 'official kept');
        $this->assertNotContains('37605030299', $surfaces, 'overridden to official: code kept');
        $this->assertSame('M. M.', collect($plan['replacements'])->firstWhere('surface', 'Mari Maasikas')['replacement']);
        $fileId = (string)$doc->files->first()->id;
        $this->assertSame(RedactionPlanner::ACTION_REDACT_PDF, $plan['files'][$fileId]['action']);

        // Redact (text + files) with a fake PDF tool
        $this->app->bind(PdfRedactor::class, fn() => new class implements PdfRedactor {
            public function redact(string $inputPath, string $outputPath, array $forms): array
            {
                file_put_contents($outputPath, '%PDF redacted');
                return ['hits' => ['Mari Maasikas' => 2] + array_fill_keys(array_column($forms, 'surface'), 1), 'pages' => 1, 'evidence' => [['regions' => []]]];
            }

            public function verify(string $path, array $forms, array $evidence): void
            {
                if (!str_starts_with(file_get_contents($path), '%PDF') || count($evidence) !== 1) {
                    throw new \RuntimeException('Invalid fake PDF');
                }
            }

            public function convertToPdf(string $inputPath, string $outputDir): string
            {
                throw new \RuntimeException('not needed');
            }

            public function convertTo(string $inputPath, string $outputDir, string $format): string
            {
                throw new \RuntimeException('not needed');
            }
        });
        $redaction = $this->authorized($doc, $plan);
        (new \App\Jobs\RedactDocument($redaction->id))->handle(app(Redactor::class));

        $redaction->refresh();
        $this->assertSame(PiiRedaction::STATUS_APPLIED, $redaction->text_status, json_encode($redaction->log));
        $this->assertSame(PiiRedaction::STATUS_APPLIED, $redaction->files_status, json_encode($redaction->log));

        $fresh = $doc->fresh();
        $file = $fresh->files->first();
        $this->assertStringNotContainsString('Mari Maasikas', $file->contents);
        $this->assertStringContainsString('Austatud M. M.', $file->contents);
        $this->assertStringContainsString('[isikukood eemaldatud]', $file->contents);
        $this->assertStringContainsString('Ants Ametnik', $file->contents, 'official kept');
        $this->assertStringContainsString('Tammsaare muuseum', $file->contents, 'boundary-safe: only the address form was removed, other text stays');
        $this->assertStringContainsString('Vt ka M. M. varasem kiri', $file->contents, 'unlisted inflected form of a full name is covered');
        $this->assertStringNotContainsString('Pihlaka tn 3', $file->contents);
        $this->assertSame('Vastus_M. M..pdf', $file->name);
        $this->assertStringNotContainsString('Maasikas', $file->html, 'html regenerated because <b> split the name');
        $this->assertNotNull($fresh->redacted_at);
        $this->assertNull($fresh->ai_summary);
        $this->assertTrue($fresh->visible, 'redaction never changes visibility');

        // originals moved, redacted copy served
        $this->assertTrue($file->original_withheld);
        $this->assertSame('abc/vastus.pdf', $file->original_private_location);
        Storage::disk('r2_private')->assertExists('abc/vastus.pdf');
        Storage::disk('r2')->assertMissing('abc/vastus.pdf');
        Storage::disk('r2')->assertExists($file->redacted_location);
        $this->assertStringContainsString($file->redacted_location, $file->url);

        // FTS no longer finds the name
        $hits = \DB::table('fts_documents')->whereFullText('fts_documents', '"Maasikas"')->count();
        $this->assertSame(0, $hits);

        // Revert
        app(Redactor::class)->revert($redaction, 'admin');
        $reverted = $doc->fresh();
        $rf = $reverted->files->first();
        $this->assertStringContainsString('Mari Maasikas', $rf->contents);
        $this->assertSame('Vastus_M.Maasikas.pdf', $rf->name);
        $this->assertFalse((bool)$rf->original_withheld);
        $this->assertNull($rf->redacted_location);
        Storage::disk('r2')->assertExists('abc/vastus.pdf');
        Storage::disk('r2_private')->assertMissing('abc/vastus.pdf');
        $this->assertNull($reverted->redacted_at);
        $this->assertNotNull($redaction->fresh()->reverted_at);
    }

    public function test_pdf_publication_requires_verified_output_and_all_expected_matches_per_file(): void
    {
        $doc = $this->document();
        $doc->files()->first()->update(['contents' => 'Unrelated', 'html' => null, 'name' => 'other.pdf']);
        $cases = [
            'scan.pdf' => 'Mari Maasikas',
            'miss.pdf' => 'Mari Maasikas',
            'partial.pdf' => "Mari Maasikas\nMari Maasikas",
            'unverified.pdf' => 'Mari Maasikas',
            'html.pdf' => null,
            'Mari Maasikas.pdf' => null,
        ];
        $files = [];
        foreach ($cases as $name => $contents) {
            Storage::disk('r2')->put("abc/$name", $name);
            $files[$name] = $doc->files()->create([
                'name' => $name, 'location' => "abc/$name", 'contents' => $contents,
                'html' => $name === 'html.pdf' ? '<p>Mari <b>Maasikas</b></p>' : null,
                'parsed_with' => DoclingParser::OCR,
            ]);
        }

        $plan = (new RedactionPlanner())->planFromStrings($doc->fresh(), ['Mari Maasikas', 'Other file only']);
        foreach ($files as $file) {
            $this->assertSame(RedactionPlanner::ACTION_REDACT_PDF, $plan['files'][$file->id]['action']);
        }
        $this->assertSame(RedactionPlanner::ACTION_KEEP, $plan['files'][$doc->files()->first()->id]['action']);

        Process::fake(function ($process) {
            if ($process->command[2] === '--verify') {
                return Process::result(json_encode(['verified' => true, 'pages' => 1]));
            }
            $name = file_get_contents($process->command[2]);
            file_put_contents($process->command[3], '%PDF candidate ' . $name);
            return Process::result(json_encode([
                'verified' => $name !== 'unverified.pdf', 'pages' => 1, 'evidence' => [['regions' => []]],
                'hits' => ['Mari Maasikas' => in_array($name, ['scan.pdf', 'partial.pdf', 'unverified.pdf'], true) ? 1 : 0,
                    'Other file only' => 0],
            ]));
        });
        $row = $this->authorized($doc, $plan);
        (new \App\Jobs\RedactDocument($row->id))->handle(app(Redactor::class));
        $this->assertSame(PiiRedaction::STATUS_PARTIAL, $row->refresh()->files_status, json_encode($row->log));
        foreach ($files as $name => $file) {
            $file->refresh();
            Storage::disk('r2_private')->assertExists($file->location);
            Storage::disk('r2')->assertMissing($file->location);
            if (in_array($name, ['scan.pdf', 'Mari Maasikas.pdf'], true)) {
                $this->assertSame('%PDF candidate ' . $name, Storage::disk('r2')->get($file->redacted_location));
            } else {
                $this->assertNull($file->redacted_location);
                $this->assertNull($file->url);
            }
        }
        $this->assertCount(3, Storage::disk('r2')->allFiles(), 'Only two verified copies and the unrelated original');
    }

    public function test_incomplete_plan_cannot_modify_public_text(): void
    {
        $doc = $this->document();
        $row = $this->authorized($doc, (new RedactionPlanner())->planFromStrings($doc, ['Mari Maasikas']));
        $row->update(['plan' => array_replace($row->plan, ['files' => []])]);
        app(Redactor::class)->execute($row);
        $this->assertSame('failed', $row->fresh()->text_status);
        $this->assertStringContainsString('Mari Maasikas', $doc->fresh()->files->first()->contents);
    }

    public function test_enqueue_redispatches_stale_redactions_once(): void
    {
        Queue::fake();
        $doc = $this->document();
        $r = PiiRedaction::create(['document_id' => $doc->id, 'applied_by' => 'admin', 'plan' => ['replacements' => [], 'files' => []]]);
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertNotPushed(\App\Jobs\RedactDocument::class);

        PiiRedaction::where('id', $r->id)->update(['updated_at' => now()->subHours(2)]);
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertPushed(\App\Jobs\RedactDocument::class, 1);
        $this->assertSame('stale', $r->fresh()->log[0]['outcome']);

        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertPushed(\App\Jobs\RedactDocument::class, 1);
    }

    public function test_enqueue_respects_cap_and_admin_requests(): void
    {
        Queue::fake();
        $doc = $this->document();
        config(['pii.daily_token_cap' => 10]);
        PiiExtraction::create([
            'document_id' => $doc->id, 'model' => 'x', 'prompt_version' => 99, 'schema_version' => 1,
            'status' => PiiExtraction::STATUS_DONE, 'requested_by' => 'worker', 'input_tokens' => 20, 'output_tokens' => 0,
        ]);
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertNotPushed(ExtractDocumentPii::class);

        Extractor::request($doc, PiiExtraction::REQUESTED_BY_ADMIN);
        $this->artisan('pii:enqueue')->assertSuccessful();
        Queue::assertPushed(ExtractDocumentPii::class, 1);
    }
}
