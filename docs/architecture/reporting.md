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
`unavailable`; frozen snapshots do not acquire live submission state. [Printer submission](../development/printing.md) keeps its own persisted history. Exact-job completion, linked reprints and attributed recovery retain independent print state. Report creation never prints.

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
identifiers are `report-text-1.0` and `report-pdf-1.0`. Both renderers use the
same frozen data. Unit fixtures are synthetic, not compatibility evidence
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

## Text artifacts

`report-text-1.0` has customer and internal templates. Both use the frozen
projection, fixed section order, sorted object keys, preserved evidence/fault
order, UTF-8, LF line endings and a final LF. Literal control characters in keys and values
are escaped so operator text cannot introduce report headings. Values use
TH/s, W, C, ms and s. Explicit states print as `[unknown]`, `[unavailable]`,
`[blocked]` and `[not_applicable]`. Empty lists print `[none]`. The renderer
prints saved aggregates and never derives new measurements or outcomes.

After committing snapshots, the report job renders missing text artifacts.
`report_artifacts` stores exact bytes as base64, byte length, SHA256, snapshot
hash, audience and template version. Its unique key prevents duplicate artifacts
for a version/audience/format. Triggers reject updates and deletes. Retrying checks
stored bytes; it does not overwrite them. The scheduler retries missing output.

Authenticated operators with `report-export` permission can download an exact
version at `/reports/{report}/artifacts/{audience}/text`. Available audiences are
`customer` and `internal`. Downloads verify hashes and metadata before sending
bytes, use private/no-store caching and never render against current state.
This follows the application's current single-operator authorization model.
Future role-based access must also restrict internal exports.

Text rendering runs without a browser or printer. It reads only frozen report
data. Keep schema and template versions pinned when reproducing an export.
The canonical report unit suite checks golden text for every terminal outcome,
internal detail and corrections. The MariaDB suite verifies immutable bytes,
authorized downloads, cache headers and independent recovery after rendering failure.

## PDF artifacts

`report-pdf-1.0` uses pinned `dompdf/dompdf` 3.1.6 with its CPDF backend. The
production PHP image already supports DOM and mbstring, which Composer requires.
It needs no browser, daemon, external executable or network service. The renderer
escapes every data line and uses the exact text template's factual content. It
does not accept caller-supplied HTML, CSS, fonts or URLs. Remote loading, JavaScript
and embedded PHP are disabled. Only `file://` is allowed. The configured chroot
contains bundled fonts; Dompdf also permits its package root through `rootDir`.
The fixed template and escaped data provide no caller-controlled asset URLs.
No external assets or private firmware paths are loaded. Preserve those template
constraints when adding fields or assets.

The template uses A4 portrait, margins of 48/36/44/36 points, DejaVu Sans at
8 points, a repeated report/version header and page-number footer. The bundled
font has broad Unicode coverage, but unavailable glyphs need an explicit future
font/template update. Only local dependency fonts are allowlisted. See
[PDF provenance and notices](../licenses/report-pdf.md).

Metadata dates come from frozen issuance time in UTC. Title, creator, producer,
snapshot SHA256 and PDF ID derive from the frozen version and audience. PDF/A
and font subsetting are disabled. Page/font-stream compression is disabled;
Dompdf still compresses CID-to-GID font maps. Byte stability therefore requires
the same pinned PHP image and zlib runtime as well as the locked dependencies.
No wall clock, random ID, current profile or current miner data enters
the document. Keep the Composer lock, font files and template version together.
Dependency or template updates must run byte, semantic and layout regressions
before issuing a new template version. The artifact's own SHA256 and byte length
remain separate from the snapshot hash printed in the document.

Downloads use the same authorized route with format `pdf`. They serve saved,
verified bytes. Rendering and storing a PDF never submits a print job.

The canonical test image contains Poppler only for tests. `PdfRenderedPageTest`
extracts all expected text from the correction/unknown/long-fault PDF, checks its
ten-page A4 layout, renders independently generated copies and compares each page
with the saved image hashes in `tests/Fixtures/reports/pdf-layout.json`.
The synthetic baseline uses Poppler 25.12.0 from Alpine package 25.12.0-r1 at
36 dpi, with the locked Dompdf dependencies and documented font hashes. A rasterizer,
font, dependency or layout change requires review of the generated pages before
updating the baseline. Font-provenance tests also verify the installed TTF and UFM hashes.
It retains PDF, extracted text and PNG pages under `/artifacts/report-pages-*`.
The ordinary pure tests also check repeatable PDF hashes, metadata, escaping and
offline options. Hosts without Poppler explicitly skip the page test; that skip
does not establish canonical rendering success.

## Attributed corrections and history

`/reports` lists issued runs in pages of 50, ordered by current report ID with
the newest first. Use **Next** and **Previous** to reach older runs, then
**View versions** to open their history, downloads and correction form.
Each run shows original, current and superseded
versions, issuance time, report ID, predecessor/successor links, attribution,
reason and downloads. Each version displays its own frozen print/safety state.
Those fields are historical, not live printer or miner status.

An authenticated operator with `report-correction` permission can correct only
sticker model, sticker rating in TH/s, owner/customer and visual condition. The
form requires a reason and confirmation from physical evidence or owner records.
Empty values mean unknown. This corrects the report's physical facts. It does
not silently amend inventory or retest the miner. The service copies evaluation,
thresholds, evidence, profile, identity, configuration, components and safety
unchanged. It adds an immutable `report-correction-1.0` source record with actor
ID, frozen actor name, reason, changed fields, time, hashes and version links.
Provenance references the predecessor report and its hash instead of nesting its
snapshot. Long correction chains therefore retain constant JSON nesting depth.
Every new snapshot must encode and decode with the supported depth before it can
commit. Canonical value comparison rejects numeric representation changes such
as an unchanged rating submitted as `200.0` instead of `200`.

The correction transaction locks the run's report head and compares the loaded
current report ID. A concurrent correction or safety successor makes the edit
stale. Reload and review the new version before saving. A unique predecessor link
prevents forks. Database triggers prohibit head rollback, history deletion and
record/artifact mutation. Foreign keys retain attributed users; renaming an
account does not change its frozen attribution.

Correction snapshots commit before asynchronous artifact rendering. Downloads of
older versions retain their original bytes, including already printed reports.
Missing artifacts recover through the ordinary report reconciler. No correction
dispatches evaluation, firmware, resume or print actions. Reprinting requires a
separate explicit print workflow.

A new version displays `Exports are being prepared.` until its customer/internal
text and PDF artifacts are ready. Choose **View versions** again to refresh the
available downloads after the queue worker finishes. Do not submit another
correction to retry rendering. The form hides after a successful correction;
choose **Correct current report physical facts** to load the latest version for
another edit. A stale form must reload its current version before it can save.

Authorized exports at `/reports/{workflow}/history/{audience}` include all frozen
versions and their artifact hashes with original/current/superseded indicators.
Those history indicators are outside the frozen snapshot, so later supersession
cannot rewrite issued bytes. Customer exports use the same structural projection
as customer text/PDF output. Internal exports include attribution and evidence.
History reads capture a head ID first and include only versions through that
frontier. A concurrent append cannot leave the export with no current version.
The JSON export names its captured `current_report_id`; reload for newer versions.

Canonical database checks include two independent correction processes competing
for one predecessor, transaction rollback, retained attribution, immutable bytes,
stale edits and pending-export recovery. The browser fixture seeds explicitly
synthetic issued reports. Browser checks cover correction, refresh, original
download byte preservation, customer-history redaction and 375-pixel rendering.
