<?php

namespace App\Console\Commands;

use App\Application\Pipeline\Automation;
use App\Application\Pipeline\PrepareAnalysis;
use App\Jobs\AssessDocumentPii;
use App\Jobs\ExtractDocumentPii;
use App\Jobs\RedactDocument;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\Rules;
use App\Models\PiiExtraction;
use App\Models\PiiRedaction;
use App\Models\TakedownRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Scheduled every minute. Dispatches queue jobs for whatever is behind:
 *
 *  1. pending extraction rows never dispatched, or dispatched too long ago;
 *  2. usable extractions without an assessment at the current rules version,
 *     and documents whose subjects were overridden after the last assessment;
 *  3. new automatic extractions from the selection, subject to the daily
 *     token cap (admin-requested rows are dispatched in step 1 regardless);
 *  4. admin-triggered redactions whose job was lost (still pending long after
 *     they were created, e.g. the worker died mid-run).
 *
 * No public content changes during discovery.
 */
class PiiEnqueue extends Command
{
    public const KEY_LAST_RUN = 'pii.enqueue.last_run';
    public const KEY_CAP_HIT = 'pii.enqueue.cap_hit_on';

    protected $signature = 'pii:enqueue {--dry-run : Report what would be dispatched}';
    protected $description = 'Dispatch PII extraction and assessment jobs for documents behind the current versions';

    public function handle(PrepareAnalysis $analysis): int
    {
        $dry = $this->option('dry-run');
        $requeueAfter = now()->subMinutes((int)config('pii.requeue_after_minutes'));

        $cap = (int)config('pii.daily_token_cap');
        $used = Extractor::tokensUsedToday();

        // 1. pending rows
        $pending = PiiExtraction::query()
            ->where('status', PiiExtraction::STATUS_PENDING)
            ->when($used >= $cap, fn($q) => $q->where(fn($q) => $q
                ->whereNull('requested_by')->orWhere('requested_by', '!=', PiiExtraction::REQUESTED_BY_WORKER)))
            ->where(fn($q) => $q->whereNull('queued_at')->orWhere('queued_at', '<', $requeueAfter))
            ->orderBy('id')
            ->limit(50)
            ->get();
        foreach ($pending as $row) {
            if (!$dry) {
                $row->forceFill(['queued_at' => now()])->save();
                ExtractDocumentPii::dispatch($row->id);
            }
        }

        // A job is pinned to one extraction, even if a newer result exists.
        $assess = DB::table('pii_extractions as e')
            ->where('e.prompt_version', Extractor::PROMPT_VERSION)
            ->whereNull('e.superseded_at')
            ->whereIn('e.status', [PiiExtraction::STATUS_DONE, PiiExtraction::STATUS_TOO_LARGE])
            ->whereNotExists(fn($q) => $q->selectRaw('1')->from('pipeline_tasks as t')
                ->whereColumn('t.extraction_id', 'e.id')->where('t.kind', 'assessment')
                ->whereNotIn('t.status', ['done', 'superseded']))
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('pii_assessments as a')
                    ->whereColumn('a.extraction_id', 'e.id')
                    ->where('a.rules_version', Rules::VERSION)
                    ->whereNotExists(function ($newer) {
                        $newer->selectRaw('1')->from('pii_subjects as s')
                            ->leftJoin('pii_overrides as o', 'o.subject_id', '=', 's.id')
                            ->whereColumn('s.extraction_id', 'e.id')
                            ->where(fn($sub) => $sub->whereRaw('o.id > coalesce(a.last_override_id, 0)')
                                ->orWhere(fn($legacy) => $legacy->whereNull('a.evidence_hash')
                                    ->whereColumn('s.overridden_at', '>=', 'a.computed_at')));
                    });
            })
            ->limit(200)
            ->get(['e.id', 'e.document_id']);
        foreach ($assess as $row) {
            if (!$dry) {
                AssessDocumentPii::dispatch($row->document_id, $row->id);
            }
        }

        // Confirmed takedowns remain eligible for coverage repair when the worker cap is reached.
        $docs = Extractor::selectionQuery()
            ->when($used >= $cap, fn($q) => $q->whereHas('takedownRequests',
                fn($t) => $t->where('status', TakedownRequest::STATUS_PENDING)))
            ->limit(max(0, (int)config('pii.enqueue_batch')))->get(['id']);
        $dispatchedNew = $docs->count();
        if (!$dry) {
            foreach ($docs as $doc) {
                $analysis->request($doc->id);
            }
            if ($used < $cap) {
                Cache::forget(self::KEY_CAP_HIT);
            } else {
                Cache::forever(self::KEY_CAP_HIT, now()->toIso8601String());
            }
        }

        // 4. stale redactions: the job is idempotent (text step only when
        // pending, file step skips files already moved), so re-dispatching is safe.
        $staleRedactions = PiiRedaction::query()
            ->whereNull('reverted_at')
            ->where(fn($q) => $q->whereNull('decision_id')->orWhereHas('decision', fn($decision) => $decision
                ->where('decision', 'redact')->whereNull('superseded_at')
                ->whereIn('outcome', ['requested', 'running', 'verified', 'interrupted', 'retry_requested'])))
            ->where(fn($q) => $q->where('text_status', PiiRedaction::STATUS_PENDING)->orWhere('files_status', PiiRedaction::STATUS_PENDING))
            ->where('updated_at', '<', $requeueAfter)
            ->orderBy('id')
            ->limit(20)
            ->get();
        foreach ($staleRedactions as $redaction) {
            if (!$dry) {
                $redaction->appendLog('requeue', 'stale', ['text' => $redaction->text_status, 'files' => $redaction->files_status]);
                $redaction->save(); // bumps updated_at so it is not re-dispatched every minute
                $requeues = collect($redaction->log)->where('step', 'requeue')->count();
                if ($requeues >= Automation::MAX_ATTEMPTS) {
                    app(Automation::class)->escalate($redaction->document_id, $redaction->revision_id, 'publication',
                        "redaction:$redaction->id", 'interrupted', $requeues);
                }
                RedactDocument::dispatch($redaction->id);
            }
        }

        if (!$dry) {
            Cache::forever(self::KEY_LAST_RUN, now()->toIso8601String());
        }

        $this->line(sprintf(
            '%spending re-dispatched: %d, assessments: %d, new coverage checks: %d, stale redactions: %d, tokens today: %d / %d',
            $dry ? '[dry-run] ' : '', $pending->count(), $assess->count(), $dispatchedNew, $staleRedactions->count(), $used, $cap
        ));
        return self::SUCCESS;
    }
}
