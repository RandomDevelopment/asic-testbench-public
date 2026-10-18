# Component evidence

`component-evidence-1.0` and parser `asicrs-components-1.3` extract facts from the saved ASIC.rs-shaped telemetry and existing synthetic VNish status/startup captures. Supported captures use `synthetic-vnish-status-v1`, `synthetic-vnish-startup-v1` or `synthetic-miner-status-v1`. Unsupported versions remain explicit. This is offline parser coverage; physical firmware compatibility still requires sanitized captures and separately authorized hardware validation.

Parser `asicrs-components-1.1` scopes fan identity validity to reporting boards and preserves possible overlaps from conflicting identity aliases. Existing `asicrs-components-1.0` interpretations remain immutable and readable as historical evidence. Explicit extraction appends a current-parser interpretation of the same saved sample instead of rewriting or recomputing the historical record; repeated extraction reuses that current interpretation. Evaluation requires current-parser evidence.

Parser `asicrs-components-1.2` also marks RPM facts from an unusable reporting-board identity as unusable, with no attributed numeric value. Their raw paths remain available for diagnosis. This prevents numeric RPM grading from bypassing the identity conflict; unrelated fan and temperature facts retain their meaning. Both 1.0 and 1.1 interpretations remain readable historical records, and extraction appends 1.2 without rewriting them.

Parser `asicrs-components-1.3` scopes sensor identity validity to the board reporting each temperature. An unrelated board with no temperature cannot taint usable sensor evidence. A reporting board with unusable or overlapping ambiguous identity still makes its sensor collection unusable; raw temperature facts remain available for independent unsafe-temperature handling. Existing 1.0, 1.1 and 1.2 records remain readable and unchanged, and extraction appends 1.3 idempotently.

Facts record component, kind, field, value state, value, unit, source path and source timestamp. Boards retain IDs and explicit active flags. Chains retain statuses and expected/observed chip counts when supplied. Fan RPM and sensor temperatures retain their board locations. The captured `isMining`/`isPaused` aliases remain runtime facts. Explicit null collections are unreadable; list-shaped status envelopes are malformed. Payload-level failure also propagates into the separate location section. Vendor messages retain codes, text, level and chain fields; the parser does not infer a fault from message wording. Runtime flags remain booleans. Identify lights and their warnings live in a separate location section and never become hardware facts.

False and zero remain present. Absent, unreadable, unsupported, malformed, conflicting and stale evidence remains distinct. Duplicate component IDs or contradictory aliases create warnings instead of selecting a convenient value. A missing expected chip count stays absent; the evaluator applies its frozen profile expectation separately. Missing collections do not become empty healthy collections. Parsing never declares PASS, FAIL or a terminal hardware fault.

`Components::extract` verifies the sample/raw hashes and saves an immutable interpretation linked to both sample and raw artifact. A parser change must use a new parser version and append an interpretation; it cannot rewrite historical rows. The workflow view exposes every saved interpretation for its displayed samples, ordered by recorded parser version and ID. It verifies each interpretation against its recorded schema/parser metadata and raw hashes; a newer parser cannot invalidate or silently replace historical facts. Component facts retain exact paths and warnings. Authenticated raw downloads verify hashes and bind both workflow and sample. A `sample` query parameter can display a historical sample beyond the recent ten rows. Stable sample/component HTML anchors let evaluator findings and future reports link to that evidence. Future report rendering must consume the recorded interpretation, not rerun the latest parser.

Validation:

```sh
./scripts/testing/run.sh unit --filter ComponentEvidenceTest
./scripts/testing/run.sh database --filter 'ComponentTest|TelemetryTest'
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh full
```

Golden synthetic tests cover healthy, dead-board, failed-chain, dead-chip, fan, overheat, paused, malformed, unsupported and stale data. Tests also replay the original pinned fixture corpus without modifying its hashes or historical records. #27 alone owns policy decisions; #29 independently handles final pause.

The view renders collection states even when a collection contains no facts. Location light value, state and nested warnings remain visible separately. Runtime groups are absent when neither mining nor pause evidence is supplied; unreadable, malformed, conflicting and stale facts propagate into the group state.

Chip and sensor groups follow their count/temperature facts rather than board identity alone. A malformed fan collection remains malformed when later boards supply valid fans. Administrative telemetry reparsing also appends the corresponding component interpretation. Duplicate/watchdog and committed-timing recovery results retain sample/hash/component references.

Board-scoped sensor and fan groups inherit identity errors, including an explicitly reported empty board fan list, while unrelated activity/status errors remain in the board/chain groups. Fans inherit identity errors only from boards that report `fan_rpm`; unrelated boards without fan data do not taint usable fan collections. Duplicate identities still taint a reporting board even when its duplicate omits fan data. A conflicting alias that could identify a reporting board also taints its fan collection, without selecting an identity value from the ambiguous aliases. Duplicate recovery requires an exact parser and schema match after database selection, including under case-insensitive collation. Historical telemetry reads validate renderable field/warning containers and metadata; an incompatible selected interpretation shows an unavailable message with its retained raw-artifact link.

Collection state precedence is deterministic across item order: conflicting, malformed, unsupported, unreadable, stale, present, absent. Board identity conflicts propagate to derived chain and chip groups and to measured board-scoped fans and sensors. Null nested fan collections are unreadable; RPM is bounded to the typed contract's 0..100000 range.

Collection validation preserves JSON array/object types, including numeric-key objects. ASIC.rs board collections are bounded to 16 entries. Malformed chain identity propagates into chip state, and nested fan warnings use the exact raw JSON path. Committed cancellation retains sample/component references alongside timing proof.

Evidence reads verify the sample-to-artifact binding, document sample/raw references and frozen profile identity as well as payload hashes. Committed cancellation resolves the sample named by the timing input, preserving its exact interpretation across parser upgrades.

Component interpretations retain their immutable sample ordering. Conflicting samples taint non-absent collection states as conflicting; out-of-order samples taint usable groups as stale and retain the explicit ordering warning. Raw measurement values remain available for reproduction. Malformed or unreadable message fields propagate into the message collection state. Exhausted restart recovery retains the committed sample and component interpretation.

Supplied malformed board/chain facts taint their collection state; absent optional fields do not. Component reads verify source/collection timestamps, agent version and source class against both the raw capture and its normalized sample. Rehashed metadata copied from another capture is rejected.

Direct fan required/status fields participate in fan collection usability. Conflicting/out-of-order capture ordering also taints non-absent location-light state while preserving its raw boolean separately from hardware faults. Committed watchdog recovery retains its sampling action's sample/hash/component references.

Recognizable minerStatus envelopes require their explicit supported API version. Matching board/direct-chain identities reconcile same-field measurements; different values remain retained but conflicting. Evidence reads also verify the sample row source-time column against the raw capture.

Sample ordering is validated before extraction and historical reads. The sample profile must match its workflow before applying freshness policy. Board/direct-chain conflicts taint both collections. Timing and sampling watchdog inputs freeze exact sample and component references/hashes before commit; recovery resolves those recorded interpretations rather than selecting an older sample or running a newer component parser. Explicit invalid references fail closed. Pre-component committed records retain only the references they originally saved, as described below.

Raw captures must belong to the sample action as well as its workflow. Every retained component and location-light fact must carry the linked raw capture timestamp; recomputed document hashes cannot authorize mismatched provenance.

Stored component documents reject duplicate JSON object members, including escaped names and nested duplicates, before validating current or historical interpretations. Valid whitespace and key ordering remain accepted. Current-parser reads require the expected schema and reproduce facts, groups, location and warnings from the immutable raw capture and frozen freshness policy. A self-consistent document hash cannot authorize another normalized interpretation under that parser version. Historical parser records retain their original version and are not reinterpreted through the current parser.

Current parser reuse checks its exact version despite database collation. Current documents must equal the complete raw-derived parser output plus defined contextual metadata; unknown top-level fields are rejected. Sample reads validate the source action workflow, sampling operation and workflow version. Cancellation before timing commits retains existing sample/component IDs and hashes without granting interval credit.

Sampling extraction locks and rechecks its action token, cancellation and deadline before inserting an interpretation. Cancellation that wins after raw capture prevents later worker extraction; explicit administrative reparsing remains available. Sampling action results with a recorded component interpretation freeze its hash, including duplicate samples without a timing event. Malformed imported document containers and facts return malformed_result before iteration.

Untimed duplicate recovery requires a validated existing component interpretation and freezes its ID/hash beside the sample reference. Missing component evidence prevents successful no-op recovery; restart handling cannot invent or reparse an interpretation under an expired worker.

Committed timing recovery retains the validated component hash in worker, cancellation and expired-attempt results. Historical parser documents must have renderable group and warning containers, and complete typed fact fields, including nullable values and units. Invalid imported documents return `malformed_result` before rendering.

Cancellation retains a component reference only when its parser and schema versions match exactly, including after database-collation comparisons. An incompatible imported interpretation does not prevent cancellation or retention of the saved sample. Extraction validates the new interpretation against its source metadata inside the insertion transaction; invalid source timestamps or collection metadata roll back the component row.

The workflow view validates component interpretations before rendering them. An invalid historical row displays an unavailable message with its parser version and raw-artifact link. Pre-timing cancellation and failure results retain only validated, exactly compatible sample/component references. Invalid interpretations remain stored for diagnosis but do not prevent cancellation or recording the original failure. Duplicate recovery declines invalid evidence and follows ordinary timeout/failure handling without interval credit.

Failure, timeout and expired-attempt sampling results retain compatible saved sample/component IDs and their recorded hashes, including when extraction commits before timing rejects a late worker. These references support diagnosis and credit no interval time. Chip groups combine count facts with chain/board identity validity; unrelated malformed activity or status fields remain visible in their own facts and aggregate chain state.

Evaluation validates bulk-loaded sample, raw-artifact, action and interpretation rows through the same document validators used for individual reads. Supplied rows must retain their exact source/action/workflow bindings, hashes and frozen profile context. The row and byte guards run before expanded evidence loads.

Authenticated raw downloads validate the sample-to-artifact workflow/action binding and raw hash independently of interpretation validation. The referenced action must exist, belong to the same workflow and saved workflow version, and have the exact sampling operation after database selection. Rejected interpretations therefore keep their diagnostic bytes available. A rejected component fallback labels the sample artifact that its download URL serves, including when the rejected interpretation names another artifact. Missing artifacts or actions, mismatched bindings and changed raw bytes return 404.

Recovery recognizes timing committed before component references existed. A saved sample source without a component key retains its validated sample ID/hash and records `legacy_component_reference_missing`; a source-less sampling watchdog records `legacy_sample_source_missing`. Every sampling watchdog requires the exact `watchdog` kind and its action ID, including when it retains valid sample/component references. Ordinary timing inputs must retain the writer's complete nonnegative integer `at_ms`, supported `facts` map and `source` shape, without watchdog metadata. Missing or unknown discriminators cannot bypass these checks. Worker retry, cancellation and expired-attempt reconciliation retain the original timing ID/hash and complete the already-committed action without rewriting timing, selecting another interpretation or creating component evidence. This completion does not certify missing evidence for evaluation. Explicit malformed component references still fail validation.
