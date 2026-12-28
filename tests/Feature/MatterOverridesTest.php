<?php

namespace Tests\Feature;

use App\Application\Assessment\MatterOverrides;
use App\Application\Detection\BuildDocumentContent;
use App\Application\Documents\Revisions;
use App\Lib\Compliance\DecisionException;
use App\Lib\Pii\Assessor;
use App\Lib\Pii\Extractor;
use App\Lib\Pii\LegitimateInterest;
use App\Lib\Pii\Schema;
use App\Models\Document;
use App\Models\Organisation;
use App\Models\PiiExtraction;
use App\Models\PiiMatterOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MatterOverridesTest extends TestCase
{
    use RefreshDatabase;

    private function extraction(string $key = 'one'): PiiExtraction
    {
        $org = Organisation::create(['name' => $key, 'slug' => $key, 'registry_base_uri' => 'https://example.test/'.$key.'/']);
        $doc = Document::create([
            'organisation_id' => $org->id, 'original_id' => $key, 'url' => 'https://example.test/'.$key,
            'title' => 'Arvamus '.$key, 'registration_date' => '2025-01-01', 'type' => 'Kiri',
            'reference' => $key, 'restriction' => 'Avalik',
        ]);
        $revision = app(Revisions::class)->current($doc);
        $row = PiiExtraction::create([
            'document_id' => $doc->id, 'revision_id' => $revision->id,
            'content_id' => app(BuildDocumentContent::class)->handle($revision)->id,
            'prompt_version' => Extractor::PROMPT_VERSION, 'schema_version' => Schema::VERSION,
            'model' => 'fake', 'status' => 'done', 'full_run' => true, 'matter' => 'OTHER',
            'raw_response' => ['document' => ['matter' => 'OTHER']],
        ]);
        app(Assessor::class)->assessExtraction($row);
        return $row;
    }

    public function test_admin_corrects_and_clears_the_matter_without_changing_review_or_model_evidence(): void
    {
        $row = $this->extraction();
        $original = $row->fresh()->getAttributes();
        $doc = $row->document;
        $url = route('pii.matterOverride', $row);
        $values = ['matter_override' => 'CONTRACT', 'matter_note' => 'Lepingu tekst'];
        Queue::fake();
        $this->post($url, $values)->assertForbidden();
        $this->actingAsRole('regulator')->get(route('document', $doc))->assertOk()->assertDontSee($url);
        $this->post($url, $values)->assertForbidden();
        $this->actingAsRole('admin')->get(route('document', $doc))->assertOk()->assertSee($url);
        $this->post($url, ['matter_override' => 'invalid'])->assertSessionHasErrors(['matter_override', 'matter_note']);
        $this->post($url, $values)->assertSessionHas('success');
        $change = PiiMatterOverride::sole();
        $this->assertSame('OTHER', $change->old_matter);
        $this->assertSame('user:'.auth()->id(), $change->actor);
        $this->assertSame($row->id, $change->extraction_id);
        $this->assertNotNull($change->created_at);
        $this->assertSame('CONTRACT', $row->fresh()->effectiveMatter());
        $this->assertSame($original, $row->fresh()->getAttributes());
        $this->get(route('document', $doc))->assertOk()->assertSee('Lepingu tekst');
        $this->get(route('pii.index', ['matter' => 'CONTRACT']))->assertOk()->assertSee($doc->title);
        $this->get(route('pii.index', ['matter' => 'OTHER']))->assertOk()->assertDontSee($doc->title);
        $lia = app(LegitimateInterest::class)->assess($doc->fresh());
        $this->assertStringContainsString('lepinguliste suhete', $lia['sections'][0]['paragraphs'][0]);
        $this->assertStringNotContainsString('Lepingu tekst', json_encode($lia));

        $this->post($url, ['matter_override' => '', 'matter_note' => 'Taasta algne liik'])->assertSessionHas('success');
        $this->assertSame('OTHER', $row->fresh()->effectiveMatter());
        $this->assertDatabaseCount('pii_matter_overrides', 2);
        $this->assertDatabaseHas('pii_matter_overrides', ['old_matter' => 'CONTRACT', 'matter' => null]);
        $this->get(route('pii.index', ['matter' => 'OTHER']))->assertOk()->assertSee($doc->title);
        $this->assertNull($row->assessments()->sole()->reviewed_at);
        $this->assertDatabaseCount('document_decisions', 0);
        $this->assertDatabaseCount('pii_redactions', 0);
        Queue::assertNothingPushed();
    }

    public function test_correction_is_scoped_to_the_same_content_and_rejects_stale_runs(): void
    {
        $first = $this->extraction();
        $service = app(MatterOverrides::class);
        $service->record($first, 'CONTRACT', 'reviewer', 'Test correction');
        $rerun = $first->replicate()->unsetRelations();
        $rerun->save();
        $this->assertSame('CONTRACT', $rerun->effectiveMatter());
        $this->actingAsRole('admin')->post(route('pii.matterOverride', $first),
            ['matter_override' => 'HR', 'matter_note' => 'Stale form'])->assertSessionHas('error');
        $first->document->organisation->update(['name' => 'Different name']);
        $revision = app(Revisions::class)->current($first->document);
        $next = $rerun->replicate()->unsetRelations();
        $next->content_id = app(BuildDocumentContent::class)->handle($revision)->id;
        $next->save();
        $this->assertNotSame($first->content_id, $next->content_id);
        $this->assertSame('OTHER', $next->effectiveMatter());
        $this->assertDatabaseCount('pii_matter_overrides', 1);
        $first->document->update(['title' => 'New revision']);
        $this->expectException(DecisionException::class);
        $service->record($next, 'HR', 'reviewer', 'Stale revision');
    }

    public function test_list_loads_matter_overrides_in_one_query(): void
    {
        foreach (['one', 'two', 'three'] as $key) {
            app(MatterOverrides::class)->record($this->extraction($key), 'CONTRACT', 'reviewer', 'Test');
        }
        DB::enableQueryLog();
        $this->actingAsRole('admin')->get(route('pii.index'))->assertOk()
            ->assertSee('Arvamus one')->assertSee('Arvamus three');
        $queries = array_filter(DB::getQueryLog(), fn($item) => str_contains($item['query'], 'pii_matter_overrides'));
        DB::disableQueryLog();
        $this->assertCount(1, $queries);
    }
}
