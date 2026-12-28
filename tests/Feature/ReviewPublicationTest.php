<?php

namespace Tests\Feature;

use App\Application\Documents\Revisions;
use App\Models\Document;
use App\Models\File;
use App\Models\Organisation;
use App\Models\PiiRedaction;
use App\Support\PortalAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReviewPublicationTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->app['env'] = 'local';
        config(['pii.local_publication' => true, 'filesystems.disks.r2.driver' => 'local']);
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://registry.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc', 'type' => 'Kiri',
            'reference' => '1', 'registration_date' => '2025-01-01', 'restriction' => 'Avalik',
            'url' => 'https://registry.test/doc', 'visible' => false,
        ]);
    }

    private function file(string $name, string $contents, ?int $id = null): File
    {
        $key = 'opaque/'.bin2hex(random_bytes(8));
        Storage::disk('r2')->put($key, $contents);
        return $this->doc->files()->create(['id' => $id, 'name' => $name, 'location' => $key, 'contents' => $contents]);
    }

    public function test_regular_viewer_and_download_use_the_authenticated_local_file(): void
    {
        app(PortalAccess::class)->setOpen(false);
        $file = $this->file('letter.pdf', '%PDF-1.7', -123);
        $office = $this->file('memo.docx', 'Office bytes');
        $url = $file->url;
        $this->assertStringContainsString('/failid/-123/', $url);
        foreach (['admin', 'regulator'] as $role) {
            $this->actingAsRole($role)->get(route('document', $this->doc))->assertOk()
                ->assertSee('<iframe src="'.$url.'"', false)->assertSee('href="'.$url.'?download=1"', false)
                ->assertDontSee($file->location)->assertDontSee('/_file-grant')->assertDontSee('adr-docs.karlerss.com')
                ->assertDontSee('view.officeapps.live.com');
            $this->get($url)->assertOk()->assertContent('%PDF-1.7')
                ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
            $this->get($url.'?download=1')->assertOk()->assertDownload('letter.pdf');
            $this->get($office->url)->assertOk()->assertDownload('memo.docx');
        }
    }

    public function test_old_links_expire_on_redaction_and_on_revert_even_if_the_same_key_is_restored(): void
    {
        $this->actingAsRole('admin');
        $file = $this->file('letter.txt', 'Kontakt person@example.test');
        $original = $file->url;
        $this->get($original)->assertOk()->assertSeeText('person@example.test');
        $this->post(route('document.decide', $this->doc), [
            '_token' => csrf_token(), 'decision' => 'redact', 'reason' => 'Review', 'strings' => 'person@example.test',
        ])->assertRedirect()->assertSessionHas('success');

        $redacted = $file->refresh()->url;
        $this->get($original)->assertNotFound();
        $this->get($redacted)->assertOk()->assertDontSee('person@example.test')
            ->assertContent(Storage::disk('r2')->get($file->redacted_location));
        $this->post(route('pii.revert', PiiRedaction::sole()), ['_token' => csrf_token()])->assertSessionHas('success');
        $this->get($redacted)->assertNotFound();
        $this->get($original)->assertNotFound();
        $this->get($file->refresh()->url)->assertOk()->assertSeeText('person@example.test');
    }

    public function test_office_publication_previews_the_converted_pdf_and_never_the_withheld_original(): void
    {
        $this->actingAsRole('admin');
        $file = $this->file('memo.docx', 'original bytes');
        $original = $file->url;
        $file->update(['original_withheld' => true, 'original_private_location' => 'private/key']);
        $this->assertNull($file->url);
        $this->get($original)->assertNotFound();

        $file->update(['redacted_location' => 'converted/memo.pdf']);
        Storage::disk('r2')->put($file->redacted_location, '%PDF-redacted');
        $this->get($original)->assertNotFound();
        $this->get($file->url)->assertOk()->assertContent('%PDF-redacted')->assertHeader('Content-Type', 'application/pdf');
        $this->get($file->url.'?download=1')->assertDownload('memo.pdf');
    }

    public function test_missing_removed_mismatched_and_transitioning_files_are_unavailable(): void
    {
        $this->actingAsRole('admin');
        $file = $this->file('letter.txt', 'example');
        $other = $this->doc->replicate()->forceFill(['original_id' => 'other', 'url' => 'https://registry.test/other']);
        $other->save();
        $url = $file->url;
        $this->get(str_replace('/dokumendid/'.$this->doc->id.'/', '/dokumendid/'.$other->id.'/', $url))->assertNotFound();
        app(Revisions::class)->current($this->doc);
        $head = DB::table('document_heads')->where('document_id', $this->doc->id);
        $head->update(['transition' => 'publish']);
        $this->get($url)->assertNotFound();
        $head->update(['transition' => null]);
        $this->doc->update(['removed_at' => now()]);
        $this->get($url)->assertNotFound();
        $this->doc->update(['removed_at' => null]);
        Storage::disk('r2')->delete($file->location);
        $this->get($url)->assertNotFound();
    }

    public function test_even_on_open_portals_only_reviewers_on_explicit_local_deployments_can_fetch_files(): void
    {
        $url = $this->file('file.txt', 'example')->url;
        $this->get($url)->assertForbidden();
        $this->actingAsRole('user')->get($url)->assertForbidden();
        $this->actingAsRole('admin');
        foreach ([['local', false, 'local'], ['production', true, 'local'], ['local', true, 's3']] as [$env, $enabled, $driver]) {
            $this->app['env'] = $env;
            config(['pii.local_publication' => $enabled, 'filesystems.disks.r2.driver' => $driver]);
            $this->get($url)->assertNotFound();
        }
    }
}
