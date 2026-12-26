<?php

namespace App\Lib\Compliance;

use App\Lib\Pii\Assessor;
use App\Application\Decisions\EvaluatePolicy;
use App\Application\Documents\Revisions;
use App\Application\Redaction\BuildRedactionPlan;
use App\Models\Document;
use App\Models\PiiAssessment;
use App\Models\PiiRedaction;
use App\Models\ReviewItem;

/**
 * Batch decision: redact every document whose current PII assessment is in
 * the chosen bands, with that assessment's plan. Each document still gets
 * its own recorded "redact" decision through AdminActions. Shared by the
 * compliance:redact-high-risk command and the /haldus/isikuandmed button.
 */
class BatchRedaction
{
    public const ACTOR = 'haldus:pakett';
    public const DEFAULT_REASON = 'Tuvastati ebaproportsionaalne risk eraelu puutumatusele.';
    public const BANDS = [PiiAssessment::BAND_HIGH, PiiAssessment::BAND_WARN];

    public function __construct(private AdminActions $admin)
    {
    }

    /**
     * @param string[] $bands HIGH and/or WARN
     * @return array{rows: array<int, array>, counts: array{redact: int, skipped: int, failed: int}}
     */
    public function run(array $bands, string $reason, ?string $reference, bool $apply, bool $includeReviewed = false, int $limit = 0, string $actor = self::ACTOR): array
    {
        $documentIds = PiiAssessment::query()->whereIn('band', $bands)->distinct()->pluck('document_id');
        return $this->over($documentIds->all(), $bands, $reason, $reference, $apply, $includeReviewed, $limit, $actor);
    }

    /**
     * The same decision for a chosen set of documents (the filtered list in
     * /haldus/isikuandmed), whatever their band.
     *
     * @param int[] $documentIds
     * @param string[] $bands only documents whose current assessment is in these bands
     */
    public function runForDocuments(array $documentIds, string $reason, ?string $reference, bool $apply, string $actor = self::ACTOR, array $bands = PiiAssessment::BANDS): array
    {
        return $this->over($documentIds, $bands, $reason, $reference, $apply, false, 0, $actor);
    }

    private function over(array $documentIds, array $bands, string $reason, ?string $reference, bool $apply, bool $includeReviewed, int $limit, string $actor): array
    {
        $documentIds = collect($documentIds)->unique();
        $rows = [];
        $counts = ['redact' => 0, 'skipped' => 0, 'failed' => 0];
        $authority = $actor === AutoRedaction::ACTOR ? 'policy' : 'batch';

        // Fetch documents one by one rather than through a cursor: an open
        // cursor keeps a SQLite read snapshot alive, and the write lock a
        // decision needs cannot be taken on a connection with a stale
        // snapshot while the daemon keeps committing.
        foreach ($documentIds->sort()->values() as $documentId) {
            if ($limit && $counts['redact'] >= $limit) {
                break;
            }
            $document = Document::find($documentId);
            if (!$document) {
                continue;
            }
            [$skip, $assessment, $plan] = $this->candidate($document, $authority, $bands, $includeReviewed);
            $revisionId = $assessment?->revision_id ?? '—';
            if ($skip) {
                $rows[] = [$document->id, $revisionId, '—', '—', '—', "jäetud vahele: $skip"];
                $counts['skipped']++;
                continue;
            }

            $files = collect($plan['files'])->countBy('action')->map(fn($n, $a) => "{$a}×{$n}")->implode(', ');
            $row = [$document->id, $revisionId, $assessment->band, count($plan['replacements']), $files];
            if (!$apply) {
                $rows[] = [...$row, 'redigeeritakse'];
                $counts['redact']++;
                continue;
            }

            try {
                $this->admin->decide(
                    $document,
                    ReviewItem::DECISION_REDACT,
                    $reason,
                    ReviewItem::SOURCE_PII,
                    ReviewItem::PRIORITY_PII,
                    $reference,
                    $assessment->recommendationLabel(),
                    ['assessment_id' => $assessment->id, 'personal_data' => true],
                    ['authority' => $authority, 'preview_hash' => Revisions::digest($plan)],
                    $actor,
                );
                $rows[] = [...$row, 'järjekorras'];
                $counts['redact']++;
            } catch (DecisionException $e) {
                $rows[] = [...$row, 'viga: ' . $e->getMessage()];
                $counts['failed']++;
            }
        }

        return ['rows' => $rows, 'counts' => $counts];
    }

    /**
     * Whether the document qualifies, with the same assessment the redact
     * decision will use (latest usable extraction's latest assessment).
     *
     * @return array{0: ?string, 1: ?PiiAssessment, 2: ?array} [skip reason, assessment, plan]
     */
    private function candidate(Document $document, string $authority, array $bands, bool $includeReviewed): array
    {
        if ($document->isRemoved()) {
            return ['dokument on eemaldatud', null, null];
        }
        $assessment = Assessor::currentAssessment($document);
        if ($assessment && ($why = app(EvaluatePolicy::class)->rejection($document, $assessment, $authority))) {
            return [$why, null, null];
        }
        if (!$assessment || !in_array($assessment->band, $bands, true)) {
            return ['kehtiv hinnang pole enam valitud tasemel (' . ($assessment->band ?? 'puudub') . ')', null, null];
        }
        if ($assessment->isReviewed() && !$includeReviewed) {
            return ["hinnang juba läbi vaadatud ({$assessment->review_action})", null, null];
        }
        $active = PiiRedaction::query()->where('document_id', $document->id)->whereNull('reverted_at')
            ->where('text_status', '!=', PiiRedaction::STATUS_FAILED)->exists();
        if ($active) {
            return ['redigeerimine juba kehtib või käib', null, null];
        }
        try {
            $plan = app(BuildRedactionPlan::class)->run(app(Revisions::class)->current($document), $assessment);
        } catch (DecisionException $e) {
            return [$e->getMessage(), null, null];
        }
        if (($plan['replacements'] ?? []) === []) {
            return ['plaanis pole midagi asendada', null, null];
        }
        return [null, $assessment, $plan];
    }
}
