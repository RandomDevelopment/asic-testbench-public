#!/usr/bin/env python3
"""Download and apply signed, schema-compatible application images while idle."""
import argparse
import fcntl
import gzip
import hashlib
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.request
import uuid

sys.path.insert(0, str(Path('/usr/lib/testbench-release') if Path('/usr/lib/testbench-release').is_dir() else Path(__file__).resolve().parents[1] / 'release'))
from contract import canonical, decode, require, verify_signed
from build import normalized_oci, verify_local_images, read_lock
sys.path.insert(0, str(Path(__file__).resolve().parent))
from feed import GithubFeed, FeedError

SCHEMA_PROBE = "echo hash('sha256', implode('', array_map(fn($p) => basename($p).hash_file('sha256', $p), glob('/workspace/database/migrations/*.php'))));"


def execute(args, **kwargs):
    return subprocess.check_output(args, timeout=240, stderr=subprocess.DEVNULL, **kwargs)


def save(path, value):
    temporary = path.with_suffix('.tmp')
    with temporary.open('wb') as stream:
        os.chmod(temporary, 0o600)
        stream.write(canonical(value))
        stream.flush()
        os.fsync(stream.fileno())
    os.replace(temporary, path)
    descriptor = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(descriptor)
    finally:
        os.close(descriptor)


def verify_manifest(raw, trust, installed, now):
    keys = decode((trust / 'trusted-keys.json').read_bytes())
    configuration = decode((trust / 'policy.json').read_bytes())
    policy = {'channel': 'beta', 'minimum_sequence': max(1, installed.get('sequence', 0)),
              'minimum_version': installed.get('version', '0.0.0'), 'bootstrap_version': '1.0.0',
              'schema_version': 1, 'revoked_digests': configuration['revoked_digests']}
    return verify_signed(decode(raw), keys, now, policy)


def verify_candidate(folder, trust, installed, now):
    require(folder.is_dir() and not folder.is_symlink())
    keys = decode((trust / 'trusted-keys.json').read_bytes())
    configuration = decode((trust / 'policy.json').read_bytes())
    manifest = verify_manifest((folder / 'envelope.json').read_bytes(), trust, installed, now)
    evidence = verify_local_images(decode((folder / 'image-envelope.json').read_bytes()), keys, now, folder,
                                   manifest['source_sha'], read_lock(trust / 'build-lock.json'), configuration['builder_id'])
    for role, item in evidence['images'].items():
        require(manifest['images'][role]['reference'].endswith('@sha256:' + item['digest']))
    require(manifest['sequence'] >= installed.get('sequence', 0))
    require(manifest['images']['web']['platform'] == 'linux/amd64')
    return manifest


def load_image(path, expected_digest):
    # The signed OCI digest authenticates every config and layer before Docker sees them.
    with tempfile.TemporaryDirectory(prefix='testbench-image-') as temporary:
        folder = Path(temporary)
        cached = folder / 'verified.oci'
        shutil.copyfile(path, cached)
        require(normalized_oci(cached) == expected_digest)
        return _load_cached_image(cached, folder)


def _load_cached_image(path, folder):
    with tarfile.open(path) as source:
        index = json.load(source.extractfile('index.json'))
        selected = next(item for item in index['manifests'] if item.get('annotations', {}).get('vnd.docker.reference.type') != 'attestation-manifest')
        manifest = json.load(source.extractfile('blobs/sha256/' + selected['digest'].split(':')[1]))
        config_id = manifest['config']['digest'].split(':')[1]
        config = source.extractfile('blobs/sha256/' + config_id).read()
        with tarfile.open(folder / 'image.tar', 'w') as output:
            def add(name, content):
                item = tarfile.TarInfo(name)
                item.size = len(content)
                output.addfile(item, io.BytesIO(content))
            add(config_id + '.json', config)
            layers = []
            for position, item in enumerate(manifest['layers']):
                content = source.extractfile('blobs/sha256/' + item['digest'].split(':')[1]).read()
                if content[:2] == b'\x1f\x8b':
                    content = gzip.decompress(content)
                name = str(position) + '/layer.tar'
                add(name, content)
                layers.append(name)
            add('manifest.json', canonical([{'Config': config_id + '.json', 'RepoTags': [], 'Layers': layers}]))
        execute(['docker', 'load', '-i', str(folder / 'image.tar')])
    return 'sha256:' + config_id


class Updater:
    def __init__(self, instance, trust, health_url):
        self.instance, self.trust, self.health_url = instance, trust, health_url
        self.path = instance / 'update-status.json'
        self.compose = ['docker', 'compose', '--env-file', str(instance / 'instance.env'), '-f', str(instance / 'compose.json')]
        self.state = decode(self.path.read_bytes()) if self.path.exists() else {'version': '0.1.0-dev.1', 'sequence': 0, 'state': 'unconfigured'}

    def record(self, **values):
        self.state.update(values)
        self.state['checked_at'] = int(time.time())
        save(self.path, self.state)
        public = self.instance / 'update-public'
        public.mkdir(mode=0o755, exist_ok=True)
        save(public / 'status.json', {key: self.state.get(key) for key in ('version', 'available_version', 'state', 'error', 'checked_at', 'automatic', 'channel')})
        os.chmod(public / 'status.json', 0o644)

    def command(self, action):
        result = execute(self.compose + ['exec', '-T', 'web', 'php', 'artisan', 'app:development-update', action, self.state['owner'], str(self.state.get('fence', 0))])
        return json.loads(result)

    def health(self, expected):
        with urllib.request.urlopen(self.health_url, timeout=15) as response:
            require(response.status == 200)
        require(self.command('health')['version'] == expected)

    def restart(self):
        document = json.loads((self.instance / 'compose.json').read_bytes())
        execute(self.compose + ['up', '-d', '--wait', '--wait-timeout', '180', *application_services(document)])
        # Compiled views persist on the data volume and can be newer than the replacement image.
        execute(self.compose + ['exec', '-T', 'web', 'php', 'artisan', 'view:clear'])

    def finish(self, state, **values):
        # Persist completion before releasing maintenance so interruption cannot restart images without it.
        self.record(state='release_pending', completion_state=state, **values)
        try:
            self.command('release')
            self.record(state=state)
        except Exception:
            self.record(state='recovery_required', error='maintenance_release_requires_inspection')

    def rollback(self):
        self.record(state='rolling_back')
        try:
            shutil.copyfile(self.instance / 'previous-compose.json', self.instance / 'compose.json')
            self.restart()
            self.health(self.state['version'])
            self.finish('rolled_back', error='candidate_activation_failed', failed_manifest=self.state.get('candidate_manifest'))
        except Exception:
            self.record(state='recovery_required', error='rollback_failed_maintenance_held')

    def run(self, candidate=None):
        local = self.instance.parent / 'updates/incoming/current'
        if self.state['state'] == 'backing_up':
            self.record(state='recovery_required', error='interrupted_backup_maintenance_held')
            return
        if candidate is not None or self.state['state'] in ('release_pending', 'activating', 'rolling_back', 'recovery_required'):
            self.check(candidate or local)
            return
        if not (self.trust / 'feed.json').is_file():
            if local.is_dir():
                self.check(local)
            else:
                self.record(state='unconfigured', automatic=False, error='feed_configuration_missing')
            return
        if not all((self.trust / name).is_file() for name in ('trusted-keys.json', 'policy.json', 'build-lock.json')):
            self.record(state='unconfigured', automatic=False, error='trusted_release_configuration_missing')
            return
        try:
            self.record(state='checking', error=None)
            client = GithubFeed(self.trust)
            selected = client.fetch(self.instance.parent / 'updates/incoming',
                                    lambda raw: verify_manifest(raw, self.trust, self.state, int(time.time())),
                                    lambda path: verify_candidate(path, self.trust, self.state, int(time.time())),
                                    self.record, installed=self.state)
            if selected is not None:
                self.check(selected)
        except FeedError as error:
            self.record(state='download_failed', error=str(error))
        except Exception:
            self.record(state='download_failed', error='feed_signature_package_or_configuration_invalid')

    def check(self, candidate):
        if self.state['state'] == 'release_pending':
            self.finish(self.state['completion_state'])
            return
        if self.state['state'] in ('activating', 'rolling_back'):
            self.rollback()
            return
        if self.state['state'] == 'recovery_required':
            return
        if not (self.trust / 'trusted-keys.json').is_file():
            self.record(state='unconfigured', error='approved_signing_keys_and_feed_missing', available_version=None)
            return
        if not candidate.is_dir():
            self.record(state='waiting_for_signed_package', available_version=None)
            return
        try:
            manifest = verify_candidate(candidate, self.trust, self.state, int(time.time()))
            if manifest['sequence'] == self.state.get('sequence', 0):
                self.record(state='current', error=None)
                return
            self.record(available_version=manifest['version'], owner=self.state.get('owner', '01' + uuid.uuid4().hex[:24].upper()))
            candidate_hash = hashlib.sha256(canonical(manifest)).hexdigest()
            if self.state.get('failed_manifest') == candidate_hash:
                self.record(state='rolled_back', error='candidate_activation_failed')
                return
            self.record(candidate_manifest=candidate_hash)
            image = load_image(candidate / 'web/image-1.oci', manifest['images']['web']['reference'].split('@')[1])
            current = execute(self.compose + ['exec', '-T', 'web', 'php', '-r', SCHEMA_PROBE])
            incoming = execute(['docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'php', image, '-r', SCHEMA_PROBE])
            require(current == incoming)
            self.record(state='waiting_idle')
            fence = self.command('acquire')['fence']
            if not fence:
                return
            self.record(fence=fence, state='backing_up')
            backup = self.command('backup')['backup']
            self.record(backup=backup)
            document = json.loads((self.instance / 'compose.json').read_bytes())
            shutil.copyfile(self.instance / 'compose.json', self.instance / 'previous-compose.json')
            for role in application_services(document):
                document['services'][role]['image'] = image
                document['services'][role]['pull_policy'] = 'never'
            self.record(state='activating')
            save(self.instance / 'compose.json', document)
            self.restart()
            self.health(manifest['version'])
            self.finish('current', version=manifest['version'], sequence=manifest['sequence'], error=None)
        except Exception:
            if self.state['state'] == 'activating':
                self.rollback()
            else:
                if self.state.get('fence') and self.state['state'] == 'backing_up':
                    self.finish('rejected', error='signature_schema_backup_or_package_verification_failed')
                else:
                    self.record(state='rejected', error='signature_schema_backup_or_package_verification_failed')


def application_services(document):
    roles = ['web', 'worker', 'scheduler']
    if 'discovery-worker' in document['services']:
        roles.append('discovery-worker')
    return roles


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--instance', type=Path, default=Path('/var/lib/testbench/instance'))
    parser.add_argument('--trust', type=Path, default=Path('/etc/testbench-release'))
    parser.add_argument('--candidate', type=Path, help='Explicit local signed package instead of automatic acquisition')
    parser.add_argument('--health-url', default='http://127.0.0.1/health')
    args = parser.parse_args()
    with (args.instance / 'updater.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        Updater(args.instance, args.trust, args.health_url).run(args.candidate)


if __name__ == '__main__':
    main()
