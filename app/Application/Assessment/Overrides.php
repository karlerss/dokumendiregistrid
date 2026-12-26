<?php

namespace App\Application\Assessment;

use App\Application\Documents\Revisions;
use App\Lib\Pii\Grounding;
use App\Models\PiiExtraction;
use App\Models\PiiSubject;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Keep reviewer evidence independent of the model's subject IDs. */
final class Overrides
{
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
