# Saved deterministic evaluation

`evaluator-1.0` consumes frozen `timing-1.0` policy, saved telemetry and `asicrs-components-1.0` interpretations. Parsing extracts facts; this evaluator applies thresholds and terminal-fault policy. Every immutable `test_evaluations` document records the profile/evaluator versions, exact inputs, source references/hashes, timing reference, verified identity/configuration context and input SHA-256. Replaying those inputs produces the same result. Rendering displays that frozen result and does not evaluate again.

Each fault records code, severity, component, source sample/component/path, terminal flag and classification. Required reported fans below the minimum RPM, explicitly inactive boards, failed/zero-chip chains, and excessive temperatures use the profile terminal list. Explicitly optional fans retain `required=false` and do not fabricate a dead-fan fault. Chip counts use the frozen expectation. A reported expected chip count must agree with that expectation before numeric chip deficits can be graded. Conflicting or unreadable expectations block numeric chip diagnoses, while independent failed-chain status and unsafe temperatures retain their meaning. Missing counts, sensors or collection data are incomplete evidence. Unknown or contradictory fields cannot become a convenient PASS or invented hardware fault. Identify lights remain outside evaluation.

Each sample checks a fresh, hashed exact-target replay observation and compares it with the frozen target. The current vertical slice verifies empty frozen pool/settings defaults through their keyed readback hashes. A nonempty profile without the separately approved configuration-stage binding stays BLOCKED. No latest-profile substitution or unproved configuration success is allowed.

A proven terminal fault freezes FAIL immediately, before another timed observation or sample is scheduled. Identity/configuration conflicts produce BLOCKED; a broken interval produces CONTAMINATED. A startup deadline with current explicit no-start proof or current mining/unpaused hashrate or power below its frozen startup threshold produces FAIL. Performance faults retain the measured value, threshold and exact raw field path. Missing startup proof produces BLOCKED. An old paused sample cannot prove no-start at a later watchdog deadline. If the watchdog runs before the deadline sample, performance grading uses only the latest saved observation within the frozen maximum gap of the saved decision time. A newer healthy observation supersedes an earlier performance dip; stale evidence cannot supply that diagnosis. Non-terminal conditions retain their classification. Final PASS requires independent saved interval coverage, complete required components, compatible parsers, monotonic nonconflicting samples and all frozen thresholds. Completing a timer alone cannot PASS.

The sampler assesses its current observation before crediting timing. Only eligible facts can start/stabilize/extend the interval. Final evaluation consumes the completed interval through a bounded `evaluate` action. Startup checkpoints evaluate the current sample so transient incomplete startup evidence can recover. Testing checkpoints and final evaluation load the saved interval to check share progression and continuity. Each query limits a single evidence batch to 512 samples. Larger or excessive evidence produces BLOCKED with `evidence_limit_exceeded`, never PASS or an unbounded job. Longer/faster profiles need a separately tested chunked evaluator before they can be supported. All source rows remain retained.

The workflow view displays saved codes and links to historical component facts and authenticated raw downloads. Future reports must use the frozen evaluation ID/hash, profile ID and component/raw links. Corrections or a different parser/evaluator create a new immutable interpretation/result and leave the original outcome unchanged.

Validation:

```sh
./scripts/testing/run.sh unit --filter 'TestEvaluatorTest|ComponentEvidenceTest|TelemetrySampleTest|TestTimingTest'
./scripts/testing/run.sh database --filter 'EvaluationTest|ComponentTest|TelemetryTest|TimedTestTest|ProfileTest'
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh full
```

All services and fixtures are synthetic replay. The end-to-end test advances the clock through stabilization and thirty continuous minutes without sleeping. Boundary, incomplete, contradictory, startup, terminal-fault and immutable-result cases remain offline.

## Integration handoff for #29

Terminal outcomes remain in `finalizing` with independent `safety_state=pending` and no completion timestamp. #29 must observe every persisted terminal outcome, timeout and internal-error path, including scheduler recovery and operator abort. It must enqueue final pause independently of report/print success, retain exact-target authorization and paired fences, and verify fresh stopped evidence through declared capabilities. Reporting failures cannot suppress pause. Unknown writes require safe reconciliation and cannot be blindly retried. Safety attention or verified stopping must not change the frozen outcome or evaluator inputs.

Use `evaluation_id` and `evaluation_sha256` from the scheduler result, the immutable `test_evaluations` manifest, existing target manifests/attempts/readback and existing workflow transition API. Do not infer safety from a successful test, resume, hash count, command acknowledgment or CI fixture. The workflow stage owner still needs to enter `resuming` after approved configuration/resume proof; this bundle does not duplicate firmware planning, reporting, printing or #29 safety handlers.

Results freeze average, final, minimum, maximum, standard deviation and within-threshold duration for instant/rolling/theoretical hashrate, power and temperature. Share progression and counter resets are evaluated over saved evidence. Chip tolerance and minimum required fan count come from the frozen profile. Extra boards are topology conflicts, and watchdog terminal decisions pass through the evaluator rather than bypassing result evidence.

Recovered committed timing and deadline-event consumption also enter evaluation before a terminal outcome freezes. A startup timeout carries a saved startup-deadline fault and the existing timeout transition reason, even when missing fresh runtime evidence blocks a hardware diagnosis.

Hashrate PASS criteria use separately frozen minimum-average and minimum-final values. A positive instantaneous dip does not by itself invalidate continuity or become an every-sample hashrate failure. Non-terminal hardware/performance faults remain validly collected evidence for eventual FAIL. Summaries exclude observations rejected for target/configuration, source/provenance, ordering or parser compatibility. Required boards need explicit activity or recognized status evidence; ID and chip count alone cannot prove activity.

Firmware mutation currently returns unsupported in the exact-target handler. This slice therefore verifies unchanged firmware against the frozen starting observation. The firmware-stage owner must supply a verified post-transition binding before a changed firmware can be accepted; evaluation must consume that contract rather than infer it from an intended destination or a fresh unapproved observation.

Evaluation selects one current compatible telemetry interpretation per raw artifact and requires complete raw-capture coverage. Its frozen manifest stores immutable input references/hashes rather than repeated expanded payloads. Evaluations::inputs resolves those exact historical references for reproduction. SQL byte-length metadata enforces a 2 MiB input limit before loading expanded JSON, alongside the 512-sample cap. Exceeding either limit freezes BLOCKED with retained references; no payload is discarded and no oversized result can PASS. Chunked evaluation is required before supporting larger evidence batches.

Pool and worker evidence must hash to both its own observation readback and the frozen configuration. Corpus pool values remain separately retained from generated runtime configuration. Board activity must match observed board/chain identities; fan status cannot prove it. Optional fan status does not become a chain fault. Required sensor count per board comes from the frozen profile. The workflow page renders the saved measurement summaries directly.

Faults freeze a human-readable explanation and available observed/expected values. The theoretical-hashrate series has no threshold policy, so its within-threshold duration is unavailable. The result exposes every frozen evidence reference, including older samples. Component inputs have a stable sample/identifier order before hashing. Cancelled evaluation actions get a fresh bounded action; failed actions await reviewed ownership reconciliation. Chip counts must correspond to each observed board identity.

Contamination after the timed interval starts freezes the complete retained interval, including earlier samples and component interpretations. Pre-start interval timeouts remain limited to the current action. The workflow view resolves manifest component links in one database query before rendering.

Explicit inactive boards and failed chain statuses remain known evidence when their fault codes are non-terminal in the frozen profile. They preserve eligibility for continuous timing and eventual FAIL; missing or invalid activity still blocks completeness.

Each retained sample must match the frozen settings hash even if a later capture restores the settings. Identity-conflicted, unverified or firmware-incompatible samples cannot supply hardware faults or summaries. A reported vendor message with absent/unreadable severity remains unclassified incomplete evidence and cannot contribute to PASS.

A complete reported topology proving a missing board remains eligible for non-terminal failure grading; every observed board still needs valid activity, chip and sensor evidence. Interval manifests retain captures collected during the interval even when their out-of-order source timestamp predates its start. Cancellation/expiry recovers an immutable terminal evaluation before discarding a sample action, retaining its selected sample/component/evaluation references and using fresh fenced ownership to finalize. Ownership conflicts retain the committed decision for reviewed recovery; they cannot permit a later sample to replace it with PASS.

The byte cap includes distinct raw payload bytes as well as normalized sample/component documents before hydration. Evaluation checks its action deadline while loading evidence and before saving a result. Required fields follow frozen criteria: shares are required when progression is enabled; theoretical/rolling summary dimensions may remain unavailable. Parser completeness remains diagnostic, and timed eligibility comes from evaluation of required evidence. Unrecognized component status or contradictory activity/health blocks grading. Hashrate threshold faults link the last contributing sample; averages additionally retain the aggregate sample list.

Inactive boards during an explicit whole-miner pause do not prove dead hardware. Inactive-board diagnosis requires affirmative mining/unpaused runtime; paused startup remains subject to the bounded no-start/continuity policy.

A recognized failed-chain status remains affirmative failure evidence even if the board continues some activity. Healthy status cannot contradict explicit inactivity. Source compatibility is checked before component fault extraction.

Zero RPM during a whole-miner pause does not diagnose dead fans. Numeric fan-speed failure requires mining/unpaused runtime; an explicit supported failed-fan status remains failure evidence.

Required fan status, when reported, must use the supported healthy/active/running/failed vocabulary. Unknown status blocks grading without inventing a dead-fan diagnosis. Frozen measurement summaries admit each sample only after its required component, message-severity and coverage checks pass; an earlier rejected sample cannot prevent a later valid sample from contributing.

While mining and unpaused, a required fan reporting healthy, active or running status with RPM below the frozen minimum supplies contradictory evidence. The result retains both field paths, blocks timing and summaries, and cannot infer a dead fan or a missing-fan count from that collection. Independent explicit failed-fan status and unsafe temperatures still follow terminal policy. Low-power threshold faults retain the exact `$.power_w` source path and sample/component references.

A complete required-fan collection below the frozen minimum emits a profile-controlled dead_fan fault while mining/unpaused. Missing or unreadable required RPM and conflicted board-linked fan evidence remain incomplete. Explicit optional flags require a unique, valid fan identity; their RPM/status facts and attributable warnings stay in retained evidence but do not participate in required grading. Malformed or duplicate fan identities cannot make a fan optional.

Numeric chip deficits and missing-board counts require affirmative mining/unpaused runtime. Explicit supported failed-chain status remains a proven fault. Unmatched chain identities are topology conflicts and cannot supply hardware diagnoses.

The saved result displays its frozen configuration verification reason, firmware and identity readback, and settings/pool hashes. A conflict links to the exact saved sample; current runtime state does not replace that evidence. Historical results without captured readback values show Unavailable. Readback metadata contains only the approved identity/firmware/hash fields.

Known error-level synthetic VNish messages map code 2004 to dead_fan and code 1005 with an explicit chain to failed_chain. Faults retain the code, original message and source path. An unmatched chain conflicts with an available observed topology; missing or malformed chain identity and unknown codes remain unclassified evidence. Warning/info messages do not declare hardware faults. The frozen terminal-fault policy controls immediate failure. This mapping covers the approved replay payloads, not physical firmware compatibility.

Final grading retains hardware and performance faults from saved observations since verified startup, including non-terminal stabilization faults. Transient incomplete startup observations do not enter interval coverage or measurement summaries. Temperature faults identify `$.temperature_c`; share faults retain `$.shares.accepted`, endpoint sample IDs and accepted counts. Configuration proof requires matching target identity before it can report verification.

Profile admission reserves the startup deadline's maximum capture count as well as the timed interval within the 512-row evaluation budget. Fan RPM/status grading requires absent/default applicability or an explicitly valid required flag. Unreadable or malformed applicability remains blocking evidence. Runtime-dependent board, chip and RPM inferences require consistent normalized mining/pause facts; explicit failed status and unsafe-temperature evidence retain their independent meaning.

After row and byte guards pass, evaluation loads samples, raw artifacts, actions and interpretations in bounded bulk queries. The same validators check the hydrated row bindings, source metadata, hashes and parser reproduction. Oversized batches avoid document hydration. Query count remains bounded as the evidence batch grows; the existing action deadline remains enforced during validation.

An extra-board topology blocks board/chain fault attribution and board-linked fan inference before terminal grading. Independent unsafe-temperature observations and standalone fan failures retain their meaning. An ambiguous topology cannot identify an inactive extra entry as a proven dead board.

Contradictory mining/pause flags block timing, summaries and runtime-dependent diagnoses. They do not hide independently proven unsafe temperature or explicit failed chain/fan status. Those facts still follow the frozen terminal-fault policy, while contradictory runtime alone cannot prove no-start.

If a terminal evaluation commits and its workflow transition is rejected, the scheduler retains the running action and attempt token. The nested transition transaction rolls back both its provisional action result and rejected workflow event, leaving the original transition key available for recovery. The committed evaluation remains outside that rollback. It does not record a stale cancellation that would hide the decision from reconciliation. After the attempt deadline, ordinary fenced recovery retries the saved evaluation transition when target ownership permits it; it does not collect another sample or replace the terminal decision. Unclassified top-level vendor faults record `$.faults` as their source path.

Cancellation between a committed compatible sample/component interpretation and its first evaluation assesses those saved inputs within the active attempt before recording cancellation. A terminal result follows the existing fenced recovery transition; a healthy result can still be cancelled without crediting timing. An unassessed capture on an already pending retry or expired attempt retains its committed inputs for ordinary bounded recovery, without a cancellation record, new collection, or extended deadline. Exhausted attempts retain the existing failed-stage handling. Missing or invalid interpretations are not promoted into hardware evidence by cancellation.

Contradictory board activity/health blocks topology-dependent diagnoses while independent chip/PCB temperatures still follow the safety threshold. Supported explicit failed-fan status is sufficient failure evidence when RPM is absent, including for a non-terminal fan policy. Such a fan still counts toward the reported required collection. Healthy or unknown fan health without RPM remains incomplete; unreadable or malformed readings are not silently accepted.
