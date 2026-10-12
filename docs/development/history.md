# Identity and location history

Issue [#19](https://github.com/RandomDevelopment/asic-testbench/issues/19) appends normalized observations after each accepted identity decision. `miner_observations` records the miner, chassis, controller, optional bench slot, observed IP, MAC, serial, model, controller identifier, firmware family/version, board identifiers, evidence source, confidence, raw artifact reference, parser version, and history schema version. The existing immutable candidate retains the complete input. Candidate review renders board arrays as escaped JSON, distinguishing an empty list from unknown.

`history-1.0` keeps unknown scalars as null. A string identifier of `0` remains a string, and an explicitly empty board-identifier list differs from an unknown list. Boolean identifiers, oversized lists, and private URLs fail validation. Synthetic evidence has confidence `replay`; sanitized captures have confidence `observed`. Neither means operator verification or hardware support.

The current agent contract supplies only model, MAC, serial, and controller identifiers. Its firmware and board history fields therefore remain unknown. Synthetic database scenarios test richer history fields. A future agent must add a reviewed versioned contract before supplying those fields in ordinary discovery. No firmware classifier, hardware parser, or new live capability is introduced here.

The Inventory history view lists first/last seen values, current versus historical values, component relationships, source, confidence, and parser provenance. Each board identifier has its own first/last-seen and current metadata, independent of changes to the surrounding board list. Identifier summaries describe the source and confidence of their latest accepted occurrence; every original provenance remains in the timeline. The miner selector includes all retained miners. Current means the latest accepted observation, not a last-known value filled into a missing field. A new null model marks the old model historical. The identity matcher's separate last-known record remains available without rewriting either observation. IP changes do not change miner identity.

Unresolved conflicting observations remain in discovery evidence and the identity decision trail. The history view warns about unresolved decisions that suggest the selected miner. The timeline identifies the deciding operator, decision time, and recorded physical-evidence reason. An attributed resolution adds a new accepted observation; it never rewrites the conflict or prior component relationship. Historical controller identities and chassis facts remain distinct.

The observation time is the candidate's application recording time. Synthetic relative replay times remain in the original candidate and are not presented as physical timestamps. The history recording time is when normalization occurs. The migration backfills old accepted decisions idempotently but leaves old bench slots unknown when no historical slot snapshot existed. New observations capture the current active slot separately from IP location. Later interpretations preserve the original slot, including unknown, rather than using today's assignment.

Updates and deletes of history rows fail in MariaDB. Uniqueness includes the decision and history normalization version. A changed `HistoryFacts::VERSION` can append another interpretation through `capture()` without rewriting the old row or its raw-artifact provenance. The upgrade backfills missing current interpretations while preserving every legacy row; downgrade to the legacy unique key rejects multiple interpretations instead of deleting them. Timelines display all versions, while identifier summaries use the installed normalization version and the current canonical decision. Corrections append new evidence and decisions. Retention currently preserves all history; no purge is introduced. Migration tests roll back the complete dependency chain before rebuilding parent tables, rather than disabling foreign-key checks.

The history tests were committed before implementation. The standalone `HistoryFactsTest` failed with exit 2 for the missing class, then passed with two tests and seven assertions. Canonical checks are recorded separately in the PR:

```sh
./scripts/testing/run.sh database --filter MinerHistoryTest
./scripts/testing/run.sh test
./scripts/testing/run.sh browser
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
```

After a controller transfer, the source miner retains its original observation timeline, but those identifiers are historical. A new controller assignment on the same source chassis establishes current evidence again.
