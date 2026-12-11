<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\ImportJobRepository;
use App\Repositories\ImportLogRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ImportController extends Controller
{
    public function __construct(
        private readonly ImportJobRepository $jobRepository,
        private readonly ImportLogRepository $logRepository,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $orgId = $request->query('orgId');
        $status = $request->query('status');

        return response()->json($this->jobRepository->list($tenantId, $orgId, $status));
    }

    public function show(Request $request, string $tenantId, string $id): JsonResponse
    {
        $row = $this->jobRepository->find($this->tenantId($request), $id);

        return $row ? response()->json($row) : response()->json(['error' => 'import_job_not_found'], 404);
    }

    public function validate(Request $request): JsonResponse
    {
        $request->validate([
            'file_path'  => ['required', 'string'],
            'entity_type'=> ['required', 'string'],
        ]);

        $path = $this->confinedPath($request);

        if ($path === null) {
            return response()->json(['valid' => false, 'errors' => ['File not found']]);
        }

        $result = app(\App\Services\ImportEngine::class)->validateFile(
            $path,
            $request->input('entity_type')
        );

        return response()->json($result);
    }

    public function preview(Request $request): JsonResponse
    {
        $request->validate([
            'file_path'  => ['required', 'string'],
            'entity_type'=> ['required', 'string'],
        ]);

        $tenantId = $this->tenantId($request);
        $orgId = $request->input('org_id', '');

        $path = $this->confinedPath($request);

        if ($path === null) {
            return response()->json(['valid' => false, 'errors' => ['File not found']]);
        }

        $result = app(\App\Services\ImportEngine::class)->previewImport($tenantId, $orgId, $path, $request->input('entity_type'));

        return response()->json($result);
    }

    public function detectDuplicates(Request $request): JsonResponse
    {
        $request->validate([
            'rows'       => ['required', 'array'],
            'entity_type'=> ['required', 'string'],
        ]);

        $tenantId = $this->tenantId($request);
        $duplicates = app(\App\Services\ImportEngine::class)->detectDuplicates($tenantId, $request->input('rows'), $request->input('entity_type'));

        return response()->json(['duplicates' => $duplicates]);
    }

    public function start(Request $request): JsonResponse
    {
        $request->validate([
            'rows'        => ['required', 'array'],
            'entity_type' => ['required', 'string'],
            'org_id'      => ['nullable', 'string'],
            'import_type' => ['nullable', 'string'],
        ]);

        $tenantId = $this->tenantId($request);
        $job = app(\App\Services\ImportEngine::class)->startImport($tenantId, $request->input('org_id', ''), $request->input('rows'), $request->input('entity_type'), [
            'import_type' => $request->input('import_type', 'csv'),
            'started_by'  => $this->actorId($request),
        ]);

        return response()->json($job, 201);
    }

    public function process(Request $request, string $tenantId, string $id): JsonResponse
    {
        // This legacy endpoint has no persisted row source or field mapping to
        // process. Returning a completed result here would falsely report that
        // customer data was imported. Use the ingestion preview/commit flow.
        return response()->json([
            'error' => 'import_processing_unavailable',
            'message' => 'This import endpoint cannot process stored rows. Upload and commit the source through the ingestion API.',
        ], 410);
    }

    public function rollback(Request $request, string $tenantId, string $id): JsonResponse
    {
        // The tenant is passed through so the engine can scope its lookup.
        // Always $this->tenantId($request) — the value EnsureTenantScope
        // resolved — never the raw route segment, which a client controls.
        $ok = app(\App\Services\ImportEngine::class)->rollbackImport($id, $this->tenantId($request));

        return $ok ? response()->json(['ok' => true]) : response()->json(['error' => 'import_job_not_found'], 404);
    }

    public function logs(Request $request, string $tenantId, string $id): JsonResponse
    {
        $logs = app(\App\Services\ImportEngine::class)->getImportLogs($id, $this->tenantId($request));

        return response()->json($logs);
    }

    /**
     * Resolve the client-supplied file_path to a real file inside THIS tenant's
     * own upload directory, or null.
     *
     * file_path used to be handed straight to fopen(): any caller holding
     * settings.manage could read any server-side .csv/.xlsx, including another
     * tenant's uploads under ingestion/<tenant>/. The tenant here is the
     * token's, never the request's.
     */
    private function confinedPath(Request $request): ?string
    {
        $root = realpath(\Illuminate\Support\Facades\Storage::disk('local')->path('ingestion/'.$this->tenantId($request)));
        $real = realpath((string) $request->input('file_path'));

        if ($root === false || $real === false) {
            return null;
        }

        $root = rtrim(str_replace('\\', '/', $root), '/').'/';
        $real = str_replace('\\', '/', $real);

        return str_starts_with($real, $root) ? $real : null;
    }
}
