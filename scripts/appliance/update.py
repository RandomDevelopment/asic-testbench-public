#!/usr/bin/env python3
"""Apply GitHub development releases while the appliance is idle."""
import argparse
from contextlib import contextmanager
import fcntl
import gzip
import hashlib
import io
import json
import logging
import os
from pathlib import Path
import re
import select
import shutil
import signal
import stat
import subprocess
import sys
import tarfile
import tempfile
import time
import urllib.request
import uuid

sys.path.insert(0, str(Path('/usr/lib/testbench-release') if Path('/usr/lib/testbench-release').is_dir() else Path(__file__).resolve().parents[1] / 'release'))
from build import normalized_oci
from contract import canonical, decode, digest, exact, integer, read_development_update_status, require, version_order
sys.path.insert(0, str(Path(__file__).resolve().parent))
from feed import FeedError, GithubFeed, MAX_DOCUMENT
from printer_admission import patched_cups

LOG = logging.getLogger(__name__)
PUBLIC_STATUS = ('version', 'source_sha', 'available_version', 'available_revision', 'state', 'error', 'checked_at', 'post_update_pending')
MIGRATIONS_MAP_PROBE = (
    "$files = glob('/workspace/database/migrations/*.php') ?: [];"
    "sort($files, SORT_STRING);"
    "$map = [];"
    "foreach ($files as $p) { $map[basename($p)] = hash_file('sha256', $p); }"
    "echo json_encode($map, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);"
)
INCOMING_MIGRATIONS_PROBE = (
    "$files = glob('/workspace/database/migrations/*.php') ?: [];"
    "sort($files, SORT_STRING);"
    "$map = [];"
    "foreach ($files as $p) { $map[basename($p)] = hash_file('sha256', $p); }"
    "$policyPath = '/workspace/config/automatic-update-migrations.json';"
    "$policy = null;"
    "if (is_file($policyPath) && ! is_link($policyPath)) {"
    " $policy = json_decode((string) file_get_contents($policyPath), true);"
    "}"
    "echo json_encode(['migrations' => (object) $map, 'policy' => $policy], JSON_THROW_ON_ERROR);"
)
DUMP_NAME = re.compile(r'^[A-Za-z0-9._-]+$')
PRE_UPDATE_DUMP = 'pre-update.sql.gz'
HOST_ADMISSION = 'destination-admission-1'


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
    require(isinstance(manifest, dict) and 'schema_version' in manifest)
    integer(manifest['schema_version'], minimum=1, maximum=3)
    base_keys = {'schema_version', 'version', 'sequence', 'source_sha', 'image_sha256', 'migrations_sha256'}
    if manifest['schema_version'] == 3:
        base_keys.add('host_admission')
        require(manifest.get('host_admission') == HOST_ADMISSION)
    if manifest['schema_version'] == 2 or (manifest['schema_version'] == 3 and 'images' in manifest):
        exact(manifest, base_keys | {'images'})
        images = manifest['images']
        exact(images, {'web', 'observation-agent', 'proxy'})
        for value in images.values():
            digest(value)
        require(images['web'] == manifest['image_sha256'])
    else:
        exact(manifest, base_keys)
    integer(manifest['sequence'], minimum=1, maximum=999_999_999_999_999)
    source = manifest['source_sha']
    require(isinstance(source, str) and re.fullmatch(r'[0-9a-f]{40}', source))
    digest(manifest['image_sha256'])
    digest(manifest['migrations_sha256'])
    version_order(manifest['version'])
    return manifest


def parse_migrations_map(raw):
    mapping = decode(raw)
    require(isinstance(mapping, dict))
    for name, sha in mapping.items():
        require(isinstance(name, str) and re.fullmatch(r'[A-Za-z0-9._-]+\.php', name) is not None)
        digest(sha)
    return mapping


def parse_incoming_migrations_probe(raw):
    payload = decode(raw)
    require(isinstance(payload, dict) and set(payload) == {'migrations', 'policy'})
    mapping = payload['migrations']
    require(isinstance(mapping, dict))
    for name, sha in mapping.items():
        require(isinstance(name, str) and re.fullmatch(r'[A-Za-z0-9._-]+\.php', name) is not None)
        digest(sha)
    return mapping, payload['policy']


def has_reviewed_additive_migrations(added, policy):
    if not added:
        return True
    if not isinstance(policy, dict) or type(policy.get('schema_version')) is not int or policy['schema_version'] != 1:
        return False
    entries = policy.get('migrations')
    if not isinstance(entries, dict):
        return False
    for name, sha in added.items():
        entry = entries.get(name)
        if (not isinstance(entry, dict) or set(entry) != {'sha256', 'classification'}
                or entry.get('sha256') != sha or entry.get('classification') != 'additive'):
            return False
    return True


def migrations_digest(mapping):
    result = hashlib.sha256()
    for name, sha in sorted(mapping.items()):
        result.update((name + sha).encode('utf-8'))
    return result.hexdigest()


def verify_gzip_dump(path):
    descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(descriptor, 'rb') as stream:
        metadata = os.fstat(stream.fileno())
        require(stat.S_ISREG(metadata.st_mode) and metadata.st_size > 0)
        total = 0
        tail = b''
        with gzip.GzipFile(fileobj=stream, mode='rb') as decompressed:
            while chunk := decompressed.read(65536):
                total += len(chunk)
                tail = (tail + chunk)[-256:]
    require(total > 0 and b'-- Dump completed' in tail)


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
        self.state = read_development_update_status(self.path) if self.path.exists() or self.path.is_symlink() else {'version': '0.1.0-dev.1', 'sequence': 0, 'state': 'disabled'}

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

    def feed_policy_command(self):
        directory = Path(__file__).resolve().parent
        php = shutil.which('php')
        if php is not None:
            return [php, str(directory / 'destination-admission.php')]
        image = json.loads((self.instance / 'compose.json').read_bytes())['services']['web']['image']
        require(isinstance(image, str) and re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.:/@-]{0,254}', image))
        return ['docker', 'run', '--rm', '-i', '--pull', 'never', '--network', 'none', '--read-only',
                '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges:true', '--user', '65534:65534',
                '--mount', f'type=bind,source={directory},target=/policy,readonly', '--entrypoint', 'php', image,
                '/policy/destination-admission.php']

    def host_supports_candidate(self, manifest, root=Path('/')):
        if manifest['schema_version'] < 3:
            return True
        bridge = root / 'etc/systemd/system/multi-user.target.wants/testbench-cups-sync.path'
        return not (bridge.exists() or (self.instance / 'printer-bridge').exists()) or patched_cups(root)

    def verify_candidate(self, folder, sequence, source_sha):
        LOG.info('Verifying bundle manifest for revision %s', source_sha)
        require(folder.is_dir() and not folder.is_symlink())
        descriptor = os.open(folder / 'manifest.json', os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(descriptor, 'rb') as stream:
            require(stat.S_ISREG(os.fstat(stream.fileno()).st_mode))
            raw = stream.read(MAX_DOCUMENT + 1)
        require(len(raw) <= MAX_DOCUMENT)
        manifest = verify_manifest(raw)
        require(manifest['source_sha'] == source_sha and manifest['sequence'] == sequence)
        require(version_order(manifest['version']) >= version_order(self.state['version']))
        expected = {'manifest.json', 'web.oci'}
        if not self.host_supports_candidate(manifest):
            raise FeedError('host_destination_admission_required')
        if 'images' in manifest:
            expected |= {'observation-agent.oci', 'proxy.oci'}
        entries = list(folder.iterdir())
        require({entry.name for entry in entries} == expected)
        for entry in entries:
            require(not entry.is_symlink() and entry.is_file())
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

    def dump_database(self, path):
        LOG.info('Creating pre-update MariaDB dump')
        temporary = path.with_suffix('.tmp')
        deadline = time.monotonic() + 240
        tail = b''
        total = 0
        process = subprocess.Popen(
            self.compose + [
                'exec', '-T', 'database', 'sh', '-c',
                'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb-dump --single-transaction '
                '--routines --triggers --events --hex-blob --default-character-set=utf8mb4 '
                '--max-allowed-packet=64M --user=root "$MARIADB_DATABASE"',
            ],
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            start_new_session=True,
        )
        try:
            descriptor = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o600)
            with os.fdopen(descriptor, 'wb') as raw_stream:
                os.chmod(temporary, 0o600)
                with gzip.GzipFile(filename='', mode='wb', compresslevel=1, fileobj=raw_stream) as gz_stream:
                    while True:
                        remaining = deadline - time.monotonic()
                        if remaining <= 0:
                            raise TimeoutError('mariadb_dump_timed_out')
                        ready, _, _ = select.select([process.stdout], [], [], min(5.0, remaining))
                        if not ready:
                            continue
                        chunk = process.stdout.read1(65536) if hasattr(process.stdout, 'read1') else process.stdout.read(65536)
                        if not chunk:
                            break
                        total += len(chunk)
                        tail = (tail + chunk)[-256:]
                        gz_stream.write(chunk)
                raw_stream.flush()
                os.fsync(raw_stream.fileno())
            remaining = deadline - time.monotonic()
            require(remaining > 0)
            require(process.wait(timeout=remaining) == 0 and total > 0 and b'-- Dump completed' in tail)
            os.replace(temporary, path)
            directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
            try:
                os.fsync(directory)
            finally:
                os.close(directory)
        except Exception:
            if process.poll() is None:
                try:
                    os.killpg(process.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
                process.wait()
            temporary.unlink(missing_ok=True)
            raise
        verify_gzip_dump(path)

    def restore_database(self, path, timeout=240):
        LOG.info('Verifying and restoring pre-update MariaDB dump')
        verify_gzip_dump(path)
        execute(self.compose + [
            'exec', '-T', 'database', 'sh', '-c',
            'case "$MARIADB_DATABASE" in ""|*[!A-Za-z0-9_]*) exit 2;; esac; '
            'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb --user=root '
            '--execute="DROP DATABASE IF EXISTS \\`$MARIADB_DATABASE\\`; '
            'CREATE DATABASE \\`$MARIADB_DATABASE\\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"',
        ])
        deadline = time.monotonic() + timeout
        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(descriptor, 'rb') as raw_stream, gzip.GzipFile(fileobj=raw_stream, mode='rb') as gz_stream:
            process = subprocess.Popen(
                self.compose + [
                    'exec', '-T', 'database', 'sh', '-c',
                    'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb --max-allowed-packet=64M --user=root "$MARIADB_DATABASE"',
                ],
                stdin=subprocess.PIPE,
                stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL,
                start_new_session=True,
            )
            try:
                fd = process.stdin.fileno()
                os.set_blocking(fd, False)
                while chunk := gz_stream.read(65536):
                    view = memoryview(chunk)
                    offset = 0
                    while offset < len(view):
                        remaining = deadline - time.monotonic()
                        if remaining <= 0:
                            raise TimeoutError('mariadb_restore_timed_out')
                        _, writable, _ = select.select([], [fd], [], min(5.0, remaining))
                        if not writable:
                            continue
                        try:
                            written = os.write(fd, view[offset:])
                        except BlockingIOError:
                            continue
                        except BrokenPipeError as error:
                            raise RuntimeError('mariadb_restore_broken_pipe') from error
                        if written == 0:
                            raise RuntimeError('mariadb_restore_broken_pipe')
                        offset += written
                process.stdin.close()
                remaining = deadline - time.monotonic()
                require(remaining > 0 and process.wait(timeout=remaining) == 0)
            except Exception:
                try:
                    process.stdin.close()
                except OSError:
                    pass
                if process.poll() is None:
                    try:
                        os.killpg(process.pid, signal.SIGKILL)
                    except ProcessLookupError:
                        pass
                    process.wait()
                raise

    def restart(self):
        LOG.info('Starting application services and clearing compiled views')
        document = json.loads((self.instance / 'compose.json').read_bytes())
        execute(self.compose + ['up', '-d', '--wait', '--wait-timeout', '180', *updatable_services(document)])
        # Compiled views persist on the data volume and can be newer than the replacement image.
        execute(self.compose + ['exec', '-T', 'web', 'php', 'artisan', 'view:clear'])

    def finish(self, state, **values):
        # Persist completion before deleting rollback artifacts or releasing maintenance.
        self.record(state='release_pending', completion_state=state, **values)
        dump = self.instance / PRE_UPDATE_DUMP
        try:
            dump.unlink(missing_ok=True)
            dump.with_suffix('.tmp').unlink(missing_ok=True)
        except OSError as error:
            LOG.warning('Could not remove pre-update dump (%s); keeping release_pending for retry', type(error).__name__)
            return
        try:
            self.command('release')
            self.record(state=state)
        except Exception:
            self.record(state='recovery_required', error='maintenance_release_requires_inspection')

    def rollback(self):
        self.record(state='rolling_back')
        try:
            previous = json.loads((self.instance / 'previous-compose.json').read_bytes())
            save(self.instance / 'compose.json', previous)
            dump_name = self.state.get('pre_update_dump')
            if self.state.get('migrations_applied') is True:
                require(isinstance(dump_name, str) and DUMP_NAME.fullmatch(dump_name) is not None)
                dump_path = self.instance / dump_name
                execute(self.compose + ['stop', *updatable_services(previous)])
                self.restore_database(dump_path)
            self.restart()
            self.health(self.state['version'], self.state.get('source_sha'))
            self.finish('rolled_back', error='candidate_activation_failed',
                        failed_manifest=self.state.get('candidate_manifest'),
                        migrations_applied=False, pre_update_dump=None)
        except Exception:
            if self.state.get('state') != 'release_pending':
                self.record(state='recovery_required', error='rollback_failed_maintenance_held')

    def run(self, recover_only=False):
        if not recover_only:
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
        if recover_only:
            return
        if not self.enabled():
            self.record(state='disabled', error=None, available_version=None, available_revision=None)
            return

        self.record(state='checking', error=None, checked_at=int(time.time()))
        try:
            selected = GithubFeed(self.enabled, policy_command=self.feed_policy_command).fetch(
                self.instance.parent / 'updates/incoming', self.state, self.verify_candidate, self.record)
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
        if not self.host_supports_candidate(manifest):
            self.record(state='rejected', error='host_destination_admission_required')
            return
        self.record(available_version=manifest['version'], available_revision=manifest['source_sha'],
                    owner=self.state.get('owner', '01' + uuid.uuid4().hex[:24].upper()),
                    candidate_manifest=manifest['source_sha'])
        failure = 'image_or_schema_verification_failed'
        stopped_for_dump = False
        dump_path = self.instance / PRE_UPDATE_DUMP
        try:
            LOG.info('Checking installed migration files')
            current_migrations = parse_migrations_map(execute(self.compose + ['exec', '-T', 'web', 'php', '-r', MIGRATIONS_MAP_PROBE]))
            LOG.info('Verifying and loading application OCI image')
            web_image = load_image(candidate / 'web.oci', 'sha256:' + manifest['image_sha256'])
            incoming_migrations, incoming_policy = parse_incoming_migrations_probe(
                execute(['docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'php', web_image, '-r', INCOMING_MIGRATIONS_PROBE])
            )
            incoming_digest = migrations_digest(incoming_migrations)
            require(incoming_digest == manifest['migrations_sha256'])
            if any(incoming_migrations.get(name) != sha for name, sha in current_migrations.items()):
                self.record(state='rejected', error='destructive_migration_rejected')
                return
            added_migrations = {name: sha for name, sha in incoming_migrations.items() if name not in current_migrations}
            if not has_reviewed_additive_migrations(added_migrations, incoming_policy):
                self.record(state='rejected', error='unclassified_migration_rejected')
                return
            needs_migration = bool(added_migrations)
            images = {'web': web_image}
            if 'images' in manifest:
                images['observation-agent'] = load_image(candidate / 'observation-agent.oci', 'sha256:' + manifest['images']['observation-agent'])
                images['proxy'] = load_image(candidate / 'proxy.oci', 'sha256:' + manifest['images']['proxy'])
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
            if needs_migration:
                stopped_for_dump = True
                execute(self.compose + ['stop', *stop_application_services(document)])
                self.dump_database(dump_path)
            for role in application_services(document):
                document['services'][role]['image'] = images['web']
                document['services'][role]['pull_policy'] = 'never'
                document['services'][role]['restart'] = 'no'
            if 'images' in manifest:
                for role in ('observation-agent', 'proxy'):
                    if role in document['services']:
                        document['services'][role]['image'] = images[role]
                        document['services'][role]['pull_policy'] = 'never'
                        document['services'][role]['restart'] = 'no'
            if 'database' in document['services']:
                document['services']['database']['restart'] = 'no'
            aborted_disabled = False
            with self.preferences() as preferences:
                if preferences.get('automatic') is not True:
                    aborted_disabled = True
                else:
                    self.record(state='activating', migrations_applied=needs_migration,
                                pre_update_dump=PRE_UPDATE_DUMP if needs_migration else None)
                    save(self.instance / 'compose.json', document)
            if aborted_disabled:
                if stopped_for_dump:
                    self.restart()
                    stopped_for_dump = False
                self.finish('disabled', error=None, migrations_applied=False, pre_update_dump=None)
                return
            if needs_migration:
                LOG.info('Starting web container and running forward database migrations')
                execute(self.compose + ['up', '-d', '--wait', '--wait-timeout', '180', 'web'])
                execute(self.compose + ['exec', '-T', 'web', 'php', 'artisan', 'config:clear'])
                execute(self.compose + ['exec', '-T', 'web', 'php', 'artisan', 'migrate', '--force'])
                execute(self.compose + ['exec', '-T', 'web', 'php', 'artisan', 'view:clear'])
                remaining = [role for role in updatable_services(document) if role != 'web']
                if remaining:
                    execute(self.compose + ['up', '-d', '--wait', '--wait-timeout', '180', *remaining])
            else:
                self.restart()
            self.health(manifest['version'], manifest['source_sha'])
            self.finish('current', version=manifest['version'], sequence=manifest['sequence'],
                        source_sha=manifest['source_sha'], error=None, post_update_pending=manifest['source_sha'],
                        migrations_applied=False, pre_update_dump=None)
            LOG.info('Persisted post-update wizard flag for %s', manifest['source_sha'])
        except Exception as error:
            LOG.warning('Update step failed (%s)', type(error).__name__)
            if self.state['state'] == 'release_pending':
                return
            if self.state['state'] == 'activating':
                self.rollback()
            elif self.state['state'] == 'backing_up':
                if stopped_for_dump:
                    try:
                        self.restart()
                    except Exception:
                        self.record(state='recovery_required', error='maintenance_release_requires_inspection')
                        return
                self.finish('rejected', error=failure, migrations_applied=False, pre_update_dump=None)
            elif self.state['state'] == 'acquiring':
                self.record(error='maintenance_acquisition_requires_reconciliation')
            else:
                self.record(state='rejected', error=failure)


def application_services(document):
    roles = ['web', 'worker', 'scheduler']
    if 'discovery-worker' in document['services']:
        roles.append('discovery-worker')
    return roles


def updatable_services(document):
    roles = application_services(document)
    for role in ('observation-agent', 'proxy'):
        if role in document['services']:
            roles.append(role)
    return roles


def stop_application_services(document):
    roles = ['worker', 'scheduler']
    if 'discovery-worker' in document['services']:
        roles.append('discovery-worker')
    roles.append('web')
    return roles


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--instance', type=Path, default=Path('/var/lib/testbench/instance'))
    parser.add_argument('--health-url', default='http://127.0.0.1/health')
    parser.add_argument('--recover-only', action='store_true')
    args = parser.parse_args()
    logging.Formatter.converter = time.gmtime
    logging.basicConfig(level=logging.INFO, format='%(asctime)sZ %(levelname)s %(message)s', datefmt='%Y-%m-%dT%H:%M:%S')
    with (args.instance / 'updater.lock').open('a') as lock:
        flags = fcntl.LOCK_EX if args.recover_only else (fcntl.LOCK_EX | fcntl.LOCK_NB)
        fcntl.flock(lock, flags)
        Updater(args.instance, args.health_url).run(recover_only=args.recover_only)


if __name__ == '__main__':
    main()
