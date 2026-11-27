# Read-only discovery

Issue [#17](https://github.com/RandomDevelopment/asic-testbench/issues/17) adds a persisted discovery workflow to the developer test suite. The [operator bench](operator-setup.md) uses an explicit single-miner read. All discovery is synthetic replay. It never opens a socket, invokes a scanner, or contacts a miner. An address is a location in the replay scenario, never identity or mutation authority.

The test bench initially fills the discovery range from the appliance's systemd-networkd DHCP lease address and subnet mask. For example, the synthetic lease `192.0.2.143` with mask `255.255.255.0` produces `192.0.2.0/24`. The operator can replace that value before starting discovery. Livewire polling and validation preserve the entered value. Opening or reloading the page reads the current lease again. No discovery starts automatically.

The reader uses `DISCOVERY_DHCP_LEASE_DIRECTORY`, defaulting to `/run/systemd/netif/leases`. It reads only numbered local lease files, never the browser's address, request headers, a container interface, or the router. Missing, unreadable, malformed, conflicting or unsupported leases leave the field empty for manual entry. Multiple leases for the same subnet are accepted. Only IPv4 /24 through /32 subnets, at most 256 addresses, qualify as automatic defaults. Broader subnets leave the field empty; this inference limit does not restrict explicit manual ranges. Other DHCP clients and static network configuration require manual entry. See [container setup](containers.md#dhcp-discovery-default) for the optional read-only host lease mount.

The operator supplies one IPv4 address, a CIDR subnet from /0 through /32, or an inclusive start-end range. For example, `10.0.0.1/27` selects `10.0.0.0` through `10.0.0.31`, and `10.0.0.20-10.0.1.50` selects both endpoints and every address between them. The shorthand `10.0.0.20-50` keeps the first address's first three octets. Surrounding whitespace and spaces around the dash are accepted. CIDRs use the containing subnet, including its network and broadcast addresses. There is no address-count cap. The form shows examples and accepts custom ranges directly.

Each attempt has a total timeout of 1 through 30,000 milliseconds. The first worker starts the clock, and later queue time counts against that deadline. Large ranges can time out partway through. The application validates IPv4 input before dispatch and saves the original scope, inclusive bounds, actor, time, and agent, contract, and parser versions in `discovery_runs`. Older expanded address lists of up to 256 addresses remain readable and their saved `processed` value describes the checked prefix.

Discovery splits unchecked work into up to four lanes. Each lane has a persisted cursor and at most one queued or reserved successor. A job checks up to 32 addresses and stops starting new checks after three seconds in that job. A probe uses at most five seconds or the time left in the run, whichever is shorter. Lane locks let distinct lanes read concurrently while keeping duplicate jobs from checking the same address. The lane cursor, total checked count and any evidence commit together. The database queue can restore jobs from these cursors after an interruption.

Newly built development appliances run four workers on the dedicated `discovery` queue. The regular worker continues to handle application and printing jobs. Custom installations can set `DISCOVERY_QUEUE=discovery` for the web, worker and scheduler services and run four `php artisan queue:work --queue=discovery --sleep=1 --tries=3 --timeout=10` consumers. Without that setting, discovery uses the default queue and parallelism depends on the available workers.

Starting or resuming discovery locks the discovery registry and rejects overlapping pending or running scopes. This compares numeric endpoints without expanding the address list. Disjoint scopes can run together. A terminal run releases its scope.

The built-in scenario maps documentation addresses 192.0.2.1 and 192.0.2.2 to the same approved synthetic S21 observation. Other addresses yield no candidate. This deliberately exercises duplicates. The in-process authenticated client and replay agent use the existing version 1.0 observation operation; the agent API gains no network-discovery endpoint or wider capabilities. An ephemeral credential never enters persistence or logs. Fake backends in tests exercise malformed, partial, and failed results. No replay failure falls back to live access.

Jobs check the pinned API, agent and parser versions before reading. A mismatch records `incompatible_version` and leaves the progress and evidence intact. The operator can start a new run with the installed versions. Retry exhaustion records the fixed `internal_error` code on an active run. Discovery retains per-address allowlisted errors, and checked counts include those results. Cancellation saves the request before waiting for in-flight probes. Cancellation and timeout stop new probes and let already admitted probes commit before releasing the scope. Committed candidates remain available after any terminal state.

The Bench polls every two seconds while the selected run is pending or running. It shows the number of checked addresses, the total in the original scope and the number of candidates found, including duplicate observations. A timed-out run lists the unchecked addresses as up to four inclusive ranges. **Resume discovery** creates a linked continuation with a fresh deadline of the same length. It takes the remaining addresses from the saved cursors and keeps the original scope, checked count and found count. It leaves earlier evidence on the original runs, which the operator can reopen in Recent discovery run. Repeating Resume on the same attempt opens its existing continuation. If continued work times out again, resume the latest attempt. A timed-out run with zero remaining addresses has no Resume button.

The scheduler reconciles active runs once per minute, and the Bench polls through the same enqueue path. Both restore only missing jobs. Recovery preserves committed progress and the original deadline. After a browser refresh, select a recent run to reopen its progress. Terminal runs show the elapsed time from their persisted start and finish. A run cancelled before it starts has no duration.

Candidates retain normalized nullable identity fields, correlation ID, relative replay timestamp, immutable corpus artifact reference and hashes, and application recording time. Empty and duplicate results remain separate observations. Evidence tables reject updates/deletes; scope and terminal runs reject updates. No automatic miner record, pool target, firmware target, pause, or resume command is created. Retention currently preserves all discovery evidence; no automatic purge is implemented. A future retention policy must preserve audit references.

The migration refuses to downgrade while a cancellation is pending. Let the current version finish the cancellation before retrying. Restore a pre-upgrade backup to downgrade if a continuation exists, the checked addresses no longer form one contiguous prefix, or the checked count exceeds the old 32-bit limit of 4,294,967,295.

The standalone compatibility fixture loads the actual scope and DHCP reader classes. It checks legacy-list boundaries, compact manual ranges and automatic subnet inference without application dependencies. It does not exercise database persistence, Livewire or a browser:

```sh
php tests/Fixtures/discovery-dhcp-compatibility.php app/Domain/DiscoveryScope.php app/Infrastructure/DhcpNetwork.php
```

Run the canonical container checks. The database check records test durations in the exported PHPUnit JUnit report under `artifacts/testing/` along with the suite invocation and exit status. It covers an end-to-end replay /22 on the discovery queue and a controlled out-of-order completion and resume:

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
