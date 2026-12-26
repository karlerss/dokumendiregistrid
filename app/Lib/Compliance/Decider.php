<?php

namespace App\Lib\Compliance;

use App\Models\ComplianceAction;
use App\Models\DocumentStatusChange;
use App\Jobs\RedactDocument;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Grounding;
use App\Application\Decisions\EvaluatePolicy;
use App\Application\Decisions\RecordDecision;
use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Publication\PublishRedaction;
use App\Application\Redaction\BuildRedactionPlan;
use App\Models\DocumentRevision;
use Illuminate\Support\Facades\DB;
use App\Models\PiiAssessment;
use App\Models\PiiRedaction;
use App\Models\ReviewItem;

/**
 * Closes a review item with one of the three decisions. The only code path
 * that changes what is published in response to a flag; shared by the MCP
 * server and (later) the /haldus review page.
 *
 * "remove" is irreversible, so it runs in two steps: plan() describes exactly
 * what would be touched and returns a plan_id; decide() executes only when
 * given the plan_id of the current state of the item.
 */
class Decider
{
    public function __construct(private Remover $remover)
    {
    }

    /**
     * @param array{strings?: string[]} $options redact only: strings to
     *        remove instead of the PII assessment's plan
     * @return array{plan_id: string, decision: string, effects: array}
     */
    public function plan(ReviewItem $item, string $decision, array $options = []): array
    {
        $this->assertDecidable($item, $decision);

        $revisions = app(Revisions::class);
        $revision = $item->document ? $revisions->current($item->document) : null;
        if ($revision) {
            $revisions->assertIdle($item->document_id, $decision === 'remove' ? 'remove:'.$item->id : null);
        }
        $staged = $revision && $revisions->head($item->document_id)->published_id !== $revision->id;

        $effects = match ($decision) {
            ReviewItem::DECISION_REDACT => $this->redactionEffects($item, $options),
            ReviewItem::DECISION_REMOVE => $item->document_id
                ? $this->remover->planDocument($item->document)
                : ['file_key' => $item->file_key, 'objects' => ['r2:' . $item->file_key], 'irreversible' => true],
            ReviewItem::DECISION_KEEP => [
                'public_change' => $staged ? 'release verified replacement' : 'none',
                'acknowledges_status_changes' => $item->document_id
                    ? DocumentStatusChange::where('document_id', $item->document_id)->whereNull('acknowledged_at')->pluck('id')->all()
                    : [],
            ],
        };

        if ($revision) {
            $effects['revision_id'] = $revision->id;
            $effects['fingerprint'] = $revision->fingerprint;
        }
        return [
            'plan_id' => $this->planId($item, $decision, $effects + ['options' => $options]),
            'decision' => $decision,
            'effects' => $effects,
        ];
    }

    /**
     * @param string|null $planId required for "remove"; must match plan() for
     *                            the item as it is now
     */
    public function decide(
        ReviewItem $item,
        string $decision,
        string $reason,
        ?string $reference,
        string $actor,
        ?string $planId = null,
        array $options = [],
    ): ReviewItem {
        $plan = $this->plan($item, $decision, $options);

        if (($decision !== ReviewItem::DECISION_KEEP || $plan['effects']['public_change'] !== 'none') && $planId !== $plan['plan_id']) {
            throw new DecisionException($planId === null
                ? 'Run the decision without confirm first and pass the returned plan_id.'
                : 'The item changed since that plan was made; review the new plan and confirm its plan_id.');
        }

        return $this->run($item, $decision, $reason, $reference, $actor, $plan, $options);
    }

    /**
     * Carry out a decision confirmed in the /haldus UI, where the button's
     * confirmation dialog takes the place of the dry run.
     */
    public function execute(
        ReviewItem $item,
        string $decision,
        string $reason,
        ?string $reference,
        string $actor,
        array $options = [],
    ): ReviewItem {
        return $this->run($item, $decision, $reason, $reference, $actor, $this->plan($item, $decision, $options), $options);
    }

    private function run(ReviewItem $item, string $decision, string $reason, ?string $reference, string $actor, array $plan, array $options): ReviewItem
    {
        if (trim($reason) === '' || trim($actor) === '') {
            throw new DecisionException('An actor and reason are required.');
        }

        return app(DocumentLock::class)->run($item->document_id ?? -$item->id, function () use ($item, $decision, $reason, $reference, $actor, $plan, $options) {
            $item->refresh();
            $fresh = $this->plan($item, $decision, $options);
            if ($fresh['plan_id'] !== $plan['plan_id']) {
                throw new DecisionException('Review changed. Prepare another preview.');
            }
            $effects = $plan['effects'];
            $revision = isset($effects['revision_id']) ? DocumentRevision::findOrFail($effects['revision_id']) : null;
            $authority = $options['authority'] ?? 'human';
            $release = $decision === 'keep' && $effects['public_change'] !== 'none';
            if ($release) {
                app(PublishRedaction::class)->verifyKeep($revision);
            }

            $closeReview = function () use ($item, $revision, $decision, $actor, $reason, $authority, $effects, $reference, $plan, $release, $options) {
                $record = $revision && $decision !== 'remove' ? app(RecordDecision::class)->run(
                    $revision, $item, $decision, $actor, $reason, $authority, $effects['plan'] ?? $effects
                ) : null;
                if ($decision === 'redact') {
                    $redaction = $this->startRedaction($item, $effects, $actor, $record->id, (bool)($options['manual'] ?? false));
                    if ($options['manual'] ?? false) {
                        $record->update(['outcome' => 'manual']);
                    } else {
                        RedactDocument::dispatch($redaction->id)->afterCommit();
                    }
                } elseif ($decision === 'keep') {
                    $record?->update(['outcome' => $release ? 'requested' : 'published']);
                    DocumentStatusChange::whereIn('id', $effects['acknowledges_status_changes'])->update([
                        'acknowledged_at' => now(), 'action' => DocumentStatusChange::ACTION_KEPT,
                        'note' => "review item #{$item->id}",
                    ]);
                }
                ComplianceAction::create([
                    'review_item_id' => $item->id, 'document_id' => $item->document_id, 'file_key' => $item->file_key,
                    'effect' => 'decided_'.$decision, 'actor' => $actor,
                    'result' => ['reason' => $reason, 'reference' => $reference, 'plan_id' => $plan['plan_id'], 'decision_id' => $record?->id],
                ]);
                $item->forceFill([
                    'revision_id' => $revision?->id, 'status' => ReviewItem::STATUS_DECIDED, 'decision' => $decision,
                    'decision_reason' => $reason, 'decision_reference' => $reference, 'decided_by' => $actor, 'decided_at' => now(),
                ])->save();
                return $record;
            };
            // Keep storage I/O outside SQL. Commit the tombstone and the closing decision together.
            if ($decision === 'remove' && $item->document_id) {
                $this->remover->removeDocument($item->document, $item, $actor, $closeReview);
                return $item;
            }
            if ($decision === 'remove') {
                $this->remover->removeOrphanObject($item->file_key, $item, $actor);
            }
            $record = DB::transaction($closeReview);
            if ($release) {
                app(PublishRedaction::class)->keep($record);
            }
            return $item;
        });
    }

    private function assertDecidable(ReviewItem $item, string $decision): void
    {
        if (!in_array($decision, ReviewItem::DECISIONS, true)) {
            throw new DecisionException("Unknown decision [$decision]; use remove, redact or keep.");
        }
        if (!$item->isOpen()) {
            throw new DecisionException("Item #{$item->id} is already decided ({$item->decision}).");
        }
        if ($decision === ReviewItem::DECISION_REDACT && $item->document_id === null) {
            throw new DecisionException("Item #{$item->id} is a bare file with no document text to redact; remove or keep it.");
        }
        if ($item->document_id === null && $item->file_key === null) {
            throw new DecisionException("Item #{$item->id} points at neither a document nor a file.");
        }
        if ($item->document_id !== null && $item->document === null) {
            throw new DecisionException("Item #{$item->id}: the document no longer exists.");
        }
        // A running redaction uploads a redacted copy at the end of its file
        // step; removing underneath it would leave that copy public.
        if ($decision === ReviewItem::DECISION_REMOVE && $item->document_id !== null && PiiRedaction::query()
                ->where('document_id', $item->document_id)
                ->whereNull('reverted_at')
                ->where(fn($q) => $q->where('text_status', PiiRedaction::STATUS_PENDING)
                    ->orWhere(fn($q) => $q->where('text_status', PiiRedaction::STATUS_APPLIED)->where('files_status', PiiRedaction::STATUS_PENDING)))
                ->exists()) {
            throw new DecisionException("Item #{$item->id}: a redaction of this document is still running; wait for it to finish.");
        }
    }

    /**
     * What redacting would do: the replacements and the per-file actions,
     * from the reviewer's strings or else the latest PII assessment. On a
     * document already redacted, the new redaction takes over from the one
     * in effect and keeps everything it removed.
     */
    private function redactionEffects(ReviewItem $item, array $options): array
    {
        $document = $item->document;

        $previous = PiiRedaction::query()->where('document_id', $document->id)->whereNull('reverted_at')
            ->where('text_status', '!=', PiiRedaction::STATUS_FAILED)->latest('id')->first();
        if ($previous?->isInProgress() && $previous->decision?->outcome === 'manual' && ($options['authority'] ?? 'human') === 'human') {
            $previous = $document->activePiiRedaction();
        }
        if ($previous?->isInProgress()) {
            throw new DecisionException("Item #{$item->id}: a redaction of this document is still running; wait for it to finish.");
        }

        // What the redaction in effect already removed no longer occurs in
        // the text; listing it again adds nothing.
        $alreadyRemoved = [];
        if ($previous && $previous->revision_id === app(Revisions::class)->current($document)->id && !empty($options['strings'])) {
            $removed = array_flip(array_map(fn($r) => Grounding::normalize($r['surface']), $previous->plan['replacements'] ?? []));
            $alreadyRemoved = array_values(array_filter($options['strings'], fn($s) => isset($removed[Grounding::normalize(trim((string)$s))])));
            $options['strings'] = array_values(array_diff($options['strings'], $alreadyRemoved));
            if ($options['strings'] === []) {
                throw new DecisionException("Item #{$item->id}: redaction #{$previous->id} already removes every string listed.");
            }
        }

        $revision = app(Revisions::class)->current($document);
        $assessment = empty($options['strings']) ? Assessor::currentAssessment($document) : null;
        if ($assessment && ($why = app(EvaluatePolicy::class)->rejection($document, $assessment, $options['authority'] ?? 'human'))) {
            throw new DecisionException($why);
        }
        $plan = app(BuildRedactionPlan::class)->run($revision, $assessment, $options['strings'] ?? [], $previous);
        if (isset($options['preview_hash']) && $options['preview_hash'] !== Revisions::digest($plan)) {
            throw new DecisionException('The batch preview is stale.');
        }
        $notFound = $plan['missing'];

        return [
            'plan' => $plan,
            'replacements' => array_map(fn($r) => ['surface' => $r['surface'], 'replacement' => $r['replacement']], $plan['replacements']),
            'files' => array_values($plan['files']),
            'acknowledges_status_changes' => DocumentStatusChange::where('document_id', $document->id)->whereNull('acknowledged_at')->pluck('id')->all(),
            'strings_not_found' => $notFound,
            'strings_already_removed' => $alreadyRemoved,
            'supersedes_redaction' => $previous?->id,
            'public_change' => 'strings replaced in text, title and metadata; listed files replaced by redacted copies or withheld'
                . ($previous ? "; replaces redaction #{$previous->id} and keeps everything it removed" : ''),
            'revertible' => true,
        ];
    }

    private function startRedaction(ReviewItem $item, array $effects, string $actor, int $decisionId, bool $manual): PiiRedaction
    {
        $plan = $effects['plan'];
        $redaction = PiiRedaction::create([
            'document_id' => $item->document_id,
            'assessment_id' => $plan['assessment_id'],
            'revision_id' => $plan['revision_id'], 'decision_id' => $decisionId,
            'applied_by' => $actor,
            'plan' => $plan,
        ]);
        if ($plan['assessment_id']) {
            PiiAssessment::find($plan['assessment_id'])?->review(PiiAssessment::REVIEW_REDACTED, $actor);
        }
        if ($effects['acknowledges_status_changes']) {
            DocumentStatusChange::whereIn('id', $effects['acknowledges_status_changes'])->update([
                'acknowledged_at' => now(),
                'action' => DocumentStatusChange::ACTION_REDACTED,
                'note' => "review item #{$item->id}",
            ]);
        }
        ComplianceAction::create([
            'review_item_id' => $item->id,
            'document_id' => $item->document_id,
            'effect' => $manual ? 'redaction_authorized' : 'redaction_dispatched',
            'actor' => $actor,
            'result' => ['redaction_id' => $redaction->id, 'replacements' => count($plan['replacements']), 'files' => array_count_values(array_column($plan['files'], 'action'))]
                + (!empty($plan['supersedes']) ? ['supersedes' => $plan['supersedes']] : []),
        ]);
        return $redaction;
    }

    private function planId(ReviewItem $item, string $decision, array $effects): string
    {
        return substr(hash('sha256', json_encode([
            $item->id,
            $item->updated_at?->toIso8601String(),
            $decision,
            $effects,
        ])), 0, 16);
    }
}
