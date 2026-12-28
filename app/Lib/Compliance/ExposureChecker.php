<?php

namespace App\Lib\Compliance;

use App\Lib\CdnPurge;
use App\Models\ComplianceAction;
use App\Models\Document;
use App\Models\File;
use App\Support\PortalAccess;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * What a visitor (or a search engine) can reach right now: live HTTP probes
 * of the document page and every public R2 object, plus whether the document
 * is listed in search, the API list and the sitemap (all of which follow
 * `visible`). Used before deciding and as proof afterwards.
 */
class ExposureChecker
{
    // Pages hit our own php-fpm (5 workers, one busy serving this call), so
    // probe in small concurrent batches.
    private const CONCURRENCY = 4;
    private const TIMEOUT = 10;

    /**
     * @param iterable<Document> $documents
     * @return array<int, array> one report per document
     */
    public function documents(iterable $documents): array
    {
        $reports = [];
        foreach ($documents as $document) {
            $objects = $this->publicKeys($document);
            $reports[] = [
                'document_id' => $document->id,
                'page' => ['url' => $this->siteUrl("/dokumendid/{$document->id}")],
                'objects' => $objects,
                'listed_in_search_api_sitemap' => $document->visible
                    && (!File::usesLocalPublication() || app(PortalAccess::class)->isOpen()),
            ];
        }

        $urls = [];
        foreach ($reports as $r) {
            $urls[] = $r['page']['url'];
            array_push($urls, ...array_column($r['objects'], 'url'));
        }
        $status = $this->probeMany($urls);

        $now = now()->toIso8601String();
        foreach ($reports as &$r) {
            $r['page'] += $this->classify($status[$r['page']['url']], $r['listed_in_search_api_sitemap']);
            $r['follow_up'] = $r['page']['follow_up'];
            foreach ($r['objects'] as &$o) {
                $o += $this->classify($status[$o['url']], $o['expected_public']);
                $o['follow_up'] = $o['follow_up'] || $o['outstanding_operations'] !== [];
                $r['follow_up'] = $r['follow_up'] || $o['follow_up'];
            }
            unset($o);
            $r['exposed'] = self::served($r['page']['http']) || $r['listed_in_search_api_sitemap']
                || collect($r['objects'])->contains(fn($o) => self::served($o['http']));
            $r['checked_at'] = $now;
        }

        return $reports;
    }

    /** Only public destinations. Private copy/discard keys must never be probed. */
    private function publicKeys(Document $document): array
    {
        $objects = [];
        $add = function (?string $key, ?int $fileId = null, bool $live = false) use (&$objects, $document) {
            if (!$key) {
                return;
            }
            $objects[$key] ??= [
                'file_id' => $fileId, 'key' => $key, 'url' => $this->objectUrl($key),
                'expected_public' => false, 'outstanding_operations' => [],
            ];
            if ($live && $document->visible && !$document->isRemoved() && !File::usesLocalPublication()) {
                $objects[$key]['expected_public'] = true;
            }
        };
        foreach (File::where('document_id', $document->id)->orderBy('id')->get() as $file) {
            $add($file->location, $file->id, !$file->original_withheld);
            $add($file->redacted_location, $file->id, $file->original_withheld);
        }
        foreach (DB::table('publication_operations')->where('document_id', $document->id)
            ->whereIn('operation', ['delete', 'purge', 'promote', 'restore'])->orderBy('id')->get() as $op) {
            $add($op->location);
            if ($op->status !== 'done') {
                $objects[$op->location]['outstanding_operations'][] = ['id' => $op->id, 'operation' => $op->operation, 'status' => $op->status];
            }
        }

        // Redactions and removals can predate the storage journal.
        foreach ($document->piiRedactions()->select('log')->get() as $row) {
            foreach ($row->log ?? [] as $event) {
                $add($event['redacted_location'] ?? null, $event['file_id'] ?? null);
            }
        }
        foreach (ComplianceAction::where('document_id', $document->id)->where('effect', 'file_deleted')->get() as $action) {
            foreach ($action->result['objects'] ?? [] as $object) {
                if (str_starts_with($object, 'r2:')) {
                    $add(substr($object, 3));
                }
            }
        }

        return array_values($objects);
    }

    private function classify(array $status, bool $expectedPublic): array
    {
        $outcome = match (true) {
            self::served($status['http']) => $expectedPublic ? 'served' : 'unexpectedly_served',
            self::absent($status['http']) => $expectedPublic ? 'missing' : 'absent',
            default => 'inconclusive',
        };
        return $status + ['outcome' => $outcome, 'follow_up' => !in_array($outcome, ['served', 'absent'], true)];
    }

    private static function absent(?int $status): bool
    {
        return in_array($status, [404, 410, 451], true);
    }

    public function document(Document $document): array
    {
        return $this->documents([$document])[0];
    }

    /**
     * @param string[] $keys
     * @return array<int, array>
     */
    public function objects(array $keys): array
    {
        $urls = array_map(fn($k) => $this->objectUrl($k), $keys);
        $status = $this->probeMany($urls);
        $now = now()->toIso8601String();

        return array_map(fn($k, $u) => [
            'key' => $k, 'url' => $u, ...$status[$u], 'exposed' => self::served($status[$u]['http']), 'checked_at' => $now,
            'follow_up' => !self::served($status[$u]['http']) && !self::absent($status[$u]['http']),
        ], $keys, $urls);
    }

    public function objectUrl(string $key): string
    {
        if (File::usesLocalPublication()) {
            // Probe the same protected link as the viewer for a current file.
            // For retired keys, check that direct storage access stays closed.
            $file = File::where(fn($q) => $q->where('original_withheld', false)->where('location', $key))
                ->orWhere(fn($q) => $q->where('original_withheld', true)->where('redacted_location', $key))->first();
            if ($file) {
                return $file->url;
            }
        }
        return CdnPurge::url($key);
    }

    private function siteUrl(string $path): string
    {
        return rtrim((string)config('app.url'), '/') . $path;
    }

    /** 200, or 206 for the one-byte range request: the content is served. */
    private static function served(?int $status): bool
    {
        return $status === 200 || $status === 206;
    }

    /**
     * Fetch the first byte of each URL, the way a visitor would. Not HEAD:
     * Cloudflare answers HEAD from R2 directly but serves GET from its edge
     * cache (max-age 4h), so a deleted file can still be downloadable while
     * HEAD says 404. Returns the status (null when the probe itself failed:
     * timeout, DNS) and Cloudflare's cache status.
     *
     * @param string[] $urls
     * @return array<string, array{http: ?int, cache: ?string}>
     */
    private function probeMany(array $urls): array
    {
        $status = [];
        foreach (array_chunk(array_values(array_unique($urls)), self::CONCURRENCY) as $chunk) {
            $responses = Http::pool(fn(Pool $pool) => array_map(
                fn($url) => $pool->as($url)
                    ->timeout(self::TIMEOUT)
                    ->withHeaders(['User-Agent' => 'dokumendiregistrid-compliance-probe', 'Range' => 'bytes=0-0'])
                    ->withoutRedirecting()
                    ->get($url),
                $chunk,
            ));
            foreach ($chunk as $url) {
                $response = $responses[$url] ?? null;
                $status[$url] = $response instanceof Response
                    ? ['http' => $response->status(), 'cache' => $response->header('cf-cache-status') ?: null]
                    : ['http' => null, 'cache' => null];
            }
        }
        return $status;
    }
}
