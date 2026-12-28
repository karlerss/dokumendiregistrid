<?php

namespace Tests\Feature;

use App\Application\Publication\VerifyExposure;
use App\Lib\CdnPurge;
use App\Lib\Compliance\ExposureChecker;
use App\Models\Document;
use App\Models\File;
use App\Models\Organisation;
use App\Support\PortalAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ExposureHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    private File $file;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://portal.test', 'filesystems.disks.r2.url' => 'https://assets.test']);
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://registry.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Letter', 'original_id' => '123',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://registry.test/doc', 'visible' => true,
        ]);
        $this->file = $this->doc->files()->create([
            'location' => 'old/Private Name.pdf', 'name' => 'copy.pdf',
            'original_withheld' => true, 'original_private_location' => 'originals/never-public',
            'redacted_location' => 'new/copy.pdf',
        ]);
    }

    private function operation(string $op, string $key, string $state = 'done'): void
    {
        DB::table('publication_operations')->insert([
            'document_id' => $this->doc->id, 'operation' => $op, 'location' => $key,
            'operation_key' => hash('sha256', "$op:$key"), 'status' => $state,
        ]);
    }

    public function test_private_local_publications_probe_reviewer_links_and_need_no_edge_purge(): void
    {
        $this->app['env'] = 'local';
        app(PortalAccess::class)->setOpen(false);
        config([
            'pii.local_publication' => true, 'filesystems.disks.r2.driver' => 'local',
            'filesystems.disks.r2.url' => 'https://portal.test/storage',
            'services.cloudflare.zone_id' => 'zone', 'services.cloudflare.api_token' => 'token',
        ]);
        Http::fake(['*' => Http::response('', 451)]);
        $result = app(CdnPurge::class)->keys([$this->file->location]);
        $this->assertSame(['purged' => [], 'failed' => [], 'skipped' => false], $result);
        Http::assertNothingSent();

        $report = app(ExposureChecker::class)->document($this->doc);
        $this->assertFalse($report['exposed']);
        $this->assertFalse($report['follow_up']);
        Http::assertSent(fn($request) => $request->url() === $this->file->url);
        Http::assertSent(fn($request) => $request->url() === 'https://portal.test/storage/old/Private%20Name.pdf');
    }

    public function test_withheld_key_still_served_from_cache_needs_follow_up(): void
    {
        Http::fake([
            'portal.test/*' => Http::response(),
            'assets.test/old/*' => Http::response('x', 206, ['cf-cache-status' => 'HIT']),
            'assets.test/new/*' => Http::response('y', 206),
        ]);
        $report = app(ExposureChecker::class)->document($this->doc);
        $objects = collect($report['objects'])->keyBy('key');
        $this->assertCount(2, $objects);
        $this->assertSame('unexpectedly_served', $objects[$this->file->location]['outcome']);
        $this->assertTrue($report['follow_up']);
        Http::assertSent(fn ($r) => $r->url() === 'https://assets.test/old/Private%20Name.pdf' && $r->hasHeader('Range', 'bytes=0-0'));
        Http::assertSentCount(3);
    }

    public function test_restoration_rechecks_every_retired_copy_without_probing_private_keys(): void
    {
        $this->operation('promote', 'previous/copy.pdf');
        $this->operation('promote', $this->file->redacted_location);
        $this->operation('delete', $this->file->redacted_location);
        $this->operation('restore', $this->file->location);
        $this->file->update(['original_withheld' => false, 'original_private_location' => null, 'redacted_location' => null]);
        Http::fake([
            'portal.test/*' => Http::response(),
            'assets.test/old/*' => Http::response('x', 206),
            'assets.test/new/*' => Http::response('', 404),
            'assets.test/previous/*' => Http::response('', 410),
        ]);
        $report = app(VerifyExposure::class)->run($this->doc);
        $objects = collect($report['objects'])->keyBy('key');
        $this->assertCount(3, $objects);
        $this->assertTrue($objects[$this->file->location]['expected_public']);
        $this->assertFalse($objects['previous/copy.pdf']['expected_public']);
        $this->assertFalse($report['follow_up']);
        Http::assertSentCount(4);
        $this->artisan('documents:exposure', ['document' => $this->doc->id])
            ->doesntExpectOutputToContain('Private')->assertSuccessful();
    }

    public function test_missing_old_key_does_not_clear_failed_purge_and_inconclusive_probe(): void
    {
        $this->operation('purge', $this->file->location, 'failed');
        $this->operation('delete', 'earlier/report.pdf');
        Http::fake([
            'portal.test/*' => Http::response(),
            'assets.test/old/*' => Http::response('', 404),
            'assets.test/new/*' => Http::response('y', 206),
            'assets.test/earlier/*' => Http::failedConnection(),
        ]);
        $report = app(VerifyExposure::class)->run($this->doc);
        $objects = collect($report['objects'])->keyBy('key');
        $this->assertTrue($objects[$this->file->location]['follow_up']);
        $this->assertSame('inconclusive', $objects['earlier/report.pdf']['outcome']);
        $this->assertTrue($report['follow_up']);
        $this->artisan('documents:exposure', ['document' => $this->doc->id])
            ->doesntExpectOutputToContain('Private')->assertFailed();
    }

    public function test_purge_logs_no_url_or_response_text(): void
    {
        Log::spy();
        config(['services.cloudflare.zone_id' => 'zone', 'services.cloudflare.api_token' => 'test']);
        Http::fake(['api.cloudflare.com/*' => Http::response(['details' => 'Sensitive Response'], 403)]);
        app(CdnPurge::class)->keys([$this->file->location]);
        Log::shouldHaveReceived('error')->once()->with('CDN purge failed', ['count' => 1, 'status' => 403]);
    }
}
