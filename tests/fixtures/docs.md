# Replay Fixture Documentation

## Adding New Fixtures

1. **Choose the fixture class and category** — Match the fixture to one of the categories defined in the [Replay Fixture Plan](../../docs/migration/replay-fixture-plan.md). Create the file under `tests/fixtures/<category>/<name>.json`.

2. **Populate the fixture and manifest** — Every fixture JSON file must conform to `schema.json` at the root of `tests/fixtures/`, must have a matching `fixtureInventory` entry in `manifest.json`, and must use each singleton replay event name at most once. Required fields:
   - `schemaVersion`: Always `"1.0.0"`.
   - `sourceClass`: `"sanitized-capture"` or `"synthetic"`.
   - `firmwareFamily`: The observed software family (for example `"VNish"`, `"stock"`, or `"Braiins"`); use `"UNKNOWN"` only when the post-operation family cannot be verified. Hardware model families such as S21 belong in identity evidence.
   - `firmwareVersion`: The exact or intentionally synthetic firmware version represented by the replay scenario.
   - `name`: The fixture identifier matching the plan (e.g., `"s21/healthy-pass"`).
   - `sourceHash`: Canonical SHA-256 of the compact, key-sorted fixture JSON with the `sourceHash` field excluded.
   - `redacted`: `true` if derived from a capture that had credentials/identifiers redacted; `false` for purely synthetic fixtures.
   - `expectedResult`: One of `PASS`, `FAIL`, `BLOCKED`, `ABORTED`, `CONTAMINATED`, `SAFETY_ATTENTION_REQUIRED`, `COMPLETED`, `FAILED`, `UNKNOWN`, `MANUALLY_PRINTED`.
   - `eventOrder`: Ordered list of event names that should occur when the fixture is replayed.
   - `dataTypes`: Object mapping key field names to their expected JSON Schema types.
   - `missingVersusFalse`: `true` if the fixture explicitly distinguishes missing vs false values.
   - `relativeTiming`: Description of relative timing (e.g., `'startup to 30-minute stabilization to test completion'`).
   - `vendorCodes`: Array of preserved vendor fault/state codes.
   - `normalizedResults`: Object with expected normalized outcomes after parsing.
   - `provenance`: Object with `origin` (`"sanitized-capture"` or `"synthetic"`) and `captureHash`; sanitized captures require a 64-character lowercase SHA-256 capture hash, while synthetic fixtures use an empty string.
   - `redactionChecklist`: Array of categories that were redacted (credentials, serials, MACs, IPs, pool workers, private firmware URLs, customer data, operational addresses).
   - `replayInputs`: Concrete ordered events plus optional canonical-hashed `rawArtifacts`; every raw-reference list (including `rawObservationRefs` and `rawEvidenceRefs`) in event evidence must resolve to one of those artifacts.
   - Every miner/slot lease acquisition records a non-empty owner, resource type/ID, expiry, heartbeat time/interval, active state, and `expire-and-reacquire-exact-target` recovery policy. Every mutation binds those live records and repeats their owner, heartbeat, expiry, state, and recovery policy. Its payload also records `targetCount: 1`, matching the passing single-target preflight.

3. **Run the validation script** — Before committing, run:
   ```bash
   python3 tests/scripts/validate-fixtures.py
   ```
   This checks:
   - All fixture JSON files parse as valid JSON.
   - Duplicate object members, `NaN`, `Infinity`, `-Infinity`, integers outside JavaScript's exact safe range, numeric overflow to non-finite values, and decimal tokens that cannot survive exact canonicalization are rejected so every decoder sees one deterministic value.
   - All fixture files have a corresponding entry in `manifest.json` (or vice versa).
   - Canonical SHA-256 values in `sourceHash` match the fixture JSON with `sourceHash` excluded.
   - Concrete payload values match the types declared in `dataTypes`.
   - Required fields are present and have the correct types.
   - Every lease record has complete ownership/expiry/heartbeat/recovery metadata, each miner lease resource identifies the matching preflight target, each slot lease resource equals its declared slot ID, each referenced acquisition precedes its mutation in replay order, and every mutation executes inside the matching live miner/slot lease window with heartbeat age no greater than heartbeatIntervalSeconds.
   - `redactionChecklist` covers all required categories, and a recursive content scan (exempting only `$.provenance.captureHash`, never same-named nested vendor fields) independently rejects URL userinfo or credential parameters, credential assignments/fields, non-placeholder workers and device identifiers (including short vendor aliases such as `pw`, `account`, `user`, `worker`, `serial`, and `mac`), real email addresses, MAC literals, standalone non-documentation IPv4/IPv6 literals, operational hosts including bare hostname-like values in compound host/endpoint fields, and non-placeholder URLs.
   - `provenance.origin` is either `"sanitized-capture"` or `"synthetic"`; sanitized captures set `redacted: true` and carry a 64-character lowercase SHA-256 `captureHash`.
   - Synthetic fixtures set `redacted: false` and use an empty `captureHash`.
   - Raw artifact hashes are canonical, every raw reference resolves, every referenced artifact's `apiVersion` matches the normalized event's pinned adapter contract, and unreferenced artifacts are rejected.
   - Action-shaped event names are accepted only as defined mutations or complete-name allowlisted observations, so aliases remain rejected even when suffixed with outcomes such as success or verified; every defined mutation follows its matching passing single-target exact-target preflight no more than five seconds later, carries the same expected identity manifest, and, when present, matches the preflight's observed identity and matching fields; each preflight's raw response and every supported identity readback must agree with normalized identity, expected manifest, matching fields, target count, and observation time, any `matchConfirmed` flag derives from that complete comparison, and every preflight `passed` verdict derives from one raw target whose identity exactly matches its expected manifest. Identity-conflict plus blocked-pause evidence derives `SAFETY_ATTENTION_REQUIRED` only after a required requested, observed, successful reboot bound to the expected identity and a persisted non-empty `conflicting-result` record. Every final-pause must record issued and acknowledged state cross-checked against an explicit accepted raw pause response and be followed by a stopped-state proof for the same target; post-mutation confirmation evidence must report that same identity, and every stopped-state claim must match its raw identity, pause state, hashrate, power, freshness, verification, safety-attention fields, derive any declared aggregate `stoppedStateVerified` verdict from those predicates, and use a raw observation timestamp within 30 seconds after the pause command; workflows exposing normalized pause-safety fields must propagate the derived verified/safe state. Fan/board/chain startup-fault contracts are detected from distinctive events plus raw fault shapes, require their complete mode-specific parser/failure/report event sets, bind parser-event and `immediate-fail` reasons to the raw-derived terminal diagnostic and fail-fast outcome, reproduce normalized fault observations, and force a FAIL oracle. Board faults additionally derive both `board-detection` and `missing-board-identified` from the same raw board-status artifact. Each fan/board/chain mode also projects its raw component/code/count/failure diagnostics into `normalizedResults`, with chain detection's count, detected IDs, expected count, and failed chain bound to the same raw topology artifact, and its saved report must preserve a reference to that same raw fault artifact plus the normalized saved-report state. Every raw-backed event pins the parser version; successful firmware execution/result events require their mode-specific pinned tool/version metadata to match the tool identity preserved in the shared raw output, HashCore installs require a verified hash from the approved artifact set, and both modes share one canonical raw tool-output artifact whose exit code, state/step count or output record, and observation time match the normalized events. Exclusive lease windows for the same canonical miner identity or slot resource may not overlap, and every advertised vendor code must occur in preserved raw evidence.
   - All 35 healthy stabilization/mining samples decode identity, board/chip telemetry, hashrate, power, temperature, shares, pool/profile settings, and time from their individual raw status artifacts. Per-chain chip-count markers require the complete readback/mismatch/profile/terminal event set; the contract derives expected/allowed/minimum counts and PASS/FAIL from `profile-dependent-threshold` plus raw counts, with mismatch totals, affected-chain/count, marginal-indicator metadata, normalized values, strict failure reason, and the selected strict-failure or tolerant-success terminal payload required to match the ordered raw-chain/profile-derived outcome. Healthy timed-test markers require the complete setup/sample/evaluation event set, derive five raw-backed complete stabilization samples plus their consecutive-completion readiness gate before timed testing starts, derive healthy firmware approval/API/build/control-board/family/version flags from the raw readback comparisons, and evaluation contracts are detected by replay shape and derive PASS/FAIL from raw-backed counts, exact one-minute sample cadence and 30-minute coverage, profile thresholds, and evaluation fields (event-only evaluator metrics need not be duplicated into `normalizedResults`); timestamped firmware/readiness readbacks, failed HashCore/Braiins workflow markers require complete mode-specific event sets, including a single Braiins input record bound to the validated preflight identity and a raw-derived unsupported-version verdict for Braiins followed by an ordinary post-operation firmware readback when no reboot occurred, mode-specific pinned tool metadata before execution, an approved verified HashCore artifact hash, recovery/readback evidence, raw-derived failed execution `passed` flags, terminal classification events bound to recovery state, and raw-derived normalized failure/recovery diagnostics, with failed HashCore pre/post identity `captured` flags derived from their raw observations and `unchanged` derived from the validated identity comparison, and successful execution/result pairs enforcing explicit zero-exit passing/completed tool outcomes, successful HashCore installs and Braiins restores both requiring a positive-duration `reboot-observed` transition reflected in normalized output, successful Braiins restores additionally requiring one exact input record whose identity and expected manifest match the validated preflight, and final verification derived from raw firmware readback rather than authored conclusion flags while unsupported post-transition hashrate claims are omitted unless dedicated telemetry exists, healthy pool/settings/control setup sessions including the full raw resume readback gate, successful and blocked resume markers require complete control sessions; successful resume additionally requires positive raw mining telemetry or an explicit mining state, while blocked-resume command success and acknowledgement are derived from raw responses, its repeated-pause `verified` flag is derived from a true paused readback plus a positive integer readback count, and its no-rise flags plus durable `resume-blocked` terminal classification/reason are derived from parsed initial and post-resume measurements; failed-pause control sessions are dispatched only from distinctive pause-readback/nonzero-telemetry/reachability markers, derive pause command success from raw acceptance, and derive nonzero telemetry and lost-reachability flags from raw measurements and require validated `safety-attention-required` plus blocked `final-pause-not-sent` terminal records in their complete safety event sets, and identity-conflict workflows require their complete safety event sets, pass/fail reporting dispatch uses report-specific markers, then requires the complete rendered-report event set, stabilization gate, and source evidence, bind PASS rendering to the started run ID/profile and FAIL rendering to its frozen run while retaining the started profile, with a raw-backed healthy stabilization gate before PASS sampling and 30 one-minute observations across the full 30-minute timed window, a completed terminal event, report-stage results fixed to their raw-derived PASS/FAIL sides, and coverage/determinism flags derived from frozen-input render events plus validated artifacts, versioned correction markers require the complete attribution/version event set, deterministic generation metadata and top-level report IDs matching both raw-backed snapshots and corrected generation-event immutability contributing to the derived correction verdict, non-empty operator/reason attribution, both `newReportId` and `supersededByReportId` bound to the corrected snapshot, persisted `linkPreserved: true` included in the link verdict, and success flags derived from validated snapshots and links and all reporting/correction contracts are dispatched by replay shape; every print submission uses its raw response states to require the complete matching terminal workflow and is likewise cross-checked against its normalized events; completed prints must derive persisted external-job-ID capture from the raw accepted response, persist one `job-completed` event with exactly-once and duplicate-prevention state, and preserve `manual-confirmation` as false/not-required, and timed-out prints must persist a validated `duplicate-submission-prevented` guard plus `unknown-state` terminal record and derive submitted, accepted, never-completed, never-falsely-completed, and timeout-after-accept flags from the raw response sequence; MANUALLY_PRINTED additionally requires the submission to remain automated and not failed through raw acceptance, the accepted event to remain pre-failure until the later timeout, an incomplete processing response before timeout, a persisted failed automated-attempt history, an attributed manual attempt and confirmation whose operator attribution remains non-empty after trimming, and a matching terminal event/normalized history flag.
   - Terminal firmware/control/printing and fan/board/chain states derive their exact result from validated raw evidence.
   - Versioned report corrections preserve canonical original and corrected snapshots bound to the originating run ID and profile version, immutable content, corrected generation-event immutability, corrected owner/sticker fields, and an explicit new-to-superseded report link.

4. **Commit the fixture** — Only commit after validation passes. Do not commit credentials, customer data, real pool data, serial numbers, MAC addresses, private firmware URLs, tokens, or operational addresses.

5. **Second redaction review** — After the first commit, a second reviewer must confirm that no credential, customer, pool, serial, MAC, private firmware, or operational network value remains in any fixture file. This is a mandatory gate before the PR can be considered ready.

## Reviewing Fixtures

1. **Read the fixture JSON** — Verify all fields are populated and consistent.

2. **Check the redaction checklist** — Confirm every item is checked off:
   - [ ] credentials
   - [ ] pool workers
   - [ ] serial numbers
   - [ ] MAC addresses
   - [ ] IP addresses
   - [ ] private firmware URLs
   - [ ] customer data
   - [ ] operational addresses

3. **Verify provenance** — Ensure `provenance.origin` correctly identifies whether the fixture is `"sanitized-capture"` or `"synthetic"`, and that `captureHash` is populated when derived from a capture.

4. **Validate event order and data types** — Confirm `eventOrder` and `dataTypes` match the expected fixture class behavior.

5. **Run the full validation suite** — Both `python3 tests/scripts/validate-fixtures.py` and `python3 -m unittest discover -s tests -v` must pass. The repository-contract CI image copies `tests/` and runs both commands on every repository task.

## Manifest Schema

The standard Draft-07 schema at `tests/fixtures/schema.json` defines both the manifest instance contract and the fixture contract under `$defs.fixture`. The separate `tests/fixtures/manifest.json` is a schema-valid instance whose `fixtureInventory` records every checked-in fixture by name and canonical hash. The schema includes:
- `schemaVersion`: `"1.0.0"`
- manifest `sourceClass`: `"sanitized-capture"`, `"synthetic"`, or `"mixed"` when fixture source classes coexist; each fixture remains `"sanitized-capture"` or `"synthetic"`
- `firmwareFamily`: string
- `firmwareVersion`: string
- a complete fixture object definition requiring every corpus contract field
- `fixtureInventory`: the bidirectional replay-selection and audit inventory: name, canonical hash, expected result, firmware family/version, expected normalized parser output, redaction checklist, provenance, and private-source hash references (empty for synthetic fixtures)

Each fixture file validates against `$defs.fixture`; the manifest validates against the schema root without duplicating fixture bodies. Mixed synthetic and sanitized-capture fixtures are supported; each entry keeps its own provenance/redaction contract while the manifest aggregate is `mixed`.

## Redaction Review Record

| Review # | Date | Reviewer | Fixtures Verified | Pass? | Notes |
|----------|------|----------|-------------------|-------|-------|
| 1 | 2026-08-26 | Nickfost | All 19 synthetic fixtures | Yes | Author confirmed all fixture data is synthetic and contains no hardware observations. |
| 2 | 2026-08-30 | Codex | All 19 synthetic fixtures | Yes | Independent scan found no credentials, tokens, MACs, private URLs, customer data, or operational addresses; IPv4 values are TEST-NET-1 documentation addresses. |

*Both reviews must pass before the PR is considered ready for merge.*
