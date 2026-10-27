# Security policy

## Report privately

Do not open a public issue for a suspected vulnerability, credential exposure, unsafe firmware behavior, or exploitable target-mutation defect.

If GitHub offers private vulnerability reporting on the repository Security tab, use that private channel. Otherwise send the initial report to the maintainer at [me@nickfost.com](mailto:me@nickfost.com). Do not fall back to a public issue if private reporting is unavailable.

Send minimal details first: a short description, the affected commit or release, the impact, whether physical hardware or a private network was involved, and a safe way to continue the conversation. Never send credentials, authentication material, API keys, tokens, passwords, secrets, connection strings, private firmware URLs, device identifiers, addresses, or private infrastructure evidence until the maintainer and reporter agree on a secure transfer path.

Do not include exploit code, raw logs, databases, screenshots, archives, or configuration files in the first message if they may contain sensitive data. Do not access hardware, networks, accounts, or data that you do not own or have explicit permission to test.

The maintainer will use the reply to agree on scope, communication, evidence handling, and a secure transfer method before requesting more detail. Public disclosure should wait until the affected parties agree that a fix or safe mitigation is available.

## Scope

Reports may cover the repository, published releases, release artifacts, authentication and authorization, secret handling, firmware provenance, exact-target checks, unsafe device mutation, final-pause behavior, and update or recovery paths.

The repository contains replay-only miner and firmware adapters and does not contain production-safe live miner-control software. That status does not make exposed secrets or unsafe executable artifacts suitable for public reporting. Candidate signature checks and dependency inventories are described in [the release-tool documentation](docs/development/releases.md); they do not replace the release security review.
