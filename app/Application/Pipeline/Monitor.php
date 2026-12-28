<?php

namespace App\Application\Pipeline;

use App\Models\PipelineTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

/** Shared, read-only view of actionable work. Never load document text, actors or diagnostics. */
final class Monitor
{
    public const STALLED_HOURS = 2;

    public const HISTORY_LIMIT = 10_000;

    public const STATES = [
        'attention' => 'Vajab tähelepanu',
        'review' => 'Vajab läbivaatamist',
        'exhausted' => 'Katsed ammendunud',
        'stalled' => 'Seiskunud',
        'pending' => 'Ootel',
        'queued' => 'Järjekorras',
        'running' => 'Töös',
        'retry' => 'Uuel katsel',
        'done' => 'Valmis',
        'superseded' => 'Aegunud',
        'all' => 'Kõik',
    ];

    public const KINDS = [
        'coverage' => 'Andmete täielikkus',
        'file' => 'Faili töötlemine',
        'exposure' => 'Avaliku ligipääsu kontroll',
        'detection' => 'Isikuandmete tuvastamine',
        'assessment' => 'Riskihinnang',
        'publication' => 'Avaldamine',
    ];

    public function tasks(string $state, ?int $documentId = null): Builder
    {
        $query = PipelineTask::query()->when($documentId, fn ($q) => $q->where('document_id', $documentId));
        if ($state === 'all') {
            return $query;
        }
        if ($state === 'exhausted') {
            return $query->where('status', 'review')->where('attempts', '>=', Automation::MAX_ATTEMPTS);
        }
        if (! in_array($state, ['attention', 'stalled'], true)) {
            return $query->where('status', $state);
        }

        $cutoff = now()->subHours(self::STALLED_HOURS);

        return $query->where(function ($q) use ($state, $cutoff) {
            $q->whereIn('status', ['pending', 'queued', 'running', 'retry'])
                ->where('updated_at', '<=', $cutoff)
                ->where(fn ($due) => $due->whereIn('status', ['queued', 'running'])->orWhere('available_at', '<=', $cutoff));
            if ($state === 'attention') {
                $q->orWhere('status', 'review');
            }
        });
    }

    public function counts(?int $documentId = null): array
    {
        $counts = $this->tasks('all', $documentId)->selectRaw('status, count(*) as total')
            ->groupBy('status')->pluck('total', 'status')->all();
        $counts['all'] = array_sum($counts);
        $counts['exhausted'] = $this->tasks('exhausted', $documentId)->count();
        $counts['stalled'] = $this->tasks('stalled', $documentId)->count();
        $counts['attention'] = $counts['stalled'] + ($counts['review'] ?? 0);

        return $counts;
    }

    /** Bound history scans independently of the size and age of the registry. */
    public function history(): array
    {
        $extractions = $this->recent('pii_extractions', ['status', 'started_at', DB::raw('error is not null as has_error')])
            ->selectRaw("case when status = 'pending' and has_error then 'retry'
                when status = 'pending' and started_at is not null then 'running' else status end as state");
        $redactions = $this->recent('pii_redactions', ['text_status', 'files_status', 'reverted_at'])
            ->selectRaw("case when reverted_at is not null then 'reverted'
                when text_status = 'failed' or files_status = 'failed' then 'failed'
                when text_status = 'pending' or files_status = 'pending' then 'pending'
                when files_status = 'partially_applied' then 'partial'
                when text_status = 'applied' then 'done' else 'skipped' end as state");
        $runs = $this->recent('pipeline_runs', ['status'])
            ->selectRaw("case when status = 'requested' then 'pending' else status end as state");

        $rows = [];
        foreach (['Ekstraktsioonid' => $extractions, 'Redigeerimised' => $redactions, 'Töövood' => $runs] as $title => $query) {
            $rows[$title] = $query->selectRaw('count(*) as total')->groupBy('state')->pluck('total', 'state')->all();
        }

        return $rows;
    }

    private function recent(string $table, array $fields): Query
    {
        $recent = DB::table($table)->select($fields)->orderByDesc('id')->limit(self::HISTORY_LIMIT);

        return DB::query()->fromSub($recent, 'recent');
    }
}
