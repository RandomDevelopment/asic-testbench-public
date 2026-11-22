# Synthetic firmware vendor adapters

Issues #34 and #35 add `HashcoreAdapter` and `BraiinsAdapter` under `app/Infrastructure/Firmware`. They share `VendorAdapter` and the final fake transport `VendorReplay`. They consume the existing [firmware plan](firmware-drivers.md) and [exact-target contract](exact-targets.md). Live execution is disabled. These classes do not contain, download or execute vendor tools or firmware.

The schema `synthetic-vendor-adapter-1.0` describes application data for a fake exchange. It is not a vendor CLI contract. No reviewed HashCore or Braiins command flags, exit meanings, output captures or hardware compatibility are established here. `synthetic-tool-1.0`, `S21` and `synthetic-board` name software test inputs only. Synthetic hashes identify fixture data, not verified vendor binaries or firmware bytes.

## Supported synthetic transitions

`BraiinsAdapter` performs `restore_stock` only for a frozen Braiins source at `synthetic-1.0`. The approved plan must contain a stock intermediate at `synthetic-stock-1.0`.

`HashcoreAdapter` performs `install_destination` for stock or VNish at `synthetic-1.0`, or for the exact verified stock intermediate of a Braiins plan. It rejects an unrestored Braiins source. Destination firmware is the plan's VNish artifact at `synthetic-2.0`. Both adapters require the existing synthetic distributor, model and control board.

## Typed invocation and caller contract

Both adapters have the same methods:

```php
$adapter = new HashcoreAdapter(fn () => now()->getTimestampMs());
$invocation = $adapter->plan($manifest, $plan, $before);
$result = $adapter->execute(
    $manifest, $plan, $before, new VendorReplay,
    $guard, $cancelled, $deadlineMs,
);
```

`$manifest`, `$plan` and `$before` have their existing exact-target, firmware-plan and session-observation shapes. `plan` validates them and throws `WorkflowFailure` on failure. `execute` returns normalized failures. Its optional final `$tool` argument lets contract tests supply metadata. Any difference from `tool()` blocks dispatch. An optional constructor clock returns integer milliseconds.

The invocation has exactly these fields:

- `schema_version`, `adapter_version`, `source_class: synthetic` and the adapter's fixed `operation`.
- `execution_key`, formed from the manifest UUID and operation, `manifest_id` and the frozen keyed `plan_hash`.
- One `target` with model, MAC, serial, controller, exact IPv4 address and expected source family/version.
- `source`, `artifact` and pinned `tool` metadata. The artifact retains its complete approved provenance.

There is no executable, command, argument list, environment, subnet or batch field. Unknown request fields fail the existing firmware schema. Neither adapters nor transport call a process or network API. The invocation excludes pool data and secret references.

The session caller must authenticate the signed manifest and keyed plan digest, check catalog admission and byte-verification policy, and supply a fresh observation under both fenced leases. It must hold the paired lease transaction around execution and state/evidence persistence, and reject a prior effect for the same manifest and stage before dispatch. The adapter calls `$guard` immediately before the exchange and again after parsing. That callback must recheck current authorization, workflow state, both fences and durable duplicate exclusion. The in-memory transport does not provide cross-process idempotency or persisted authorization. Duplicate session delivery must return retained evidence or reject before another exchange.

The adapter checks manifest creation/expiry, cancellation and the original deadline. Its maximum duration is 10,000 milliseconds, capped by manifest expiry. It compares the exact source IP and retained identity immediately before the fake boundary. A Braiins intermediate changes only the expected firmware fields. Frozen source and artifact hashes must still match. After the fake reboot, rediscovery can change the single IPv4 address only when MAC, model, serial and controller match. Verification also requires exact firmware family, version, distributor, board and artifact hash.

## Pinned metadata

`tool()` returns a synthetic versioned metadata record. It includes the tool name, exact version, original-source reference, expected SHA-256, notices reference, redistribution status, model and board lists, supported source versions and operation, verification method, policy, reviewer and approval. The fixed policy is `synthetic-only-1.0`; redistribution status is `no-vendor-binary`. These values do not admit a real third-party artifact.

Real tool metadata must live in an immutable reviewed manifest outside executable code, as required by [ADR-0011](../adr/ADR-0011-third-party-provenance-outside-executable-code.md). A future real tool needs its exact vendor release, original acquisition source, retrieval date, hashes and required signatures, notices/license, redistribution determination, compatible model/board/source states and supported transitions. A mutable URL or archive filename cannot supply tool identity. The existing synthetic firmware manifest contract remains unchanged.

Before live execution, each vendor transport must enforce [destination admission](destination-admission.md) for its actual connected peers. Artifact acquisition and miner control need separate purpose grants and credentials. Hidden DNS, redirects, subprocess networking and secondary downloads must obey the same pinned-peer checks, original deadline and response limits. A caller-only URL check cannot prove this. Live execution remains disabled pending consuming integration and issue #59 review.

## Replay output and deterministic fixtures

`VendorReplay` takes an optional closure with arguments `array $invocation`, `int $deadlineMs` and `Closure $cancelled`. The default returns `VendorReplay::fixture($invocation, 'success')`. Its public `calls` counter is test instrumentation. The deterministic fixture factory accepts:

```text
success
failure
interrupted
timeout
ambiguous
firmware_mismatch
identity_mismatch
no_reboot
no_rediscovery
```

Every fixture declares `source_class: synthetic`. These are generated test records, not reviewed vendor captures. Unknown scenarios fail. Parent-owned fixture-corpus work covers on-disk scenario provenance separately.

The output envelope has exactly `schema_version: synthetic-vendor-output-1.0`, `source_class`, `execution_key`, `invocation_sha256`, `outcome`, `exit_code`, `elapsed_ms`, `completed_stages`, `stdout`, `stderr` and `readback`. The invocation hash binds all frozen input fields. Callback keys or hashes from another request fail. The parser rejects unknown fields, unsupported versions, malformed timing, unexpected stages and inconsistent exit/outcome combinations. Synthetic exit values are zero for success, one for failure and null for interrupted, timed out or ambiguous outcomes. They do not describe real vendor exit codes.

Success requires the exact stage sequence of the fixed operation, `reboot`, `rediscover` and `verify`. Its readback contains only `identity` and `firmware`. Failure readback is null. Reported failure stages remain `unknown`; only complete identity and firmware verification assigns `applied` and `verified` stage states.

The normalized adapter result contains `schema_version`, `adapter_version`, `source_class`, `state`, `code`, `no_effect`, `recovery`, `started_at_ms`, `finished_at_ms`, `stages`, `artifacts` and nullable `readback`. Results remain separate from `FirmwarePlan::result`. Persist them as adapter evidence without replacing the outer driver's mandatory independent rediscovery and verification.

A rejection before dispatch is `blocked`, has `no_effect: true` and requires `replan`. Any exception or uncertainty after dispatch is `unknown` with `no_effect: false`. Interruption, timeout, cancellation and ambiguous exit require `reconcile`. Tool failure, malformed output and post-readback mismatch require `manual_recovery`. `retryable` is always false. Neither an exit code nor a repeated callback grants permission to retry firmware.

The two stream artifacts include redacted content, its SHA-256, stream name, synthetic source, adapter/parser version and redaction-policy version. Until reviewed captures exist, the parser retains only empty output or the exact public `synthetic: <outcome>` vocabulary. It replaces any other stream with `[redacted]`. Each stream is bounded to 65,536 bytes. Raw exceptions never enter results. These safe stream records can enter the existing access-controlled transition evidence storage. They do not preserve unreviewed raw vendor output or establish its future redaction policy.

## Validation and future authorization

Focused commands are:

```sh
./scripts/testing/run.sh unit --filter FirmwareVendorAdapterTest
./scripts/testing/run.sh format app/Infrastructure/Firmware/HashcoreAdapter.php app/Infrastructure/Firmware/BraiinsAdapter.php app/Infrastructure/Firmware/VendorAdapter.php app/Infrastructure/Firmware/VendorReplay.php tests/Unit/FirmwareVendorAdapterTest.php
./scripts/testing/run.sh analyse app/Infrastructure/Firmware/HashcoreAdapter.php app/Infrastructure/Firmware/BraiinsAdapter.php app/Infrastructure/Firmware/VendorAdapter.php app/Infrastructure/Firmware/VendorReplay.php
```

The focused suite covers input injection, unsupported source/model/board/version, exact-target freshness, frozen tool/artifact metadata, session authorization and fences, duplicate delivery, reboot/rediscovery, interruption, timeout, tool failure, ambiguous exit, callback binding, stream redaction and post-readback mismatch. Parent integration must run the complete canonical checks, fixture validation, redaction and database paths. Local replay success cannot prove real tool or hardware support.

A separately authorized future issue must identify the approved vendor acquisition source and exact release, acquire it outside source control, verify hashes and every required signature, review notices and redistribution permission, and admit immutable metadata under the release policy. It must review the actual one-target tool contract and sanitized output captures before implementing process invocation or parsing vendor output. Packaging must retain notices, manifest identity and verification evidence without publishing restricted binaries.

Hardware validation then requires the separate [hardware-in-the-loop authorization](../operations/hardware-in-the-loop.md), a dedicated exact miner and model/board/source combination, fresh identity and paired leases, a bounded test window, an on-site recovery owner and independent final stopped-state verification. Success, failure, reboot, interruption and identity mismatch need retained evidence. No live fallback, automatic retry, subnet operation or compatibility claim follows from this replay bundle.

After Braiins restoration, the next HashCore input uses the freshly verified intermediate IPv4 location while retaining all stable identity and exact stock-artifact checks. The caller must supply that verified, fenced read. Initial source preflight still requires the original authorized location; an address change before the first mutation remains rejected.
