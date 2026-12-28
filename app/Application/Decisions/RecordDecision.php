<?php

namespace App\Application\Decisions;

use App\Application\Documents\Revisions;
use App\Lib\Compliance\DecisionException;
use App\Models\DocumentDecision;
use App\Models\DocumentRevision;
use App\Models\ReviewItem;

final class RecordDecision
{
    /** Called under the document lock in the transaction that creates the dispatch intent. */
    public function run(DocumentRevision $revision, ReviewItem $item, string $decision, string $actor,
        string $reason, string $authority, array $plan): DocumentDecision
    {
        if (!trim($actor) || !trim($reason) || $revision->document_id !== $item->document_id ||
            !in_array($authority, ['human','batch','policy'], true)) {
            throw new DecisionException('Invalid decision authority or review.');
        }
        $prior = DocumentDecision::where('revision_id', $revision->id)->whereNull('superseded_at');
        if ($authority !== 'human' && (clone $prior)->where('authority', 'human')->exists()) {
            throw new DecisionException('A new human review must supersede the existing decision.');
        }
        \App\Models\PiiRedaction::supersedePending($revision->id);
        $prior->update(['superseded_at' => now()]);
        return DocumentDecision::create([
            'revision_id' => $revision->id, 'document_id' => $revision->document_id, 'review_item_id' => $item->id,
            'decision' => $decision, 'actor' => $actor, 'authority' => $authority, 'reason' => $reason,
            'plan_hash' => Revisions::digest($plan), 'outcome' => 'requested',
        ]);
    }
}
