<?php

namespace App\Application\Redaction;

use App\Application\Decisions\Authorization;
use App\Application\Documents\DocumentLock;
use App\Infrastructure\Redaction\PrivateCandidates;
use App\Models\PiiRedaction;
use App\Models\RedactionFile;

/** Each retry appends a row. A new attempt invalidates earlier verification. */
final class Candidates
{
    private const GENERATOR_VERSION = 1;

    public function __construct(
        private Authorization $authorization,
        private DocumentLock $lock,
        private PrivateCandidates $storage,
    ) {}

    private function key(PiiRedaction $row, ?int $fileId): string
    {
        return hash('sha256', json_encode([
            self::GENERATOR_VERSION, $row->id, $row->revision_id, $row->decision_id, $row->plan, $fileId,
            config('services.docling.ocr_languages'),
        ], JSON_THROW_ON_ERROR));
    }

    public function current(PiiRedaction $row, ?int $fileId): ?RedactionFile
    {
        $this->authorization->check($row);
        if ($fileId !== null && !isset($row->plan['files'][$fileId]['action'], $row->revision->files[$fileId])) {
            throw new \InvalidArgumentException('File is outside the authorized plan');
        }
        $candidate = RedactionFile::where('redaction_id', $row->id)->where('file_id', $fileId)->latest('id')->first();

        return $candidate && $candidate->input_hash === $this->key($row, $fileId) ? $candidate : null;
    }

    public function generate(PiiRedaction $row, ?int $fileId, bool $force, callable $build, ?int $retryTaskId = null): RedactionFile
    {
        return $this->lock->run($row->document_id, function () use ($row, $fileId, $force, $build, $retryTaskId) {
            app(\App\Application\Documents\Revisions::class)->assertIdle($row->document_id);
            $existing = $this->current($row, $fileId);
            if (!$force && $existing?->status === 'generated' && $existing->verifications()->latest('id')->first()?->passed !== false) {
                try {
                    $this->storage->read($existing);
                    return $existing;
                } catch (\RuntimeException) {
                    // Regenerate a lost or corrupted object. Never reuse its verification.
                }
            }

            // Persist provenance before conversion. A retry may resume its own
            // unfinished work but must never promote an operator's preview.
            $provenance = $retryTaskId === null ? [] : ['retry_task_id' => $retryTaskId];
            $candidate = RedactionFile::create([
                'details' => $provenance,
                'redaction_id' => $row->id, 'file_id' => $fileId,
                'input_hash' => $this->key($row, $fileId), 'status' => 'running',
                'action' => $fileId === null ? 'TEXT' : $row->plan['files'][$fileId]['action'],
                'original_location' => $fileId === null ? null : $row->revision->files[$fileId]['location'],
            ]);
            try {
                [$bytes, $details, $text] = $build($candidate->action);
                if ($bytes !== null) {
                    $this->storage->store($candidate, $bytes);
                }
                $candidate->update([
                    'candidate_hash' => hash('sha256', $bytes ?? json_encode($text ?? $candidate->action, JSON_THROW_ON_ERROR)),
                    'text' => $text, 'details' => $provenance + $details, 'status' => 'generated',
                ]);
                return $candidate;
            } catch (\Throwable $e) {
                $candidate->update(['status' => 'failed']);
                $candidate->verifications()->create([
                    'passed' => false, 'checks' => ['generated' => false],
                    'verifier_version' => VerifyRedaction::VERSION, 'reason' => 'generation_failed',
                ]);
                throw new \RuntimeException('Private redaction generation failed', previous: $e);
            }
        });
    }
}
