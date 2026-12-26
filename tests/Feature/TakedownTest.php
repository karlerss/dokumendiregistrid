<?php

namespace Tests\Feature;

use App\Mail\TakedownAcceptedMail;
use App\Mail\TakedownAcceptedRemovedMail;
use App\Mail\TakedownDeniedMail;
use App\Mail\TakedownVerifiedAdminMail;
use App\Mail\TakedownVerificationMail;
use App\Models\Document;
use App\Models\Organisation;
use App\Models\TakedownRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TakedownTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Confirming a request queues a PII extraction; never let it reach
        // the real model API from tests.
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\ExtractDocumentPii::class]);
    }

    private function makeDocument(array $overrides = []): Document
    {
        $org = Organisation::create([
            'name' => 'Test Org',
            'slug' => 'test-org',
            'registry_base_uri' => 'https://test.example.com/' . uniqid(),
        ]);

        return Document::create(array_merge([
            'organisation_id' => $org->id,
            'url' => 'https://test.example.com/doc/' . uniqid(),
            'original_id' => (string) random_int(1, 999999),
            'title' => 'Sample Document',
            'reference' => 'REF-1',
            'registration_date' => '2024-01-01',
            'type' => 'Kiri',
            'restriction' => 'Avalik',
        ], $overrides));
    }

    private function storeData(array $overrides = []): array
    {
        return array_merge([
            'author_name' => 'Jaan Tamm',
            'author_email' => 'jaan@example.com',
            'legal_basis' => TakedownRequest::LEGAL_BASES[0],
            'objection_note' => 'Palun eemaldage.',
        ], $overrides);
    }

    /** @test */
    public function submitting_creates_an_unverified_request_with_token_and_sends_code(): void
    {
        Mail::fake();
        $document = $this->makeDocument();

        $response = $this->post(
            route('takedowns.store', $document),
            $this->storeData()
        );

        $request = TakedownRequest::first();
        $this->assertNotNull($request);
        $this->assertSame(TakedownRequest::STATUS_UNVERIFIED, $request->status);
        $this->assertNotEmpty($request->token);
        $this->assertNotEmpty($request->verification_code);
        $this->assertNull($request->verified_at);

        $this->assertSame(
            route('document', ['document' => $document->id, 'slug' => \Illuminate\Support\Str::slug($document->title)]),
            $request->original_document_url
        );

        $response->assertRedirect(route('takedowns.track', $request));

        Mail::assertSent(TakedownVerificationMail::class, fn ($mail) => $mail->hasTo('jaan@example.com'));
    }

    /** @test */
    public function submitting_validates_input(): void
    {
        $document = $this->makeDocument();

        $response = $this->post(route('takedowns.store', $document), $this->storeData([
            'author_email' => 'not-an-email',
            'legal_basis' => 'invalid',
        ]));

        $response->assertSessionHasErrors(['author_email', 'legal_basis']);
        $this->assertSame(0, TakedownRequest::count());
    }

    /** @test */
    public function track_page_is_accessible_by_token(): void
    {
        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData([
            'original_document_url' => $document->url,
            'status' => TakedownRequest::STATUS_UNVERIFIED,
        ]));

        $response = $this->get(route('takedowns.track', $request));

        $response->assertStatus(200);
        $response->assertSee($request->statusLabel());
    }

    /** @test */
    public function verifying_with_correct_code_sets_status_to_pending(): void
    {
        Mail::fake();
        $document = $this->makeDocument();
        $this->post(route('takedowns.store', $document), $this->storeData());

        $request = TakedownRequest::first();
        $code = $request->verification_code;

        $response = $this->post(route('takedowns.verify', $request), [
            'verification_code' => $code,
        ]);

        $response->assertRedirect(route('takedowns.track', $request));

        $request->refresh();
        $this->assertSame(TakedownRequest::STATUS_PENDING, $request->status);
        $this->assertNotNull($request->verified_at);
        $this->assertNull($request->verification_code);
    }

    /** @test */
    public function verifying_sends_admin_notification_when_admin_email_is_configured(): void
    {
        Mail::fake();
        config(['mail.admin.address' => 'admin@example.com']);

        $document = $this->makeDocument();
        $this->post(route('takedowns.store', $document), $this->storeData());

        $request = TakedownRequest::first();

        $this->post(route('takedowns.verify', $request), [
            'verification_code' => $request->verification_code,
        ])->assertRedirect(route('takedowns.track', $request));

        Mail::assertSent(
            TakedownVerifiedAdminMail::class,
            fn (TakedownVerifiedAdminMail $mail) => $mail->hasTo('admin@example.com')
                && $mail->takedownRequest->is($request)
        );
    }

    /** @test */
    public function outgoing_mail_uses_admin_reply_to(): void
    {
        config([
            'mail.default' => 'array',
            'mail.reply_to.address' => 'admin@example.com',
            'mail.reply_to.name' => 'Admin',
        ]);
        Mail::purge('array');

        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_PENDING,
        ]));

        Mail::to('recipient@example.com')->send(new TakedownVerificationMail($request, '123456'));

        $message = Mail::mailer('array')
            ->getSymfonyTransport()
            ->messages()
            ->first()
            ->getOriginalMessage();
        $replyTo = $message->getReplyTo();

        $this->assertCount(1, $replyTo);
        $this->assertSame('admin@example.com', $replyTo[0]->getAddress());
        $this->assertSame('Admin', $replyTo[0]->getName());
    }

    /** @test */
    public function verifying_with_wrong_code_keeps_request_unverified(): void
    {
        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_UNVERIFIED,
        ]));
        $request->forceFill([
            'verification_code' => '123456',
            'verification_code_expires_at' => now()->addMinutes(30),
        ])->save();

        $response = $this->post(route('takedowns.verify', $request), [
            'verification_code' => '654321',
        ]);

        $response->assertSessionHasErrors('verification_code');

        $request->refresh();
        $this->assertSame(TakedownRequest::STATUS_UNVERIFIED, $request->status);
        $this->assertNull($request->verified_at);
    }

    /** @test */
    public function expired_code_is_rejected(): void
    {
        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_UNVERIFIED,
        ]));
        $request->forceFill([
            'verification_code' => '123456',
            'verification_code_expires_at' => now()->subMinute(),
        ])->save();

        $this->post(route('takedowns.verify', $request), [
            'verification_code' => '123456',
        ])->assertSessionHasErrors('verification_code');

        $this->assertSame(TakedownRequest::STATUS_UNVERIFIED, $request->fresh()->status);
    }

    /** @test */
    public function resend_generates_a_new_code_and_sends_mail(): void
    {
        Mail::fake();
        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_UNVERIFIED,
        ]));

        $this->post(route('takedowns.resend', $request))
            ->assertRedirect(route('takedowns.track', $request));

        $this->assertNotEmpty($request->fresh()->verification_code);
        Mail::assertSent(TakedownVerificationMail::class);
    }

    /** @test */
    public function resend_is_rate_limited_to_once_per_minute(): void
    {
        Mail::fake();
        $document = $this->makeDocument();
        $this->post(route('takedowns.store', $document), $this->storeData());

        $request = TakedownRequest::first();

        // The initial submit already sent a code, so an immediate resend is throttled.
        $this->post(route('takedowns.resend', $request))
            ->assertRedirect(route('takedowns.track', $request))
            ->assertSessionHas('error');

        Mail::assertSent(TakedownVerificationMail::class, 1);
    }

    /** @test */
    public function admin_index_requires_admin(): void
    {
        $this->get(route('takedowns.index'))->assertStatus(403);

        $this->actingAsRole('admin')
            ->get(route('takedowns.index'))
            ->assertStatus(200);
    }

    /** @test */
    public function admin_index_shows_resolution_date_and_unresolved_age(): void
    {
        $now = \Illuminate\Support\Carbon::parse('2026-06-29 12:00:00');
        $this->travelTo($now);

        $document = $this->makeDocument();
        $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_PENDING,
            'created_at' => $now->copy()->subDays(5),
            'updated_at' => $now->copy()->subDays(5),
        ]));
        $document->takedownRequests()->create($this->storeData([
            'author_email' => 'mari@example.com',
            'status' => TakedownRequest::STATUS_ACCEPTED,
            'resolved_at' => $now->copy()->subDay()->setTime(9, 15),
            'created_at' => $now->copy()->subDays(10),
            'updated_at' => $now->copy()->subDay(),
        ]));

        $this->actingAsRole('admin')
            ->get(route('takedowns.index'))
            ->assertStatus(200)
            ->assertSee('Lahendatud')
            ->assertSee('Vanus')
            ->assertSee('28.06.2026 09:15')
            ->assertSee('5 päeva');
    }

    /** @test */
    public function admin_index_can_exclude_public_sector_requesters(): void
    {
        config(['takedowns.public_sector_domains' => ['politsei.ee', 'rik.ee']]);
        $document = $this->makeDocument();
        $document->takedownRequests()->create($this->storeData(['author_name' => 'Politsei Ametnik', 'author_email' => 'ametnik@politsei.ee']));
        $document->takedownRequests()->create($this->storeData(['author_name' => 'Kohtute Osakond', 'author_email' => 'Keegi@Kohtud.RIK.ee']));
        $document->takedownRequests()->create($this->storeData(['author_name' => 'Mari Maasikas', 'author_email' => 'mari@gmail.com']));
        $document->takedownRequests()->create($this->storeData(['author_name' => 'Rikki Firma', 'author_email' => 'info@rik.ee.example.com']));

        $this->assertTrue(TakedownRequest::isPublicSectorEmail('a@rik.ee'));
        $this->assertTrue(TakedownRequest::isPublicSectorEmail('a@sub.rik.ee'));
        $this->assertFalse(TakedownRequest::isPublicSectorEmail('a@rik.ee.example.com'));
        $this->assertFalse(TakedownRequest::isPublicSectorEmail('a@notrik.ee'));
        $this->assertFalse(TakedownRequest::isPublicSectorEmail(null));

        $this->actingAsRole('admin')
            ->get(route('takedowns.index'))
            ->assertStatus(200)
            ->assertSee('Politsei Ametnik')
            ->assertSee('Mari Maasikas')
            ->assertSee('(2 peidetud)');

        $this->actingAsRole('admin')
            ->get(route('takedowns.index', ['exclude_public_sector' => 1]))
            ->assertStatus(200)
            ->assertDontSee('Politsei Ametnik')
            ->assertDontSee('Kohtute Osakond')
            ->assertSee('Mari Maasikas')
            ->assertSee('Rikki Firma');
    }

    /** @test */
    public function admin_can_accept_request_with_note(): void
    {
        Mail::fake();
        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_PENDING,
        ]));

        $this->actingAsRole('admin')
            ->from(route('document', ['document' => $document->id]))
            ->post(route('takedowns.accept', $request), [
                'resolution_note' => 'Rahuldatud.',
            ])
            ->assertRedirect(route('document', ['document' => $document->id]));

        $request->refresh();
        $this->assertSame(TakedownRequest::STATUS_ACCEPTED, $request->status);
        $this->assertNotNull($request->resolved_at);
        Mail::assertSent(TakedownAcceptedMail::class);
    }

    /** @test */
    public function admin_can_accept_and_remove_document(): void
    {
        Mail::fake();
        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_PENDING,
        ]));

        $this->actingAsRole('admin')
            ->from(route('document', ['document' => $document->id]))
            ->post(route('takedowns.accept', $request), [
                'remove_document' => '1',
            ])
            ->assertRedirect(route('document', ['document' => $document->id]));

        $request->refresh();
        $this->assertSame(TakedownRequest::STATUS_ACCEPTED, $request->status);
        // Removed, not deleted: the row stays so the document is not re-ingested.
        $this->assertSame($document->id, $request->document_id);
        $this->assertTrue(Document::find($document->id)->isRemoved());
        $item = \App\Models\ReviewItem::where('document_id', $document->id)->sole();
        $this->assertSame('remove', $item->decision);
        $this->assertSame("eemaldamistaotlus #{$request->id}", $item->decision_reference);
        Mail::assertSent(TakedownAcceptedRemovedMail::class);
    }

    /** @test */
    public function admin_can_accept_by_redacting_personal_data(): void
    {
        Mail::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $document = $this->makeDocument();
        Storage::disk('r2')->put('K/kiri.txt', 'Taotleja Mari Maasikas, Tamme 5.');
        \App\Models\File::create(['document_id' => $document->id, 'name' => 'kiri.txt', 'location' => 'K/kiri.txt', 'contents' => 'Taotleja Mari Maasikas, Tamme 5.']);
        $request = $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_PENDING,
        ]));

        $this->actingAsRole('admin')
            ->from(route('document', ['document' => $document->id]))
            ->post(route('takedowns.accept', $request), [
                'action' => 'redact',
                'resolution_note' => 'Teie nimi ja aadress eemaldati dokumendist.',
                'strings' => "Mari Maasikas\nTamme 5",
            ])
            ->assertRedirect(route('document', ['document' => $document->id]))
            ->assertSessionHas('success');

        $request->refresh();
        $this->assertSame(TakedownRequest::STATUS_ACCEPTED, $request->status);
        $this->assertSame('Teie nimi ja aadress eemaldati dokumendist.', $request->resolution_note);
        $item = \App\Models\ReviewItem::where('document_id', $document->id)->sole();
        $this->assertSame('redact', $item->decision);
        $this->assertSame('takedown', $item->flags[0]['source']);
        $redaction = \App\Models\PiiRedaction::sole();
        $this->assertEqualsCanonicalizing(['Mari Maasikas', 'Tamme 5'], array_column($redaction->plan['replacements'], 'surface'));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RedactDocument::class);
        $this->assertTrue($document->fresh()->visible, 'redaction keeps the document published');
        Mail::assertSent(TakedownAcceptedMail::class);
    }

    /** @test */
    public function redacting_a_takedown_needs_a_reply_and_something_to_redact(): void
    {
        Mail::fake();
        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData(['status' => TakedownRequest::STATUS_PENDING]));

        $this->actingAsRole('admin')->from(route('document', ['document' => $document->id]))
            ->post(route('takedowns.accept', $request), ['action' => 'redact'])
            ->assertSessionHasErrors('resolution_note');
        $this->actingAsRole('admin')->from(route('document', ['document' => $document->id]))
            ->post(route('takedowns.accept', $request), ['action' => 'redact', 'resolution_note' => 'x'])
            ->assertSessionHas('error');

        $this->assertSame(TakedownRequest::STATUS_PENDING, $request->fresh()->status, 'nothing resolved when the redaction cannot run');
        Mail::assertNothingSent();
    }

    /** @test */
    public function admin_can_deny_request(): void
    {
        Mail::fake();
        $document = $this->makeDocument();
        $request = $document->takedownRequests()->create($this->storeData([
            'status' => TakedownRequest::STATUS_PENDING,
        ]));

        $this->actingAsRole('admin')
            ->from(route('document', ['document' => $document->id]))
            ->post(route('takedowns.deny', $request), [
                'resolution_note' => 'Põhjendamata.',
            ])
            ->assertRedirect(route('document', ['document' => $document->id]));

        $request->refresh();
        $this->assertSame(TakedownRequest::STATUS_DENIED, $request->status);
        Mail::assertSent(TakedownDeniedMail::class);
    }
}
