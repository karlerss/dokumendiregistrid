<?php

namespace App\Application\Publication;

use App\Application\Decisions\Authorization;
use App\Application\Detection\BuildDocumentContent;
use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Pipeline\Automation;
use App\Application\Redaction\VerifyRedaction;
use App\Domain\Redaction\SurfaceMatcher;
use App\Lib\Compliance\DecisionException;
use App\Lib\Pii\RedactionPlanner as Plan;
use App\Models\ComplianceAction;
use App\Models\DocumentContent;
use App\Models\DocumentDecision;
use App\Models\DocumentRevision;
use App\Models\PiiRedaction;
use App\Models\RedactionFile;

final class PublishRedaction
{
    public function __construct(private DocumentLock $lock, private Revisions $revisions, private Authorization $auth,
        private VerifyRedaction $verify, private Publication $publication) {}

    public function run(PiiRedaction $redaction): void
    {
        $this->auth->withPlan($redaction, function (PiiRedaction $row) {
            $text = $this->verify->verified($row);
            $results = [];
            $failed = $todo = 0;
            $changed = $text->publication_status !== 'published';
            foreach ($row->plan['files'] as $id => $file) {
                if ($file['action'] !== Plan::ACTION_KEEP) {
                    $todo++;
                }
                if ($this->verify->failed($row, $id) && $file['action'] !== Plan::ACTION_KEEP) {
                    $results[$id] = null;
                    $changed = $changed || RedactionFile::where('redaction_id', $row->id)->where('file_id', $id)
                        ->latest('id')->value('publication_status') !== 'failed_withheld';
                    $failed++;
                } else {
                    $results[$id] = $this->verify->verified($row, $id);
                    $changed = $changed || in_array($results[$id]->publication_status, ['private', 'failed_withheld'], true);
                }
            }
            $transition = 'publish:'.$row->id.':'.Revisions::digest([$text->id, array_map(fn($r) => $r?->id, $results)]);
            if ($row->isActive() && $row->files_status !== 'pending' && !$changed) {
                return;
            }
            $decision = $row->decision;
            $decision->update(['outcome' => 'verified']);
            $previous = $row->document->activePiiRedaction();
            $this->publication->project($row->revision, $transition, $text->text, $results, $row,
                function () use ($row, $text, $results, $failed, $todo, $decision, $previous) {
                    if ($previous && $previous->id !== $row->id) {
                        $this->supersede($previous, $decision);
                    }
                    $row->before = Publication::originalText($row->revision, $row->plan['content_id']);
                    $row->text_status = PiiRedaction::STATUS_APPLIED;
                    $row->files_status = match (true) {
                        !$todo => PiiRedaction::STATUS_SKIPPED,
                        !$failed => PiiRedaction::STATUS_APPLIED,
                        $failed === $todo => PiiRedaction::STATUS_FAILED,
                        default => PiiRedaction::STATUS_PARTIAL,
                    };
                    $row->applied_at ??= now();
                    $row->appendLog('publication', 'published', ['failed_files' => $failed, 'revision_id' => $row->revision_id]);
                    $row->save();
                    $text->update(['publication_status' => 'published']);
                    foreach ($results as $id => $result) {
                        $file = $result ?? RedactionFile::where('redaction_id', $row->id)->where('file_id', $id)->latest('id')->firstOrFail();
                        $file->update(['publication_status' => match (true) {
                            !$result => 'failed_withheld',
                            $result->action === Plan::ACTION_WITHHOLD => 'withheld',
                            $result->action === Plan::ACTION_KEEP => 'kept',
                            default => 'published',
                        }]);
                        if (!$result) {
                            app(Automation::class)->schedule($row->document_id, $row->revision_id, 'file', "file:{$row->id}:{$id}", $row->id, $id);
                        }
                    }
                    $this->audit($decision, $failed);
                });
        });
    }

    public function verifyKeep(DocumentRevision $revision): DocumentContent
    {
        if ($revision->needs_review || !$revision->staged) {
            throw new DecisionException('A trusted staged revision is required.');
        }
        $active = $revision->document->activePiiRedaction();
        $content = app(BuildDocumentContent::class)->handle($revision);
        if (!$content->complete) {
            throw new DecisionException('Incomplete replacement coverage. Inspect parsing and OCR before release.');
        }
        foreach ($revision->files as $id => $file) {
            $this->revisions->original($file);
            if ($active && ($active->plan['files'][$id]['action'] ?? Plan::ACTION_KEEP) !== Plan::ACTION_KEEP) {
                throw new DecisionException('A retained file still requires redaction.');
            }
        }
        if ($active && collect($content->surfaces)->contains(
            fn($value) => SurfaceMatcher::contains($value, $active->plan['replacements']))) {
            throw new DecisionException('The replacement still requires verification or redaction.');
        }
        return $content;
    }

    public function keep(DocumentDecision $decision): void
    {
        $this->lock->run($decision->document_id, function () use ($decision) {
            $decision->refresh();
            $revision = DocumentRevision::findOrFail($decision->revision_id);
            if ($decision->decision !== 'keep' || $decision->superseded_at || $decision->authority !== 'human' ||
                $decision->document_id !== $revision->document_id || $this->revisions->current($revision->document)->id !== $revision->id) {
                throw new DecisionException('The KEEP decision is no longer current.');
            }
            if ($decision->outcome === 'published') {
                return;
            }
            $content = $this->verifyKeep($revision);
            $previous = $revision->document->activePiiRedaction();
            $this->publication->project($revision, 'keep:'.$decision->id, Publication::originalText($revision, $content->id), [], null,
                function () use ($previous, $decision) {
                    if ($previous) {
                        $this->supersede($previous, $decision);
                    }
                    $this->audit($decision, 0);
                });
        });
    }

    private function supersede(PiiRedaction $previous, DocumentDecision $decision): void
    {
        $previous->appendLog('superseded', 'applied', ['decision_id' => $decision->id]);
        $previous->forceFill(['reverted_at' => now(), 'reverted_by' => $decision->actor])->save();
        $previous->decision?->update(['outcome' => 'superseded', 'superseded_at' => now()]);
    }

    private function audit(DocumentDecision $decision, int $failed): void
    {
        $decision->update(['outcome' => 'published']);
        ComplianceAction::create([
            'review_item_id' => $decision->review_item_id, 'document_id' => $decision->document_id,
            'effect' => 'revision_published', 'actor' => $decision->actor,
            'result' => ['decision_id' => $decision->id, 'revision_id' => $decision->revision_id, 'failed_files' => $failed],
        ]);
    }
}
