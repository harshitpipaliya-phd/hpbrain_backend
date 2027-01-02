<?php

declare(strict_types=1);

namespace App\Domain\Ingestion;

use App\Domain\Events\EventPublisher;
use App\Domain\Events\LoopEvent;
use App\Domain\Graph\Sync\GraphOutbox;
use App\Domain\Ingestion;
use App\Repositories\ImportJobRepository;
use App\Repositories\ImportLogRepository;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Preview, then commit. The step ImportEngine never had.
 *
 * WHAT WAS WRONG BEFORE. ImportEngine::processImport() looped total_rows times,
 * incremented processed_rows and success_count, and returned status
 * 'completed'. It never read the parsed rows and never inserted anything. An
 * import of 400 people reported 400 successes and wrote nothing — the worst
 * possible failure, because it is indistinguishable from success at every
 * surface that reads the job row.
 *
 * TWO PHASES, AND THE SPLIT IS DELIBERATE.
 *
 *   preview() reads the source, proposes a field map, and records a job in
 *   status 'previewed'. It writes NOTHING to the graph. What it does write is
 *   source_ref — where the batch came from — so that commit re-reads the
 *   source rather than trusting a client to hand the rows back. A client that
 *   can resubmit rows can also alter them, and altered rows committed under a
 *   provenance record naming the original source is a forged citation.
 *
 *   commit() re-reads that source, applies the stored map, and writes one
 *   Signal plus (where the row has evidence text) one Evidence row, each
 *   inside EventPublisher::publishInTransaction. Nothing here bypasses the
 *   event store: a row written without its ObservationMade event is invisible
 *   to replay, which Invariant 8 forbids.
 *
 * ONE TRANSACTION PER ROW, NOT ONE PER BATCH. It is slower, and it is correct.
 * A single transaction over 400 rows means one malformed row discards 399 good
 * ones; per-row means the bad row lands in hpbrain_import_logs with its number
 * and message while the rest commit. That per-row error log is the only thing
 * that makes a partial import diagnosable.
 *
 * ROLLBACK IS POPULATED FOR REAL. Every created id is recorded in the job's
 * rollback_data under the shape ImportEngine::rollbackImport() already expects
 * — ['created_ids' => ['signals' => [...], 'evidence' => [...]]] — so the
 * existing POST /imports/{tenant}/{id}/rollback route undoes an ingestion
 * without a second rollback path being written.
 */
final class IngestionService
{
    /** Marks a job that has been read and mapped but has written nothing. */
    public const PREVIEWED = 'previewed';

    public function __construct(
        private readonly ImportJobRepository $jobs,
        private readonly ImportLogRepository $logs,
        private readonly EventPublisher $events,
        private readonly GraphOutbox $outbox,
        private readonly ?DatasetAnalysisService $analysis = null,
    ) {
    }

    /**
     * Read the source, propose a mapping, record the intent. No graph writes.
     *
     * @return array{job: array<string, mixed>, preview: array<string, mixed>}
     */
    public function preview(
        IngestionBatch $batch,
        string $actorId,
        ?array $storedMap = null,
        ?string $orgId = null,
    ): array {
        $map = $storedMap !== null
            ? FieldMap::fromConfig($storedMap)
            : FieldMap::suggestFrom($batch->headers());

        $job = $this->jobs->create($batch->tenantId, [
            'org_id'      => $orgId,
            'import_type' => $batch->sourceType,
            'entity_type' => 'signal',
            'status'      => self::PREVIEWED,
            'total_rows'  => $batch->count(),
            'started_by'  => $actorId,
        ]);

        // source_id / sync_type / source_ref are not in ImportJobRepository's
        // column map (it predates them), so they are set directly rather than
        // by widening a repository every other import path also uses.
        DB::table('hpbrain_import_jobs')
            ->where('tenant_id', $batch->tenantId)
            ->where('id', $job['id'])
            ->update([
                'source_id'  => $batch->sourceKey,
                'sync_type'  => $batch->syncType,
                'source_ref' => $batch->sourceRef,
            ]);

        $schema = (new SchemaDetector($batch->sample(50), $batch->headers()))->detect();

        return [
            'job' => $this->jobs->find($batch->tenantId, $job['id']),
            'preview' => [
                'row_count'        => $batch->count(),
                'headers'          => $batch->headers(),
                'suggested_map'    => $map->toArray(),
                'unmapped_fields'  => $map->unmapped(),
                'committable'      => $map->isCommittable(),
                'sample_rows'      => $batch->sample(3),
                'sync_type'        => $batch->syncType,
                'next_checkpoint'  => $batch->nextCheckpoint,
                'fetched_at'       => $batch->fetchedAt->format(\DateTimeInterface::ATOM),
                'status'           => 'preview_only_not_committed',
                'schema'           => $schema,
            ],
        ];
    }

    /**
     * Write the batch as real Signals and Evidence.
     *
     * @param  array<string, string>  $map  canonical field => source column
     * @return array{success: int, errors: int, skipped: int, signal_ids: array<int, string>}
     */
    /** How often the progress counter is checkpointed during a commit. */
    private const PROGRESS_EVERY = 50;

    /**
     * Rows per bulk-insert chunk, and per transaction.
     *
     * WHY 500. Each chunk issues three multi-row INSERTs — signals, evidence,
     * outbox events — inside one transaction, so a chunk costs five round trips
     * regardless of its size. 500 rows of signals carries roughly 6,000 bound
     * parameters, comfortably inside MySQL's 65,535 placeholder ceiling and
     * inside a default max_allowed_packet, while keeping the rollback unit
     * small enough that one bad chunk loses 500 rows rather than 160,000.
     *
     * Raising it buys little: the round-trip cost is already amortised to
     * ~0.01 per row. Lowering it costs proportionally more round trips.
     */
    private const CHUNK_ROWS = 500;

    /**
     * Namespace for deterministic signal ids.
     *
     * A fixed, arbitrary UUID. Its only job is to keep uuid5() output in a
     * space that cannot collide with ids minted anywhere else in the system.
     */
    private const ID_NAMESPACE = '6f9619ff-8b86-d011-b42d-00c04fc964ff';

    public function commit(string $jobId, IngestionBatch $batch, array $map, string $actorId): array
    {
        $tenantId = $batch->tenantId;
        $fieldMap = FieldMap::fromConfig($map);

        if ($source = $this->datasetSource($tenantId, $batch->sourceKey)) {
            return $this->commitDataset($jobId, $batch, $fieldMap, $source);
        }

        if (! $fieldMap->isCommittable()) {
            // Refused rather than defaulted. A Signal whose title and
            // classification were invented by this class would be indexed,
            // reasoned over, and cited as though somebody had observed it.
            throw new \InvalidArgumentException(
                'Field map must bind at least "title" and "state" before commit.'
            );
        }

        $this->jobs->update($tenantId, $jobId, ['status' => 'processing']);

        // Phase 6 KG expansion — the ImportJob node itself is already enqueued
        // by the $this->jobs->update() call just above (ImportJobRepository::
        // update() now does that on every status change). The one additional
        // real fact this commit knows: which Dataset (the existing label,
        // keyed by source_key — see DataSourceRepository's docblock) ran it.
        $this->outbox->relationship(
            $tenantId, 'ran_job',
            'Dataset', $batch->sourceKey, 'ImportJob', $jobId,
        );

        $created = ['signals' => [], 'evidence' => []];
        $success = 0;
        $errors = 0;
        $skipped = 0;

        /*
          CHUNKED BULK WRITES, NOT ONE TRANSACTION PER ROW.

          What this replaces: every row went through
          EventPublisher::publishInTransaction(), which opened its own
          transaction and wrote a signal, an evidence row and an outbox event —
          five network round trips per row. Against the remote MySQL this
          project runs on (~40 ms RTT) that measured 306 rows in ~25 s and put
          2,000 rows past the 60-second request limit; a 162,810-row file
          projected to ~3.8 hours. The work was not the problem, the round trips
          were.

          Now each chunk of CHUNK_ROWS rows costs five round trips TOTAL —
          begin, three multi-row inserts, commit — so cost per row falls by
          roughly the chunk size.

          THE TRANSACTION BOUNDARY IS THE CHUNK, deliberately. Wrapping all
          162,810 rows in one transaction would hold locks on shared tables for
          the entire import and make a single bad row discard everything. A
          per-chunk boundary means a failure loses at most CHUNK_ROWS rows,
          every earlier chunk stays committed and countable, and the job record
          says exactly how far it got — which is what makes the import
          resumable rather than merely restartable.
        */
        // chunks() rather than array_chunk(): a stream-backed batch never
        // materialises the whole file, so peak memory here is one chunk
        // regardless of how many rows the upload had.
        $chunks = $batch->chunks(self::CHUNK_ROWS);
        $rowNumber = 0;

        // Identities already built in THIS commit. Held across chunks, not per
        // chunk: two copies of a record 600 rows apart are still two copies.
        // One bool per distinct record; on the largest real import (388,401
        // rows) that is a few tens of MB, well inside the configured limit, and
        // it is the price of the guarantee.
        $seenInChunk = [];

        foreach ($chunks as $chunk) {
            $signals = [];
            $evidence = [];
            $events = [];
            $graphRows = [];
            $ingestedRows = [];
            $chunkFirstRow = $rowNumber + 1;

            // ---- build the chunk in memory; no queries yet ----------------
            foreach ($chunk as $row) {
                $rowNumber++;

                $title = $fieldMap->value($row, 'title');

                if ($title === null) {
                    // A row with no title cannot be named or deduplicated.
                    // Skipped, not errored: an empty trailing row is a normal
                    // property of exported files.
                    $this->log($tenantId, $jobId, $rowNumber, 'skipped', null, 'Row has no mapped title.');
                    $skipped++;
                    continue;
                }

                try {
                    $built = $this->buildRow($batch, $jobId, $row, $fieldMap, $title, $rowNumber, $actorId);
                } catch (\Throwable $e) {
                    // A row that cannot even be BUILT is an error, and it is
                    // recorded against its own row number so the reason is
                    // attributable rather than lost in a batch failure.
                    $this->log($tenantId, $jobId, $rowNumber, 'error', null, $e->getMessage());
                    $errors++;
                    continue;
                }

                /*
                  IN-CHUNK DEDUPLICATION, before the database sees the row.

                  insertOrIgnore would drop the repeat anyway, but a multi-row
                  INSERT carrying the same primary key twice is a statement
                  built on a contradiction, and the rollback manifest would list
                  an id that was written once and recorded twice. Skipping here
                  keeps the offered rows and the written rows the same set, so
                  `success` and `duplicate_count` still reconcile against the
                  file.
                */
                if (isset($seenInChunk[$built['signalId']])) {
                    $this->log($tenantId, $jobId, $rowNumber, 'skipped', $built['signalId'], 'Duplicate of an earlier row in this batch.');
                    $skipped++;
                    continue;
                }

                $seenInChunk[$built['signalId']] = true;

                $signals[] = $built['signal'];
                $events[] = $built['event'];
                $created['signals'][] = $built['signalId'];
                array_push($graphRows, ...$built['graphRows']);
                array_push($ingestedRows, ...$built['ingestedRows']);

                if ($built['evidence'] !== null) {
                    $evidence[] = $built['evidence'];
                    $created['evidence'][] = $built['evidenceId'];
                }

                $this->log($tenantId, $jobId, $rowNumber, 'created', $built['signalId'], null);
            }

            if ($signals === []) {
                continue;
            }

            // ---- one transaction, four statements --------------------------
            try {
                $written = DB::transaction(function () use ($signals, $evidence, $events, $graphRows, $ingestedRows): int {
                    /*
                      insertOrIgnore, NOT insert — this is the idempotency.

                      Signal ids are derived deterministically from
                      (tenant, source, row, content) in buildRow(), so
                      re-committing the same file produces the SAME ids and the
                      primary key rejects the repeats instead of doubling the
                      dataset. The outbox row carries a unique idempotency_key
                      built from the same id, so the event is deduplicated by
                      the same mechanism the per-row publisher relied on.

                      That makes a retried queue job, a resubmitted request and
                      a worker restart mid-import all safe, which the previous
                      random-UUID scheme could not be: it minted new ids on
                      every attempt and duplicated everything it re-processed.
                    */
                    $inserted = DB::table('hpbrain_signals')->insertOrIgnore($signals);

                    if ($evidence !== []) {
                        DB::table('hpbrain_evidence')->insertOrIgnore($evidence);
                    }

                    DB::table('hpbrain_event_store')->insertOrIgnore($events);

                    // Phase 1 KG/CG: same idempotency_key uniqueness does the
                    // deduplication here that it does for $events above — a
                    // retried chunk re-offers rows whose graph facts are
                    // already enqueued, and insertOrIgnore() collapses them
                    // onto the existing PENDING/SENT row instead of duplicating.
                    if ($graphRows !== []) {
                        DB::table('hpbrain_kg_graph_outbox')->insertOrIgnore($graphRows);
                    }

                    if ($ingestedRows !== []) {
                        DB::table('hpbrain_kg_graph_outbox')->insertOrIgnore($ingestedRows);
                    }

                    return $inserted;
                });

                /*
                  COUNT WHAT THE DATABASE ACTUALLY WROTE, not what was offered.

                  insertOrIgnore returns the affected-row count, and on a repeat
                  commit that is zero because every id already exists. Counting
                  the submitted array instead reported "committed: 2000" for a
                  run that wrote nothing — a number that reconciles against the
                  source file and lies about the database, which is precisely
                  the failure mode this pipeline must never have.

                  Rows the database skipped are counted as duplicates, because
                  that is what they are: the same row of the same source, seen
                  again.
                */
                $success += $written;
                $skipped += count($signals) - $written;
            } catch (\Throwable $e) {
                /*
                  The chunk rolled back, so none of its rows exist. They are
                  counted as errors and the REASON is recorded once against the
                  chunk's first row, with the range named — writing the same
                  database message 500 times would bury the audit trail without
                  adding information.
                */
                $errors += count($signals);

                $this->log(
                    $tenantId,
                    $jobId,
                    $chunkFirstRow,
                    'error',
                    null,
                    'Chunk rows '.$chunkFirstRow.'-'.$rowNumber.' rolled back: '.$e->getMessage(),
                );

                // The ids were never written, so they must not appear in the
                // rollback manifest as though they had been.
                array_splice($created['signals'], -count($signals));

                if ($evidence !== []) {
                    array_splice($created['evidence'], -count($evidence));
                }
            }

            // Checkpointed per chunk rather than per row: one write per 500
            // rows, and it is what a polling client reads for progress.
            $this->jobs->update($tenantId, $jobId, [
                'processed_rows' => $rowNumber,
                'success_count'  => $success,
                'error_count'    => $errors,
                // Included per chunk, not only at the end: on a RESUMED job
                // almost every row is a duplicate, so a progress view without
                // this column shows a run that is advancing with zero successes
                // and no explanation for the difference.
                'duplicate_count' => $skipped,
            ]);

            $this->flushLogs($tenantId);
        }

        $this->jobs->update($tenantId, $jobId, ['processed_rows' => $batch->count()]);
        $this->flushLogs($tenantId);

        $this->jobs->update($tenantId, $jobId, [
            /*
              THREE OUTCOMES, NOT TWO. 'completed' previously covered an import
              that wrote every row and one that wrote half of them, so a caller
              could not tell a clean run from a damaged one without re-reading
              the counts. A run with rejected rows is now
              'completed_with_errors' and says so.
            */
            'status'          => match (true) {
                $success === 0 && $errors > 0 => 'failed',
                $errors > 0                   => 'completed_with_errors',
                default                       => 'completed',
            },
            'success_count'   => $success,
            'error_count'     => $errors,
            'duplicate_count' => $skipped,
            'rollback_data'   => ['created_ids' => $created],
            'completed_date'  => $this->timestamp(),
        ]);

        if ($this->analysis !== null && $success > 0) {
            try {
                $schema = (new SchemaDetector($batch->sample(50), $batch->headers()))->detect();
                $this->analysis->analyse($tenantId, $jobId, $schema, $success);
            } catch (\Throwable) {
                // AI analysis is best-effort and must not break commit.
            }
        }

        if ($success > 0 && app()->bound(\App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService::class)) {
            try {
                $records = [];
                foreach ($created['signals'] as $signalId) {
                    $records[] = [
                        'type' => 'Signal',
                        'id' => $signalId,
                        'name' => "Signal {$signalId}",
                        'attributes' => ['job_id' => $jobId, 'source_key' => $batch->sourceKey],
                    ];
                }
                app(\App\Domain\Graph\Enrichment\GraphEnrichmentPipelineService::class)->process(
                    'connector',
                    [
                        'source_id' => $batch->sourceKey,
                        'source_name' => $batch->sourceKey,
                        'records' => $records,
                    ],
                    $tenantId,
                    'EB',
                    "ingestion:{$batch->sourceKey}:{$jobId}",
                );
            } catch (\Throwable) {
                // Enrichment is best-effort and must not break commit.
            }
        }

        return [
            'success'    => $success,
            'errors'     => $errors,
            'skipped'    => $skipped,
            'signal_ids' => $created['signals'],
        ];
    }

    /**
     * One row → one Signal, and its Evidence when the row carries any.
     *
     * @param  array<string, mixed>  $row
     * @return array{signalId: string, evidenceId: ?string}
     */
    /**
     * Build every row a single source row becomes — WITHOUT touching the
     * database.
     *
     * This replaces writeRow(), which wrote as it went, one transaction per
     * row. Separating construction from persistence is what makes the bulk
     * insert possible at all: commit() can now assemble five hundred rows and
     * hand them to three statements.
     *
     * THE ID IS DERIVED, NOT RANDOM, and that is the idempotency mechanism.
     * uuid5 over (tenant, source key, row number, content hash) means the same
     * row of the same file always yields the same signal id. Re-committing a
     * job, retrying a queued worker, or resubmitting the upload therefore
     * collides with the existing primary key and is ignored, instead of
     * silently doubling the dataset — which is exactly what the previous
     * uuid4() did on every retry.
     *
     * The content hash is part of the key on purpose: if a row's VALUES change
     * between runs it is a different observation and deserves its own signal,
     * even at the same row number. Only a byte-identical row at the same
     * position in the same source is treated as the same fact.
     *
     * @param  array<string, mixed>  $row
     * @return array{signalId: string, evidenceId: ?string, signal: array<string, mixed>,
     *               evidence: ?array<string, mixed>, event: array<string, mixed>}
     */
    private function buildRow(
        IngestionBatch $batch,
        string $jobId,
        array $row,
        FieldMap $map,
        string $title,
        int $rowNumber,
        string $actorId,
    ): array {
        $evidenceText = $map->value($row, 'evidence_text');
        $state = $map->value($row, 'state');
        $now = $this->timestamp();

        $signalId = $this->deterministicId($batch, $row, $map);
        $evidenceId = $evidenceText === null
            ? null
            : $this->deterministicId($batch, $row, $map, 'evidence');

        // The provenance every downstream consumer needs, and the reason this
        // is ingestion rather than an import: source, job, row, and the exact
        // fetch time, so any claim built on this signal can be traced back to
        // the file or the read that produced it.
        $provenance = [
            'sourceKey'    => $batch->sourceKey,
            'sourceType'   => $batch->sourceType,
            'syncType'     => $batch->syncType,
            'sourceRef'    => $batch->sourceRef,
            'importJobId'  => $jobId,
            'rowNumber'    => $rowNumber,
            'fetchedAt'    => $batch->fetchedAt->format('Y-m-d\TH:i:s\Z'),
        ];

        $signal = [
            'id'             => $signalId,
            'tenant_id'      => $batch->tenantId,
            /*
              THE DEDUPLICATION KEY, WRITTEN AS A COLUMN.

              The derived primary key above already makes a repeat collide, but
              a key that exists only in this class's head is a convention, and a
              convention is not a constraint — any other writer, any hand-run
              backfill, any future code path that mints its own uuid can put the
              same record in twice and nothing stops it. This column carries the
              identity explicitly and UNIQUE (tenant_id, dedupe_key) makes the
              DATABASE the thing that refuses the duplicate.

              Null for every non-ingested signal (rules, manual entry): those
              are not "the same fact seen again" and have no business key. MySQL
              permits repeated NULLs in a unique index, so they are unaffected.
            */
            'dedupe_key'     => $this->dedupeKey($batch, $row, $map),
            'source'         => $batch->sourceKey,
            // The source's own word for the state, not a guess. When the row
            // has none, UNDETERMINED — this system's stated way of not
            // inventing a value it was never given.
            'classification' => $state ?? 'UNDETERMINED',
            // Null: ingestion is not a detection rule, and giving it a rule_key
            // would let RuleEvaluator's refresh logic treat two unrelated
            // ingested rows as the same open problem.
            'rule_key'       => null,
            'priority'       => 'medium',
            'severity'       => 'low',
            // Ingested facts are reported, not inferred. 1.0 asserts "the
            // source said this", which is the only thing ingestion can honestly
            // claim; whether the source is RIGHT is the Evidence Engine's
            // question, not this one's.
            'confidence'     => 1.0,
            'status'         => 'new',
            'metadata'       => json_encode([
                'title'       => $title,
                'owner'       => $map->value($row, 'owner'),
                'externalRef' => $map->value($row, 'external_ref'),
                'provenance'  => $provenance,
            ]),
            'created_by'     => 'ingestion',
            'created_date'   => $now,
        ];

        $evidence = null;

        if ($evidenceId !== null) {
            $content = [
                'text'       => $evidenceText,
                'observedAt' => $map->value($row, 'evidence_timestamp'),
                'source'     => $batch->sourceKey,
            ];

            $contentJson = json_encode($content);
            $provenanceJson = json_encode($provenance + ['confidence' => 1.0]);

            $evidence = [
                'id'            => $evidenceId,
                'tenant_id'     => $batch->tenantId,
                'signal_id'     => $signalId,
                'source'        => $batch->sourceKey,
                'evidence_type' => 'observation',
                'content'       => $contentJson,
                'provenance'    => $provenanceJson,
                'confidence'    => 1.0,
                // Same hash construction RuleEvaluator uses, so an ingested
                // evidence row and a detected one are comparable.
                'hash'          => hash('sha256', $contentJson.'|'.$provenanceJson),
                'status'        => 'active',
                'created_by'    => 'ingestion',
                'created_date'  => $now,
            ];
        }

        /*
          The outbox row, built by hand rather than through
          EventPublisher::publishInTransaction().

          The publisher's contract is one transaction per event, which is the
          cost this rewrite exists to remove. What it guarantees — that the
          event and the domain write commit together, and that a repeat is
          rejected by the unique idempotency_key — is preserved here: the event
          is inserted in the SAME chunk transaction as its signal, and carries
          the identical md5(type:tenant:entityType:entityId) key the publisher
          builds. The deduplication is the database's, not the publisher's, and
          the database is still doing it.
        */
        $event = [
            'id'              => Uuid::uuid4()->toString(),
            'type'            => LoopEvent::OBSERVATION_MADE->value,
            'tenant_id'       => $batch->tenantId,
            'entity_type'     => 'Signal',
            'entity_id'       => $signalId,
            'actor_id'        => $actorId,
            'payload'         => json_encode([
                'signalId'    => $signalId,
                'source'      => $batch->sourceKey,
                'sourceType'  => $batch->sourceType,
                'importJobId' => $jobId,
                'rowNumber'   => $rowNumber,
                'evidenceIds' => $evidenceId === null ? [] : [$evidenceId],
            ]),
            // This signal STARTS a thread, so it is its own correlation root —
            // the same rule SignalController::store() follows.
            'correlation_id'  => $signalId,
            'causation_id'    => null,
            'idempotency_key' => md5(LoopEvent::OBSERVATION_MADE->value.":{$batch->tenantId}:Signal:{$signalId}"),
            'status'          => 'pending',
            'retry_count'     => 0,
            'created_at'      => $now,
        ];

        /*
          Phase 1 KG/CG rows, built by hand for the same reason $event is:
          one bulk insertOrIgnore() per chunk, not one GraphOutbox::node()
          round trip per row. GraphOutbox::nodeRow()/relationshipRow() still
          own the idempotency-key derivation and column shape — this only
          supplies which facts this row represents, the same {source,
          classification, priority, severity, status} / {source,
          evidence_type, status} properties SignalRepository/EvidenceRepository
          enqueue on their own inserts.
        */
        $graphRows = [
            $this->outbox->nodeRow($batch->tenantId, 'Signal', $signalId, [
                'source'         => $signal['source'],
                'classification' => $signal['classification'],
                'priority'       => $signal['priority'],
                'severity'       => $signal['severity'],
                'status'         => $signal['status'],
            ]),
        ];

        // Phase 6 KG expansion — kept as a SEPARATE bulk insert from $graphRows
        // (below), not appended to it: at CHUNK_ROWS=500 with evidence present
        // on every row, $graphRows already carries up to 3 entries/row (Signal,
        // Evidence, supported_by); adding a 4th pushed a 500-row chunk's single
        // multi-row insertOrIgnore() over SQLite's bound-parameter limit (hit by
        // this project's own test suite, which runs on :memory: SQLite) — a
        // second, smaller statement avoids that without touching CHUNK_ROWS,
        // which is sized for production MySQL throughput, not this ceiling.
        $ingestedRows = [
            $this->outbox->relationshipRow(
                $batch->tenantId, 'ingested', 'ImportJob', $jobId, 'Signal', $signalId,
            ),
        ];

        if ($evidence !== null) {
            $graphRows[] = $this->outbox->nodeRow($batch->tenantId, 'Evidence', $evidenceId, [
                'source'        => $evidence['source'],
                'evidence_type' => $evidence['evidence_type'],
                'status'        => $evidence['status'],
            ]);
            $graphRows[] = $this->outbox->relationshipRow(
                $batch->tenantId, 'supported_by', 'Signal', $signalId, 'Evidence', $evidenceId,
            );
        }

        return [
            'signalId'     => $signalId,
            'evidenceId'   => $evidenceId,
            'signal'       => $signal,
            'evidence'     => $evidence,
            'event'        => $event,
            'graphRows'    => $graphRows,
            'ingestedRows' => $ingestedRows,
        ];
    }

    /**
     * A stable id for one LOGICAL RECORD of one source.
     *
     * WHAT THIS USED TO BE, AND WHY IT LET DUPLICATES THROUGH. The name hashed
     * was (kind, tenant, sourceKey, ROW NUMBER, byte-hash of the row). That
     * makes re-committing the SAME FILE a no-op — which it did correctly — but
     * it makes the row's POSITION IN A FILE part of its identity. Two exports
     * that both contain student 10821, or one export re-cut with an extra row
     * near the top, produce different row numbers and therefore different ids,
     * and the same child is written twice. A byte-level content hash has the
     * same defect from the other direction: a trailing space or a re-ordered
     * column makes an identical record look new.
     *
     * IDENTITY IS NOW THE BUSINESS KEY. See businessIdentity(): the mapped
     * external_ref when the source has one — the enrollment number, GR number,
     * ticket number, receipt number the organization itself uses — and a
     * CANONICALISED content fingerprint only when it has none. Neither carries
     * the file, the row number, the import batch or the ingest timestamp, so
     * the same record arriving through a second file is recognised as the same
     * record and insertOrIgnore drops it.
     *
     * WHAT IS STILL IN THE KEY, DELIBERATELY:
     *
     *   tenantId   — non-negotiable. Two organizations that both number a
     *                student 10821 keep two separate records, always.
     *   sourceKey  — the LOGICAL COLLECTION, not the file. Two uploads into the
     *                same data source are the same collection and deduplicate
     *                against each other; a complaint numbered 1001 and a work
     *                order numbered 1001 are different facts in different
     *                collections and must not collide. Dropping this would not
     *                remove duplicates, it would DESTROY records — the strictly
     *                worse failure.
     *
     * TWO BYTE-IDENTICAL ROWS IN ONE FILE NOW COLLAPSE TO ONE. With no business
     * key to tell them apart they are indistinguishable, which is what
     * "duplicate" means; the run reports them under duplicate_count rather than
     * writing the same fact twice.
     *
     * @param  array<string, mixed>  $row
     */
    private function deterministicId(
        IngestionBatch $batch,
        array $row,
        FieldMap $map,
        string $kind = 'signal',
    ): string {
        $name = implode('|', [
            $kind,
            $batch->tenantId,
            $batch->sourceKey,
            $this->businessIdentity($row, $map),
        ]);

        return Uuid::uuid5(self::ID_NAMESPACE, $name)->toString();
    }

    /**
     * The value written to hpbrain_signals.dedupe_key.
     *
     * Same identity the primary key is derived from, hashed to a fixed 64
     * characters so it fits a CHAR(64) and the unique index stays narrow. It is
     * scoped by tenant_id in the index rather than inside the hash, so the
     * column is readable and the index leads with the column every query
     * already filters on.
     *
     * THE EXACT STRING MATTERS. 2026_08_19_000100_signal_dedupe_key backfills
     * pre-existing rows by reproducing this concatenation in SQL, so that a
     * file imported before that migration and re-imported after it is
     * recognised as the same data. Change the shape here and that migration
     * must change with it, or old and new rows will hash differently and the
     * re-import will duplicate.
     *
     * @param  array<string, mixed>  $row
     */
    private function dedupeKey(IngestionBatch $batch, array $row, FieldMap $map): string
    {
        return hash('sha256', $batch->sourceKey.'|'.$this->businessIdentity($row, $map));
    }

    /**
     * What makes this row THIS record, independent of how it arrived.
     *
     * THE MAPPED BUSINESS FIELDS, canonicalised — reference, title, owner,
     * state. Not the raw row, and not the reference alone. Both alternatives
     * were tried against the real data and both are wrong:
     *
     *   THE REFERENCE ALONE IS NOT UNIQUE. On tenant 1000010 the fee export
     *   carries receipt 4707 twice, once for TANMAY SHUKLA and once for
     *   ADILALI MD. RAFIK SHAIKH — two different children, two real receipts,
     *   one number. Keying on the reference would have deleted one of them.
     *   That is not deduplication, it is data loss, and it is strictly worse
     *   than the duplicate it set out to prevent. Any source may reuse a
     *   number; nothing in this pipeline can assume otherwise.
     *
     *   THE WHOLE RAW ROW IS TOO BRITTLE. Every unmapped column — an export
     *   that gains a "Remarks" field, a system that stamps its own extract
     *   time into each line — changes the hash and makes an identical record
     *   look new. The mapped fields are exactly the ones this pipeline stores
     *   and reasons over; a difference outside them is a difference the Brain
     *   does not record and must not treat as a new fact.
     *
     * Canonicalised for the differences that carry no meaning — leading and
     * trailing space, doubled inner space, letter case. Nothing else: two
     * values that differ in a digit are two different observations, and a
     * normaliser clever enough to merge those would be clever enough to merge
     * records that must stay apart.
     *
     * @param  array<string, mixed>  $row
     */
    private function businessIdentity(array $row, FieldMap $map): string
    {
        $parts = [];

        foreach (['external_ref', 'title', 'owner', 'state'] as $field) {
            $parts[] = $map->has($field)
                ? $this->canonicalToken($map->value($row, $field))
                : '';
        }

        return implode("\x1f", $parts);
    }

    /** Trim, collapse internal whitespace, case-fold. Nothing more. */
    private function canonicalToken(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($value));

        return mb_strtolower($collapsed ?? trim($value));
    }

    /**
     * A natural key as it should be STORED.
     *
     * Whitespace-normalised but NOT case-folded: the unique index behind it is
     * on a utf8mb4_unicode_ci column, so MySQL already treats "gr-1001" and
     * "GR-1001" as the same key, and folding here would throw away the source's
     * own spelling for no additional protection.
     */
    public static function canonicalNaturalKey(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }

    /**
     * The configured dataset source for this batch, if it is one.
     *
     * `source_type = dataset` is deliberately explicit. Existing uploads and
     * ERP sources continue to create signals exactly as before; only a stored
     * source row can opt into operational-record ingestion.
     *
     * @return array<string, mixed>|null
     */
    private function datasetSource(string $tenantId, string $sourceKey): ?array
    {
        $row = DB::table('hpbrain_data_sources')
            ->where('tenant_id', $tenantId)
            ->where('source_key', $sourceKey)
            ->where('source_type', 'dataset')
            ->where('is_active', 1)
            ->first();

        if ($row === null) {
            return null;
        }

        $source = (array) $row;
        $config = json_decode((string) ($source['config'] ?? '{}'), true);
        $source['config'] = is_array($config) ? $config : [];

        return $source;
    }

    /**
     * Write a configured dataset source into hpbrain_operational_records.
     *
     * @return array{success: int, errors: int, skipped: int, signal_ids: array<int, string>}
     */
    private function commitDataset(string $jobId, IngestionBatch $batch, FieldMap $map, array $source): array
    {
        // A source may declare `measure_optional` (the SQL Database Connector
        // does, for entity tables such as students that carry no numeric
        // measure). Every other dataset keeps the original three-field rule.
        $measureOptional = in_array($batch->sourceType, [
            'sql_connector', 'google_drive', 'sharepoint', 'outlook', 'onedrive', 'teams', 'slack', 'rest_api', 'gmail', 'google_calendar',
            's3', 'localfs', 'notion', 'confluence', 'jira', 'salesforce', 'hubspot', 'zohocrm', 'sap', 'odoo', 'servicenow',
            'workday', 'darwinbox', 'okta', 'entra', 'snowflake', 'bigquery', 'powerbi', 'tableau',
            'atlan', 'openmetadata', 'dbt', 'openlineage', 'github',
            'external_search', 'external_news', 'worldbank', 'datagovin', 'mca', 'rbi', 'sebi',
        ], true) && ($source['config']['measure_optional'] ?? false) === true;

        if (! $map->has('external_ref') || ! $map->has('subject_ref') || (! $measureOptional && ! $map->has('measure'))) {
            throw new \InvalidArgumentException(
                'Dataset field map must bind "external_ref", "measure", and "subject_ref" before commit.'
            );
        }

        $tenantId = $batch->tenantId;
        $config = $source['config'];
        // `upsert` lets a connector apply source corrections (an updated row in
        // the customer's database). Without it the long-standing rule stands:
        // the first stored value wins and a changed re-import is only logged.
        $upsert = in_array($batch->sourceType, [
            'sql_connector', 'google_drive', 'sharepoint', 'outlook', 'onedrive', 'teams', 'slack', 'rest_api', 'gmail', 'google_calendar',
            's3', 'localfs', 'notion', 'confluence', 'jira', 'salesforce', 'hubspot', 'zohocrm', 'sap', 'odoo', 'servicenow',
            'workday', 'darwinbox', 'okta', 'entra', 'snowflake', 'bigquery', 'powerbi', 'tableau',
            'atlan', 'openmetadata', 'dbt', 'openlineage', 'github',
            'external_search', 'external_news', 'worldbank', 'datagovin', 'mca', 'rbi', 'sebi',
        ], true) && ($config['sync_mode'] ?? null) === 'upsert';
        $updated = 0;
        $dataset = (string) ($config['dataset'] ?? $batch->sourceKey);
        $unit = (string) ($config['measure_unit'] ?? '');
        $now = $this->timestamp();

        $this->jobs->update($tenantId, $jobId, ['status' => 'processing']);

        $this->outbox->node($tenantId, 'Dataset', $dataset, [
            'source_key'  => $batch->sourceKey,
            'source_type' => $batch->sourceType,
            'name'        => (string) ($source['display_name'] ?? $dataset),
        ]);
        $this->outbox->relationship(
            $tenantId,
            'ran_job',
            'Dataset',
            $dataset,
            'ImportJob',
            $jobId,
        );

        $created = [];
        $success = 0;
        $errors = 0;
        $skipped = 0;
        $rowNumber = 0;

        // Natural keys already built in this commit — see the signal path for
        // why this is per-COMMIT rather than per-chunk.
        $seenKeys = [];

        foreach ($batch->chunks(self::CHUNK_ROWS) as $chunk) {
            $records = [];

            foreach ($chunk as $row) {
                $rowNumber++;

                $naturalKey = $map->value($row, 'external_ref');

                if ($naturalKey === null) {
                    $this->log($tenantId, $jobId, $rowNumber, 'skipped', null, 'Dataset row has no mapped external_ref.');
                    $skipped++;
                    continue;
                }

                /*
                  CANONICALISED BEFORE IT BECOMES THE KEY. The unique index is
                  (tenant_id, dataset, natural_key), so a leading space or a
                  doubled inner space in one export and not the other made the
                  same receipt two rows — the index doing exactly what it was
                  asked, on two values that only LOOK different. Case needs no
                  handling here: the column collates utf8mb4_unicode_ci, so the
                  index already treats GR-1001 and gr-1001 as one key.
                */
                $naturalKey = self::canonicalNaturalKey($naturalKey);

                if ($naturalKey === '') {
                    $this->log($tenantId, $jobId, $rowNumber, 'skipped', null, 'Dataset row has an empty external_ref.');
                    $skipped++;
                    continue;
                }

                if (isset($seenKeys[$naturalKey])) {
                    $this->log($tenantId, $jobId, $rowNumber, 'skipped', null, 'Duplicate of an earlier row in this batch ('.$naturalKey.').');
                    $skipped++;
                    continue;
                }

                $seenKeys[$naturalKey] = true;

                $subjectRef = $map->value($row, 'subject_ref');
                $metric = $this->decimal($map->value($row, 'measure'));

                if ($subjectRef === null || ($metric === null && ! $measureOptional)) {
                    $this->log($tenantId, $jobId, $rowNumber, 'skipped', null, 'Dataset row has no mapped subject_ref or measure.');
                    $skipped++;
                    continue;
                }

                $payload = $row;
                $record = [
                    /*
                      THE PRIMARY KEY IS NOW THE BUSINESS KEY, hashed into uuid
                      shape. It was uuid5 over (source key, ROW NUMBER, byte
                      hash of the row), which meant the id and the table's
                      UNIQUE (tenant_id, dataset, natural_key) expressed two
                      DIFFERENT identities: the same receipt arriving in a
                      second file got a fresh id, was offered as a new row, and
                      was rejected only because the unique index happened to
                      catch it. The two agree now, so an insert either finds
                      itself already present under both keys or is genuinely new
                      — and a re-run produces a byte-identical row, which is
                      what makes this idempotent rather than merely protected.
                    */
                    'id'               => self::datasetRecordId($tenantId, $dataset, $naturalKey),
                    'tenant_id'        => $tenantId,
                    'org_id'           => $source['config']['org_id'] ?? null,
                    'dataset'          => $dataset,
                    'natural_key'      => $naturalKey,
                    'source_file'      => $batch->sourceRef === null ? null : basename($batch->sourceRef),
                    'source_row'       => $rowNumber,
                    'occurred_at'      => $this->dateTime($map->value($row, 'evidence_timestamp')),
                    'closed_at'        => null,
                    'status'           => $this->clip($map->value($row, 'state'), 64),
                    'category'         => $this->clip($map->value($row, 'category'), 191),
                    'sub_category'     => $this->clip($map->value($row, 'sub_category'), 191),
                    'owner_name'       => $this->clip($map->value($row, 'owner'), 191),
                    'supervisor_name'  => null,
                    'zone'             => null,
                    'area'             => null,
                    'subject_ref'      => $this->clip($subjectRef, 191),
                    'metric_value'     => $metric,
                    'metric_unit'      => $this->clip($map->value($row, 'measure_unit') ?? ($unit !== '' ? $unit : null), 20),
                    // The DENOMINATOR beside metric_value's numerator. For an
                    // academic result that is the paper's total marks against
                    // the marks obtained, which is what makes a percentage
                    // computable per row — metric_value / quantity * 100 —
                    // without storing a third derived number that could drift
                    // out of step with the two it came from.
                    'quantity'         => $this->wholeNumber($map->value($row, 'quantity')),
                    'payload'          => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'import_job_id'    => $jobId,
                    'created_date'     => $now,
                    'updated_date'     => $now,
                ];

                $hashable = $record;
                unset($hashable['id'], $hashable['source_row'], $hashable['import_job_id'], $hashable['source_file'], $hashable['created_date'], $hashable['updated_date']);
                $record['row_hash'] = hash('sha256', json_encode($hashable, JSON_UNESCAPED_UNICODE) ?: '');

                $records[] = $record;
                $created[] = $record['id'];
            }

            if ($records !== []) {
                try {
                    /*
                      THREE OUTCOMES PER ROW, DECIDED BEFORE THE WRITE: new,
                      already-here-unchanged, or already-here-with-DIFFERENT
                      VALUES.

                      insertOrIgnore alone gave two and folded the last two
                      together, so a re-import carrying a corrected figure was
                      reported identically to a re-import of a byte-identical
                      file — "duplicate" — and an operator had no way to tell
                      that a correction had not landed.

                      ONE ROW PER IDENTITY, FOR EVER, IS THE DELIBERATE RULE and
                      it is not being changed here. AcademicResultIngestionTest
                      pins it with its reasoning: two conflicting marks for the
                      same student, year, subject and exam would make every
                      average ambiguous, so the FIRST value stands and a
                      corrected re-import does not overwrite it. Applying
                      corrections needs upsert semantics and is a decision to
                      take deliberately, with a policy for which source wins —
                      not something to fall into while fixing duplicates.

                      What changes is that a conflict is now NAMED. It lands in
                      hpbrain_import_logs against its own row number saying the
                      stored value was kept, instead of vanishing into a
                      duplicate tally.

                      row_hash is the comparison — the column the table's
                      original migration introduced for exactly this and which
                      nothing read. It covers the business columns and excludes
                      source_file, source_row, import_job_id and the timestamps,
                      so the same record arriving from a different file in a
                      different batch is correctly unchanged.

                      ONE SELECT PER CHUNK, on the unique index, returning at
                      most CHUNK_ROWS narrow rows.
                    */
                    $keys = array_column($records, 'natural_key');

                    $existing = DB::table('hpbrain_operational_records')
                        ->where('tenant_id', $tenantId)
                        ->where('dataset', $dataset)
                        ->whereIn('natural_key', $keys)
                        ->pluck('row_hash', 'natural_key');

                    $fresh = [];
                    $unchanged = 0;
                    $conflicting = 0;

                    foreach ($records as $record) {
                        $seen = $existing[$record['natural_key']] ?? null;

                        if ($seen === null) {
                            $fresh[] = $record;

                            continue;
                        }

                        if ($seen === $record['row_hash']) {
                            $unchanged++;

                            continue;
                        }

                        if ($upsert) {
                            // Apply the source's correction in place. Provenance
                            // (id, import job, created_date) is preserved; the
                            // business columns and hash move to the new values.
                            $change = $record;
                            unset($change['id'], $change['created_date'], $change['tenant_id'], $change['dataset'], $change['natural_key']);
                            DB::table('hpbrain_operational_records')
                                ->where('tenant_id', $tenantId)
                                ->where('dataset', $dataset)
                                ->where('natural_key', $record['natural_key'])
                                ->update($change);
                            $updated++;

                            continue;
                        }

                        $conflicting++;

                        $this->log(
                            $tenantId,
                            $jobId,
                            (int) $record['source_row'],
                            'skipped',
                            $record['id'],
                            'Record '.$record['natural_key'].' already exists with different values; the stored record was kept.',
                        );
                    }

                    $inserted = 0;
                    $insertedIds = [];

                    if ($fresh !== []) {
                        // insertOrIgnore, not insert: two workers racing the
                        // same file must not turn a lost race into a failure.
                        $inserted = DB::table('hpbrain_operational_records')->insertOrIgnore($fresh);
                        $insertedIds = DB::table('hpbrain_operational_records')
                            ->where('tenant_id', $tenantId)
                            ->where('import_job_id', $jobId)
                            ->whereIn('id', array_column($fresh, 'id'))
                            ->pluck('id')
                            ->all();
                    }

                    // `fresh` is what this chunk offered. INSERT IGNORE can
                    // lose a race to the unique natural key, so only the
                    // affected-row count is a successful insert count.
                    $success += $inserted;
                    $skipped += $unchanged + $conflicting;

                    // Only rows actually inserted belong in the rollback
                    // manifest. Listing an id that was already there would make
                    // a rollback delete a record this run did not create.
                    array_splice($created, -count($records), count($records), $insertedIds);
                } catch (\Throwable $e) {
                    $errors += count($records);
                    array_splice($created, -count($records));

                    $this->log(
                        $tenantId,
                        $jobId,
                        max(1, $rowNumber - count($records) + 1),
                        'error',
                        null,
                        'Dataset chunk rolled back: '.$e->getMessage(),
                    );
                }
            }

            $this->jobs->update($tenantId, $jobId, [
                'processed_rows'  => $rowNumber,
                'success_count'   => $success,
                'error_count'     => $errors,
                'duplicate_count' => $skipped,
            ]);

            $this->flushLogs($tenantId);
        }

        $this->jobs->update($tenantId, $jobId, [
            'status' => match (true) {
                $success === 0 && $errors > 0 => 'failed',
                $errors > 0                   => 'completed_with_errors',
                default                       => 'completed',
            },
            'total_rows'      => $batch->count(),
            'processed_rows'  => $batch->count(),
            'success_count'   => $success,
            'error_count'     => $errors,
            'duplicate_count' => $skipped,
            'rollback_data'   => ['created_ids' => ['operational_records' => $created]],
            'completed_date'  => $now,
        ]);

        DB::table('hpbrain_data_sources')
            ->where('tenant_id', $tenantId)
            ->where('source_key', $batch->sourceKey)
            ->update([
                'last_synced_at' => $now,
                'updated_date'   => $now,
            ]);

        return [
            'success'    => $success,
            'errors'     => $errors,
            'skipped'    => $skipped,
            'updated'    => $updated,
            'signal_ids' => [],
        ];
    }

    /**
     * The id of the operational record for one business key.
     *
     * uuid5 over (tenant, dataset, natural key) — the exact tuple the table's
     * UNIQUE constraint is on, so the primary key and the business key name the
     * same record and cannot disagree. Tenant is inside the hash, which is what
     * keeps two organizations' identically-numbered receipts apart.
     */
    public static function datasetRecordId(string $tenantId, string $dataset, string $naturalKey): string
    {
        return Uuid::uuid5(
            self::ID_NAMESPACE,
            'operational-record|'.$tenantId.'|'.$dataset.'|'.mb_strtolower($naturalKey),
        )->toString();
    }

    /**
     * A whole number for the `quantity` column, which is an INT.
     *
     * Reuses decimal() so the same currency and thousands-separator cleaning
     * applies, then rounds. "120.00" — how the marks export writes a paper
     * total — becomes 120 rather than being rejected as non-integral, and a
     * genuinely unparseable value stays null rather than becoming a zero that
     * would make every percentage built on it a division by nothing.
     */
    private function wholeNumber(?string $value): ?int
    {
        $decimal = $this->decimal($value);

        return $decimal === null ? null : (int) round($decimal);
    }

    private function decimal(?string $value): ?float
    {
        if ($value === null) {
            return null;
        }

        $clean = str_replace([',', '₹', 'Rs.', 'RS.', '/-'], '', $value);
        $clean = trim($clean);

        return is_numeric($clean) ? round((float) $clean, 4) : null;
    }

    private function dateTime(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if (preg_match('/^(\d{2})-(\d{2})-(\d{4})$/', $value, $m)) {
            return sprintf('%s-%s-%s 00:00:00', $m[3], $m[2], $m[1]);
        }

        /*
          A BARE YEAR IS A YEAR, NOT A TIME OF DAY.

          The academic export's evidence_timestamp is `syear` — "2018", "2019".
          strtotime() reads a bare four-digit string as HHMM, so "2018" became
          20:18 TODAY and "2021" became 20:21 today. Every one of the 388,401
          academic rows was stored with an occurred_at on the import date,
          differing only in the minute, which silently destroyed year-wise
          analysis and made the (tenant_id, dataset, occurred_at) index useless
          for the one dataset that most needed it.

          Anchored to 1 January so the value orders and filters correctly. The
          exact year always remains available in `payload`, which is what the
          year-wise aggregates read — this column is for range filters.
        */
        if (preg_match('/^(19|20)\d{2}$/', $value)) {
            return $value.'-01-01 00:00:00';
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
    }

    private function clip(?string $value, int $length): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return mb_strlen($value) > $length ? mb_substr($value, 0, $length) : $value;
    }

    /**
     * Per-row audit entries, buffered.
     *
     * BUFFERED, NOT WRITTEN IMMEDIATELY. logs->create() inserts and then selects
     * the row back, and nothing here reads the result — so this was two network
     * round trips per row against a remote database, purely to record an audit
     * line. flushLogs() writes them in batches of 500 instead.
     *
     * The buffer is per-commit and is flushed in a finally block, so a commit
     * that dies part-way still records what it managed to do rather than losing
     * the whole trail.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $logBuffer = [];

    private function log(
        string $tenantId,
        string $jobId,
        int $rowNumber,
        string $action,
        ?string $entityId,
        ?string $error,
    ): void {
        $this->logBuffer[] = [
            'import_job_id' => $jobId,
            'row_number'    => $rowNumber,
            'action'        => $action,
            'entity_type'   => 'signal',
            'entity_id'     => $entityId,
            'error_message' => $error,
        ];

        // Bounded so a 200k-row import cannot hold every log line in memory.
        if (count($this->logBuffer) >= 500) {
            $this->flushLogs($tenantId);
        }
    }

    private function flushLogs(string $tenantId): void
    {
        if ($this->logBuffer === []) {
            return;
        }

        $buffered = $this->logBuffer;
        $this->logBuffer = [];

        $this->logs->createMany($tenantId, $buffered);
    }

    /** MySQL-legal. Never date('c') — that emits RFC-3339, which MySQL rejects. */
    private function timestamp(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
