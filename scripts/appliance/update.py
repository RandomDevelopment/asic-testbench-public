#!/usr/bin/env python3
"""Apply GitHub development releases while the appliance is idle."""
import argparse
import fcntl
import gzip
import io
import json
import logging
import re
import os
from pathlib import Path
import shutil
import subprocess
import stat
import sys
import tarfile
import tempfile
import time
import urllib.request
import uuid
from contextlib import contextmanager

sys.path.insert(0, str(Path('/usr/lib/testbench-release') if Path('/usr/lib/testbench-release').is_dir() else Path(__file__).resolve().parents[1] / 'release'))
from contract import canonical, decode, digest, exact, integer, require, version_order
from build import normalized_oci
sys.path.insert(0, str(Path(__file__).resolve().parent))
from feed import GithubFeed, FeedError, MAX_DOCUMENT

LOG = logging.getLogger(__name__)
PUBLIC_STATUS = ('version', 'source_sha', 'available_version', 'available_revision', 'state', 'error', 'checked_at', 'post_update_pending')
SCHEMA_PROBE = "echo hash('sha256', implode('', array_map(fn($p) => basename($p).hash_file('sha256', $p), glob('/workspace/database/migrations/*.php'))));"


def execute(args, **kwargs):
    return subprocess.check_output(args, timeout=240, stderr=subprocess.DEVNULL, **kwargs)


def save(path, value, mode=0o600):
    temporary = path.with_suffix('.tmp')
    with temporary.open('wb') as stream:
        os.chmod(temporary, mode)
        stream.write(canonical(value))
        stream.flush()
        os.fsync(stream.fileno())
    os.replace(temporary, path)
    descriptor = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(descriptor)
    finally:
        os.close(descriptor)


def verify_manifest(raw):
    manifest = decode(raw)
    exact(manifest, {'schema_version', 'version', 'sequence', 'source_sha', 'image_sha256', 'migrations_sha256'})
    integer(manifest['schema_version'], minimum=1, maximum=1)
    integer(manifest['sequence'], minimum=1, maximum=999_999_999_999_999)
    source = manifest['source_sha']
    require(isinstance(source, str) and re.fullmatch(r'[0-9a-f]{40}', source))
    digest(manifest['image_sha256'])
    digest(manifest['migrations_sha256'])
    version_order(manifest['version'])
    return manifest


def load_image(path, expected_digest):
    # Check the digest of every config and layer before Docker sees them.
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
    def __init__(self, instance, health_url):
        self.instance, self.health_url = instance, health_url
        self.path = instance / 'update-status.json'
        self.compose = ['docker', 'compose', '--env-file', str(instance / 'instance.env'), '-f', str(instance / 'compose.json')]
        self.state = decode(self.path.read_bytes()) if self.path.exists() else {'version': '0.1.0-dev.1', 'sequence': 0, 'state': 'disabled'}

    def record(self, **values):
        self.state.update(values)
        save(self.path, self.state)
        public = self.instance / 'update-public'
        public.mkdir(exist_ok=True)
        public.chmod(0o755)
        status = {key: self.state.get(key) for key in PUBLIC_STATUS}
        if self.state['state'] in ('release_pending', 'recovery_required'):
            status['post_update_pending'] = None
        save(public / 'status.json', status, mode=0o644)
        if 'state' in values or 'error' in values:
            LOG.info('State %s. Detail %s', self.state['state'], self.state.get('error') or 'none')

    @contextmanager
    def preferences(self):
        path = self.instance / 'update-preferences' / 'preferences.json'
        try:
            stream = os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb')
        except OSError:
            yield {}
            return
        with stream:
            try:
                fcntl.flock(stream, fcntl.LOCK_SH | fcntl.LOCK_NB)
                require(stat.S_ISREG(os.fstat(stream.fileno()).st_mode))
                raw = stream.read(4097)
                require(len(raw) <= 4096)
                preferences = json.loads(raw)
            except (OSError, ValueError):
                preferences = {}
            yield preferences if isinstance(preferences, dict) else {}

    def enabled(self):
        with self.preferences() as preferences:
            return preferences.get('automatic') is True

    def verify_candidate(self, folder, sequence, source_sha):
        LOG.info('Verifying bundle manifest for revision %s', source_sha)
        with (folder / 'manifest.json').open('rb') as stream:
            manifest = verify_manifest(stream.read(MAX_DOCUMENT + 1))
        require(manifest['source_sha'] == source_sha and manifest['sequence'] == sequence)
        require(version_order(manifest['version']) >= version_order(self.state['version']))
        return manifest

    def command(self, action):
        result = execute(self.compose + ['exec', '-T', 'web', 'php', 'artisan', 'app:development-update', action, self.state['owner'], str(self.state.get('fence', 0))])
        return json.loads(result)

    def health(self, expected, revision=None):
        LOG.info('Checking HTTP, database and application identity')
        with urllib.request.urlopen(self.health_url, timeout=15) as response:
            require(response.status == 200)
        health = self.command('health')
        require(health['version'] == expected and (revision is None or health.get('revision') == revision))

    def restart(self):
        LOG.info('Starting application services and clearing compiled views')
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
            save(self.instance / 'compose.json', json.loads((self.instance / 'previous-compose.json').read_bytes()))
            self.restart()
            self.health(self.state['version'], self.state.get('source_sha'))
            self.finish('rolled_back', error='candidate_activation_failed', failed_manifest=self.state.get('candidate_manifest'))
        except Exception:
            self.record(state='recovery_required', error='rollback_failed_maintenance_held')

    def run(self):
        with self.preferences() as preferences:
            pending = self.state.get('post_update_pending')
            if pending and preferences.get('acknowledged_revision') == pending:
                self.record(post_update_pending=None)
                LOG.info('Cleared acknowledged post-update wizard flag for %s', pending)
        if self.state['state'] == 'backing_up':
            self.record(state='recovery_required', error='interrupted_backup_maintenance_held')
            return
        if self.state['state'] == 'release_pending':
            self.finish(self.state['completion_state'])
            return
        if self.state['state'] in ('activating', 'rolling_back'):
            self.rollback()
            return
        if self.state['state'] == 'recovery_required':
            return
        if self.state['state'] == 'acquiring':
            fence = self.command('lease')['fence']
            if fence:
                self.record(fence=fence)
                self.finish('waiting_idle', error=None)
            else:
                self.record(state='waiting_idle', error=None)
            return
        if not self.enabled():
            self.record(state='disabled', error=None, available_version=None, available_revision=None)
            return

        self.record(state='checking', error=None, checked_at=int(time.time()))
        try:
            selected = GithubFeed(self.enabled).fetch(self.instance.parent / 'updates/incoming',
                                                     self.state, self.verify_candidate, self.record)
        except FeedError as error:
            if error.args == ('automatic_updates_disabled',):
                self.record(state='disabled', error=None)
            elif error.args == ('older_update_ignored',):
                self.record(state='current', available_version=None, available_revision=None, error=str(error))
            else:
                self.record(state='download_failed', error=str(error))
            return
        except (OSError, ValueError, KeyError, TypeError, AttributeError, tarfile.TarError, EOFError) as error:
            LOG.warning('Feed check failed (%s)', type(error).__name__)
            self.record(state='download_failed', error='github_release_or_bundle_verification_failed')
            return
        if selected is not None:
            self.check(*selected)

    def check(self, candidate, manifest):
        if not self.enabled():
            self.record(state='disabled', error=None)
            return
        self.record(available_version=manifest['version'], available_revision=manifest['source_sha'],
                    owner=self.state.get('owner', '01' + uuid.uuid4().hex[:24].upper()),
                    candidate_manifest=manifest['source_sha'])
        failure = 'image_or_schema_verification_failed'
        try:
            LOG.info('Checking installed migration files')
            current = execute(self.compose + ['exec', '-T', 'web', 'php', '-r', SCHEMA_PROBE])
            if current != manifest['migrations_sha256'].encode('ascii'):
                self.record(state='rejected', error='schema_migration_required')
                return
            LOG.info('Verifying and loading application OCI image')
            image = load_image(candidate / 'web.oci', 'sha256:' + manifest['image_sha256'])
            incoming = execute(['docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'php', image, '-r', SCHEMA_PROBE])
            require(current == incoming)
            if not self.enabled():
                self.record(state='disabled', error=None)
                return
            self.record(state='acquiring', error=None)
            LOG.info('Checking sustained idle and acquiring the maintenance lease')
            fence = self.command('acquire')['fence']
            if not fence:
                self.record(state='waiting_idle')
                return
            self.record(fence=fence, state='backing_up')
            failure = 'verified_backup_failed'
            LOG.info('Creating and verifying the database backup')
            backup = self.command('backup')['backup']
            self.record(backup=backup)
            failure = 'candidate_preparation_failed'
            document = json.loads((self.instance / 'compose.json').read_bytes())
            save(self.instance / 'previous-compose.json', document)
            for role in application_services(document):
                document['services'][role]['image'] = image
                document['services'][role]['pull_policy'] = 'never'
            with self.preferences() as preferences:
                if preferences.get('automatic') is not True:
                    self.finish('disabled', error=None)
                    return
                self.record(state='activating')
                save(self.instance / 'compose.json', document)
            self.restart()
            self.health(manifest['version'], manifest['source_sha'])
            self.finish('current', version=manifest['version'], sequence=manifest['sequence'],
                        source_sha=manifest['source_sha'], error=None, post_update_pending=manifest['source_sha'])
            LOG.info('Persisted post-update wizard flag for %s', manifest['source_sha'])
        except Exception as error:
            LOG.warning('Update step failed (%s)', type(error).__name__)
            if self.state['state'] == 'activating':
                self.rollback()
            elif self.state['state'] == 'backing_up':
                self.finish('rejected', error=failure)
            elif self.state['state'] == 'acquiring':
                self.record(error='maintenance_acquisition_requires_reconciliation')
            else:
                self.record(state='rejected', error=failure)


def application_services(document):
    roles = ['web', 'worker', 'scheduler']
    if 'discovery-worker' in document['services']:
        roles.append('discovery-worker')
    return roles


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--instance', type=Path, default=Path('/var/lib/testbench/instance'))
    parser.add_argument('--health-url', default='http://127.0.0.1/health')
    args = parser.parse_args()
    logging.Formatter.converter = time.gmtime
    logging.basicConfig(level=logging.INFO, format='%(asctime)sZ %(levelname)s %(message)s', datefmt='%Y-%m-%dT%H:%M:%S')
    with (args.instance / 'updater.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        Updater(args.instance, args.health_url).run()


if __name__ == '__main__':
    main()
