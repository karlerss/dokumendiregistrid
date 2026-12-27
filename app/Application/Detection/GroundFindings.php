<?php

namespace App\Application\Detection;

use App\Application\Assessment\Overrides;
use App\Lib\Pii\Contexts;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\Flags;
use App\Lib\Pii\Grounding;
use App\Lib\Pii\PersonalCode;
use App\Lib\Pii\Schema;
use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;
use App\Models\PiiExtraction;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class GroundFindings
{
    /** @param list<PiiDetectorRun> $runs */
    public function handle(DocumentContent $content, array $runs, ?PiiExtraction $pending = null): PiiExtraction
    {
        if (!$runs) {
            throw new \RuntimeException('No detector results for this content');
        }
        $ids = array_column($runs, 'id', 'detector');
        ksort($ids);
        if (count($ids) !== count($runs)) {
            throw new \InvalidArgumentException('Select one result per detector');
        }
        return Cache::lock('pii:ground:'.$content->id, 900)->block(5, function () use ($content, $runs, $pending, $ids) {
            if ($pending) {
                $pending->refresh();
                if ($pending->document_id !== $content->document_id || $pending->revision_id !== $content->revision_id
                    || $pending->content_id !== $content->id || $pending->status !== PiiExtraction::STATUS_PENDING) {
                    throw new \RuntimeException('Extraction is no longer pending for this input');
                }
            } else {
                $existing = PiiExtraction::where('content_id', $content->id)->currentVersion()
                    ->whereIn('status', ['done', 'too_large'])->whereNull('superseded_at')
                    ->where('configuration', Extractor::configuration())
                    ->where('detector_ids', json_encode($ids, JSON_THROW_ON_ERROR))->latest('id')->first();
                if ($existing) {
                    return $existing;
                }
            }
            $merged = app(MergeFindings::class)->handle($content, $runs);
            [$subjects, $dropped] = $this->groundSubjects($merged['subjects'], new Grounding($content->surfaces));
            $reasons = $merged['reasons'];
            if (!$content->complete) {
                $reasons[] = 'incomplete_coverage';
            }
            if (array_keys($ids) !== RunDetectors::DEFAULTS) {
                $reasons[] = 'limited_detectors';
            }
            $model = collect($runs)->firstWhere('detector', 'llm');
            $requests = DB::table('pii_model_requests')->where('detector_run_id', $model?->id)->where('status', 'done')->get();
            $document = $merged['document'];
            $flags = $document['flags'];
            if (count(array_filter($subjects, fn($s) => in_array($s['context'], Contexts::PRIVATE_PERSON, true))) >= 3) {
                $flags[] = Flags::MULTIPLE_PRIVATE_PERSONS;
            }
            if (!empty($document['restriction_stamp_holder']) || !empty($document['restriction_stamp_basis'])) {
                $flags[] = Flags::RESTRICTION_STAMP_PRESENT;
            }

            return DB::transaction(function () use ($content, $pending, $ids, $subjects, $merged, $dropped, $model, $requests, $document, $flags, $reasons) {
                $row = $pending ?? new PiiExtraction([
                    'document_id' => $content->document_id, 'revision_id' => $content->revision_id, 'content_id' => $content->id,
                    'prompt_version' => Extractor::PROMPT_VERSION, 'schema_version' => Schema::VERSION,
                    'requested_by' => PiiExtraction::REQUESTED_BY_ADMIN,
                ]);
                $row->forceFill([
                    'status' => $model?->truncated ? PiiExtraction::STATUS_TOO_LARGE : PiiExtraction::STATUS_DONE,
                    'finished_at' => now(), 'detector_ids' => $ids, 'model' => $requests->first()?->model ?? 'offline',
                    'configuration' => Extractor::configuration(), 'parse_cursor' => Extractor::parseCursor($content->revision_id),
                    'full_run' => !in_array('limited_detectors', $reasons, true),
                    'page_check_required' => in_array('uninspected', $content->coverage, true),
                    'chunks' => $requests->count(), 'input_chars' => $requests->sum('input_chars'),
                    'input_tokens' => $requests->sum('input_tokens'), 'output_tokens' => $requests->sum('output_tokens'),
                    'matter' => $document['matter'] ?? null, 'summary' => $document['summary'] ?? null,
                    'flags' => array_values(array_unique($flags)),
                    'public_interest' => $document['public_interest'] ?? null,
                    'public_interest_reason' => $document['public_interest_reason'] ?? null,
                    'legal_entities' => $merged['legal_entities'],
                    'raw_response' => [
                        'chunks' => $model?->results ?? [], 'dropped_subjects' => $dropped,
                        'restriction_stamp_holder' => $document['restriction_stamp_holder'] ?? null,
                        'restriction_stamp_basis' => $document['restriction_stamp_basis'] ?? null,
                    ],
                    'error' => null,
                ])->save();
                $created = $row->subjects()->createMany(array_map(fn($s) => $s + ['document_id' => $row->document_id], $subjects));
                if (!app(Overrides::class)->carry($row, $created)) {
                    $reasons[] = 'unmatched_override';
                }
                $row->update(['review_reasons' => array_values(array_unique($reasons))]);
                return $row;
            });
        });
    }

    /**
     * Verify surface forms, personal codes and identifiers. Subjects with
     * nothing verifiable are dropped (and recorded on the extraction).
     *
     * @return array{0: array, 1: array}
     */
    private function groundSubjects(array $subjects, Grounding $grounding): array
    {
        $kept = [];
        $dropped = [];
        foreach ($subjects as $s) {
            $forms = $s['surface_forms'] ?? [];
            if (!empty($s['name'])) {
                $forms[] = $s['name'];
            }
            $code = $s['personal_code'];
            if ($code !== null) {
                if (!PersonalCode::isValid($code)) {
                    $forms[] = $code; // will land in unverified with the rest
                    $code = null;
                } elseif ($grounding->occurs($code)) {
                    $forms[] = $code;
                } else {
                    $variants = array_filter([$s['personal_code_raw'] ?? null, ...$forms]);
                    $printed = collect($variants)->first(fn($form) =>
                        PersonalCode::normalize($form) === $code && $grounding->occurs($form));
                    if ($printed) {
                        $forms[] = $printed;
                    } else {
                        $forms[] = $code;
                        $code = null;
                    }
                }
            }
            [$verified, $unverified] = $grounding->verifyAll($forms);

            $identifiers = [];
            foreach ($s['identifiers'] ?? [] as $id) {
                if (!is_array($id) || empty($id['value'])) {
                    continue;
                }
                $identifiers[] = [
                    'type' => $id['type'] ?? 'OTHER',
                    'value' => $id['value'],
                    'nature' => $id['nature'] ?? 'UNKNOWN',
                    'verified' => $grounding->occurs($id['value']),
                ];
            }
            $verifiedIdentifiers = array_filter($identifiers, fn($i) => $i['verified']);

            $row = [
                'name' => $s['name'] ?? null,
                'provenance' => $s['provenance'] ?? [],
                'personal_code' => $code,
                'context' => in_array($s['context'] ?? null, Contexts::ALL, true) ? $s['context'] : Contexts::UNKNOWN,
                'role' => $s['role'] ?? null,
                'organisation' => $s['organisation'] ?? null,
                'surface_forms' => $verified,
                'unverified_forms' => $unverified,
                'identifiers' => $identifiers,
                'subject_flags' => array_values(array_unique(array_filter($s['subject_flags'] ?? [], fn($f) => in_array($f, Flags::SUBJECT_FLAGS, true)))),
                'evidence' => $s['evidence'] ?? null,
                'confidence' => $s['confidence'] ?? null,
                'linked_metadata_initials' => $s['linked_metadata_initials'] ?? null,
            ];

            if ($verified === [] && $verifiedIdentifiers === []) {
                $dropped[] = $row;
                continue;
            }
            $kept[] = $row;
        }
        return [$kept, $dropped];
    }

}
