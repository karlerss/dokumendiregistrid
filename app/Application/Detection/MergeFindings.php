<?php

namespace App\Application\Detection;

use App\Lib\Pii\Grounding;
use App\Lib\Pii\PersonalCode;
use App\Models\DocumentContent;
use App\Models\PiiDetectorRun;

final class MergeFindings
{
    /** @param list<PiiDetectorRun> $runs */
    public function handle(DocumentContent $content, array $runs): array
    {
        $subjects = $index = $entities = $document = $flags = $names = $contacts = $reasons = [];
        // Attribute explicit identities first. A detector hit cannot invent an
        // association between an unidentified contact and a nearby person.
        usort($runs, fn($a, $b) => ($b->detector === 'llm') <=> ($a->detector === 'llm'));
        foreach ($runs as $run) {
            if ($run->content_id !== $content->id || $run->status !== 'done' ||
                $run->configuration !== RunDetectors::configuration($run->detector)) {
                throw new \RuntimeException('Stale or incomplete detector run');
            }
            foreach ($run->results as $chunk => $result) {
                foreach ($result['subjects'] ?? [] as $s) {
                    $s['personal_code_raw'] = $s['personal_code'] ?? null;
                    $code = PersonalCode::normalize($s['personal_code_raw']);
                    $name = mb_strtolower(Grounding::normalize((string)($s['name'] ?? '')));
                    $identifier = $s['identifiers'][0]['value'] ?? null;
                    $source = ['run' => $run->id, 'chunk' => $chunk];
                    if ($run->detector === 'contacts' && isset($contacts[$identifier])) {
                        $subjects[$contacts[$identifier]]['provenance'][] = $source;
                        continue;
                    }
                    $key = PersonalCode::isValid($code) ? "c:$code" : ($name !== '' ? "n:$name" : 'x:'.count($subjects));
                    if ($name !== '' && isset($names[$name]) && $names[$name] !== $key) {
                        $reasons[] = 'ambiguous_identity';
                    }
                    if ($name !== '') {
                        $names[$name] = $key;
                    }
                    if (isset($index[$key])) {
                        $existing = &$subjects[$index[$key]];
                        $priorName = mb_strtolower(Grounding::normalize((string)($existing['name'] ?? '')));
                        if (($name && $priorName && $name !== $priorName)
                            || (isset($s['context'], $existing['context']) && $s['context'] !== $existing['context'])
                            || ($name && !$code && ($existing['organisation'] ?? null) !== ($s['organisation'] ?? null))) {
                            $reasons[] = 'ambiguous_identity';
                            $key .= ':'.count($subjects);
                        }
                        unset($existing);
                    }
                    if (!isset($index[$key])) {
                        $index[$key] = count($subjects);
                        $s['personal_code'] = $code;
                        $subjects[] = $s;
                    } else {
                        $target = &$subjects[$index[$key]];
                        foreach (['surface_forms', 'identifiers', 'subject_flags'] as $field) {
                            $target[$field] = array_values(array_unique(array_merge($target[$field] ?? [], $s[$field] ?? []), SORT_REGULAR));
                        }
                        $target['linked_metadata_initials'] ??= $s['linked_metadata_initials'] ?? null;
                        unset($target);
                    }
                    $subjects[$index[$key]]['provenance'][] = $source;
                    foreach ($s['identifiers'] ?? [] as $id) {
                        if (isset($contacts[$id['value']]) && $contacts[$id['value']] !== $index[$key]) {
                            $reasons[] = 'ambiguous_contact';
                        }
                        $contacts[$id['value']] = $index[$key];
                    }
                }
                foreach ($result['legal_entities'] ?? [] as $entity) {
                    $entities[mb_strtolower($entity['name'] ?? '')] = $entity;
                }
                $part = $result['document'] ?? [];
                $document += $part;
                // A restriction stamp may only be present near the end of the document.
                foreach (['restriction_stamp_holder', 'restriction_stamp_basis'] as $field) {
                    if (empty($document[$field]) && !empty($part[$field])) {
                        $document[$field] = $part[$field];
                    }
                }
                $flags = array_merge($flags, $part['flags'] ?? []);
            }
        }
        $document['flags'] = array_values(array_unique($flags));
        return compact('subjects', 'document', 'reasons') + ['legal_entities' => array_values($entities)];
    }
}
