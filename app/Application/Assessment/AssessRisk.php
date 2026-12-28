<?php

namespace App\Application\Assessment;

use App\Application\Documents\Revisions;
use App\Lib\Pii\Rules;
use App\Models\PiiAssessment;
use App\Models\PiiExtraction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Assess a specific result without running any detection or public actions. */
final class AssessRisk
{
    public function __construct(private Rules $rules = new Rules()) {}

    public function handle(PiiExtraction $extraction): PiiAssessment
    {
        if (!in_array($extraction->status, [PiiExtraction::STATUS_DONE, PiiExtraction::STATUS_TOO_LARGE], true)) {
            throw new \RuntimeException('A grounded extraction is required');
        }

        return DB::transaction(function () use ($extraction) {
            $subjects = $extraction->subjects()->orderBy('id')->get();
            if ($existing = $this->current($extraction, $subjects)) {
                return $existing;
            }
            $result = $this->rules->assess($extraction, $subjects);
            return PiiAssessment::create($result + [
                'document_id' => $extraction->document_id, 'revision_id' => $extraction->revision_id,
                'extraction_id' => $extraction->id, 'rules_version' => Rules::VERSION,
                'computed_at' => now(), 'evidence_hash' => $this->hash($extraction, $subjects),
                'last_override_id' => DB::table('pii_overrides')->whereIn('subject_id', $subjects->modelKeys())->max('id'),
            ]);
        }, 3);
    }

    private function hash(PiiExtraction $extraction, Collection $subjects): string
    {
        return Revisions::digest([
            $extraction->flags, $extraction->raw_response['restriction_stamp_basis'] ?? null,
            $subjects->map(fn($s) => $s->only([
                'id', 'name', 'personal_code', 'context', 'subject_flags', 'context_override',
                'override_note', 'overridden_at', 'overridden_by', 'surface_forms', 'identifiers',
            ]))->all(),
        ]);
    }

    public function current(PiiExtraction $extraction, ?Collection $subjects = null): ?PiiAssessment
    {
        $assessment = $extraction->assessments()->currentVersion()->latest('id')->first();
        if (!$assessment || ($assessment->revision_id !== null && $assessment->revision_id !== $extraction->revision_id)) {
            return null;
        }
        $subjects ??= $extraction->subjects()->orderBy('id')->get();
        if ($assessment->evidence_hash !== null) {
            return $this->hash($extraction, $subjects) === $assessment->evidence_hash ? $assessment : null;
        }
        // Legacy rows predate evidence hashes. Any newer or same-second override requires reassessment.
        $lastOverride = $subjects->max('overridden_at');
        return !$lastOverride || $assessment->computed_at->gt($lastOverride) ? $assessment : null;
    }
}
