# Pull request

Related issue: #

Scope: <!-- Full or partial. If partial, name the bounded slice. -->

Base SHA:
Head SHA:

## Bounded changes

<!-- List only what this pull request changes. -->

## Architecture and compatibility

<!-- Name applicable accepted ADRs, or NONE. New proposals are not effective decisions. -->
Architecture boundaries:
Public-contract or compatibility changes:

## Commands and results

Use one exact result for each row: `PASS`, `FAIL`, `NOT RUN`, or `NOT APPLICABLE`.
Do not combine these states.

| Command or check | Result | Evidence or reason |
|---|---|---|
| <!-- command --> | <!-- exact result --> | <!-- output, link, or reason --> |

## Evidence

Before attaching evidence, redact credentials, authentication material, API keys, tokens,
passwords, secrets, connection strings, private firmware URLs, device identifiers, customer data,
pool and worker values, addresses, and private infrastructure details.

Local evidence:

Hosted evidence:

<!-- Keep local and hosted evidence separate. Do not claim hosted evidence from a local run. -->

## Fixture evidence

<!-- Complete only when this pull request changes or adds fixtures. Otherwise write NOT APPLICABLE. -->
Result: <!-- PASS, FAIL, or NOT APPLICABLE. -->
Fixture names:
Provenance class: <!-- synthetic or sanitized-capture -->
Canonical-hash validation command:
Canonical-hash validation result: <!-- PASS, FAIL, or NOT APPLICABLE. -->
Second redaction reviewer:
Second redaction review result: <!-- PASS, FAIL, or NOT APPLICABLE. -->

Use only synthetic or sanitized-capture fixtures. Never attach raw captures or private source material.

## Hardware-in-the-loop evidence

Result: <!-- PASS, FAIL, BLOCKED, SAFETY_ATTENTION_REQUIRED, or NOT RUN. -->
Authorization scope:
Authorization evidence:
Evidence:

<!-- Keep this separate from local and hosted CI evidence. Record only separately authorized work
already performed. This section does not authorize hardware, host, or network access. -->

## Applicable pending gates

| Gate | Status | Link or reason |
|---|---|---|
| <!-- gate --> | <!-- PASS, FAIL, NOT RUN, or NOT APPLICABLE --> | <!-- link or reason --> |

<!-- This template does not authorize hardware, host, or network access. -->

## Release-candidate verification

Candidate release or exact source revision:
Commands and links checked:
Unverified commands or links and reasons:

<!-- A source-only check is not application release-candidate acceptance.
Do not mark issue #62 complete without its release-candidate verification gate. -->

## Rollback or recovery

<!-- Describe safe rollback/recovery, or NOT APPLICABLE with a reason.
Never bypass exact-target checks or final-pause verification. -->

## Limitations

<!-- Record omissions, untested paths, and remaining risks. -->
