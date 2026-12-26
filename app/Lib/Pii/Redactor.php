<?php

namespace App\Lib\Pii;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Pipeline\Automation;
use App\Application\Pipeline\Workflow;
use App\Application\Publication\RevertRedaction;
use App\Application\Redaction\RedactText;
use App\Lib\Compliance\DecisionException;
use App\Lib\Compliance\ReviewQueue;
use App\Models\PiiRedaction;

/** Queued workflow. The individual actions and manual commands never auto-publish. */
class Redactor
{
    public function __construct(private DocumentLock $lock, private Workflow $workflow) {}

    public function execute(PiiRedaction $row): void
    {
        $this->lock->run($row->document_id, function () use ($row) {
            $row = $row->fresh();
            if (!$row?->isInProgress() || $row->decision?->outcome === 'manual') {
                return;
            }
            try {
                if (!$row->revision || !$row->decision) {
                    throw new DecisionException('A revision and an authorized decision are required.');
                }
                // Do not change any candidate once the first storage operation has started.
                $transition = app(Revisions::class)->head($row->document_id)?->transition;
                $row->decision->update(['outcome' => 'running']);
                $this->workflow->run($row->revision, $transition ? ['publish'] : ['generate', 'verify', 'publish'], [
                    'redaction' => $row->id, 'actor' => 'worker', 'withhold_failed_files' => true,
                ]);
            } catch (DecisionException $e) {
                if ($row->decision && !$row->decision->superseded_at) {
                    app(Automation::class)->escalate($row->document_id, $row->revision_id, 'publication',
                        "redaction:$row->id", 'blocked');
                }
                if (str_starts_with((string)app(Revisions::class)->head($row->document_id)?->transition, "publish:{$row->id}:")) {
                    $row->decision?->update(['outcome' => 'interrupted']);
                    throw new \RuntimeException('Interrupted publication requires review.');
                }
                if (!$row->fresh()->isActive()) {
                    $row->appendLog('text', 'failed', ['error' => $e::class]);
                    $row->forceFill(['text_status' => PiiRedaction::STATUS_FAILED, 'files_status' => PiiRedaction::STATUS_SKIPPED])->save();
                    $row->decision?->update(['outcome' => 'failed']);
                    app(ReviewQueue::class)->reopenAfterFailedRedaction($row);
                } else {
                    $row->update(['files_status' => PiiRedaction::STATUS_FAILED]);
                }
            } catch (\Throwable $e) {
                // Leave the dispatch intent pending. The scheduler retries after the reservation.
                $row->appendLog('publication', 'interrupted', ['error' => $e::class]);
                $row->save();
                $row->decision?->update(['outcome' => 'interrupted']);
                throw new \RuntimeException('Publication interrupted. Retry the recorded transition.');
            }
        });
    }

    public static function htmlFromText(?string $text): string
    {
        return RedactText::htmlFromText($text);
    }

    public function revert(PiiRedaction $redaction, string $by): void
    {
        app(RevertRedaction::class)->run($redaction, $by);
    }
}
