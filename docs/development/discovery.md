# Read-only discovery

Issue [#17](https://github.com/RandomDevelopment/asic-testbench/issues/17) adds a persisted discovery workflow to the bench. All discovery is synthetic replay. It never opens a socket, invokes a scanner, or contacts a miner. An address is a location in the replay scenario, never identity or mutation authority.

The bench initially fills the discovery range from the appliance's systemd-networkd DHCP lease address and subnet mask. For example, the synthetic lease `192.0.2.143` with mask `255.255.255.0` produces `192.0.2.0/24`. The operator can replace that value before starting discovery. Livewire polling and validation preserve the entered value. Opening or reloading the page reads the current lease again. No discovery starts automatically.

The reader uses `DISCOVERY_DHCP_LEASE_DIRECTORY`, defaulting to `/run/systemd/netif/leases`. It reads only numbered local lease files, never the browser's address, request headers, a container interface, or the router. Missing, unreadable, malformed, conflicting or unsupported leases leave the field empty for manual entry. Multiple leases for the same subnet are accepted. Only IPv4 /24 through /32 subnets, at most 256 addresses, qualify as automatic defaults. Broader subnets leave the field empty; this inference limit does not restrict explicit manual ranges. Other DHCP clients and static network configuration require manual entry. See [container setup](containers.md#dhcp-discovery-default) for the optional read-only host lease mount.

The operator supplies one IPv4 address, a CIDR subnet from /0 through /32, or an inclusive start-end range. For example, `10.0.0.1/27` selects `10.0.0.0` through `10.0.0.31`, and `10.0.0.20-10.0.1.50` selects both endpoints and every address between them. The shorthand `10.0.0.20-50` keeps the first address's first three octets. Surrounding whitespace and spaces around the dash are accepted. CIDRs use the containing subnet, including its network and broadcast addresses. There is no address-count cap. The form shows examples and accepts custom ranges directly.

The total timeout remains 1 through 30,000 milliseconds, including queue and scheduling time after the first job starts. A large range may time out with partial progress. Hostnames, IPv6, shell text, invalid prefixes, and reversed ranges fail validation before dispatch. Scope, inclusive address endpoints, actor, time, and agent, contract, and parser versions are retained in `discovery_runs`. New runs store a compact `start`/`end` object in the `addresses` JSON column and derive one address at a time from the persisted cursor. Earlier runs with expanded address lists of up to 256 addresses, including DHCP /24 runs, remain readable and resumable without rewriting their immutable records. The application authorizes discovery independently of the permanently denied safety-mutation permission.

Starting a scan locks the singleton discovery registry and compares numeric endpoints to reject any address overlap with a pending or running scan, including overlaps between CIDRs and dash ranges. This does not expand the addresses or generate an SQL clause for each address. Disjoint scopes can run together. Completed, cancelled, timed-out, and failed scans release their scopes for rescan. After the run transaction commits, scheduling locks the run and atomically admits at most one queued or reserved successor on the application database queue.

The built-in scenario maps documentation addresses 192.0.2.1 and 192.0.2.2 to the same approved synthetic S21 observation. Other addresses yield no candidate. This deliberately exercises duplicates. The in-process authenticated client and replay agent use the existing version 1.0 observation operation; the agent API gains no network-discovery endpoint or wider capabilities. An ephemeral credential never enters persistence or logs. Fake backends in tests exercise malformed, partial, and failed results. No replay failure falls back to live access.

Each queue job checks the pinned API, agent, and parser versions before starting or resuming. A mismatch fails the run before any backend read, records the allowlisted run-level `incompatible_version` failure code, and preserves its deadline, progress, and evidence. The bench explains this failure and directs the operator to start a new run. The upgrade migration leaves older failure reasons unknown. Existing runs without known parser metadata fail safely rather than adopting the installed parser. Each compatible job processes one address while locking its run row. The first job commits its start and total deadline before reading the backend. An interrupted read retains that deadline on retry, including subsequent scheduling time. A job holds the row for at most the agent's five-second read budget, below its ten-second job timeout. Cancellation waits for an in-flight bounded read to release this row, then prevents later reads. Committed candidates remain available after cancellation, timeout, or failure. After retry exhaustion, the queue failure callback marks an active run failed with the allowlisted `internal_error` code, without storing exception text or changing an existing terminal state. An invalid persisted cursor also fails with this code. The bench shows a fixed explanation on reopening the run. Per-target errors contain allowlisted codes only. `completed` means every requested location was checked, including failed checks; it does not prove that a device is healthy.

The bench polls persisted progress and schedules the next job only when no queued or reserved discovery job remains. Repeated polls do not build a queue backlog. The application's `schedule:work` service also reconciles every pending or running discovery once per minute through the same locked enqueue path. It recovers lost queue work without an open browser and skips terminal runs. Recovery preserves committed evidence, progress, and the original deadline; an expired running scan times out when its recovered job executes. A repeat job reads the committed cursor; it cannot duplicate a committed address. After a browser refresh, select a recent run to resume its progress view. Terminal runs show duration in seconds from their persisted start and finish times, so reopening a run does not increase its duration. A run cancelled before it starts reports that duration is unavailable. Pending/running jobs can also be redispatched with `app(Discovery::class)->enqueue($runId)` by a trusted application caller. Discovery is bounded intake work; miner-test orchestration remains owned by issues #23 and #24.

Candidates retain normalized nullable identity fields, correlation ID, relative replay timestamp, immutable corpus artifact reference and hashes, and application recording time. Empty and duplicate results remain separate observations. Evidence tables reject updates/deletes; scope and terminal runs reject updates. No automatic miner record, pool target, firmware target, pause, or resume command is created. Retention currently preserves all discovery evidence; no automatic purge is implemented. A future retention policy must preserve audit references.

The standalone compatibility fixture loads the actual scope and DHCP reader classes. It checks legacy-list boundaries, compact manual ranges and automatic subnet inference without application dependencies. It does not exercise database persistence, Livewire or a browser:

```sh
php tests/Fixtures/discovery-dhcp-compatibility.php app/Domain/DiscoveryScope.php app/Infrastructure/DhcpNetwork.php
```

Run the canonical container checks:

```sh
./scripts/testing/run.sh unit --filter 'DhcpNetworkTest|DiscoveryScopeTest'
./scripts/testing/run.sh database --filter DiscoveryTest
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh full
```

The first commit `9eb81ca` contains tests before implementation. The standalone scope tests failed with exit 2 because `DiscoveryScope` was absent, then passed with two tests and twelve assertions after implementation. The standalone check used PHPUnit 12.5.38 and host PHP 8.4.26 with a task-local mbstring module; it is not the canonical PHP 8.5 container suite. Hosted run [38165115220](https://github.com/RandomDevelopment/asic-testbench/actions/runs/38165115220) tests the test-only commit separately. PR evidence records final canonical results.

Hardware discovery requires separate operator authorization, a reviewed live adapter, exact scope limits, network denial tests, and dedicated hardware validation. Synthetic replay proves the software flow only.

The standalone [destination-admission contract](destination-admission.md) defines explicit private
miner admission and management/container exclusions for future live reads. A bounded replay scope
does not grant contact permission. Consuming integration and issue #59 review remain open.
