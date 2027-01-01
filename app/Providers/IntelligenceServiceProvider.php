<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Graph\Analytics\EloquentRelationshipRecommendationRepository;
use App\Domain\Graph\Analytics\RelationshipRecommendationRepositoryInterface;
use App\Domain\Graph\GraphProjection;
use App\Domain\Graph\GraphQueryPort;
use App\Domain\Graph\Health\EloquentGraphGovernanceRepository;
use App\Domain\Graph\Health\GraphGovernanceRepositoryInterface;
use App\Domain\Graph\Neo4jGraphAdapter;
use App\Domain\Intelligence\OrganizationDataProfiler;
use App\Domain\School\DatasetRegistry;
use App\Domain\SharedContext\ContextAssembler;
use App\Domain\SharedContext\ContextAssemblyContract;
use App\Services\TenantScopedCache;
use Illuminate\Support\ServiceProvider;

/**
 * Binds the memoising services with a one-request lifetime.
 *
 * scoped(), NOT singleton(), and the distinction is the whole reason this provider
 * exists. The profiler memoises its loop-table counts and its column lists per
 * tenant, because both are needed more than once inside a single computation —
 * dataVersion() reads the counts to fingerprint the cache, and profile() reads them
 * again to report the shape of the loop. Against the remote MySQL this was built for,
 * where a bare `SELECT 1` measured close to three seconds, resolving that twice is a
 * cost worth removing.
 *
 * A singleton would hold those memos for the lifetime of a queue worker and keep
 * reporting a pre-import picture of the organization after an import landed — which
 * would defeat the fingerprint the cache is keyed on and make the "intelligence is
 * live" guarantee false in exactly the deployment where it matters most. scoped()
 * discards the instance, and the memos with it, at the end of each request.
 *
 * The analyzers themselves are stateless and are left to the container's default
 * transient resolution; nothing is gained by caching an object with no state.
 *
 * DatasetRegistry IS STATEFUL AND WAS NOT BOUND, which made its memo useless.
 * It answers "which dataset holds this tenant's exam results" by reading
 * hpbrain_data_sources, and memoises the answer — but the container's default is
 * a fresh instance per injection, so StudentController, AcademicRecordRepository
 * and AcademicIntelligenceService each got their own empty memo and each ran the
 * query. Its docblock said the container bound it as a singleton; it did not,
 * until this line. scoped() for the same reason as the profiler: a reconfigured
 * source must be visible on the next request, not after a worker restart.
 *
 * TenantScopedCache holds no memo, but binding it scoped keeps one instance per
 * request rather than one per injection point, which is free and keeps its
 * key-index writes going through a single object.
 */
final class IntelligenceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(OrganizationDataProfiler::class);
        $this->app->scoped(DatasetRegistry::class);
        $this->app->scoped(TenantScopedCache::class);

        // ADR-008's seam, now actually load-bearing: GraphController and
        // GraphExplanationController both type-hint the interface, never the
        // concrete class, so this match() is the ONLY place that decides
        // which implementation answers a graph read — globally, for every
        // tenant at once; there is no per-request or per-tenant override
        // anywhere in this bind(). config('graph.driver') defaults to
        // 'mysql' (config/graph.php) — ADR-008 is not being reopened by this
        // change, Neo4j is selectable, not selected.
        //
        // CORRECTED (2026-12-09): "nothing in this installation's .env
        // provisions it" was false — NEO4J_URI et al. are set (see
        // config/graph.php's own corrected comment). The default stays
        // 'mysql' by explicit configuration, not by absence of credentials.
        //
        // No lifetime decision to make: bind() keeps both implementations on
        // the container's default transient resolution, same as every other
        // stateless analyzer in this provider's docblock above — GraphProjection
        // already was transient, and Neo4jGraphAdapter builds its client
        // lazily on first use, not at resolution time, so resolving it costs
        // nothing even though it is never selected by default.
        $this->app->bind(GraphQueryPort::class, function ($app): GraphQueryPort {
            return match ((string) config('graph.driver', 'mysql')) {
                'neo4j' => $app->make(Neo4jGraphAdapter::class),
                default => $app->make(GraphProjection::class),
            };
        });

        // Shared Context Graph — one implementation today, bound to the
        // interface so callers (SharedContextController, future GraphRag
        // callers) never depend on the concrete class.
        $this->app->bind(ContextAssemblyContract::class, ContextAssembler::class);

        // Self-Evolving KG relationship-ingest (2026-12-22): this interface
        // was never bound anywhere before — Neo4jRecommendationPromoter and
        // GraphAnalyticsController's own (unused) code paths that depend on
        // it could not be container-resolved at all. Stateless, so bind()
        // (transient) is correct, same reasoning as GraphQueryPort above.
        $this->app->bind(RelationshipRecommendationRepositoryInterface::class, EloquentRelationshipRecommendationRepository::class);

        // Epic 6 Graph Health governance — the same never-bound-anywhere gap as
        // RelationshipRecommendationRepositoryInterface above, found 2026-12-25
        // while wiring the Health Monitoring screen: GraphChangeGovernanceService's
        // constructor parameter is nullable (?GraphGovernanceRepositoryInterface
        // $repository = null), so the container silently resolved it to null
        // instead of failing loudly — every request got a fresh, empty in-memory
        // proposal store, so an approve/apply/rollback on a proposal_id from an
        // earlier request always 404'd "not found", even though
        // EloquentGraphGovernanceRepository (real graph_health_proposals/
        // graph_entity_versions/graph_health_audit_logs persistence) was fully
        // written and already covered by its own tests — just never reachable
        // through the container in production. Confirmed live: POST .../health/
        // proposals → 201, then POST .../approve on that same id → 422 "not
        // found", before this binding existed.
        $this->app->bind(GraphGovernanceRepositoryInterface::class, EloquentGraphGovernanceRepository::class);

        // Finding contract — same "bind the composite, resolve each member via
        // the container" pattern used across this program's other products.
        $this->app->bind(\App\Domain\Intelligence\Findings\FindingComposer::class, fn ($app) => new \App\Domain\Intelligence\Findings\FindingComposer([
            $app->make(\App\Domain\Intelligence\Findings\Sources\HypothesisFindingSource::class),
            // B2 — pattern/root-cause/future-risk, reusing PatternDetector/
            // RiskAnalyzer exactly as IntelligenceEngine::forOrganization()
            // already computes them.
            $app->make(\App\Domain\Intelligence\Findings\Sources\PatternFindingSource::class),
            $app->make(\App\Domain\Intelligence\Findings\Sources\OperationalRiskRootCauseFindingSource::class),
            $app->make(\App\Domain\Intelligence\Findings\Sources\OperationalFutureRiskFindingSource::class),
            // The real gap closed 2026-12-31: GapDetector's own output never reached this
            // contract before, despite IntelligenceEngine::forOrganization() already
            // computing it alongside risks/patterns.
            $app->make(\App\Domain\Intelligence\Findings\Sources\OperationalGapFindingSource::class),
            $app->make(\App\Domain\Intelligence\Findings\Sources\OperationalDecisionFindingSource::class),
        ], $app->make(\App\Domain\Undetermined\SufficiencyCheck::class), $app->make(\App\Domain\Intelligence\Findings\FindingClassifier::class)));

        $this->app->scoped(\App\Domain\Graph\Enrichment\GraphEnrichmentEngine::class, function ($app) {
            return new \App\Domain\Graph\Enrichment\GraphEnrichmentEngine(
                quarantineRepository: $app->make(\App\Domain\Graph\Enrichment\QuarantineRepository::class),
                graphLookup: $app->make(\App\Domain\Graph\Enrichment\EnrichmentGraphLookup::class),
                semanticMatcher: $app->make(\App\Domain\Graph\Enrichment\SemanticEntityMatcher::class),
            );
        });

        $this->app->scoped(\Laudis\Neo4j\Contracts\ClientInterface::class, function (): \Laudis\Neo4j\Contracts\ClientInterface {
            $uri = (string) config('graph.neo4j.uri', '');
            if ($uri === '') {
                throw new \App\Domain\Graph\GraphUnavailableException('NEO4J_URI is not configured.');
            }

            return \Laudis\Neo4j\ClientBuilder::create()
                ->withDriver('neo4j', $uri, \Laudis\Neo4j\Authentication\Authenticate::basic(
                    (string) config('graph.neo4j.username', ''),
                    (string) config('graph.neo4j.password', ''),
                ))
                ->build();
        });

        $this->app->scoped(\App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService::class, function ($app) {
            return new \App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService(
                $app->make(\App\Domain\Graph\Enrichment\GraphEnrichmentEngine::class),
                $app->make(\App\Domain\Graph\Enrichment\GraphEnrichmentOutboxAdapter::class),
            );
        });
    }
}
