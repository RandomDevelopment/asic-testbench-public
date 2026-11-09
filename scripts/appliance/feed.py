"""Read the private repository's signed development feed. Never publishes releases."""
import hashlib
import http.client
import ipaddress
import json
import os
from pathlib import Path
import re
import shutil
import socket
import ssl
import stat
import tarfile
import tempfile
import time
from urllib.parse import quote, urlsplit

API_ROOT = 'https://api.github.com/repos/RandomDevelopment/asic-testbench'
DOWNLOAD_HOSTS = {'api.github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com'}
MAX_DOCUMENT = 1024 * 1024
MAX_PACKAGE = 1024 * 1024 * 1024
MAX_UNPACKED = 2 * MAX_PACKAGE
PACKAGE_FILES = {'image-envelope.json'} | {
    role + '/' + name for role in ('web', 'proxy', 'miner-agent', 'database')
    for name in ('image-1.oci', 'sbom.spdx.json', 'scan.json', 'provenance.json')
}


def require(condition):
    if not condition:
        raise ValueError('invalid_update_feed')


class FeedError(ValueError):
    pass


def destination(url):
    parsed = urlsplit(url)
    api = urlsplit(API_ROOT)
    require(parsed.scheme == 'https' and parsed.hostname in DOWNLOAD_HOSTS
            and parsed.username is None and parsed.password is None and not parsed.fragment
            and (parsed.port or 443) == (api.port or 443))
    if parsed.hostname == api.hostname:
        require(parsed.path == api.path or parsed.path.startswith(api.path + '/'))
    return parsed.hostname, parsed.port or 443, parsed.path + ('?' + parsed.query if parsed.query else '')


def public_addresses(host, port):
    addresses = sorted({item[4][0] for item in socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)})
    require(addresses and all(ipaddress.ip_address(value).is_global for value in addresses))
    return addresses


def read_token(path):
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW), 'rb') as stream:
        metadata = os.fstat(stream.fileno())
        require(stat.S_ISREG(metadata.st_mode) and metadata.st_uid == os.geteuid()
                and metadata.st_mode & 0o077 == 0 and metadata.st_size <= 4096)
        value = stream.read(4097).decode('ascii').strip()
    require(re.fullmatch(r'[A-Za-z0-9_.-]{20,4096}', value) is not None)
    return value


def asset(assets, name, maximum):
    require(isinstance(assets, list) and len(assets) <= 64)
    matches = [item for item in assets if isinstance(item, dict) and item.get('name') == name]
    require(len(matches) == 1)
    item = matches[0]
    require(type(item.get('id')) is int and item['id'] > 0
            and type(item.get('size')) is int and 0 < item['size'] <= maximum
            and isinstance(item.get('digest'), str) and re.fullmatch(r'sha256:[0-9a-f]{64}', item['digest']))
    return item


def unpack(archive, directory):
    directory.mkdir(mode=0o700)
    seen = set()
    total = 0
    with tarfile.open(archive, 'r:gz') as source:
        for member in source:
            require(member.name in PACKAGE_FILES and member.name not in seen and member.isfile())
            total += member.size
            require(0 <= member.size <= MAX_UNPACKED and total <= MAX_UNPACKED)
            seen.add(member.name)
            path = directory / member.name
            path.parent.mkdir(mode=0o700, exist_ok=True)
            with source.extractfile(member) as incoming, path.open('xb') as output:
                shutil.copyfileobj(incoming, output, 1024 * 1024)
            path.chmod(0o600)
    require(seen == PACKAGE_FILES)


class GithubFeed:
    def __init__(self, trust, context=None):
        config = json.loads((trust / 'feed.json').read_bytes())
        require(set(config) == {'release_tag', 'automatic', 'token_file'}
                and config['release_tag'] == 'development' and type(config['automatic']) is bool)
        self.automatic = config['automatic']
        self.tag = config['release_tag']
        self.token = read_token(Path(config['token_file']))
        self.context = context or ssl.create_default_context()
        require(self.context.verify_mode == ssl.CERT_REQUIRED and self.context.check_hostname)
        self.deadline = time.monotonic() + 300

    def request(self, url, maximum, output=None):
        for _ in range(4):
            require(time.monotonic() < self.deadline)
            host, port, path = destination(url)
            addresses = public_addresses(host, port)
            connection = None
            for address in addresses:
                try:
                    raw = socket.create_connection((address, port), timeout=20)
                    try:
                        require(raw.getpeername()[0] == address)
                        secured = self.context.wrap_socket(raw, server_hostname=host)
                    except Exception:
                        raw.close()
                        raise
                    connection = http.client.HTTPSConnection(host, port, timeout=20, context=self.context)
                    connection.sock = secured
                    break
                except OSError:
                    continue
            if connection is None:
                raise FeedError('feed_unavailable')
            try:
                headers = {'User-Agent': 'asic-testbench-updater', 'Accept': 'application/octet-stream' if '/releases/assets/' in url else 'application/vnd.github+json', 'X-GitHub-Api-Version': '2022-11-28'}
                if host == urlsplit(API_ROOT).hostname:
                    headers['Authorization'] = 'Bearer ' + self.token
                connection.request('GET', path, headers=headers)
                response = connection.getresponse()
                if response.status in (301, 302, 303, 307, 308):
                    url = response.getheader('Location', '')
                    require(len(url) <= 8192)
                    continue
                if response.status == 404:
                    raise FeedError('feed_not_published')
                if response.status in (401, 403):
                    raise FeedError('feed_access_denied')
                if response.status != 200:
                    raise FeedError('feed_unavailable')
                chunks = []
                received = 0
                while True:
                    require(time.monotonic() < self.deadline)
                    block = response.read(min(65536, maximum - received + 1))
                    if not block:
                        break
                    received += len(block)
                    require(received <= maximum)
                    if output is None:
                        chunks.append(block)
                    else:
                        output.write(block)
                return b''.join(chunks)
            finally:
                connection.close()
        raise FeedError('feed_redirect_limit')

    def download(self, item, path):
        with path.open('xb') as output:
            path.chmod(0o600)
            self.request(API_ROOT + '/releases/assets/' + str(item['id']), item['size'], output)
        require(path.stat().st_size == item['size'])
        with path.open('rb') as stream:
            require('sha256:' + hashlib.file_digest(stream, 'sha256').hexdigest() == item['digest'])

    def fetch(self, incoming, verify_manifest, verify_package, record, installed=None):
        release = json.loads(self.request(API_ROOT + '/releases/tags/' + quote(self.tag), MAX_DOCUMENT))
        require(release.get('draft') is False and release.get('prerelease') is True and release.get('tag_name') == self.tag)
        envelope = asset(release.get('assets'), 'envelope.json', MAX_DOCUMENT)
        bundle = asset(release.get('assets'), 'testbench-update.tar.gz', MAX_PACKAGE)
        incoming.mkdir(mode=0o700, parents=True, exist_ok=True)
        require(not incoming.is_symlink())
        # The updater lock excludes another downloader. Remove only our abandoned staging folders.
        for path in incoming.glob('.download-*'):
            if path.is_dir() and not path.is_symlink():
                shutil.rmtree(path)
        with tempfile.TemporaryDirectory(prefix='.download-', dir=incoming) as temporary:
            root = Path(temporary)
            self.download(envelope, root / 'envelope.json')
            document = (root / 'envelope.json').read_bytes()
            manifest = verify_manifest(document)
            record(available_version=manifest['version'], automatic=self.automatic, channel='development', error=None)
            if installed is not None and manifest['sequence'] == installed.get('sequence', 0):
                require(manifest['version'] == installed['version'])
                record(state='current')
                return None
            if not self.automatic:
                record(state='update_available')
                return None
            cache = incoming / hashlib.sha256(document).hexdigest()
            if cache.exists():
                require(not cache.is_symlink())
                verify_package(cache)
                return cache
            if shutil.disk_usage(incoming).free < MAX_UNPACKED + bundle['size'] + 128 * 1024 * 1024:
                raise FeedError('insufficient_update_disk_space')
            record(state='downloading')
            self.download(bundle, root / 'package.tar.gz')
            candidate = root / 'candidate'
            unpack(root / 'package.tar.gz', candidate)
            shutil.copyfile(root / 'envelope.json', candidate / 'envelope.json')
            verify_package(candidate)
            os.replace(candidate, cache)
            for old in sorted((p for p in incoming.iterdir() if re.fullmatch(r'[0-9a-f]{64}', p.name) and p.is_dir() and not p.is_symlink()), key=lambda p: p.stat().st_mtime, reverse=True)[3:]:
                if old != cache:
                    shutil.rmtree(old)
            return cache
