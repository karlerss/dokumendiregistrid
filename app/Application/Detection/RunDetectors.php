<?php

namespace App\Application\Detection;

use App\Lib\Pii\Extractor;
use App\Lib\Pii\Grounding;
use App\Lib\Pii\PromptBuilder;
use App\Lib\Pii\Schema;
use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;
use App\Models\PiiExtraction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class RunDetectors
{
    private const ACTIONS = [
        'personal-code' => DetectPersonalCodes::class,
        'contacts' => DetectContacts::class,
        'llm' => DetectWithLlm::class,
    ];
    public const ALL = ['personal-code', 'contacts', 'llm'];

    // Offline detectors are available only for explicitly selected diagnostics.
    public const DEFAULTS = ['llm'];

    public static function configuration(string $name): string
    {
        $class = self::ACTIONS[$name] ?? throw new \InvalidArgumentException('Unknown detector');
        $settings = [$class::VERSION];
        if ($name === 'llm') {
            // Keep existing API detector hashes stable when the optional driver is installed.
            if (config('pii.driver') !== 'openai') {
                $settings[] = config('pii.driver');
            }
            $settings[] = [
                Extractor::PROMPT_VERSION, PromptBuilder::systemPrompt(), PromptBuilder::systemPrompt(true), Schema::json(),
                config('pii.model'), config('pii.max_input_chars'), config('pii.max_file_chars'),
            ];
        }
        return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    }

    /** @return list<PiiDetectorRun> */
    public function handle(DocumentContent $content, array $detectors = self::DEFAULTS, bool $force = false, ?PiiExtraction $pending = null): array
    {
        $runs = [];
        foreach (array_unique($detectors) as $name) {
            $config = self::configuration($name);
            $key = "pii:detect:$content->id:$name:$config";
            $runs[] = Cache::lock($key, 3900)->block(5, function () use ($content, $name, $config, $pending, $force) {
                $inputs = ['content_id' => $content->id, 'detector' => $name, 'configuration' => $config];
                $run = $force ? null : PiiDetectorRun::where($inputs)->latest('id')->first();
                if ($run?->status === 'done') {
                    return $run;
                }
                $run ??= new PiiDetectorRun($inputs + ['document_id' => $content->document_id]);
                $run->status = 'running';
                $run->save();
                try {
                    $results = app(self::ACTIONS[$name])->handle($content, $run, $pending);
                    DB::transaction(function () use ($content, $run, $results) {
                        $this->recordFindings($content, $run, $results);
                        $run->status = 'done';
                        $run->results = $results;
                        $run->save();
                    });
                } catch (\Throwable $e) {
                    $run->status = $e instanceof ModelBudgetDeferred ? 'deferred' : 'failed';
                    $run->save();
                    throw $e;
                }
                return $run;
            });
        }
        return $runs;
    }

    /** @return list<PiiDetectorRun> */
    public function latest(DocumentContent $content, ?array $detectors = null): array
    {
        $runs = [];
        foreach ($detectors ?? self::DEFAULTS as $name) {
            $run = PiiDetectorRun::where('content_id', $content->id)
                ->where('detector', $name)->where('configuration', self::configuration($name))
                ->where('status', 'done')->latest('id')->first();
            if ($run) {
                $runs[] = $run;
            } elseif ($detectors !== null) {
                throw new \RuntimeException("Missing detector result for $name");
            }
        }
        return $runs;
    }

    private function recordFindings(DocumentContent $content, PiiDetectorRun $run, array $results): void
    {
        $sources = $content->sources;
        $surfaces = $content->surfaces;
        $ranges = DB::table('pii_model_requests')->where('detector_run_id', $run->id)
            ->where('status', 'done')->pluck('ranges', 'chunk');
        $batch = [];
        foreach ($results as $chunk => $result) {
            $window = isset($ranges[$chunk]) ? json_decode($ranges[$chunk], true, flags: JSON_THROW_ON_ERROR) : null;
            $segments = $window ?? array_map(fn($key) => ['source' => $key, 'offset' => 0], array_keys($surfaces));
            foreach ($segments as $index => $segment) {
                $text = $surfaces[$segment['source']];
                $segments[$index]['text'] = $window === null ? $text : mb_substr($text, $segment['offset'], $segment['length']);
            }
            $evidence = [];
            foreach ($result['subjects'] ?? [] as $subject) {
                $values = [
                    $subject['name'] ?? null, $subject['personal_code'] ?? null,
                    ...($subject['surface_forms'] ?? []), ...array_column($subject['identifiers'] ?? [], 'value'),
                ];
                foreach (array_filter($values) as $value) {
                    $evidence[$value] = $subject['confidence'] ?? null;
                }
            }
            foreach ($evidence as $value => $confidence) {
                $finding = [
                    'document_id' => $content->document_id, 'detector_run_id' => $run->id,
                    'detector' => $run->detector, 'chunk' => $window === null ? null : $chunk,
                    'evidence' => (string)$value, 'confidence' => $confidence,
                ];
                $matched = false;
                $words = explode(' ', Grounding::normalize((string)$value));
                $pattern = implode('[\s\x{200B}\x{FEFF}]+', array_map(fn($word) => preg_quote($word, '/'), $words));
                if ($run->detector === 'personal-code') {
                    $pattern = '(?<!\d)' . $pattern . '(?!\d)';
                }
                foreach ($segments as $range) {
                    $source = $range['source'];
                    $text = $range['text'];
                    if ($pattern === '' || !preg_match_all("/$pattern/u", $text, $matches, PREG_OFFSET_CAPTURE)) {
                        continue;
                    }
                    $previous = $offset = 0;
                    foreach ($matches[0] as [$hit, $byte]) {
                        $offset += mb_strlen(substr($text, $previous, $byte - $previous));
                        $previous = $byte;
                        $batch[] = $finding + $sources[$source] + [
                            'source' => $source, 'offset' => $range['offset'] + $offset, 'length' => mb_strlen($hit),
                        ];
                        $matched = true;
                        if (count($batch) >= 80) {
                            DB::table('pii_findings')->insert($batch);
                            $batch = [];
                        }
                    }
                }
                if (!$matched) {
                    $batch[] = $finding + ['source' => null, 'file_id' => null, 'page' => null, 'offset' => null, 'length' => null];
                    if (count($batch) >= 80) {
                        DB::table('pii_findings')->insert($batch);
                        $batch = [];
                    }
                }
            }
        }
        foreach (array_chunk($batch, 80) as $rows) {
            DB::table('pii_findings')->insert($rows);
        }
    }
}
