<?php

namespace App\Application\Pipeline;

use App\Application\Documents\DocumentLock;
use App\Jobs\AssessDocumentPii;
use App\Jobs\RunPipelineTask;
use App\Lib\Compliance\ReviewQueue;
use App\Lib\Pii\Extractor;
use App\Models\Document;
use App\Models\PipelineTask;
use App\Models\ReviewItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Durable dispatch intents. Queue payloads carry only an ID and a single-use claim. */
final class Automation
{
    public const MAX_ATTEMPTS = 3;

    public function schedule(int $documentId, ?int $revisionId, string $kind, string $key,
        ?int $redactionId = null, ?int $fileId = null): void
    {
        PipelineTask::firstOrCreate([
            'task_key' => PipelineTask::key($documentId, $revisionId, $kind, $key),
        ], [
            'document_id' => $documentId, 'revision_id' => $revisionId, 'kind' => $kind,
            'redaction_id' => $redactionId, 'file_id' => $fileId, 'available_at' => now(),
        ]);
    }

    /** Dispatch only committed work, recovering abandoned claims after the longest job reservation. */
    public function dispatch(int $limit): int
    {
        $sent = 0;
        $tasks = PipelineTask::whereIn('status', ['pending', 'retry', 'queued', 'running'])
            ->where('available_at', '<=', now())->orderBy('available_at')->orderBy('id')->limit($limit)->get();
        foreach ($tasks as $task) {
            $attempts = $task->attempts + (int)($task->status === 'queued');
            if ($attempts >= self::MAX_ATTEMPTS) {
                $task->attempts = $attempts;
                $this->finish($task, 'review', 'interrupted');
                continue;
            }
            $claim = (string) Str::uuid();
            $won = PipelineTask::whereKey($task->id)->where('status', $task->status)
                ->where('claim', $task->claim)->where('available_at', '<=', now())
                ->update([
                    'status' => 'queued', 'claim' => $claim, 'available_at' => now()->addMinutes(70),
                    // A dispatch lost before the job started also counts toward the limit.
                    'attempts' => $attempts,
                ]);
            if ($won) {
                RunPipelineTask::dispatch($task->id, $claim)->afterCommit();
                $sent++;
            }
        }
        return $sent;
    }

    public function run(int $id, string $claim): void
    {
        $task = PipelineTask::whereKey($id)->where('claim', $claim)->where('status', 'queued')->first();
        if (!$task) {
            return;
        }
        app(DocumentLock::class)->run($task->document_id, function () use ($task, $claim) {
            $won = PipelineTask::whereKey($task->id)->where('claim', $claim)->where('status', 'queued')
                ->update(['status' => 'running', 'available_at' => now()->addMinutes(70)]);
            if (!$won) {
                return;
            }
            $task->refresh();
            $task->increment('attempts');
            try {
                $result = match ($task->kind) {
                    'coverage' => app(PrepareAnalysis::class)->run($task),
                    'assessment' => (new AssessDocumentPii($task->document_id, $task->extraction_id))->retryAssessment(),
                    'file' => app(PublicationChecks::class)->file($task),
                    'exposure' => app(PublicationChecks::class)->exposure($task),
                    default => 'review',
                };
                $error = in_array($result, ['retry', 'review'], true) ? $task->kind : null;
            } catch (\Throwable $e) {
                // Storage, conversion and HTTP errors may include source text and private keys.
                $result = 'retry';
                $error = class_basename($e);
            }
            $this->finish($task, $result, $error);
        });
    }

    /** Record a terminal issue from the existing extraction or publication queues exactly once. */
    public function escalate(int $documentId, ?int $revisionId, string $kind, string $key, string $error, int $attempts = 0): void
    {
        DB::transaction(function () use ($documentId, $revisionId, $kind, $key, $error, $attempts) {
            $this->schedule($documentId, $revisionId, $kind, $key);
            $task = PipelineTask::where('task_key', PipelineTask::key($documentId, $revisionId, $kind, $key))
                ->where('status', 'pending')->first();
            if ($task) {
                $task->attempts = $attempts;
                $this->finish($task, 'review', $error);
            }
        }, 3);
    }

    private function finish(PipelineTask $task, string $result, ?string $error): void
    {
        if ($result === 'retry' && $task->attempts >= self::MAX_ATTEMPTS) {
            $result = 'review';
        }
        if ($result === 'deferred') {
            PipelineTask::whereKey($task->id)->where('claim', $task->claim)->update([
                'status' => 'pending', 'claim' => null, 'attempts' => $task->attempts - 1,
                'available_at' => now()->addMinutes(15),
            ]);
            return;
        }
        DB::transaction(function () use ($task, $result, $error) {
            // A killed worker may have persisted pages before its finally block ran.
            if ($error === 'interrupted' && $task->kind === 'coverage' && $task->revision_id) {
                $task->parse_cursor = Extractor::parseCursor($task->revision_id);
            }
            $updated = PipelineTask::whereKey($task->id)->where('claim', $task->claim)->where('status', $task->status)
                ->update([
                    'status' => $result, 'attempts' => $task->attempts, 'parse_cursor' => $task->parse_cursor, 'claim' => null, 'error' => $error, 'notified_at' => null,
                    'available_at' => $result === 'retry' ? now()->addMinutes($task->attempts === 1 ? 5 : 30) : now(),
                ]);
            if ($updated && $result === 'done' && in_array($task->kind, ['coverage', 'exposure'], true)) {
                PipelineTask::where('document_id', $task->document_id)->where('kind', $task->kind)
                    ->when($task->kind === 'coverage', fn($q) => $q->where('revision_id', $task->revision_id))
                    ->where('status', 'review')->update(['status' => 'done']);
            }
            // Publication failures reopen their originating review in Redactor.
            if (!$updated || $result !== 'review' || $task->kind === 'publication') {
                return;
            }
            $doc = Document::whereNull('removed_at')->find($task->document_id);
            if ($doc && $doc->reviewItems()->latest('id')->value('decision') !== ReviewItem::DECISION_KEEP) {
                app(ReviewQueue::class)->flag($doc, null, ReviewItem::SOURCE_PII, ReviewItem::PRIORITY_NAMED,
                    "pipeline #{$task->id}", 'Automaatne töötlemine vajab kontrolli.',
                    ['pipeline_task_id' => $task->id, 'revision_id' => $task->revision_id]);
            }
        }, 3);
    }
}
