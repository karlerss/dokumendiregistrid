<?php

namespace App\Lib\Pii;

use App\Application\Detection\BuildDocumentContent;
use App\Models\Document;
use App\Models\DocumentContent;

/**
 * Split the complete inventory, including large metadata and headings.
 * Offsets are measured in characters of the original source, before normalization.
 */
class PromptBuilder
{
    private array $surfaces;
    private array $coverage;
    private array $chunks = [];
    private array $ranges = [];
    private bool $truncated = false;

    public function __construct(Document|DocumentContent $input)
    {
        if ($input instanceof Document) {
            $inventory = app(BuildDocumentContent::class)->inventory($input);
            $this->surfaces = $inventory['surfaces'];
            $this->coverage = $inventory['coverage'];
        } else {
            $this->surfaces = $input->surfaces;
            $this->coverage = $input->coverage;
        }
    }

    public static function systemPrompt(bool $continuation = false): string
    {
        $prompt = file_get_contents(resource_path('prompts/pii_extract_v' . Extractor::PROMPT_VERSION . '.md'));
        if ($continuation) {
            $prompt .= "\nIf the input starts with a Context block, use it only to interpret roles and references "
                . "in the Text block. Extract people and evidence only from the Text block. "
                . "Do not assume people with the same name are identical.";
        }
        return $prompt;
    }

    /** Repeat a bounded introduction from this file, outside the ranges being extracted. */
    private function context(string $source, int $offset, int $limit): string
    {
        if ($limit < 2048 || !preg_match('/^(body|page|html):(-?\d+)(?::\d+)?$/', $source, $match)) {
            return '';
        }
        $file = $match[2];
        $first = $match[1] === 'page' ? "page:$file:1" : $source;
        $budget = min(3200, intdiv($limit, 8));
        $context = '';
        foreach (['organisation', 'type', 'title', "filename:$file"] as $field) {
            if (isset($this->surfaces[$field])) {
                $context .= $field.': '.mb_substr($this->surfaces[$field], 0, 160)."\n";
            }
        }
        $intro = $this->surfaces[$first] ?? '';
        $context .= mb_substr($intro, 0, $first === $source ? min($offset, $budget) : $budget);
        return $context === '' ? '' : "## Context\n".mb_substr($context, 0, $budget)."\n\n## Text\n";
    }

    /** @return string[] */
    public function chunks(): array
    {
        if ($this->chunks) {
            return $this->chunks;
        }
        $limit = (int)config('pii.max_input_chars');
        if ($limit < 1) {
            throw new \InvalidArgumentException('PII_MAX_INPUT_CHARS must be positive.');
        }
        $maxFile = (int)config('pii.max_file_chars');
        if ($maxFile < 0) {
            throw new \InvalidArgumentException('PII_MAX_FILE_CHARS cannot be negative.');
        }
        $remaining = [];
        $chunk = '';
        $index = 0;
        foreach ($this->surfaces as $key => $text) {
            $length = mb_strlen($text);
            if ($maxFile > 0 && preg_match('/^(?:body|page):(-?\d+)/', $key, $matches)) {
                $id = $matches[1];
                $remaining[$id] ??= $maxFile;
                if ($length > $remaining[$id]) {
                    $length = max(0, $remaining[$id]);
                    $this->truncated = true;
                }
                $remaining[$id] -= $length;
            }
            $offset = 0;
            while ($offset < $length) {
                $label = match ($key) {
                    'to' => 'Adressaat (registri väli)',
                    'responsible' => 'Vastutaja (registri väli)',
                    'title' => 'Pealkiri',
                    'organisation' => 'Dokumendiregister',
                    default => $key,
                };
                $heading = "## [$label @$offset]\n";
                if (mb_strlen($heading) >= $limit) {
                    $heading = '';
                }
                $prefix = $chunk === '' && $index > 0
                    ? $this->context($key, $offset, $limit).$heading
                    : ($chunk === '' ? '' : "\n\n").$heading;
                $budget = $limit - mb_strlen($chunk) - mb_strlen($prefix);
                if ($budget <= 0 || ($chunk !== '' && $budget < min(64, $length - $offset))) {
                    $this->chunks[$index++] = $chunk;
                    $chunk = '';
                    continue;
                }
                $size = min($budget, $length - $offset);
                $part = mb_substr($text, $offset, $size);
                // Keep words intact when a nearby natural break is available.
                if ($size === $budget && $length > $offset + $size && $size > 64) {
                    $break = max(mb_strrpos($part, ' ') ?: 0, mb_strrpos($part, "\n") ?: 0);
                    if ($break > $size * .75) {
                        $size = $break + 1;
                        $part = mb_substr($part, 0, $size);
                    }
                }
                $chunk .= $prefix . $part;
                $this->ranges[$index][] = ['source' => $key, 'offset' => $offset, 'length' => $size];
                $offset += $size;
                if ($offset < $length) {
                    // Keep a name or identifier spanning this boundary visible to the next call.
                    // Always advance, even with a tiny remaining prompt budget.
                    $offset -= min(128, intdiv($size, 4));
                    $this->chunks[$index++] = $chunk;
                    $chunk = '';
                }
            }
        }
        if ($chunk !== '') {
            $this->chunks[$index] = $chunk;
        }
        return $this->chunks;
    }

    public function ranges(): array
    {
        $this->chunks();
        return $this->ranges;
    }

    public function inputChars(): int
    {
        return array_sum(array_map('mb_strlen', $this->chunks()));
    }

    public function wasTruncated(): bool
    {
        $this->chunks();
        return $this->truncated;
    }

    public function hasTextContent(): bool
    {
        foreach ($this->surfaces as $key => $text) {
            if (preg_match('/^(?:page|body|html|extra):/', $key)) {
                return true;
            }
        }
        return false;
    }

    public function needsOcr(): bool
    {
        return in_array('needs_ocr', $this->coverage, true);
    }
}
