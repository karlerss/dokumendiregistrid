<?php

namespace Tests\Feature;

use App\Mail\PipelineDigestMail;
use App\Models\Document;
use App\Models\Organisation;
use App\Models\PiiExtraction;
use App\Models\PiiRedaction;
use App\Models\PipelineTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PipelineMonitorTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        config(['mail.admin.address' => 'admin@example.org']);
        $org = Organisation::create(['name' => 'SOM', 'slug' => 'som', 'registry_base_uri' => 'https://example.org/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'url' => 'https://example.org/1', 'original_id' => '1',
            'title' => 'Private title', 'reference' => 'R', 'registration_date' => '2024-01-01',
            'type' => 'Kiri', 'restriction' => 'Avalik',
        ]);
    }

    private function task(string $status, array $data = []): PipelineTask
    {
        return PipelineTask::create($data + [
            'task_key' => bin2hex(random_bytes(32)),
            'document_id' => $this->doc->id, 'kind' => 'coverage', 'status' => $status,
            'attempts' => 1, 'available_at' => now()->subHours(4), 'error' => 'Private error',
        ]);
    }

    public function test_monitor_requires_compliance_access_and_never_renders_private_data(): void
    {
        $this->get('/haldus/torustik')->assertForbidden();
        $this->actingAsRole('user')->get('/haldus/torustik')->assertForbidden();
        $review = $this->task('review', ['kind' => 'Private kind', 'attempts' => 9]);
        $this->task('retry', ['kind' => 'file', 'file_id' => -5]);
        PiiExtraction::create([
            'document_id' => $this->doc->id, 'model' => 'Private model', 'prompt_version' => 1,
            'schema_version' => 1, 'status' => 'pending', 'started_at' => now(), 'summary' => 'Private summary',
        ]);
        PiiRedaction::create([
            'document_id' => $this->doc->id, 'applied_by' => 'Private user', 'plan' => ['Private plan'],
            'text_status' => 'applied', 'files_status' => 'partially_applied',
        ]);
        DB::table('pipeline_runs')->insert([
            'document_id' => $this->doc->id, 'revision_id' => 1, 'status' => 'failed',
            'actor' => 'Private user', 'inputs' => '{"text":"Private text"}',
        ]);

        foreach (['admin', 'regulator'] as $role) {
            $this->actingAsRole($role)->get(route('pipeline.index'))->assertOk()
                ->assertSee(route('pii.show', $this->doc->id))->assertDontSee('Private')
                ->assertSee('Töötlemise ülevaade')->assertSee('Vajab läbivaatamist')
                ->assertSee('Ekstraktsioonid')->assertSee('Osaliselt rakendatud')->assertSee('Töövood')
                ->assertViewHas('counts', fn ($counts) => $counts['review'] === 1 && $counts['retry'] === 1 && $counts['exhausted'] === 1)
                ->assertViewHas('history', fn ($history) => $history['Ekstraktsioonid']['running'] === 1
                    && $history['Redigeerimised']['partial'] === 1 && $history['Töövood']['failed'] === 1)
                ->assertViewHas('tasks', fn ($tasks) => $tasks->count() === 1 && $tasks->first()->id === $review->id);
        }
        $this->get(route('pipeline.index', ['state' => 'retry']))->assertOk()->assertSee('Fail #-5');
        $this->get(route('pipeline.index', ['state' => 'exhausted', 'document' => $this->doc->id]))->assertOk()
            ->assertSee('Dokument #'.$this->doc->id)->assertDontSee('Fail #-5')->assertDontSee('Töötlemise ajalugu');
        $this->get(route('pipeline.index', ['state' => 'all', 'document' => $this->doc->id + 1]))->assertOk()
            ->assertSee('Selles valikus töid pole.');
        $this->get(route('pipeline.index', ['state' => 'Private filter']))->assertNotFound();
        $this->get(route('pipeline.index', ['document' => 'not-a-number']))->assertNotFound();
        $this->assertNull($review->fresh()->notified_at);
        $this->get(route('pii.index'))->assertOk()->assertSee(route('pipeline.index'));
    }

    public function test_digest_matches_stalled_and_review_filter_and_does_not_change_task_activity(): void
    {
        $old = now()->subHours(3)->startOfSecond();
        $review = $this->task('review', ['kind' => 'Private kind']);
        $stalled = $this->task('running', ['updated_at' => $old]);
        $queued = $this->task('queued', ['updated_at' => $old]);
        $overdue = $this->task('retry', ['updated_at' => $old]);
        $this->task('pending', ['updated_at' => $old, 'available_at' => now()->addDay()]);
        $this->task('retry', ['updated_at' => $old, 'available_at' => now()->subMinutes(30)]);
        $this->task('running');
        $this->task('done', ['updated_at' => $old]);
        $this->task('superseded', ['updated_at' => $old]);

        $this->actingAsRole('admin')->get(route('pipeline.index'))->assertOk()
            ->assertViewHas('counts', fn ($counts) => $counts['stalled'] === 3 && $counts['attention'] === 4);
        $this->artisan('pipeline:notify')->assertSuccessful();
        $this->artisan('pipeline:notify')->assertSuccessful();
        Mail::assertSent(PipelineDigestMail::class, 1);
        Mail::assertSent(PipelineDigestMail::class, function (PipelineDigestMail $mail) use ($review) {
            $body = $mail->render();
            $this->assertStringNotContainsString('Private', $body);
            $this->assertStringContainsString(route('pipeline.index'), $body);
            $this->assertStringContainsString('#'.$review->id, $body);

            return $mail->hasTo('admin@example.org');
        });
        $this->assertEqualsCanonicalizing([$review->id, $stalled->id, $queued->id, $overdue->id],
            PipelineTask::whereNotNull('notified_at')->pluck('id')->all());
        $this->assertTrue($stalled->fresh()->updated_at->equalTo($old));
        $this->task('review');
        $this->artisan('pipeline:notify')->assertSuccessful();
        Mail::assertSent(PipelineDigestMail::class, 2);
    }

    public function test_missing_recipient_and_overlapping_notification_leave_tasks_eligible(): void
    {
        $this->artisan('pipeline:notify')->assertSuccessful();
        $review = $this->task('review');
        config(['mail.admin.address' => null]);
        $this->artisan('pipeline:notify')->assertSuccessful();
        config(['mail.admin.address' => 'admin@example.org']);
        Cache::lock('pipeline:notify', 300)->get(fn () => $this->artisan('pipeline:notify')->assertSuccessful()->run());
        Mail::assertNothingSent();
        $this->assertNull($review->fresh()->notified_at);
    }

    public function test_delivery_failure_keeps_tasks_pending_without_logging_transport_details(): void
    {
        $review = $this->task('review');
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andThrow(new \RuntimeException('Private SMTP diagnostics'));
        $this->artisan('pipeline:notify')->assertFailed()
            ->doesntExpectOutputToContain('Private')->expectsOutputToContain('Notifications remain pending');
        $this->assertNull($review->fresh()->notified_at);
    }

    public function test_stalled_work_escalating_during_delivery_remains_eligible_for_review_notification(): void
    {
        $task = $this->task('running', ['updated_at' => now()->subHours(3)]);
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andReturnUsing(function () use ($task) {
            $task->update(['status' => 'review']);
        });

        $this->artisan('pipeline:notify')->assertSuccessful();
        $this->assertNull($task->fresh()->notified_at);
    }

    public function test_tasks_are_paged_and_only_issues_in_each_digest_are_acknowledged(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->task('review');
        }
        $this->actingAsRole('regulator')->get(route('pipeline.index', ['state' => 'review']))
            ->assertOk()->assertSee('Järgmine leht')->assertViewHas('tasks', fn ($tasks) => $tasks->count() === 30);
        $this->get(route('pipeline.index', ['state' => 'review', 'page' => 2]))
            ->assertOk()->assertSee('Eelmine leht')->assertViewHas('tasks', fn ($tasks) => $tasks->count() === 21);
        $this->artisan('pipeline:notify')->assertSuccessful();
        $this->assertSame(1, PipelineTask::whereNull('notified_at')->count());
        $this->artisan('pipeline:notify')->assertSuccessful();
        $this->assertSame(0, PipelineTask::whereNull('notified_at')->count());
        Mail::assertSent(PipelineDigestMail::class, 2);
        Mail::assertSent(PipelineDigestMail::class, fn ($mail) => count($mail->issues) === 50);
        Mail::assertSent(PipelineDigestMail::class, fn ($mail) => count($mail->issues) === 1);
    }
}
