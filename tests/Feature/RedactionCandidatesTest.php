<?php

namespace Tests\Feature;

use App\Application\Decisions\RecordDecision;
use App\Application\Documents\Revisions;
use App\Application\Publication\PublishRedaction;
use App\Application\Redaction\BuildRedactionPlan;
use App\Application\Redaction\RedactFile;
use App\Application\Redaction\RedactText;
use App\Application\Redaction\VerifyRedaction;
use App\Lib\Compliance\ReviewQueue;
use App\Models\Document;
use App\Models\Organisation;
use App\Models\PiiRedaction;
use App\Models\RedactionFile;
use App\Models\RedactionVerification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RedactionCandidatesTest extends TestCase
{
    use RefreshDatabase;

    private function decision(string $first = 'letter.txt'): PiiRedaction
    {
        Storage::fake('r2');
        Storage::fake('r2_private');
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://example.test/']);
        $doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Mari Maasikas', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://example.test/doc',
        ]);
        foreach ([$first, 'other.txt'] as $name) {
            $contents = 'Mari Maasikas, Mari Maasikasele';
            Storage::disk('r2')->put($name, $contents);
            $doc->files()->create([
                'location' => $name, 'name' => $name, 'contents' => $contents,
                'html' => '<p>Mari Maa<b>si</b>kas</p>',
            ]);
        }
        $item = app(ReviewQueue::class)->flag($doc, null, 'letter', 1);
        $revision = app(Revisions::class)->current($doc);
        $plan = app(BuildRedactionPlan::class)->run($revision, strings: ['Mari Maasikas']);
        $decision = app(RecordDecision::class)->run($revision, $item, 'redact', 'reviewer', 'review', 'human', $plan);

        return PiiRedaction::create([
            'revision_id' => $revision->id, 'decision_id' => $decision->id,
            'document_id' => $doc->id, 'plan' => $plan, 'applied_by' => 'reviewer',
        ]);
    }

    public function test_private_generation_verification_and_retry_one_file_do_not_publish(): void
    {
        $row = $this->decision();
        $id = $row->document->files->first()->id;
        $args = ['redaction' => $row->id, '--file' => $id];
        $this->artisan('redaction:verify', $args)->assertFailed();
        $this->artisan('redaction:generate', $args)->assertSuccessful();
        $candidate = RedactionFile::sole();
        $this->assertSame($id, $candidate->file_id);
        $this->assertSame('[eemaldatud], [eemaldatud]', Storage::disk('r2_private')->get($candidate->candidate_location));
        $this->assertSame(0, RedactionVerification::count());
        $this->artisan('redaction:verify', $args)->assertSuccessful();
        $this->assertTrue(RedactionVerification::sole()->passed);
        $this->artisan('redaction:generate', $args)->assertSuccessful();
        $this->assertSame($candidate->id, RedactionFile::sole()->id);
        $this->artisan('redaction:verify', $args + ['--force' => true])->assertSuccessful();
        $this->assertSame(2, RedactionVerification::count());
        $this->assertEqualsCanonicalizing(['letter.txt', 'other.txt'], Storage::disk('r2')->allFiles());
        $this->assertSame('Mari Maasikas', $row->document()->first()->title);
        $this->assertNull($row->fresh()->applied_at);
    }

    public function test_changed_private_bytes_cannot_reuse_passing_verification(): void
    {
        $row = $this->decision();
        $id = $row->document->files->first()->id;
        $candidate = app(RedactFile::class)->run($row, $id);
        $verify = app(VerifyRedaction::class);
        $this->assertTrue($verify->run($row, $id)->passed);
        Storage::disk('r2_private')->put($candidate->candidate_location, 'Mari Maasikas');
        try {
            $verify->verified($row, $id);
            $this->fail('A changed candidate cannot pass');
        } catch (\RuntimeException) {
            $this->assertFalse($verify->run($row, $id)->passed);
        }
        $this->assertTrue($verify->failed($row, $id));
        $retry = app(RedactFile::class)->run($row, $id, true);
        $this->assertNotSame($candidate->id, $retry->id);
        $this->assertFalse($verify->failed($row, $id));
        $this->assertTrue($verify->run($row, $id)->passed);
        $this->assertSame($retry->id, $verify->verified($row, $id)->id);
    }

    public function test_independent_pdf_recheck_never_reuses_a_failed_report_or_changes_public_keys(): void
    {
        $row = $this->decision('letter.pdf');
        $id = $row->document->files->first()->id;
        $calls = 0;
        Process::fake(function ($process) use (&$calls) {
            $calls++;
            if ($process->command[2] === '--verify') {
                $this->assertSame('%PDF candidate', file_get_contents($process->command[3]));
                $request = json_decode(file_get_contents($process->command[4]), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame([[0, 0, 10, 10]], $request['evidence'][0]['regions']);

                return Process::result(json_encode(['verified' => $calls === 2, 'pages' => 1]));
            }
            file_put_contents($process->command[3], '%PDF candidate');

            return Process::result(json_encode([
                'verified' => true, 'pages' => 1, 'hits' => ['Mari Maasikas' => 2],
                'evidence' => [['regions' => [[0, 0, 10, 10]]]],
            ]));
        });

        $candidate = app(RedactFile::class)->run($row, $id);
        $verify = app(VerifyRedaction::class);
        $this->assertTrue($verify->run($row, $id)->passed);
        $this->assertSame($candidate->id, $verify->verified($row, $id)->id);
        $this->assertFalse($verify->run($row, $id, true)->passed);
        $this->assertTrue($verify->failed($row, $id));
        $this->assertSame(3, $calls);
        $this->assertSame(2, RedactionVerification::count());
        $this->assertEqualsCanonicalizing(['letter.pdf', 'other.txt'], Storage::disk('r2')->allFiles());
        $this->expectException(\RuntimeException::class);
        $verify->verified($row, $id);
    }

    public function test_generation_failure_is_explicit_and_unrelated_attachments_remain_independent(): void
    {
        $row = $this->decision('bad.pdf');
        [$first, $second] = $row->document->files;
        Process::fake(fn () => Process::result(errorOutput: 'Converter error with private text', exitCode: 1));
        $this->artisan('redaction:generate', ['redaction' => $row->id])->assertFailed();
        $verify = app(VerifyRedaction::class);
        $this->assertTrue($verify->failed($row, $first->id));
        $this->assertFalse($verify->failed($row, $second->id));
        $this->assertSame('generation_failed', RedactionVerification::sole()->reason);
        $this->assertTrue($verify->run($row, $second->id)->passed);
        $this->assertTrue($verify->run($row)->passed);
        $this->assertNull($row->fresh()->applied_at);
    }

    public function test_retry_failed_pdf_after_publication_keeps_other_verified_copy_live(): void
    {
        $row = $this->decision('retry.pdf');
        [$first, $second] = $row->document->files;
        $calls = 0;
        Process::fake(function ($process) use (&$calls) {
            $calls++;
            if ($calls === 1) {
                return Process::result(exitCode: 1);
            }
            if ($process->command[2] === '--verify') {
                return Process::result(json_encode(['verified' => true, 'pages' => 1]));
            }
            file_put_contents($process->command[3], '%PDF retry');

            return Process::result(json_encode([
                'verified' => true, 'pages' => 1, 'hits' => ['Mari Maasikas' => 2],
                'evidence' => [['regions' => [[0, 0, 10, 10]]]],
            ]));
        });
        $this->artisan('redaction:generate', ['redaction' => $row->id])->assertFailed();
        $verify = app(VerifyRedaction::class);
        $this->assertTrue($verify->run($row, $second->id)->passed);
        $this->assertTrue($verify->run($row)->passed);
        $publish = app(PublishRedaction::class);
        $publish->run($row);
        $this->assertTrue($first->fresh()->isWithheld());
        $originalCopy = $second->fresh()->redacted_location;
        Storage::disk('r2')->assertExists($originalCopy);
        $args = ['redaction' => $row->id, '--file' => $first->id];
        $this->artisan('redaction:generate', $args)->assertSuccessful();
        $this->artisan('redaction:verify', $args)->assertSuccessful();
        $this->assertTrue($first->fresh()->isWithheld());
        $publish->run($row);
        $this->assertSame('%PDF retry', Storage::disk('r2')->get($first->fresh()->redacted_location));
        $this->assertSame($originalCopy, $second->fresh()->redacted_location);
        $this->assertSame(1, RedactionFile::where('file_id', $second->id)->count());
        $this->assertSame(PiiRedaction::STATUS_APPLIED, $row->fresh()->files_status);
        $this->assertSame(3, $calls);
    }

    public function test_force_cannot_override_a_changed_plan_or_attachment_selection(): void
    {
        $row = $this->decision();
        $args = ['redaction' => $row->id, '--force' => true];
        $this->artisan('redaction:generate', $args + ['--file' => -456])->assertFailed();
        $row->update(['plan' => array_merge($row->plan, ['replacements' => []])]);
        $this->artisan('redaction:generate', $args)->assertFailed();
        $this->assertSame(0, RedactionFile::count());
    }

    public function test_text_verification_covers_split_markup_and_is_bound_to_the_candidate(): void
    {
        $row = $this->decision();
        $text = app(RedactText::class)->run($row);
        $this->assertStringNotContainsString('Mari', json_encode($text->text));
        $verify = app(VerifyRedaction::class);
        $this->assertTrue($verify->run($row)->passed);
        $this->assertSame($text->id, $verify->verified($row)->id);
        $text->update(['text' => ['document' => ['title' => 'Mari Maasikas']]]);
        $this->assertFalse($verify->run($row)->passed);
    }
}
