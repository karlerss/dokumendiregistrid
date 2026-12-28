<?php

namespace Tests\Feature;

use App\Application\Pipeline\Automation;
use App\Application\Pipeline\PublicationChecks;
use App\Application\Redaction\RedactFile;
use App\Application\Redaction\VerifyRedaction;
use App\Domain\Documents\ObjectStore;
use App\Lib\Compliance\Decider;
use App\Lib\Compliance\ReviewQueue;
use App\Lib\Pii\Redactor;
use App\Models\ComplianceAction;
use App\Models\Document;
use App\Models\File;
use App\Models\Organisation;
use App\Models\PiiRedaction;
use App\Models\PipelineTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PublicationChecksTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    private File $failed;

    private File $live;

    private bool $offline = true;

    private int $pdfCalls = 0;

    private bool $edgeDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config([
            'app.url' => 'https://portal.test', 'filesystems.disks.r2.url' => 'https://assets.test',
            'services.cloudflare.zone_id' => 'test', 'services.cloudflare.api_token' => 'token',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'api.cloudflare.com/*' => Http::response(['success' => true]),
            'portal.test/*' => fn () => Http::response('', $this->doc->fresh()->isRemoved() ? 410 : 200),
            'assets.test/*' => function ($request) {
                $key = rawurldecode(ltrim(parse_url($request->url(), PHP_URL_PATH), '/'));

                return Http::response('', $this->edgeDown ? 503 : (Storage::disk('r2')->exists($key) ? 206 : 404));
            },
        ]);
        Process::fake(function ($process) {
            $this->pdfCalls++;
            if ($this->offline) {
                return Process::result(exitCode: 1);
            }
            if ($process->command[2] === '--verify') {
                return Process::result(json_encode(['verified' => true, 'pages' => 1]));
            }
            file_put_contents($process->command[3], '%PDF successful retry');

            return Process::result(json_encode([
                'verified' => true, 'pages' => 1, 'hits' => ['Mari Maasikas' => 1],
                'evidence' => [['regions' => [[0, 0, 10, 10]]]],
            ]));
        });
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://registry.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Mari Maasikas', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://registry.test/doc', 'visible' => true,
        ]);
        $this->failed = $this->file('secret.pdf');
        $this->live = $this->file('letter.txt');
        $this->file('signature.asice');
    }

    private function file(string $name): File
    {
        $contents = 'Mari Maasikas';
        Storage::disk('r2')->put($name, $contents);

        return $this->doc->files()->create(['location' => $name, 'name' => $name, 'contents' => $contents]);
    }

    private function publish(): PiiRedaction
    {
        $item = app(ReviewQueue::class)->flag($this->doc, null, 'letter', 1);
        app(Decider::class)->execute($item, 'redact', 'review', null, 'reviewer', ['strings' => ['Mari Maasikas']]);
        $row = PiiRedaction::sole();
        app(Redactor::class)->execute($row);
        $this->assertSame(PiiRedaction::STATUS_PARTIAL, $row->fresh()->files_status);
        $this->assertTrue($this->failed->fresh()->isWithheld());

        return $row->fresh();
    }

    public function test_discovery_recovers_missing_file_tasks_in_bounded_batches_without_rescheduling_reviews_or_previews(): void
    {
        $preview = $this->file('preview.pdf');
        $first = $this->file('first.pdf');
        $second = $this->file('second.pdf');
        $row = $this->publish();
        $review = PipelineTask::where('kind', 'file')->where('file_id', $this->failed->id)->sole();
        $review->update(['status' => 'review', 'attempts' => 3]);
        PipelineTask::where('kind', 'file')->where('id', '!=', $review->id)->delete();
        $this->offline = false;
        app(RedactFile::class)->run($row, $preview->id, true);
        $calls = $this->pdfCalls;
        $keys = [];
        foreach ([$first, $second] as $file) {
            $keys[] = PipelineTask::key($this->doc->id, $row->revision_id, 'file', "file:{$row->id}:{$file->id}");
            $this->artisan('pipeline:coordinate', ['--limit' => 1])->assertSuccessful();
            $this->assertEqualsCanonicalizing($keys, PipelineTask::where('kind', 'file')
                ->where('id', '!=', $review->id)->pluck('task_key')->all());
        }
        $this->artisan('pipeline:coordinate')->assertSuccessful();
        $this->assertSame(3, PipelineTask::where('kind', 'file')->count());
        $this->assertSame('review', $review->fresh()->status);
        $this->assertSame(3, $review->fresh()->attempts);
        $this->assertDatabaseMissing('pipeline_tasks', ['kind' => 'file', 'file_id' => $preview->id]);
        $this->assertSame($calls, $this->pdfCalls);
        $this->assertTrue($first->fresh()->isWithheld());
    }

    public function test_discovery_skips_staged_superseded_reverting_and_already_served_files(): void
    {
        $row = $this->publish();
        PipelineTask::where('kind', 'file')->delete();
        $skip = function () {
            $this->artisan('pipeline:coordinate')->assertSuccessful();
            $this->assertDatabaseMissing('pipeline_tasks', ['kind' => 'file']);
        };
        $head = DB::table('document_heads')->where('document_id', $this->doc->id);
        $head->update(['current_id' => $row->revision_id + 1]);
        $skip();
        $head->update(['current_id' => $row->revision_id, 'transition' => 'revert:'.$row->id]);
        $skip();
        $head->update(['transition' => null]);
        $row->decision->update(['superseded_at' => now()]);
        $skip();
        $row->decision->update(['superseded_at' => null]);
        $row->update(['revert_requested_at' => now()]);
        $skip();
        $row->update(['revert_requested_at' => null, 'reverted_at' => now()]);
        $skip();
        $row->update(['reverted_at' => null]);
        $this->failed->fresh()->update(['redacted_location' => 'new/copy.pdf']);
        $skip();
        $this->failed->fresh()->update(['redacted_location' => null]);
        $this->artisan('pipeline:coordinate')->assertSuccessful();
        $this->assertSame($this->failed->id, PipelineTask::where('kind', 'file')->sole()->file_id);
    }

    public function test_retry_only_promotes_the_failed_file_and_does_not_publish_other_pending_candidates(): void
    {
        $row = $this->publish();
        $task = PipelineTask::where('kind', 'file')->sole();
        $this->assertSame($this->failed->id, $task->file_id);
        $this->assertSame(1, PipelineTask::where('kind', 'exposure')->count());
        $original = $this->live->fresh()->redacted_location;
        $pending = app(RedactFile::class)->run($row, $this->live->id, true);
        $this->assertTrue(app(VerifyRedaction::class)->run($row, $this->live->id)->passed);
        $this->offline = false;
        $checks = app(PublicationChecks::class);
        $this->assertSame('done', $checks->file($task));
        $this->assertSame('%PDF successful retry', Storage::disk('r2')->get($this->failed->fresh()->redacted_location));
        $this->assertSame($original, $this->live->fresh()->redacted_location);
        $this->assertNull($pending->fresh()->public_location);
        $this->assertSame('private', $pending->fresh()->publication_status);
        $this->assertSame(PiiRedaction::STATUS_APPLIED, $row->fresh()->files_status);
        $this->assertSame('superseded', $checks->file($task));
        $this->assertSame(3, $this->pdfCalls);
        $this->assertSame(2, PipelineTask::where('kind', 'exposure')->count());
        $this->assertSame(2, DB::table('publication_operations')->where('operation', 'promote')->count());
        $this->assertSame(1, ComplianceAction::where('effect', 'file_republished')->count());
    }

    public function test_an_operator_preview_of_the_failed_attachment_is_never_an_automatic_publication(): void
    {
        $row = $this->publish();
        $task = PipelineTask::where('kind', 'file')->sole();
        $this->offline = false;
        $preview = app(RedactFile::class)->run($row, $this->failed->id, true);
        $this->assertTrue(app(VerifyRedaction::class)->run($row, $this->failed->id)->passed);
        $this->assertSame('review', app(PublicationChecks::class)->file($task));
        $this->assertSame(3, $this->pdfCalls);
        $this->assertNull($preview->fresh()->public_location);
        $this->assertTrue($this->failed->fresh()->isWithheld());
        Storage::disk('r2')->assertMissing($this->failed->location);
    }

    public function test_resuming_verified_work_does_not_repeat_the_converter_or_release_another_failed_file(): void
    {
        $other = $this->file('separate.pdf');
        $row = $this->publish();
        $task = PipelineTask::where('kind', 'file')->where('file_id', $this->failed->id)->sole();
        $this->offline = false;
        $candidate = app(RedactFile::class)->run($row, $this->failed->id, true, retryTaskId: $task->id);
        $this->assertTrue(app(VerifyRedaction::class)->run($row, $this->failed->id)->passed);
        $this->assertSame('done', app(PublicationChecks::class)->file($task));
        $this->assertSame(4, $this->pdfCalls);
        $this->assertSame($candidate->fresh()->public_location, $this->failed->fresh()->redacted_location);
        $this->assertTrue($other->fresh()->isWithheld());
        $this->assertSame(PiiRedaction::STATUS_PARTIAL, $row->fresh()->files_status);
        $this->assertSame(2, PipelineTask::where('kind', 'file')->count());
    }

    public function test_failed_retry_keeps_one_task_and_original_private(): void
    {
        $this->publish();
        $task = PipelineTask::where('kind', 'file')->sole();
        $checks = app(PublicationChecks::class);
        $this->assertSame('retry', $checks->file($task));
        $this->assertSame('retry', $checks->file($task));
        $this->assertSame(1, PipelineTask::where('kind', 'file')->count());
        $this->assertSame(1, PipelineTask::where('kind', 'exposure')->count());
        $this->assertSame(3, $this->pdfCalls);
        $this->assertTrue($this->failed->fresh()->isWithheld());
        Storage::disk('r2')->assertMissing($this->failed->location);
        $this->assertSame(1, DB::table('publication_operations')->where('operation', 'promote')->count());
    }

    public function test_interruption_after_promotion_reuses_the_verified_candidate_and_destination(): void
    {
        $this->publish();
        $task = PipelineTask::where('kind', 'file')->sole();
        $this->offline = false;
        $fault = new class(app(ObjectStore::class)) implements ObjectStore
        {
            private bool $armed = true;

            public function __construct(private ObjectStore $actual)
            {
            }

            public function write(string $key, string $bytes, bool $private): void
            {
                $this->actual->write($key, $bytes, $private);
                if (! $private && $this->armed) {
                    $this->armed = false;
                    throw new \RuntimeException('Interrupted after promotion');
                }
            }

            public function delete(string $key, bool $private): void
            {
                $this->actual->delete($key, $private);
            }
        };
        $this->app->instance(ObjectStore::class, $fault);
        $runner = app(Automation::class);
        $runner->dispatch(10);
        $runner->run($task->id, $task->fresh()->claim);
        $this->assertSame('retry', $task->fresh()->status);
        $this->assertTrue($this->failed->fresh()->isWithheld());
        $dest = DB::table('publication_operations')->where('operation', 'promote')->where('status', 'failed')->sole()->location;
        $this->travel(6)->minutes();
        $runner->dispatch(10);
        $runner->run($task->id, $task->fresh()->claim);
        $this->assertSame('done', $task->fresh()->status);
        $this->assertSame(2, $task->fresh()->attempts);
        $this->assertSame($dest, $this->failed->fresh()->redacted_location);
        $this->assertSame(3, $this->pdfCalls);
        $this->assertSame(2, DB::table('publication_operations')->where('operation', 'promote')->count());
        $this->assertNull(DB::table('document_heads')->where('document_id', $this->doc->id)->value('transition'));
    }

    public function test_tampered_plan_private_bytes_and_misdirected_tasks_cannot_release_an_original(): void
    {
        $row = $this->publish();
        $task = PipelineTask::where('kind', 'file')->sole();
        $checks = app(PublicationChecks::class);
        $wrong = clone $task;
        $wrong->file_id = $this->live->id;
        $this->assertSame('superseded', $checks->file($wrong));
        $this->offline = false;
        Storage::disk('r2_private')->put($this->failed->location, 'corrupted');
        $this->assertSame('review', $checks->file($task));
        $row->update(['plan' => array_merge($row->plan, ['replacements' => []])]);
        $this->assertSame('superseded', $checks->file($task));
        $this->assertSame(1, $this->pdfCalls);
        $this->assertTrue($this->failed->fresh()->isWithheld());
    }

    public function test_exposure_rechecks_current_and_retired_keys_after_publication_revert_and_removal(): void
    {
        $row = $this->publish();
        $checks = app(PublicationChecks::class);
        $exposure = PipelineTask::where('kind', 'exposure')->sole();
        $job = PipelineTask::where('kind', 'file')->sole();
        $this->edgeDown = true;
        $this->assertSame('retry', $checks->exposure($exposure));
        $this->edgeDown = false;
        $this->assertSame('done', $checks->exposure($exposure));
        $copy = $this->live->fresh()->redacted_location;
        app(Redactor::class)->revert($row, 'reviewer');
        $restore = PipelineTask::where('kind', 'exposure')->latest('id')->firstOrFail();
        $this->assertNotSame($exposure->id, $restore->id);
        $this->assertSame('done', $checks->exposure($restore));
        $this->assertSame('superseded', $checks->file($job));
        Storage::disk('r2')->assertMissing($copy);
        $item = app(ReviewQueue::class)->flag($this->doc->fresh(), null, 'letter', 1);
        app(Decider::class)->execute($item, 'remove', 'permanent removal', null, 'reviewer');
        $removal = PipelineTask::where('kind', 'exposure')->sole();
        $this->assertNull($removal->revision_id);
        $this->assertSame('done', $checks->exposure($removal));
        $this->assertSame('superseded', $checks->file($job));
        $this->assertSame('superseded', $checks->exposure($restore));
        $this->assertDatabaseCount('redaction_files', 0);
        $this->assertStringNotContainsString('secret.pdf', json_encode(ComplianceAction::where('effect', 'exposure_checked')->get()));
    }
}
