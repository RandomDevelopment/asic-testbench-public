# Local release image builds

Issues #49 and #50 extend the [offline candidate tools](releases.md). Repository
code prepares local artifacts and verification evidence. Registry publication,
key administration and deployment remain operator actions.

## Build inputs and image identity

`scripts/release/build-lock.json` pins the PHP, Composer, proxy, MariaDB, BuildKit
and scanner images by digest. It records exact Alpine build-package versions and
SHA256 hashes for their complete downloaded APK set. Downloaded APKs must match
those hashes; the compiler stage installs them without package-network access.
The PHP runtime uses a separately listed subset of the hashed APKs to replace
vulnerable base-image packages offline. This Alpine 3.24 subset applies only to
the matching PHP base. The Alpine 3.23 proxy uses its own hashed runtime APK set
and rejects package URLs for a different Alpine branch. The runtime
omits APK installation logs because their contents include wall-clock timestamps.
The runtime keeps compiled extensions and production Composer dependencies while
excluding the compiler, package manager additions and project development files.

The initial release-build platform is `linux/amd64`. General manifest syntax also
accepts ARM64, but this build lock and these checks do not establish ARM64 support.
Worker, scheduler and optional print worker share the application image. The miner
agent remains replay-only. The firmware worker remains explicitly disabled.
The production and rendered release schedulers use a minimal init process and
`SIGTERM` for shutdown, overriding the shared FPM image's stop signal.

Build inputs come from `git archive` at a full commit SHA. The checkout must match
that SHA and be clean. Untracked files, host `.env`, dependency directories and
local firmware downloads cannot enter the build context. BuildKit normalizes image
and file timestamps with `SOURCE_DATE_EPOCH`. The script creates a uniquely named
container builder and removes it after success or failure; it never changes the
selected default builder or prunes shared Docker state.

The builder passes that same source SHA as the application's `APP_REVISION` build
argument. The runtime image retains it for the build footer on every page, without
requiring Git at runtime.

```sh
python3 scripts/release/build.py validate
python3 scripts/release/build.py build --source-sha SOURCE_SHA --epoch SOURCE_UNIX_SECONDS --builder-id EXPECTED_BUILDER_HTTPS_ID --output /private/candidate-images
```

Replace the placeholders with the reviewed commit and its chosen reproducible
source timestamp. The output directory must not exist. A supplied `--lock` must
match the build lock in the source archive. Each image is independently
built twice without cache. The actual OCI manifest/config/layer digests must match.
A runtime payload check rejects root users, project test tools, secrets files and
archived implementation code. Each image carries the [generated release notice](releases.md#commands)
at `/usr/share/doc/asic-testbench/notices.txt`. The payload check verifies its bytes
against the notice generated from the exact source archive. The MariaDB release image uses its existing `mysql`
user and removes the root-only `gosu` launcher. The entrypoint calls that launcher
only when running as root; the release image does not use that path. This requires the isolated lifecycle checks before release acceptance.

Pinned Syft produces an SPDX 2.3 inventory for each image. The builder compares
installed OS packages with the pinned base observations and runtime APKs. For web,
it checks production Composer versions and adds the reviewed Livewire frontend
inventory. Pinned Trivy scans vulnerabilities and secrets. High or critical
findings, any secret finding and scanner failures reject the candidate.
Secret findings retain only rule/category/severity, line numbers and a fingerprint,
never the matching credential text. SBOM and scan hashes are bound into image
evidence. Per-image in-toto/SLSA provenance binds the OCI manifest and archive digests,
source SHA, workflow definitions, dependency locks, role-specific base and tool
digests, source archive and reproducible timestamp to the declared builder ID. Matching that public identifier
is not authentication of the actual builder; independent CI/builder verification
remains required. Complete redistribution decisions and notice text remain #63 requirements.
Passing local image checks does not replace exact-head canonical CI, provenance
review, complete notices, the security review or the release-readiness gate.

## Detached image signatures

Image evidence binds the source SHA, build-lock hash and each OCI image, SPDX
inventory, scan and reproducibility result. An Ed25519 signature over its canonical
bytes authenticates those exact image digests. The portable detached envelope is
separate from a release-manifest signature. Verification checks trust-key lifetime, revocation, the reviewed Git inputs and
all local image, SBOM, scan and Compose files, plus `build-inputs.json` and
`SHA256SUMS`. It expects the Git commit
timestamp unless you supply the separately trusted `--epoch` used by the
build. Historical image evidence lacks these bindings and requires a rebuild
to pass the local verifier.

Add `--test-trust-output /private/tests/image-keys.json` to the build command
above to create `image-envelope.json` with a disposable signing key. The build
signs only after every image and Compose file passes. The key policy lives
outside the candidate directory, and the private key is deleted after signing.

```sh
python3 scripts/release/build.py verify-images --envelope /private/candidate-images/image-envelope.json --trusted-keys /private/tests/image-keys.json --directory /private/candidate-images --source-sha SOURCE_SHA --builder-id EXPECTED_BUILDER_HTTPS_ID --now TRUSTED_UNIX_SECONDS
(cd /private/candidate-images && sha256sum --check SHA256SUMS)
```

No command generates a live signing credential. A production signer must use the
reviewed managed-key process to sign the same canonical bytes outside this build.
Retain signed envelopes and public keys with the corresponding immutable image
artifacts. Keep private keys outside build contexts, images and artifacts. Revoke a
compromised key and reject its envelopes; install reviewed replacement public keys
before accepting replacement candidates. The bootstrap planner also checks the
installed digest-revocation list. Do not republish a revoked digest under another tag.

Publication still requires `OPERATOR APPROVAL REQUIRED`. After approval, publish
exact reviewed image bytes and their signatures, resolve registry identities to
immutable digests, verify those identities again from a clean consumer, then build
the signed release manifest. A mutable tag is never the only release identity.

## Versioned Compose bundle

When every image passes, the image build writes `compose.json`,
`compose.spdx.json` and `compose-provenance.json`. The Compose bundle refers to
reserved `candidate.invalid` image locations and is for offline verification.
The SPDX document links each image inventory by its SHA-256. The detached image
envelope signs the three Compose digests alongside the image evidence. The local
verifier re-renders Compose from the verified image identities and checks each
file. Registry publication and the deployable release manifest remain operator
actions.

The candidate renderer includes web, worker, scheduler, proxy, MariaDB, replay
miner agent, a disabled firmware worker and an optional print queue worker. Every
service uses a manifest-pinned digest. It defines private networking, durable
volumes, restart policies, health checks, resource limits and required environment
injection. The proxy alone shares the web FastCGI socket. It has no privileged
mode, host network, device mount or default host port.

Local update backups require no separate encryption key. Live printing remains
disabled in the generated environment. The
standard worker consumes `default,printing`; the optional `printing` profile adds
a dedicated print worker. Miner access remains synthetic. A separately authorized
deployment supplies ingress, credentials and any reviewed hardware egress.

Generate and verify the bundle with the commands in [release verification](releases.md).
Use Docker Engine with Compose v2 for the canonical lifecycle. Podman deployments
must validate their Compose provider's dependency-health, secret/environment,
volume ownership and socket behavior against this same contract. No Podman
compatibility claim follows from rendering valid Compose JSON alone.

Before an upgrade, require the sustained maintenance gate, a compatible verified
manifest and an integrity-checked, successfully restored backup. Keep named data
volumes during removal or rollback. Reverting an application image cannot undo an
incompatible schema migration. The [backup/update contract](appliance-operations.md)
records the allowed isolated rollback model.

```sh
python3 -m unittest discover -s tests -p 'test_release*.py' -v
./scripts/testing/containers.sh runtime
./scripts/testing/containers.sh persistence
./scripts/testing/containers.sh proxy-recovery
```

These scenarios test fresh schema creation, service health, runtime isolation,
restart/persistence, restore, socket replacement and cleanup using disposable
containers. Exact signed release-image lifecycle evidence is still required for
the selected release candidate; source-image lifecycle checks alone do not prove it.
