# Golden Intelligence Proof: FiberValley and Lions School

Status: draft for stakeholder review. Date of trace: 2026-12-07.
Database: `hp_erp_17112026` only. No other database was read.

## 1. Scope and method (what this proof is and is not)

This is a **read-only trace of rows that already exist**. Only `SELECT` queries were run (session set read-only). No signal, evidence, decision or other row was created, no AI provider was called, and no migration was run.

It is **not** a fresh run of the loop from raw operational data. `hpbrain_operational_records` has 0 rows in this database for every tenant, so detection and root cause cannot be re-derived here. See blocker B1.

Tenants traced: FiberValley **1000018**, FiberValley **7**, Lions School **1000010**.

## 2. Expected vs actual

| # | Check | Expected | FV 1000018 | FV 7 | Lions 1000010 |
|---|---|---|---|---|---|
| 1 | Loop rows exist (signals / evidence / cases / recs / decisions / outcomes / learnings) | all stages populated | 31 / 99 / 22 / 13 / 13 / 8 / 8 | 336 / 377 / 10 / 13 / 10 / **0 / 0** | 10,400 / 10,430 / 6 / 6 / 6 / 2 / 2 |
| 2 | Every signal has evidence | 0 signals without evidence | **PASS** (0) | **FAIL** (12 without) | **PASS** (0) |
| 3 | Evidence has provenance and a content hash | 0 missing | **PASS** | **PASS** | **PASS** |
| 4 | Evidence belongs to a signal of the same tenant | 0 orphans, 0 cross-tenant | **PASS** | **PASS** | **PASS** |
| 5 | Decision to recommendation stays inside the tenant | 0 mismatches | **PASS** | **PASS** | **PASS** |
| 6 | Evidence confidence reflects the source | varies with the source | **PASS** (0.70 to 1.00; 21 of 99 at 1.00) | **FAIL** (377 of 377 at 1.00) | **FAIL** (10,430 of 10,430 at 1.00) |
| 7 | Evidence carries an observation time | `observed_date` set | 21 of 99 missing | **377 of 377 missing** | **10,430 of 10,430 missing** |
| 8 | Recommendation traces back through a reasoning step | 0 without | **FAIL** (13 of 13 without; 0 reasoning steps exist) | 1 of 13 without | **PASS** (0 without) |
| 9 | Intervene recommendations bound to an ESO | bound | 8 of 13 unbound | 13 of 13 unbound | 6 of 6 unbound |
| 10 | Signals are detections, not imported rows | rule-based, with an entity | **PASS** (rule_key set, entity set) | **FAIL** (327 of 336 have no entity; 327 are task-status rows, source `"1"`) | **FAIL** (all 10,400 have no entity; `rule_key` NULL; 10,400 created within 26 seconds) |
| 11 | Learning has a domain and a real measured outcome | domain set, measured | `operations`, all 8 outcomes `improved` | none | 1 learning with NULL domain; both outcomes written by a derive command |

## 3. Representative chains (evidence references)

**FiberValley 1000018** (most complete)
- Signal `0bd16c47-962a-d227-9e82-66fce45db2e5`: `workload_concentration`, severity critical, confidence 0.68, 2026-08-28.
- Evidence: `b9c7ccbe-4c0f-d52c-5dd6-e33594780fd3` (aggregate, 0.83), `bc637833-ce24-1c42-475d-49ae3cebe5b9` (roster, 0.85), `bf455e09-9d12-0e29-d253-98c52d235dab` (calculation, 0.79). All hashed, all with provenance.
- Case `7b325438-3d28-8bda-c709-3efcef0c68f4`, status investigating.
- Decision `f739fef2-66f8-31e9-c8b3-4e453b5133f4` (approved, 0.89) to recommendation `440f1171-31f2-b5e7-ac7b-5d0ef34b7cf1` (intervene) to outcome `74b09c71-256e-fdd0-dea6-19d32cab33b6` (improved) to learning `75711a97-369e-e921-6027-a97a288dd162` (`workload-redistribution-improves-load`).
- **Gap:** the recommendation has `reasoning_step_id` NULL, so the chain signal, evidence, reasoning, recommendation is broken at the reasoning link.

**FiberValley 7**
- Signal `291b1063-9cba-4b3e-a58f-43adf9675d7b` (`people_without_department`), evidence `b836e7fd-7ac9-4b3a-af78-be126a670e0d` and `ef9d4304-6b20-487b-9078-f13d282a9693` (confidence 1.0, no observation time), case `06e48297-2f8d-4fd8-b67f-4333061ff20e`.
- Recommendation `81731818-e4e5-5c2d-bc8e-4e001e21f14c` is titled "[demo] Close the field-installation skill gap in zone 8" and is still `proposed`. It has no outcome and no learning, so the loop stops at the decision.

**Lions School**
- Signal `056af305-e794-5948-9ddc-9facb1bc2898`, reasoning step `eb1055fe-92a2-4bc5-89a0-3fac44bf1e60`, case `dfdd02a6-843b-4219-8da6-6edb82e2bdd7`, recommendation `9d5f2b1f-3001-4dcd-a181-09b05a54cbb3` ("Reconcile the fee roll against the academic roll by enrolment number"), decision `53246a07-ebe0-4487-863d-41442e70f02f` (approved), outcome `f33c213f-48a7-4bb5-8757-5e6d294818bb` (partial), learning `3723ad60-6236-5c5d-be98-e575319ece7e`.
- This is the only tenant with a complete signal to reasoning to recommendation chain.
- The outcome and learning layer was written by `lions:derive-intelligence`, not by a measured result. Treat it as illustrative.

## 4. Tenant isolation

- **Data level, verified in this trace:** 0 evidence rows point at a signal of another tenant, and 0 decisions point at a recommendation of another tenant, for all three tenants.
- **API level, verified by the automated suite, not by a live call in this trace:** the tenant comes from the login token and a different `{tenantId}` in the URL returns 403 (`TenantIsolationMatrixTest`). The backend suite reports 1,360 passed and 22 failed. The 22 are `FiberValleyImportTest`, which needs the PHP `zip` extension.

## 5. Inconsistent or missing records found

- FV 7: 327 "signals" are calendar task statuses (`Held` 210, `In Progress` 67, `Planned` 50) with source `"1"` and no entity. These are imported rows, not detections.
- Lions: 10,400 "signals" are fee receipts grouped by payment mode (`Online`, `UPI`, `Swipe1`, ...). They were created in one 26-second bulk run, have no `rule_key` and no entity, and 10,399 are still `new`.
- 12 FV 7 signals have no evidence, which breaks the evidence-first rule.
- Evidence confidence is a constant 1.0 on FV 7 and Lions, and no observation time is recorded on either.
- FV 1000018: all 8 outcomes are `improved` and all 8 learnings are reusable. This is unusually uniform, and the source of these rows has not been confirmed.
- Earlier audit findings still open: duplicate "Fiber Valley" tenants (7 and 1000018), 967 users on 1000018 with 653 distinct names, event-store rows under unknown tenant ids.

## 6. Corrections made to services during this work

These are in commit `519c1aa` and are covered by tests:
- Reasoning rejects a signal or case the tenant does not own, and writes nothing with no evidence.
- Recommendations are written only after the sufficiency check, and a model-supplied ESO id is validated.
- A learning's domain is derived from the signal's classification, and a NULL-domain learning no longer grounds every signal.
- Evidence confidence and observation time are computed from the source row for new evidence.
- A body `tenantId` that differs from the token is rejected.
- Derived Lions outcomes are marked illustrative and their learnings are not reusable.

Rows already in the database were **not** changed. The weaknesses in section 2 are in existing rows.

## 7. Unresolved blockers

| ID | Blocker | Needed to clear it |
|---|---|---|
| B1 | `hpbrain_operational_records` is empty in `hp_erp_17112026`, so detection and root cause cannot be re-run here | a data import into this database, or an owner decision |
| B2 | PHP `zip` extension missing, so `.xlsx` import and 22 tests fail | enable `extension=zip` in `php.ini` |
| B3 | Existing FV 7 and Lions signals are imported rows, not detections | re-derive signals through rule-based detection once B1 is cleared |
| B4 | FV 1000018 recommendations have no reasoning link | run reasoning over the 13 recommendations (this writes rows and calls the AI, so it needs approval) |
| B5 | Evidence rows for FV 7 and Lions lack observation time and real confidence | backfill from source, or re-ingest |
| B6 | Two FiberValley tenants and duplicate users | owner decision on which tenant is authoritative |
| B7 | Outcome and learning rows partly illustrative or of unconfirmed origin | confirm origin with the data owner, then label or remove |
| B8 | No live API call was made in this trace | run the loop endpoints with real tokens in a test environment |

## 8. Conclusion for reviewers

- **Supported by the data:** evidence-backed provenance (every signal on FV 1000018 and Lions has hashed, provenanced evidence), tenant data isolation, and one complete chain on FV 1000018 from signal through to learning.
- **Not yet supported:** a repeatable run from raw data through detection and root cause (B1), a reasoning link on FV 1000018 (B4), and measured outcomes on FV 7.
- This proof should be presented as a trace of existing records with the gaps above, not as a live end-to-end run.
