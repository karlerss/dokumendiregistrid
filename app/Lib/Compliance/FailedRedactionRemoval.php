<?php

namespace App\Lib\Compliance;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Models\Document;
use App\Models\DocumentDecision;
use App\Models\PiiRedaction;
use App\Models\ReviewItem;
use Illuminate\Database\Eloquent\Builder;

/**
 * Batch decision from the "Redigeerimise vead" card: remove every document
 * whose current redaction failed (text step failed, or files failed or only
 * partly done). Each document gets its own recorded "remove" decision.
 */
class FailedRedactionRemoval
{
    public const DEFAULT_REASON = 'Isikuandmete osaline eemaldamine ebaõnnestus. Failid eemaldatud.';

    public function __construct(private AdminActions $admin, private DocumentLock $lock, private Revisions $revisions)
    {
    }

    /** The latest live redaction of each document still on the site, where that redaction failed. */
    public static function query(): Builder
    {
        return PiiRedaction::query()
            ->whereNull('reverted_at')
            ->whereIn('id', PiiRedaction::query()->whereNull('reverted_at')->selectRaw('max(id)')->groupBy('document_id'))
            ->where(fn($q) => $q->where('text_status', PiiRedaction::STATUS_FAILED)
                ->orWhereIn('files_status', [PiiRedaction::STATUS_FAILED, PiiRedaction::STATUS_PARTIAL]))
            ->whereHas('document', fn($q) => $q->whereNull('removed_at'));
    }

    /** Capture the exact failures authorized by this request, without copying private plans into the queue. */
    public function selection(): array
    {
        $selection = [];
        foreach (self::query()->orderBy('document_id')->pluck('id', 'document_id') as $documentId => $attemptId) {
            $pin = $this->lock->run($documentId, function () use ($documentId, $attemptId) {
                $document = Document::whereNull('removed_at')->find($documentId);
                return $document ? $this->pin($document, $attemptId) : null;
            });
            if ($pin !== null) {
                $selection[$documentId] = $pin;
            }
        }
        return $selection;
    }

    /** Called under the document lock both at dispatch and immediately before removal. */
    private function pin(Document $document, int $attemptId): ?array
    {
        $revision = $this->revisions->current($document);
        $head = $this->revisions->head($document->id);
        $attempt = $document->piiRedactions()->latest('id')->first();
        if (!$attempt || $attempt->id !== $attemptId || $attempt->isReverted() || $attempt->isInProgress()
            || ($attempt->text_status !== PiiRedaction::STATUS_FAILED
                && !in_array($attempt->files_status, [PiiRedaction::STATUS_FAILED, PiiRedaction::STATUS_PARTIAL], true))
            || $attempt->revision_id !== $revision->id || $revision->needs_review || $head->transition) {
            return null;
        }
        // The first revision backfills legacy rows without a decision ID. A later
        // human KEEP or a superseding decision must never be reopened by a batch.
        $decision = DocumentDecision::where('revision_id', $revision->id)->whereNull('superseded_at')->latest('id')->first();
        if ($decision?->id !== $attempt->decision_id
            || ($decision && ($decision->decision !== ReviewItem::DECISION_REDACT || !in_array($decision->outcome, ['failed', 'published'], true)))
            || $document->reviewItems()->latest('id')->value('decision') === ReviewItem::DECISION_KEEP) {
            return null;
        }
        return [
            'redaction_id' => $attempt->id, 'revision_id' => $revision->id,
            'state' => Revisions::digest([$revision->fingerprint, $head->published_id, $head->public_hash,
                $attempt->only(['decision_id', 'text_status', 'files_status', 'plan', 'log', 'updated_at']), $decision?->outcome]),
        ];
    }

    /** @return array{removed: int[], skipped: int[], failed: array<int, string>} */
    public function run(array $selection, string $reason, ?string $reference, string $actor): array
    {
        $removed = $skipped = $failed = [];
        foreach ($selection as $documentId => $pin) {
            try {
                $deleted = $this->lock->run($documentId, function () use ($documentId, $pin, $reason, $reference, $actor) {
                    $document = Document::whereNull('removed_at')->find($documentId);
                    if (!$document || !$pin || $this->pin($document, $pin['redaction_id']) !== $pin) {
                        return false;
                    }
                    $this->admin->decide(
                        $document,
                        ReviewItem::DECISION_REMOVE,
                        $reason,
                        ReviewItem::SOURCE_PII,
                        ReviewItem::PRIORITY_PII,
                        $reference,
                        'redigeerimine ebaõnnestus',
                        ['redaction_id' => $pin['redaction_id'], 'personal_data' => true],
                        [],
                        $actor,
                    );
                    return true;
                });
                if ($deleted) {
                    $removed[] = $documentId;
                } else {
                    $skipped[] = $documentId;
                }
            } catch (\Throwable $e) {
                $failed[$documentId] = $e::class;
            }
        }
        return compact('removed', 'skipped', 'failed');
    }
}
