# Read-only miner-agent contract

Issue [#16](https://github.com/RandomDevelopment/asic-testbench/issues/16) adds an authenticated replay boundary for the future ASIC.rs adapter. Laravel owns authorization, workflow state, and audit history under [ADR-0001](../adr/ADR-0001-laravel-owned-orchestration.md) and [ADR-0004](../adr/ADR-0004-typed-versioned-agent-apis.md). This implementation installs no ASIC.rs runtime and proves no vendor or hardware compatibility. It reads one approved synthetic snapshot from the existing corpus.

## Transport and authentication

Resolve `App\Infrastructure\MinerAgent\Client` from Laravel's container. It sends JSON by `POST` to the fixed internal URL `http://miner-agent:8081/v1/read`. It disables redirects and bounds connection and total request time. Guzzle drains the response under its transport deadline into a sink that rejects writes beyond 65,536 bytes. The service accepts only that method, path, and `application/json` content type. There are no browser routes or public ports.

Set the same randomly generated `MINER_AGENT_TOKEN` in the instance environment for Laravel and the agent. At least 32 bytes are required. The header is `Authorization: Bearer <token>`. Empty or short configuration fails closed. There is no committed credential or default password. Rotate the token by replacing the instance value and recreating the agent and application processes together. There is no overlap window for old tokens.

Start the service with `docker compose --profile replay-agent up -d --build miner-agent` using the existing instance configuration. The image uses the project's pinned PHP 8.5 base, UID 65534, a read-only filesystem, no Linux capabilities, and the private internal application network. It contains only the contract code, router, one approved fixture, and an offline package probe. It receives no database password, application key, storage volume, device, or host network.

The PHP built-in server serializes replay requests and is limited to this internal development service. Replace the HTTP server and review rate, concurrency, transport encryption, and cancellation behavior before enabling a live adapter. This issue does not authorize such an adapter.

## Request schema

`Contract::request` is the executable schema used by both sides. All listed fields are required; extra fields and type coercion are rejected. JSON nesting is limited to 16 levels and request bodies to 32,768 bytes.

| Field | Contract 1.0 |
| --- | --- |
| `api_version` | Exactly `"1.0"`. |
| `correlation_id` | Lowercase UUID version 4. The caller creates and retains it. |
| `operation` | One of `health`, `capabilities`, `observation`, `telemetry`, `pools`, `runtime_status`. |
| `target` | `null` for health/capabilities, otherwise exactly `"s21/healthy-pass"`. This is a fixture selector, not a miner identity or address. |
| `timeout_ms` | Integer from 1 through 5,000. |
| `deadline_ms` | Absolute Unix milliseconds, no later than receiver time plus `timeout_ms`. Expired deadlines return `timeout`. |
| `cancelled` | Boolean. `true` cancels before replay. |
| `replay_time_ms` | Integer from 0 through 3,600,000 on the fixture's relative timeline. It never means a live observation time. |
| `max_age_ms` | Integer from 0 through 30,000. Future or older observations fail as `stale_data`. |

The client defaults to a 5,000 ms deadline, replay time 366,000 ms, and maximum age 30,000 ms. Agent and client check deadlines and cooperative cancellation before dispatch and after replay/transport. The client's optional cancellation callback can discard a result after dispatch. The server also checks a detected HTTP disconnect. There is no long-running operation, asynchronous cancellation endpoint, persisted cancellation record, or retry loop. Synchronized instance clocks are required for absolute deadlines. Workflow cancellation and reconciliation belong to later persisted-workflow issues.

```php
use App\Infrastructure\MinerAgent\Client;
use Illuminate\Support\Str;

$result = app(Client::class)->read(
    'telemetry',
    's21/healthy-pass',
    (string) Str::uuid(),
);
```

## Response and capability schemas

Every response contains exactly `api_version`, `agent_version`, `correlation_id`, `operation`, `replayed`, `data`, `artifact`, `observed_at_ms`, and `error`. `api_version` is `"1.0"`, `agent_version` is `"replay-1.0.0"`, and `replayed` is always `true`. Correlation and operation echo the validated request. Authentication errors return null correlation and operation because authentication precedes parsing.

`Contract::response` validates the entire result before Laravel consumes it. Every nested object rejects extra fields. Unknown scalar facts are explicit `null`; false booleans and zero measurements remain distinct from unknown values. No successful health result implies that a miner is reachable or stopped.

| Operation | Exact `data` fields |
| --- | --- |
| `health` | `status: "ok"`, describing only the replay process. |
| `capabilities` | `operations`, the six-operation ordered allowlist; `max_timeout_ms: 5000`. |
| `observation` | Nullable strings `model`, `mac_address`, `serial_number`, `controller_id`, restricted to 80 identifier characters. |
| `telemetry` | Nullable numbers `hashrate_ths`, `power_w`, `temperature_c`; `boards`; `shares`. Numbers must be finite with magnitude at most 1,000,000. |
| `pools` | `pools`, containing the snapshot's synthetic URL and a worker value of `"[redacted]"`. Credentials and credential references are omitted. |
| `runtime_status` | Nullable booleans `mining`, `paused`. The selected snapshot omits the pause flag, so `paused` is unknown even when mining is true. |

Each board contains exactly `chain`, `asic_count`, `chip_temp_c`, `pcb_temp_c`, and `fan_rpm`. Counts are nullable integers from 0 through 1,000,000; temperatures are nullable numbers. Fan RPM lists contain integers from 0 through 100,000. Shares contain exactly nullable integer `accepted` and `rejected` counts. Board, pool, and fan lists each allow at most 16 entries. Each pool contains exactly `url` and `worker`. Version 1.0 pins the single synthetic pool URL; other URLs require a reviewed contract revision.

Health/capabilities have null artifact and observation time. Other operations return `observed_at_ms: 366000` on the replay timeline and the same immutable artifact reference. The reference contains exactly `fixture`, `fixture_sha256`, `ref`, `sha256`, `source_class`, and `parser_version`. It pins fixture `s21/healthy-pass`, source hash `39c3bd26cfce7fa27d15900c6a3d52a462a658cb266fb11368540c319ea6699e`, raw reference `synthetic-observation-s21-1`, raw SHA-256 `bdeeea8c7e743665e49ccfe1bf5a75d056fed93832ccd2ee370976f473e68dcc`, source class `synthetic`, and parser `miner-replay-1.0.0`. The agent verifies both canonical hashes before returning evidence. The raw artifact resolves inside the packaged corpus, not through a caller-supplied URL or filesystem path. No artifact or history is overwritten.

## Error schema and redaction

Failures have null data, artifact, and observation time. `error` contains exactly `code` and boolean `retryable`. Codes are `unauthenticated`, `invalid_request`, `unsupported_version`, `unsupported_operation`, `unsupported_target`, `timeout`, `cancelled`, `stale_data`, `malformed_result`, and `transport_error`. Only timeout and transport errors advertise retryability; callers still decide whether to retry. A successful response has `error: null`. The read-only endpoint returns these structured envelopes with HTTP 200; callers must inspect the contract result. The Laravel client throws `Failure` with only the validated code and no attached transport exception or raw body.

Structured stdout logs contain only validated correlation ID, allowlisted operation, outcome code, and `replayed: true`. Tokens, request bodies, pool workers, exception text, target lists, and raw payloads never enter logs. The image suppresses the built-in server's request logs because URLs can contain secrets. Errors never echo rejected input. The approved fixture stays unchanged and already has the corpus's recorded redaction reviews.

## Versioning and safety boundary

The separate live S21 and MegaMiner bench adapters use [destination admission](destination-admission.md) and the bundled `asic-rs` `0.8.11` runtime inside `observation-agent` for configured literal miner IPs and admitted discovery ranges. Offline tests cover denied destinations, auth failures, and the loopback transport boundary. Site verification under #59 and operator authorization remain separate requirements.

In the Contract 1.0 replay service (`miner-agent:8081`), unknown versions, operations, extra keys, addresses, ranges, target lists, and shell text fail closed. Capability discovery advertises reads only, with no pool/settings writes, pause, resume, firmware, discovery, or arbitrary-command endpoints. Live `observation-agent:8082` operations are governed separately below. Issue [#36](https://github.com/RandomDevelopment/asic-testbench/issues/36) owns later mutations after identity, leases, authorization, and persisted workflows exist. Issues #30 through #40 own firmware adapters.

Keep contract 1.0 stable. Adding a fixture, changing normalization, or widening capabilities requires new shared contract tests, reviewed provenance/redaction, and an explicit version revision. A live transport/backend requires separate operator authorization and the safety review described above. Never substitute live access when a replay fails.

## Verification

The shared tests exercise the same service and client schemas in process. Laravel integration tests replace the HTTP handler with an in-process replay and check the fixed agent URL, transport options, and bounded sink. The unconfigured-client test prevents stray requests and verifies that nothing is sent. No agent test contacts a miner or external network. The package probe also uses an in-process transport. Existing container lifecycle tests still use their private container network for application and database checks.

```bash
./scripts/testing/run.sh unit --filter MinerAgentContractTest
./scripts/testing/run.sh test --filter MinerAgent
./scripts/testing/run.sh format
./scripts/testing/run.sh analyse
./scripts/ci/run.sh containers --shard 1/4
./scripts/ci/run.sh full
```

The existing application task automatically discovers unit and feature tests. The runtime container shard builds the isolated agent image and streams `scripts/testing/agent-probe.php` into `php /dev/stdin` at `/workspace` to run all six reads without a network transport. The probe is not shipped in the agent image and checks that executable test probes are absent. Existing project cleanup owns the image and container. Syntax, formatter, static analysis and source policy include the router and contract code. CI needs no live token, hardware, firmware binary, runner configuration change or LAN.


## Live observation and MegaMiner bench agent

The `observation-agent` container runs `/usr/local/bin/asic-rs-agent` (`asic-rs` `0.8.11`) bound to `127.0.0.1:8083` with a per-boot random internal bearer token (`ASIC_RS_INTERNAL_TOKEN`), supervising the PHP server on `0.0.0.0:8082`. Both the PHP layer (`VnishBenchConfig`, `AsicRsClient`) and the Rust daemon (`AdmissionPolicy`) enforce `VNISH_BENCH_NETWORK` and `VNISH_BENCH_DENIED_NETWORKS` before scanning or contacting a miner.

- `POST /v1/discover` accepts a `discover-v1` HMAC signature and a run ID. It requires the reviewed scope to fit within a connected appliance subnet, up to 1,024 addresses. The agent excludes appliance addresses, gateways, subnet boundaries and site exclusions. It uses the asic-rs HTTP read helper for VNish and stock Bitmain identity without credentials or redirects. The `truncated` flag marks a scan that reached its deadline before every target finished.
- `POST /v1/identify` and `POST /v1/firmware` perform authenticated identification against an exact target with configured credentials (`VNISH_BENCH_PASSWORD`, `BITMAIN_BENCH_USERNAME`, `BITMAIN_BENCH_PASSWORD`, `ASIC_RS_AUTH_JSON`, and `/run/testbench-bench/config.json`) and report `auth_failed` explicitly instead of masking authentication failures as `unsupported`.
- `POST /v1/telemetry` and `POST /v1/observe` read miner telemetry via `asic-rs` `get_data_checked()`.
- `POST /v1/pools` supports read-only pool reads and HMAC-signed (`pools-v1`), 30-second `deadline_ms`, mandatory `expected_identity`-verified pool writes on firmwares where `supports_pools_config` is true.
- `POST /v1/bench` runs the HMAC-signed (`bench-v1`) [MegaMiner bench](../operations/megaminer-bench.md) flow using `asic-rs` for `identify` (and stopped-state hashrate fallback), while MegaMiner VNish pool settings (`restart_required`/`reboot_required` apply flags), sensor settings, restart, reboot, resume, and pause stay under the fenced bench agent.
