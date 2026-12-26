<?php

namespace Tests\Feature;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Documents\Revisions;
use App\Application\Parsing\RunOcr;
use App\Domain\Parsing\PageReader;
use App\Lib\Compliance\DecisionException;
use App\Lib\Compliance\Decider;
use App\Lib\Parser\AsiceParser;
use App\Lib\Parser\DoclingParser;
use App\Models\Document;
use App\Models\File;
use App\Models\FileParseResult;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReplaceFileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Keep the worker-level pixel and coordinate checks in test_parse_pages.py.
        $this->app->instance(PageReader::class, new class implements PageReader {
            public int $ocrCalls = 0;

            public function read(string $path, array $pages = [], array $languages = []): array
            {
                if ($languages) {
                    $this->ocrCalls++;
                    return ['count' => 1, 'pages' => [1 => [
                        'text' => 'Recognized content', 'status' => 'ok', 'words' => [],
                    ]]];
                }
                $heading = str_ends_with($path, '.pdf') ? 'Digital heading' : '';
                return ['count' => 1, 'pages' => [1 => [
                    'text' => $heading, 'status' => 'needs_ocr', 'words' => [],
                ]]];
            }
        });
    }

    /**
     * Copy a fixture file to a temp path so the original is not affected.
     */
    private function tempCopy(string $fixturePath): string
    {
        $disk = Storage::fake('replacement-input');
        $disk->put(basename($fixturePath), file_get_contents($fixturePath));
        return $disk->path(basename($fixturePath));
    }

    private function release(Document $document): void
    {
        $revision = app(Revisions::class)->current($document);
        $this->assertTrue($revision->staged);
        $this->assertNotSame($revision->id, app(Revisions::class)->head($document->id)->published_id);
        $content = app(BuildDocumentContent::class)->handle($revision);
        foreach ($revision->files as $id => $file) {
            if ($content->coverage["body:$id"] === 'needs_ocr') {
                app(RunOcr::class)->run($revision, $id);
            }
        }
        $this->assertTrue(app(BuildDocumentContent::class)->handle($revision)->complete);
        app(Decider::class)->execute($document->reviewItems()->latest('id')->firstOrFail(),
            'keep', 'Reviewed the replacement', null, 'admin');
        $this->assertSame($revision->id, app(Revisions::class)->head($document->id)->published_id);
    }

    private function assertIncompleteUntilOcr(Document $document, File $file): void
    {
        $revision = app(Revisions::class)->current($document);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $this->assertFalse($content->complete);
        $this->assertSame('needs_ocr', $content->coverage["page:{$file->id}:1"]);
        $this->assertSame(0, app(PageReader::class)->ocrCalls);
        $this->assertSame('parse', FileParseResult::sole()->stage);
        try {
            app(Decider::class)->execute($document->reviewItems()->latest('id')->firstOrFail(),
                'keep', 'Reviewed the replacement', null, 'admin');
            $this->fail('A readable heading cannot establish complete page coverage.');
        } catch (DecisionException $e) {
            $this->assertStringContainsString('coverage', $e->getMessage());
        }
        Storage::disk('r2')->assertMissing($file->location);
        $this->assertDatabaseCount('document_decisions', 0);
        $this->artisan('documents:ocr', ['document' => $document->id, '--file' => $file->id])->assertSuccessful();
        $this->assertSame(1, app(PageReader::class)->ocrCalls);
        $this->assertTrue(app(BuildDocumentContent::class)->handle($revision)->complete);
    }

    private function createDocumentWithAsiceFiles(): Document
    {
        $org = Organisation::create([
            'name' => 'Test Org',
            'slug' => 'test-org',
            'registry_base_uri' => 'https://test.example.com',
        ]);

        $document = Document::create([
            'organisation_id' => $org->id,
            'url' => 'https://test.example.com/doc/1',
            'original_id' => '1',
            'title' => 'Test Document',
            'reference' => 'REF-1',
            'registration_date' => '2024-01-01',
            'type' => 'Test',
            'restriction' => 'Avalik',
        ]);

        // Parse the asice fixture — produces [asice_file, pdf_child]
        $files = (new AsiceParser(base_path('tests/__fixtures/50k.asice')))->parse();

        $document->files()->saveMany($files);
        $document->ftsIndexSingle();

        return $document;
    }

    /** @test */
    public function it_replaces_a_child_file_preserving_parent(): void
    {
        $document = $this->createDocumentWithAsiceFiles();

        // The asice has 2 files: asice container (parent) and pdf (child)
        $asiceFile = $document->files()->whereNull('parent_id')->first();
        $pdfChild = $document->files()->where('parent_id', $asiceFile->id)->first();

        $this->assertNotNull($asiceFile);
        $this->assertNotNull($pdfChild);
        $this->assertEquals('50k.pdf', $pdfChild->name);

        $oldPdfId = $pdfChild->id;

        // Replace the child PDF with a different PDF
        $newFiles = $pdfChild->replaceWith($this->tempCopy(base_path('tests/__fixtures/pii_ex/julg.pdf')));

        $this->assertNotNull(File::find($oldPdfId));
        Storage::disk('r2')->assertExists($pdfChild->location);
        Storage::disk('r2')->assertMissing($newFiles[0]->location);
        Storage::disk('r2_private')->assertExists($newFiles[0]->original_private_location);
        $this->assertNotEmpty($newFiles[0]->contents); // PDFBox fallback read the digital layer.
        $this->assertIncompleteUntilOcr($document, $newFiles[0]);
        $this->release($document);
        $this->assertSame(1, app(PageReader::class)->ocrCalls);
        Storage::disk('r2')->assertExists($newFiles[0]->location);
        // Old file should be deleted
        $this->assertNull(File::find($oldPdfId));

        // New file should exist and have the same parent
        $this->assertNotEmpty($newFiles);
        $newFile = $newFiles[0];
        $this->assertEquals($asiceFile->id, $newFile->parent_id);
        $this->assertEquals('julg.pdf', $newFile->name);

        // New file should belong to the document
        $this->assertEquals($document->id, $newFile->document_id);

        // The signed bytes still contain the old attachment.
        $this->assertTrue($asiceFile->fresh()->isWithheld());
        Storage::disk('r2')->assertMissing($asiceFile->location);
        Storage::disk('r2_private')->assertExists($asiceFile->location);
    }

    /** @test */
    public function it_replaces_a_root_file_with_null_parent(): void
    {
        $document = $this->createDocumentWithAsiceFiles();

        $asiceFile = $document->files()->whereNull('parent_id')->first();
        $childCount = $document->files()->where('parent_id', $asiceFile->id)->count();
        $oldAsiceId = $asiceFile->id;
        $oldTotalFiles = $document->files()->count();

        // Replace the root asice file — this should also delete its children
        $newFiles = $asiceFile->replaceWith($this->tempCopy(base_path('tests/__fixtures/pii_ex/julg.pdf')));

        $this->assertSame($oldTotalFiles, $document->files()->count());
        $this->assertSame($childCount, File::where('parent_id', $oldAsiceId)->count());
        Storage::disk('r2')->assertMissing($newFiles[0]->location);
        $this->release($document);
        // Old asice and its children should be deleted
        $this->assertNull(File::find($oldAsiceId));
        $this->assertEquals(0, File::where('parent_id', $oldAsiceId)->count());

        // New file should have null parent (root level)
        $newFile = $newFiles[0];
        $this->assertNull($newFile->parent_id);
        $this->assertEquals($document->id, $newFile->document_id);

        // Total file count: old files minus asice minus children plus new files
        $expectedCount = $oldTotalFiles - 1 - $childCount + count($newFiles);
        $this->assertEquals($expectedCount, $document->files()->count());
    }

    /** @test */
    public function it_updates_fts_index_after_replacement(): void
    {
        $document = $this->createDocumentWithAsiceFiles();
        config(['services.docling.url' => 'http://docling.test']);
        Http::fake(['docling.test/*' => Http::response([
            'status' => 'success',
            'document' => ['text_content' => 'Tuvastatud tekst'],
            'confidence' => ['ocr_score' => 0.96],
        ])]);

        $pdfChild = $document->files()->whereNotNull('parent_id')->first();

        [$replacement] = $pdfChild->replaceWith($this->tempCopy(base_path('tests/__fixtures/pii_ex/julg.pdf')));
        $this->assertSame(DoclingParser::OCR, $replacement->parsed_with);
        $this->assertSame('Tuvastatud tekst', $replacement->contents);
        $this->assertIncompleteUntilOcr($document, $replacement);

        $this->assertStringContainsString('50k.pdf', $document->fresh()->file_contents);
        $this->assertStringNotContainsString('Tuvastatud tekst', $document->fresh()->file_contents);
        $this->release($document);
        // Refresh document to get updated file_contents
        $document->refresh();

        // The new file's name should appear in the document's file_contents
        $this->assertStringContainsString('julg.pdf', $document->file_contents);
        $this->assertStringContainsString('Tuvastatud tekst', $document->file_contents);
        // The old file's name should no longer appear
        $this->assertStringNotContainsString('50k.pdf', $document->file_contents);
    }

    public function test_staged_image_without_page_evidence_cannot_be_released_on_aggregate_text(): void
    {
        $document = $this->createDocumentWithAsiceFiles();
        config(['services.docling.url' => 'http://docling.test']);
        Http::fake(['docling.test/*' => Http::response([
            'status' => 'success', 'document' => ['text_content' => 'Recognized content'],
        ])]);
        $disk = Storage::fake('replacement-input');
        $disk->put('scan.png', 'synthetic image');
        [$image] = $document->rootFiles()->sole()->replaceWith($disk->path('scan.png'));
        $this->assertSame('Recognized content', $image->contents);
        $revision = app(Revisions::class)->current($document);
        // Model interruption immediately after staging and before page inspection.
        FileParseResult::query()->delete();
        $content = app(BuildDocumentContent::class)->handle($revision);
        $this->assertFalse($content->complete);
        $this->assertSame('needs_ocr', $content->coverage["body:{$image->id}"]);
        $this->artisan('documents:parse', ['document' => $document->id, '--file' => $image->id])->assertSuccessful();
        $this->assertIncompleteUntilOcr($document, $image);
        $this->release($document);
        $this->assertSame(1, app(PageReader::class)->ocrCalls);
    }

    /** @test */
    public function replace_file_endpoint_requires_admin(): void
    {
        $document = $this->createDocumentWithAsiceFiles();
        $file = $document->files()->first();

        $response = $this->post(route('file.replace', $file), [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('test.pdf', 100),
        ]);

        $response->assertStatus(403);
    }

    /** @test */
    public function replace_file_endpoint_replaces_file_for_admin(): void
    {
        $document = $this->createDocumentWithAsiceFiles();

        $asiceFile = $document->files()->whereNull('parent_id')->first();
        $pdfChild = $document->files()->where('parent_id', $asiceFile->id)->first();

        $this->assertNotNull($pdfChild);
        $oldPdfId = $pdfChild->id;

        $tmpPath = $this->tempCopy(base_path('tests/__fixtures/pii_ex/julg.pdf'));
        $uploadedFile = new UploadedFile($tmpPath, 'julg.pdf', 'application/pdf', null, true);

        $response = $this->actingAsRole('admin')
            ->post(route('file.replace', $pdfChild), [
                'file' => $uploadedFile,
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Replacement staged for review');
        $this->assertNotNull(File::find($oldPdfId));
        $this->assertStringNotContainsString('julg.pdf', $document->fresh()->file_contents);
        $this->release($document);

        // Old file should be gone
        $this->assertNull(File::find($oldPdfId));

        // New file should exist with same parent and document
        $document->refresh();
        $newChild = $document->files()->where('parent_id', $asiceFile->id)->first();
        $this->assertNotNull($newChild);
        $this->assertEquals('julg.pdf', $newChild->name);
        $this->assertEquals($document->id, $newChild->document_id);

        // FTS should be updated
        $this->assertStringContainsString('julg.pdf', $document->file_contents);
        $this->assertStringNotContainsString('50k.pdf', $document->file_contents);
    }

    /** @test */
    public function replace_file_endpoint_requires_file_upload(): void
    {
        $document = $this->createDocumentWithAsiceFiles();
        $file = $document->files()->first();

        $response = $this->actingAsRole('admin')
            ->post(route('file.replace', $file), []);

        $response->assertSessionHasErrors('file');
    }
}

