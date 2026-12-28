<?php

namespace Tests\Feature;

use App\Jobs\ExtractDocumentPii;
use App\Jobs\RedactDocument;
use App\Jobs\RevertRedaction;
use App\Lib\Pii\Contexts;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\Rules;
use App\Lib\Pii\Schema;
use App\Models\Document;
use App\Models\File;
use App\Models\Organisation;
use App\Models\PiiAssessment;
use App\Models\PiiExtraction;
use App\Models\PiiRedaction;
use App\Models\PiiSubject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PiiAdminTest extends TestCase
{
    use RefreshDatabase;

    private Organisation $org;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2');
        Storage::fake('r2_private');
        $this->org = Organisation::create(['name' => 'SOM', 'slug' => 'som', 'registry_base_uri' => 'https://adr.rik.ee/som/', 'fetcher_type' => 'delta-adr']);
    }

    private function asAdmin(): static
    {
        return $this->actingAsRole('admin');
    }

    private function doc(): Document
    {
        $doc = Document::create([
            'organisation_id' => $this->org->id, 'url' => 'https://adr.rik.ee/som/dokument/1', 'original_id' => '1',
            'title' => 'Kiri Mari Maasikale', 'reference' => 'R', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik',
        ]);
        Storage::disk('r2')->put('x/kiri.pdf', '%PDF fixture');
        File::create(['document_id' => $doc->id, 'name' => 'kiri.pdf', 'location' => 'x/kiri.pdf', 'contents' => 'Tere Mari Maasikas, siin on pikem tekst mis ületab viiskümmend märki kindlasti.', 'parsed_with' => \App\Lib\Parser\PdfParser::class]);
        return $doc;
    }

    /** A done extraction with one private subject and its assessment. */
    private function assessed(Document $doc): PiiAssessment
    {
        $e = PiiExtraction::create([
            'document_id' => $doc->id, 'model' => 'fake', 'prompt_version' => Extractor::PROMPT_VERSION, 'schema_version' => Schema::VERSION,
            'status' => PiiExtraction::STATUS_DONE, 'flags' => [], 'matter' => 'OTHER', 'summary' => 's', 'raw_response' => [],
        ]);
        PiiSubject::create([
            'extraction_id' => $e->id, 'document_id' => $doc->id, 'name' => 'Mari Maasikas', 'context' => Contexts::PRIVATE_PERSON_APPLICANT,
            'surface_forms' => [['text' => 'Mari Maasikas', 'in' => ['body:1']], ['text' => 'Mari Maasikale', 'in' => ['title']]], 'identifiers' => [], 'subject_flags' => [],
        ]);
        return (new \App\Lib\Pii\Assessor())->assess($doc);
    }

    public function test_pages_require_admin(): void
    {
        $doc = $this->doc();
        $this->get(route('pii.index'))->assertForbidden();
        $this->get(route('pii.show', $doc))->assertForbidden();
        $this->post(route('pii.extract', $doc))->assertForbidden();
        $this->post(route('pii.hide', $doc))->assertForbidden();
    }

    public function test_review_list_ignores_diagnostics_and_obsolete_prompts(): void
    {
        $doc = $this->doc();
        $current = $this->assessed($doc);
        foreach ([
            ['full_run' => false, 'review_reasons' => ['limited_detectors']],
            ['prompt_version' => Extractor::PROMPT_VERSION - 1],
        ] as $changes) {
            $extraction = $current->extraction->replicate()->forceFill($changes);
            $extraction->save();
            $current->replicate()->forceFill([
                'extraction_id' => $extraction->id, 'band' => PiiAssessment::BAND_HIGH,
            ])->save();
        }

        $this->asAdmin()->get(route('pii.index', ['band' => 'WARN']))->assertOk()->assertSee($doc->title);
        $this->asAdmin()->get(route('pii.index', ['band' => 'HIGH']))->assertOk()->assertDontSee($doc->title);
        $current->extraction->update(['superseded_at' => now()]);
        $this->asAdmin()->get(route('pii.index'))->assertOk()->assertDontSee($doc->title);
    }

    public function test_index_and_show_render(): void
    {
        $doc = $this->doc();
        $a = $this->assessed($doc);
        $this->assertSame(PiiAssessment::BAND_WARN, $a->band);

        $this->asAdmin()->get(route('pii.index'))->assertOk()->assertSee('Kiri Mari Maasikale')->assertSee('Hoiatus');
        $this->asAdmin()->get(route('pii.index', ['group' => 1]))->assertOk()->assertSee('SOM');
        $this->asAdmin()->get(route('pii.index', ['band' => 'HIGH']))->assertOk()->assertDontSee('Kiri Mari Maasikale');
        // The PII detail now lives in the document page's admin panel.
        $this->asAdmin()->get(route('pii.show', $doc))->assertRedirect(route('document', ['document' => $doc->id]) . '#isikuandmed');
        $this->asAdmin()->get(route('document', $doc))->assertOk()
            ->assertSee('Mari Maasikas')
            ->assertSee('Redigeerimise plaan')
            ->assertSee('Rakenda redigeerimine')
            ->assertSee('M. M.');
    }

    public function test_busy_document_can_be_viewed_without_using_a_stale_plan_or_releasing_the_worker_lock(): void
    {
        $doc = $this->doc();
        $assessment = $this->assessed($doc);
        $lock = Cache::lock("document-processing:$doc->id", 60);
        $this->assertTrue($lock->get());
        try {
            $this->asAdmin()->get(route('document', $doc))->assertOk()
                ->assertSee('Dokumenti töödeldakse')->assertSee('kiri.pdf')
                ->assertDontSee('Rakenda redigeerimine')->assertDontSee('Hoiatus')
                ->assertDontSee(route('pii.acknowledge', $assessment));
            $this->assertFalse(Cache::lock("document-processing:$doc->id", 60)->get());
            $this->assertDatabaseCount('document_revisions', 1);
        } finally {
            $lock->release();
        }
        $this->get(route('document', $doc))->assertOk()
            ->assertDontSee('Dokumenti töödeldakse')->assertSee('Rakenda redigeerimine');
    }

    public function test_extract_button_queues_admin_request(): void
    {
        Queue::fake();
        $doc = $this->doc();
        $this->asAdmin()->post(route('pii.extract', $doc))->assertRedirect();
        Queue::assertPushed(ExtractDocumentPii::class);
        $row = PiiExtraction::first();
        $this->assertSame(PiiExtraction::REQUESTED_BY_ADMIN, $row->requested_by);
        $this->assertNotNull($row->queued_at);
        $this->assertTrue($doc->fresh()->visible);
    }

    public function test_override_reassesses_immediately(): void
    {
        $doc = $this->doc();
        $a = $this->assessed($doc);
        $s = PiiSubject::first();
        $this->asAdmin()->post(route('pii.override', $s), ['context_override' => Contexts::REPRESENTING_LEGAL_ENTITY])->assertRedirect();
        $latest = PiiAssessment::latest('id')->first();
        $this->assertNotSame($a->id, $latest->id);
        $this->assertSame(PiiAssessment::BAND_INFO, $latest->band);
        $this->assertSame(Rules::VERSION, $latest->rules_version);
    }

    public function test_context_correction_keeps_the_raw_answer_and_can_be_cleared_without_publishing(): void
    {
        Queue::fake();
        $doc = $this->doc();
        $a = $this->assessed($doc);
        $s = $a->extraction->subjects()->sole();
        $url = route('pii.override', $s);
        $fields = ['context_override' => Contexts::PUBLIC_FIGURE, 'override_note' => 'Komisjoni liige'];
        $this->post($url, $fields)->assertForbidden();
        $this->asAdmin()->post($url, $fields)->assertSessionHas('success');
        $this->assertSame(Contexts::PRIVATE_PERSON_APPLICANT, $s->refresh()->context);
        $this->assertSame(Contexts::PUBLIC_FIGURE, $s->effectiveContext());
        $this->assertDatabaseHas('pii_overrides', [
            'subject_id' => $s->id, 'actor' => 'user:'.auth()->id(),
            'context' => Contexts::PUBLIC_FIGURE, 'note' => 'Komisjoni liige',
        ]);
        $this->get(route('document', $doc))->assertOk()->assertSee('Komisjoni liige')->assertSee('Mudeli hinnang oli');
        $this->post($url, $fields)->assertSessionHas('success');
        $this->assertDatabaseCount('pii_overrides', 1);
        $this->assertDatabaseCount('pii_assessments', 2);
        $this->post($url, ['context_override' => $s->context])->assertSessionHas('success');
        $this->assertNull($s->refresh()->context_override);
        $this->assertDatabaseCount('pii_overrides', 2);
        $this->assertDatabaseHas('pii_overrides', ['subject_id' => $s->id, 'context' => null]);
        $this->assertSame($a->band, \App\Lib\Pii\Assessor::currentAssessment($doc)->band);
        $this->assertDatabaseCount('document_decisions', 0);
        $this->assertDatabaseCount('pii_redactions', 0);
        Queue::assertNothingPushed();
    }

    public function test_stale_or_busy_context_correction_leaves_history_alone(): void
    {
        $doc = $this->doc();
        $a = $this->assessed($doc);
        $s = $a->extraction->subjects()->sole();
        $url = route('pii.override', $s);
        $fields = ['context_override' => Contexts::PUBLIC_FIGURE];
        $lock = Cache::lock("document-processing:$doc->id", 60);
        $this->assertTrue($lock->get());
        try {
            $this->asAdmin()->post($url, $fields)->assertSessionHas('error');
        } finally {
            $lock->release();
        }
        $a->extraction->update(['superseded_at' => now()]);
        $this->post($url, $fields)->assertSessionHas('error');
        $this->assertNull($s->refresh()->context_override);
        $this->assertDatabaseCount('pii_overrides', 0);
        $this->assertDatabaseCount('pii_assessments', 1);
    }

    public function test_apply_plan_button_redacts_with_the_assessment_plan(): void
    {
        Queue::fake();
        $doc = $this->doc();
        $this->assessed($doc);

        // What the "Rakenda redigeerimine" form under the plan submits.
        $this->asAdmin()->from(route('document', $doc))
            ->post(route('document.decide', $doc), ['decision' => 'redact', 'reason' => 'Isikuandmete hinnangu plaan.'])
            ->assertRedirect(route('document', $doc))->assertSessionHas('success');

        $redaction = PiiRedaction::sole();
        $this->assertNotNull($redaction->assessment_id, 'plan comes from the assessment, not from strings');
        $this->assertContains('Mari Maasikas', array_column($redaction->plan['replacements'], 'surface'));
        $this->assertSame('redact', \App\Models\ReviewItem::where('document_id', $doc->id)->sole()->decision);
        Queue::assertPushed(RedactDocument::class, 1);
    }

    public function test_high_risk_batch_redacts_each_document_as_its_own_decision(): void
    {
        Queue::fake();
        $high = $this->doc();
        $this->assessed($high)->forceFill(['band' => PiiAssessment::BAND_HIGH])->save();
        $warn = Document::create(['organisation_id' => $this->org->id, 'url' => 'https://adr.rik.ee/som/dokument/2', 'original_id' => '2',
            'title' => 'Teine', 'reference' => 'R', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik']);
        $this->assessed($warn);
        $reviewed = Document::create(['organisation_id' => $this->org->id, 'url' => 'https://adr.rik.ee/som/dokument/3', 'original_id' => '3',
            'title' => 'Kolmas', 'reference' => 'R', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik']);
        File::create(['document_id' => $reviewed->id, 'name' => 'k.pdf', 'location' => 'x/k.pdf', 'contents' => 'Tere Mari Maasikas, siin on pikem tekst mis ületab viiskümmend märki kindlasti.']);
        $r = $this->assessed($reviewed);
        $r->forceFill(['band' => PiiAssessment::BAND_HIGH])->save();
        $r->review(PiiAssessment::REVIEW_ACKNOWLEDGED, 'admin');

        // Dry run by default: nothing written.
        $this->artisan('compliance:redact-high-risk')->assertSuccessful();
        $this->assertSame(0, PiiRedaction::count());
        $this->assertSame(0, \App\Models\ReviewItem::count());

        $this->artisan('compliance:redact-high-risk', ['--apply' => true, '--reference' => 'HIGH 10.10.2026'])->assertSuccessful();

        $redaction = PiiRedaction::sole();
        $this->assertSame($high->id, $redaction->document_id, 'only the unreviewed HIGH document');
        $this->assertSame('haldus:pakett', $redaction->applied_by);
        $item = \App\Models\ReviewItem::where('document_id', $high->id)->sole();
        $this->assertSame(['redact', 'Tuvastati ebaproportsionaalne risk eraelu puutumatusele.', 'HIGH 10.10.2026', 'haldus:pakett'],
            [$item->decision, $item->decision_reason, $item->decision_reference, $item->decided_by]);
        Queue::assertPushed(RedactDocument::class, 1);

        // A second run skips it: the redaction is already in effect.
        $this->artisan('compliance:redact-high-risk', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, PiiRedaction::count());
    }

    public function test_batch_can_target_warn_and_both_bands(): void
    {
        Queue::fake();
        $warn = $this->doc();
        $this->assertSame(PiiAssessment::BAND_WARN, $this->assessed($warn)->band);
        $high = Document::create(['organisation_id' => $this->org->id, 'url' => 'https://adr.rik.ee/som/dokument/2', 'original_id' => '2',
            'title' => 'Teine', 'reference' => 'R', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik']);
        Storage::disk('r2')->put('x/k.pdf', '%PDF fixture');
        File::create(['document_id' => $high->id, 'name' => 'k.pdf', 'location' => 'x/k.pdf', 'contents' => 'Tere Mari Maasikas, siin on pikem tekst mis ületab viiskümmend märki kindlasti.']);
        $this->assessed($high)->forceFill(['band' => PiiAssessment::BAND_HIGH])->save();

        $this->artisan('compliance:redact-high-risk', ['--band' => ['bogus']])->assertFailed();

        $this->artisan('compliance:redact-high-risk', ['--apply' => true, '--band' => ['warn']])->assertSuccessful();
        $this->assertSame([$warn->id], PiiRedaction::pluck('document_id')->all(), 'WARN only');

        $this->artisan('compliance:redact-high-risk', ['--apply' => true, '--band' => ['HIGH', 'WARN']])->assertSuccessful();
        $this->assertEqualsCanonicalizing([$warn->id, $high->id], PiiRedaction::pluck('document_id')->all(), 'both; WARN not redacted twice');
    }

    public function test_assessment_card_counts_only_unreviewed(): void
    {
        $a = $this->doc();
        $this->assessed($a)->forceFill(['band' => PiiAssessment::BAND_HIGH])->save();
        $b = Document::create(['organisation_id' => $this->org->id, 'url' => 'https://adr.rik.ee/som/dokument/2', 'original_id' => '2',
            'title' => 'Teine', 'reference' => 'R', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik']);
        File::create(['document_id' => $b->id, 'name' => 'k.pdf', 'location' => 'x/k.pdf', 'contents' => 'Tere Mari Maasikas, siin on pikem tekst mis ületab viiskümmend märki kindlasti.']);
        $reviewed = $this->assessed($b);
        $reviewed->forceFill(['band' => PiiAssessment::BAND_HIGH])->save();
        $reviewed->review(PiiAssessment::REVIEW_REDACTED, 'admin');

        $this->asAdmin()->get(route('pii.index'))->assertOk()
            ->assertSee('1 läbivaatamata')
            ->assertSee('1 kõrge')
            ->assertSee('0 hoiatus')
            ->assertDontSee('2 kõrge')
            ->assertDontSee('kokku</div>', false);
    }

    public function test_removed_documents_are_left_out_of_the_list_and_counts(): void
    {
        $kept = $this->doc();
        $this->assessed($kept);
        $removed = Document::create([
            'organisation_id' => $this->org->id, 'url' => 'https://adr.rik.ee/som/dokument/2', 'original_id' => '2',
            'title' => 'Eemaldatud kiri', 'reference' => 'R2', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik',
        ]);
        File::create(['document_id' => $removed->id, 'name' => 'kiri.pdf', 'location' => 'y/kiri.pdf', 'contents' => 'Tere Mari Maasikas, siin on pikem tekst mis ületab viiskümmend märki kindlasti.', 'parsed_with' => \App\Lib\Parser\PdfParser::class]);
        $this->assessed($removed);
        $removed->forceFill(['removed_at' => now(), 'visible' => false])->save();

        $this->asAdmin()->get(route('pii.index'))->assertOk()
            ->assertSee('1 läbivaatamata')
            ->assertSee('Redigeeri kõik filtreeritud (1)')
            ->assertDontSee('Eemaldatud kiri');
    }

    public function test_redact_all_button_queues_the_batch_and_the_batch_decides_each_document(): void
    {
        Queue::fake();
        $doc = $this->doc();
        $this->assessed($doc); // WARN

        $this->post(route('pii.redactAll'), ['bands' => ['WARN'], 'reason' => 'x'])->assertForbidden();
        $this->asAdmin()->post(route('pii.redactAll'), ['bands' => ['BOGUS'], 'reason' => 'x'])->assertSessionHasErrors('bands.0');
        $this->asAdmin()->get(route('pii.index'))->assertOk()->assertSee('Redigeeri kõik');

        $this->asAdmin()->from(route('pii.index'))
            ->post(route('pii.redactAll'), ['bands' => ['HIGH', 'WARN'], 'reason' => 'Tuvastati ebaproportsionaalne risk eraelu puutumatusele.'])
            ->assertRedirect(route('pii.index'))->assertSessionHas('success');
        Queue::assertPushed(\App\Jobs\RedactBandsBatch::class, fn($job) => $job->bands === ['HIGH', 'WARN']);
        $this->assertTrue(\App\Models\ComplianceAction::where('effect', 'batch_redaction_requested')->exists());

        // What the queued job does.
        Queue::pushed(\App\Jobs\RedactBandsBatch::class)->sole()->handle(app(\App\Lib\Compliance\BatchRedaction::class));
        $this->assertSame($doc->id, PiiRedaction::sole()->document_id);
        $this->assertSame('user:'.auth()->id(), \App\Models\ReviewItem::where('document_id', $doc->id)->sole()->decided_by);
        $summary = \App\Models\ComplianceAction::where('effect', 'batch_redaction_completed')->sole()->result;
        $this->assertSame(1, $summary['redact']);
    }

    public function test_redact_filtered_applies_the_plan_to_the_filtered_documents_only(): void
    {
        Queue::fake();
        $inFilter = $this->doc();
        $this->assessed($inFilter);
        $otherOrg = Organisation::create(['name' => 'MKM', 'slug' => 'mkm', 'registry_base_uri' => 'https://adr.rik.ee/mkm/', 'fetcher_type' => 'delta-adr']);
        $outside = Document::create([
            'organisation_id' => $otherOrg->id, 'url' => 'https://adr.rik.ee/mkm/dokument/2', 'original_id' => '2',
            'title' => 'Kiri Mari Maasikale', 'reference' => 'R2', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik',
        ]);
        File::create(['document_id' => $outside->id, 'name' => 'kiri.pdf', 'location' => 'y/kiri.pdf', 'contents' => 'Tere Mari Maasikas, siin on pikem tekst mis ületab viiskümmend märki kindlasti.', 'parsed_with' => \App\Lib\Parser\PdfParser::class]);
        $this->assessed($outside);

        $reason = \App\Lib\Compliance\BatchRedaction::DEFAULT_REASON;
        $this->post(route('pii.redactFiltered'), ['reason' => $reason])->assertForbidden();
        $this->asAdmin()->get(route('pii.index', ['org' => $this->org->id]))->assertOk()
            ->assertSee('Redigeeri kõik filtreeritud (1)')
            ->assertSee(route('pii.redact', $inFilter))
            ->assertDontSee(route('pii.redact', $outside));

        $this->asAdmin()->from(route('pii.index'))
            ->post(route('pii.redactFiltered'), ['reason' => $reason, 'org' => $this->org->id, 'review' => 'unreviewed'])
            ->assertRedirect(route('pii.index'))->assertSessionHas('success');
        Queue::assertPushed(\App\Jobs\RedactBandsBatch::class, fn($job) => $job->documentIds === [$inFilter->id]);

        // What the queued job does.
        Queue::pushed(\App\Jobs\RedactBandsBatch::class)->sole()->handle(app(\App\Lib\Compliance\BatchRedaction::class));
        $this->assertSame([$inFilter->id], PiiRedaction::pluck('document_id')->all());
        $item = \App\Models\ReviewItem::where('document_id', $inFilter->id)->sole();
        $this->assertSame(['redact', 'user:'.auth()->id(), $reason], [$item->decision, $item->decided_by, $item->decision_reason]);

        // Once redacted, the row no longer offers the button.
        $this->asAdmin()->get(route('pii.index', ['review' => 'all']))->assertOk()->assertDontSee(route('pii.redact', $inFilter));
    }

    private function failedAttempt(Document $doc): PiiRedaction
    {
        return $doc->piiRedactions()->create([
            'applied_by' => 'admin', 'plan' => ['replacements' => [], 'files' => []],
            'text_status' => PiiRedaction::STATUS_FAILED, 'files_status' => PiiRedaction::STATUS_SKIPPED,
        ]);
    }

    private function requestFailedRemoval(Document $doc): \App\Jobs\RemoveFailedRedactions
    {
        Queue::fake();
        $this->failedAttempt($doc);
        $this->asAdmin()->from(route('pii.index'))->post(route('pii.removeFailed'), ['reason' => 'Review completed'])
            ->assertSessionHas('success');
        return Queue::pushed(\App\Jobs\RemoveFailedRedactions::class)->sole();
    }

    public function test_failed_removal_job_never_expands_its_selection_or_follows_a_new_failure(): void
    {
        $doc = $this->doc();
        $job = $this->requestFailedRemoval($doc);
        $this->failedAttempt($doc);
        $other = $doc->replicate()->fill(['url' => 'https://example.test/other', 'original_id' => '2']);
        $other->save();
        $this->failedAttempt($other);

        $job->handle(app(\App\Lib\Compliance\FailedRedactionRemoval::class));

        $this->assertFalse($doc->fresh()->isRemoved());
        $this->assertFalse($other->fresh()->isRemoved());
        Storage::disk('r2')->assertExists('x/kiri.pdf');
    }

    public function test_human_keep_after_failed_removal_dispatch_survives_the_worker(): void
    {
        $doc = $this->doc();
        $job = $this->requestFailedRemoval($doc);
        app(\App\Lib\Compliance\AdminActions::class)->decide($doc, 'keep', 'Reviewed', 'haldus', 3, null, 'Reviewed');

        $job->handle(app(\App\Lib\Compliance\FailedRedactionRemoval::class));

        $this->assertFalse($doc->fresh()->isRemoved());
        $this->assertSame('keep', $doc->reviewItems()->sole()->decision);
        Storage::disk('r2')->assertExists('x/kiri.pdf');
    }

    public function test_staged_revision_blocks_a_previously_requested_failed_removal(): void
    {
        $doc = $this->doc();
        $job = $this->requestFailedRemoval($doc);
        $revisions = app(\App\Application\Documents\Revisions::class);
        $base = $revisions->current($doc);
        $next = $revisions->stage($doc, $base, $base->files, ['title' => 'New title'] + $base->metadata);

        $job->handle(app(\App\Lib\Compliance\FailedRedactionRemoval::class));

        $this->assertFalse($doc->fresh()->isRemoved());
        $this->assertSame($next->id, $revisions->current($doc)->id);
        Storage::disk('r2')->assertExists('x/kiri.pdf');
    }

    public function test_legacy_failed_removal_job_without_pinned_selection_does_nothing(): void
    {
        $doc = $this->doc();
        $this->failedAttempt($doc);
        (new \App\Jobs\RemoveFailedRedactions('Old job'))->handle(app(\App\Lib\Compliance\FailedRedactionRemoval::class));
        $this->assertFalse($doc->fresh()->isRemoved());
        Storage::disk('r2')->assertExists('x/kiri.pdf');
    }

    public function test_remove_failed_button_removes_only_documents_whose_latest_redaction_failed(): void
    {
        Queue::fake();
        $failed = $this->doc();
        $fixed = Document::create([
            'organisation_id' => $this->org->id, 'url' => 'https://adr.rik.ee/som/dokument/2', 'original_id' => '2',
            'title' => 'Teine kiri', 'reference' => 'R2', 'registration_date' => '2024-01-01', 'type' => 'Kiri', 'restriction' => 'Avalik',
        ]);
        $plan = ['replacements' => [], 'files' => []];
        PiiRedaction::create(['document_id' => $failed->id, 'applied_by' => 'admin', 'plan' => $plan,
            'text_status' => PiiRedaction::STATUS_FAILED, 'files_status' => PiiRedaction::STATUS_SKIPPED]);
        // A failure later superseded by a successful redaction is not a current failure.
        PiiRedaction::create(['document_id' => $fixed->id, 'applied_by' => 'admin', 'plan' => $plan,
            'text_status' => PiiRedaction::STATUS_APPLIED, 'files_status' => PiiRedaction::STATUS_PARTIAL]);
        PiiRedaction::create(['document_id' => $fixed->id, 'applied_by' => 'admin', 'plan' => $plan,
            'text_status' => PiiRedaction::STATUS_APPLIED, 'files_status' => PiiRedaction::STATUS_APPLIED]);

        $reason = \App\Lib\Compliance\FailedRedactionRemoval::DEFAULT_REASON;
        $this->post(route('pii.removeFailed'), ['reason' => $reason])->assertForbidden();
        $this->asAdmin()->get(route('pii.index'))->assertOk()
            ->assertSee('Redigeerimise vead (1)')->assertSee('Eemalda kõik (1)')->assertSee($reason);

        $this->asAdmin()->from(route('pii.index'))->post(route('pii.removeFailed'), ['reason' => $reason])
            ->assertRedirect(route('pii.index'))->assertSessionHas('success');
        Queue::assertPushed(\App\Jobs\RemoveFailedRedactions::class, fn($job) => $job->reason === $reason);
        $this->assertSame(1, \App\Models\ComplianceAction::where('effect', 'batch_removal_requested')->sole()->result['documents']);
        $this->assertFalse($failed->fresh()->isRemoved(), 'nothing removed until the job runs');

        // What the queued job does.
        Queue::pushed(\App\Jobs\RemoveFailedRedactions::class)->sole()->handle(app(\App\Lib\Compliance\FailedRedactionRemoval::class));
        $this->assertTrue($failed->fresh()->isRemoved());
        $this->assertFalse($fixed->fresh()->isRemoved());
        $item = \App\Models\ReviewItem::where('document_id', $failed->id)->sole();
        $this->assertSame([\App\Models\ReviewItem::DECISION_REMOVE, 'user:'.auth()->id(), $reason], [$item->decision, $item->decided_by, $item->decision_reason]);
        $this->assertSame([$failed->id], \App\Models\ComplianceAction::where('effect', 'batch_removal_completed')->sole()->result['removed']);

        $this->asAdmin()->from(route('pii.index'))->post(route('pii.removeFailed'), ['reason' => $reason])->assertSessionHas('error');
    }

    public function test_unreviewed_warn_or_high_is_redacted_automatically_after_the_configured_days(): void
    {
        Queue::fake();
        config(['compliance.auto_redact_after_days' => 7]);
        $doc = $this->doc();
        $assessment = $this->assessed($doc); // WARN, unreviewed
        $auto = app(\App\Lib\Compliance\AutoRedaction::class);

        $this->assertSame(0, $auto->run(true)['counts']['redact'], 'not due yet');
        $this->asAdmin()->get(route('pii.index'))->assertOk()->assertSee('automaatne redigeerimine ' . now()->addDays(7)->format('d.m'));

        $assessment->forceFill(['created_at' => now()->subDays(8)])->save();
        $this->assertSame(1, $auto->run(false)['counts']['redact']);
        $this->assertSame(0, PiiRedaction::count(), 'dry run changes nothing');

        $this->artisan('pii:auto-redact')->assertSuccessful();
        $this->assertSame($doc->id, PiiRedaction::sole()->document_id);
        $item = \App\Models\ReviewItem::where('document_id', $doc->id)->sole();
        $this->assertSame(['redact', 'automaat'], [$item->decision, $item->decided_by]);
        $this->assertStringContainsString('7 päeva jooksul läbi vaatamata', $item->decision_reason);
        $this->assertTrue(\App\Models\ComplianceAction::where('effect', 'auto_redaction_completed')->exists());
        Queue::assertPushed(RedactDocument::class, 1);

        // Once redacted (reviewed) it is not picked again, and the LIA says it was automatic.
        $this->assertSame(0, $auto->run(true)['counts']['redact']);
        PiiRedaction::sole()->forceFill(['text_status' => PiiRedaction::STATUS_APPLIED, 'files_status' => PiiRedaction::STATUS_APPLIED])->save();
        $text = collect((new \App\Lib\Pii\LegitimateInterest())->assess($doc->fresh())['sections'])->pluck('paragraphs')->flatten()->implode(' ');
        $this->assertStringContainsString('rakendati dokumendile automaatselt isikuandmete hinnangu redigeerimisplaan', $text);
        $this->assertStringNotContainsString('sisulisel läbivaatamisel', $text);
    }

    public function test_auto_redaction_skips_reviewed_info_and_can_be_switched_off(): void
    {
        Queue::fake();
        $doc = $this->doc();
        $assessment = $this->assessed($doc);
        $assessment->forceFill(['created_at' => now()->subDays(30)])->save();

        config(['compliance.auto_redact_after_days' => 0]);
        $this->assertNull(app(\App\Lib\Compliance\AutoRedaction::class)->run(true));

        config(['compliance.auto_redact_after_days' => 7]);
        $assessment->forceFill(['band' => PiiAssessment::BAND_INFO])->save();
        $this->assertSame([], \App\Lib\Compliance\AutoRedaction::due()->pluck('id')->all());

        $assessment->forceFill(['band' => PiiAssessment::BAND_WARN])->save();
        $assessment->review(PiiAssessment::REVIEW_ACKNOWLEDGED, 'admin');
        $this->assertSame([], \App\Lib\Compliance\AutoRedaction::due()->pluck('id')->all());
        $this->assertSame(0, PiiRedaction::count());
    }

    public function test_redact_creates_plan_and_dispatches_only_once(): void
    {
        Queue::fake();
        $doc = $this->doc();
        $a = $this->assessed($doc);
        $this->asAdmin()->post(route('pii.redact', $doc))->assertRedirect()->assertSessionHas('success');
        Queue::assertPushed(RedactDocument::class, 1);
        $r = PiiRedaction::first();
        $this->assertSame('M. M.', collect($r->plan['replacements'])->firstWhere('surface', 'Mari Maasikas')['replacement']);
        $this->assertSame(PiiAssessment::REVIEW_REDACTED, $a->fresh()->review_action);
        $this->assertNull($doc->fresh()->redacted_at, 'nothing changes until the job runs');

        $this->asAdmin()->post(route('pii.redact', $doc))->assertRedirect()->assertSessionHas('error');
        Queue::assertPushed(RedactDocument::class, 1);

        $r->forceFill(['text_status' => PiiRedaction::STATUS_APPLIED, 'files_status' => PiiRedaction::STATUS_APPLIED])->save();
        $this->asAdmin()->get(route('document', $doc))->assertOk()->assertSee('Taasta');
        $this->asAdmin()->post(route('pii.revert', $r))->assertRedirect();
        Queue::assertPushed(RevertRedaction::class, 1);
    }

    public function test_retry_files_requeues_only_a_failed_file_step(): void
    {
        Queue::fake();
        $doc = $this->doc();
        $this->assessed($doc);
        $r = PiiRedaction::create(['document_id' => $doc->id, 'applied_by' => 'admin', 'plan' => ['replacements' => [], 'files' => []],
            'text_status' => PiiRedaction::STATUS_APPLIED, 'files_status' => PiiRedaction::STATUS_FAILED]);
        $this->asAdmin()->get(route('document', $doc))->assertOk()->assertSee('Proovi faile uuesti');
        $this->asAdmin()->post(route('pii.retryFiles', $r))->assertRedirect()->assertSessionHas('success');
        $this->assertSame(PiiRedaction::STATUS_PENDING, $r->fresh()->files_status);
        Queue::assertPushed(RedactDocument::class, 1);

        $r->forceFill(['text_status' => PiiRedaction::STATUS_FAILED])->save();
        $this->asAdmin()->post(route('pii.retryFiles', $r))->assertRedirect()->assertSessionHas('error');
    }

    public function test_hide_and_unhide_are_explicit_admin_actions(): void
    {
        $doc = $this->doc();
        $a = $this->assessed($doc);
        $this->asAdmin()->post(route('pii.hide', $doc))->assertRedirect();
        $this->assertFalse($doc->fresh()->visible);
        $this->assertSame(PiiAssessment::REVIEW_HIDDEN, $a->fresh()->review_action);
        $this->asAdmin()->post(route('pii.unhide', $doc))->assertRedirect();
        $this->assertTrue($doc->fresh()->visible);
    }

    public function test_document_page_shows_admin_warning_and_withheld_file_notice(): void
    {
        $doc = $this->doc();
        $this->assessed($doc);
        $this->asAdmin()->get(route('document', ['document' => $doc->id]))->assertOk()->assertSee('Isikuandmed (admin)')->assertSee('Hoiatus');
        auth()->logout();
        $this->flushSession();
        $this->get(route('document', ['document' => $doc->id]))->assertOk()->assertDontSee('Isikuandmed (admin)');

        $doc->files->first()->update(['original_withheld' => true]);
        $doc->update(['redacted_at' => now()]);
        $this->get(route('document', ['document' => $doc->id]))->assertOk()
            ->assertSee('Originaalfail on isikuandmete kaitseks eemaldatud')
            ->assertSee('eemaldatud eraisikute andmed');
    }
}
