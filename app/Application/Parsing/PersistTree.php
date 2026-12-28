<?php

namespace App\Application\Parsing;

use App\Domain\Documents\ObjectStore;
use App\Domain\Parsing\Attachment;
use App\Models\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Persist a fully parsed tree. Only first-time registry ingestion writes public files. */
final class PersistTree
{
    // Published IDs are also used as JavaScript numeric literals by the file viewer.
    private const MIN_ID = -9_007_199_254_740_991;

    public function __construct(private ObjectStore $objects) {}

    /** @return list<File> */
    public function ingest(Attachment|array $roots, ?int $parentId = null): array
    {
        return $this->write($roots, $parentId, false);
    }

    /** @return array<int,array> Private revision snapshots, parent before children. */
    public function stage(Attachment|array $roots, ?int $parentId = null): array
    {
        return $this->write($roots, $parentId, true);
    }

    private function write(Attachment|array $roots, ?int $parentId, bool $private): array
    {
        $uploads = [];
        $files = [];
        try {
            foreach (is_array($roots) ? $roots : [$roots] as $node) {
                $this->upload($node, $parentId, $private, $files, $uploads);
            }
            if ($private) {
                return $files;
            }

            // Do not hold a SQLite write transaction during object uploads.
            return DB::transaction(function () use ($files) {
                $models = [];
                foreach ($files as $id => $file) {
                    $signatures = $file['signatures'];
                    unset($file['signatures']);
                    $file['parent_id'] = $models[$file['parent_id']]->id ?? $file['parent_id'];
                    $models[$id] = File::create($file);
                    $models[$id]->signatures()->createMany($signatures);
                }
                return array_values($models);
            });
        } catch (Throwable $e) {
            $failed = false;
            foreach ($uploads as $key) {
                try {
                    $this->objects->delete($key, $private);
                } catch (Throwable) {
                    $failed = true;
                }
            }
            if ($failed) {
                throw new RuntimeException('Interrupted upload requires storage cleanup.', previous: $e);
            }
            throw $e;
        }
    }

    private function upload(Attachment $node, ?int $parent, bool $private, array &$files, array &$uploads): void
    {
        $location = Str::random(32) . '/' . ($private ? Str::random(32) : $node->name);
        $key = $private ? 'originals/' . Str::uuid() : $location;
        $uploads[] = $key;
        $this->objects->write($key, $node->bytes, $private);

        $id = random_int(self::MIN_ID, -1);
        $data = [
            'location' => $location, 'name' => $node->name, 'parent_id' => $parent,
            'parsed_with' => $node->parser, 'contents' => $node->contents, 'html' => $node->html,
            'signatures' => $node->signatures,
        ];
        if ($private) {
            $data['signatures'] = [];
            foreach ($node->signatures as $signature) {
                $sid = random_int(self::MIN_ID, -1);
                $data['signatures'][$sid] = ['id' => $sid, 'file_id' => $id] + $signature;
            }
            $data += [
                'id' => $id, 'original_private_location' => $key,
                'size' => strlen($node->bytes), 'hash' => hash('sha256', $node->bytes),
                'status' => $node->status, 'diagnostics' => $node->diagnostics,
            ];
        }
        $files[$id] = $data;
        foreach ($node->children as $child) {
            $this->upload($child, $id, $private, $files, $uploads);
        }
    }
}
