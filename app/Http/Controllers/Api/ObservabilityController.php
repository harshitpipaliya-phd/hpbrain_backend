<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;
use Throwable;

final class ObservabilityController extends Controller
{
    public function health(Request $request): JsonResponse
    {
        $db = $this->databaseCheck();
        $events = $this->eventsCheck($request);
        $neo4j = $this->neo4jCheck($request);

        // 'not_configured' is ADR-008's deliberate, expected v1 default and
        // never fails overall health on its own — only a Neo4j that claims to
        // be configured and genuinely cannot be reached does.
        $ok = $db['status'] === 'healthy' && $events['status'] === 'healthy' && $neo4j['status'] !== 'unhealthy';

        return response()->json([
            'status' => $ok ? 'healthy' : 'unhealthy',
            'checks' => [
                'database' => $db,
                'events'   => $events,
                'system'   => $this->systemCheck(),
                'neo4j'    => $neo4j,
            ],
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    public function database(): JsonResponse { return response()->json($this->databaseCheck()); }
    public function events(Request $request): JsonResponse   { return response()->json($this->eventsCheck($request)); }
    public function system(): JsonResponse   { return response()->json($this->systemCheck()); }

    public function neo4j(Request $request): JsonResponse
    {
        return response()->json($this->neo4jCheck($request));
    }

    public function systemMetrics(): JsonResponse
    {
        return response()->json($this->systemCheck());
    }

    public function metrics(Request $request): JsonResponse
    {
        $q = DB::table('hpbrain_metrics')->where('tenant_id', $this->tenantId($request));

        if ($name = $request->query('metricName')) {
            $q->where('metric_name', $name);
        }

        return response()->json($q->orderByDesc('recorded_at')->limit(500)->get());
    }

    private function databaseCheck(): array
    {
        $start = microtime(true);

        try {
            DB::select('SELECT 1');

            return ['status' => 'healthy', 'responseTime' => (int) ((microtime(true) - $start) * 1000)];
        } catch (Throwable $e) {
            return ['status' => 'unhealthy', 'details' => ['error' => $e->getMessage()]];
        }
    }

    private function eventsCheck(Request $request): array
    {
        try {
            $tenant = $this->tenantId($request);

            // Scoped to the authenticated tenant: a global count would leak
            // other organizations' event volume. The DLQ has no tenant column,
            // so it is counted through its event's tenant.
            return ['status' => 'healthy', 'details' => [
                'eventCount'  => DB::table('hpbrain_event_store')->where('tenant_id', $tenant)->count(),
                'deadLetters' => DB::table('hpbrain_dead_letter_queue as d')
                    ->join('hpbrain_event_store as e', 'e.id', '=', 'd.event_id')
                    ->where('e.tenant_id', $tenant)
                    ->count(),
            ]];
        } catch (Throwable $e) {
            return ['status' => 'unhealthy', 'details' => ['error' => $e->getMessage()]];
        }
    }

    /**
     * A real connectivity probe, not a hardcoded string — this installation
     * genuinely has NEO4J_URI provisioned (confirmed 2026-12-05), so the
     * previous "always not_configured, deferred by ADR-008" response was
     * actively false here. 'not_configured' is still returned, honestly,
     * whenever graph.neo4j.uri really is empty; a 'healthy'/'unhealthy'
     * verdict is only ever reported once a URI is actually there to check.
     */
    private function neo4jCheck(Request $request): array
    {
        $driver = (string) config('graph.driver', 'mysql');
        $writesEnabled = (bool) config('graph.sync.writes_enabled', false);
        $uri = (string) config('graph.neo4j.uri', '');
        $sync = $this->graphSyncBacklog($this->tenantId($request));

        if ($uri === '') {
            return [
                'status'  => 'not_configured',
                'details' => [
                    'reason'        => 'graph.neo4j.uri is not set',
                    'driver'        => $driver,
                    'writesEnabled' => $writesEnabled,
                    'sync'          => $sync,
                ],
            ];
        }

        $start = microtime(true);

        try {
            $client = ClientBuilder::create()
                ->withDriver('neo4j', $uri, Authenticate::basic(
                    (string) config('graph.neo4j.username', ''),
                    (string) config('graph.neo4j.password', ''),
                ))
                ->build();

            $client->run('RETURN 1');

            return [
                'status'  => 'healthy',
                'details' => [
                    'responseTime'   => (int) ((microtime(true) - $start) * 1000),
                    'driver'         => $driver,
                    'activeReadPath' => $driver === 'neo4j' ? 'neo4j' : 'mysql (GraphProjection)',
                    'writesEnabled'  => $writesEnabled,
                    'sync'           => $sync,
                ],
            ];
        } catch (Throwable $e) {
            return [
                'status'  => 'unhealthy',
                'details' => [
                    'error'         => $e->getMessage(),
                    'driver'        => $driver,
                    'writesEnabled' => $writesEnabled,
                    'sync'          => $sync,
                ],
            ];
        }
    }

    /** Backlog visibility for the SQL-to-Neo4j outbox, independent of whether Neo4j itself answers right now. */
    private function graphSyncBacklog(string $tenant): array
    {
        try {
            $counts = DB::table('hpbrain_kg_graph_outbox')
                ->where('tenant_id', $tenant)
                ->selectRaw('status, count(*) as c')
                ->groupBy('status')
                ->pluck('c', 'status');

            return [
                'pending' => (int) ($counts['PENDING'] ?? 0),
                'sending' => (int) ($counts['SENDING'] ?? 0),
                'sent'    => (int) ($counts['SENT'] ?? 0),
                'failed'  => (int) ($counts['FAILED'] ?? 0),
            ];
        } catch (Throwable $e) {
            return ['error' => 'hpbrain_kg_graph_outbox unavailable: '.$e->getMessage()];
        }
    }

    private function systemCheck(): array
    {
        return ['status' => 'healthy', 'details' => [
            'memory' => [
                'heapUsed'  => (int) (memory_get_usage(true) / 1048576),
                'heapTotal' => (int) (memory_get_peak_usage(true) / 1048576),
                'unit'      => 'MB',
            ],
            'php' => PHP_VERSION,
        ]];
    }
}
