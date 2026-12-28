<?php

namespace App\Lib\Pii;

use App\Application\Parsing\ParseInventory;
use App\Domain\Redaction\AbbreviatedNames;
use App\Domain\Redaction\SurfaceMatcher;
use App\Models\DocumentContent;
use App\Models\Document;
use App\Models\File;
use App\Models\PiiAssessment;
use App\Models\PiiRedaction;
use App\Models\PiiSubject;
use Illuminate\Support\Collection;

/**
 * Turns an assessment into a concrete, previewable plan: which strings get
 * replaced with what, and what happens to each original file. The plan is
 * stored on the redaction row and executed by Redactor.
 */
class RedactionPlanner
{
    public const ACTION_KEEP = 'KEEP';
    public const ACTION_REDACT_PDF = 'REDACT_PDF';
    public const ACTION_CONVERT_AND_REDACT = 'CONVERT_AND_REDACT';
    public const ACTION_REWRITE_TEXT = 'REWRITE_TEXT';
    // .eml/.msg/.html: rebuilt as sanitised HTML, replaced, rendered to PDF (MessageRenderer).
    public const ACTION_RENDER_AND_REDACT = 'RENDER_AND_REDACT';
    public const ACTION_WITHHOLD = 'WITHHOLD_ORIGINAL';

    public const CODE_PLACEHOLDER = '[isikukood eemaldatud]';
    public const REMOVED_PLACEHOLDER = '[eemaldatud]';

    private ?array $pageLayers = null;

    public function __construct(private ?DocumentContent $inventory = null) {}

    private const CONVERTIBLE = ['docx', 'docm', 'doc', 'rtf', 'odt', 'xlsx', 'xlsm', 'xls', 'ods', 'pptx', 'odp'];

    /**
     * @param Collection<int, PiiSubject> $subjects
     */
    public function plan(Document $document, PiiAssessment $assessment, Collection $subjects): array
    {
        $document->loadMissing('files');

        $labels = $this->initialsLabels($subjects, $assessment);
        $replacements = [];
        $subjectPlan = [];

        foreach ($subjects as $subject) {
            $actions = $assessment->actionsFor($subject->id);
            if (!$actions) {
                continue;
            }
            $label = $labels[$subject->id] ?? null;
            $subjectPlan[(string)$subject->id] = [
                'name' => $subject->displayName(),
                'context' => $subject->effectiveContext(),
                'label' => $label,
                'actions' => $actions,
            ];

            foreach ($subject->verifiedForms() as $form) {
                $isCode = (bool)preg_match('/^\d{11}$/', preg_replace('/\s+/', '', $form)) && PersonalCode::isValid(preg_replace('/\D/', '', $form));
                if ($isCode) {
                    if ($actions['personal_code'] === Rules::REMOVE) {
                        $replacements[] = $this->replacement($subject->id, $form, self::CODE_PLACEHOLDER, 'personal_code');
                    }
                } elseif ($actions['name'] === Rules::INITIALS && $label) {
                    $replacements[] = $this->replacement($subject->id, $form, $label, 'name');
                }
            }

            if ($label && $this->inventory?->exists) {
                foreach (AbbreviatedNames::matches($subject, $subjects, $this->hasExactName(...)) as $form) {
                    $replacements[] = $this->replacement($subject->id, $form, $label, 'exact_name');
                }
            }

            foreach ($subject->identifiers ?? [] as $id) {
                if (empty($id['verified'])) {
                    continue;
                }
                $remove = match (true) {
                    ($id['type'] ?? '') === 'PROPERTY_CADASTRAL' => $actions['property_ids'] === Rules::REMOVE,
                    ($id['nature'] ?? 'UNKNOWN') === 'WORK' => $actions['work_contacts'] === Rules::REMOVE,
                    default => $actions['private_contacts'] === Rules::REMOVE,
                };
                if ($remove) {
                    $replacements[] = $this->replacement($subject->id, $id['value'], self::REMOVED_PLACEHOLDER, 'identifier');
                }
            }
        }

        // Longest first, so "Jaan Tamm" is replaced before "Tamm"; dedupe by surface.
        $bySurface = [];
        foreach ($replacements as $r) {
            $key = Grounding::normalize($r['surface']);
            if ($key === '' || isset($bySurface[$key])) {
                continue;
            }
            $bySurface[$key] = $r;
        }
        $replacements = array_values($bySurface);
        usort($replacements, fn($a, $b) => mb_strlen($b['surface']) <=> mb_strlen($a['surface']));

        return [
            'assessment_id' => $assessment->id,
            'rules_version' => $assessment->rules_version,
            'replacements' => $replacements,
            'subjects' => $subjectPlan,
            'files' => $this->fileActions($document, $replacements),
            'clear_ai_summary' => $replacements !== [],
        ];
    }

    /**
     * A plan from strings a reviewer names directly (a decision on the
     * review queue), without an assessment. Each string is replaced with
     * the removal placeholder; strings of letters only get the
     * inflection-tolerant name matching, anything with digits stays strict.
     *
     * @param string[] $strings
     */
    public function planFromStrings(Document $document, array $strings): array
    {
        $document->loadMissing('files');

        $replacements = [];
        $seen = [];
        foreach ($strings as $string) {
            $string = trim((string)$string);
            $key = Grounding::normalize($string);
            if (mb_strlen($key) < 2 || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $kind = preg_match('/\d/u', $string) ? 'identifier' : 'name';
            $replacements[] = ['subject_id' => null, 'surface' => $string, 'replacement' => self::REMOVED_PLACEHOLDER, 'kind' => $kind];
        }
        usort($replacements, fn($a, $b) => mb_strlen($b['surface']) <=> mb_strlen($a['surface']));

        return [
            'assessment_id' => null,
            'rules_version' => null,
            'replacements' => $replacements,
            'subjects' => [],
            'files' => $this->fileActions($document, $replacements),
            'clear_ai_summary' => $replacements !== [],
        ];
    }

    /**
     * A plan that takes over from the redaction in effect: its replacements
     * and file actions carry over, so nothing it removed comes back, and
     * every touched file is redacted again from the original with the whole
     * set. A surface both plans replace keeps the new plan's label.
     */
    public function supersede(array $plan, PiiRedaction $previous): array
    {
        $old = $previous->plan ?? [];

        $replacements = $plan['replacements'] ?? [];
        $seen = array_flip(array_map(fn($r) => Grounding::normalize($r['surface']), $replacements));
        foreach ($old['replacements'] ?? [] as $r) {
            $key = Grounding::normalize($r['surface']);
            if (!isset($seen[$key])) {
                $seen[$key] = count($replacements);
                $replacements[] = $r;
            } elseif ($replacements[$seen[$key]]['kind'] === 'exact_name') {
                // Superseding a plan must not narrow an earlier match.
                $replacements[$seen[$key]]['kind'] = $r['kind'] ?? 'identifier';
            }
        }
        usort($replacements, fn($a, $b) => mb_strlen($b['surface']) <=> mb_strlen($a['surface']));

        $files = $plan['files'] ?? [];
        foreach ($old['files'] ?? [] as $id => $fa) {
            $id = (string)$id;
            if (isset($files[$id]) && $files[$id]['action'] === self::ACTION_KEEP && ($fa['action'] ?? self::ACTION_KEEP) !== self::ACTION_KEEP) {
                $files[$id] = $fa;
            }
        }

        return array_merge($plan, [
            'replacements' => $replacements,
            'files' => $files,
            'clear_ai_summary' => !empty($plan['clear_ai_summary']) || !empty($old['clear_ai_summary']),
            'supersedes' => $previous->id,
        ]);
    }

    private function hasExactName(string $form): bool
    {
        $this->pageLayers ??= app(ParseInventory::class)->pageLayers($this->inventory);
        foreach ($this->inventory->surfaces as $key => $text) {
            // A match must exist in one source, never across an OCR boundary.
            foreach ($this->pageLayers[$key] ?? [$text] as $source) {
                if (SurfaceMatcher::count($source, $form, 'exact_name') > 0) {
                    return true;
                }
            }
        }
        return false;
    }

    private function replacement(int $subjectId, string $surface, string $replacement, string $kind): array
    {
        return ['subject_id' => $subjectId, 'surface' => $surface, 'replacement' => $replacement, 'kind' => $kind];
    }

    /**
     * "V. S." from "Valentina Sutt"; collisions get " (1)", " (2)".
     *
     * @return array<int, string|null>
     */
    private function initialsLabels(Collection $subjects, PiiAssessment $assessment): array
    {
        $labels = [];
        $counts = [];
        foreach ($subjects as $subject) {
            $actions = $assessment->actionsFor($subject->id);
            if (!$actions || $actions['name'] !== Rules::INITIALS || !$subject->name) {
                $labels[$subject->id] = null;
                continue;
            }
            $base = self::initials($subject->name);
            $counts[$base] = ($counts[$base] ?? 0) + 1;
            $labels[$subject->id] = $base;
        }
        $seen = [];
        foreach ($labels as $id => $label) {
            if ($label !== null && ($counts[$label] ?? 0) > 1) {
                $seen[$label] = ($seen[$label] ?? 0) + 1;
                $labels[$id] = $label . ' (' . $seen[$label] . ')';
            }
        }
        return $labels;
    }

    public static function initials(string $name): string
    {
        $parts = preg_split('/[\s\-]+/u', trim($name)) ?: [];
        $letters = [];
        foreach ($parts as $p) {
            $p = preg_replace('/[^\p{L}]/u', '', $p);
            if ($p !== '') {
                $letters[] = mb_strtoupper(mb_substr($p, 0, 1)) . '.';
            }
        }
        return implode(' ', $letters) ?: 'X.';
    }

    /**
     * Per-file action. Files whose text or name carry no replaced string are
     * kept, except: images are withheld whenever anything is redacted, and a
     * container is withheld when any file inside it is touched.
     *
     * @return array<string, array{name: string, action: string, reason: string}>
     */
    public function fileActions(Document $document, array $replacements): array
    {
        $actions = [];
        if ($replacements === []) {
            foreach ($document->files as $file) {
                $actions[(string)$file->id] = ['name' => $file->name, 'action' => self::ACTION_KEEP, 'reason' => 'midagi ei asendata'];
            }
            return $actions;
        }

        $sources = [];
        if ($this->inventory?->exists) {
            $this->pageLayers ??= app(ParseInventory::class)->pageLayers($this->inventory);
            $refs = $this->inventory->sources;
            foreach ($this->inventory->surfaces as $key => $text) {
                if ($id = $refs[$key]['file_id'] ?? null) {
                    $sources[$id][$key] = $text;
                }
            }
        }
        foreach ($document->files as $file) {
            $texts = $sources[$file->id] ?? [];
            $texts['contents'] = $file->contents;
            $texts['html'] = Grounding::stripHtml($file->html);
            $texts['joined'] = html_entity_decode(strip_tags((string)$file->html), ENT_QUOTES | ENT_HTML5);
            $texts['name'] = $file->name;
            foreach ($file->signatures as $sig) {
                $texts['signature:'.$sig->id] = $sig->name.' '.$sig->pno;
            }
            if (!$this->inventory?->exists && OriginalText::applies($file)) {
                $texts['extra'] = app(OriginalText::class)->extra($file);
            }
            // Lack of readable evidence cannot establish that an original is safe.
            $coverage = $this->inventory?->coverage['body:'.$file->id] ?? null;
            $touched = ($this->inventory?->coverage['extra:'.$file->id] ?? null) === 'failed'
                || in_array($coverage, ['needs_ocr', 'failed', 'unsupported'], true)
                || ($coverage === 'empty' && $file->getExtension() === 'pdf');
            $expected = [];
            foreach ($replacements as $r) {
                $pages = $body = 0;
                foreach ($texts as $key => $text) {
                    $layers = $this->pageLayers[$key] ?? null;
                    $n = SurfaceMatcher::count($layers['parse'] ?? $text, $r['surface'], $r['kind']);
                    if ($layers) {
                        // Mirror redact_pdf.py by summing the higher count
                        // on each page. Both layers can show the same text.
                        $n = max($n, SurfaceMatcher::count($layers['ocr'], $r['surface'], $r['kind']));
                        // Require verification even if a phrase only matches
                        // across the boundary between two layers.
                        $n = $n ?: SurfaceMatcher::count($text, $r['surface'], $r['kind']);
                    }
                    $touched = $touched || $n > 0;
                    if (str_starts_with($key, 'page:')) {
                        $pages += $n;
                    } elseif (in_array($key, ['contents','html','joined'], true) || str_starts_with($key, 'body:')) {
                        $body = max($body, $n);
                    }
                }
                $expected[$r['surface']] = max($pages, $body);
            }
            $ext = $file->getExtension();

            if ($file->detached) {
                $actions[$file->id] = ['name' => $file->name, 'action' => self::ACTION_WITHHOLD, 'reason' => 'sisaldab asendatud manust'];
                continue;
            }
            if ($file->isImage()) {
                $actions[(string)$file->id] = ['name' => $file->name, 'action' => self::ACTION_WITHHOLD, 'reason' => 'pilt: sisu ei saa kontrollida'];
                continue;
            }
            if (!$touched) {
                $actions[(string)$file->id] = ['name' => $file->name, 'action' => self::ACTION_KEEP, 'reason' => 'asendatavaid stringe ei leidu'];
                continue;
            }
            $actions[(string)$file->id] = match (true) {
                $ext === 'pdf' => ['expected' => $expected, 'name' => $file->name, 'action' => self::ACTION_REDACT_PDF, 'reason' => 'PDF redigeeritakse ja kontrollitakse, vajadusel tekstituvastusega'],
                in_array($ext, self::CONVERTIBLE, true) => ['name' => $file->name, 'action' => self::ACTION_CONVERT_AND_REDACT, 'reason' => 'teisendatakse PDF-iks ja redigeeritakse'],
                MessageRenderer::renderable($file) => ['name' => $file->name, 'action' => self::ACTION_RENDER_AND_REDACT, 'reason' => 'kiri/veebileht esitatakse redigeeritud PDF-ina'],
                $ext === 'txt' => ['name' => $file->name, 'action' => self::ACTION_REWRITE_TEXT, 'reason' => 'tekstifail kirjutatakse redigeerituna uuesti'],
                default => ['name' => $file->name, 'action' => self::ACTION_WITHHOLD, 'reason' => 'formaati ei saa redigeerida'],
            };
        }

        // Containers: withhold when any descendant is touched.
        $byParent = $document->files->groupBy('parent_id');
        $descendantTouched = function (int $fileId) use (&$descendantTouched, $byParent, &$actions): bool {
            foreach ($byParent->get($fileId, collect()) as $child) {
                if (($actions[(string)$child->id]['action'] ?? self::ACTION_KEEP) !== self::ACTION_KEEP || $descendantTouched($child->id)) {
                    return true;
                }
            }
            return false;
        };
        foreach ($document->files as $file) {
            if ($actions[(string)$file->id]['action'] === self::ACTION_KEEP && $descendantTouched($file->id)) {
                // A message's own copy leaves its attachments out (they are
                // separate files), so it can be rendered rather than withheld.
                // Signed containers (asice/bdoc) cannot be altered: withheld.
                $actions[(string)$file->id] = MessageRenderer::renderable($file)
                    ? ['name' => $file->name, 'action' => self::ACTION_RENDER_AND_REDACT, 'reason' => 'manus redigeeritakse; kiri esitatakse PDF-ina ilma manusteta']
                    : ['name' => $file->name, 'action' => self::ACTION_WITHHOLD, 'reason' => 'sisaldab redigeeritavat faili'];
            }
        }
        return $actions;
    }

    public static function replaceAll(?string $text, array $replacements): ?string
    {
        return SurfaceMatcher::replaceAll($text, $replacements);
    }

    public static function pattern(string $surface, string $kind = 'identifier'): string
    {
        return SurfaceMatcher::pattern($surface, $kind);
    }
}
