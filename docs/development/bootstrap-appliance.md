# Debian bootstrap appliance definition

Issue #51 defines a thin Debian root filesystem and an offline first-boot planner.
It consumes the image/bundle, manifest and backup contracts in #49, #50, #55 and
#57. OVA/disk boot packaging belongs to #52. This code does not import or start a
VM, configure a hypervisor, modify host networking or deploy an appliance.

The [development MVP appliance](mvp.md) is a separate bundled-image preview. Fresh dev.3 appliances open immediately with an automatic local session and optional password protection. The original planner below does not implement that preview flow.

## Build contract

`scripts/release/bootstrap.json` pins the Debian base image by digest, the trixie
archive snapshot, architecture, package versions, filesystem size and reproducible
source timestamp. The initial artifact is a 4 GiB ext4 root filesystem for AMD64.
It includes systemd, a kernel, Docker Engine, Compose, Python, OpenSSL, nftables,
CA certificates and resolved. Builder-only tools include mmdebstrap and e2fsprogs. The builder uses its
container-local chroot capability, with filesystem mounts disabled and no
privileged container or host device access. Transitive packages resolve against the same immutable
Debian archive snapshot.

```sh
python3 scripts/release/bootstrap.py build --output /private/bootstrap-candidate
```

The output directory must not exist. Build from a clean reviewed commit.
Only committed release-tool files enter the context; ignored/untracked files
cannot enter it. Evidence records the source commit and scoped archive hash. The builder runs in isolated Docker tooling,
creates filesystem artifacts without booting them, builds twice and rejects
mismatched hashes. Debian APT authenticates signed archive metadata and package
hashes. Historical snapshot expiry is disabled; signature verification remains
required. Snapshot package transport uses Debian's signed HTTP repository path,
which also permits initial package installation before a CA store exists.
No candidate or credential-bearing network source is contacted.

The build compares both filesystem and SPDX inventory bytes, checks the installed
versions against the Debian pins and writes `SHA256SUMS` and
`bootstrap-evidence.json` and `bootstrap-provenance.json`. The test envelope
covers both records and the checksums. To exercise signature verification, add
`--test-trust-output /private/bootstrap-test-keys.json` when building. The command
creates an expiring disposable key and retains only the public policy outside
the candidate. Use the same reviewed checkout to verify a downloaded copy.

```sh
python3 -B scripts/release/attest.py verify-bootstrap \
  --source-sha SOURCE_SHA --directory /private/bootstrap-candidate \
  --trusted-keys /private/bootstrap-test-keys.json --now TRUSTED_UNIX_SECONDS
```

Keep the test policy separate from the artifact. See [source candidate
verification](releases.md#test-source-candidates) for rotation and revocation.

The image enables nftables with default-drop input and forwarding. Input permits
loopback, established traffic, DHCP replies, ICMP and HTTP/HTTPS. Docker manages
its own forwarding rules; deployed ingress and container isolation still need the
separate boot acceptance checks. No rules are applied to the build host.

The root filesystem has locked password fields, empty machine-id files, no SSH
host keys, no default administrator password, no fixed MAC/IP and no embedded
application release. DHCP configuration contains no live miner range. Kernel,
runtime and packaging compatibility still require the separately authorized boot
acceptance procedure. An ext4 root filesystem is not an OVA or a directly bootable
virtual disk.

The future #52 package must provide a persistent filesystem labeled
`testbench-data` mounted at `/var/lib/testbench`. Docker data lives below its
`docker` directory. The bootstrap service has its own private `bootstrap`
directory. Both services require that mount, so a missing data device cannot
silently redirect durable data onto the disposable system filesystem. Application
Compose volumes remain independent from application images.

## First boot and local release planning

The bootstrap status service uses the dedicated `testbench-bootstrap` system
account with UID/GID 900, a locked password and login disabled. The image builder
rejects a conflicting account or UID/GID. Its state directory stays below the
persistent mount at `/var/lib/testbench/bootstrap`. A static service account avoids
systemd redirecting dynamic-user state into `/var/lib/private` on the disposable
system filesystem. The service uses read-only system paths, no new privileges, private devices and only
UNIX address-family access. It has no Docker socket or miner/printer transport.
It reports `setup_required` before a candidate is supplied. Root and service
credentials are not created while building the image. A future authorized boot
creates machine identity through normal systemd initialization.

Supply the signed release envelope, artifacts, independently trusted public keys,
installed policy, trusted time and expected public builder ID:

```sh
python3 scripts/release/bootstrap.py plan --envelope /private/candidate/envelope.json --trusted-keys /private/operator/trusted-keys.json --policy /private/operator/installed-policy.json --artifacts /private/candidate --now TRUSTED_UNIX_SECONDS --builder-id EXPECTED_BUILDER_HTTPS_ID --state /private/bootstrap-state
python3 scripts/release/bootstrap.py status --state /private/bootstrap-state
```

The candidate directory also needs `image-envelope.json`, the separately signed
image evidence described in [local image builds](release-builds.md). The planner
verifies the release signature, compatibility, revocations, artifact bytes, exact
Compose rendering, provenance bindings and image signatures before recording any
image-pull or deployment plan. Worker/scheduler digests must match the signed web
image. Invalid signatures never become plans. A cached candidate can be planned
offline only while its trust and validity policy still passes.

State writes use a local file lock, exclusive temporary file, fsync, atomic replace
and directory fsync. Pending plans survive process restart. A different plan cannot
silently replace an interrupted one. State records retain current, pending and
last-known-good identities and the action history.
Planning and successfully reconciling the current manifest again preserves the
previous last-known-good recovery target.

A supplied synthetic service-health snapshot can exercise reconciliation:

```sh
python3 scripts/release/bootstrap.py reconcile --state /private/bootstrap-state --manifest-sha256 MANIFEST_SHA256 --health /private/tests/replay-health.json
```

The health document has integer `schema_version: 1`, `mode: "replay"`, boolean
`image_source_available` and a `services` object with boolean `web`, `worker`,
`scheduler`, `proxy` and `database` entries. Unavailable image sources or partial
health leave `reconciliation_required`. Complete replay health records
`ready_replay`; it never asserts a real deployment. A recovery plan must match the
retained last-known-good manifest, pass fresh signature/policy checks and include
an operator reason through the `recover` command with the same candidate inputs.
It records `recovered_replay`, not a deployed rollback.

## Deployment acceptance

Actual publication, signing-key administration, disk/OVA packaging, import, boot,
DHCP/console address collection, live image acquisition, activation and hardware
validation remain separate operator actions. The status planner does not grant
those permissions. Before boot acceptance, validate the persistent-data disk,
firewall/container topology, ingress/TLS, service ownership, unique machine
identity, reboot recovery, signed clean-consumer verification and restore procedure.
Use the [hardware procedure](../operations/hardware-in-the-loop.md) for any later
miner or printer validation. The network-readiness classifier remains separate
from authorization to contact a destination.

```sh
python3 -m unittest discover -s tests -p 'test_release*.py' -v
./scripts/testing/run.sh database --filter ApplianceOperationsTest
./scripts/testing/containers.sh persistence
```
