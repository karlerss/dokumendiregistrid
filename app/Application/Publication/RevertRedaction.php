<?php

namespace App\Application\Publication;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Lib\Compliance\DecisionException;
use App\Models\ComplianceAction;
use App\Models\PiiRedaction;
use App\Models\ReviewItem;

/** Only the live, applied publication can authorize an original's restoration. */
final class RevertRedaction
{
    public function __construct(private DocumentLock $lock, private Revisions $revisions, private Publication $publication, private StorageJournal $journal) {}

    public function run(PiiRedaction $row, string $actor): void
    {
        $this->lock->run($row->document_id, function () use ($row, $actor) {
            $row = $row->fresh();
            if (!trim($actor) || !$row?->isActive() || $row->isInProgress() || $row->document->isRemoved()
                || $row->document->activePiiRedaction()?->id !== $row->id) {
                return;
            }
            $this->revisions->current($row->document);
            $row->refresh();
            $revision = $row->revision;
            if (!$revision || $revision->needs_review || $this->revisions->head($row->document_id)->published_id !== $revision->id
                || !$row->before) {
                throw new DecisionException('No trusted original for this publication.');
            }
            $transition = 'revert:'.$row->id;
            $contentId = $row->decision?->plan_hash === Revisions::digest($row->plan) ? ($row->plan['content_id'] ?? null) : null;
            $this->publication->project($revision, $transition, Publication::originalText($revision, $contentId), [], $row,
                function () use ($row, $actor) {
                    $row->appendLog('revert', 'applied');
                    $row->forceFill(['reverted_at' => now(), 'reverted_by' => $actor])->save();
                    $row->decision?->update(['outcome' => 'reverted', 'superseded_at' => now()]);
                    $item = $row->decision?->review_item_id;
                    if ($item) {
                        ReviewItem::whereKey($item)->where('decision', 'redact')->update([
                            'status' => 'open', 'decision' => null, 'decision_reason' => null,
                            'decision_reference' => null, 'decided_at' => null, 'decided_by' => null,
                        ]);
                    }
                    ComplianceAction::create([
                        'review_item_id' => $item, 'document_id' => $row->document_id, 'effect' => 'redaction_reverted',
                        'actor' => $actor, 'result' => ['redaction_id' => $row->id],
                    ]);
                }, restore: true);
            foreach ($revision->files as $id => $file) {
                if (empty($file['detached']) && !$file['original_private_location'] && ($row->plan['files'][$id]['action'] ?? 'KEEP') !== 'KEEP') {
                    $this->journal->discard($row->document_id, $row->id, $transition, $file['location']);
                }
            }
        });
    }
}
