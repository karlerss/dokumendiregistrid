<?php

namespace App\Console\Commands;

use App\Application\Detection\RunDetectors;
use App\Application\Documents\Revisions;
use App\Application\Pipeline\Workflow;
use App\Lib\Pii\Assessor;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\PiiExtraction;
use App\Models\PiiRedaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

final class PipelineRun extends Command
{
    protected $signature = 'pipeline:run {document}
        {--from= : First stage, defaults to parse}
        {--to= : Last stage, defaults to assess}
        {--only= : Comma-separated stages, including required intermediate steps}
        {--resume : Resume the latest run using its recorded inputs}
        {--run= : Resume a specific run}
        {--revision= : Select a revision for private analysis}
        {--file= : Select one file for parsing, OCR, generation or verification}
        {--pages= : One-based OCR page numbers separated by commas}
        {--detector= : Comma-separated personal-code,contacts,llm. Defaults to llm}
        {--extraction= : Assess a specific existing extraction}
        {--redaction= : Authorized redaction ID for generate, verify or publish}
        {--force : Recompute eligible private results}';

    protected $description = 'Run a range or selection of document stages, or resume a recorded workflow';

    public function handle(Revisions $revisions, Workflow $workflow): int
    {
        try {
            $document = Document::whereNull('removed_at')->findOrFail($this->argument('document'));
            [$revision, $stages, $options, $resume] = $this->inputs($document, $revisions);
            $ids = isset($options['file']) ? [$options['file']] : array_keys($revision->files);
            if (array_diff($ids, array_keys($revision->files))) {
                throw new InvalidArgumentException('Selected file does not belong to this revision.');
            }
            if (array_intersect(['generate', 'verify', 'publish', 'exposure'], $stages)
                && $revision->id !== $revisions->current($document)->id) {
                throw new InvalidArgumentException('Historical revisions are restricted to private analysis.');
            }
            if (array_intersect(['generate', 'verify', 'publish'], $stages)) {
                $redaction = $this->id('redaction');
                if (!$redaction || $redaction !== ($options['redaction'] ?? null)
                    || !PiiRedaction::where('revision_id', $revision->id)->whereNotNull('decision_id')->whereKey($redaction)->exists()) {
                    throw new InvalidArgumentException('Supply an authorized --redaction for this revision.');
                }
            }
            if (isset($options['extraction']) && !PiiExtraction::where('revision_id', $revision->id)
                ->whereKey($options['extraction'])->exists()) {
                throw new InvalidArgumentException('Extraction does not belong to this revision.');
            }
            $this->line("Document #{$document->id}, revision #{$revision->id}, files " . implode(', ', $ids));
            foreach (['extraction', 'redaction'] as $name) {
                if (isset($options[$name])) {
                    $this->line(ucfirst($name) . " #{$options[$name]}");
                }
            }
            $this->line(implode(' -> ', $stages));
            if ($resume?->status === 'done') {
                $this->info("Run #{$resume->id} already completed.");
                return self::SUCCESS;
            }
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::INVALID;
        } catch (Throwable $e) {
            $this->error('Cannot resolve pipeline inputs (' . class_basename($e) . ').');
            return self::FAILURE;
        }

        try {
            $outputs = $workflow->run($revision, $stages, $options, $resume?->id);
            foreach ($outputs as $stage => $output) {
                $this->line("$stage " . json_encode($output, JSON_THROW_ON_ERROR));
            }
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Pipeline stopped (' . class_basename($e) . '). Check prerequisites and pipeline:status.');
            return self::FAILURE;
        }
    }

    private function inputs(Document $doc, Revisions $revisions): array
    {
        if ($this->option('resume') || $this->option('run') !== null) {
            foreach (['from', 'to', 'only', 'revision', 'file', 'pages', 'detector', 'extraction', 'force'] as $option) {
                if ($this->option($option) !== null && $this->option($option) !== false) {
                    throw new InvalidArgumentException('Resume uses saved inputs. Omit --' . $option . '.');
                }
            }
            $run = DB::table('pipeline_runs')->where('document_id', $doc->id)
                ->when($this->id('run'), fn ($q, $id) => $q->where('id', $id))->latest('id')->first();
            if (!$run) {
                throw new InvalidArgumentException('No matching run to resume.');
            }
            $input = json_decode($run->inputs, true, flags: JSON_THROW_ON_ERROR);
            $revision = DocumentRevision::where('document_id', $doc->id)->findOrFail($run->revision_id);
            return [$revision, $input['stages'], $input['options'], $run];
        }

        $stages = $this->stages();
        $revision = $this->id('revision') === null
            ? $revisions->current($doc)
            : DocumentRevision::where('document_id', $doc->id)->findOrFail($this->id('revision'));
        $options = ['force' => (bool)$this->option('force'), 'file' => $this->id('file')];
        if (($pages = $this->option('pages')) !== null) {
            if (!$options['file'] || !in_array('ocr', $stages, true) || !preg_match('/^[1-9]\d*(,[1-9]\d*)*$/D', $pages)) {
                throw new InvalidArgumentException('Specify --file and positive --pages numbers for OCR.');
            }
            $options['pages'] = array_map('intval', explode(',', $pages));
        }
        if ($this->option('detector') !== null || in_array('detect', $stages, true)) {
            $detectors = $this->option('detector') === null
                ? RunDetectors::DEFAULTS
                : explode(',', $this->option('detector'));
            if (array_diff($detectors, RunDetectors::ALL) || !array_intersect(['detect', 'ground'], $stages)) {
                throw new InvalidArgumentException('Select detectors from personal-code, contacts and llm for detect or ground.');
            }
            $options['detectors'] = $detectors;
        }
        if ($this->id('extraction') !== null && (!in_array('assess', $stages, true) || in_array('ground', $stages, true))) {
            throw new InvalidArgumentException('--extraction requires assess without ground.');
        }
        if ($this->id('extraction') !== null) {
            $options['extraction'] = $this->id('extraction');
        } elseif (in_array('assess', $stages, true) && !array_intersect(['parse', 'ocr', 'ground'], $stages)) {
            $options['extraction'] = Assessor::forRevision($revision)?->id;
        }
        if ($this->id('redaction') !== null) {
            $options['redaction'] = $this->id('redaction');
        }
        return [$revision, $stages, $options, null];
    }

    private function id(string $name): ?int
    {
        $value = $this->option($name);
        if ($value === null) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if (!$id || ($id < 0 && $name !== 'file')) {
            throw new InvalidArgumentException('Invalid --' . $name . ' ID.');
        }
        return $id;
    }

    private function stages(): array
    {
        if ($this->option('only') !== null) {
            if ($this->option('from') !== null || $this->option('to') !== null) {
                throw new InvalidArgumentException('Use --only or a stage range.');
            }
            return Workflow::expand(array_map('trim', explode(',', $this->option('only'))));
        }
        $from = array_search($this->option('from') ?? 'parse', Workflow::STAGES, true);
        $to = array_search($this->option('to') ?? 'assess', Workflow::STAGES, true);
        if ($from === false || $to === false || $from > $to) {
            throw new InvalidArgumentException('Invalid range. Stage order is ' . implode(', ', Workflow::STAGES) . '.');
        }
        return Workflow::expand(array_slice(Workflow::STAGES, $from, $to - $from + 1));
    }
}
