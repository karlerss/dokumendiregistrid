<?php

namespace App\Application\Assessment;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Lib\Compliance\DecisionException;
use App\Lib\Compliance\ReviewQueue;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Contexts;
use App\Lib\Pii\Grounding;
use App\Models\PiiAssessment;
use App\Models\PiiExtraction;
use App\Models\PiiSubject;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Keep reviewer evidence independent of the model's subject IDs. */
final class Overrides
{
    /** Save reviewer evidence and the resulting assessment together. */
    public function correct(PiiSubject $subject, ?string $context, string $actor, ?string $note): PiiAssessment
    {
        if (($context !== null && !in_array($context, Contexts::ALL, true)) || trim($actor) === '' ||
            mb_strlen($actor) > 64 || mb_strlen($note ?? '') > 500) {
            throw new \InvalidArgumentException('Invalid context correction');
        }
        $result = app(DocumentLock::class)->run($subject->document_id, function () use ($subject, $context, $actor, $note) {
            app(Revisions::class)->assertIdle($subject->document_id);
            return DB::transaction(function () use ($subject, $context, $actor, $note) {
                $current = Assessor::latestUsableExtraction($subject->document);
                if (!$current || $current->id !== $subject->extraction_id) {
                    throw new DecisionException('Analüüs on muutunud. Laadi dokument uuesti.');
                }
                $subject->refresh();
                $override = $context === $subject->context ? null : $context;
                if ($override !== $subject->context_override || ($override !== null && $note !== null && $note !== $subject->override_note)) {
                    // The model event appends to pii_overrides, including a null entry when cleared.
                    $subject->forceFill([
                        'context_override' => $override, 'override_note' => $note,
                        'overridden_by' => $actor, 'overridden_at' => now(),
                    ])->save();
                }
                $assessment = app(Assessor::class)->assessExtraction($current);
                app(ReviewQueue::class)->flagAssessment($assessment);
                return $assessment;
            }, 3);
        }, wait: false);
        if (!$result) {
            throw new DecisionException('Dokumenti töödeldakse. Proovi hiljem uuesti.');
        }
        return $result;
    }

    private static function identity(PiiSubject $subject): string
    {
        $forms = array_map([Grounding::class, 'normalize'], $subject->verifiedForms());
        $identifiers = array_column(array_filter($subject->identifiers ?? [], fn($i) => $i['verified'] ?? false), 'value');
        sort($forms);
        sort($identifiers);
        return Revisions::digest([$subject->personal_code, $subject->name, $forms, $identifiers, $subject->organisation, $subject->role]);
    }

    public static function record(PiiSubject $subject): void
    {
        DB::table('pii_overrides')->insert([
            'document_id' => $subject->document_id, 'subject_id' => $subject->id,
            'evidence_hash' => self::identity($subject), 'context' => $subject->context_override,
            'actor' => $subject->overridden_by, 'note' => $subject->override_note,
            'created_at' => $subject->overridden_at ?? now(),
        ]);
    }

    /** Return false when a reviewer must resolve missing or ambiguous evidence. */
    public function carry(PiiExtraction $extraction, Collection $subjects): bool
    {
        // Import pre-history overrides without changing the source record.
        PiiSubject::where('document_id', $extraction->document_id)
            ->whereNotNull('context_override')
            ->whereHas('extraction', fn($q) => $q->whereNull('content_id'))
            ->whereNotExists(fn($q) => $q->selectRaw('1')->from('pii_overrides')->whereColumn('subject_id', 'pii_subjects.id'))
            ->get()->each(fn($subject) => self::record($subject));
        $overrides = DB::table('pii_overrides')->where('document_id', $extraction->document_id)
            ->orderByDesc('id')->get()->unique('evidence_hash');
        $grouped = $subjects->groupBy(fn($s) => self::identity($s));
        $ok = true;
        foreach ($overrides as $override) {
            if ($override->context === null) {
                continue;
            }
            $matches = $grouped->get($override->evidence_hash);
            $previous = PiiSubject::findOrFail($override->subject_id);
            if ($matches?->count() !== 1 || $previous->extraction->revision_id !== $extraction->revision_id) {
                $ok = false;
                continue;
            }
            $matches->first()->forceFill([
                'context_override' => $override->context, 'overridden_at' => $override->created_at,
                'overridden_by' => $override->actor, 'override_note' => $override->note,
            ])->saveQuietly();
        }
        return $ok;
    }
}
