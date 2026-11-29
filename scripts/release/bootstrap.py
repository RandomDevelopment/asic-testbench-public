#!/usr/bin/env python3
"""Build a Debian root filesystem and reconcile supplied release plans offline."""
import argparse
import fcntl
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import uuid
from pathlib import Path

from contract import canonical, decode, exact, require, verify_artifacts, verify_signed
from candidate import compose, verify_provenance

ROOT = Path(__file__).resolve().parents[2]


def validate_definition(value):
    exact(value, {'schema_version', 'suite', 'architecture', 'snapshot', 'base_image', 'builder_packages',
                  'packages', 'filesystem_size_mib', 'source_date_epoch', 'format', 'boot_packaging_issue'})
    require(value['schema_version'] == 1 and value['suite'] == 'trixie' and value['architecture'] == 'amd64')
    require(re.fullmatch(r'[0-9]{8}T[0-9]{6}Z', value['snapshot']) is not None)
    require(re.fullmatch(r'debian:[a-z-]+@sha256:[a-f0-9]{64}', value['base_image']) is not None)
    require(type(value['source_date_epoch']) is int and value['source_date_epoch'] > 0)
    require(type(value['filesystem_size_mib']) is int and 2048 <= value['filesystem_size_mib'] <= 8192)
    require(value['format'] == 'ext4-root-filesystem' and value['boot_packaging_issue'] == 52)
    require(set(value['packages']) == {'systemd-sysv', 'linux-image-amd64', 'docker.io', 'docker-compose',
                                      'python3', 'openssl', 'nftables', 'ca-certificates', 'systemd-resolved'})
    require(set(value['builder_packages']) == {'mmdebstrap', 'e2fsprogs', 'ca-certificates', 'python3'})
    for packages in [value['packages'], value['builder_packages']]:
        for name, version in packages.items():
            require(re.fullmatch(r'[a-z0-9+.-]+', name) is not None and isinstance(version, str)
                    and re.fullmatch(r'[0-9][a-zA-Z0-9.+:~_-]*', version) is not None)
    return value


def load_definition(path):
    return validate_definition(decode(Path(path).read_bytes()))


def first_boot_plan(envelope, keys, policy, artifacts, now, expected_builder):
    manifest = verify_signed(envelope, keys, now, policy)
    verify_artifacts(manifest, artifacts)
    require(decode((Path(artifacts) / 'compose.json').read_bytes()) == compose(manifest))
    verify_provenance(manifest, (Path(artifacts) / 'provenance.json').read_bytes(), expected_builder)
    from build import verify_image_evidence
    images = verify_image_evidence(decode((Path(artifacts) / 'image-envelope.json').read_bytes()), keys, now, policy['revoked_digests'])
    require(images['source_sha'] == manifest['source_sha'])
    for role, image in manifest['images'].items():
        signed_role = 'web' if role in ('worker', 'scheduler') else role
        require(images['images'][signed_role]['digest'] == image['reference'].split('@sha256:')[1])
    return {'schema_version': 1, 'manifest_sha256': hashlib.sha256(canonical(manifest)).hexdigest(),
            'version': manifest['version'], 'sequence': manifest['sequence'], 'channel': manifest['channel'],
            'images': sorted({image['reference'] for image in manifest['images'].values()}),
            'compose_sha256': manifest['artifacts']['compose.json']['sha256'],
            'activation_authorized': False, 'image_signatures_verified': True, 'mode': 'replay', 'state': 'verified_plan'}


class BootstrapState:
    def __init__(self, directory):
        self.directory = Path(directory)
        require(not self.directory.is_symlink())
        self.directory.mkdir(mode=0o700, parents=True, exist_ok=True)

    def _load(self):
        path = self.directory / 'state.json'
        if not path.exists():
            return {'schema_version': 1, 'state': 'setup_required', 'current': None, 'last_known_good': None, 'pending': None, 'events': []}
        require(not path.is_symlink())
        return decode(path.read_bytes())

    def transact(self, operation):
        descriptor = os.open(self.directory / 'lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
        with os.fdopen(descriptor, 'a+b') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            state = self._load()
            result = operation(state)
            raw = canonical(state)
            path = self.directory / ('state-' + uuid.uuid4().hex + '.tmp')
            with path.open('xb') as stream:
                os.chmod(path, 0o600)
                stream.write(raw)
                stream.flush()
                os.fsync(stream.fileno())
            os.replace(path, self.directory / 'state.json')
            descriptor = os.open(self.directory, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(descriptor)
            finally:
                os.close(descriptor)
            return result

    def stage(self, plan):
        require(plan['activation_authorized'] is False and plan['mode'] == 'replay' and plan['state'] == 'verified_plan')
        def update(state):
            if state['pending'] is not None:
                require(state['pending']['manifest_sha256'] == plan['manifest_sha256'])
                return state
            if state['current'] is not None:
                require(plan['sequence'] >= state['current']['sequence'] and plan['channel'] == state['current']['channel'])
            state['pending'] = plan
            state['state'] = 'awaiting_replay_health'
            state['events'].append({'kind': 'verified_plan_staged', 'manifest_sha256': plan['manifest_sha256']})
            return state
        return self.transact(update)

    def reconcile(self, manifest_hash, health):
        exact(health, {'schema_version', 'mode', 'services', 'image_source_available'})
        require(health['schema_version'] == 1 and health['mode'] == 'replay'
                and type(health['image_source_available']) is bool)
        exact(health['services'], {'web', 'worker', 'scheduler', 'proxy', 'database'})
        require(all(type(value) is bool for value in health['services'].values()))
        def update(state):
            require(state['pending'] is not None and state['pending']['manifest_sha256'] == manifest_hash)
            if health['image_source_available'] and all(health['services'].values()):
                if state['current'] is None or state['current']['manifest_sha256'] != manifest_hash:
                    state['last_known_good'] = state['current']
                state['current'] = state['pending']
                state['pending'] = None
                state['state'] = 'ready_replay'
                state['events'].append({'kind': 'replay_health_verified', 'manifest_sha256': manifest_hash})
            else:
                state['state'] = 'reconciliation_required'
                state['events'].append({'kind': 'replay_health_incomplete', 'manifest_sha256': manifest_hash})
            return state
        return self.transact(update)

    def recover(self, plan, reason):
        require(isinstance(reason, str) and 1 <= len(reason.strip()) <= 1000)
        def update(state):
            require(state['last_known_good'] is not None and state['last_known_good']['manifest_sha256'] == plan['manifest_sha256']
                    and plan['activation_authorized'] is False and plan['image_signatures_verified'] is True)
            state['current'], state['last_known_good'] = plan, state['current']
            state['pending'] = None
            state['state'] = 'recovered_replay'
            state['events'].append({'kind': 'operator_recovery_plan', 'reason': reason, 'manifest_sha256': plan['manifest_sha256']})
            return state
        return self.transact(update)

    def status(self):
        state = self._load()
        return {'schema_version': 1, 'state': state['state'], 'mode': 'replay', 'activation_authorized': False,
                'version': None if state['current'] is None else state['current']['version'],
                'pending_manifest': None if state['pending'] is None else state['pending']['manifest_sha256'],
                'recovery_available': state['last_known_good'] is not None}


def build_definition(definition):
    validate_definition(definition)
    snapshot = 'http://snapshot.debian.org/archive/debian/' + definition['snapshot'] + '/'
    packages = ' '.join(name + '=' + version for name, version in sorted(definition['builder_packages'].items()))
    include = ','.join(name + '=' + version for name, version in sorted(definition['packages'].items()))
    return ('FROM ' + definition['base_image'] + '\nENV SOURCE_DATE_EPOCH=' + str(definition['source_date_epoch']) + ' DEBIAN_FRONTEND=noninteractive\n'
            'RUN rm -f /etc/apt/sources.list.d/* && printf "%s\\n" "deb [check-valid-until=no] ' + snapshot + ' trixie main" > /etc/apt/sources.list '
            '&& apt-get update && apt-get install -y --no-install-recommends ' + packages + '\n'
            'COPY scripts/release /opt/testbench-release\n'
            'RUN mkdir /output && mmdebstrap --mode=root --skip=chroot/mount --variant=minbase --architectures=amd64 '
            '--aptopt=Acquire::Check-Valid-Until=false --include=' + include + ' trixie /rootfs "deb [check-valid-until=no] ' + snapshot + ' trixie main"\n'
            'RUN python3 /opt/testbench-release/bootstrap.py prepare-rootfs --root /rootfs\n'
            'RUN find /rootfs -print0 | xargs -0 touch -h -d @' + str(definition['source_date_epoch']) + '\n'
            'RUN python3 /opt/testbench-release/bootstrap.py inventory --root /rootfs --output /output/bootstrap.spdx.json\n'
            'RUN truncate -s ' + str(definition['filesystem_size_mib']) + 'M /output/bootstrap.raw && '
            'E2FSPROGS_FAKE_TIME=' + str(definition['source_date_epoch']) + ' mke2fs -q -t ext4 -F '
            '-U 2be04d14-bb98-51e7-947b-454392a97b9f -E hash_seed=2be04d14-bb98-51e7-947b-454392a97b9f,lazy_itable_init=0,lazy_journal_init=0 '
            '-d /rootfs /output/bootstrap.raw\n'
            'FROM scratch\nCOPY --from=0 /output/bootstrap.raw /bootstrap.raw\nCOPY --from=0 /output/bootstrap.spdx.json /bootstrap.spdx.json\n')


def prepare_rootfs(root):
    require(root.is_dir() and root.resolve() != Path('/'))
    for relative in ['etc/machine-id', 'var/lib/dbus/machine-id']:
        path = root / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        if path.is_symlink():
            path.unlink()
        path.write_text('')
    for relative, entry in [('etc/passwd', 'testbench-bootstrap:x:900:900:ASIC Testbench status:/nonexistent:/usr/sbin/nologin'),
                            ('etc/group', 'testbench-bootstrap:x:900:')]:
        path = root / relative
        existing = path.read_text().splitlines()
        require(not any(line.split(':')[0] == 'testbench-bootstrap' or line.split(':')[2] == '900' for line in existing))
        path.write_text('\n'.join([*existing, entry]) + '\n')
    shadow = root / 'etc/shadow'
    rows = []
    for line in shadow.read_text().splitlines():
        fields = line.split(':')
        fields[1] = '!'
        rows.append(':'.join(fields))
    rows.append('testbench-bootstrap:!:1:0:99999:7:::')
    shadow.write_text('\n'.join(rows) + '\n')
    os.chmod(shadow, 0o600)
    for relative in ['etc/ssh', 'var/log', 'var/cache/apt/archives', 'var/lib/apt/lists', 'var/lib/systemd/random-seed']:
        path = root / relative
        if path.is_dir():
            shutil.rmtree(path)
        elif path.exists():
            path.unlink()
    destination = root / 'usr/lib/testbench-release'
    destination.mkdir(parents=True)
    for name in ['bootstrap.py', 'contract.py', 'candidate.py', 'build.py']:
        shutil.copyfile(Path(__file__).parent / name, destination / name)
    service = root / 'etc/systemd/system/testbench-bootstrap.service'
    service.parent.mkdir(parents=True, exist_ok=True)
    service.write_text('[Unit]\nDescription=ASIC Testbench local release status\nAfter=local-fs.target\nRequiresMountsFor=/var/lib/testbench\n\n'
                       '[Service]\nType=oneshot\nUser=testbench-bootstrap\nGroup=testbench-bootstrap\nStateDirectory=testbench/bootstrap\nStateDirectoryMode=0700\n'
                       'ProtectSystem=strict\nProtectHome=yes\nPrivateTmp=yes\nPrivateDevices=yes\n'
                       'NoNewPrivileges=yes\nRestrictAddressFamilies=AF_UNIX\n'
                       'ExecStart=/usr/bin/python3 /usr/lib/testbench-release/bootstrap.py status --state /var/lib/testbench/bootstrap\n'
                       'StandardOutput=journal+console\n\n[Install]\nWantedBy=multi-user.target\n')
    wants = root / 'etc/systemd/system/multi-user.target.wants'
    wants.mkdir(parents=True, exist_ok=True)
    (wants / service.name).symlink_to('../' + service.name)
    (root / 'etc/issue').write_text('ASIC Testbench\nSetup required. Miner and printer contact remain disabled.\n')
    (root / 'etc/nftables.conf').write_text('table inet testbench {\n chain input { type filter hook input priority 0; policy drop; iifname "lo" accept; ct state established,related accept; udp sport 67 udp dport 68 accept; udp sport 547 udp dport 546 accept; meta l4proto { icmp, ipv6-icmp } accept; tcp dport { 80, 443 } accept; }\n chain forward { type filter hook forward priority 0; policy drop; }\n}\n')
    network = root / 'etc/systemd/network'
    network.mkdir(parents=True, exist_ok=True)
    (network / '20-wired.network').write_text('[Match]\nType=ether\n\n[Network]\nDHCP=yes\n')
    (root / 'etc/hostname').write_text('asic-testbench\n')
    (root / 'etc/hosts').write_text('127.0.0.1 localhost\n::1 localhost\n')
    resolver = root / 'etc/resolv.conf'
    if resolver.exists() or resolver.is_symlink():
        resolver.unlink()
    resolver.symlink_to('/run/systemd/resolve/stub-resolv.conf')
    for name in ['systemd-networkd.service', 'systemd-resolved.service', 'nftables.service']:
        (wants / name).symlink_to('/usr/lib/systemd/system/' + name)
    persistent = root / 'var/lib/testbench'
    persistent.mkdir(mode=0o755, parents=True, exist_ok=True)
    (root / 'etc/fstab').write_text('LABEL=testbench-data /var/lib/testbench ext4 defaults,nodev,nosuid 0 2\n')
    docker = root / 'etc/docker'
    docker.mkdir(parents=True, exist_ok=True)
    (docker / 'daemon.json').write_text('{"data-root":"/var/lib/testbench/docker"}\n')
    override = root / 'etc/systemd/system/docker.service.d'
    override.mkdir(parents=True, exist_ok=True)
    (override / 'storage.conf').write_text('[Unit]\nRequiresMountsFor=/var/lib/testbench\n')


def inventory(root):
    packages = []
    for block in (root / 'var/lib/dpkg/status').read_text().split('\n\n'):
        fields = dict(line.split(': ', 1) for line in block.splitlines() if ': ' in line and not line.startswith(' '))
        if fields.get('Status') != 'install ok installed':
            continue
        packages.append({'name': fields['Package'], 'versionInfo': fields['Version'], 'sourceInfo': fields.get('Source', fields['Package']),
                         'downloadLocation': 'NOASSERTION', 'licenseConcluded': 'NOASSERTION', 'licenseDeclared': 'NOASSERTION',
                         'copyrightText': 'NOASSERTION', 'filesAnalyzed': False})
    packages.sort(key=lambda value: (value['name'], value['versionInfo']))
    require(bool(packages))
    for index, package in enumerate(packages):
        package['SPDXID'] = 'SPDXRef-Package-' + str(index + 1)
    return {'spdxVersion': 'SPDX-2.3', 'dataLicense': 'CC0-1.0', 'SPDXID': 'SPDXRef-DOCUMENT',
            'name': 'asic-testbench-debian-bootstrap',
            'documentNamespace': 'https://spdx.org/spdxdocs/testbench-bootstrap-' + hashlib.sha256(canonical(packages)).hexdigest(),
            'creationInfo': {'created': '1970-01-01T00:00:00Z', 'creators': ['Tool: asic-testbench-bootstrap-v1']},
            'comment': 'Installed Debian package inventory. Redistribution notice review remains required.', 'packages': packages,
            'relationships': [{'spdxElementId': 'SPDXRef-DOCUMENT', 'relationshipType': 'DESCRIBES', 'relatedSpdxElement': item['SPDXID']} for item in packages]}


def build_image(root, definition, output, test_trust_output=None):
    from attest import (bootstrap_evidence, bootstrap_manifest, bootstrap_provenance, checksums, commit,
                        git, sha256, test_envelope, verify_envelope)
    from build import run, source_archive
    require(not output.exists())
    sha = git(root, 'rev-parse', 'HEAD').decode().strip()
    commit(root, sha, clean=True)
    require(definition == decode(git(root, 'show', sha + ':scripts/release/bootstrap.json')))
    if test_trust_output is not None:
        require(not test_trust_output.exists() and output.resolve() not in test_trust_output.resolve().parents
                and root.resolve() not in test_trust_output.resolve().parents)
    output.mkdir(mode=0o700, parents=True)
    with tempfile.TemporaryDirectory(prefix='asic-bootstrap-build-') as temporary:
        context = Path(temporary)
        source_hash = source_archive(root, sha, context, paths=('scripts/release',))
        (context / 'Dockerfile').write_text(build_definition(definition))
        hashes = []
        for repetition in (1, 2):
            target = output / str(repetition)
            run(['docker', 'buildx', 'build', '--no-cache', '--platform', 'linux/amd64', '--output',
                 'type=local,dest=' + str(target.resolve()), str(context)], timeout=3600)
            path = target / 'bootstrap.raw'
            with path.open('rb') as stream:
                hashes.append(hashlib.file_digest(stream, 'sha256').hexdigest())
        require(hashes[0] == hashes[1])
        sbom = (output / '1/bootstrap.spdx.json').read_bytes()
        require(sbom == (output / '2/bootstrap.spdx.json').read_bytes())
        sbom_hash = sha256(sbom)
        provenance = canonical(bootstrap_provenance(root, sha, definition, source_hash, hashes[0], sbom_hash, decode(sbom)))
        os.replace(output / '1/bootstrap.raw', output / 'bootstrap.raw')
        os.replace(output / '1/bootstrap.spdx.json', output / 'bootstrap.spdx.json')
        shutil.rmtree(output / '1')
        shutil.rmtree(output / '2')
        (output / 'bootstrap-provenance.json').write_bytes(provenance)
        evidence = bootstrap_evidence(sha, definition, source_hash, hashes[0], sbom_hash)
        (output / 'bootstrap-evidence.json').write_bytes(evidence)
        (output / 'SHA256SUMS').write_bytes(checksums({'bootstrap.raw': hashes[0], 'bootstrap.spdx.json': sbom_hash,
                                                       'bootstrap-provenance.json': sha256(provenance),
                                                       'bootstrap-evidence.json': sha256(evidence)}))
        if test_trust_output is not None:
            now = int(time.time())
            manifest = bootstrap_manifest(root, sha, output)
            envelope, keys = test_envelope(manifest, now)
            (output / 'bootstrap-envelope.json').write_bytes(envelope)
            require(verify_envelope(output / 'bootstrap-envelope.json', keys, now, sha, ()) == manifest)
            with test_trust_output.open('xb') as stream:
                stream.write(canonical(keys))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    status = commands.add_parser('status')
    status.add_argument('--state', type=Path, required=True)
    prepare = commands.add_parser('prepare-rootfs')
    prepare.add_argument('--root', type=Path, required=True)
    build = commands.add_parser('build')
    build.add_argument('--output', type=Path, required=True)
    build.add_argument('--definition', type=Path, default=ROOT / 'scripts/release/bootstrap.json')
    build.add_argument('--test-trust-output', type=Path, help='write a disposable test public key policy outside the candidate')
    for name in ['plan', 'recover']:
        command = commands.add_parser(name)
        command.add_argument('--envelope', type=Path, required=True)
        command.add_argument('--trusted-keys', type=Path, required=True)
        command.add_argument('--policy', type=Path, required=True)
        command.add_argument('--artifacts', type=Path, required=True)
        command.add_argument('--now', type=int, required=True)
        command.add_argument('--builder-id', required=True)
        command.add_argument('--state', type=Path, required=True)
        if name == 'recover':
            command.add_argument('--reason', required=True)
    reconcile = commands.add_parser('reconcile')
    reconcile.add_argument('--state', type=Path, required=True)
    reconcile.add_argument('--manifest-sha256', required=True)
    reconcile.add_argument('--health', type=Path, required=True)
    inventory_command = commands.add_parser('inventory')
    inventory_command.add_argument('--root', type=Path, required=True)
    inventory_command.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    try:
        if args.command == 'status':
            print(json.dumps(BootstrapState(args.state).status(), sort_keys=True))
        elif args.command == 'prepare-rootfs':
            prepare_rootfs(args.root)
        elif args.command == 'inventory':
            args.output.write_bytes(canonical(inventory(args.root)))
        elif args.command == 'build':
            build_image(ROOT, load_definition(args.definition), args.output, args.test_trust_output)
        elif args.command in ('plan', 'recover'):
            plan = first_boot_plan(decode(args.envelope.read_bytes()), decode(args.trusted_keys.read_bytes()), decode(args.policy.read_bytes()), args.artifacts, args.now, args.builder_id)
            state = BootstrapState(args.state)
            state.stage(plan) if args.command == 'plan' else state.recover(plan, args.reason)
            print(json.dumps(state.status(), sort_keys=True))
        elif args.command == 'reconcile':
            state = BootstrapState(args.state)
            state.reconcile(args.manifest_sha256, decode(args.health.read_bytes()))
            print(json.dumps(state.status(), sort_keys=True))
        return 0
    except (ValueError, OSError, KeyError, TypeError, subprocess.SubprocessError):
        print('bootstrap_operation_rejected', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
