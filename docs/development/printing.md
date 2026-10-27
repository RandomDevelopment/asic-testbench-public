# Printer setup and exact PDF submission

Issue [#45](https://github.com/RandomDevelopment/asic-testbench/issues/45) adds
explicit operator submission of a saved PDF through direct IPP or a synthetic
replay backend. It implements the separation in [ADR-0009](../adr/ADR-0009-independent-report-and-print-state.md).
Direct IPP exposes capabilities and job identifiers without adding a CUPS daemon,
spool volume or executable to the appliance. A CUPS queue that exposes the same
IPP contract can be the configured endpoint.

## Operator use

1. Open **Printers** as an administrator. Enter a name, backend and URI with a
   literal IP, explicit port and absolute path, such as
   `ipp://192.0.2.10:631/ipp/print`. This address is synthetic documentation data.
   Saved configurations are immutable. Add a new configuration when settings change.
2. Use **Check capabilities**. The backend requests IPP printer state, acceptance,
   PDF support and Print-Job support. A stopped printer or missing capability
   prevents submission. Capability queries accept IPP success statuses `0x0000`
   and `0x0001`, including when the printer ignores an optional requested attribute.
   Required capabilities still need valid types and values. This follows
   [RFC 8011 section B.1.2.2](https://www.rfc-editor.org/rfc/rfc8011.html#section-B.1.2.2).
   Checks retain normalized results, hashes and timestamps. PDF submission still
   requires exact success with attribute fidelity; query handling does not relax it.
3. **Submit test page** requests the fixed repository PDF, with no report/customer
   data. For a report, open **Reports**, select **View versions**, choose a printer
   and submit the customer or internal PDF of the exact historical version.
4. Read **Printers** submission history and refresh after the queue worker runs.
   Requests record the artifact ID, SHA256, byte length, actor and request time.
   Internal reports include diagnostic data. Choose the audience deliberately.

Authenticated operators can submit reports and view submission history.
Configuration, capability checks and test pages require administrator permission.
This follows the current single-operator authorization model. Future role-based
access must restrict internal report printing as well as downloads.

`requested` means persisted work awaits a worker. `submitting` means the worker
claimed the request. `accepted` records the exact positive external job ID and
initial IPP job state. It never means physical completion, even if the initial
response claims a completed state. `failed` records a capability failure or an
explicit job rejection. A lost, interrupted or malformed submission reply becomes
`unknown`. Accepted, failed and unknown requests do not submit again.

Each printer/artifact/hash/one-copy/policy combination has one request key.
Repeated requests reuse that record, including a test-page request. New report
versions have separate keys. Reprinting the same version or repeating a test page
on the same configuration is intentionally unavailable until the separately
authorized reprint workflow in #47. Adding a printer configuration is not a
recovery procedure for an ambiguous job. Reconcile it at the printer first.

There is no automatic print submission. Profile `print_default` remains saved
policy data. Completion polling, cancellation, manual confirmation, authorized
reprints and recovery procedures belong to #46 through #48.

## Persistence and restart behavior

`printers` retains configuration and creator attribution. `printer_checks` and
`print_events` retain append-only canonical JSON plus SHA256. Database triggers
reject configuration/history edits, deletion and invalid job state transitions.
`print_jobs` retains immutable request identity, document hash, actor, kind,
external job ID and submission deadline. Foreign keys retain artifacts and users.
Do not roll back these migrations or delete issued history. Use forward recovery
and retain database backups.

Run the existing Laravel scheduler and database queue worker.
`printing:reconcile` dispatches at most 100 requested jobs per scheduler cycle.
`SubmitPrint` has one attempt, a 20-second job timeout and a 60-second uniqueness
window. Each backend exchange has one five-second monotonic budget, so capability
check and submission together have at most ten seconds of network time. No database
transaction holds a lock during I/O. Only one worker can claim a request.
The scheduler changes expired 30-second submissions to unknown after interruption.
It never blindly repeats a write. Queue dispatch loss leaves the request available
for the next scheduler cycle.

The worker reads and verifies the immutable report artifact without rerendering.
Only PDF artifacts up to 16 MiB and exactly one copy are supported.
`ipp-attribute-fidelity=true` rejects unsupported requested attributes.
Request names contain only the opaque application job ID. Pool values, owner
names, printer credentials and report titles do not enter protocol job names.
Report snapshots retain their original frozen print field. Current submission
history is separate and cannot change the result, evaluation or terminal safety.

## Live configuration and credentials

Replay is the default UI backend and never opens a connection. Live IPP remains
disabled unless the installation supplies `PRINT_LIVE_ENABLED=true` and explicitly
records its topology review with `PRINT_TOPOLOGY_REVIEWED=true`. Configure
`PRINT_DENIED_NETWORKS` and `PRINT_DENIED_HOSTS` as comma-separated canonical site
exclusions for management interfaces, databases, control services, container
networks and gateways. An empty network-exclusion list blocks live connections.
Both flags are operational configuration, not evidence of physical compatibility.
The supplied Compose application network remains internal, and the bundle does not
forward host `PRINT_*` values to the application containers. Editing the project's
`.env` file alone cannot enable live printing. A separately reviewed deployment
override must supply these application environment settings to web, worker and
scheduler services and configure printer egress. Keep that deployment change
separate from replay feature setup and follow the
[protected-producer review procedure](ci-gate.md) for Compose changes.
Do not broaden the database or web container's network as an incidental print fix.

The adapter applies [destination admission](destination-admission.md) to the exact
configured printer IP and port. It supports IPv4 and IPv6 literals, with no DNS,
proxy, redirects, retries, subprocess, cookie or ambient authentication. Every
request opens a fresh connection, validates its actual peer before request bytes
or credentials, and uses the remaining monotonic budget for connection, TLS,
writes and each read. Response headers and body together have a 64 KiB limit.
Responses require HTTP 200, `application/ipp`, one exact Content-Length, no
compression or transfer encoding, and connection close within the original budget.
IPP 1.0, 1.1 and 2.0 responses must match the request ID and typed attribute groups,
including required charset and language attributes.
Other framing fails closed. These restrictions may reject otherwise usable printers.

Use IPPS for authenticated printers. The optional `primary` credential reference
maps to `PRINT_USERNAME`, `PRINT_PASSWORD` and the exact `PRINT_CREDENTIAL_URI`.
Supply them through the installation's protected environment, outside source
control. A reference never stores a password in the database, Livewire state or
queue payload. Credentials require IPPS, a valid CA certificate and certificate
identity for the literal printer IP. The adapter verifies TLS before retrieving
or sending Basic credentials. It refuses URI credential embedding, hostname
endpoints and plaintext credentials. Do not disable certificate verification.
Printer messages, response bodies and transport exception chains never enter
application print records. Stored failures use fixed codes.

## Verification

```sh
./scripts/testing/run.sh unit --filter IppTest
./scripts/testing/run.sh database --filter PrintingTest
./scripts/testing/run.sh browser printing.spec.cjs
./scripts/testing/run.sh quality
./scripts/testing/run.sh analyse
python3 scripts/validate-adrs.py
```

Replay covers unavailable printers, rejection, acceptance, malformed replies,
timeouts, credentials/error redaction, interrupted submissions and exact saved
bytes. Socket-pair transport tests check peer and TLS rejection before credentials,
response limits and cleanup without contacting a printer. Browser tests cover
setup, status, test pages, historical PDF submission, repeated requests and narrow
screens. These checks do not establish physical printer, live TLS, CUPS or
completion compatibility. [Hardware validation](../operations/hardware-in-the-loop.md)
requires its own authorized environment.
