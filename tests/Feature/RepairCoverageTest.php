<?php

namespace Tests\Feature;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Documents\Revisions;
use App\Application\Parsing\RunOcr;
use App\Application\Pipeline\RepairCoverage;
use App\Domain\Parsing\PageReader;
use App\Models\Document;
use App\Models\File;
use App\Models\FileParseResult;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class RepairCoverageTest extends TestCase
{
    use RefreshDatabase;

    private Document $document;
    private RepairCoverage $repair;
    private PageReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $org = Organisation::create(['name' => 'Org', 'slug' => 'org', 'registry_base_uri' => 'https://example.test/']);
        $this->document = Document::create([
            'organisation_id' => $org->id, 'title' => 'Kiri', 'original_id' => 'doc',
            'type' => 'Kiri', 'reference' => '1', 'registration_date' => '2025-01-01',
            'restriction' => 'Avalik', 'url' => 'https://example.test/doc',
        ]);
        $this->reader = new class implements PageReader {
            public array $calls = [];
            public array $responses = [];

            public function read(string $path, array $pages = [], array $languages = []): array
            {
                $this->calls[] = [pathinfo($path, PATHINFO_EXTENSION), $languages ? 'ocr' : 'parse', $pages];
                $result = array_shift($this->responses);
                if ($result instanceof RuntimeException) {
                    throw $result;
                }
                return $result;
            }
        };
        $this->app->instance(PageReader::class, $this->reader);
        $this->repair = app(RepairCoverage::class);
    }

    private function file(string $name, string $bytes, ?string $contents = null): File
    {
        Storage::disk('r2')->put($name, $bytes);
        return $this->document->files()->create(['location' => $name, 'name' => $name, 'contents' => $contents]);
    }

    private function pages(int $count, array $pages): array
    {
        return ['count' => $count, 'pages' => array_map(
            fn ($page) => ['status' => $page[0], 'text' => $page[1] ?? '', 'words' => []],
            $pages,
        )];
    }

    public function test_mixed_pdf_and_image_require_native_evidence_and_only_empty_ocr_is_retried(): void
    {
        $pdf = $this->file('mixed.PDF', 'first', 'Stored heading');
        $image = $this->file('image.tiff', 'second', 'Previous OCR');
        $stored = $this->file('good.txt', 'third', 'Stored body');
        $missing = $this->file('missing.txt', 'Recovered body');
        $revision = app(Revisions::class)->current($this->document);
        $this->reader->responses = [
            $this->pages(3, [1 => ['ok', 'Native'], 2 => ['needs_ocr', 'Heading'], 3 => ['needs_ocr']]),
            $this->pages(1, [1 => ['needs_ocr']]),
            $this->pages(3, [2 => ['ok', 'Scanned'], 3 => ['empty']]),
            $this->pages(1, [1 => ['ok', 'Image']]),
            $this->pages(3, [3 => ['ok', 'Recovered']]),
        ];

        $this->assertSame('retry', $this->repair->run($revision, 1));
        $partial = app(BuildDocumentContent::class)->handle($revision);
        $this->assertFalse($partial->complete);
        $this->assertSame('empty', $partial->coverage["page:$pdf->id:3"]);
        $this->assertSame('done', $this->repair->run($revision, 2));
        $this->assertSame('done', $this->repair->run($revision, 3));
        $this->assertSame([
            ['pdf', 'parse', []], ['tiff', 'parse', []],
            ['pdf', 'ocr', [2, 3]], ['tiff', 'ocr', [1]], ['pdf', 'ocr', [3]],
        ], $this->reader->calls);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $this->assertTrue($content->complete);
        $this->assertSame('Native', $content->surfaces["page:$pdf->id:1"]);
        $this->assertSame("Heading\nScanned", $content->surfaces["page:$pdf->id:2"]);
        $this->assertSame('Recovered', $content->surfaces["page:$pdf->id:3"]);
        $this->assertSame('Image', $content->surfaces["page:$image->id:1"]);
        $this->assertSame('Stored heading', $content->surfaces["stored_body:$pdf->id"]);
        $this->assertSame('Stored body', $content->surfaces["body:$stored->id"]);
        $this->assertSame('Recovered body', $content->surfaces["body:$missing->id"]);
        $this->assertDatabaseMissing('file_parse_results', ['file_id' => $stored->id]);
        $this->assertDatabaseCount('file_parse_results', 6);
        $this->assertDatabaseCount('pipeline_steps', 6);
        $this->assertDatabaseCount('document_contents', 2);
        $this->assertSame('Stored heading', $pdf->fresh()->contents);
        $this->assertNull($missing->fresh()->contents);
        $this->assertSame('first', Storage::disk('r2')->get($pdf->location));
        $this->assertSame($revision->id, app(Revisions::class)->current($this->document)->id);
        Http::assertNothingSent();
    }

    public function test_failed_native_and_ocr_pages_are_retried_independently_without_replacing_other_pages(): void
    {
        $pdf = $this->file('mixed.pdf', 'original');
        $revision = app(Revisions::class)->current($this->document);
        $this->reader->responses = [
            $this->pages(3, [1 => ['ok', 'Native'], 2 => ['failed'], 3 => ['needs_ocr']]),
            $this->pages(3, [3 => ['ok', 'Scan']]),
            new RuntimeException('Native service unavailable'),
            $this->pages(3, [2 => ['needs_ocr']]),
            new RuntimeException('OCR service unavailable'),
            $this->pages(3, [2 => ['failed']]),
            $this->pages(3, [2 => ['ok', 'Recovered']]),
        ];

        foreach (range(1, 4) as $attempt) {
            $this->assertSame('retry', $this->repair->run($revision, $attempt));
            $this->assertFalse(app(BuildDocumentContent::class)->handle($revision)->complete);
        }
        $this->assertSame('done', $this->repair->run($revision, 5));
        $this->assertSame([
            ['pdf', 'parse', []], ['pdf', 'ocr', [3]], ['pdf', 'parse', [2]], ['pdf', 'parse', [2]],
            ['pdf', 'ocr', [2]], ['pdf', 'ocr', [2]], ['pdf', 'ocr', [2]],
        ], $this->reader->calls);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $this->assertSame('Native', $content->surfaces["page:$pdf->id:1"]);
        $this->assertSame('Recovered', $content->surfaces["page:$pdf->id:2"]);
        $this->assertSame('Scan', $content->surfaces["page:$pdf->id:3"]);
        $this->assertSame(4, DB::table('pipeline_steps')->where('status', 'failed')->count());
    }

    public function test_prior_ocr_alone_cannot_skip_native_inspection_and_successful_pages_are_reused(): void
    {
        $pdf = $this->file('scans.pdf', 'original');
        $revision = app(Revisions::class)->current($this->document);
        $this->reader->responses = [
            $this->pages(2, [1 => ['ok', 'Saved scan'], 2 => ['ok', 'Second']]),
            $this->pages(2, [1 => ['needs_ocr'], 2 => ['needs_ocr', 'Heading']]),
        ];
        app(RunOcr::class)->run($revision, $pdf->id);
        $this->assertSame('done', $this->repair->run($revision, 1));
        $this->assertSame([['pdf', 'ocr', []], ['pdf', 'parse', []]], $this->reader->calls);
        $content = app(BuildDocumentContent::class)->handle($revision);
        $this->assertSame("Heading\nSecond", $content->surfaces["page:$pdf->id:2"]);
    }

    public function test_transient_read_failure_retries_only_the_affected_file(): void
    {
        $file = $this->file('first.txt', 'Original');
        $other = $this->file('second.txt', 'Other');
        $revision = app(Revisions::class)->current($this->document);
        Storage::disk('r2')->delete($file->location);
        $this->assertSame('retry', $this->repair->run($revision, 1));
        Storage::disk('r2')->put($file->location, 'Original');
        $this->assertSame('done', $this->repair->run($revision, 2));
        $this->assertSame(1, FileParseResult::where('file_id', $other->id)->count());
        $this->assertSame(2, FileParseResult::where('file_id', $file->id)->count());
    }

    public function test_a_native_outage_does_not_send_unknown_pages_to_ocr(): void
    {
        $pdf = $this->file('mixed.pdf', 'original');
        $revision = app(Revisions::class)->current($this->document);
        $this->reader->responses = [
            $this->pages(2, [2 => ['ok', 'Saved scan']]),
            new RuntimeException('Native service unavailable'),
            $this->pages(2, [1 => ['ok', 'Native'], 2 => ['needs_ocr']]),
        ];
        app(RunOcr::class)->run($revision, $pdf->id, pages: [2]);
        $this->assertSame('retry', $this->repair->run($revision, 1));
        $this->assertSame('done', $this->repair->run($revision, 2));
        $this->assertSame([['pdf', 'ocr', [2]], ['pdf', 'parse', []], ['pdf', 'parse', []]], $this->reader->calls);
    }

    public function test_empty_ocr_with_a_native_heading_stays_incomplete_until_the_image_is_read(): void
    {
        $file = $this->file('header.pdf', 'original');
        $revision = app(Revisions::class)->current($this->document);
        $this->reader->responses = [
            $this->pages(1, [1 => ['needs_ocr', 'Letterhead']]),
            $this->pages(1, [1 => ['empty']]),
            $this->pages(1, [1 => ['ok', ' ']]),
            $this->pages(1, [1 => ['ok', 'Body']]),
        ];
        $this->assertSame('retry', $this->repair->run($revision, 1));
        $this->assertSame('retry', $this->repair->run($revision, 2));
        $this->assertSame('done', $this->repair->run($revision, 3));
        $this->assertSame(3, FileParseResult::where('stage', 'ocr')->count());
        $content = app(BuildDocumentContent::class)->handle($revision);
        $this->assertSame("Letterhead\nBody", $content->surfaces["page:$file->id:1"]);
    }

    public function test_unrepresented_attachment_requires_review_without_repeated_parsing(): void
    {
        $this->file('mail.eml', file_get_contents(base_path('tests/__fixtures/dir1/with-pdf.eml')));
        $revision = app(Revisions::class)->current($this->document);
        $this->reader->responses = [$this->pages(1, [1 => ['ok', 'Untracked attachment']])];
        $this->assertSame('review', $this->repair->run($revision, 1));
        $this->assertSame('review', $this->repair->run($revision, 2));
        $this->assertTrue(FileParseResult::sole()->diagnostics['tree_mismatch']);
        $this->assertDatabaseCount('pipeline_steps', 1);
        $this->assertDatabaseCount('files', 1);
    }

    public function test_unsupported_or_ambiguous_sources_do_not_claim_success_or_loop(): void
    {
        $unknown = $this->file('unknown.bin', 'Unknown');
        $revision = app(Revisions::class)->current($this->document);
        $this->assertSame('review', $this->repair->run($revision, 1));
        $this->assertSame('review', $this->repair->run($revision, 2));
        $this->assertDatabaseCount('pipeline_steps', 1);
        $this->assertDatabaseHas('file_parse_results', ['file_id' => $unknown->id, 'status' => 'unsupported']);

        $missing = $this->file('missing.txt', 'Gone');
        Storage::disk('r2')->delete($missing->location);
        $ambiguous = app(Revisions::class)->current($this->document);
        $this->assertTrue($ambiguous->needs_review);
        $this->assertSame('review', $this->repair->run($ambiguous, 1));
        $this->assertDatabaseCount('pipeline_steps', 1);
    }
}
