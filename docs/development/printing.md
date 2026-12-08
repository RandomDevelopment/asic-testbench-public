# Printer setup, completion and recovery

Issue [#45](https://github.com/RandomDevelopment/asic-testbench/issues/45) adds
explicit operator submission of a saved PDF through direct IPP or a synthetic
replay backend. It implements the separation in [ADR-0009](../adr/ADR-0009-independent-report-and-print-state.md).
The application container uses Direct IPP without bundling CUPS or a spool volume inside that container.
On `0.1.0-dev.6+` OVA appliances, **Printers > Local CUPS printer bridge** manages an isolated host CUPS
IPP-Everywhere queue on `172.30.88.1:631` (enforcing `PRINT_LIVE_ENABLED`, `PRINT_TOPOLOGY_REVIEWED`,
`PRINT_DENIED_NETWORKS`, and `PRINT_DENIED_HOSTS` on the host before probing any target). Older guests upgraded
only with the updater kit lack host CUPS and firewall admission and do not advertise the bridge. A standalone
external CUPS queue that exposes the same IPP contract can also be configured as a direct IPP endpoint.

## Discovering printers in first-run setup

The Printer step browses `_ipp._tcp` and `_ipps._tcp` in the mDNS `local` domain and
lists queues from the appliance CUPS Unix socket. The appliance host resolves
service records locally and keeps advertised IPs on the wired interface's
subnets. Selecting an entry fills its name and URI. Use manual entry for
printers that do not advertise a compatible address and resource path, or
when discovery is unavailable. IPPS still requires a certificate valid for
the selected address. The scan does not test printer capabilities or submit jobs.

Discovery requires an OVA built with Avahi and the host discovery socket.
Applying a web-image update to an older appliance leaves manual entry available.
The scanner writes result counts and failure reasons to the host journal, included
in the appliance debug log archive. The existing authorization and network
admission requirements apply to subsequent printer requests.

On the stock OVA, continuing with an authorized, discovered IPv4 LAN printer
stages an immutable CUPS queue and saves its local bridge URI. Selecting a
queue already listed by CUPS uses that queue directly. The final setup review
assigns the saved printer to the bench. Bridge queues can be inspected on
**Printers** and use no installation-managed credential. Manual entry and
installations without a bridge keep direct IPP behavior, which requires
reviewed printer egress for an external destination. Discovered IPv6 printers
are unavailable for selection on the stock OVA because the bridge requires IPv4.

A staged queue shows **Pending printing policy** while either live printing or
the topology review is off. Once the host administrator enables both flags and
sets the required site network exclusions in `instance.env`, the bridge
reconciles the queue and admits its exact destination before provisioning it.
Restart `testbench.service` as described below to enable application print
requests. Turning either flag off clears grants and revokes active queues.
A failed revocation reports an error and fails the reconciliation service.

## Operator use

1. Open **Settings > Printers** as an administrator. Enter a name and URI with a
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
   data. For a completed observation, select **Print** beside the saved report on Bench.
   The replay backend and the **Reports** page for profile-based runs are for the developer test suite.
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

Each printer/artifact/hash/copy-count/policy combination has one database request
key. Repeated requests reuse that record, including accepted, failed, unknown and
completed attempts. Copies are validated from 1 through 20 in the application
contract. The current browser submission form requests one copy. New report
versions have separate keys.
Matching retries also reuse the record during maintenance without queuing another
submission. The scheduler recovers missing deliveries for requested jobs. New
request keys and reprint intents remain subject to the maintenance gate.

Bench can print a frozen MegaMiner test sheet or an existing live observation report. For timed tests the first request requires serial, sticker rating, owner, and completed closeout. It uses the selected CUPS IPP printer or the configured `HP_DeskJet_2700` queue. The first request
retains the PDF and binds the print job to the observation run. Repeated Bench
requests reuse that job even if the default printer changes. Use the printer
recovery page for an explicitly linked reprint. See the [operator bench
guide](operator-setup.md#bench).

Completion uses a fresh Get-Job-Attributes query for the exact external job ID.
The returned job ID, opaque application job name and printer URI must match.
Queued/held jobs remain `accepted`; processing/stopped jobs are `processing`.
Only a validated job-state 9 observation becomes `completed`. Job-state 7 becomes
`canceled` and 8 becomes `failed`. Missing/reused IDs, malformed replies and
unavailable status become `unknown`. A 30-minute completion deadline records
`timed_out`. A submission acknowledgement is never completion evidence.

Use **Retry status** to request a fresh status check without resubmission.
Accepted and processing jobs keep their current state and completion deadline.
Unknown or timed-out jobs receive at least five more minutes for reconciliation;
an existing later deadline is preserved. Cancellation first verifies the exact job identity. A successful
Cancel-Job response records a cancellation request; a later status query must
confirm the actual result. Without an external ID, status retry/cancel is unavailable.
Inspect the physical printer and its queue before deciding what happened.

For an additional copy, enter a recovery reason, optionally choose another printer,
and use **Request explicit reprint**. The linked attempt has its own request key
and attribution. Repeating that browser action reuses the linked request; refresh
the page to start a separate explicit intent. Changing the request under the same
intent is rejected. Automatic, manual, reprint and alternate-printer recovery kinds
remain distinct. No unknown outcome causes an automatic reprint.

**Confirm physical printing** requires an attributed reason and records
`manually_confirmed`. It preserves previous automated observations and is not
reported as automated completion. Missing jobs return HTTP 404; requested or
submitting jobs return HTTP 422. Repeated confirmation preserves completed or
already confirmed outcomes without adding another event. A status reply received during manual confirmation
still appends its evidence without replacing the manual state. The original PDF can be downloaded without
rerendering. Redacted diagnostic exports contain exact job/artifact identities,
hashes, state, timestamps and attributed action IDs. They omit destinations,
credentials, operator names, freeform recovery text and raw printer replies.

There is no automatic profile-triggered print submission. Profile `print_default`
remains saved policy data. The application API distinguishes an automatic-policy
request when one is explicitly supplied by a future orchestrator.

## Printer recovery

- For an offline printer or paper/toner fault, inspect the device, resolve the
  physical fault, check capabilities and retry status for the existing job.
- For a rejected or canceled job, preserve its history and request an attributed
  reprint only after checking the original queue.
- For a stalled queue, missing job or backend restart, use the exact job ID and
  opaque application name. A reused ID is unknown, not completed. Do not purge a
  CUPS queue as a substitute for reconciliation.
- For unknown completion, inspect the output tray and queue. Record manual
  confirmation if the exact document is present, or authorize a separate reprint
  with the duplicate-copy risk understood.
- For corrupted artifacts, download/verification fails. Preserve evidence and
  restore verified storage; do not overwrite an issued report or rerender its ID.
- An alternate printer creates a linked recovery attempt. Downloading and printing
  outside the application requires a separate attributed manual confirmation.

CUPS endpoints must expose the same IPP job attributes. Check the CUPS interface
for the exact job and printer; do not infer completion from an empty queue. Live
CUPS administration, service restarts and physical troubleshooting are installation
operations outside replay tests. Printing recovery never reruns the miner or blocks
its independent terminal pause.

## Persistence and restart behavior

`printers` retains configuration and creator attribution. `printer_checks` and
`print_events` retain append-only canonical JSON plus SHA256. Database triggers
reject configuration/history edits, deletion and invalid job state transitions.
`print_observations` retains immutable normalized status, source, printer/job
identity, raw-response reference and timestamp. Validated raw IPP replies are
encrypted with the application key in `print_raw_responses`; their original
SHA256 and length remain available for integrity checks. Raw replies are not
exposed by general diagnostic exports. `print_jobs` retains immutable request
identity, linked parent, copies, policy, document hash, actor, kind,
external job ID and submission deadline. Foreign keys retain artifacts and users.
Do not roll back these migrations or delete issued history. Use forward recovery
and retain database backups.

Run the existing Laravel scheduler and database queue worker with
`--queue=default,printing`. The generated release bundle can also run a dedicated
print worker through its `printing` profile.
`printing:reconcile` dispatches at most 100 requested jobs per scheduler cycle.
`SubmitPrint` has one attempt, a 20-second job timeout and a 60-second uniqueness
window. Each backend exchange has one five-second monotonic budget, so capability
check and submission together have at most ten seconds of network time. No database
transaction holds a lock during I/O. Only one worker can claim a request.
`CheckPrint` also has one attempt and a bounded 20-second timeout. Its claim and
15-second next-poll time prevent overlapping scheduler polls. Raw/normalized
evidence is appended after I/O only if the worker still owns the claim.
Completion timeout waits for an active status claim to finish or expire. Fresh
terminal printer evidence takes precedence over a deadline crossed during that
request. Reconciliation and cancellation recheck the locked state and preserve
failed or canceled outcomes. Explicit manual confirmation remains available.
The scheduler changes expired 30-second submissions to unknown after interruption.
It never blindly repeats a write. Queue dispatch loss leaves the request available
for the next scheduler cycle.

The worker reads and verifies the immutable report artifact without rerendering.
Only PDF artifacts up to 16 MiB are supported. The browser requests one copy;
the application contract validates up to 20 copies.
`ipp-attribute-fidelity=true` rejects unsupported requested attributes.
Request names contain only the opaque application job ID. Pool values, owner
names, printer credentials and report titles do not enter protocol job names.
Report snapshots retain their original frozen print field. Current submission
history is separate and cannot change the result, evaluation or terminal safety.

## Live configuration and credentials

The operator UI uses direct IPP. Replay is available only in the developer test suite. Live IPP remains
disabled unless the installation supplies `PRINT_LIVE_ENABLED=true` and explicitly
records its topology review with `PRINT_TOPOLOGY_REVIEWED=true`. Configure
`PRINT_DENIED_NETWORKS` and `PRINT_DENIED_HOSTS` as comma-separated canonical site
exclusions for management interfaces, databases, control services, container
networks and gateways. An empty network-exclusion list blocks live connections.
Both flags are operational configuration, not evidence of physical compatibility.
The supplied standalone `compose.yaml` network remains internal and does not
forward host `PRINT_*` values to the application containers; editing `.env`
alone cannot enable live printing on standalone Compose. On packaged
`0.1.0-dev.6+` OVA appliances, the generated `compose.json` attaches `web`,
`worker`, and `scheduler` (never `discovery-worker`) to the internal
`printer-egress` network (`172.30.88.0/24`), forwards `PRINT_*` from
`instance.env`, and starts with `PRINT_LIVE_ENABLED=false` and
`PRINT_TOPOLOGY_REVIEWED=false` until the installation reviews site exclusions
and configures `PRINT_DENIED_NETWORKS` (and optional `PRINT_DENIED_HOSTS`) in
`instance.env`. Editing `instance.env` triggers `testbench-cups-sync.path` to
re-validate active bridge queues and immediately reject, disable and delete any CUPS
queue whose target becomes denied or when live printing is turned off; once
there is no active bench run or unfinished final pause, run `systemctl restart
testbench.service` so `web`, `worker`, and `scheduler` recreate with the updated
`PRINT_*` environment variables. Bridge queue names are immutable once bound to
a target URI (including case variations); choose a new queue name when configuring
a replacement printer. The host retains earlier bindings in a 16 KiB record. If
that record fills, the bridge rejects new bindings and can still revoke tracked
queues. CUPS pauses queues in both its primary and backup configuration before
loading its spool. The appliance rechecks site policy before enabling queues or
starting the application. An independent CUPS restart starts a fresh policy
check, even if one was already running. The reconciliation service permits
rapid starts so systemd does not drop that check.
Provisioning errors appear in printer status. An unresolved revocation blocks
appliance startup. Keep deployment changes separate from browser printer setup and follow the
[protected-producer review procedure](ci-gate.md) for Compose changes.
Do not broaden the database or web container's network as an incidental print fix.

### Appliance IPPS queue migration

The local bridge uses the appliance's patched CUPS packages. Rebuild the development
[root filesystem](mvp.md#source-builds-and-validation) when adopting this change. Application image updates
and the updater kit do not replace the host CUPS packages.
The kit refuses to update an existing host with an unpatched local CUPS bridge. On an unsupported
host that already has the newer startup helper, startup removes the bridge mount and network from
the application and revokes previously active local queues. Queue identities and application print
records are retained for migration.

CUPS checks the exact queue and printer URI before capability discovery, job delivery, status and
each reconnect. The printer response has a 1 MiB limit and each connection and exchange has a
30-second admission budget. The bridge uses IPP printer status. It does not send the CUPS filter
side channel over SNMP.

For `ipps://` queues, install a printer certificate with the configured literal IPv4 address in its
IP subject alternative name. Use a system-trusted issuer or place the printer-specific PEM trust
anchor in `/etc/cups/testbench-printer-ca.pem` under root ownership. A trusted self-signed printer
certificate still needs the correct IP identity. Reconfigure a queue with a new name if its
address or scheme changes, and verify the original job state before any reprint. Printers whose
certificates fail verification remain unavailable. The appliance does not fall back to plaintext.

### Direct IPP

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
Printer messages and transport exception chains never enter general print
records or exports. Validated status reply bytes are retained only as encrypted
raw evidence. Stored failures use fixed codes.

## Verification

```sh
./scripts/testing/run.sh unit --filter IppTest
./scripts/testing/run.sh database --filter 'PrintingTest|PrintRecoveryTest'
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
completion compatibility. Synthetic replay also covers exact-job completion,
accepted-never-completes, cancellation, backend restart, missing/reused job IDs,
timeouts, explicit reprints and attributed manual confirmation. [Hardware validation](../operations/hardware-in-the-loop.md)
requires its own authorized environment.
