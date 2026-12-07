import importlib.util
import json
from pathlib import Path
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch
from urllib.parse import quote

scripts = Path(__file__).resolve().parents[1] / 'scripts/appliance'
spec = importlib.util.spec_from_file_location('feed', scripts / 'feed.py')
feed = importlib.util.module_from_spec(spec)
spec.loader.exec_module(feed)
spec = importlib.util.spec_from_file_location('debug_logs', scripts / 'debug-logs.py')
debug_logs = importlib.util.module_from_spec(spec)
with patch.dict(sys.modules, {'feed': feed}):
    spec.loader.exec_module(debug_logs)


class DebugLogsTest(unittest.TestCase):
    def test_archive_covers_fixed_sources_and_excludes_credentials(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            destination = root / debug_logs.ARCHIVE
            app_key = 'base64:Fixture+Application/Key='
            escaped_key = app_key[7:].replace('/', r'\/')
            db_password = 'synthetic database password'
            feed_token = 'synthetic-unprefixed-feed-token'
            (root / 'instance.env').write_text(f'APP_KEY={app_key}\nDB_PASSWORD="{db_password}"')
            token_file = root / 'github-read-token'
            token_file.write_text(feed_token)
            token_file.chmod(0o600)
            (root / 'feed.json').write_text(json.dumps({'token_file': str(token_file)}))
            (root / 'update-status.json').write_text(json.dumps({
                'version': '0.1.0-dev.6', 'state': 'download_failed',
                'error': f'Download failed for {feed_token}', 'owner': 'maintenance-owner-fixture',
            }))
            bench_dir = root / 'bench-config'
            bench_dir.mkdir()
            vnish_pw = 'vn7#p!x'
            stock_pw = 'st0ck#p!x'
            fw_auth_pw = 'br4iins#p!x'
            fw_auth_tok = 'lux0s-t0k!x'
            pool_secret = 'p00l!x9'
            (bench_dir / 'config.json').write_text(json.dumps({
                'password': vnish_pw,
                'stock_password': stock_pw,
                'firmware_auth': {
                    'Braiins': {'username': 'root', 'password': fw_auth_pw},
                    'LuxOS': {'token': fw_auth_tok},
                },
                'pool_secrets': {'pool:primary': pool_secret},
                'bench_network': '192.0.2.0/28',
            }))
            build = root / 'build.json'
            build.write_text(json.dumps({'version': '0.1.0-dev.6', 'source_sha': 'a' * 40}))
            previous_id = 'b' * 32
            image_id = 'sha256:' + 'c' * 64
            roles = ('web', 'worker', 'scheduler', 'database', 'proxy', 'observation-agent')

            def capture(command, limit, **kwargs):
                if 'config' in command:
                    self.assertIn(str(root / 'instance.env'), command)
                    return json.dumps({'services': {
                        'web': {
                            'image': image_id,
                            'environment': {'APP_KEY': app_key, 'DB_PASSWORD': db_password},
                        },
                        'observation-agent': {
                            'environment': {
                                'BITMAIN_BENCH_PASSWORD': 'bm6#pw',
                                'ASIC_RS_AUTH_JSON': json.dumps({'WhatsMiner': {'username': 'admin', 'password': 'env-whatsminer-pw'}}),
                            },
                        },
                    }}).encode(), 'collected'
                if '--list-boots' in command:
                    return f'-1 {previous_id} prior range\n0 {"d" * 32} current range\n'.encode(), 'collected'
                if '--boot=0' in command:
                    return f'Current boot marker\nConnection rejected: {db_password}\n'.encode(), 'collected'
                if '_BOOT_ID=' + previous_id in command:
                    return b'Previous boot marker\nAuthorization: Bearer unrelated-header-secret\n', 'collected'
                if '--unit=testbench*' in command:
                    units = ('testbench', 'testbench-console', 'testbench-update', 'docker')
                    self.assertTrue(all(f'--unit={unit}.service' in command for unit in units))
                    return b'testbench-update.service marker\n', 'collected'
                if 'logs' in command:
                    self.assertEqual(command[:4], ['docker', 'compose', '-p', 'asic-testbench'])
                    self.assertTrue(kwargs['include_stderr'])
                    role = command[-1]
                    self.assertIn(role, roles)
                    scan_logs = []
                    if role == 'observation-agent':
                        self.assertGreaterEqual(limit, 2 * debug_logs.MIB)
                        scan_logs = [f'discovery probe {i}\n' for i in range(4096)]
                        tail = int(next(arg.removeprefix('--tail=') for arg in command if arg.startswith('--tail=')))
                        scan_logs = scan_logs[-tail:]
                    return (''.join(scan_logs) + f'{role} marker\nexport RANDOM_ENV=environment-value-fixture\n'
                            f'key seen as {quote(app_key, safe="")}\nformatted {escaped_key}\n'
                            f'unlabeled bench diagnostic line {vnish_pw} {stock_pw} {fw_auth_pw} {fw_auth_tok} bm6#pw env-whatsminer-pw and {pool_secret}\n'
                            '{"password":"quoted multi word secret"}\nhttps://user:url-secret@fixture.invalid/\n'
                            '-----BEGIN PRIVATE KEY-----\nprivate-key-material\n-----END PRIVATE KEY-----\n').encode(), 'collected'
                self.assertIn('65534:65534', command)
                self.assertEqual(command[-1], '/workspace/storage/logs/laravel.log')
                return (b'truncated partial credential\nLaravel marker\nCookie: session=unrelated-cookie-secret\n'
                        b'#2 /app/Test.php(1): login("stack-password-fixture")\n'), 'truncated'

            with patch.object(debug_logs, 'capture', side_effect=capture), patch.object(debug_logs.fcntl, 'flock', wraps=debug_logs.fcntl.flock) as flock_spy:
                debug_logs.collect(root, build, destination, root)
                flock_spy.assert_called()

            with tarfile.open(destination) as archive:
                expected = {'journal/current-boot.log', 'journal/previous-boots.log', 'journal/units.log',
                            'laravel.log', 'update-status.json', 'version.json', 'manifest.json',
                            *(f'compose/{role}.log' for role in roles)}
                self.assertEqual(set(archive.getnames()), expected)
                self.assertTrue(all(member.isfile() for member in archive.getmembers()))
                contents = {name: archive.extractfile(name).read().decode() for name in expected}
            self.assertIn('Current boot marker', contents['journal/current-boot.log'])
            self.assertIn('Previous boot marker', contents['journal/previous-boots.log'])
            self.assertIn('testbench-update.service marker', contents['journal/units.log'])
            for role in roles:
                self.assertIn(f'{role} marker', contents[f'compose/{role}.log'])
            self.assertIn('discovery probe 0\n', contents['compose/observation-agent.log'])
            self.assertIn('discovery probe 4095\n', contents['compose/observation-agent.log'])
            self.assertIn('Laravel marker', contents['laravel.log'])
            self.assertEqual(json.loads(contents['update-status.json'])['state'], 'download_failed')
            self.assertEqual(json.loads(contents['version.json'])['configured_images'], {'web': image_id})
            self.assertEqual(json.loads(contents['manifest.json'])['sources']['laravel.log'], 'truncated')
            for secret in (app_key, db_password, feed_token, vnish_pw, stock_pw, fw_auth_pw, fw_auth_tok, pool_secret, 'bm6#pw', 'env-whatsminer-pw',
                           'maintenance-owner-fixture', quote(app_key, safe=''),
                           escaped_key, 'environment-value-fixture', 'quoted multi word secret',
                           'unrelated-header-secret', 'url-secret', 'private-key-material', 'unrelated-cookie-secret',
                           'truncated partial credential', 'stack-password-fixture'):
                self.assertNotIn(secret, '\n'.join(contents.values()))

            (bench_dir / 'config.json').write_text(json.dumps({
                'password': 's3cr',
                'stock_password': 'root',
                'firmware_auth': {'Braiins': {'token': 't!9'}},
                'pool_secrets': {'pool:short': 'ab1'},
            }))

            def capture_short_secrets(command, limit, **kwargs):
                if 'config' in command:
                    return json.dumps({'services': {
                        'web': {
                            'image': image_id,
                            'environment': {'APP_KEY': app_key, 'DB_PASSWORD': db_password},
                        },
                        'observation-agent': {
                            'environment': {
                                'BITMAIN_BENCH_PASSWORD': 'p!9',
                                'VNISH_POOL_SECRETS': json.dumps({'pool:env': 'e9#'}),
                            },
                        },
                    }}).encode(), 'collected'
                if '--list-boots' in command:
                    return b'', 'unavailable'
                if '--boot=0' in command:
                    return (
                        b'Current boot marker\n'
                        b'service path /root/ok running as user root\n'
                        b'upstream rejected root\n'
                        b'upstream rejected s3cr\n'
                        b'pool rejected ab1\n'
                        b'token encoded t%219\n'
                        b'stock failed p!9\n'
                        b'env pool e9#\n'
                    ), 'collected'
                return b'clean output\n', 'collected'

            with patch.object(debug_logs, 'capture', side_effect=capture_short_secrets):
                debug_logs.collect(root, build, destination, root)
            with tarfile.open(destination) as archive:
                boot_text = archive.extractfile('journal/current-boot.log').read().decode()
            self.assertEqual(
                boot_text.splitlines(),
                ['Current boot marker'] + [debug_logs.REDACTED] * 7,
            )
            for fragment in ('root', '/ok', 'upstream rejected', 's3cr', 'ab1', 't!9', 't%219', 'p!9', 'e9#'):
                self.assertNotIn(fragment, boot_text)

            (bench_dir / 'config.json').unlink()
            (bench_dir / 'config.json').symlink_to(root / 'instance.env')
            with patch.object(debug_logs, 'capture', side_effect=capture), self.assertRaises(OSError):
                debug_logs.collect(root, build, destination, root)
            (bench_dir / 'config.json').unlink()

            original = destination.read_bytes()
            with patch.object(debug_logs, 'capture', return_value=(b'synthetic secret output', 'truncated')):
                with self.assertRaisesRegex(ValueError, 'Could not resolve environment'):
                    debug_logs.collect(root, build, destination, root)
            self.assertEqual(destination.read_bytes(), original)

    def test_empty_bench_config_and_base64_prefix_secret_do_not_break_collection(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            destination = root / debug_logs.ARCHIVE
            (root / 'instance.env').write_text('APP_KEY=base64:Fixture+Key=\nDB_PASSWORD=db-secret-value\n')
            bench_dir = root / 'bench-config'
            bench_dir.mkdir()
            (bench_dir / 'config.json').write_text(json.dumps({'password': 'base64:'}))
            build = root / 'build.json'
            build.write_text(json.dumps({'version': '0.1.0-dev.6', 'source_sha': 'a' * 40}))

            def capture(command, limit, **kwargs):
                if 'config' in command:
                    return json.dumps({'services': {'web': {
                        'image': 'sha256:' + 'c' * 64,
                        'environment': {'APP_KEY': 'base64:Fixture+Key=', 'DB_PASSWORD': 'db-secret-value'},
                    }}}).encode(), 'collected'
                if '--list-boots' in command:
                    return b'', 'unavailable'
                if '--boot=0' in command:
                    return b'normal boot text base64: trailing db-secret-value\n', 'collected'
                return b'clean service output\n', 'collected'

            with patch.object(debug_logs, 'capture', side_effect=capture):
                debug_logs.collect(root, build, destination, root)

            with tarfile.open(destination) as archive:
                boot = archive.extractfile('journal/current-boot.log').read().decode()
            self.assertIn('normal boot text [redacted] trailing [redacted]', boot)
            self.assertNotIn('n[redacted]o', boot)

            (bench_dir / 'config.json').write_text('{}\n')
            with patch.object(debug_logs, 'capture', side_effect=capture):
                debug_logs.collect(root, build, destination, root)

    def test_capture_bounds_stdout_and_drops_failed_command_output(self):
        command = [sys.executable, '-c']
        self.assertEqual(debug_logs.capture([*command, 'print("x" * 10000)'], 100), (b'x' * 101, 'truncated'))
        self.assertEqual(debug_logs.capture([*command, 'print("sensitive output"); raise SystemExit(1)'], 100),
                         (b'', 'unavailable'))
