<?php

namespace App\Application\Detection;

use App\Application\Documents\Revisions;
use App\Application\Parsing\ParseInventory;
use App\Lib\Pii\Grounding;
use App\Lib\Pii\OriginalText;
use App\Models\Document;
use App\Models\DocumentContent;
use App\Models\DocumentRevision;

final class BuildDocumentContent
{
    public const VERSION = 2;

    public function handle(DocumentRevision $revision): DocumentContent
    {
        $inventory = $this->inventory(
            app(Revisions::class)->snapshot($revision),
            app(ParseInventory::class)->latest($revision),
            (bool)$revision->staged,
        );
        $inventory['complete'] = $inventory['complete'] && !$revision->needs_review;
        $hash = Revisions::digest([self::VERSION, $revision->id, $inventory]);

        return DocumentContent::firstOrCreate(['fingerprint' => $hash], $inventory + [
            'document_id' => $revision->document_id, 'revision_id' => $revision->id,
        ]);
    }

    /** The same inventory feeds manual planning, deterministic sweeps and the model. */
    public function inventory(Document $document, array $parsed = [], bool $staged = false): array
    {
        $document->loadMissing(['organisation', 'files.signatures']);
        $surfaces = $sources = $coverage = $parseIds = [];
        $complete = true;
        $add = static function (string $key, ?string $value, ?int $file = null, ?int $page = null) use (&$surfaces, &$sources) {
            if ($value !== null && trim($value) !== '') {
                $surfaces[$key] = $value;
                $sources[$key] = ['file_id' => $file, 'page' => $page];
            }
        };
        $add('organisation', $document->organisation?->name);
        foreach (['type', 'function', 'method', 'series', 'dossier', 'title', 'to', 'responsible', 'reference', 'ai_title'] as $field) {
            $add($field, $document->$field);
        }
        $add('registration_date', $document->registration_date?->format('d.m.Y'));
        $add('ai_summary', Grounding::stripHtml($document->ai_summary));
        $original = app(OriginalText::class);
        $parents = $document->files->pluck('parent_id')->filter()->flip();
        foreach ($document->files as $file) {
            $id = $file->id;
            $result = $parsed[$id] ?? null;
            $paged = $file->isImage() || $file->getExtension() === 'pdf';
            $container = isset($parents[$id]) || $file->signatures->isNotEmpty();
            $add("filename:$id", $file->name, $id);
            $body = $result ? $result['contents'] : $file->contents;
            $html = $result ? $result['html'] : $file->html;
            $add("body:$id", $body, $id);
            $add("html:$id", Grounding::stripHtml($html), $id);
            if ($result) {
                $parseIds[$id] = $result['result_ids'];
                $coverage["body:$id"] = $result['status'];
                $complete = $complete && ($result['complete'] || ($container && $result['status'] === 'empty'));
                foreach ($result['pages'] as $number => $page) {
                    $coverage["page:$id:$number"] = $page['status'];
                    $add("page:$id:$number", $page['text'], $id, $number);
                }
                // Compatibility columns remain public until a verified publication.
                if ($body !== $file->contents) {
                    $add("stored_body:$id", $file->contents, $id);
                }
                if ($html !== $file->html) {
                    $add("stored_html:$id", Grounding::stripHtml($file->html), $id);
                }
            } else {
                $coverage["body:$id"] = match (true) {
                    $file->status === 'failed' => 'failed',
                    isset($surfaces["body:$id"]) || isset($surfaces["html:$id"]) => 'ok',
                    $paged => 'needs_ocr',
                    $container => 'empty',
                    $file->status === 'unsupported' => 'unsupported',
                    in_array($file->getExtension(), ['asice', 'bdoc', 'ddoc', 'zip', 'txt', 'eml'], true) => 'empty',
                    default => 'unsupported',
                };
                if (in_array($coverage["body:$id"], ['needs_ocr', 'unsupported', 'failed'], true)) {
                    $complete = false;
                }
            }
            // An aggregate conversion can contain a readable heading and omit a
            // scanned body. Newly staged files need coverage for every page.
            if ($paged && empty($result['native_inspected'])) {
                $coverage["native:$id"] = 'uninspected';
                if ($staged) {
                    $coverage["body:$id"] = $coverage["body:$id"] === 'failed' ? 'failed' : 'needs_ocr';
                    $complete = false;
                }
            }
            foreach ($file->signatures as $sig) {
                $add("signature:$sig->id", trim("$sig->name $sig->pno $sig->signing_time"), $id);
            }
            foreach ($result['signatures'] ?? [] as $n => $sig) {
                $add("parsed_signature:$id:$n", trim(implode(' ', array_intersect_key($sig, array_flip(['name', 'pno', 'signing_time'])))), $id);
            }
            if (OriginalText::applies($file)) {
                try {
                    $extra = $original->readExtra($file);
                    if (!mb_check_encoding((string)$extra, 'UTF-8')) {
                        throw new \RuntimeException('Unreadable source encoding');
                    }
                    $coverage["extra:$id"] = trim((string)$extra) === '' ? 'empty' : 'ok';
                    $add("extra:$id", $extra, $id);
                } catch (\Throwable) {
                    $coverage["extra:$id"] = 'failed';
                    $complete = false;
                }
            }
        }
        return compact('surfaces', 'sources', 'coverage', 'complete') + ['parse_ids' => $parseIds];
    }
}
