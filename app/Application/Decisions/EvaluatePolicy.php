<?php

namespace App\Application\Decisions;

use App\Application\Documents\Revisions;
use App\Lib\Compliance\AutoRedaction;
use App\Lib\Pii\Assessor;
use App\Models\Document;
use App\Models\DocumentDecision;
use App\Models\PiiAssessment;

final class EvaluatePolicy
{
    /** Null denotes an eligible proposal. Check again in the worker after dispatch. */
    public function rejection(Document $document, PiiAssessment $assessment, string $authority, bool $executing = false): ?string
    {
        if ($document->isRemoved() || Assessor::currentAssessment($document)?->id !== $assessment->id ||
            $assessment->extraction->hasPartialEvidence()) {
            return 'Assessment is stale or evidence is incomplete.';
        }
        if ($authority === 'human') {
            return null;
        }
        if (DocumentDecision::where('revision_id', $assessment->revision_id)->where('authority', 'human')
            ->whereNull('superseded_at')->exists()) {
            return 'A human decision is in effect.';
        }
        if ($authority === 'policy') {
            if (app(Revisions::class)->head($document->id)?->published_id !== $assessment->revision_id) {
                return 'A staged replacement requires a human decision.';
            }
            if ($assessment->extraction->page_check_required) {
                return 'Page inspection is required before automatic redaction.';
            }
            $days = AutoRedaction::days();
            $reviewed = $assessment->isReviewed() && !($executing && $assessment->reviewed_by === AutoRedaction::ACTOR
                && $assessment->review_action === PiiAssessment::REVIEW_REDACTED);
            if (!$days || $reviewed || $assessment->created_at->gt(now()->subDays($days))
                || !in_array($assessment->band, AutoRedaction::BANDS, true)) {
                return 'The automatic policy no longer applies.';
            }
        }
        return null;
    }
}
