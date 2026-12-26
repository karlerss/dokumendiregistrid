<?php

namespace Tests\Feature;

use App\Lib\Parser\DirParser;
use App\Lib\Parser\DoclingParser;
use App\Lib\Parser\EmlParser;
use App\Lib\Parser\FileParser;
use App\Lib\Parser\TxtParser;
use App\Lib\Pii\RedactionPlanner;
use App\Models\Document;
use App\Models\File;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DoclingParserTest extends TestCase
{
    use RefreshDatabase;

    private const TEXT = 'Pärnu linnavalitsusele esitatud avaldus. Mari Maasikas palub vastust.';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('input');
        config(['services.docling.url' => 'http://docling.test', 'services.docling.ocr' => true,
            'services.docling.ocr_languages' => ['est', 'eng']]);
        Http::preventStrayRequests();
    }

    private function response(?float $score = null): array
    {
        return [
            'status' => 'success',
            'document' => [
                'text_content' => self::TEXT,
                'html_content' => '<html><head><title>Ignore</title></head><body><p>' . self::TEXT . '</p></body></html>',
            ],
            'confidence' => ['ocr_score' => $score],
        ];
    }

    public function test_nested_documents_use_docling_without_uploading_containers_or_signature_metadata(): void
    {
        Http::fakeSequence()->push($this->response())->push($this->response())->push($this->response(0.94));
        [$container, $pdf, $mail, $scan] = (new DirParser(base_path('tests/__fixtures/dir1')))->parse();

        $this->assertCount(4, File::all());
        $this->assertGreaterThan(0, $container->signatures->count());
        $this->assertSame($container->id, $pdf->parent_id);
        $this->assertSame($mail->id, $scan->parent_id);
        $this->assertSame(DoclingParser::class, $pdf->parsed_with);
        $this->assertSame(DoclingParser::OCR, $scan->parsed_with);
        $this->assertSame(self::TEXT, $mail->contents);
        $this->assertSame('<p>' . self::TEXT . '</p>', $pdf->html);
        Storage::disk('r2')->assertExists($scan->location);

        Http::assertSentCount(3);
        Http::assertSent(fn(Request $request) => $request->hasFile('files', null, 'document.html'));
        Http::assertSent(function (Request $request) {
            $fields = collect($request->data())->groupBy('name');
            return $request->url() === 'http://docling.test/v1/convert/file'
                && $request->hasFile('files', null, 'document.pdf')
                && $fields['to_formats']->pluck('contents')->all() === ['text', 'html']
                && $fields['ocr_lang']->pluck('contents')->all() === ['est', 'eng']
                && $fields['do_ocr']->first()['contents'] === 'true'
                && $fields['force_ocr']->first()['contents'] === 'false'
                && $fields['ocr_preset']->first()['contents'] === 'tesseract';
        });

        $doc = (new Document())->setRelation('files', File::all());
        $actions = (new RedactionPlanner())->planFromStrings($doc, ['Mari Maasikas'])['files'];
        $this->assertSame(RedactionPlanner::ACTION_REDACT_PDF, $actions[$scan->id]['action']);
        $this->assertSame(RedactionPlanner::ACTION_REDACT_PDF, $actions[$pdf->id]['action']);
    }

    public function test_mail_body_is_sent_as_utf8_without_the_stale_charset(): void
    {
        Http::fake(['docling.test/*' => Http::response($this->response())]);
        (new EmlParser(base_path('tests/__fixtures/ekiri.eml')))->parse();
        Http::assertSent(function (Request $request) {
            $body = collect($request->data())->keyBy('name')['files']['contents'];
            return is_string($body) && str_contains($body, 'Tähelepanu')
                && str_contains($body, 'charset="UTF-8"') && !str_contains($body, 'iso-8859-1');
        });
    }

    public function test_additional_formats_keep_the_original_and_only_request_ocr_for_images(): void
    {
        Http::fake(['docling.test/*' => Http::response($this->response())]);
        $disk = Storage::disk('input');
        foreach (['XLSX', 'doc', 'docx', 'odt', 'pptx', 'csv', 'rtf', 'html', 'md', 'PNG', 'tiff'] as $ext) {
            $disk->put("Lisa.$ext", "original $ext");
            [$file] = FileParser::forPath($disk->path("Lisa.$ext"))->parse();
            $this->assertSame("original $ext", Storage::disk('r2')->get($file->location));
            $this->assertSame(self::TEXT, $file->contents);
            $this->assertSame($file->isImage() ? DoclingParser::OCR : DoclingParser::class, $file->parsed_with);
        }
        Http::assertSentCount(11);
        foreach (Http::recorded() as [$request]) {
            $fields = collect($request->data())->keyBy('name');
            $image = in_array($fields['files']['filename'], ['document.png', 'document.tiff'], true);
            $this->assertSame($image ? 'true' : 'false', $fields['do_ocr']['contents']);
        }
    }

    public function test_unavailable_partial_and_malformed_conversions_fall_back_once_per_file(): void
    {
        Http::fakeSequence()->pushStatus(503)->push('broken JSON')
            ->push(['status' => 'partial_success'] + $this->response())
            ->push(['status' => 'success', 'document' => ['text_content' => '  ']])
            ->pushResponse(Http::failedConnection());
        $disk = Storage::disk('input');
        for ($i = 0; $i < 5; $i++) {
            $disk->put("$i.txt", "original $i");
        }
        $files = (new DirParser($disk->path('')))->parse();
        $this->assertCount(5, $files);
        $this->assertDatabaseCount('files', 5);
        foreach ($files as $i => $file) {
            $this->assertSame(TxtParser::class, $file->parsed_with);
            $this->assertSame("original $i", $file->contents);
        }
    }

    public function test_missing_ocr_provenance_never_implies_a_safe_pdf_text_layer(): void
    {
        $data = $this->response();
        unset($data['confidence']);
        Http::fake(['docling.test/*' => Http::response($data)]);
        [$pdf] = FileParser::forPath(base_path('tests/__fixtures/pii_ex/julg.pdf'))->parse();
        $this->assertSame(DoclingParser::OCR, $pdf->parsed_with);
    }

    public function test_ocr_can_be_disabled_and_unrecognised_files_stay_storage_only(): void
    {
        config(['services.docling.ocr' => false]);
        Http::fake(['docling.test/*' => Http::response($this->response())]);
        $disk = Storage::disk('input');
        foreach (['file.bin', 'image.png', 'text.pdf'] as $name) {
            $disk->put($name, 'bytes');
        }
        [$binary, $image, $pdf] = (new DirParser($disk->path('')))->parse();
        $this->assertNull($binary->contents);
        $this->assertNull($image->contents);
        $this->assertSame(self::TEXT, $pdf->contents);
        Http::assertSentCount(1);
        Http::assertSent(fn(Request $request) => collect($request->data())->keyBy('name')['do_ocr']['contents'] === 'false');
    }
}
