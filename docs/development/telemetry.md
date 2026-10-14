# Saved replay telemetry

`telemetry-1.0` samples use parser `asicrs-telemetry-1.0`. Each field records its value, state, unit and source path. Hashrate uses TH/s, power W, temperatures C, shares counts and booleans have no unit. Boards retain chain/chip/sensor/fan data for the component parser. Pools and raw messages remain separate fields. False and zero are present values; absent, null/unreadable and malformed values remain distinct. Missing required fields prevent sample completeness.

The existing scheduler runs bounded `sample` actions with a frozen `sample_at_ms`. Each successful sample schedules the next job at the frozen profile cadence. The minute reconciler restores a missing hint; it does not supply the cadence itself. Each sample observes the current fake runtime through the exact-target replay client and replays pinned healthy synthetic measurements. Original fixture/hash/time and runtime artifact provenance remain saved. These are synthetic observations, never live hardware measurements or compatibility proof. No LAN or external agent fallback exists.

The internal collector returns bounded raw bytes, source time, agent version, source class and provenance. `Telemetry::store` checks the current action token/deadline, workflow version and paired fences, then atomically saves immutable `telemetry_artifacts` and `telemetry_samples`. Retry reuses its original saved sample. Different actions at the same source time retain duplicate or conflicting evidence; backwards time is out-of-order. Duplicates cannot extend timing. Conflicting/out-of-order evidence is incomplete timing input. Source gaps contaminate or reset the interval according to its frozen policy. Collection time and source time remain separate.

The workflow page shows recent values, completeness, warnings, raw artifact/hash and parser version. Every historical artifact remains stored even though the page limits recent rows. Component extraction and evaluation remain separate issue work.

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
