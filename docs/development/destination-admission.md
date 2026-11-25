# Destination admission

Issue [#108](https://github.com/RandomDevelopment/asic-testbench/issues/108) adds a standalone,
default-deny policy for outbound adapters. The policy performs no DNS lookup, opens no socket,
loads no credentials and registers no application service. General miner and firmware workflows
remain replay-only. The [direct IPP adapter](printing.md#live-configuration-and-credentials) consumes this
policy but live printing is disabled by default and requires separate deployment authorization.
The separately requested [development MVP](mvp.md) consumes this policy at its experimental,
explicitly authorized fixed-command S21 TCP read boundary. Its software checks do not establish
hardware compatibility.

The executable contract is [DestinationPolicy](../../app/Domain/DestinationPolicy.php),
[DestinationPurpose](../../app/Domain/DestinationPurpose.php) and
[DestinationAdmission](../../app/Domain/DestinationAdmission.php).
[DestinationPolicyTest](../../tests/Unit/DestinationPolicyTest.php) supplies synthetic resolution
snapshots and a fake adapter. Its resolver, connection, credential and response callbacks never
contact a device or service. These are policy tests, not evidence that a live client enforces it.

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
  within the limit and an unexpired budget. All redirects and error statuses fail closed. A future
  raw TCP adapter may supply status 200 only after validating its native successful response frame.

The [read-only firmware planner](../firmware-transitions.md) uses libcurl with an admitted literal IPv4, fixed ports and paths, and proxy and redirect handling disabled. It sends no credentials. The literal URL pins the address and port before connection, and the adapter checks the observed peer and deadline before returning the response.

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
  `https` and `tcp`. Printing supports `ipp` and `ipps`. Artifact acquisition and update metadata
  support only `https`. Ports are integers from 1 through 65535, subject to the protected-port denial.
- `timeout_ms` is an integer from 1 through 30000. `max_response_bytes` is an integer from 1 through
  67108864. They are ceilings, not permission to extend a workflow deadline or allocate that much memory.

One rule must admit the purpose, host, scheme, port and entire address set together. The policy never
combines parts of different rules. A read grant does not authorize a mutation; artifact and update
grants do not authorize control traffic or each other.

URIs require a lowercase scheme, `://`, a host, an explicit decimal port and an optional absolute
path. Bracket IPv6 literals. The parser rejects userinfo, queries, fragments, whitespace, control
characters, backslashes, Unicode hostnames, scoped IPv6, encoded authorities, trailing dots and
alternate numeric IPv4 forms. ASCII punycode names require their own exact configured host.
Raw TCP permits only an empty path or `/`. Signed query URLs and ambient cookies are unsupported.
Keep download tokens in an approved secret store and obtain them after peer validation.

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

## Future adapter requirements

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
   Redirect responses end the exchange without resolving `Location` or forwarding credentials,
   including same-origin, relative and downgrade redirects. Redirect support needs a contract revision.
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

## Verification and open integration work

Run these existing canonical commands. No dependency, container or test-runner change is required.

```sh
./scripts/testing/run.sh unit --filter DestinationPolicyTest
./scripts/testing/run.sh unit
./scripts/testing/run.sh quality
./scripts/testing/run.sh analyse
git diff --check
python3 scripts/validate-adrs.py
```

The tests cover separate purposes, explicit private admission, intrinsic and topology exclusions,
parser ambiguity, whole-rule matching, mixed resolution, changed DNS, peer mismatch before
credentials, proxy rejection, redirects, deadlines, cumulative size limits, error redaction and cleanup.
The [IPP transport tests](../../tests/Unit/IppTest.php) also exercise the actual `DirectIpp` policy
boundary with local socket pairs and substituted connection, peer and TLS methods. They prove
denial before connection, peer and TLS rejection before request bytes or credentials, response
limits and cleanup. They contact no printer and do not establish live TLS or printer compatibility.
The [printing integration tests](../../tests/Database/PrintingTest.php) check disabled live submission
and invalid destination configuration. These consumers do not enable live transport. Consuming integration and the
[#59 network-scope review](https://github.com/RandomDevelopment/asic-testbench/issues/59) must verify
actual enforcement before one can be enabled.

The threat-model draft belongs to [PR #110](https://github.com/RandomDevelopment/asic-testbench/pull/110)
and is absent from this main-based tree. Its owner must link this document and `DestinationPolicyTest`
from T03 and the evidence map in `docs/architecture/threat-model.md`, preserving the historical
`e78b590` attribution. That linkage acceptance criterion remains open here.

The merged firmware implementation links this policy from the [exact-target contract](exact-targets.md),
[firmware driver](firmware-drivers.md), [vendor adapters](firmware-vendor-adapters.md) and
[private catalog intake](firmware-catalog.md). [Release verification](releases.md) documents the
separate artifact-acquisition and update-metadata purposes. Those implementations use replay or
supplied local files. Future transports must prove pinned-peer, credential, deadline and byte-limit
enforcement for every vendor-tool subprocess and secondary download. A tool that performs hidden
DNS, redirects or network access cannot safely consume a caller-only admission check. These live
integration requirements belong to the consuming adapter issues and do not expand this policy issue
into live-adapter implementation.
