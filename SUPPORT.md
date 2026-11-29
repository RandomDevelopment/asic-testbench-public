# Support

ASIC Testbench has a Laravel and Livewire application with replay-only miner and firmware adapters. There is no production-safe release, supported live firmware-control installation, or supported hardware recovery procedure yet.

## Supported modes

The current repository supports a source checkout, offline repository and replay-fixture checks, and disposable Docker Compose application tests. See [application setup and checks](docs/development/application.md), [container lifecycle](docs/development/containers.md), and [offline candidate verification](docs/development/releases.md). Ordinary tests do not contact miners.

The repository has a Compose service layout; signed stable and beta distributions and the OVA appliance remain release-gated. Podman lifecycle parity is unverified. Source-only SBOMs and signed-manifest verification do not establish appliance, update, restore or hardware compatibility. Do not use an archived script or an untagged source checkout as a supported hardware-control installation.

## Ask for help

Use [GitHub Issues](https://github.com/RandomDevelopment/asic-testbench/issues) for reproducible bugs, compatibility requests, documentation problems, and support questions that can be discussed publicly. Search existing issues first. Use the [security policy](SECURITY.md) instead for suspected vulnerabilities, unsafe target mutation, credential exposure, or other reports that should stay private.

Include the commit or release version, installation mode, operating system, failing stage, expected result, actual result, and the exact offline command that failed. State whether any physical device was involved. Do not run a hardware-in-the-loop test to collect more evidence unless a human separately authorizes it under the [hardware-in-the-loop procedure](docs/operations/hardware-in-the-loop.md).

## Safe diagnostic bundles

On a development appliance, select **Appliance status > Download debug logs** for a local snapshot of testbench application and host logs, including retained previous-boot journals. Open **Settings > Local diagnostics**, select runs and evidence categories, set an optional UTC window, then select **Preview selected diagnostics**. Run application logs and errors are opt-in. Open the downloaded archive locally and review its manifest and the relevant excerpt before sharing. The archive replaces identifiers within the bundle. Timing, readings, and firmware details can still identify a run or miner. See the [appliance diagnostic guide](docs/development/mvp.md#local-diagnostics) for contents and redaction limits.

Build the smallest bundle that reproduces the problem. Prefer a short redacted log excerpt and synthetic or already-approved replay fixture over a raw archive. Include only files needed to explain the failure, plus timestamps and hashes when they matter.

Before sharing, remove credentials, authentication material, API keys, tokens, passwords, secrets, connection strings, private firmware URLs, device identifiers, customer data, pool and worker values, real IP or MAC addresses, hostnames, physical addresses, and private infrastructure evidence. Check filenames, URLs, command lines, environment output, screenshots, metadata, and nested archives too. Do not attach raw environment dumps, databases, private previous-work archives, or complete device logs. Keep the original evidence private and unchanged if later review may need it.

## Recovery

For an offline repository check, preserve its output, confirm that Python 3 and Bash are available, and rerun only the failed command after correcting the source or fixture. Do not bypass validators or weaken redaction to make a fixture pass.

For an interrupted or failed hardware action, stop automation and do not blindly retry, reflash, broaden discovery into a write target, or assume that network reachability proves recovery. Preserve the last trustworthy identity and state evidence. Follow the release-specific recovery procedure when one exists. If none exists, report the blocked state without attempting an undocumented recovery. If a miner may still be running or a firmware transition may still be active, treat it as a safety incident and involve the responsible on-site operator.
