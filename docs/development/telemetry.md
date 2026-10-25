# Saved replay telemetry

`telemetry-1.0` samples use parser `asicrs-telemetry-1.0`. Each field records its value, state, unit and source path. Hashrate uses TH/s, power W, temperatures C, shares counts and booleans have no unit. Boards retain chain/chip/sensor/fan data for the component parser. Pools and raw messages remain separate fields. False and zero are present values; absent, null/unreadable and malformed values remain distinct. Missing required fields prevent sample completeness. Instant, rolling and theoretical hashrate and explicit fault lists remain distinct fields. Original selected payload bytes, references and hashes are retained inside the raw sample.

The existing scheduler runs bounded `sample` actions with a frozen `sample_at_ms`. Each successful sample schedules the next job at the frozen profile cadence. The minute reconciler restores a missing hint; it does not supply the cadence itself. Each sample observes the current fake runtime through the exact-target replay client and generates synthetic measurements from the slot-selected pinned replay state. Original fixture/hash/time, fixture API version, runtime/observation API versions and artifact provenance remain saved. These are synthetic observations, never live hardware measurements or compatibility proof. No LAN or external agent fallback exists.

The internal collector returns at most 65,536 raw bytes, retained in a MEDIUMBLOB including malformed UTF-8, source time, agent version, source class and provenance. `Telemetry::store` checks the current action token/deadline, workflow version and paired fences, then atomically saves immutable `telemetry_artifacts` and `telemetry_samples`. Raw capture idempotency is separate from interpretation identity. Retry reuses its original raw artifact and matching parser/schema interpretation. Another parser/schema version may append an interpretation of those same bytes without rewriting either record. Historical display verifies recorded metadata and hashes; evaluation must explicitly select compatible versions. Different actions at the same source time retain duplicate or conflicting evidence; backwards time is out-of-order. Duplicates cannot extend timing; they still drive a stable-time watchdog when their source stops advancing. Conflicting/out-of-order evidence is incomplete timing input. Incorrect or missing observed identity makes a sample incomplete. Lease rejections halt further scheduling for reviewed recovery. Consecutively cancelled slots are skipped until a new slot is available. Source gaps contaminate or reset the interval according to its frozen policy. Collection time and source time remain separate.

The workflow page shows recent values, completeness, warnings, raw artifact/hash and parser version. Every historical artifact remains stored even though the page limits recent rows. Component extraction is part of normal collection, reparse and recovery. Action results retain sample/component references; deterministic evaluation consumes those interpretations separately.

Retain raw artifacts, normalized samples, timing inputs and provenance for the entire lifetime of any frozen evaluation or report. Do not delete referenced evidence during aggregation or backup recovery. Aggregate views may summarize older measurements, but must retain their source IDs and original units; they must never replace the underlying rows. No automatic destructive retention policy is installed by this issue. All ordinary fixtures are synthetic and must contain no credentials or customer records.

Validation:

```sh
./scripts/testing/run.sh unit --filter 'TelemetrySampleTest|TestTimingTest'
./scripts/testing/run.sh database --filter 'TelemetryTest|TimedTestTest|ProfileTest'
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh full
```

#28 consumes immutable raw artifacts for component facts. #27 must require complete, nonconflicting saved evidence before PASS, record evaluator versions, and freeze terminal faults independently of #29's final-pause safety work.

A nonempty reported fault list cannot earn healthy timing credit, even when mining, power, hashrate and shares look healthy. The normalized sample and raw fault values remain intact; parser completeness means readable evidence, not healthy hardware. This sampling gate does not classify a vendor string as a hardware diagnosis. The deterministic evaluator owns supported fault classification and immediate terminal transitions before timing is credited.

Timing append atomically rechecks the action token/deadline and cancellation state. A cancelled worker cannot append interval state after retaining raw capture evidence. Missing or incompatible required source API provenance makes a sample incomplete. Artifact references must match the workflow, operation and immutable read bytes. Both replay reads share the original bounded action deadline.

Exhausted or expired sampling/evaluation reads use the existing fenced failure finalization and freeze BLOCKED with safety pending. Their action results retain the actual timeout/error codes; no hardware fault or safety success is invented. Lost target ownership still requires reviewed recovery.

Administrators can call `Telemetry::reparse` on a retained artifact after an action or workflow completes. It locks the raw artifact, records the interpreting actor, reuses the same normalization implementation and appends only a missing current parser/schema interpretation. It does not alter timing, evaluations, outcomes, original bytes or original interpretations. Generated state holds the selected replay snapshot between fixture events; source timestamps label new synthetic observations and the original fixture offset remains separate. This is a simulation, not a reconstruction of live hardware history.

The generated cumulative share counter sums the fixture's period counts and retains that explicit simulation rule in provenance. Original period counts remain inside `source_payload`. This enables a controlled progression scenario without rewriting the pinned corpus or claiming live cumulative counters.

A timing append is the sample action's committed effect. Cancellation after that commit records successful completion and schedules ordinary timing reconciliation rather than labelling the action cancelled. Cancellation before commit still prevents the append. Recovery reuses the interpretation referenced by the committed timing event, even after a parser deployment; explicit reparsing remains a separate administrative action.

Same-time captures are conflicting whenever any retained hash differs. Only timestamps whose retained bytes all match qualify as duplicates. Generated board activity follows the fake runtime unless the fixture explicitly supplies activity; provenance labels this generated state and retains the original board payload. It is not physical activity proof.

Committed sampling watchdogs freeze exact sample and component references and hashes alongside their action ID and deadline/prior-event metadata. Recovery reuses those recorded interpretations instead of attempting another timing append. Read deadline watchdogs without a sampling capture retain deadline/prior-event metadata without a sample source reference.

Cadence follows immutable raw-capture collection time, independent of later interpretation insertion time. Replay selection follows the first action's frozen sample_at_ms, independent of retry due_at changes. Normalized empty pools come from the hash-verified fake configuration; nonempty decrypted pool details are redacted before persistence and remain unreadable; the corpus pool remains in source_payload and provenance labels the distinction.

Sample completeness requires firmware matching the frozen intake or a destination authenticated by the [retained transition proof](firmware-drivers.md). Telemetry uses the same proof validation as subsequent exact-target controls without rewriting the intake snapshot. Missing or damaged proof and an unapproved firmware version retain the observation with `firmware_conflict`; a damaged proof cannot approve a return to the original firmware. Pool/worker evidence must still match both its own readback and the frozen configuration. A self-consistent observation does not approve configuration drift. Nonempty configuration still needs its separately approved profile binding before timing can be credited.

The recent panel orders raw captures by immutable collection time and displays the latest interpretation of each capture. Interpretation time remains labelled separately. Failed sample/evaluation stages are reconsidered during reconciliation; restored reviewed ownership permits BLOCKED finalization and independent final pause without another sample or write.

Pool templates contain worker_template, whereas mutation payloads contain resolved worker values. Nonempty templates therefore remain incomplete with configuration_binding_missing until an approved profile-bound resolved payload is supplied. Template bytes are never treated as a runtime payload hash.

Restart recovery checks immutable committed timing before exhausting or expiring a sampling attempt. A committed effect records success with its exact sample/hash and lets ordinary fenced progress reconciliation consume it; it does not become BLOCKED merely because the worker died on its third attempt.

Runtime pool URLs, resolved workers and secret references from nonempty encrypted fake configuration never enter raw telemetry, normalized fields or the workflow display. Readback hashes and redaction provenance remain retained. An approved profile-bound sanitized configuration contract is required before nonempty pools can contribute eligible evidence.

The parser completeness flag describes all normalized measurement dimensions. Evaluation separately applies the frozen profile criteria, including conditional shares and unavailable summary dimensions, before timing can advance or PASS can be frozen.

Reads of the current telemetry parser require its supported schema and reproduce measurement values, states, units and paths from immutable raw bytes. Recomputing a sample hash cannot authorize changed measurements. Historical parser interpretations retain their original version and are not reinterpreted through the current parser. Collection fields require JSON arrays; JSON objects cannot become present empty lists.

Raw JSON duplicate object members, including escaped-equivalent names, are malformed evidence. Committed timing is recovered before a same-worker post-return timeout discards success. Generated shares accrue only over consecutive mining sample windows, remain fixed while paused, and do not catch up when a new mining window begins.

Validated duplicate captures are committed sampling no-ops even when no watchdog event is needed. Cancellation, late finalization and expired/exhausted restart recovery retain their sample IDs and hashes, complete the action without timing credit, and schedule ordinary fenced progress/cadence reconciliation. Failed evidence validation prevents this recovery.

Timing freezes the accepted-share count with each observation. When `shares_must_increase` is enabled, the first valid count establishes a stabilization baseline and each subsequent qualifying observation must increase it. Flat, reset, missing or malformed counts cannot complete stabilization or extend an interval. Disabling the criterion removes this timing gate. Watchdogs retain the last saved count and never create share progression.

After the captured fixture periods end, synthetic share potential continues at the final period's rate. This supplies progression through stabilization and the full frozen interval. Capture bytes and their original hashes remain unchanged; generated counters retain synthetic-generation provenance. Paused and first-resume samples still hold their prior count, and later samples credit only the consecutive mining window.

Historical and current telemetry reads bind source time, collection time, agent version and source class to the retained raw artifact. A recomputed interpretation hash does not authorize changed provenance. The sample row's source time must also match its artifact. Cancellation and failure recovery require exact current parser/schema strings after database selection and omit invalid evidence references while preserving the original action result.

Raw downloads remain available when an interpretation is rejected. They independently check the retained raw hash and its sample/action/workflow binding. Pre-component committed timing recovery preserves the original timing proof and marks missing legacy sample/component references explicitly; it never manufactures an interpretation or new interval credit.
