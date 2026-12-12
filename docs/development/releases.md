# Offline release candidate tools

Related issues: #49, #50, #55, #63, #64, #65 and #66.

`scripts/release/candidate.py` inspects supplied local candidate inputs. It never downloads an image, accesses a registry, signs with a live credential, activates an update, boots a VM or publishes a release. OpenSSL with Ed25519 support is required for signature verification. The repository test image installs this tool dependency. Tests generate and destroy temporary test-only signing keys.

Future metadata and image acquisition must enforce the separate `update_metadata` and `artifact_acquisition` purposes in [destination admission](destination-admission.md). A signed manifest or approved registry reference does not authorize contact. Each consumer must prove DNS and connected-peer admission, scoped credentials, proxy and redirect rejection, and the original deadline and response limits before live enablement and issue #59 review. Local verification and replay updates do not provide that transport acceptance.

These tools are a partial release implementation. The separate [MVP host updater](automatic-updates.md) checks the public GitHub development prerelease anonymously after appliance opt-in and activates only while the appliance is idle. It supports reviewed additive migrations with a verified database dump for rollback. That executor does not establish broader issue #59 transport or release acceptance. The [image builder](release-builds.md) and [Debian bootstrap definition](bootstrap-appliance.md) provide separate build commands. This candidate-inspection CLI does not build them or produce an OVA. No release candidate is selected by adding this code. The [program status](release-program.md) records the remaining work across the requested issues.

## Manifest and trust contract

The manifest contains exactly `schema_version`, `version`, `channel`, `sequence`, `source_sha`, `created_at`, `expires_at`, `minimum_bootstrap`, `migrations`, `images`, `artifacts` and `rollout`. Version 1 accepts stable releases without a prerelease suffix and beta releases with a valid semantic version. Build metadata suffixes are not supported. Times are integer Unix seconds. Sequences are positive integers. Rollout is `candidate`, `available` or `revoked`; consumption verification accepts only `available`.

`migrations` has integer `minimum` and `maximum` schema versions. `images` contains `web`, `worker`, `scheduler`, `proxy`, `database` and `miner-agent`. Each image has `reference` and `platform`. References require an explicit ASCII registry name, repository path and immutable SHA-256 digest; registry ports must be within 1 through 65535. IPv6 registry literals are not supported. Platform identifiers are `linux/amd64` and `linux/arm64`; every image in a bundle must use the same platform. Worker and scheduler must use the exact web image. Accepting a platform identifier does not establish tested platform compatibility.

`artifacts` has exactly these names, each with a positive `size` in bytes and lowercase `sha256`:

- `compose.json`
- `release-notes.md`
- `sbom.spdx.json`
- `provenance.json`
- `notices.txt`
- `source.tar`
- `bootstrap.raw`
- `appliance.ova`

Artifact files must be regular local files, not symlinks. Hash verification checks every byte and the exact size. It does not extract, execute or establish the semantic correctness of an archive or disk image. Keep the candidate directory private and unchanged during verification and later use. The [persisted replay consumer](appliance-operations.md) and [bootstrap planner](bootstrap-appliance.md) reverify supplied candidates. They do not activate deployed releases.

JSON documents reject duplicate object members, floating-point values, nonstandard constants and inputs larger than 1 MiB. Signed bytes use ASCII JSON with sorted keys, no insignificant spaces and no trailing newline. The envelope has exactly `manifest`, `key_id` and `signature`. The signature is a canonical Base64 encoding of a 64-byte Ed25519 signature over those manifest bytes. The key ID is the SHA-256 of the Ed25519 SubjectPublicKeyInfo DER encoding.

Trusted keys must be supplied separately from the candidate. A keyring maps key IDs to `public_key`, `not_before`, `expires_at` and boolean `revoked`. Public keys are PEM-encoded Ed25519 keys. A trusted current clock and installed policy must also come from outside the candidate. Policy contains `channel`, `minimum_sequence`, `minimum_version`, `bootstrap_version`, `schema_version` and `revoked_digests`.

Verification rejects unknown, expired, revoked or mismatched keys; future or expired manifests; changed signatures; sequences or semantic versions below the installed floors; different channels; incompatible bootstrap/schema versions; and revoked artifact, image or manifest hashes. Prerelease bootstrap versions are rejected. A recovery or channel-change workflow must separately authorize and persist a policy change. This tool never lowers either floor, edits the keyring or grants that authorization.

The future updater must atomically preserve verified manifests and advance installed sequence state under its maintenance lease. The application persists installed floors, retained candidates and exact authorized replay recovery. The bootstrap planner retains pending and last-known-good plans. See [operations](appliance-operations.md). Key administration remains an installation procedure. Preserve old trusted public keys while still-needed rollback manifests depend on them; revocation takes precedence over retention. Live key provisioning and publication remain operator actions.

## Provenance consistency profile

Verification also checks `provenance.json` against the signed manifest. The file must match its declared size and SHA-256 and fit within the 1 MiB document limit. It uses in-toto Statement v1 with SLSA provenance v1 and the build type `https://github.com/RandomDevelopment/asic-testbench/release/v1`. This is a narrow input profile, not a general SLSA validator or a claim of a SLSA assurance level.

The statement has exactly `_type`, `subject`, `predicateType` and `predicate`. Every subject has `name` and `digest`, whose only field is `sha256`. Subjects must include each manifest artifact except `provenance.json` itself, plus one `oci/ROLE` subject for every image role. Every digest must match the manifest. Missing, extra, duplicate or mismatched subjects fail. The provenance file's own hash is bound by the signed manifest; excluding that file from its own subject list avoids a circular hash dependency.

The predicate has `buildDefinition` and `runDetails`. Build definition fields are:

- `buildType` is the exact profile URI above.
- `externalParameters` contains exactly the manifest's `source_sha`, `version` and `channel`.
- `resolvedDependencies` contains 1 through 256 unique material records, each with `uri` and `digest`. The exact source URI `git+https://github.com/RandomDevelopment/asic-testbench` is required with `digest.gitCommit` equal to `source_sha`. Other materials require a SHA-256 digest. Material identifiers must be printable ASCII and at most 1024 characters. This check verifies declared immutable references; it does not fetch materials or prove their actual use in a build.

Run details contain `builder` with only `id`, and `metadata` with `invocationId`, `startedOn` and `finishedOn`. Builder ID must equal the expected identifier supplied separately through `--builder-id`. Builder and invocation IDs must be absolute HTTPS identifiers without credentials, queries or fragments. They are not contacted. Build times use whole UTC seconds in `YYYY-MM-DDTHH:MM:SSZ` form and must be ordered, nonnegative and no later than manifest creation.

Supply the expected builder ID from trusted operator policy, not from the candidate's own statement. Matching an expected name and a release-signature-bound statement does not authenticate the actual builder or workflow. Successful verification explicitly reports `builder_authenticated: false`. Independent CI/builder identity authentication, build-input verification against the reviewed checkout, artifact-specific SBOMs, reproducibility and image signatures remain separate required release gates.

## Commands

Run focused offline regressions:

```sh
PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s tests -p test_release_contract.py -v
```

Generate a deterministic source dependency inventory for an exact source revision:

```sh
python3 scripts/release/candidate.py source-sbom --root . --source-sha SOURCE_SHA > /private/candidate/source-dependencies.spdx.json
```

Replace `SOURCE_SHA` with a full 40-character commit SHA and `/private/candidate` with an existing private output directory. This command inventories the supplied checkout's lockfiles; it does not prove the checkout matches the supplied SHA. Collect exact-commit evidence only from a clean matching checkout. It inventories Composer production/development dependencies and npm dependencies, using SPDX 2.3. The deterministic epoch creation time is a normalization value, not a build timestamp. Missing copyright/source information remains `NOASSERTION`. It is not an OCI, OS, bootstrap or OVA SBOM and is not complete redistribution notice text.

Generate the separate release notice artifact from a clean checkout at the release revision:

```sh
python3 scripts/release/candidate.py notices --root . > /private/candidate/notices.txt
```

The command requires Python 3.11 or newer and runs offline with the standard library. It checks the exact lock records against [the reviewed catalog](../licenses/dependencies.json), checks upstream text hashes and license-policy exceptions, and includes the [manual component records](../licenses/components.md). The repository contract test runs the same generator in CI. The source tar carries the generator and inputs. The local release image builder places the result at `/usr/share/doc/asic-testbench/notices.txt` in every role image and checks the bytes in the OCI layers. The observation-agent Dockerfile renders the same file offline, and the development update packager checks it against the OCI image. The development OVA also puts a copy at `/opt/testbench/notices.txt` next to its Compose input. A standalone Compose release uses the manifest's `notices.txt` artifact alongside `compose.json`.

When a dependency changes, inspect the exact source or distribution archive before editing its catalog entry. For Composer, retrieve the archive at the locked revision and record its observed SHA-256. GitHub can regenerate archive bytes, so the commit and notice text hashes remain separate. For npm, verify the lockfile integrity and record the archive SHA-256. Preserve the original license, copyright and bundled notice files in [the text catalog](../licenses/dependency-text.json), keyed by UTF-8 SHA-256. Review changes to the upstream Livewire lock and browser source maps when the Composer pin changes. Each dependency outside the permissive allowlist needs an exception tied to its exact pin and license, with a distribution decision. Remove superseded exceptions and unreferenced text. Update the installed package observations only from the relevant exact artifacts, and keep vendor-tool decisions in the manual component record.

After updating the observation agent's Cargo.lock, run this command from the repository root with Python 3.11 or newer and access to crates.io.

```bash
python3 -B scripts/release/refresh-cargo-notices.py
```

The command verifies each downloaded crate against its Cargo.lock SHA-256, reads the packaged license declaration and notice files, and refreshes the catalog and release build lock. Review the diff before committing. For SPDX expressions, one allowed branch satisfies `OR` and every branch must satisfy `AND`. Treat a license with `WITH` as a single term. The command reports crates that need supplemental text or a reviewed exception and exits with a failure while either is missing. Record supplemental upstream text under its immutable source URL in the crate's `supplemental_files` map. For derived attribution, label the text in that map and cite the pinned sources in the component records. Bind a license exception and its reason to the crate's exact lock record. Run the offline notice command again to validate the edited catalog.

If a crate with reviewed source or data headers changes version, the refresh stops before downloads or writes. Review the exact new archive and record its notice ranges in `NOTICE_HEADERS`. Use an empty range map only after confirming that the new archive has no headers to retain. Update the pinned embedded license terms and decisions where they apply.

Render an unsigned candidate Compose document:

```sh
python3 scripts/release/candidate.py compose --manifest /private/candidate/manifest.json > /private/candidate/compose.json
```

The output is JSON, which Docker Compose accepts as YAML. It has no build instructions, host ports, privileged mode or live adapter. Images are pinned, durable storage uses named volumes, the network is internal and instance secrets remain required environment substitutions. The optional agent remains replay-only. The firmware worker reuses the pinned web image under `disabled-adapters` and exits with code 78; it receives no application secrets or socket volume. The optional `printing` profile adds a print queue worker using the same pinned application image. The normal worker also consumes `default,printing`. Live printer egress remains disabled.

Web and proxy share a dedicated FastCGI socket volume. Proxy mounts it read-only with supplementary group `65534`; all other services lack the mount. The runtime FPM configuration has no TCP listener. See [container isolation and recovery](containers.md). The persisted backup/update contracts and isolated restore scenario are described in [operations](appliance-operations.md). Exact selected-image lifecycle and release security validation remain required before publication. This renderer produces a packaging input; it does not activate a bundle.

Hash existing local artifacts into an unsigned candidate manifest:

```sh
python3 scripts/release/candidate.py manifest --metadata /private/candidate/build-metadata.json --artifacts /private/candidate > /private/candidate/manifest.json
```

Build metadata contains every manifest field except `artifacts`. The command requires every listed artifact to exist and requires the supplied `compose.json` to match the rendered service layout. It does not build or sign missing artifacts. Candidate Compose construction needs a structurally valid manifest; a build process may first use temporary artifact hash/size records, render Compose and then replace them by hashing the actual files. Temporary records never satisfy signature or release acceptance.

Verify a signed candidate and all local artifact hashes:

```sh
python3 scripts/release/candidate.py verify --envelope /private/candidate/envelope.json --trusted-keys /private/operator/trusted-keys.json --policy /private/operator/installed-policy.json --artifacts /private/candidate --now TRUSTED_UNIX_SECONDS --builder-id EXPECTED_BUILDER_HTTPS_ID
```

Replace `TRUSTED_UNIX_SECONDS` with an externally supplied trusted time and `EXPECTED_BUILDER_HTTPS_ID` with the approved expected builder identifier. Do not use candidate-supplied time or builder policy. The command checks the signature before reading artifacts, verifies their hashes, checks Compose equivalence and enforces the provenance consistency profile. The success result identifies verified artifact hashes and reports `provenance_consistent: true`, `builder_authenticated: false` and `publication_authorized: false`. Separate builder/provenance authentication, image signatures, runtime SBOM, vulnerability and sanitization checks remain required. A signed manifest digest pin is not an image signature verification.

Check completeness of supplied readiness statements:

```sh
python3 scripts/release/candidate.py readiness --manifest /private/candidate/manifest.json --evidence /private/candidate/evidence.json
```

The evidence document binds `source_sha` and `manifest_sha256` to the manifest and lists every gate in `candidate.GATES`. Each gate has a `result` of `passed`, `failed` or `not_run`; passed statements require an evidence SHA-256, while other states require null. Missing, extra, failed or unexecuted gates cannot pass the completeness check. It does not authenticate statements, read referenced evidence, verify CI or reviews, or prove owner approval. Even a complete statement set returns `publication_authorized: false`. Use the existing [trusted CI verifier](ci-gate.md) for CI proof.

All commands return exit 1 for rejected inputs. Readiness also returns 1 for incomplete statements. Errors do not print candidate contents or underlying crypto diagnostics. Keep generated artifacts, keys, raw scans and private operational data outside Git. No public release, registry publication, visibility change, deployment or live credential operation is authorized by a successful command.

## Test source candidates

Use a clean checkout of the reviewed commit. Use a new local directory for the
candidate and a separate path for its test public-key policy. Both paths belong
outside the checkout.

```sh
revision=$(git rev-parse HEAD)
now=$(date -u +%s)
work=$(mktemp -d)
python3 -B scripts/release/attest.py build-test-source --source-sha "$revision" \
  --directory "$work/source" --trusted-keys "$work/test-keys.json" --now "$now"
python3 -B scripts/release/attest.py verify-source --source-sha "$revision" \
  --directory "$work/source" --trusted-keys "$work/test-keys.json" --now "$now"
(cd "$work/source" && sha256sum --check SHA256SUMS)
```

The build uses an allowlist of tracked application source, dependency locks,
release inputs and license files. It excludes historical evidence, legacy
archives and developer fixtures. Use the reviewed Git checkout to rebuild the
optional replay image because its fixture is excluded from this export. SPDX 2.3
describes the locked dependencies,
including the Livewire frontend inventory. The in-toto statement hashes the
workflow, locks and other build inputs from Git. The test envelope signs the
exact checksums, including the provenance and notice files. Two builds of the
same commit use different disposable keys and produce identical artifact bytes.

Verification requires the expected commit, trusted time and a public-key policy
from an independent source. It verifies the signature and reconstructs the
expected artifact digests from that Git revision. For revocation, set the key's
`revoked` field to `true` or pass `--revoked-digests` with a JSON array of lowercase
SHA-256 digests of the manifest or artifacts. The same trust rules apply to image
and bootstrap verification. Keep retired or compromised key IDs revoked when
adding a new key. Install the replacement public key through the approved
operator process. The disposable keys in these commands expire within one day
and are suitable only for tests.

The [Release evidence workflow](../../.github/workflows/release-evidence.yml)
checks the exact workflow revision, generates twice, verifies the signatures and
checksums, and scans the candidate with redaction enabled. Its run logs retain
only the candidate digests, check outcomes and durations. The job removes its
local files at exit. These test signatures provide no production builder trust
or publication authorization.

The complete release manifest still requires validated images, Compose,
bootstrap and OVA. Historical OVA generation can consume boot files and a boot
sector taken from a packaging guest. Those inputs lack an automated chain of
provenance, so a locally packaged OVA or any manual rebuild cannot inherit signed
release evidence. Record such a build as unsupported and keep it outside the
verified candidate set. Publication remains operator-gated.
