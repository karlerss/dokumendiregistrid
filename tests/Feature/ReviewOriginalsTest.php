<?php

namespace Tests\Feature;

use App\Application\Documents\Revisions;
use App\Application\Parsing\PersistTree;
use App\Domain\Parsing\Attachment;
use App\Models\Document;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReviewOriginalsTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->app['env'] = 'local';
        config(['pii.review_originals' => true, 'filesystems.disks.r2_private.driver' => 'local']);
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://registry.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc', 'type' => 'Kiri',
            'reference' => '1', 'registration_date' => '2025-01-01', 'restriction' => 'Avalik',
            'url' => 'https://registry.test/doc', 'visible' => true,
        ]);
    }

    private function stage(string $name = 'private.pdf', string $bytes = '%PDF-1.7', bool $detached = false): array
    {
        $revisions = app(Revisions::class);
        $base = $revisions->current($this->doc);
        $files = app(PersistTree::class)->stage(new Attachment($name, $bytes, 'fixture'));
        $id = array_key_first($files);
        if ($detached) {
            $files[$id]['detached'] = true;
        }
        $revision = $revisions->stage($this->doc, $base, $files);
        $url = route('document.original', ['document' => $this->doc->id, 'revision' => $revision->id, 'file' => $id]);
        return [$url, $files[$id]['original_private_location']];
    }

    public function test_reviewers_can_preview_or_download_a_hidden_documents_original_privately(): void
    {
        $this->doc->update(['visible' => false]);
        [$url, $key] = $this->stage();
        foreach (['admin', 'regulator'] as $role) {
            $this->actingAsRole($role)->get(route('document', $this->doc))->assertOk()
                ->assertSee('id="originaalid"', false)->assertSee($url)->assertDontSee($key);
            $response = $this->get($url)->assertOk()->assertContent('%PDF-1.7')
                ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
            $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
            $this->get($url.'?download=1')->assertOk()->assertDownload()->assertContent('%PDF-1.7');
        }
        $this->assertDatabaseCount('files', 0);
        $this->assertSame([], Storage::disk('r2')->allFiles());
    }

    public function test_guests_and_readers_cannot_discover_or_fetch_originals_on_an_open_portal(): void
    {
        [$url] = $this->stage();
        foreach ([null, 'user'] as $role) {
            if ($role) {
                $this->actingAsRole($role);
            }
            $this->get(route('document', $this->doc))->assertOk()
                ->assertDontSee('id="originaalid"', false)->assertDontSee('private.pdf')->assertDontSee($url);
            $this->get($url)->assertForbidden();
        }
    }

    public function test_review_requires_explicit_opt_in_local_environment_and_local_storage(): void
    {
        $this->actingAsRole('admin');
        [$url] = $this->stage();
        foreach ([['local', false, 'local'], ['production', true, 'local'], ['local', true, 's3']] as [$env, $enabled, $driver]) {
            $this->app['env'] = $env;
            config(['pii.review_originals' => $enabled, 'filesystems.disks.r2_private.driver' => $driver]);
            $this->get(route('document', $this->doc))->assertOk()->assertDontSee('id="originaalid"', false);
            $this->get($url)->assertNotFound();
        }
    }

    public function test_text_is_plain_and_untrusted_formats_are_download_only(): void
    {
        $this->actingAsRole('regulator');
        $bytes = '<script>õ</script>';
        [$url] = $this->stage('letter.txt', $bytes);
        $response = $this->get($url)->assertOk()->assertContent($bytes);
        $this->assertSame('text/plain; charset=utf-8', strtolower($response->headers->get('Content-Type')));
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
        foreach (['letter.html', 'fake.pdf'] as $name) {
            [$url] = $this->stage($name, $bytes);
            $this->get($url)->assertOk()->assertDownload()->assertContent($bytes);
        }
    }

    public function test_missing_or_changed_bytes_are_never_returned(): void
    {
        $this->actingAsRole('admin');
        [$url, $key] = $this->stage();
        Storage::disk('r2_private')->put($key, '%PDF-tampered');
        $this->get($url)->assertNotFound()->assertDontSee('%PDF-tampered');
        Storage::disk('r2_private')->delete($key);
        $this->get($url.'?download=1')->assertNotFound();
    }

    public function test_file_must_belong_to_the_requested_document_and_still_be_pending(): void
    {
        $this->actingAsRole('regulator');
        [$url] = $this->stage();
        $other = $this->doc->replicate()->forceFill(['original_id' => 'different', 'url' => 'https://registry.test/other']);
        $other->save();
        $foreign = str_replace('/dokumendid/'.$this->doc->id.'/', '/dokumendid/'.$other->id.'/', $url);
        $this->get($foreign)->assertNotFound();

        $revisions = app(Revisions::class);
        $current = $revisions->current($this->doc);
        $revisions->published($current);
        $this->get($url)->assertNotFound();
        $this->get(route('document', $this->doc))->assertOk()->assertDontSee('id="originaalid"', false);
    }

    public function test_stale_revisions_detached_containers_and_removed_documents_are_unavailable(): void
    {
        $this->actingAsRole('regulator');
        [$old] = $this->stage();
        [$detached] = $this->stage('old.zip', 'old container', detached: true);
        $this->get($old)->assertNotFound();
        $this->get($detached)->assertNotFound();
        [$current] = $this->stage();
        $this->get($current)->assertOk();
        $this->doc->update(['visible' => false, 'removed_at' => now()]);
        $this->get($current)->assertNotFound();
    }
}
