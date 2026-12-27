<?php

namespace App\Console\Commands;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Detection\RunDetectors;
use App\Application\Documents\Revisions;
use App\Application\Pipeline\Workflow;
use App\Lib\Pii\Assessor;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\PiiExtraction;
use App\Models\PiiDetectorRun;
use Illuminate\Console\Command;

class PiiDetect extends Command
{
    protected $signature = 'pii:detect {document} {--revision=} {--detector= : personal-code, contacts or llm (comma-separated)} {--force}';
    protected $description = 'Run private detectors without assessment. Defaults to the configured model only.';

    public function handle(Revisions $revisions, Workflow $workflow): int
    {
        $stage = substr($this->getName(), 4);
        $options = [];
        try {
            $document = Document::whereNull('removed_at')->findOrFail($this->argument('document'));
            $selected = $stage === 'assess' && $this->option('extraction') !== null
                ? $document->piiExtractions()->findOrFail($this->option('extraction'))
                : null;
            $revisionId = $this->option('revision') ?? $selected?->revision_id;
            $revision = $revisionId !== null
                ? DocumentRevision::where('document_id', $document->id)->findOrFail($revisionId)
                : $revisions->current($document);
            $this->line("Document #$document->id, revision #$revision->id");
            if ($stage === 'assess') {
                $row = $selected?->refresh() ?? Assessor::forRevision($revision);
                if (!$row || $row->revision_id !== $revision->id) {
                    $this->error('Missing or stale grounded extraction for the selected revision.');
                    return self::FAILURE;
                }
                $options['extraction'] = $row->id;
                $this->line("Extraction #$row->id");
            } else {
                if ($this->option('detector') !== null) {
                    $options['detectors'] = explode(',', $this->option('detector'));
                    if (array_diff($options['detectors'], RunDetectors::ALL)) {
                        $this->error('Unknown detector. Choose personal-code, contacts or llm.');
                        return self::INVALID;
                    }
                }
                if ($stage === 'detect') {
                    $options['force'] = (bool)$this->option('force');
                }
                $content = app(BuildDocumentContent::class)->handle($revision);
                $this->line("Content #$content->id, coverage " . ($content->complete ? 'complete' : 'incomplete'));
                if ($stage === 'ground') {
                    $runs = app(RunDetectors::class)->latest($content, $options['detectors'] ?? null);
                    $this->line('Detector run IDs ' . implode(', ', array_column($runs, 'id')));
                }
            }
            $output = $workflow->run($revision, [$stage], $options);
            $this->line("$stage " . json_encode($output[$stage], JSON_THROW_ON_ERROR));
            if ($stage === 'detect' && PiiDetectorRun::whereKey($output[$stage])->where('truncated', true)->exists()) {
                $this->warn('Incomplete detector coverage. The configured file character limit was reached.');
            }
            if ($stage === 'ground') {
                $row = PiiExtraction::findOrFail($output['ground']['extraction_id']);
                if ($row->hasPartialEvidence()) {
                    $this->warn('Review required. ' . implode(', ', $row->review_reasons ?? []) . " ($row->status)");
                }
            }
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error("Cannot complete private $stage (" . class_basename($e) . '). Check prerequisites and pipeline history.');
            return self::FAILURE;
        }
    }
}
