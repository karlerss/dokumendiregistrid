<?php

namespace App\Application\Pipeline;

use App\Application\Assessment\AssessRisk;
use App\Application\Decisions\Authorization;
use App\Application\Detection\BuildDocumentContent;
use App\Application\Detection\GroundFindings;
use App\Application\Detection\ModelBudgetDeferred;
use App\Application\Detection\ResolvePendingExtraction;
use App\Application\Detection\RunDetectors;
use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Application\Parsing\ParseFile;
use App\Application\Parsing\RunOcr;
use App\Application\Publication\PublishRedaction;
use App\Application\Publication\VerifyExposure;
use App\Application\Redaction\BuildRedactionPlan;
use App\Application\Redaction\RedactFile;
use App\Application\Redaction\RedactText;
use App\Application\Redaction\VerifyRedaction;
use App\Lib\Compliance\DecisionException;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Rules;
use App\Models\DocumentRevision;
use App\Models\PiiExtraction;
use App\Models\PiiRedaction;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/** Stage actions own their versioned caches. An attempt always checks its inputs again. */
final class Workflow
{
    public const STAGES = ['parse','ocr','content','detect','ground','assess','plan','generate','verify','publish','exposure'];

    public static function expand(array $stages): array
    {
        if (!$stages || array_diff($stages, self::STAGES)) {
            throw new InvalidArgumentException('Unknown or empty stage list.');
        }
        if (array_intersect(['detect','ground','plan'], $stages)) {
            $stages[] = 'content';
        }
        if (in_array('detect', $stages) && in_array('assess', $stages)) {
            $stages[] = 'ground';
        }
        return array_values(array_intersect(self::STAGES, $stages));
    }

    public function run(DocumentRevision $revision, array $stages, array $options = [], ?int $resume = null): array
    {
        $stages = self::expand($stages);
        return app(DocumentLock::class)->run($revision->document_id, function () use ($revision, $stages, $options, $resume) {
            $document = $revision->document;
            if (!$document || $document->isRemoved() || !$revision->fresh()) {
                throw new RuntimeException('Revision unavailable.');
            }
            $inputs = ['stages' => $stages, 'options' => $options];
            if ($resume !== null) {
                $run = DB::table('pipeline_runs')->where('revision_id', $revision->id)->find($resume);
                if (!$run || json_decode($run->inputs, true) !== $inputs) {
                    throw new InvalidArgumentException('Resume inputs changed.');
                }
                $id = $run->id;
                $options['force'] = false;
                $transition = app(Revisions::class)->head($document->id)?->transition;
                if ($transition && isset($options['redaction']) && in_array('publish', $stages, true)
                    && str_starts_with($transition, 'publish:'.$options['redaction'].':')) {
                    $stages = array_slice($stages, array_search('publish', $stages, true));
                }
            } else {
                $id = DB::table('pipeline_runs')->insertGetId([
                    'document_id' => $document->id, 'revision_id' => $revision->id, 'actor' => $options['actor'] ?? 'artisan',
                    'inputs' => json_encode($inputs, JSON_THROW_ON_ERROR), 'status' => 'requested', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $status = fn($state) => DB::table('pipeline_runs')->where('id', $id)->update(['status' => $state, 'updated_at' => now()]);
            $status('running');
            $outputs = [];
            $detectors = $options['detectors'] ?? null;
            $pending = null;
            $force = $options['force'] ?? false;
            $file = $options['file'] ?? null;
            try {
                foreach ($stages as $stage) {
                    $start = hrtime(true);
                    $refs = ['revision_id' => $revision->id, 'fingerprint' => $revision->fingerprint,
                        'options' => $options, 'dependencies' => $outputs, 'stage' => $stage];
                    unset($refs['options']['force']);
                    $refs['config'] = match ($stage) {
                        'parse' => [ParseFile::VERSION, ParseFile::options()],
                        'content' => [BuildDocumentContent::VERSION],
                        'ocr' => [RunOcr::VERSION, RunOcr::options(), $options['pages'] ?? []],
                        'detect', 'ground' => array_map([RunDetectors::class, 'configuration'], $detectors ?? RunDetectors::ALL),
                        'assess','plan' => [Rules::VERSION],
                        default => [1],
                    };
                    $step = DB::table('pipeline_steps')->insertGetId([
                        'run_id' => $id, 'stage' => $stage, 'input_key' => Revisions::digest($refs), 'status' => 'running',
                        'inputs' => json_encode($refs, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $tokens = $this->tokens($document->id);
                    try {
                        switch ($stage) {
                            case 'parse':
                            case 'ocr':
                                $results = $stage === 'parse'
                                    ? app(ParseFile::class)->run($revision, $file, $force)
                                    : app(RunOcr::class)->run($revision, $file, $force, $options['pages'] ?? []);
                                $outputs[$stage] = array_map(fn($result) => $result->id, $results);
                                if (collect($results)->contains('status', 'failed')) {
                                    throw new RuntimeException("Failed $stage. Inspect file_parse_results.");
                                }
                                break;
                            case 'content':
                                $content = app(BuildDocumentContent::class)->handle($revision);
                                $outputs[$stage] = ['content_id' => $content->id, 'complete' => $content->complete];
                                if (isset($options['pending_extraction'])) {
                                    $pending = app(ResolvePendingExtraction::class)->handle($revision, $content, $options['pending_extraction']);
                                }
                                break;
                            case 'detect':
                                $runs = app(RunDetectors::class)->handle($content, $detectors ?? ['personal-code','contacts'],
                                    $force, $pending?->origin() ?? PiiExtraction::REQUESTED_BY_ADMIN);
                                $outputs[$stage] = array_map(fn($run) => $run->id, $runs);
                                break;
                            case 'ground':
                                $runs ??= app(RunDetectors::class)->latest($content, $detectors);
                                if (!$runs) {
                                    throw new RuntimeException('Missing detector results. Run detect first.');
                                }
                                $extraction = app(GroundFindings::class)->handle($content, $runs, $pending);
                                $outputs[$stage] = ['extraction_id' => $extraction->id];
                                break;
                            case 'assess':
                                if (isset($options['extraction'])) {
                                    if (isset($extraction) && $extraction->id !== (int)$options['extraction']) {
                                        throw new RuntimeException('Explicit extraction conflicts with new grounding.');
                                    }
                                    $extraction = PiiExtraction::where('revision_id', $revision->id)
                                        ->where('document_id', $document->id)->find($options['extraction']);
                                } else {
                                    $extraction ??= Assessor::forRevision($revision);
                                }
                                if (!$extraction) {
                                    throw new RuntimeException('Missing extraction. Run ground first.');
                                }
                                $assessment = app(AssessRisk::class)->handle($extraction);
                                $outputs[$stage] = ['assessment_id' => $assessment->id];
                                break;
                            case 'plan':
                                if (!isset($assessment) && ($grounded = Assessor::forRevision($revision))) {
                                    $assessment = app(AssessRisk::class)->current($grounded);
                                }
                                if (!isset($assessment)) {
                                    throw new RuntimeException('Missing or stale assessment. Run assess first.');
                                }
                                $plan = app(BuildRedactionPlan::class)->run($revision, $assessment, previous: $revision->id === app(Revisions::class)->head($document->id)->current_id ? $document->activePiiRedaction() : null);
                                $outputs[$stage] = ['plan_id' => Revisions::digest($plan), 'assessment_id' => $assessment->id,
                                    'actions' => array_count_values(array_column($plan['files'], 'action'))];
                                break;
                            case 'generate':
                            case 'verify':
                            case 'publish':
                                $redaction = PiiRedaction::where('revision_id', $revision->id)->find($options['redaction'] ?? 0);
                                if (!$redaction) {
                                    throw new RuntimeException('Supply an authorized --redaction for this revision.');
                                }
                                if ($stage === 'publish') {
                                    app(PublishRedaction::class)->run($redaction);
                                    $outputs[$stage] = ['redaction_id' => $redaction->id, 'files' => $redaction->fresh()->files_status];
                                    break;
                                }
                                $targets = $file !== null ? [$file] : (($options['text'] ?? false) ? [null] : [null, ...array_keys($revision->files)]);
                                $outputs[$stage] = app(Authorization::class)->withPlan($redaction,
                                    fn(PiiRedaction $checked) => $this->candidates($checked, $stage, $targets, $force, $options['retry_task_id'] ?? null));
                                if ($outputs[$stage]['failed'] && !($options['withhold_failed_files'] ?? false)) {
                                    throw new RuntimeException('Candidate stage failed. See the private report.');
                                }
                                break;
                            case 'exposure':
                                $outputs[$stage] = ['follow_up' => app(VerifyExposure::class)->run($document)['follow_up']];
                                break;
                        }
                        $result = ['status' => empty($outputs[$stage]['failed']) ? 'done' : 'partial'];
                    } catch (\Throwable $e) {
                        $result = $e instanceof ModelBudgetDeferred
                            ? ['status' => 'deferred'] : ['status' => 'failed', 'error' => $e::class];
                        throw $e;
                    } finally {
                        DB::table('pipeline_steps')->where('id', $step)->update($result + [
                            'outputs' => json_encode($outputs[$stage] ?? []), 'updated_at' => now(),
                            'duration_ms' => (int)((hrtime(true) - $start) / 1e6), 'tokens' => max(0, $this->tokens($document->id) - $tokens),
                        ]);
                    }
                }
                $status('done');
                return $outputs;
            } catch (\Throwable $e) {
                $status($e instanceof ModelBudgetDeferred ? 'deferred' : 'failed');
                throw $e;
            }
        });
    }

    private function tokens(int $documentId): int
    {
        return (int)DB::table('pii_model_requests')->where('document_id', $documentId)->sum(DB::raw('input_tokens + output_tokens'));
    }

    /** Process the remaining files even if one fails. Only an explicit failure can be withheld. */
    private function candidates(PiiRedaction $row, string $stage, array $targets, bool $force, ?int $retryTaskId): array
    {
        $ids = $failed = [];
        $verifier = app(VerifyRedaction::class);
        foreach ($targets as $id) {
            $label = $id ?? 'text';
            try {
                if ($stage === 'generate') {
                    $candidate = $id === null ? app(RedactText::class)->run($row, $force) : app(RedactFile::class)->run($row, $id, $force, retryTaskId: $retryTaskId);
                    $ids[$label] = $candidate->id;
                } else {
                    $report = $verifier->run($row, $id, $force);
                    $ids[$label] = $report->id;
                    if (!$report->passed) {
                        if ($id === null) {
                            throw new DecisionException('Text verification failed.');
                        }
                        $failed[] = $id;
                    }
                }
            } catch (RuntimeException $e) {
                if ($stage !== 'generate' || $id === null || !$verifier->failed($row, $id)) {
                    throw $e;
                }
                $failed[] = $id;
            }
        }
        return compact('ids', 'failed');
    }
}
