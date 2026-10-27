# Frozen reports

Reports implement [ADR-0006](../adr/ADR-0006-raw-evidence-and-normalized-facts.md),
[ADR-0008](../adr/ADR-0008-deterministic-profile-versioned-evaluation.md),
[ADR-0009](../adr/ADR-0009-independent-report-and-print-state.md) and
[ADR-0010](../adr/ADR-0010-independent-final-pause-safety-workflow.md).

`report-data-1.0` freezes the accepted finalizing workflow event, its referenced
evaluation and inputs, the run's immutable target, the selected profile version,
and attributed physical facts as of finalization. It copies saved aggregates,
thresholds, timing and component interpretations. It does not evaluate or parse
miner evidence again. Reference hashes and workflow ownership must match.
Component ownership follows its retained sample's workflow; component rows have
no workflow ID of their own. The frozen component reference and document hashes
must match, without reparsing the source capture.
ABORTED and BLOCKED runs without an evaluator record explicitly say evaluation
and configuration evidence are unavailable. Other outcomes require an evaluator.
Firmware family and version come from the saved evaluator's configuration
readback. A missing readback field is `unavailable`, including unevaluated
ABORTED/BLOCKED runs. Intake firmware remains in `internal.target`; it cannot
prove firmware after an installation or interrupted operation. Reports never
fill these fields from current state or later safety evidence.
Supported legacy profile schema 1 may lack a test-policy version. Such unevaluated
ABORTED/BLOCKED reports mark that version unavailable. The accepted finalization
event binds the result through its workflow and frozen evidence, without requiring
two separately sampled wall-clock timestamps to be identical. Issuance timestamps
use explicit millisecond SQL strings to preserve the canonical snapshot timestamp.

Physical facts come from immutable chassis-fact history, never current inventory.
A fact recorded in the same millisecond as finalization has no provable order.
All affected physical fields and their provenance become `unavailable`, even if
an older known fact exists. The operator can issue an attributed correction.
Missing facts are `unknown`. Each value records `known`, `unknown`, `unavailable`,
`blocked` or `not_applicable`; false and zero remain values.

The `reports:reconcile` scheduled task dispatches a bounded `GenerateReports` job
for finalized workflows with missing snapshots or new safety events. Run the
existing Laravel scheduler and database queue worker. Report writes and rendering
never execute in the terminal callback or in the outcome/safety transaction.
A failed report job can retry on the next scheduler cycle. Its failure cannot
roll back a result or the separately persisted terminal-safety request.

Every initial version records safety as pending. Each subsequent immutable
terminal-safety event creates a successor report version. Previously issued
snapshots never acquire live safety or print data. Print evidence is currently
`unavailable`; printer tracking is a separate issue. Report creation never prints.

`report_versions` records canonical JSON, SHA256, schema, issuance time and the
superseded version. Database triggers reject updates and deletes. A locked
`report_heads` row serializes additions and can only advance to a successor.
Migration rollback refuses to destroy issued history. Use forward recovery and
retain the database backup when recovering application code.

Customer projection constructs an allowlist of identity, sticker description,
firmware, configuration verification, outcome, normalized fault codes, timing,
saved aggregates and stop evidence. It omits owners, operator notes, raw messages,
pool/worker values, configuration payloads, private firmware paths and network
locations. Internal projection preserves diagnostic provenance. Neither renderer
may fetch current rows or calculate metrics. Unknown audiences, schema/template
versions, invalid references and inconsistent metadata fail closed.

Schema and template changes require new version identifiers and compatibility
tests. Existing versions retain their original contract. The initial renderer
identifiers are `report-text-1.0` and `report-pdf-1.0`; their implementations follow
in dependent changes. Unit fixtures are synthetic, not compatibility evidence
for a physical miner.

The schema accepts retained evaluator versions `evaluator-1.0` through
`evaluator-1.3` and component parser versions `asicrs-components-1.0` through
`asicrs-components-1.5`. This permits reading their saved results without
reevaluation. Unknown versions fail closed. A later evaluator or parser needs an
explicit report compatibility change before its output can be issued.

Run the canonical checks through the disposable PHP 8.5/MariaDB lifecycle:

```sh
./scripts/testing/run.sh unit --filter Report
./scripts/testing/run.sh database --filter ReportTest
./scripts/testing/run.sh quality
./scripts/testing/run.sh analyse
python3 scripts/validate-adrs.py
```
