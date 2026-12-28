<?php

namespace Tests\Feature;

use App\Application\Publication\PublishRedaction;
use App\Application\Publication\StorageJournal;
use App\Application\Publication\VerifyExposure;
use App\Application\Redaction\VerifyRedaction;
use App\Domain\Documents\ObjectStore;
use App\Jobs\RedactDocument;
use App\Lib\Compliance\AutoRedaction;
use App\Lib\Compliance\Decider;
use App\Lib\Compliance\DecisionException;
use App\Lib\Compliance\ReviewQueue;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Contexts;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\Redactor;
use App\Models\ComplianceAction;
use App\Models\Document;
use App\Models\File;
use App\Models\Organisation;
use App\Models\PiiExtraction;
use App\Models\PiiRedaction;
use App\Models\RedactionFile;
use App\Models\ReviewItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicationRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const SOURCE = 'Kiri. Mari Maasikas palub saata vastuse.';

    private Document $doc;

    private File $file;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config([
            'app.url' => 'https://portal.test', 'filesystems.disks.r2.url' => 'https://assets.test',
            'services.cloudflare.zone_id' => 'zone', 'services.cloudflare.api_token' => 'fake',
        ]);
        Http::preventStrayRequests();
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://registry.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Mari Maasikas', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://registry.test/doc', 'visible' => true,
        ]);
        Storage::disk('r2')->put('origin/letter.txt', self::SOURCE);
        $this->file = $this->doc->files()->create([
            'name' => 'letter.txt', 'location' => 'origin/letter.txt', 'contents' => self::SOURCE,
        ]);
    }

    private function decision(bool $manual = false): PiiRedaction
    {
        $item = app(ReviewQueue::class)->flag($this->doc, null, 'letter', 1);
        app(Decider::class)->execute($item, 'redact', 'review', null, 'reviewer', [
            'strings' => ['Mari Maasikas'], 'manual' => $manual,
        ]);

        return PiiRedaction::sole();
    }

    private function job(): RedactDocument
    {
        Queue::assertPushed(RedactDocument::class, 1);

        return Queue::pushed(RedactDocument::class)->sole();
    }

    public function test_interruption_after_origin_deletion_resumes_same_transition_and_replay_is_idempotent(): void
    {
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);
        $fault = new class(app(ObjectStore::class)) implements ObjectStore
        {
            private bool $armed = true;

            public function __construct(private ObjectStore $actual)
            {
            }

            public function write(string $key, string $bytes, bool $private): void
            {
                $this->actual->write($key, $bytes, $private);
            }

            public function delete(string $key, bool $private): void
            {
                $this->actual->delete($key, $private);
                if (! $private && $this->armed) {
                    $this->armed = false;
                    throw new \RuntimeException('Interrupted after remote delete');
                }
            }
        };
        $this->app->instance(ObjectStore::class, $fault);
        $row = $this->decision();
        $job = $this->job();
        try {
            $job->handle(app(Redactor::class));
            $this->fail('The deletion was interrupted.');
        } catch (\RuntimeException) {
            $this->assertSame('interrupted', $row->fresh()->decision->outcome);
        }
        Storage::disk('r2')->assertMissing($this->file->location);
        $this->assertSame(self::SOURCE, Storage::disk('r2_private')->get($this->file->location));
        $this->assertNull($this->doc->fresh()->activePiiRedaction());
        $this->assertDatabaseHas('publication_operations', ['operation' => 'delete', 'status' => 'failed']);
        $promotion = DB::table('publication_operations')->where('operation', 'promote')->sole();
        $this->assertSame('done', $promotion->status);
        $this->artisan('redaction:generate', ['redaction' => $row->id, '--force' => true])->assertFailed();
        $this->artisan('redaction:verify', ['redaction' => $row->id, '--force' => true])->assertFailed();
        $this->assertSame(2, RedactionFile::count());

        $job->handle(app(Redactor::class));
        $this->assertSame('published', $row->fresh()->decision->outcome);
        $this->assertSame($promotion->location, $this->file->fresh()->redacted_location);
        $this->assertStringNotContainsString('Mari Maasikas', Storage::disk('r2')->get($promotion->location));
        $this->assertDatabaseHas('publication_operations', ['operation' => 'delete', 'status' => 'done', 'attempts' => 2]);
        $job->handle(app(Redactor::class));
        app(PublishRedaction::class)->run($row);
        $this->assertSame(1, ComplianceAction::where('effect', 'revision_published')->count());
        $this->assertDatabaseHas('pipeline_steps', ['stage' => 'publish', 'status' => 'failed']);
        $this->assertSame(['generate', 'verify', 'publish'], DB::table('pipeline_steps')->where('status', 'done')->orderBy('id')->pluck('stage')->all());
        $this->assertSame(1, DB::table('publication_operations')->where('operation', 'promote')->sole()->attempts);
        $this->assertSame([$promotion->location], Storage::disk('r2')->allFiles());
        $this->assertSame(2, RedactionFile::count());
        Http::assertSentCount(1);
    }

    public function test_new_human_keep_supersedes_queued_redaction_before_storage_changes(): void
    {
        $row = $this->decision();
        $next = app(ReviewQueue::class)->flag($this->doc, null, 'letter', 1, 'subsequent review');
        app(Decider::class)->execute($next, 'keep', 'new evidence', null, 'reviewer');
        $this->job()->handle(app(Redactor::class));
        $this->assertSame('failed', $row->fresh()->text_status);
        $this->assertNotNull($row->fresh()->decision->superseded_at);
        $this->assertSame(ReviewItem::DECISION_KEEP, $next->fresh()->decision);
        $this->assertDatabaseCount('publication_operations', 0);
        $this->assertDatabaseCount('redaction_files', 0);
        Storage::disk('r2')->assertExists($this->file->location);
    }

    public function test_policy_turned_off_after_queueing_cannot_publish_or_reopen_an_unrelated_item(): void
    {
        config(['compliance.auto_redact_after_days' => 1]);
        $extraction = $this->doc->piiExtractions()->create([
            'status' => PiiExtraction::STATUS_DONE, 'model' => 'fake', 'prompt_version' => Extractor::PROMPT_VERSION,
            'schema_version' => 1, 'matter' => 'OTHER', 'public_interest' => 'HIGH', 'summary' => 'Kontakt',
        ]);
        $extraction->subjects()->create([
            'document_id' => $this->doc->id, 'name' => 'Mari Maasikas', 'context' => Contexts::PRIVATE_PERSON_APPLICANT,
            'surface_forms' => [['text' => 'Mari Maasikas', 'in' => ['body:1']]],
            'identifiers' => [['type' => 'EMAIL', 'value' => 'mari@example.test', 'nature' => 'PRIVATE', 'verified' => true]],
        ]);
        app(Assessor::class)->assess($this->doc)->forceFill(['created_at' => now()->subDays(3)])->save();
        $result = app(AutoRedaction::class)->run(true);
        $this->assertSame(1, $result['counts']['redact']);
        $row = PiiRedaction::sole();
        $origin = $row->decision->review_item_id;
        // A later review item for the same document must not absorb the job's failure.
        $other = ReviewItem::findOrFail($origin)->replicate();
        $other->save();
        config(['compliance.auto_redact_after_days' => 0]);

        $this->job()->handle(app(Redactor::class));
        $this->assertSame('failed', $row->fresh()->decision->outcome);
        $this->assertSame(ReviewItem::STATUS_OPEN, ReviewItem::findOrFail($origin)->status);
        $this->assertSame(ReviewItem::STATUS_DECIDED, $other->fresh()->status);
        $this->assertSame($origin, ComplianceAction::where('effect', 'redaction_failed')->sole()->review_item_id);
        $this->assertDatabaseCount('publication_operations', 0);
        Storage::disk('r2')->assertExists($this->file->location);
    }

    private function verified(): PiiRedaction
    {
        $row = $this->decision(true);
        $this->artisan('redaction:generate', ['redaction' => $row->id])->assertSuccessful();
        $this->artisan('redaction:verify', ['redaction' => $row->id])->assertSuccessful();

        return $row;
    }

    public function test_changed_source_bytes_at_original_key_block_publication(): void
    {
        $row = $this->verified();
        Storage::disk('r2')->put($this->file->location, 'Changed source');
        try {
            app(PublishRedaction::class)->run($row);
            $this->fail('Publication must recheck the original bytes.');
        } catch (DecisionException) {
            $this->assertDatabaseCount('publication_operations', 0);
            $this->assertNull($row->fresh()->applied_at);
            $this->assertSame('Changed source', Storage::disk('r2')->get($this->file->location));
        }
    }

    public function test_tampering_with_verified_private_candidate_blocks_promotion(): void
    {
        $row = $this->verified();
        $candidate = RedactionFile::where('file_id', $this->file->id)->sole();
        Storage::disk('r2_private')->put($candidate->candidate_location, self::SOURCE);
        try {
            app(PublishRedaction::class)->run($row);
            $this->fail('Publication must recheck the private candidate bytes.');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('publication_operations', 0);
            $this->assertNull($row->fresh()->applied_at);
            $this->assertSame([$this->file->location], Storage::disk('r2')->allFiles());
        }
    }

    public function test_replaying_publication_of_an_explicit_failure_cannot_create_duplicate_audit_entries(): void
    {
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);
        $row = $this->verified();
        $candidate = RedactionFile::where('file_id', $this->file->id)->sole();
        Storage::disk('r2_private')->put($candidate->candidate_location, self::SOURCE);
        $this->assertFalse(app(VerifyRedaction::class)->run($row, $this->file->id, true)->passed);
        $publisher = app(PublishRedaction::class);
        $publisher->run($row);
        $this->assertTrue($this->file->fresh()->isWithheld());
        $publisher->run($row);
        $this->assertSame(1, ComplianceAction::where('effect', 'revision_published')->count());
        $this->assertSame(1, DB::table('publication_operations')->where('operation', 'delete')->sole()->attempts);
    }

    public function test_changed_private_original_cannot_be_restored_over_a_verified_publication(): void
    {
        Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true])]);
        $row = $this->decision();
        $this->job()->handle(app(Redactor::class));
        $copy = $this->file->fresh()->redacted_location;
        Storage::disk('r2_private')->put($this->file->fresh()->original_private_location, 'Changed original');
        try {
            app(Redactor::class)->revert($row, 'reviewer');
            $this->fail('The private original must be intact before revert.');
        } catch (DecisionException) {
            $this->assertSame($row->id, $this->doc->fresh()->activePiiRedaction()?->id);
            Storage::disk('r2')->assertExists($copy);
            Storage::disk('r2')->assertMissing($this->file->location);
            $this->assertDatabaseMissing('publication_operations', ['operation' => 'restore']);
        }
    }

    public function test_failed_purge_remains_open_until_retry_and_retired_copy_is_probed_after_revert(): void
    {
        Http::fake([
            'api.cloudflare.com/*' => Http::sequence()->pushStatus(503)->push(['success' => true])->push(['success' => true]),
            'portal.test/*' => Http::response('', 200),
            'assets.test/*' => fn ($request) => Http::response('', Storage::disk('r2')->exists(ltrim(parse_url($request->url(), PHP_URL_PATH), '/')) ? 206 : 404),
        ]);
        $row = $this->decision();
        $this->job()->handle(app(Redactor::class));
        $copy = $this->file->fresh()->redacted_location;
        $purge = DB::table('publication_operations')->where('operation', 'purge')->sole();
        $this->assertSame('failed', $purge->status);
        $checker = app(VerifyExposure::class);
        $this->assertTrue($checker->run($this->doc)['follow_up']);
        app(StorageJournal::class)->retryPurge($purge);
        $this->assertFalse($checker->run($this->doc)['follow_up']);
        app(Redactor::class)->revert($row, 'reviewer');
        $report = $checker->run($this->doc);
        $objects = collect($report['objects'])->keyBy('key');
        $this->assertSame('absent', $objects[$copy]['outcome']);
        $this->assertSame('served', $objects[$this->file->location]['outcome']);
        $this->assertFalse($report['follow_up']);
    }
}
