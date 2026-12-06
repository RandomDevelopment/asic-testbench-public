# Destination admission

The policy for [#108](https://github.com/RandomDevelopment/asic-testbench/issues/108) is defined in
[DestinationPolicy](../../app/Domain/DestinationPolicy.php),
[DestinationPurpose](../../app/Domain/DestinationPurpose.php) and
[DestinationAdmission](../../app/Domain/DestinationAdmission.php). The policy evaluates supplied
addresses and opens no connections. Live consumers use it at the socket boundary.

- The [S21 reader](../../app/Infrastructure/MinerAgent/S21Observation.php),
  [AsicRs client](../../app/Infrastructure/MinerAgent/AsicRsClient.php),
  [VNish bench](../../app/Infrastructure/MinerAgent/VnishBench.php), and Rust
  [asic-rs admission policy](../../miner-agent/asic-rs/src/admission.rs) admit literal miner
  addresses and discovery scopes within the configured bench networks and apply site exclusions
  plus intrinsic forbidden ranges. `AsicRsClient` also restricts its own HTTP calls to loopback
  (`127.0.0.1` or `[::1]`) with proxy support disabled. VNish keeps exact-target identity and
  fencing checks for mutations, and HTTP transport checks connected peers via libcurl.
- [Direct IPP](printing.md#live-configuration-and-credentials) validates the actual peer.
  The appliance's patched CUPS checks the separate printer connection during setup, jobs and
  status polling. It reads exact queue grants produced by the shared policy.
- The [development updater](automatic-updates.md#github-release-and-trust) admits metadata and
  bundle downloads under separate purposes. The host adapter calls the same policy before
  connection and on the actual TCP peer.

## API

Construct `DestinationPolicy` with a list of rules, a list of `deniedNetworks`, and a list of
`deniedHosts`. All default to empty lists. An empty policy admits nothing. No environment variables,
database settings, service bindings or configuration-file format are added.

`admit(purpose, uri, resolvedAddresses, nowMs, deadlineMs, proxy)` returns an immutable
`DestinationAdmission` or throws `DestinationDenied` with only `destination_denied` as its message.
The purpose is a `DestinationPurpose` enum or its exact string value. Unsupported values fail closed.
`proxy` defaults to `null`, which asserts a direct connection with no effective proxy. Every other
value is rejected, including an empty string. The policy does not read proxy environment variables.

The admission contains purpose, normalized scheme/host/port, the complete admitted address set,
request start, capped deadline and response-byte limit. It contains no URI path, query or credential.
It is an in-process decision, not a signed capability or proof of authorization.

- `remainingMs(nowMs)` returns the remaining total budget. Expiry and a clock value before the
  retained start fail closed.
- `assertPeer(address, port, nowMs)` requires an actual peer from the pinned address set, the exact
  port and an unexpired budget. Call it before obtaining credentials or sending request data.
- `assertResponse(status, receivedBytes, nowMs)` accepts only 2xx status, a cumulative byte count
  within the limit and an unexpired budget. It never accepts a redirect as a successful response.
  The GitHub artifact adapter handles its explicitly permitted redirect separately.

Malformed configuration raises `InvalidArgumentException` with `invalid_destination_policy`.
Neither policy error attaches a previous exception or echoes input. Adapters must separately replace
resolver, TLS and transport exceptions with an allowlisted error without an exception chain. Never
log raw exception traces, URLs, headers, environment dumps, request bodies or rejected input.

## Configuration contract

Each rule contains exactly these keys. Values have their PHP types, without scalar coercion.

- `purpose` is a `DestinationPurpose` enum. The values are `miner_read`, `miner_mutation`,
  `artifact_acquisition`, `printing` and `update_metadata`.
- `host` is a canonical lowercase ASCII hostname or IP address. Only miner reads may use `null`.
  That exception admits literal IPs in the rule's networks, never arbitrary DNS names. Mutations
  require one exact literal IP as `host`; the caller must also match it to the current target manifest.
- `networks` is a nonempty list of canonical aligned IPv4 or IPv6 CIDRs. Every address must match
  this list as well as the host restriction. Use `/32` or `/128` for a single address. Prefix zero,
  malformed CIDRs, nonaligned networks and noncanonical representations are rejected.
- `scheme` and `port` form one exact endpoint tuple. Miner reads and mutations support `http`,
  `https` and `tcp`. Miner reads also support the existing VNish log WebSocket. Printing supports `ipp` and `ipps`. Artifact acquisition and update metadata
  support only `https`. Ports are integers from 1 through 65535, subject to the protected-port denial.
- `timeout_ms` is an integer from 1 through 30000. `max_response_bytes` is an integer from 1 through
  67108864. Artifact acquisition supports up to 300000 ms and 1073872896 bytes, including
  128 KiB for HTTP headers and framing above the existing 1 GiB payload cap.

One rule must admit the purpose, host, scheme, port and entire address set together. The policy never
combines parts of different rules. A read grant does not authorize a mutation; artifact and update
grants do not authorize control traffic or each other.

URIs require a lowercase scheme, `://`, a host, an explicit decimal port and an optional absolute
path. Bracket IPv6 literals. The parser rejects userinfo, queries, fragments, whitespace, control
characters, backslashes, Unicode hostnames, scoped IPv6, encoded authorities, trailing dots and
alternate numeric IPv4 forms. ASCII punycode names require their own exact configured host.
Raw TCP permits only an empty path or `/`. The destination URI passed to the policy excludes
query strings. The GitHub artifact adapter permits signed request queries only on separately
admitted HTTPS asset redirect hops. It sends no authorization headers or cookies.

## Address exclusions and private exceptions

Explicit private miner ranges are supported. A configured range is the exception to default denial,
not blanket permission to use private services. Exact configured printer hosts may also resolve to
approved private addresses. Artifact and update acquisition always reject RFC1918 and IPv6 ULA
destinations, even when a rule includes them. A private mirror needs a separately reviewed extension.

Intrinsic exclusions cannot be overridden by a rule. They cover IPv4 unspecified/current-network,
loopback, link-local, shared carrier space, multicast and reserved ranges, plus the Azure platform
address. This blocks metadata addresses such as `169.254.169.254` and `100.100.100.200`. Intrinsic
IPv6 exclusions also block AWS `fd00:ec2::254` and Google `fd20:ce::254` metadata endpoints,
including when a rule admits their surrounding ULA range. IPv6 admits
only global unicast and ULA, then excludes IETF special-purpose and 6to4 ranges. Unspecified,
loopback, link-local, multicast, IPv4-mapped IPv6, NAT64 and transition addresses fail closed.

Protected ports 22, 23, 2375, 2376, 3306, 5432, 6379, 6443 and 11211 are always denied. Built-in host
denials cover localhost and its subdomains, known metadata names and common container-control and
database aliases. These lists do not identify every management service or custom port.

Before live use, the installation must supply `deniedNetworks` and `deniedHosts` for its actual
management interfaces, database/control services, container networks, host gateways and other
non-miner infrastructure. Denials override every allow rule, including an exact host rule.
A service on port 80 can still be management infrastructure. The policy cannot infer its role from
an address. Missing or stale topology exclusions block live-adapter acceptance.

## Synthetic configuration example

This constructs a policy and evaluates a supplied snapshot. It makes no connection. The private
range is invented test data and is not an installation default or an instruction to scan a LAN.

```php
use App\Domain\DestinationPolicy;
use App\Domain\DestinationPurpose;

$policy = new DestinationPolicy(
    rules: [[
        'purpose' => DestinationPurpose::MinerRead,
        'host' => null,
        'networks' => ['192.168.40.0/24'],
        'scheme' => 'http',
        'port' => 80,
        'timeout_ms' => 1000,
        'max_response_bytes' => 65536,
    ]],
    deniedNetworks: ['192.168.40.1/32', '192.168.40.128/25', '172.18.0.0/16'],
    deniedHosts: ['admin.example.invalid'],
);
$admission = $policy->admit(
    DestinationPurpose::MinerRead,
    'http://192.168.40.20:80/status',
    ['192.168.40.20'],
    nowMs: 100,
    deadlineMs: 1100,
);
$admission->assertPeer('192.168.40.20', 80, 101);
$admission->assertResponse(200, 32, 102);
```

For an exact mutation, use a separate rule with `DestinationPurpose::MinerMutation` and
`host: '192.168.40.20'`. For acquisition, use `DestinationPurpose::ArtifactAcquisition`, an exact
host such as `artifacts.example.invalid`, an explicit address range such as `203.0.113.0/24`,
`scheme: 'https'` and `port: 443`. Neither grant inherits the example read rule.

## Transport requirements

1. Start one monotonic deadline before DNS resolution. Cap it by the caller's original remaining
   workflow budget and the configured rule timeout. Apply it to resolution, connection, TLS,
   authentication, response headers and every body chunk. A retry cannot reset the original deadline.
2. Resolve the intended host to a complete bounded A/AAAA snapshot. The policy accepts 1 through 16
   addresses and rejects malformed, empty, non-list or mixed allowed/denied results. Never truncate
   answers to rescue admission. Resolver failure or an incomplete result must stop before connect.
   A literal URI must have exactly its own address as the snapshot.
3. Admit the snapshot, check the remaining deadline after resolution, and connect directly to one
   pinned address and port. Disable the transport's own DNS resolution, proxy inheritance, fallback
   addresses, redirects, retries and alternate-connection mechanisms. Keep the original admitted
   host for protocol authority, HTTPS SNI and certificate hostname verification.
4. Inspect the actual connected peer and call `assertPeer` before obtaining credentials or sending
   any HTTP/protocol request bytes. Fail closed if the library cannot expose this boundary. TLS
   handshakes must not include client credentials, early data or automatic authentication before the
   peer check. A new connection needs a peer check; a new request needs fresh snapshot admission.
   Pool reuse, HTTP/2 origin coalescing and automatic reconnects must not bypass either check.
5. Keep credentials scoped to the admitted purpose, scheme, host and port. Never reuse miner-control
   credentials for acquisition, printing or updates. Require explicit approval for credentials over
   plaintext miner protocols. Disable cookies, netrc, ambient authentication and client certificates.
   Control transports and update metadata stop on redirects. The anonymous GitHub artifact adapter
   checks its configured redirect hosts and admits the complete fresh snapshot for each hop under
   the original deadline. It rejects redirects to the API host, relative locations and downgrades.
6. Count cumulative received bytes before retaining each chunk. Enforce the ceiling on both encoded
   and decoded bodies, including headers and protocol framing, regardless of `Content-Length`.
   Bound decompression separately or disable it. Close connections and discard partial responses on
   failure, expiry or cancellation. The pure policy cannot interrupt a blocked resolver or read;
   the transport must enforce the remaining budget during I/O, not just after it returns.
7. Translate failures into redacted allowlisted codes without raw input or exception chains.
   The fake adapter tests demonstrate cleanup and this redaction boundary. They do not prove that a
   particular DNS, HTTP, IPP, ASIC.rs or vendor-tool implementation can enforce it.

Admission does not replace current authorization, exact-target identity, lease fencing, firmware
compatibility, approved artifact provenance/hash/signature checks or post-operation verification.
Keep the [exact-target contract](exact-targets.md),
[typed-agent ADR](../adr/ADR-0004-typed-versioned-agent-apis.md) and
[separate hardware authorization](../operations/hardware-in-the-loop.md) requirements intact.
The readiness classifier in issue #53 grants no permission to contact a destination.

## Verification and remaining deployment work

```sh
./scripts/testing/run.sh unit --filter 'DestinationPolicyTest|VnishBenchTest|S21ObservationTest|IppTest'
python3 -m unittest discover -s tests -p 'test_mvp*.py'
cc -std=c11 -Wall -Wextra -Werror tests/Unit/cups-destination.c -o /tmp/testbench-cups-destination
/tmp/testbench-cups-destination
git diff --check
python3 scripts/validate-adrs.py
```

The [policy tests](../../tests/Unit/DestinationPolicyTest.php) exercise the host policy helper with
supplied address snapshots. The transport tests use substituted DNS, peers and CUPS commands.
They cover policy denial before dispatch, changed peers, revocation, response bounds and cleanup.
PHPUnit's JUnit reports and the repository test results record durations and outcomes.

The [#59 network-scope review](https://github.com/RandomDevelopment/asic-testbench/issues/59)
still owns verification of site management, host gateways, service networks and approved
printer and miner addresses. The offline tests do not establish site settings, hardware
compatibility or physical print and stopped-state behavior. Firmware vendor execution remains
disabled and needs the separate checks described in the [exact-target contract](exact-targets.md).
