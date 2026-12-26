<?php

namespace App\Application\Detection;

use App\Domain\Detection\Detector;
use App\Lib\LLM\AiProvider;
use App\Lib\LLM\InvalidModelResponse;
use App\Lib\Pii\PromptBuilder;
use App\Lib\Pii\Schema;
use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;
use Illuminate\Support\Facades\DB;

/** Requests belong to one immutable content and configuration. Failed attempts are retained. */
final class DetectWithLlm implements Detector
{
    public const VERSION = 2;

    public function __construct(private AiProvider $ai) {}

    public function handle(DocumentContent $content, PiiDetectorRun $run, string $actor): array
    {
        $builder = new PromptBuilder($content);
        $responses = [];
        $system = PromptBuilder::systemPrompt();
        $schema = Schema::json();
        $ranges = $builder->ranges();
        foreach ($builder->chunks() as $index => $chunk) {
            $input = ['detector_run_id' => $run->id, 'chunk' => $index, 'input_hash' => hash('sha256', $chunk)];
            $saved = DB::table('pii_model_requests')->where($input)->where('status', 'done')->first();
            if ($saved) {
                $responses[] = json_decode($saved->response, true, flags: JSON_THROW_ON_ERROR);
                continue;
            }

            $id = DB::table('pii_model_requests')->insertGetId($input + [
                'document_id' => $content->document_id, 'requested_by' => $actor,
                'status' => 'running', 'input_chars' => mb_strlen($chunk), 'model' => config('pii.model'),
                'ranges' => json_encode($ranges[$index], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $request = DB::table('pii_model_requests')->where('id', $id);
            try {
                $result = $this->ai->getJsonWithUsage($system, $chunk, $schema);
                if (!is_array($result['data']['subjects'] ?? null)) {
                    throw new InvalidModelResponse($result['input_tokens'], $result['output_tokens']);
                }
                $request->update([
                    'status' => 'done', 'response' => json_encode($result['data'], JSON_THROW_ON_ERROR),
                    'model' => $result['model'] ?: config('pii.model'), 'input_tokens' => $result['input_tokens'],
                    'output_tokens' => $result['output_tokens'], 'updated_at' => now(),
                ]);
                $responses[] = $result['data'];
            } catch (\Throwable $e) {
                $request->update([
                    'status' => 'failed', 'error' => $e::class, 'updated_at' => now(),
                    'input_tokens' => $e instanceof InvalidModelResponse ? $e->inputTokens : 0,
                    'output_tokens' => $e instanceof InvalidModelResponse ? $e->outputTokens : 0,
                ]);
                throw new \RuntimeException("Model request #$id failed");
            }
        }
        $run->truncated = $builder->wasTruncated();
        return $responses;
    }
}
