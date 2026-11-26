import importlib.util
import hashlib
import io
import json
from pathlib import Path
import tarfile
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import MagicMock, patch

spec = importlib.util.spec_from_file_location('feed', Path(__file__).resolve().parents[1] / 'scripts/appliance/feed.py')
feed = importlib.util.module_from_spec(spec)
spec.loader.exec_module(feed)


class GithubUpdateFeedTest(unittest.TestCase):
    def test_redirect_to_a_private_miner_is_rejected_without_contact(self):
        with tempfile.TemporaryDirectory() as temporary:
            client, _, _, _ = self.fixture_client(Path(temporary))
            del client.request
            raw = MagicMock(); raw.getpeername.return_value = ('140.82.112.5', 443)
            context = MagicMock(); context.wrap_socket.return_value = raw
            client.context = context
            connection = MagicMock(); response = connection.getresponse.return_value
            response.status = 302; response.getheader.return_value = 'https://10.0.3.185/'
            with patch.object(feed, 'public_addresses', return_value=['140.82.112.5']) as dns, patch.object(feed.socket, 'create_connection', return_value=raw) as connect, patch.object(feed.http.client, 'HTTPSConnection', return_value=connection):
                with self.assertRaises(ValueError): client.request(feed.API_ROOT + '/releases/tags/development', 1024)
                dns.assert_called_once(); connect.assert_called_once(); connection.request.assert_called_once()
                self.assertIn('Authorization', connection.request.call_args.kwargs['headers'])

    def test_failed_tls_never_sends_a_credential(self):
        with tempfile.TemporaryDirectory() as temporary:
            client, _, _, _ = self.fixture_client(Path(temporary))
            del client.request
            raw = MagicMock(); raw.getpeername.return_value = ('140.82.112.5', 443)
            context = MagicMock(); context.wrap_socket.side_effect = feed.ssl.SSLCertVerificationError('test-only failure')
            client.context = context
            with patch.object(feed, 'public_addresses', return_value=['140.82.112.5']), patch.object(feed.socket, 'create_connection', return_value=raw), patch.object(feed.http.client, 'HTTPSConnection') as connection:
                with self.assertRaises(feed.FeedError): client.request(feed.API_ROOT + '/releases/tags/development', 1024)
                connection.assert_not_called(); raw.close.assert_called_once()

    def fixture_client(self, root, automatic=True):
        token = root / 'token'; token.write_text('disposable-test-only-token'); token.chmod(0o600)
        (root / 'feed.json').write_text(json.dumps({'release_tag': 'development', 'automatic': automatic, 'token_file': str(token)}))
        envelope = b'{"signed":"test envelope"}'
        bundle = io.BytesIO()
        with tarfile.open(fileobj=bundle, mode='w:gz') as archive:
            for name in sorted(feed.PACKAGE_FILES):
                item = tarfile.TarInfo(name); item.size = 2; archive.addfile(item, io.BytesIO(b'{}'))
        payloads = {1: envelope, 2: bundle.getvalue()}
        release = {'draft': False, 'prerelease': True, 'tag_name': 'development', 'assets': [
            {'name': name, 'id': key, 'size': len(payloads[key]), 'digest': 'sha256:' + hashlib.sha256(payloads[key]).hexdigest()}
            for key, name in [(1, 'envelope.json'), (2, 'testbench-update.tar.gz')]]}
        client = feed.GithubFeed(root)
        calls = []
        def request(url, maximum, output=None):
            calls.append(url)
            data = json.dumps(release).encode() if '/tags/' in url else payloads[int(url.rsplit('/', 1)[1])]
            if output is None: return data
            output.write(data); return b''
        client.request = request
        return client, calls, release, payloads

    def test_valid_candidate_is_verified_before_promotion_and_cached(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); client, calls, _, _ = self.fixture_client(root)
            verified = []
            def verify(path):
                self.assertTrue((path / 'envelope.json').is_file()); verified.append(path)
            with patch.object(feed.shutil, 'disk_usage', return_value=SimpleNamespace(free=4 * 1024**3)):
                selected = client.fetch(root / 'incoming', lambda _: {'version': '0.1.0-dev.4', 'sequence': 4}, verify, lambda **_: None)
            self.assertTrue(selected.is_dir()); self.assertEqual(len(verified), 1)
            self.assertFalse(list((root / 'incoming').glob('.download-*')))
            calls.clear()
            self.assertEqual(client.fetch(root / 'incoming', lambda _: {'version': '0.1.0-dev.4', 'sequence': 4}, verify, lambda **_: None), selected)
            self.assertFalse(any(url.endswith('/2') for url in calls))

    def test_signature_failure_or_digest_tamper_never_downloads_the_package(self):
        for tamper in [False, True]:
            with self.subTest(tamper=tamper), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary); client, calls, release, _ = self.fixture_client(root)
                if tamper: release['assets'][0]['digest'] = 'sha256:' + '0' * 64
                def reject(_): raise ValueError('invalid signature')
                with self.assertRaises(ValueError):
                    client.fetch(root / 'incoming', reject, lambda _: self.fail('Package verifier reached'), lambda **_: None)
                self.assertFalse(any(url.endswith('/2') for url in calls))
                self.assertFalse(list((root / 'incoming').iterdir()))

    def test_disabled_or_current_updates_do_not_download_or_install(self):
        for automatic, installed in [(False, None), (True, {'version': '0.1.0-dev.4', 'sequence': 4})]:
            with self.subTest(automatic=automatic), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary); client, calls, _, _ = self.fixture_client(root, automatic)
                states = []
                self.assertIsNone(client.fetch(root / 'incoming', lambda _: {'version': '0.1.0-dev.4', 'sequence': 4}, lambda _: self.fail('Package reached'), lambda **state: states.append(state), installed))
                self.assertFalse(any(url.endswith('/2') for url in calls))
                self.assertEqual(states[-1]['state'], 'current' if installed else 'update_available')

    def test_only_github_https_destinations_are_admitted(self):
        for url in ['http://api.github.com/a', 'https://example.invalid/a', 'https://api.github.com:444/a', 'https://user:secret@api.github.com/a', 'https://api.github.com/a#fragment']:
            with self.assertRaises(ValueError):
                feed.destination(url)
        self.assertEqual(feed.destination(feed.API_ROOT)[0], 'api.github.com')

    def test_mixed_or_private_dns_answers_are_rejected_before_connecting(self):
        with patch.object(feed.socket, 'getaddrinfo', return_value=[(2, 1, 6, '', ('140.82.112.5', 443)), (2, 1, 6, '', ('10.0.3.185', 443))]):
            with self.assertRaises(ValueError):
                feed.public_addresses('api.github.com', 443)

    def test_token_file_must_be_private_and_cannot_be_a_symlink(self):
        with tempfile.TemporaryDirectory() as temporary:
            token = Path(temporary) / 'token'
            token.write_text('disposable-test-only-token')
            token.chmod(0o644)
            with self.assertRaises(ValueError):
                feed.read_token(token)
            token.chmod(0o600)
            self.assertEqual(feed.read_token(token), 'disposable-test-only-token')
            link = token.with_name('link'); link.symlink_to(token)
            with self.assertRaises((ValueError, OSError)):
                feed.read_token(link)

    def test_extract_rejects_links_traversal_and_unexpected_files(self):
        for name, kind in [('../outside', tarfile.REGTYPE), ('web/image-1.oci', tarfile.SYMTYPE), ('private-firmware.bin', tarfile.REGTYPE)]:
            with self.subTest(name=name, kind=kind), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary); archive = root / 'package.tar.gz'
                with tarfile.open(archive, 'w:gz') as output:
                    item = tarfile.TarInfo(name); item.type = kind; item.size = 1 if kind == tarfile.REGTYPE else 0
                    output.addfile(item, io.BytesIO(b'x'))
                with self.assertRaises(ValueError):
                    feed.unpack(archive, root / 'candidate')
                self.assertFalse((root.parent / 'outside').exists())

    def test_extract_requires_every_candidate_file_and_enforces_total_size(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); archive = root / 'package.tar.gz'
            with tarfile.open(archive, 'w:gz') as output:
                for name in sorted(feed.PACKAGE_FILES):
                    item = tarfile.TarInfo(name); item.size = 2
                    output.addfile(item, io.BytesIO(b'{}'))
            feed.unpack(archive, root / 'ok')
            self.assertEqual({str(p.relative_to(root / 'ok')) for p in (root / 'ok').rglob('*') if p.is_file()}, feed.PACKAGE_FILES)
            with patch.object(feed, 'MAX_UNPACKED', 2):
                with self.assertRaises(ValueError):
                    feed.unpack(archive, root / 'too-big')

    def test_asset_selection_requires_unique_pinned_size_and_digest(self):
        asset = {'name': 'envelope.json', 'id': 1, 'size': 2, 'digest': 'sha256:' + 'a' * 64}
        self.assertEqual(feed.asset([asset], 'envelope.json', 100), asset)
        for assets in [[], [asset, asset], [{**asset, 'digest': None}], [{**asset, 'size': 101}]]:
            with self.assertRaises(ValueError):
                feed.asset(assets, 'envelope.json', 100)

    def test_download_failure_does_not_replace_the_saved_candidate(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary); token = root / 'token'; token.write_text('disposable-test-only-token'); token.chmod(0o600)
            (root / 'feed.json').write_text(json.dumps({'release_tag': 'development', 'automatic': True, 'token_file': str(token)}))
            client = feed.GithubFeed(root)
            with patch.object(client, 'request', side_effect=feed.FeedError('feed_unavailable')):
                with self.assertRaises(feed.FeedError):
                    client.fetch(root / 'incoming', lambda _: {}, lambda _: {}, lambda **_: None)
            self.assertFalse((root / 'incoming').exists())


if __name__ == '__main__':
    unittest.main()
