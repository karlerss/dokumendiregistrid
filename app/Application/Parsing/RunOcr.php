<?php

namespace App\Application\Parsing;

use App\Domain\Parsing\PageReader;
use App\Models\DocumentRevision;
use App\Models\File;
use App\Models\FileParseResult;
use InvalidArgumentException;

final class RunOcr
{
    public const VERSION = 'tesseract-tsv-v1';

    public function __construct(private FileStage $stage, private PageReader $reader) {}

    public static function options(): array
    {
        return [
            'languages' => array_map('trim', config('services.docling.ocr_languages')),
            'python' => config('pii.python_identity') ?? config('pii.python'), 'dpi' => 300,
        ];
    }

    /** @return array<int,FileParseResult> */
    public function run(DocumentRevision $revision, ?int $fileId = null, bool $force = false, array $pages = []): array
    {
        if ($pages && $fileId === null) {
            throw new InvalidArgumentException('Page selection requires a specific file.');
        }
        foreach ($pages as $page) {
            if (!is_int($page) || $page < 1) {
                throw new InvalidArgumentException('Page numbers start at one.');
            }
        }
        $pages = array_unique($pages);
        sort($pages);
        $options = self::options() + ['pages' => $pages];
        if (!$options['languages'] || in_array('', $options['languages'], true)) {
            throw new InvalidArgumentException('Configure OCR languages first.');
        }

        return $this->stage->run($revision, $fileId, $force, 'ocr', self::VERSION, $options,
            function (string $path) use ($pages, $options): array {
                if (!in_array(pathinfo($path, PATHINFO_EXTENSION), ['pdf', ...File::IMAGE_EXTENSIONS], true)) {
                    return ['status' => 'unsupported'];
                }
                $result = $this->reader->read($path, $pages, $options['languages']);
                $statuses = array_column($result['pages'], 'status');
                return [
                    'parser' => $this->reader::class, 'pages' => $result['pages'],
                    'diagnostics' => ['page_count' => $result['count']],
                    'status' => match (true) {
                        in_array('failed', $statuses, true) => 'failed',
                        in_array('ok', $statuses, true) => 'ok',
                        default => 'empty',
                    },
                ];
            });
    }
}
