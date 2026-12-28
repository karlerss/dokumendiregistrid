<?php

namespace App\Http\Controllers;

use App\Application\Pipeline\Monitor;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PipelineMonitorController extends Controller
{
    public function __invoke(Request $request, Monitor $monitor): Response
    {
        $state = $request->query('state', 'attention');
        abort_unless(is_string($state) && isset(Monitor::STATES[$state]), 404);
        $document = $request->query('document');
        abort_if($document !== null && (! is_string($document) || (string) (int) $document !== $document || (int) $document <= 0), 404);
        $documentId = $document === null ? null : (int) $document;

        $tasks = $monitor->tasks($state, $documentId)
            ->orderBy('id', in_array($state, ['attention', 'review', 'stalled'], true) ? 'asc' : 'desc')
            ->simplePaginate(30, ['id', 'document_id', 'revision_id', 'redaction_id', 'file_id', 'kind',
                'status', 'attempts', 'updated_at', 'available_at', 'notified_at'])
            ->appends(['state' => $state, 'document' => $documentId]);

        return response()->view('admin.pipeline', [
            'state' => $state, 'documentId' => $documentId, 'tasks' => $tasks,
            'counts' => $monitor->counts($documentId), 'history' => $documentId ? [] : $monitor->history(),
        ], 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
