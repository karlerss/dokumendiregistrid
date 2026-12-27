<?php

namespace App\Application\Detection;

use App\Domain\Detection\Detector;
use App\Lib\LLM\AiProvider;
use App\Lib\LLM\InvalidModelResponse;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\PromptBuilder;
use App\Lib\Pii\Schema;
use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;
use App\Models\PiiExtraction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Requests belong to one immutable content and configuration. Failed attempts are retained. */
final class DetectWithLlm implements Detector
{
    public const VERSION = 3;

    public function __construct(private AiProvider $ai) {}

    public function handle(DocumentContent $content, PiiDetectorRun $run, ?PiiExtraction $pending): array
    {
        $builder = new PromptBuilder($content);
        $actor = $pending?->origin() ?? PiiExtraction::REQUESTED_BY_ADMIN;
        $requests = DB::table('pii_model_requests')->where('detector_run_id', $run->id)->where('status', 'done');
        $saved = (clone $requests)->pluck('input_hash', 'chunk');
        $called = false;
        $system = PromptBuilder::systemPrompt();
        $schema = Schema::json();
        $ranges = $builder->ranges();
        foreach ($builder->chunks() as $index => $chunk) {
            $input = ['detector_run_id' => $run->id, 'chunk' => $index, 'input_hash' => hash('sha256', $chunk)];
            if (isset($saved[$index])) {
                if ($saved[$index] !== $input['input_hash']) {
                    throw new \RuntimeException('Saved chunk does not match the current input.');
                }
                continue;
            }
            // A long document can outlive the queue timeout. Each queued Codex job
            // makes one new call. Synchronous commands have no scheduler to resume them.
            if ($pending && $called && config('pii.driver') === 'codex') {
                throw new ModelBudgetDeferred();
            }

            // Only the provider knows the final token count. Serialize worker calls
            // through the usage write so two documents cannot spend the same balance.
            $lock = $actor === PiiExtraction::REQUESTED_BY_WORKER ? Cache::lock('pii:worker-model-budget', 1000) : null;
            if ($lock && !$lock->get()) {
                throw new ModelBudgetDeferred();
            }
            try {
                if ($lock && Extractor::tokensUsedToday() >= (int)config('pii.daily_token_cap')) {
                    throw new ModelBudgetDeferred();
                }
                $this->request($input + [
                    'document_id' => $content->document_id, 'requested_by' => $actor,
                    'ranges' => json_encode($ranges[$index], JSON_THROW_ON_ERROR),
                ], $system, $chunk, $schema);
                $called = true;
            } finally {
                $lock?->release();
            }
        }
        $completed = $requests->orderBy('chunk')->get(['chunk', 'response']);
        if ($completed->pluck('chunk')->all() !== array_keys($ranges)) {
            throw new \RuntimeException('Expected exactly one completed response per chunk.');
        }
        $run->truncated = $builder->wasTruncated();
        return $completed->map(fn($row) => json_decode($row->response, true, flags: JSON_THROW_ON_ERROR))->all();
    }

    private function request(array $input, string $system, string $chunk, array $schema): void
    {
        $id = DB::table('pii_model_requests')->insertGetId($input + [
            'status' => 'running', 'input_chars' => mb_strlen($chunk), 'model' => config('pii.model'),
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
        } catch (\Throwable $e) {
            $request->update([
                'status' => 'failed', 'error' => $e::class, 'updated_at' => now(),
                'input_tokens' => $e instanceof InvalidModelResponse ? $e->inputTokens : 0,
                'output_tokens' => $e instanceof InvalidModelResponse ? $e->outputTokens : 0,
            ]);
            throw new \RuntimeException("Model request #$id failed");
        }
    }
}
