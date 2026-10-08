# Hardware-in-the-loop procedure

Hardware-in-the-loop testing is a separate, controlled activity. This document defines the approval record required before a test. It does not authorize access to any hardware, host, account, firmware, or network.

## Boundary from ordinary CI

Ordinary local and hosted CI must use synthetic or approved sanitized replay fixtures. It must not scan a network, contact a miner, use hardware credentials, invoke a vendor firmware tool against a device, change pools or settings, resume or pause mining, or run an archived operational script.

A green pull request, a CI workflow dispatch, a label, or approval of a code change is not hardware authorization. Hardware-in-the-loop work requires a separate human approval for the specific run. Never place sensitive approval details in a public issue or CI input.

## Authorization record

Before any connection or command, the executor must obtain a dated approval from a human who controls the target and test environment. The record must name:

- the authorizer and executor;
- the exact test case and permitted operations;
- the target by approved stable identity evidence, not by IP address alone;
- confirmation that the target is a dedicated or sacrificial unit isolated from production and customer systems;
- the network, host, bench slot, firmware family and version, model, and control board in scope;
- the start and expiry time, including timezone;
- whether mutation is forbidden or exactly which mutations are allowed;
- required backups, recovery owner, final safe state, and on-site contact;
- evidence to collect, retention, redaction, and approved transfer location;
- stop conditions and who may decide whether to resume.

Approval expires at the recorded end time and cannot be reused for another target, operation, firmware, network, or test case. Discovery results never expand the approved target set. Any scope change needs a new human approval.

## Preflight

Before the window opens, review the test and its failure path using fixtures. Confirm that ordinary CI passes and that the executor can stop without improvising. At the start of the window, recheck the authorization record, dedicated or sacrificial target status, isolation, target identity, current firmware and state, target count, owned, live per-miner and per-slot leases, tool and artifact hashes, backups, evidence destination, on-site contact, and recovery path.

Do not proceed when isolation or either lease is absent, identity is ambiguous, the observed target differs from the record, a required field is missing, another operation is active, the approved tool or artifact differs, the recovery owner is unavailable, or the time window cannot cover the test and safe shutdown.

## Execution and evidence

Run only the approved test against the approved target. Keep discovery read-only and mutations exact-target. Recheck both leases before each mutation, including their fencing tokens; a replaced lease must reject a stale executor. Verify approved artifact provenance and required signature verification as well as hashes before use. Record command plans without secrets, timestamps, tool and firmware hashes, pre-action identity and state, acknowledgments, independent readback, interruptions, and final state. A successful command or reachable address does not prove that a mutation, recovery, or pause succeeded.

Store raw evidence only in the approved private location. Public or general CI artifacts must contain only the smallest redacted evidence needed for review. Remove credentials, authentication material, API keys, tokens, passwords, secrets, connection strings, private firmware URLs, device identifiers, customer and pool data, addresses, and private infrastructure evidence. Review filenames, metadata, screenshots, command lines, and nested archives before sharing.

## Stop conditions

Stop ordinary mutations immediately if:

- target identity, target count, lock ownership, or scope no longer matches;
- authorization expires or the authorizer, executor, or on-site operator withdraws it;
- an unapproved host, network, tool, firmware, operation, or device appears;
- credentials or private evidence may have leaked;
- readback conflicts with the expected state;
- a safety limit, firmware transition, pause, or stopped-state check is uncertain or fails;
- recovery would require an undocumented command, blind retry, broad scan, or additional target.

If the miner may still be active, run only the separately authorized safe-shutdown or authorized final pause path. Escalate as `SAFETY_ATTENTION_REQUIRED` if the pause or stopped-state verification is uncertain or fails.

Preserve evidence and mark the run `BLOCKED` or `SAFETY_ATTENTION_REQUIRED`. Do not resume until a human reviews the new state and issues fresh authorization. End every run by recording the final state and whether the approved safe state was independently verified.
