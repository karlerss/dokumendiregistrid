<?php

namespace Tests\Feature;

use App\Application\Documents\Revisions;
use App\Application\Parsing\ParseFile;
use App\Application\Parsing\ParseInventory;
use App\Application\Parsing\PersistTree;
use App\Application\Parsing\RunOcr;
use App\Domain\Documents\ObjectStore;
use App\Domain\Parsing\Attachment;
use App\Domain\Parsing\PageReader;
use App\Lib\Compliance\Decider;
use App\Lib\Compliance\DecisionException;
use App\Lib\Fetcher\AdrFetcher;
use App\Models\Document;
use App\Models\File;
use App\Models\FileParseResult;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ParsingStagesTest extends TestCase
{
    use RefreshDatabase;

    private Document $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://example.test/']);
        $this->doc = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://example.test/doc',
        ]);
        Http::preventStrayRequests();
    }

    private function file(string $name, string $bytes, bool $private = false): File
    {
        $key = 'input/' . $name;
        Storage::disk($private ? 'r2_private' : 'r2')->put($key, $bytes);
        return $this->doc->files()->create([
            'location' => $key, 'name' => $name, 'contents' => 'Public compatibility text',
            'original_private_location' => $private ? $key : null,
        ]);
    }

    public function test_private_reparse_is_pinned_reusable_and_has_no_public_side_effects(): void
    {
        $file = $this->file('secret.txt', 'Mari', true);
        $other = $this->file('other.txt', 'Other');
        $revision = app(Revisions::class)->current($this->doc);
        $this->artisan('documents:parse', ['document' => $this->doc->id, '--file' => $file->id])
            ->assertSuccessful();
        $result = FileParseResult::sole();
        $this->assertSame('Mari', $result->contents);
        $this->assertSame('fallback', $result->status);
        $this->assertSame($file->id, $result->file_id);
        $this->assertSame($revision->id, $result->revision_id);
        $this->assertSame($result->id, app(ParseFile::class)->run($revision, $file->id)[$file->id]->id);
        $this->artisan('documents:parse', [
            'document' => $this->doc->id, '--revision' => $revision->id, '--file' => $file->id, '--force' => true,
        ])->assertSuccessful();
        $this->assertDatabaseCount('file_parse_results', 2);
        $this->assertSame('Public compatibility text', $file->fresh()->contents);
        $this->assertSame([$other->location], Storage::disk('r2')->allFiles());
        $this->assertSame([$file->location], Storage::disk('r2_private')->allFiles());
        Http::assertNothingSent();
        $revision->delete();
        $this->assertDatabaseCount('file_parse_results', 0);
    }

    public function test_tree_contains_owned_signatures_and_nested_mail_before_persistence(): void
    {
        $parse = app(ParseFile::class);
        $signed = $parse->tree(base_path('tests/__fixtures/50k.asice'));
        $mail = $parse->tree(base_path('tests/__fixtures/dir1/with-pdf.eml'));
        $this->assertNotEmpty($signed->signatures);
        $this->assertSame('50k.pdf', $signed->children[0]->name);
        $this->assertSame('Order_ID_7B620ED2-0003.pdf', $mail->children[0]->name);
        $this->assertSame([], Storage::disk('r2_private')->allFiles());
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $files = app(PersistTree::class)->stage([$signed, $mail]);
        [$container, $pdf, $message, $child] = array_values($files);
        $this->assertSame($container['id'], $pdf['parent_id']);
        $this->assertSame($message['id'], $child['parent_id']);
        $this->assertSame($container['id'], array_values($container['signatures'])[0]['file_id']);
        $this->assertSame(hash('sha256', $signed->bytes), $container['hash']);
        $this->assertCount(4, Storage::disk('r2_private')->allFiles());
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $this->assertDatabaseCount('files', 0);
        $this->assertDatabaseCount('signatures', 0);
    }

    public function test_failed_child_upload_leaves_no_parent_or_child_copy(): void
    {
        $store = new class implements ObjectStore {
            public array $written = [];

            public function write(string $key, string $bytes, bool $private): void
            {
                $this->written[$key] = $bytes;
                if ($bytes === 'child') {
                    throw new \RuntimeException('Interrupted child upload.');
                }
            }

            public function delete(string $key, bool $private): void
            {
                unset($this->written[$key]);
            }
        };
        $tree = new Attachment('parent.eml', 'parent', 'message', children: [new Attachment('child.txt', 'child', 'txt')]);
        try {
            (new PersistTree($store))->stage($tree);
            $this->fail('The failed upload must abort staging.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Interrupted child upload.', $e->getMessage());
        }
        $this->assertSame([], $store->written);
        $this->assertDatabaseCount('files', 0);
    }

    public function test_mixed_pages_and_selected_ocr_preserve_native_text_and_coverage(): void
    {
        $file = $this->file('mixed.pdf', 'stored original');
        $revision = app(Revisions::class)->current($this->doc);
        $reader = new class implements PageReader {
            public int $calls = 0;
            public function read(string $path, array $pages = [], array $languages = []): array
            {
                $this->calls++;
                if (!$languages) {
                    return ['count' => 3, 'pages' => [
                        1 => ['text' => 'Native', 'status' => 'ok', 'words' => []],
                        2 => ['text' => 'Heading', 'status' => 'needs_ocr', 'words' => []],
                        3 => ['text' => '', 'status' => 'needs_ocr', 'words' => []],
                    ]];
                }
                return ['count' => 3, 'pages' => [
                    $pages[0] => ['text' => $pages[0] === 2 ? 'Mari' : 'Name', 'status' => 'ok',
                        'words' => [['bbox' => [1, 2, 3, 4], 'confidence' => 0.9]]],
                ]];
            }
        };
        $this->app->instance(PageReader::class, $reader);
        $inventory = app(ParseInventory::class);
        $this->artisan('documents:parse', ['document' => $this->doc->id])->assertSuccessful();
        $this->assertFalse($inventory->latest($revision)[$file->id]['complete']);
        $this->artisan('documents:ocr', ['document' => $this->doc->id, '--file' => $file->id, '--pages' => '2'])
            ->assertSuccessful();
        $partial = $inventory->latest($revision)[$file->id];
        $this->assertSame('Native', $partial['pages'][1]['text']);
        $this->assertSame("Heading\nMari", $partial['pages'][2]['text']);
        $this->assertSame(0.9, $partial['pages'][2]['words'][0]['confidence']);
        $this->assertSame('needs_ocr', $partial['pages'][3]['status']);
        $this->assertFalse($partial['complete']);
        app(RunOcr::class)->run($revision, $file->id, pages: [2]);
        $this->assertSame(2, $reader->calls);
        app(RunOcr::class)->run($revision, $file->id, pages: [3]);
        $this->assertTrue($inventory->latest($revision)[$file->id]['complete']);
        $this->assertCount(3, $inventory->latest($revision)[$file->id]['result_ids']);
        config(['services.docling.ocr_languages' => ['deu']]);
        $this->assertFalse($inventory->latest($revision)[$file->id]['complete']);
        $this->assertSame('Public compatibility text', $file->fresh()->contents);
        $this->assertSame('stored original', Storage::disk('r2')->get($file->location));
    }

    public function test_unsupported_empty_failed_and_changed_originals_are_distinct(): void
    {
        $empty = $this->file('blank.txt', '');
        $unknown = $this->file('data.bin', 'anything');
        $office = $this->file('broken.docx', 'not an office file');
        $changed = $this->file('changed.txt', 'original');
        config(['pii.soffice' => '/missing/soffice']);
        $revision = app(Revisions::class)->current($this->doc);
        Storage::disk('r2')->put($changed->location, 'wrong bytes');
        $results = app(ParseFile::class)->run($revision);
        $this->assertSame('empty', $results[$empty->id]->status);
        $this->assertSame('unsupported', $results[$unknown->id]->status);
        $this->assertSame('failed', $results[$office->id]->status);
        $this->assertSame('failed', $results[$changed->id]->status);
        $this->assertStringNotContainsString('wrong bytes', json_encode($results));
        Storage::disk('r2')->put($changed->location, 'original');
        $this->assertSame('original', app(ParseFile::class)->run($revision, $changed->id)[$changed->id]->contents);
        $this->assertDatabaseCount('file_parse_results', 5);
    }

    public function test_refetch_retains_duplicate_names_without_public_writes(): void
    {
        $headers = ['Content-Disposition' => 'attachment; filename="same.txt"'];
        Http::fake([
            'https://example.test/first' => Http::response('one', 200, $headers),
            'https://example.test/second' => Http::response('two', 200, $headers),
        ]);
        $trees = (new AdrFetcher($this->doc->organisation))->downloadTrees(1, [
            'https://example.test/first', 'https://example.test/second',
        ]);
        $this->assertSame(['one', 'two'], array_column($trees, 'contents'));
        $this->assertSame([], Storage::disk('r2')->allFiles());
        $this->assertDatabaseCount('files', 0);
    }

    public function test_refetch_stays_private_and_preserves_search_until_authorized(): void
    {
        $old = $this->file('old.txt', 'Live original');
        $this->doc->ftsIndexSingle();
        $original = app(Revisions::class)->current($this->doc);
        Http::fake([
            $this->doc->url => Http::response($this->registryPage()),
            'https://example.test/first.txt' => Http::response('Staged first'),
            'https://example.test/second.txt' => Http::response('Staged second'),
        ]);
        $pending = $this->doc->reindex();
        $heads = app(Revisions::class)->head($this->doc->id);
        $this->assertSame($pending->id, $heads->current_id);
        $this->assertSame($original->id, $heads->published_id);
        $this->assertCount(2, $pending->files);
        $this->assertCount(2, Storage::disk('r2_private')->allFiles());
        $this->assertSame([$old->location], Storage::disk('r2')->allFiles());
        $this->assertSame($old->id, $this->doc->files()->sole()->id);
        $this->assertStringNotContainsString('Staged first', $this->doc->fresh()->file_contents);

        app(Decider::class)->execute($this->doc->reviewItems()->sole(), 'keep', 'Reviewed refetch', null, 'admin');
        $this->assertSame($pending->id, app(Revisions::class)->head($this->doc->id)->published_id);
        $this->assertCount(2, $this->doc->files()->get());
        $this->assertStringContainsString('Staged first', $this->doc->fresh()->file_contents);
        Storage::disk('r2')->assertMissing($old->location);
        $this->assertSame('Live original', app(Revisions::class)->original($original->files[$old->id]));
    }

    public function test_failed_second_download_preserves_revision_files_and_index(): void
    {
        $old = $this->file('old.txt', 'Live original');
        $this->doc->ftsIndexSingle();
        $original = app(Revisions::class)->current($this->doc);
        Http::fake([
            $this->doc->url => Http::response($this->registryPage()),
            'https://example.test/first.txt' => Http::response('Incomplete'),
            'https://example.test/second.txt' => Http::response('', 500),
        ]);
        try {
            $this->doc->reindex();
            $this->fail('A failed download cannot produce a partial replacement.');
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $this->assertSame(500, $e->response->status());
        }
        $this->assertSame($original->id, app(Revisions::class)->current($this->doc)->id);
        $this->assertDatabaseCount('document_revisions', 1);
        $this->assertDatabaseCount('review_items', 0);
        $this->assertSame([], Storage::disk('r2_private')->allFiles());
        $this->assertSame([$old->location], Storage::disk('r2')->allFiles());
        $this->assertSame($old->id, $this->doc->files()->sole()->id);
        $this->assertStringContainsString('old.txt', $this->doc->fresh()->file_contents);
    }

    public function test_unhide_refetch_requires_the_registry_to_still_confirm_public_access(): void
    {
        $this->doc->update(['visible' => false]);
        $revision = app(Revisions::class)->current($this->doc);
        Http::fakeSequence()->push('<html>No document table</html>')
            ->push('<meta charset="UTF-8"><table class="form"><tr><td>Juurdepääsupiirang:</td><td>AK</td></tr></table>');
        foreach (['malformed', 'restricted'] as $case) {
            try {
                $this->doc->reindex(unhideAfterReview: true);
                $this->fail("Unexpected unhide intent for $case response.");
            } catch (DecisionException $e) {
                $this->assertStringContainsString('public access', $e->getMessage());
            }
            $this->assertSame($revision->id, app(Revisions::class)->current($this->doc)->id);
            $this->assertFalse($this->doc->fresh()->visible);
            $this->assertDatabaseCount('review_items', 0);
        }
    }

    private function registryPage(): string
    {
        return <<<'HTML'
            <meta charset="UTF-8">
            <table class="form"><tr><td>Juurdepääsupiirang:</td><td>Avalik</td></tr></table>
            <table class="data hover"><tr>
              <td><a href="/first.txt">File 1</a></td><td><a href="/second.txt">File 2</a></td>
            </tr></table>
            HTML;
    }
}
