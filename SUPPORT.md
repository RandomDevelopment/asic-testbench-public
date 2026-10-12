# Support

ASIC Testbench is still in planning. There is no production-safe release, supported firmware-control installation, or supported hardware recovery procedure yet.

## Supported modes

The current repository supports a source checkout for reading the design documents and running the offline repository-contract and replay-fixture checks. These checks do not run the planned application or contact miners.

Docker Compose and Podman deployments, signed stable and beta OCI releases, and the OVA appliance are planned modes, not current support claims. When releases exist, the project will document supported versions, installation modes, upgrades, rollback, and compatibility in the release notes. Do not use an archived script or an untagged source checkout as a supported hardware-control installation.

## Ask for help

Use [GitHub Issues](https://github.com/RandomDevelopment/asic-testbench/issues) for reproducible bugs, compatibility requests, documentation problems, and support questions that can be discussed publicly. Search existing issues first. Use the [security policy](SECURITY.md) instead for suspected vulnerabilities, unsafe target mutation, credential exposure, or other reports that should stay private.

Include the commit or release version, installation mode, operating system, failing stage, expected result, actual result, and the exact offline command that failed. State whether any physical device was involved. Do not run a hardware-in-the-loop test to collect more evidence unless a human separately authorizes it under the [hardware-in-the-loop procedure](docs/operations/hardware-in-the-loop.md).

## Safe diagnostic bundles

Build the smallest bundle that reproduces the problem. Prefer a short redacted log excerpt and synthetic or already-approved replay fixture over a raw archive. Include only files needed to explain the failure, plus timestamps and hashes when they matter.

Before sharing, remove credentials, authentication material, API keys, tokens, passwords, secrets, connection strings, private firmware URLs, device identifiers, customer data, pool and worker values, real IP or MAC addresses, hostnames, physical addresses, and private infrastructure evidence. Check filenames, URLs, command lines, environment output, screenshots, metadata, and nested archives too. Do not attach raw environment dumps, databases, private previous-work archives, or complete device logs. Keep the original evidence private and unchanged if later review may need it.

## Recovery

For an offline repository check, preserve its output, confirm that Python 3 and Bash are available, and rerun only the failed command after correcting the source or fixture. Do not bypass validators or weaken redaction to make a fixture pass.

For an interrupted or failed hardware action, stop automation and do not blindly retry, reflash, broaden discovery into a write target, or assume that network reachability proves recovery. Preserve the last trustworthy identity and state evidence. Follow the release-specific recovery procedure when one exists. If none exists, report the blocked state without attempting an undocumented recovery. If a miner may still be running or a firmware transition may still be active, treat it as a safety incident and involve the responsible on-site operator.
