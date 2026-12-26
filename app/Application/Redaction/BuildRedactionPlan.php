<?php

namespace App\Application\Redaction;

use App\Application\Detection\BuildDocumentContent;
use App\Application\Documents\Revisions;
use App\Domain\Redaction\SurfaceMatcher;
use App\Lib\Compliance\DecisionException;
use App\Lib\Pii\RedactionPlanner;
use App\Lib\Pii\Rules;
use App\Models\DocumentRevision;
use App\Models\PiiAssessment;
use App\Models\PiiRedaction;

final class BuildRedactionPlan
{
    public const VERSION = 1;

    public function __construct(private Revisions $revisions, private BuildDocumentContent $content) {}

    public function run(DocumentRevision $revision, ?PiiAssessment $assessment = null, array $strings = [], ?PiiRedaction $previous = null): array
    {
        if ($revision->needs_review) {
            throw new DecisionException('Ambiguous original. Review provenance before planning.');
        }
        $doc = $this->revisions->snapshot($revision);
        $content = $this->content->handle($revision);
        $planner = new RedactionPlanner($content);
        $missing = [];
        if ($strings) {
            $plan = $planner->planFromStrings($doc, $strings);
            $sources = $content->surfaces;
            foreach ($plan['replacements'] as $r) {
                if (!collect($sources)->contains(fn($text) => SurfaceMatcher::count($text, $r['surface'], $r['kind']) > 0)) {
                    $missing[] = $r['surface'];
                }
            }
            $plan = $planner->planFromStrings($doc, array_diff($strings, $missing));
        } else {
            if (!$assessment || $assessment->document_id !== $revision->document_id ||
                $assessment->revision_id !== $revision->id || $assessment->rules_version !== Rules::VERSION ||
                ($assessment->extraction->content_id && $assessment->extraction->content_id !== $content->id)) {
                throw new DecisionException('The document has no PII assessment for the current inputs. Supply manual strings or reassess.');
            }
            $plan = $planner->plan($doc, $assessment, $assessment->extraction->subjects()->orderBy('id')->get());
        }
        if (!$plan['replacements']) {
            throw new DecisionException('The plan replaces nothing. Supply strings that occur in the document.');
        }
        if ($previous) {
            $plan = $planner->supersede($plan, $previous);
            $plan['files'] = $planner->fileActions($doc, $plan['replacements']);
            $plan = $planner->supersede($plan, $previous);
        }
        return $plan + [
            'version' => self::VERSION, 'revision_id' => $revision->id, 'fingerprint' => $revision->fingerprint,
            'content_id' => $content->id, 'missing' => $missing,
        ];
    }
}
