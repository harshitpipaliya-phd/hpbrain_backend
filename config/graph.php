<?php

declare(strict_types=1);

/**
 * Which GraphQueryPort implementation answers graph reads, and the connection
 * settings the Neo4j adapter would need if it were ever selected.
 *
 * ADR-008 defers Neo4j out of v1: MySQL (GraphProjection) is the sole store,
 * and that is this file's default. The 'neo4j' driver names
 * App\Domain\Graph\Neo4jGraphAdapter, which exists and is unit-testable
 * (mocked client) but is never selected by this default.
 *
 * CORRECTED (2026-12-09): this comment previously claimed "nothing in this
 * installation's .env provisions real Neo4j credentials" — false for this
 * environment. NEO4J_URI/USERNAME/PASSWORD/DATABASE are all set, pointed at
 * dev.triz.co.in:7687 — the same host/port G2G's own backend (hp_erp) syncs
 * to; K-12 runs on a fully separate instance at port 7688. Flipping
 * GRAPH_DRIVER to 'neo4j' today would therefore connect successfully, not
 * fail closed — what actually keeps this installation on MySQL by default
 * is this file's own default value, plus the `sync.writes_enabled`
 * double-gate below (GraphDrain never constructs a Neo4jWriter unless BOTH
 * `driver` and `writes_enabled` are explicitly set), not an absence of
 * credentials.
 */
return [

    'driver' => env('GRAPH_DRIVER', 'mysql'),

    'neo4j' => [
        'uri'      => env('NEO4J_URI'),
        'username' => env('NEO4J_USERNAME'),
        'password' => env('NEO4J_PASSWORD'),
        'database' => env('NEO4J_DATABASE', 'neo4j'),
    ],

    'neo4j_g2g' => [
        'uri'      => env('NEO4J_G2G_URI'),
        'username' => env('NEO4J_G2G_USERNAME'),
        'password' => env('NEO4J_G2G_PASSWORD'),
        'database' => env('NEO4J_G2G_DATABASE', 'neo4j'),
    ],

    'neo4j_k12' => [
        'uri'      => env('NEO4J_K12_URI'),
        'http_uri' => env('NEO4J_K12_HTTP_URI'),
        'username' => env('NEO4J_K12_USERNAME'),
        'password' => env('NEO4J_K12_PASSWORD'),
        'database' => env('NEO4J_K12_DATABASE', 'neo4j'),
    ],

    /**
     * Phase 1 KG/CG — the SQL-to-Neo4j outbox. A SECOND gate on top of
     * `driver` above, deliberately: `driver=neo4j` alone only changes which
     * implementation answers a READ (IntelligenceServiceProvider's bind()).
     * `writes_enabled` must ALSO be true before GraphDrain ever constructs a
     * Neo4jWriter and attempts a MERGE — so a future "let's try reading from
     * Neo4j" cannot accidentally start writing to it as a side effect, and
     * the write path has one flag of its own to revert without touching the
     * read path.
     */
    'sync' => [
        // The outbox itself (hpbrain_kg_graph_outbox fills) is MySQL-only and
        // always safe; this flag exists for completeness/ops control, not
        // because turning it off is expected in normal operation.
        'outbox_enabled' => env('GRAPH_OUTBOX_ENABLED', true),

        // False by default. GraphDrain no-ops entirely unless this AND
        // driver=neo4j are both true — see GraphDrain's own docblock.
        'writes_enabled' => env('GRAPH_NEO4J_WRITES_ENABLED', false),

        'drain_limit' => env('GRAPH_DRAIN_LIMIT', 750),

        'reconcile_enabled' => env('GRAPH_RECONCILE_ENABLED', true),
    ],

];
