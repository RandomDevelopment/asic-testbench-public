"""Read anonymous development update assets from the project's GitHub release."""
import hashlib
import http.client
import io
import ipaddress
import json
import logging
import os
from pathlib import Path
import re
import shutil
import socket
import ssl
import subprocess
import sys
import tarfile
import tempfile
import time
from urllib.parse import urlsplit

API_ROOT = 'https://api.github.com/repos/RandomDevelopment/asic-testbench-public'
RELEASE_URL = API_ROOT + '/releases/tags/development'
ASSET_NAME = re.compile(r'testbench-update-([1-9][0-9]{0,14})-([0-9a-f]{40})\.tar\.gz')
LOG = logging.getLogger(__name__)
DOWNLOAD_HOSTS = {'api.github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'}
MAX_DOCUMENT = 1024 * 1024
MAX_PACKAGE = 1024 * 1024 * 1024
MAX_UNPACKED = 2 * MAX_PACKAGE
PACKAGE_FILES = {'manifest.json', 'web.oci'}
OPTIONAL_PACKAGE_FILES = {'observation-agent.oci', 'proxy.oci'}
ALLOWED_PACKAGE_FILES = PACKAGE_FILES | OPTIONAL_PACKAGE_FILES

def require(condition):
    if not condition:
        raise ValueError('invalid_update_feed')


class FeedError(ValueError):
    pass


def destination(url):
    require(isinstance(url, str) and 0 < len(url) <= 8192 and re.fullmatch(r'[!-~]+', url) is not None and '\\' not in url)
    parsed = urlsplit(url)
    api = urlsplit(API_ROOT)
    require(parsed.scheme == 'https' and parsed.hostname in DOWNLOAD_HOSTS
            and parsed.username is None and parsed.password is None and not parsed.fragment
            and parsed.netloc in (parsed.hostname, parsed.hostname + ':443'))
    if parsed.hostname == api.hostname:
        require(parsed.path == api.path or parsed.path.startswith(api.path + '/'))
    return parsed.hostname, parsed.port or 443, parsed.path + ('?' + parsed.query if parsed.query else '')


def public_addresses(host, port, timeout):
    addresses = json.loads(subprocess.check_output([
        sys.executable, '-I', '-c',
        'import json,socket,sys; print(json.dumps(sorted({row[4][0] for row in '
        'socket.getaddrinfo(sys.argv[1], int(sys.argv[2]), type=socket.SOCK_STREAM)})))', host, str(port),
    ], stderr=subprocess.DEVNULL, timeout=timeout))
    require(0 < len(addresses) <= 16 and all(ipaddress.ip_address(value).is_global for value in addresses))
    return addresses


def admit_destination(purpose, host, port, addresses, deadline, command, peer=None):
    data = {'purpose': purpose, 'uri': f'https://{host}:{port}/', 'addresses': addresses,
            'deadline_ms': int(deadline * 1000), 'peer': peer}
    budget = deadline - time.monotonic()
    require(budget > 0)
    try:
        raw = subprocess.check_output(command, input=json.dumps(data).encode(), stderr=subprocess.DEVNULL, timeout=budget)
        admission = json.loads(raw)
        require(type(admission['deadline_ms']) is int and type(admission['max_response_bytes']) is int)
        require(0 < admission['deadline_ms'] <= data['deadline_ms'] and 0 < admission['max_response_bytes'] <= MAX_PACKAGE + 131072)
        return admission['deadline_ms'] / 1000, admission['max_response_bytes']
    except (OSError, subprocess.SubprocessError, ValueError, TypeError, KeyError):
        raise FeedError('feed_destination_denied') from None


class BoundedResponseReader(io.RawIOBase):
    def __init__(self, sock, maximum, remaining):
        self.sock = sock
        self.maximum = maximum
        self.remaining = remaining

    def readable(self):
        return True

    def readinto(self, buffer):
        self.sock.settimeout(self.remaining())
        received = self.sock.recv_into(buffer, min(len(buffer), self.maximum + 1))
        self.remaining()
        self.maximum -= received
        require(self.maximum >= 0)
        return received


    def makefile(self, mode):
        return io.BufferedReader(self)


def latest_asset(assets):
    require(isinstance(assets, list) and len(assets) <= 64)
    candidates = []
    for item in assets:
        require(isinstance(item, dict) and isinstance(item.get('name'), str))
        match = ASSET_NAME.fullmatch(item['name'])
        if match and item.get('state') == 'uploaded':
            candidates.append((int(match[1]), match[2], item))
    if not candidates:
        raise FeedError('update_bundle_missing')
    sequence, source_sha, item = max(candidates, key=lambda candidate: candidate[0])
    require(sum(candidate[0] == sequence for candidate in candidates) == 1)
    require(type(item.get('id')) is int and item['id'] > 0
            and type(item.get('size')) is int and 0 < item['size'] <= MAX_PACKAGE
            and isinstance(item.get('digest'), str) and re.fullmatch(r'sha256:[0-9a-f]{64}', item['digest']))
    return sequence, source_sha, item


def unpack(archive, directory):
    directory.mkdir(mode=0o700)
    seen = set()
    total = 0
    with tarfile.open(archive, 'r:gz') as source:
        for member in source:
            require(member.name in ALLOWED_PACKAGE_FILES and member.name not in seen and member.isfile())
            if member.name == 'manifest.json':
                require(0 < member.size <= MAX_DOCUMENT)
            total += member.size
            require(0 <= member.size <= MAX_UNPACKED and total <= MAX_UNPACKED)
            seen.add(member.name)
            path = directory / member.name
            path.parent.mkdir(mode=0o700, exist_ok=True)
            with source.extractfile(member) as incoming, path.open('xb') as output:
                shutil.copyfileobj(incoming, output, 1024 * 1024)
            path.chmod(0o600)
    require(seen in (PACKAGE_FILES, ALLOWED_PACKAGE_FILES))


class GithubFeed:
    def __init__(self, enabled, context=None, policy_command=None):
        self.enabled = enabled
        self.policy_command = policy_command or ['php', str(Path(__file__).with_name('destination-admission.php'))]
        self.context = context or ssl.create_default_context()
        require(self.context.verify_mode == ssl.CERT_REQUIRED and self.context.check_hostname)
        self.deadline = time.monotonic() + 300

    def checkpoint(self):
        if not self.enabled():
            raise FeedError('automatic_updates_disabled')
        if time.monotonic() >= self.deadline:
            raise FeedError('feed_deadline_exceeded')

    def request(self, url, maximum, output=None):
        is_asset = output is not None
        purpose = 'artifact_acquisition' if is_asset else 'update_metadata'
        deadline = min(self.deadline, time.monotonic() + (300 if is_asset else 30))
        require(type(maximum) is int and 0 < maximum <= (MAX_PACKAGE if is_asset else MAX_DOCUMENT))
        policy_command = self.policy_command() if callable(self.policy_command) else self.policy_command

        def remaining():
            self.checkpoint()
            budget = deadline - time.monotonic()
            if budget <= 0:
                raise FeedError('feed_deadline_exceeded')
            return min(budget, 20)

        for hop in range(4):
            host, port, path = destination(url)
            if hop == 0:
                require(re.fullmatch(re.escape(API_ROOT) + r'/releases/assets/[1-9][0-9]*', url) if is_asset else url == RELEASE_URL)
            else:
                require(is_asset and host != urlsplit(API_ROOT).hostname)
            try:
                addresses = public_addresses(host, port, remaining())
            except (OSError, subprocess.SubprocessError, ValueError):
                raise FeedError('feed_destination_denied') from None
            deadline, wire_limit = admit_destination(purpose, host, port, addresses, deadline, policy_command)
            address = min(addresses, key=lambda item: ':' in item)
            try:
                raw = socket.create_connection((address, port), timeout=remaining())
                try:
                    peer = raw.getpeername()
                    if tuple(peer[:2]) != (address, port):
                        raise FeedError('feed_destination_denied')
                    admit_destination(purpose, host, port, addresses, deadline, policy_command, list(peer[:2]))
                    raw.settimeout(remaining())
                    secured = self.context.wrap_socket(raw, server_hostname=host)
                except Exception:
                    raw.close()
                    raise
            except OSError:
                raise FeedError('feed_unavailable') from None
            connection = http.client.HTTPSConnection(host, port, timeout=remaining(), context=self.context)
            connection.sock = secured
            try:
                secured.settimeout(remaining())
                connection.request('GET', path, headers={
                    'User-Agent': 'asic-testbench-updater',
                    'Accept': 'application/octet-stream' if is_asset else 'application/vnd.github+json',
                    'Accept-Encoding': 'identity', 'Connection': 'close', 'X-GitHub-Api-Version': '2022-11-28',
                })
                reader = BoundedResponseReader(secured, min(wire_limit, maximum + 131072), remaining)
                with http.client.HTTPResponse(reader) as response:
                    response.begin()
                    if response.status in (301, 302, 303, 307, 308):
                        require(is_asset)
                        locations = response.headers.get_all('Location', [])
                        require(len(locations) == 1)
                        url = locations[0]
                        continue
                    if response.status == 404:
                        raise FeedError('feed_not_published')
                    if response.status == 429 or (response.status == 403 and response.getheader('X-RateLimit-Remaining') == '0'):
                        raise FeedError('feed_rate_limited')
                    if response.status in (401, 403):
                        raise FeedError('feed_access_denied')
                    if response.status != 200 or response.getheader('Content-Encoding', 'identity').lower() != 'identity':
                        raise FeedError('feed_unavailable')
                    chunks = []
                    received = 0
                    while True:
                        remaining()
                        block = response.read1(min(65536, maximum - received + 1))
                        if not block:
                            break
                        received += len(block)
                        require(received <= maximum)
                        if output is None:
                            chunks.append(block)
                        else:
                            output.write(block)
                    return b''.join(chunks)
            except (OSError, http.client.HTTPException):
                raise FeedError('feed_unavailable') from None
            finally:
                connection.close()
        raise FeedError('feed_redirect_limit')

    def download(self, item, path):
        with path.open('xb') as output:
            path.chmod(0o600)
            self.request(API_ROOT + '/releases/assets/' + str(item['id']), item['size'], output)
        self.checkpoint()
        LOG.info('Verifying bundle size and GitHub SHA-256 digest')
        require(path.stat().st_size == item['size'])
        with path.open('rb') as stream:
            require('sha256:' + hashlib.file_digest(stream, 'sha256').hexdigest() == item['digest'])

    def fetch(self, incoming, installed, verify, record):
        self.checkpoint()
        release = json.loads(self.request(RELEASE_URL, MAX_DOCUMENT))
        require(release.get('draft') is False and release.get('prerelease') is True
                and release.get('tag_name') == 'development')
        sequence, source_sha, bundle = latest_asset(release.get('assets'))
        if source_sha == installed.get('source_sha'):
            record(state='current', available_version=installed['version'], available_revision=source_sha)
            return None
        if sequence <= installed.get('sequence', 0):
            raise FeedError('older_update_ignored')
        if source_sha == installed.get('failed_manifest'):
            record(state='rolled_back', error='candidate_activation_failed')
            return None
        incoming.mkdir(mode=0o700, parents=True, exist_ok=True)
        require(not incoming.is_symlink())
        # The updater lock excludes another downloader. Remove only our abandoned staging folders.
        for path in incoming.glob('.download-*'):
            if path.is_dir() and not path.is_symlink():
                shutil.rmtree(path)
        cache = incoming / bundle['digest'].removeprefix('sha256:')
        if cache.exists():
            LOG.info('Rechecking cached bundle for revision %s', source_sha)
            require(cache.is_dir() and not cache.is_symlink())
            return cache, verify(cache, sequence, source_sha)
        if shutil.disk_usage(incoming).free < MAX_UNPACKED + bundle['size'] + 128 * 1024 * 1024:
            raise FeedError('insufficient_update_disk_space')
        with tempfile.TemporaryDirectory(prefix='.download-', dir=incoming) as temporary:
            self.checkpoint()
            LOG.info('Downloading revision %s (%d bytes)', source_sha, bundle['size'])
            record(state='downloading')
            root = Path(temporary)
            self.download(bundle, root / 'package.tar.gz')
            candidate = root / 'candidate'
            unpack(root / 'package.tar.gz', candidate)
            self.checkpoint()
            manifest = verify(candidate, sequence, source_sha)
            os.replace(candidate, cache)
            for old in sorted((p for p in incoming.iterdir() if re.fullmatch(r'[0-9a-f]{64}', p.name) and p.is_dir() and not p.is_symlink()), key=lambda p: p.stat().st_mtime, reverse=True)[3:]:
                if old != cache:
                    shutil.rmtree(old)
            return cache, manifest
