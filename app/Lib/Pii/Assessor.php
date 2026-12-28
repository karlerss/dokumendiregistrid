<?php

namespace App\Lib\Pii;

use App\Application\Assessment\AssessRisk;
use App\Application\Detection\BuildDocumentContent;
use App\Application\Detection\RunDetectors;
use App\Application\Documents\Revisions;
use App\Models\Document;
use App\Models\DocumentRevision;
use App\Models\PiiAssessment;
use App\Models\PiiDetectorRun;
use App\Models\PiiExtraction;

/** Compatibility entry points. Scheduling and policy resolve evidence against the current revision. */
class Assessor
{
    public function __construct(private Rules $rules = new Rules()) {}

    public static function latestUsableExtraction(Document $document): ?PiiExtraction
    {
        if ($document->isRemoved()) {
            return null;
        }
        $revision = app(Revisions::class)->current($document);
        return self::forRevision($revision);
    }

    public static function forRevision(DocumentRevision $revision): ?PiiExtraction
    {
        $rows = PiiExtraction::where('document_id', $revision->document_id)->currentVersion()
            ->whereIn('status', [PiiExtraction::STATUS_DONE, PiiExtraction::STATUS_TOO_LARGE])
            ->whereNull('superseded_at')
            ->where(function ($q) use ($revision) {
                $q->where('revision_id', $revision->id);
                if (self::acceptsLegacy($revision)) {
                    $q->orWhereNull('revision_id');
                }
            });
        // A private subset analysis cannot supersede a complete current assessment.
        foreach ([true, false] as $full) {
            $row = (clone $rows)->where('full_run', $full)->latest('id')->first();
            if ($row && self::matches($row, $revision)) {
                return $row;
            }
        }
        return null;
    }

    private static function acceptsLegacy(DocumentRevision $revision): bool
    {
        return !$revision->staged && !DocumentRevision::where('document_id', $revision->document_id)
            ->where('id', '<', $revision->id)->exists();
    }

    public static function matches(PiiExtraction $row, DocumentRevision $revision): bool
    {
        if ($row->document_id !== $revision->document_id || $row->prompt_version !== Extractor::PROMPT_VERSION
            || ($row->revision_id !== $revision->id && !($row->revision_id === null && self::acceptsLegacy($revision)))) {
            return false;
        }
        if (!$row->content_id) {
            return Extractor::parseCursor($revision->id) === 0;
        }
        if (app(BuildDocumentContent::class)->handle($revision)->id !== $row->content_id) {
            return false;
        }
        foreach ($row->detector_ids ?? [] as $detector => $id) {
            if (!PiiDetectorRun::whereKey($id)->where('content_id', $row->content_id)
                ->where('detector', $detector)->where('configuration', RunDetectors::configuration($detector))
                ->where('status', 'done')->exists()) {
                return false;
            }
        }
        return true;
    }

    public static function currentAssessment(Document $document): ?PiiAssessment
    {
        $row = self::latestUsableExtraction($document);
        return $row ? app(AssessRisk::class)->current($row) : null;
    }

    public function assess(Document $document): ?PiiAssessment
    {
        $row = self::latestUsableExtraction($document);
        return $row ? $this->assessExtraction($row) : null;
    }

    public function assessExtraction(PiiExtraction $extraction): PiiAssessment
    {
        return (new AssessRisk($this->rules))->handle($extraction);
    }
}
