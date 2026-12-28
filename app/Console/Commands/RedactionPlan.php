<?php

namespace App\Console\Commands;

use App\Application\Documents\Revisions;
use App\Application\Redaction\BuildRedactionPlan;
use App\Lib\Compliance\AdminActions;
use App\Lib\Pii\Assessor;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\PiiAssessment;
use App\Models\PiiRedaction;
use App\Models\ReviewItem;
use Illuminate\Console\Command;

final class RedactionPlan extends Command
{
    protected $signature = 'redaction:plan {document} {--revision=} {--assessment=} {--string=* : Manual replacement strings}
        {--strings-stdin : Read one manual string per line from standard input}
        {--authorize= : Confirm a preview hash for manual generation} {--actor=} {--reason=}';

    protected $description = 'Preview exact file actions and optionally authorize the reviewed plan for manual generation';

    public function handle(Revisions $revisions, BuildRedactionPlan $planner, AdminActions $admin): int
    {
        try {
            $doc = Document::whereNull('removed_at')->findOrFail($this->argument('document'));
            $current = $revisions->current($doc);
            $revision = $this->option('revision') === null ? $current
                : DocumentRevision::where('document_id', $doc->id)->findOrFail($this->option('revision'));
            $strings = $this->option('string');
            if ($this->option('strings-stdin')) {
                if ($strings || $this->option('assessment') !== null) {
                    $this->error('Use --strings-stdin alone for manual input.');
                    return self::INVALID;
                }
                $strings = array_values(array_filter(array_map('trim', file('php://stdin', FILE_IGNORE_NEW_LINES)), 'strlen'));
                if (!$strings) {
                    $this->error('No manual strings were supplied.');
                    return self::INVALID;
                }
            }
            if ($strings && $this->option('assessment') !== null) {
                $this->error('Provide either strings or an assessment.');
                return self::INVALID;
            }
            $assessment = null;
            if (!$strings) {
                $assessment = $this->option('assessment') === null
                    ? Assessor::forRevision($revision)?->assessments()->currentVersion()->latest('id')->first()
                    : PiiAssessment::where('revision_id', $revision->id)->findOrFail($this->option('assessment'));
            }
            $this->line("Document #{$doc->id}, revision #{$revision->id}, ".($assessment ? "assessment #{$assessment->id}" : 'manual strings'));
            $previous = $revision->id === $current->id ? $doc->activePiiRedaction() : null;
            $plan = $planner->run($revision, $assessment, $strings, $previous);
            $hash = Revisions::digest($plan);
            $this->line('Plan '.$hash);
            $this->line('Replacements '.count($plan['replacements']).', unmatched '.count($plan['missing']));
            foreach ($plan['files'] as $id => $file) {
                $this->line("File #$id ".$file['action'].' expected '.array_sum($file['expected'] ?? []));
            }
            if ($this->option('authorize') === null) {
                return self::SUCCESS;
            }
            $reason = trim((string)$this->option('reason'));
            $actor = trim((string)$this->option('actor'));
            if ($current->id !== $revision->id || !hash_equals($hash, $this->option('authorize')) || !$reason || !$actor
                || ($assessment && (Assessor::currentAssessment($doc)?->id !== $assessment->id || $assessment->extraction->hasPartialEvidence()))) {
                $this->error('Authorization requires a current preview, complete evidence, actor and reason.');
                return self::FAILURE;
            }
            $item = $admin->decide($doc, 'redact', $reason, ReviewItem::SOURCE_ADMIN, ReviewItem::PRIORITY_NAMED,
                null, 'Artisan', [], ['manual' => true, 'preview_hash' => $hash, 'strings' => $strings], $actor);
            $row = PiiRedaction::whereHas('decision', fn($q) => $q->where('review_item_id', $item->id))->latest('id')->firstOrFail();
            $this->info("Redaction #{$row->id} authorized for manual generation.");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Cannot prepare or authorize the plan ('.class_basename($e).'). Check assessment, revision and requested strings.');
            return self::FAILURE;
        }
    }
}
