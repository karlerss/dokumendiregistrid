<?php

namespace Tests\Integration;

use App\Lib\Parser\DoclingParser;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Opt-in test against a running Docling Serve. Only synthetic files are sent. */
class DoclingOcrTest extends TestCase
{
    public function test_image_and_mixed_pdf_are_searchable_without_duplicating_native_text(): void
    {
        config([
            'services.docling.url' => getenv('DOCLING_TEST_URL') ?: 'http://127.0.0.1:5001',
            'services.docling.ocr' => true,
            'services.docling.ocr_languages' => ['est', 'eng'],
        ]);
        $disk = Storage::fake('ocr-test');
        $image = imagecreatetruecolor(1600, 900);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        $black = imagecolorallocate($image, 0, 0, 0);
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf');
        foreach (['Taotlus dokumendiregistrile', 'Õunad ja pärnad kasvavad õues.', 'The archive received your document.'] as $i => $line) {
            imagettftext($image, 40, 0, 80, 145 + $i * 120, $black, $font, $line);
        }
        imagepng($image, $disk->path('scan.png'));

        $native = '<p>Native document number 123456</p>';
        $scan = '<img style="width: 100%" src="data:image/png;base64,' . base64_encode($disk->get('scan.png')) . '">';
        foreach (['native.pdf' => $native, 'mixed.pdf' => $native . '<div style="page-break-before:always">' . $scan . '</div>'] as $name => $html) {
            $pdf = new Dompdf();
            $pdf->loadHtml($html);
            $pdf->render();
            $disk->put($name, $pdf->output());
        }

        foreach (['scan.png', 'native.pdf', 'mixed.pdf'] as $name) {
            $result = (new DoclingParser($disk->path($name)))->extract();
            $this->assertNotNull($result, "Conversion failed for $name");
            $this->assertSame($name !== 'native.pdf', $result['ocr'], $name);
            if ($name !== 'native.pdf') {
                $this->assertStringContainsString('Õunad ja pärnad', $result['contents'], $name);
                $this->assertStringContainsString('archive received', $result['contents'], $name);
            }
            if ($name !== 'scan.png') {
                $this->assertSame(1, substr_count($result['contents'], '123456'), $name);
            }
        }
    }
}
