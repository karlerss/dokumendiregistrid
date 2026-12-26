<?php

namespace Tests\Feature;

use App\Lib\Compliance\Decider;
use App\Lib\Compliance\ReviewQueue;
use App\Models\ComplianceAction;
use App\Models\Document;
use App\Models\DocumentRemoteState;
use App\Models\DocumentStatusChange;
use App\Models\File;
use App\Models\Organisation;
use App\Models\ReviewItem;
use App\Models\TakedownRequest;
use App\Models\User;
use App\Support\PortalAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DocumentAdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2');
        Storage::fake('r2_private');
        $org = Organisation::create(['name' => 'TEHIK', 'slug' => 'tehik', 'registry_base_uri' => 'https://adr.rik.ee/tehik/', 'fetcher_type' => 'delta-adr']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'url' => 'https://adr.rik.ee/tehik/dokument/1', 'original_id' => '1',
            'title' => 'Pöördumine', 'reference' => '1-7/399-1', 'registration_date' => '2026-04-02', 'type' => 'Sissetulev kiri', 'restriction' => 'Avalik',
        ]);
        Storage::disk('r2')->put('K/kiri.pdf', 'pdf');
        File::create(['document_id' => $this->doc->id, 'name' => 'kiri.pdf', 'location' => 'K/kiri.pdf', 'contents' => 'Pöördumise esitaja Mari Maasikas.']);
        DocumentRemoteState::reconcile();
    }

    private function admin(): static
    {
        return $this->actingAsRole('admin')->from(route('document', ['document' => $this->doc->id]));
    }

    public function test_closed_portal_waits_for_file_auth_and_keeps_office_links_private(): void
    {
        app(PortalAccess::class)->setOpen(false);
        $this->doc->files()->first()->update(['parsed_with' => \App\Lib\Parser\PdfParser::class]);
        $this->doc->files()->create(['name' => 'memo.docx', 'location' => 'K/memo.docx',
            'parsed_with' => \App\Lib\Parser\DocxParser::class]);

        $this->admin()->get(route('document', $this->doc))->assertOk()
            ->assertSee('/_file-grant')->assertSee('https://adr-docs.karlerss.com/_session')
            ->assertSee('data-file-src="', false)->assertSee('laadi fail alla')
            ->assertDontSee('view.officeapps.live.com');
    }

    public function test_docling_previews_keep_private_urls_and_show_escaped_ocr_text(): void
    {
        app(PortalAccess::class)->setOpen(false);
        $this->doc->files()->first()->update(['parsed_with' => \App\Lib\Parser\DoclingParser::OCR]);
        $this->doc->files()->create(['name' => 'scan.png', 'location' => 'K/scan.png',
            'parsed_with' => \App\Lib\Parser\DoclingParser::OCR, 'contents' => 'Pärnu <script>bad()</script>']);
        $this->doc->files()->create(['name' => 'memo.docx', 'location' => 'K/memo.docx',
            'parsed_with' => \App\Lib\Parser\DoclingParser::class, 'contents' => 'Koosolek']);

        $this->admin()->get(route('document', $this->doc))->assertOk()
            ->assertSee('<iframe data-file-src=', false)->assertSee('<img data-file-src=', false)
            ->assertSee('Pärnu <script>bad()</script>')->assertDontSee('<script>bad()</script>', false)
            ->assertSee('Koosolek')->assertDontSee('view.officeapps.live.com');
    }

    public function test_admins_see_every_admin_section_on_the_document_page(): void
    {
        DocumentStatusChange::create(['document_id' => $this->doc->id, 'occurred_at' => now(), 'to_status' => 'restricted', 'to_restriction' => 'AK', 'basis' => 'AvTS § 35 lg 1 p 12', 'personal_data' => true, 'http_status' => 200]);
        $this->doc->takedownRequests()->create([
            'status' => TakedownRequest::STATUS_PENDING, 'author_name' => 'Mari Maasikas', 'author_email' => 'mari@example.com',
            'legal_basis' => TakedownRequest::LEGAL_BASES[0], 'objection_note' => 'Palun eemaldage minu nimi.', 'token' => str_repeat('a', 40), 'verified_at' => now(),
        ]);
        app(ReviewQueue::class)->flag($this->doc, null, ReviewItem::SOURCE_LETTER, ReviewItem::PRIORITY_NAMED, 'AKI 123', null, ['public_sector' => true, 'personal_data' => true]);

        $this->admin()->get(route('document', $this->doc))->assertOk()
            ->assertSee('Otsus')->assertSee('ootab otsust')->assertSee('AKI 123')
            ->assertSee('Eemaldamistaotlused (1)')->assertSee('Palun eemaldage minu nimi.')->assertSee('Rahulda ja redigeeri isikuandmed')
            ->assertSee('Allikas')->assertSee('AvTS § 35 lg 1 p 12')
            ->assertSee('Isikuandmed')->assertSee('Kontrolli isikuandmeid')
            ->assertSee('Logi');

        auth()->logout();
        $this->flushSession();
        $this->get(route('document', $this->doc))->assertOk()
            ->assertDontSee('ootab otsust')->assertDontSee('Rahulda ja redigeeri isikuandmed')->assertDontSee('mari@example.com');
    }

    public function test_readers_see_visible_documents_and_regulators_also_see_requests_and_audit_history(): void
    {
        app(PortalAccess::class)->setOpen(false);
        $request = $this->doc->takedownRequests()->create([
            'status' => TakedownRequest::STATUS_PENDING, 'author_name' => 'Mari', 'author_email' => 'mari@example.test',
            'legal_basis' => TakedownRequest::LEGAL_BASES[0], 'verified_at' => now(),
        ]);
        ComplianceAction::create(['document_id' => $this->doc->id, 'actor' => 'user:42', 'effect' => 'audit-entry']);
        $url = route('document', $this->doc);
        $file = $this->doc->files()->sole();

        $this->actingAsRole('user')->get($url)->assertOk()->assertSee('?file_id='.$file->id)
            ->assertDontSee('mari@example.test')->assertDontSee('audit-entry')->assertDontSee('id="haldus"', false);
        foreach (['takedowns.index', 'recheck.index', 'pii.index'] as $page) {
            $this->get(route($page))->assertForbidden();
        }
        $this->get(route('takedowns.track', $request))->assertForbidden();
        $this->get(route('takedowns.show', $request))->assertForbidden();
        $this->doc->update(['visible' => false]);
        $this->get($url)->assertStatus(451);

        $this->actingAsRole('regulator')->get($url)->assertOk()->assertSee('mari@example.test')
            ->assertSee('audit-entry')->assertSee('user:42')->assertDontSee('decision-form')
            ->assertDontSee(route('file.replace', $file))->assertDontSee(route('pii.extract', $this->doc))
            ->assertDontSee(route('takedowns.accept', $request))->assertDontSee(route('portal.access'));
        $this->get(route('takedowns.index'))->assertOk()->assertDontSee(route('takedowns.accept', $request));
        $this->get(route('takedowns.show', $request))->assertRedirect($url.'#taotlus-'.$request->id);
        $this->get(route('recheck.index'))->assertOk();
        $this->get(route('pii.index'))->assertOk();
    }

    public function test_read_only_roles_cannot_submit_changes_even_by_direct_request(): void
    {
        $request = $this->doc->takedownRequests()->create([
            'status' => TakedownRequest::STATUS_PENDING, 'author_name' => 'Mari', 'author_email' => 'mari@example.test',
            'legal_basis' => TakedownRequest::LEGAL_BASES[0],
        ]);
        $file = $this->doc->files()->sole();
        foreach (['user', 'regulator'] as $role) {
            $this->actingAsRole($role)->get(route('portal.access'))->assertForbidden();
            $this->post(route('portal.update'), ['state' => 'closed'])->assertForbidden();
            $this->delete(route('document.destroy', $this->doc))->assertForbidden();
            $this->delete(route('file.destroy', $file))->assertForbidden();
            $this->post(route('file.replace', $file))->assertForbidden();
            foreach (['document.decide', 'document.reindex', 'summarize', 'pii.hide', 'pii.extract', 'takedowns.store'] as $route) {
                $this->post(route($route, $this->doc))->assertForbidden();
            }
            foreach (['takedowns.accept', 'takedowns.deny', 'takedowns.verify', 'takedowns.resend'] as $route) {
                $this->post(route($route, $request))->assertForbidden();
            }
            $this->post(route('recheck.acknowledgeAll'))->assertForbidden();
            $this->post(route('pii.redactAll'))->assertForbidden();
        }
        $this->assertTrue($this->doc->fresh()->visible);
        $this->assertSame(TakedownRequest::STATUS_PENDING, $request->fresh()->status);
        $this->assertSame(0, ComplianceAction::count());
    }

    private function loginAsReaderWithFileSession(): User
    {
        app(PortalAccess::class)->setOpen(false);
        $user = User::factory()->create()->assignRole('user');
        $this->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect('/');
        $this->withCookie(config('session.cookie'), session()->getId());
        $grant = $this->post('/_file-grant')->assertOk()->getContent();
        $token = $this->withToken($grant)->post('/_file-session')->assertNoContent()
            ->assertHeader('X-Portal-Access', 'reader')->headers->get('X-File-Session');
        $this->withToken($token);

        return $user;
    }

    public function test_reader_can_download_a_replacement_only_after_approval_with_its_exact_file_id_and_key(): void
    {
        $this->loginAsReaderWithFileSession();
        $source = Storage::fake('replacement-input');
        $source->put('reviewed.txt', 'Reviewed replacement');
        $original = $this->doc->files()->sole();
        [$replacement] = $original->replaceWith($source->path('reviewed.txt'));
        $this->assertLessThan(0, $replacement->id);
        $this->assertGreaterThanOrEqual(-9_007_199_254_740_991, $replacement->id);
        $this->withHeader('X-File-Id', (string) $replacement->id)->withHeader('X-File-Key', $replacement->location)
            ->get('/_file-session')->assertStatus(451);

        app(Decider::class)->execute($this->doc->reviewItems()->latest('id')->firstOrFail(),
            'keep', 'Reviewed the replacement', null, 'admin');
        $this->get(route('document', $this->doc))->assertOk()->assertSee('?file_id='.$replacement->id);
        $this->get('/_file-session')->assertNoContent();
        foreach ([$original->id, abs($replacement->id), '-0'.abs($replacement->id), $replacement->id.'.0'] as $invalid) {
            $this->withHeader('X-File-Id', (string) $invalid)->get('/_file-session')->assertStatus(451);
        }
        $this->withHeader('X-File-Id', (string) $replacement->id)->withHeader('X-File-Key', $original->location)
            ->get('/_file-session')->assertStatus(451);
    }

    public function test_reader_grant_tracks_the_file_visibility_redaction_and_live_account(): void
    {
        $user = $this->loginAsReaderWithFileSession();
        $file = $this->doc->files()->sole();

        $this->get('/_file-session')->assertStatus(451);
        $this->withHeader('X-File-Id', (string) $file->id)->withHeader('X-File-Key', 'wrong')->get('/_file-session')->assertStatus(451);
        $this->withHeader('X-File-Key', $file->location)->get('/_file-session')->assertNoContent();
        $file->update(['original_withheld' => true, 'redacted_location' => 'K/töö.pdf']);
        $this->get('/_file-session')->assertStatus(451);
        $this->withHeader('X-File-Key', 'K/t%C3%B6%C3%B6.pdf')->get('/_file-session')->assertNoContent();
        $this->doc->update(['visible' => false]);
        $this->get('/_file-session')->assertStatus(451);
        $user->syncRoles('regulator');
        $this->get('/_file-session')->assertNoContent();
        $user->syncRoles([]);
        $this->get('/_file-session')->assertStatus(451);
    }

    public function test_decide_remove_from_the_panel(): void
    {
        $this->admin()->post(route('document.decide', $this->doc), ['decision' => 'remove', 'reason' => 'Allikas piiras; AKI ettekirjutus.', 'reference' => 'AKI 123'])
            ->assertRedirect(route('document', ['document' => $this->doc->id]))->assertSessionHas('success');

        $this->assertTrue($this->doc->fresh()->isRemoved());
        Storage::disk('r2')->assertMissing('K/kiri.pdf');
        $item = ReviewItem::where('document_id', $this->doc->id)->sole();
        $this->assertSame(['remove', 'user:'.auth()->id(), 'AKI 123'], [$item->decision, $item->decided_by, $item->decision_reference]);

        // The page still renders for the admin, without a decision form.
        $this->admin()->get(route('document', $this->doc))->assertOk()->assertSee('eemaldatud')->assertDontSee('decision-form', false);
    }

    public function test_decide_redact_with_strings_from_the_panel(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $this->admin()->post(route('document.decide', $this->doc), ['decision' => 'redact', 'reason' => 'Eraisiku nimi.', 'strings' => "Mari Maasikas\r\n\r\n"])
            ->assertSessionHas('success');

        $this->assertSame('redact', ReviewItem::sole()->decision);
        $this->assertSame(['Mari Maasikas'], array_column(\App\Models\PiiRedaction::sole()->plan['replacements'], 'surface'));
    }

    public function test_a_redaction_that_fails_reopens_its_item(): void
    {
        // The placeholder itself contains this word. Verification must refuse it.
        Storage::disk('r2')->put('K/lisa.txt', 'Mari elab siin, nimi eemaldatud.');
        File::create(['document_id' => $this->doc->id, 'name' => 'lisa.txt', 'location' => 'K/lisa.txt', 'contents' => 'Mari elab siin, nimi eemaldatud.']);

        $this->admin()->post(route('document.decide', $this->doc), ['decision' => 'redact', 'reason' => 'Eraisiku nimi.', 'strings' => 'eemaldatud'])
            ->assertSessionHas('success');

        $redaction = \App\Models\PiiRedaction::sole();
        $this->assertSame('failed', $redaction->text_status);
        $this->assertStringContainsString('Mari elab', File::where('name', 'lisa.txt')->value('contents'), 'nothing changed');

        $item = ReviewItem::where('document_id', $this->doc->id)->sole();
        $this->assertTrue($item->isOpen(), 'the decision did not take effect, so it is open again');
        $this->assertNull($item->decision);
        $failed = ComplianceAction::where('review_item_id', $item->id)->where('effect', 'redaction_failed')->sole();
        $this->assertArrayNotHasKey('leftover', $failed->result);
        $this->assertTrue(ComplianceAction::where('review_item_id', $item->id)->where('effect', 'reopened')->exists());
    }

    public function test_a_failed_redaction_leaves_its_assessment_unreviewed(): void
    {
        $extraction = \App\Models\PiiExtraction::create(['document_id' => $this->doc->id, 'model' => 't', 'status' => 'done', 'prompt_version' => 1, 'schema_version' => 1]);
        $assessment = \App\Models\PiiAssessment::create(['document_id' => $this->doc->id, 'extraction_id' => $extraction->id, 'rules_version' => 1, 'band' => 'HIGH', 'recommendation' => 'REDACT', 'computed_at' => now()]);
        $assessment->review(\App\Models\PiiAssessment::REVIEW_REDACTED, 'haldus');
        $item = app(\App\Lib\Compliance\ReviewQueue::class)->flag($this->doc, null, ReviewItem::SOURCE_PII, ReviewItem::PRIORITY_PII, null, null);
        $item->forceFill(['status' => 'decided', 'decision' => 'redact', 'decided_at' => now()])->save();
        $decision = \App\Models\DocumentDecision::create([
            'review_item_id' => $item->id, 'revision_id' => app(\App\Application\Documents\Revisions::class)->current($this->doc)->id,
            'document_id' => $this->doc->id, 'decision' => 'redact', 'actor' => 'haldus', 'authority' => 'human',
            'reason' => 'reviewed', 'outcome' => 'failed',
        ]);
        $redaction = \App\Models\PiiRedaction::create(['decision_id' => $decision->id, 'document_id' => $this->doc->id, 'assessment_id' => $assessment->id, 'applied_by' => 'haldus', 'plan' => [],
            'text_status' => 'failed', 'files_status' => 'skipped', 'log' => [['step' => 'text', 'outcome' => 'failed', 'leftover' => [['surface' => 'X', 'in' => []]]]]]);

        app(\App\Lib\Compliance\ReviewQueue::class)->reopenAfterFailedRedaction($redaction);

        $this->assertTrue($item->fresh()->isOpen());
        $this->assertNull($assessment->fresh()->reviewed_at, 'nothing was redacted, so the assessment needs review again');
    }

    public function test_keep_can_be_overridden_by_a_later_decision(): void
    {
        $this->admin()->post(route('document.decide', $this->doc), ['decision' => 'keep', 'reason' => 'Ametnik tööülesannetes.'])->assertSessionHas('success');
        $this->admin()->post(route('document.decide', $this->doc), ['decision' => 'remove', 'reason' => 'Uus asjaolu: AKI kiri.'])->assertSessionHas('success');

        $this->assertTrue($this->doc->fresh()->isRemoved());
        $effects = ComplianceAction::where('document_id', $this->doc->id)->orderBy('id')->pluck('effect')->all();
        $this->assertContains('decided_keep', $effects);
        $this->assertContains('reopened', $effects);
        $this->assertContains('decided_remove', $effects);
    }

    public function test_decide_needs_a_reason_and_reports_errors(): void
    {
        $this->admin()->post(route('document.decide', $this->doc), ['decision' => 'remove'])->assertSessionHasErrors('reason');
        $this->admin()->post(route('document.decide', $this->doc), ['decision' => 'redact', 'reason' => 'x'])
            ->assertSessionHas('error'); // no assessment and no strings
        auth()->logout();
        $this->flushSession();
        $this->post(route('document.decide', $this->doc), ['decision' => 'keep', 'reason' => 'x'])->assertForbidden();
    }

    public function test_old_detail_pages_lead_to_the_panel_and_buttons_are_logged(): void
    {
        $t = $this->doc->takedownRequests()->create([
            'status' => TakedownRequest::STATUS_PENDING, 'author_name' => 'A', 'author_email' => 'a@example.com',
            'legal_basis' => TakedownRequest::LEGAL_BASES[1], 'token' => str_repeat('b', 40),
        ]);
        $this->admin()->get(route('takedowns.show', $t))->assertRedirect(route('document', ['document' => $this->doc->id]) . '#taotlus-' . $t->id);

        $this->admin()->post(route('pii.hide', $this->doc))->assertRedirect();
        $this->admin()->post(route('pii.unhide', $this->doc))->assertRedirect();
        $this->assertSame(['hidden', 'unhidden'], ComplianceAction::where('document_id', $this->doc->id)->orderBy('id')->pluck('effect')->all());
    }
}
