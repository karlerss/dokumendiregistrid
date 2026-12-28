<?php

namespace App\Application\Assessment;

use App\Application\Documents\DocumentLock;
use App\Application\Documents\Revisions;
use App\Lib\Compliance\DecisionException;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Schema;
use App\Models\PiiExtraction;
use App\Models\PiiMatterOverride;
use Illuminate\Support\Facades\DB;

final class MatterOverrides
{
    public function __construct(private DocumentLock $lock, private Revisions $revisions) {}

    public function record(PiiExtraction $extraction, ?string $matter, string $actor, string $note): PiiMatterOverride
    {
        $actor = trim($actor);
        $note = trim($note);
        if (($matter !== null && !in_array($matter, Schema::MATTERS, true)) ||
            $actor === '' || mb_strlen($actor) > 64 || $note === '' || mb_strlen($note) > 500) {
            throw new DecisionException('Kontrolli dokumendi liiki, muutjat ja põhjendust.');
        }

        $change = $this->lock->run($extraction->document_id, function () use ($extraction, $matter, $actor, $note) {
            $this->revisions->assertIdle($extraction->document_id);
            return DB::transaction(function () use ($extraction, $matter, $actor, $note) {
                $current = Assessor::latestUsableExtraction($extraction->document()->firstOrFail());
                if (!$current || !$current->is($extraction) || !$current->isDone() || !$current->full_run || !$current->content_id) {
                    throw new DecisionException('Dokumendi sisu või analüüs on muutunud. Värskenda lehte.');
                }

                $change = PiiMatterOverride::create([
                    'document_id' => $current->document_id, 'revision_id' => $current->revision_id,
                    'content_id' => $current->content_id, 'extraction_id' => $current->id,
                    'old_matter' => $current->effectiveMatter(), 'matter' => $matter,
                    'actor' => $actor, 'note' => $note,
                ]);
                $extraction->setRelation('matterOverride', $change);
                return $change;
            }, 3);
        }, wait: false);
        if (!$change) {
            throw new DecisionException('Dokumenti töödeldakse. Proovi hiljem uuesti.');
        }
        return $change;
    }
}
