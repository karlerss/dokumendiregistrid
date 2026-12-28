<?php

namespace App\Application\Decisions;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Redaction\BuildRedactionPlan;
use App\Lib\Compliance\DecisionException;
use App\Models\PiiRedaction;
use App\Models\ReviewItem;

final class Authorization
{
    private ?PiiRedaction $checked = null;

    public function __construct(private Revisions $revisions, private EvaluatePolicy $policy, private DocumentLock $lock) {}

    /** Inspect Office metadata and the full inventory once per locked batch, again before publication. */
    public function withPlan(PiiRedaction $redaction, callable $work): mixed
    {
        return $this->lock->run($redaction->document_id, function () use ($redaction, $work) {
            $row = $redaction->fresh() ?? throw new DecisionException('Redaction no longer exists.');
            $this->check($row);
            $previous = $this->checked;
            $this->checked = $row;
            try {
                return $work($row);
            } finally {
                $this->checked = $previous;
            }
        });
    }

    public function check(PiiRedaction $redaction): void
    {
        if ($this->checked === $redaction && !$redaction->isDirty(['id', 'plan', 'document_id', 'decision_id', 'revision_id', 'assessment_id'])) {
            return;
        }
        $row = $redaction->fresh(['decision', 'document', 'assessment']);
        $decision = $row?->decision;
        if (!$decision || $decision->superseded_at || $decision->decision !== ReviewItem::DECISION_REDACT
            || $decision->document_id !== $row->document_id || $decision->revision_id !== $row->revision_id
            || $decision->plan_hash !== Revisions::digest($redaction->plan) || $row->plan !== $redaction->plan
            || $row->isReverted() || $row->text_status === PiiRedaction::STATUS_FAILED
            || $row->revision_id !== $redaction->revision_id || $row->decision_id !== $redaction->decision_id) {
            throw new DecisionException('A current decision authorizing this exact plan is required.');
        }

        $revision = $this->revisions->current($row->document);
        $plan = $row->plan;
        $active = $row->document->activePiiRedaction()?->id;
        if ($revision->needs_review || $row->revision_id !== $revision->id || $plan['revision_id'] !== $revision->id
            || $plan['fingerprint'] !== $revision->fingerprint || $plan['version'] !== BuildRedactionPlan::VERSION
            || array_keys($plan['files']) !== array_keys($revision->files)
            || $active !== ($row->isActive() ? $row->id : ($plan['supersedes'] ?? null))
            || $row->assessment_id !== $plan['assessment_id']
            || app(BuildDocumentContent::class)->handle($revision)->id !== $plan['content_id']) {
            throw new DecisionException('The plan or its inputs changed. Prepare a new preview.');
        }
        if ($row->assessment_id && ($reason = $this->policy->rejection($row->document, $row->assessment, $decision->authority, true))) {
            throw new DecisionException($reason);
        }
    }
}
