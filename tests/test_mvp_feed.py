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
REVISION = 'a' * 40


def fixture_client(enabled=lambda: True):
    bundle = io.BytesIO()
    with tarfile.open(fileobj=bundle, mode='w:gz') as archive:
        for name in sorted(feed.PACKAGE_FILES):
            item = tarfile.TarInfo(name)
            item.size = 2
            archive.addfile(item, io.BytesIO(b'{}'))
    raw = bundle.getvalue()
    item = {'name': f'testbench-update-4-{REVISION}.tar.gz', 'state': 'uploaded',
            'id': 1, 'size': len(raw), 'digest': 'sha256:' + hashlib.sha256(raw).hexdigest()}
    release = {'draft': False, 'prerelease': True, 'tag_name': 'development', 'assets': [item]}
    client = feed.GithubFeed(enabled)
    calls = []

    def request(url, maximum, output=None):
        calls.append(url)
        if output is None:
            return json.dumps(release).encode()
        output.write(raw)
        return b''

    client.request = request
    return client, calls, release


class GithubUpdateFeedTest(unittest.TestCase):
    def test_only_public_github_asset_redirects_are_admitted_without_authorization(self):
        for location, is_asset in [('https://10.0.3.185/', True),
                                   ('https://release-assets.githubusercontent.com/some/file', False),
                                   ('https://api.github.com/repos/OtherOwner/OtherRepo/releases/assets/1', True)]:
            with self.subTest(location=location, is_asset=is_asset):
                client = feed.GithubFeed(lambda: True)
                raw = MagicMock()
                raw.getpeername.return_value = ('140.82.112.5', 443)
                client.context = MagicMock()
                client.context.wrap_socket.return_value = raw
                url = feed.API_ROOT + '/releases/assets/1' if is_asset else feed.RELEASE_URL
                with patch.object(feed, 'public_addresses', return_value=['140.82.112.5']) as dns, \
                     patch.object(feed, 'admit_destination', side_effect=self.admitted), \
                     patch.object(feed.socket, 'create_connection', return_value=raw) as connect, \
                     patch.object(feed.http.client, 'HTTPSConnection') as connection, \
                     patch.object(feed.http.client, 'HTTPResponse') as incoming:
                    response = incoming.return_value.__enter__.return_value
                    response.status = 302
                    response.headers.get_all.return_value = [location]
                    with self.assertRaises(ValueError):
                        client.request(url, 1024, io.BytesIO() if is_asset else None)
                    dns.assert_called_once()
                    connect.assert_called_once()
                    send = connection.return_value.request
                    send.assert_called_once()
                    self.assertNotIn('Authorization', send.call_args.kwargs['headers'])

    @staticmethod
    def admitted(purpose, host, port, addresses, deadline, command, peer=None):
        return deadline, feed.MAX_PACKAGE

    def test_signed_asset_redirect_gets_fresh_admission_and_keeps_the_original_deadline(self):
        client = feed.GithubFeed(lambda: True)
        first, second = MagicMock(), MagicMock()
        first.getpeername.return_value = ('140.82.112.5', 443)
        second.getpeername.return_value = ('185.199.108.133', 443)
        client.context = MagicMock()
        client.context.wrap_socket.side_effect = [first, second]
        output = io.BytesIO()
        with patch.object(feed, 'public_addresses', side_effect=[['140.82.112.5'], ['185.199.108.133']]), \
             patch.object(feed, 'admit_destination', side_effect=self.admitted) as admit, \
             patch.object(feed.socket, 'create_connection', side_effect=[first, second]) as connect, \
             patch.object(feed.http.client, 'HTTPSConnection') as http, \
             patch.object(feed.http.client, 'HTTPResponse') as incoming:
            redirect, asset = MagicMock(), MagicMock()
            incoming.side_effect = [redirect, asset]
            redirect.__enter__.return_value = redirect
            asset.__enter__.return_value = asset
            redirect.status = 302
            redirect.headers.get_all.return_value = ['https://release-assets.githubusercontent.com/bundle?sig=test-only']
            asset.status = 200
            asset.getheader.return_value = 'identity'
            asset.read1.side_effect = [b'bundle', b'']
            client.request(feed.API_ROOT + '/releases/assets/1', feed.MAX_PACKAGE, output)
        self.assertEqual(output.getvalue(), b'bundle')
        self.assertEqual([call.args[0] for call in connect.call_args_list], [('140.82.112.5', 443), ('185.199.108.133', 443)])
        self.assertEqual([call.args[1] for call in admit.call_args_list], ['api.github.com'] * 2 + ['release-assets.githubusercontent.com'] * 2)
        self.assertEqual({call.args[4] for call in admit.call_args_list}, {client.deadline})
        self.assertEqual(http.return_value.request.call_args.args, ('GET', '/bundle?sig=test-only'))
        self.assertNotIn('Authorization', http.return_value.request.call_args.kwargs['headers'])

    def test_changed_address_and_rejected_snapshot_never_send(self):
        for policy_rejects in (True, False):
            client = feed.GithubFeed(lambda: True)
            raw = MagicMock()
            raw.getpeername.return_value = ('140.82.112.6', 443)
            with patch.object(feed, 'public_addresses', return_value=['140.82.112.5']), \
                 patch.object(feed, 'admit_destination', side_effect=feed.FeedError('feed_destination_denied') if policy_rejects else self.admitted), \
                 patch.object(feed.socket, 'create_connection', return_value=raw) as connect, \
                 patch.object(feed.http.client, 'HTTPSConnection') as http:
                with self.assertRaisesRegex(feed.FeedError, 'feed_destination_denied'):
                    client.request(feed.RELEASE_URL, 1024)
                if policy_rejects:
                    connect.assert_not_called()
                else:
                    raw.close.assert_called_once()
                http.assert_not_called()

    def test_untrusted_tls_never_sends_an_http_request(self):
        client = feed.GithubFeed(lambda: True)
        raw = MagicMock()
        raw.getpeername.return_value = ('140.82.112.5', 443)
        context = MagicMock()
        context.wrap_socket.side_effect = feed.ssl.SSLCertVerificationError('test-only failure')
        client.context = context
        with patch.object(feed, 'public_addresses', return_value=['140.82.112.5']), \
             patch.object(feed, 'admit_destination', side_effect=self.admitted), \
             patch.object(feed.socket, 'create_connection', return_value=raw), \
             patch.object(feed.http.client, 'HTTPSConnection') as connection:
            with self.assertRaises(feed.FeedError):
                client.request(feed.RELEASE_URL, 1024)
            connection.assert_not_called()
            raw.close.assert_called_once()

    def test_valid_candidate_is_verified_before_promotion_and_cached_by_digest(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            client, calls, _ = fixture_client()
            verified = []

            def verify(path, sequence, revision):
                self.assertTrue((path / 'manifest.json').is_file())
                self.assertEqual((sequence, revision), (4, REVISION))
                verified.append(path)
                return 'manifest'

            with patch.object(feed.shutil, 'disk_usage', return_value=SimpleNamespace(free=0)):
                with self.assertRaisesRegex(feed.FeedError, '^insufficient_update_disk_space$'):
                    client.fetch(root, {}, verify, lambda **_: None)
            self.assertEqual(calls, [feed.RELEASE_URL])
            self.assertEqual(verified, [])

            with patch.object(feed.shutil, 'disk_usage', return_value=SimpleNamespace(free=4 * 1024**3)):
                selected, manifest = client.fetch(root, {}, verify, lambda **_: None)
            self.assertTrue(selected.is_dir())
            self.assertEqual(manifest, 'manifest')
            self.assertEqual(len(verified), 1)
            self.assertFalse(list(root.glob('.download-*')))
            calls.clear()
            with patch.object(feed.shutil, 'disk_usage', return_value=SimpleNamespace(free=0)):
                self.assertEqual(client.fetch(root, {}, verify, lambda **_: None), (selected, manifest))
            self.assertEqual(calls, [feed.RELEASE_URL])

    def test_digest_tamper_never_extracts_or_promotes_candidate(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            client, calls, release = fixture_client()
            release['assets'][0]['digest'] = 'sha256:' + '0' * 64
            with patch.object(feed.shutil, 'disk_usage', return_value=SimpleNamespace(free=4 * 1024**3)):
                with self.assertRaisesRegex(ValueError, '^invalid_update_feed$'), patch.object(feed, 'unpack') as extract:
                    client.fetch(root, {}, lambda *_: self.fail('Candidate verification reached'), lambda **_: None)
            self.assertEqual(calls, [feed.RELEASE_URL, feed.API_ROOT + '/releases/assets/1'])
            extract.assert_not_called()
            self.assertFalse(list(root.iterdir()))

    def test_disabled_current_older_or_rolled_back_updates_do_not_download(self):
        for impl, installed, expected in [
            (False, {}, 'automatic_updates_disabled'),
            (True, {'source_sha': REVISION, 'version': '0.1.0-dev.6', 'sequence': 4}, 'current'),
            (True, {'source_sha': 'b' * 40, 'sequence': 4}, 'older_update_ignored'),
            (True, {'failed_manifest': REVISION}, 'rolled_back'),
        ]:
            with self.subTest(expected=expected), tempfile.TemporaryDirectory() as temporary:
                client, calls, _ = fixture_client(lambda: impl)
                states = []
                args = (Path(temporary), installed, lambda *_: self.fail('Package reached'), lambda **state: states.append(state))
                if expected in ('current', 'rolled_back'):
                    self.assertIsNone(client.fetch(*args))
                    self.assertEqual(states[-1]['state'], expected)
                else:
                    with self.assertRaisesRegex(feed.FeedError, expected):
                        client.fetch(*args)
                self.assertEqual(calls, [feed.RELEASE_URL] if impl else [])

    def test_disabling_during_download_stops_at_the_next_read(self):
        enabled = True
        client = feed.GithubFeed(lambda: enabled)
        raw = MagicMock()
        raw.getpeername.return_value = ('140.82.112.5', 443)
        client.context = MagicMock()
        client.context.wrap_socket.return_value = raw
        def read(_):
            nonlocal enabled
            enabled = False
            return b'partial'

        with patch.object(feed, 'public_addresses', return_value=['140.82.112.5']), \
             patch.object(feed, 'admit_destination', side_effect=self.admitted), \
             patch.object(feed.socket, 'create_connection', return_value=raw), \
             patch.object(feed.http.client, 'HTTPSConnection') as connection, \
             patch.object(feed.http.client, 'HTTPResponse') as incoming:
            response = incoming.return_value.__enter__.return_value
            response.status = 200
            response.getheader.return_value = 'identity'
            response.read1.side_effect = read
            with self.assertRaisesRegex(feed.FeedError, 'automatic_updates_disabled'):
                client.request(feed.API_ROOT + '/releases/assets/1', 1024, io.BytesIO())
            response.read1.assert_called_once()
            connection.return_value.close.assert_called_once()

    def test_only_github_https_destinations_are_admitted(self):
        for url in ['http://api.github.com/a', 'https://example.invalid/a', 'https://api.github.com:444/a',
                    'https://user:secret@api.github.com/a', 'https://api.github.com/a#fragment']:
            with self.assertRaises(ValueError):
                feed.destination(url)
        self.assertEqual(feed.destination(feed.API_ROOT)[0], 'api.github.com')

    def test_mixed_or_private_dns_answers_are_rejected_before_connecting(self):
        with patch.object(feed.subprocess, 'check_output', return_value=b'["140.82.112.5", "10.0.3.185"]'):
            with self.assertRaises(ValueError):
                feed.public_addresses('api.github.com', 443, 20)

    def test_extract_rejects_links_traversal_and_unexpected_files(self):
        for name, kind in [('../outside', tarfile.REGTYPE), ('web.oci', tarfile.SYMTYPE), ('private-firmware.bin', tarfile.REGTYPE)]:
            with self.subTest(name=name, kind=kind), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary)
                archive = root / 'package.tar.gz'
                with tarfile.open(archive, 'w:gz') as output:
                    item = tarfile.TarInfo(name)
                    item.type = kind
                    item.size = 1 if kind == tarfile.REGTYPE else 0
                    output.addfile(item, io.BytesIO(b'x'))
                with self.assertRaises(ValueError):
                    feed.unpack(archive, root / 'candidate')

    def test_extract_requires_every_candidate_file_and_enforces_total_size(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            for idx, expected_files in enumerate((feed.PACKAGE_FILES, feed.ALLOWED_PACKAGE_FILES)):
                archive = root / f'package-{idx}.tar.gz'
                with tarfile.open(archive, 'w:gz') as output:
                    for name in sorted(expected_files):
                        item = tarfile.TarInfo(name)
                        item.size = 2
                        output.addfile(item, io.BytesIO(b'{}'))
                ok_dir = root / f'ok-{idx}'
                feed.unpack(archive, ok_dir)
                self.assertEqual({p.name for p in ok_dir.iterdir()}, expected_files)
                with patch.object(feed, 'MAX_UNPACKED', 2), self.assertRaises(ValueError):
                    feed.unpack(archive, root / f'too-big-{idx}')
            for pidx, partial in enumerate((
                {'manifest.json', 'web.oci', 'proxy.oci'},
                {'manifest.json', 'web.oci', 'observation-agent.oci'},
            )):
                archive = root / f'partial-{pidx}.tar.gz'
                with tarfile.open(archive, 'w:gz') as output:
                    for name in sorted(partial):
                        item = tarfile.TarInfo(name)
                        item.size = 2
                        output.addfile(item, io.BytesIO(b'{}'))
                with self.assertRaises(ValueError):
                    feed.unpack(archive, root / f'partial-{pidx}')

    def test_asset_selection_requires_unique_uploaded_identity_and_sha256(self):
        _, _, release = fixture_client()
        item = release['assets'][0]
        previous = {**item, 'id': 2, 'name': f'testbench-update-3-{"b" * 40}.tar.gz'}
        self.assertEqual(feed.latest_asset([previous, item]), (4, REVISION, item))
        for assets in [[], [item, item], [{**item, 'digest': None}], [{**item, 'size': feed.MAX_PACKAGE + 1}],
                       [{**item, 'state': 'starter'}]]:
            with self.assertRaises(ValueError):
                feed.latest_asset(assets)
