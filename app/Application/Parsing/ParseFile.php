<?php

namespace App\Application\Parsing;

use App\Domain\Parsing\Attachment;
use App\Lib\Parser\FileParser;
use App\Lib\Parser\PagedParser;
use App\Models\DocumentRevision;
use App\Models\FileParseResult;

final class ParseFile
{
    public const VERSION = 'parse-v1';

    public function __construct(private FileStage $stage) {}

    /** Tree for registry ingestion and private replacement, with configured Docling conversion. */
    public function tree(string $path): Attachment
    {
        return FileParser::forPath($path)->tree();
    }

    public static function options(): array
    {
        return [
            'docling' => hash('sha256', (string)config('services.docling.url')),
            'python' => config('pii.python_identity') ?? config('pii.python'), 'soffice' => config('pii.soffice'),
        ];
    }

    /** @return array<int,FileParseResult> */
    public function run(DocumentRevision $revision, ?int $fileId = null, bool $force = false): array
    {
        return $this->stage->run($revision, $fileId, $force, 'parse', self::VERSION, self::options(),
            static function (string $path, array $file, ?FileParseResult $previous) use ($revision): array {
                $parser = FileParser::forPath($path, standalone: true);
                $tree = $parser instanceof PagedParser ? $parser->tree($previous?->pages ?? []) : $parser->tree();
                $attachments = array_map(fn (Attachment $child) => $child->evidence(), $tree->children);
                $diagnostics = $tree->diagnostics;
                // New or missing children require revision review before automated decisions.
                if (empty($file['detached']) && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['asice', 'bdoc', 'eml', 'msg'], true)) {
                    $expected = collect($revision->files)->where('parent_id', $file['id'])->pluck('hash')->sort()->values();
                    if ($expected->all() !== collect($attachments)->pluck('hash')->sort()->values()->all()) {
                        $diagnostics['tree_mismatch'] = true;
                    }
                }
                return [
                    'parser' => $tree->parser, 'status' => $tree->status,
                    'contents' => $tree->contents, 'html' => $tree->html, 'pages' => $tree->pages,
                    'attachments' => $attachments, 'signatures' => $tree->signatures, 'diagnostics' => $diagnostics,
                ];
            });
    }
}
