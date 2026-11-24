# Security policy

## Report privately

Do not open a public issue for a suspected vulnerability, credential exposure, unsafe firmware behavior, or exploitable target-mutation defect.

If GitHub offers private vulnerability reporting on the repository Security tab, use that private channel. Otherwise send the initial report to the maintainer at [me@nickfost.com](mailto:me@nickfost.com). Do not fall back to a public issue if private reporting is unavailable.

Send minimal details first: a short description, the affected commit or release, the impact, whether physical hardware or a private network was involved, and a safe way to continue the conversation. Never send credentials, authentication material, API keys, tokens, passwords, secrets, connection strings, private firmware URLs, device identifiers, addresses, or private infrastructure evidence until the maintainer and reporter agree on a secure transfer path.

Do not include exploit code, raw logs, databases, screenshots, archives, or configuration files in the first message if they may contain sensitive data. Do not access hardware, networks, accounts, or data that you do not own or have explicit permission to test.

The maintainer will use the reply to agree on scope, communication, evidence handling, and a secure transfer method before requesting more detail. Public disclosure should wait until the affected parties agree that a fix or safe mitigation is available.

## Scope

The [threat model](docs/architecture/threat-model.md) covers Compose and the development
appliance. Release-candidate review and appliance validation remain open under issue #60.

Reports may cover the repository, published releases, release artifacts, authentication and authorization, secret handling, firmware provenance, exact-target checks, unsafe device mutation, final-pause behavior, and update or recovery paths.

Miner-control and vendor firmware workflows use replay. The development appliance also has a limited read-only S21 observation path. The [release-tool documentation](docs/development/releases.md) covers candidate signature checks and dependency inventories. The end-to-end security review remains open.
