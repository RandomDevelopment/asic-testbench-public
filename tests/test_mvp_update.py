import gzip
import hashlib
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tarfile
import tempfile
import threading
import unittest
from unittest.mock import patch

APPLIANCE_DIR = Path(__file__).resolve().parents[1] / 'scripts/appliance'
spec = importlib.util.spec_from_file_location('update', APPLIANCE_DIR / 'update.py')
update = importlib.util.module_from_spec(spec)
spec.loader.exec_module(update)

REVISION = 'a' * 40
MIGRATION_FILE = '2026_01_01_000000_create_example.php'
MIGRATION_HASH = 'd' * 64
ADDED_MIGRATION_FILE = '2026_02_01_000000_add_bench_table.php'
ADDED_MIGRATION_HASH = 'e' * 64
CURRENT_MIGRATIONS = {MIGRATION_FILE: MIGRATION_HASH}
CURRENT_PROBE = json.dumps(CURRENT_MIGRATIONS).encode()
CURRENT_INCOMING_PROBE = json.dumps({'migrations': CURRENT_MIGRATIONS, 'policy': None}).encode()
SCHEMA = update.migrations_digest(CURRENT_MIGRATIONS)
ADDED_MIGRATIONS = {MIGRATION_FILE: MIGRATION_HASH, ADDED_MIGRATION_FILE: ADDED_MIGRATION_HASH}
ADDED_POLICY = {
    'schema_version': 1,
    'migrations': {
        MIGRATION_FILE: {'sha256': MIGRATION_HASH, 'classification': 'manual_only'},
        ADDED_MIGRATION_FILE: {'sha256': ADDED_MIGRATION_HASH, 'classification': 'additive'},
    },
}
ADDED_INCOMING_PROBE = json.dumps({'migrations': ADDED_MIGRATIONS, 'policy': ADDED_POLICY}).encode()
ADDED_SCHEMA = update.migrations_digest(ADDED_MIGRATIONS)
MANIFEST = {
    'schema_version': 1,
    'version': '0.1.0-dev.6',
    'sequence': 4,
    'source_sha': REVISION,
    'image_sha256': 'c' * 64,
    'migrations_sha256': SCHEMA,
}
V2_MANIFEST = {
    'schema_version': 2,
    'version': '0.1.0-dev.6',
    'sequence': 5,
    'source_sha': REVISION,
    'image_sha256': 'c' * 64,
    'migrations_sha256': ADDED_SCHEMA,
    'images': {
        'web': 'c' * 64,
        'observation-agent': 'f' * 64,
        'proxy': '1' * 64,
    },
}


class DevelopmentUpdateTest(unittest.TestCase):
    def updater(self, root, *, enabled=False):
        if enabled:
            preferences = root / 'update-preferences'
            preferences.mkdir()
            (preferences / 'preferences.json').write_text('{"automatic":true}')
        return update.Updater(root, 'http://127.0.0.1/health')

    def test_image_restart_clears_persisted_views_before_health_checks(self):
        for services in (
            ['web', 'worker', 'scheduler'],
            ['web', 'worker', 'scheduler', 'discovery-worker', 'observation-agent', 'proxy'],
        ):
            with self.subTest(services=services), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                (root / 'compose.json').write_text(json.dumps({'services': {role: {} for role in services}}))
                updater = self.updater(root)
                with patch.object(update, 'execute') as execute:
                    updater.restart()
                self.assertEqual(execute.call_args_list[0].args[0], updater.compose + ['up', '-d', '--wait', '--wait-timeout', '180', *services])
                self.assertEqual(execute.call_args_list[1].args[0], updater.compose + ['exec', '-T', 'web', 'php', 'artisan', 'view:clear'])

    def test_backup_and_release_failure_preserves_recovery_state(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)

            def command(action):
                if action == 'acquire':
                    return {'fence': 7}
                raise RuntimeError('failed ' + action)

            def probe_execute(args, **kwargs):
                return CURRENT_INCOMING_PROBE if update.INCOMING_MIGRATIONS_PROBE in args else CURRENT_PROBE

            with patch.object(update, 'load_image', return_value='sha256:' + 'a' * 64), patch.object(update, 'execute', side_effect=probe_execute), patch.object(updater, 'command', side_effect=command), patch.object(updater, 'restart') as restart:
                updater.check(root, MANIFEST)
                restart.assert_not_called()
            self.assertEqual(updater.state['state'], 'recovery_required')
            self.assertEqual(updater.state['fence'], 7)
            self.assertEqual(updater.state['error'], 'maintenance_release_requires_inspection')

    def test_interrupted_backup_holds_maintenance_and_never_fetches(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'update-status.json').write_text('{"version":"0.1.0-dev.3","state":"backing_up","owner":"retained","fence":7}')
            updater = self.updater(root)
            with patch.object(update, 'GithubFeed') as feed, patch.object(updater, 'command') as command:
                updater.run()
                feed.assert_not_called()
                command.assert_not_called()
            self.assertEqual(updater.state['state'], 'recovery_required')
            self.assertEqual(updater.state['fence'], 7)

    def test_feed_failure_preserves_installed_version_and_never_restarts(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'update-status.json').write_text('{"version":"0.1.0-dev.3","state":"current","sequence":3}')
            updater = self.updater(root, enabled=True)
            with patch.object(update, 'GithubFeed', side_effect=update.FeedError('feed_not_published')), patch.object(updater, 'restart') as restart:
                updater.run()
                restart.assert_not_called()
            self.assertEqual(updater.state['version'], '0.1.0-dev.3')
            self.assertEqual(updater.state['state'], 'download_failed')
            self.assertEqual(updater.state['error'], 'feed_not_published')

    def test_disabled_never_contacts_github_or_changes_last_check(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'update-status.json').write_text(
                '{"version":"0.1.0-dev.6","state":"current","checked_at":123}')
            updater = self.updater(root)
            with patch.object(update, 'GithubFeed') as feed, patch.object(update, 'execute') as execute:
                updater.run()
                feed.assert_not_called()
                execute.assert_not_called()
            self.assertEqual(updater.state['state'], 'disabled')
            self.assertEqual(updater.state['checked_at'], 123)

    def test_destructive_migration_change_or_deletion_is_rejected_before_maintenance(self):
        altered = {MIGRATION_FILE: '2' * 64}
        deleted = {ADDED_MIGRATION_FILE: ADDED_MIGRATION_HASH}
        for incoming_map in (altered, deleted):
            manifest = {
                **V2_MANIFEST,
                'migrations_sha256': update.migrations_digest(incoming_map),
            }
            with self.subTest(incoming_map=incoming_map), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                updater = self.updater(root, enabled=True)
                incoming_payload = json.dumps({'migrations': incoming_map, 'policy': None}).encode()
                with patch.object(update, 'execute', side_effect=[CURRENT_PROBE, incoming_payload]), patch.object(update, 'load_image', return_value='sha256:' + 'c' * 64) as load, patch.object(updater, 'command') as command:
                    updater.check(root, manifest)
                    load.assert_called_once()
                    command.assert_not_called()
                self.assertEqual(updater.state['state'], 'rejected')
                self.assertEqual(updater.state['error'], 'destructive_migration_rejected')

    def test_unclassified_or_manual_only_added_migration_is_rejected_before_maintenance(self):
        cases = (
            ('missing_policy', None),
            ('manual_only', {
                'schema_version': 1,
                'migrations': {
                    MIGRATION_FILE: {'sha256': MIGRATION_HASH, 'classification': 'manual_only'},
                    ADDED_MIGRATION_FILE: {'sha256': ADDED_MIGRATION_HASH, 'classification': 'manual_only'},
                },
            }),
            ('hash_mismatch', {
                'schema_version': 1,
                'migrations': {
                    MIGRATION_FILE: {'sha256': MIGRATION_HASH, 'classification': 'manual_only'},
                    ADDED_MIGRATION_FILE: {'sha256': 'f' * 64, 'classification': 'additive'},
                },
            }),
        )
        for label, policy in cases:
            with self.subTest(label=label), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                updater = self.updater(root, enabled=True)
                incoming_payload = json.dumps({'migrations': ADDED_MIGRATIONS, 'policy': policy}).encode()
                with patch.object(update, 'execute', side_effect=[CURRENT_PROBE, incoming_payload]), patch.object(update, 'load_image', return_value='sha256:' + 'c' * 64) as load, patch.object(updater, 'command') as command:
                    updater.check(root, V2_MANIFEST)
                    load.assert_called_once()
                    command.assert_not_called()
                self.assertEqual(updater.state['state'], 'rejected')
                self.assertEqual(updater.state['error'], 'unclassified_migration_rejected')

    def test_idle_denial_never_backs_up_or_restarts(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)
            with patch.object(update, 'load_image', return_value='sha256:' + 'a' * 64), patch.object(update, 'execute', side_effect=[CURRENT_PROBE, CURRENT_INCOMING_PROBE]), patch.object(updater, 'command', return_value={'fence': 0}) as command, patch.object(updater, 'restart') as restart:
                updater.check(root, MANIFEST)
                command.assert_called_once_with('acquire')
                restart.assert_not_called()
            self.assertEqual(updater.state['state'], 'waiting_idle')

    def test_disabling_after_backup_releases_fence_without_changing_running_application(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)
            compose = root / 'compose.json'
            compose.write_text('{"services":{"web":{},"worker":{},"scheduler":{}}}')

            def command(action):
                if action == 'acquire':
                    return {'fence': 7}
                if action == 'backup':
                    (root / 'update-preferences/preferences.json').write_text('{"automatic":false}')
                    return {'backup': 'verified'}
                self.assertEqual(action, 'release')
                return {}

            before = compose.read_bytes()
            with patch.object(update, 'load_image'), patch.object(update, 'execute', side_effect=[CURRENT_PROBE, CURRENT_INCOMING_PROBE]), patch.object(updater, 'command', side_effect=command), patch.object(updater, 'restart') as restart:
                updater.check(root, MANIFEST)
                restart.assert_not_called()
            self.assertEqual(compose.read_bytes(), before)
            self.assertEqual(updater.state['state'], 'disabled')

    def test_health_failure_rolls_back_and_success_persists_then_acknowledges_flag(self):
        for failure in (False, True):
            with self.subTest(failure=failure), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                updater = self.updater(root, enabled=True)
                compose = root / 'compose.json'
                initial = {'services': {name: {} for name in ('web', 'worker', 'scheduler')}}
                compose.write_text(json.dumps(initial))

                def health(version, revision=None):
                    if revision == REVISION and failure:
                        raise ValueError('wrong revision')

                def probe_execute(args, **kwargs):
                    return CURRENT_INCOMING_PROBE if update.INCOMING_MIGRATIONS_PROBE in args else CURRENT_PROBE

                with patch.object(update, 'load_image', return_value='sha256:' + 'a' * 64), patch.object(update, 'execute', side_effect=probe_execute), patch.object(updater, 'command', side_effect=[{'fence': 7}, {'backup': 'verified'}, {}]), patch.object(updater, 'restart') as restart, patch.object(updater, 'health', side_effect=health) as verify_health:
                    updater.check(root, MANIFEST)
                    self.assertEqual(restart.call_count, 2 if failure else 1)
                    self.assertEqual(verify_health.call_args_list[0].args, (MANIFEST['version'], REVISION))
                public = json.loads((root / 'update-public/status.json').read_bytes())
                recovered = self.updater(root)
                if failure:
                    self.assertEqual(json.loads(compose.read_text()), initial)
                    self.assertEqual(recovered.state['state'], 'rolled_back')
                    self.assertEqual(recovered.state['failed_manifest'], REVISION)
                    self.assertIsNone(public['post_update_pending'])
                else:
                    self.assertEqual(recovered.state['post_update_pending'], REVISION)
                    self.assertEqual(public['post_update_pending'], REVISION)
                    (root / 'update-preferences/preferences.json').write_text(json.dumps({
                        'automatic': False, 'acknowledged_revision': REVISION,
                    }))
                    recovered.run()
                    self.assertIsNone(self.updater(root).state['post_update_pending'])

    def test_failed_rollback_keeps_maintenance_and_data(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'previous-compose.json').write_text('{"previous":true}')
            (root / 'data-evidence').write_text('retained')
            updater = self.updater(root)
            with patch.object(updater, 'restart', side_effect=RuntimeError), patch.object(updater, 'command') as command:
                updater.rollback()
                command.assert_not_called()
            self.assertEqual(updater.state['state'], 'recovery_required')
            self.assertEqual((root / 'data-evidence').read_text(), 'retained')

    def test_interrupted_completion_releases_idempotently_and_never_restarts(self):
        for changed_fence in (False, True):
            with self.subTest(changed_fence=changed_fence), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                updater = self.updater(root)
                with patch.object(updater, 'command', side_effect=KeyboardInterrupt):
                    with self.assertRaises(KeyboardInterrupt):
                        updater.finish('current', version='0.1.0-dev.2', sequence=2, post_update_pending=REVISION)
                recovered = self.updater(root)
                with patch.object(recovered, 'command', side_effect=RuntimeError('lease changed') if changed_fence else None), patch.object(recovered, 'restart') as restart:
                    recovered.run()
                    restart.assert_not_called()
                self.assertEqual(recovered.state['state'], 'recovery_required' if changed_fence else 'current')
                self.assertEqual(recovered.state['version'], '0.1.0-dev.2')
                public = json.loads((root / 'update-public/status.json').read_bytes())
                self.assertEqual(public['post_update_pending'], None if changed_fence else REVISION)

    def test_verify_candidate_enforces_exact_files_per_schema_version(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root)
            v1_dir = root / 'v1'
            v1_dir.mkdir()
            (v1_dir / 'manifest.json').write_bytes(update.canonical(MANIFEST))
            (v1_dir / 'web.oci').write_bytes(b'web')
            self.assertEqual(updater.verify_candidate(v1_dir, 4, REVISION)['schema_version'], 1)
            (v1_dir / 'unexpected.oci').write_bytes(b'extra')
            with self.assertRaises(ValueError):
                updater.verify_candidate(v1_dir, 4, REVISION)

            v2_dir = root / 'v2'
            v2_dir.mkdir()
            (v2_dir / 'manifest.json').write_bytes(update.canonical(V2_MANIFEST))
            for name in ('web.oci', 'observation-agent.oci', 'proxy.oci'):
                (v2_dir / name).write_bytes(b'oci')
            self.assertEqual(updater.verify_candidate(v2_dir, 5, REVISION)['schema_version'], 2)
            (v2_dir / 'proxy.oci').unlink()
            with self.assertRaises(ValueError):
                updater.verify_candidate(v2_dir, 5, REVISION)
            (v2_dir / 'proxy.oci').symlink_to(v2_dir / 'web.oci')
            with self.assertRaises(ValueError):
                updater.verify_candidate(v2_dir, 5, REVISION)

    def test_schema_three_bundles_require_admitted_host_before_image_loading(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)
            (root / 'printer-bridge').mkdir()
            manifest = {**V2_MANIFEST, 'schema_version': 3, 'host_admission': update.HOST_ADMISSION}
            self.assertFalse(updater.host_supports_candidate(manifest, root))
            with patch.object(update, 'patched_cups', return_value=False), patch.object(update, 'load_image') as load:
                updater.check(root, manifest)
                load.assert_not_called()
            self.assertEqual(updater.state['error'], 'host_destination_admission_required')
            with patch.object(update, 'patched_cups', return_value=True):
                self.assertTrue(updater.host_supports_candidate(manifest, root))
            with self.assertRaises(ValueError):
                update.verify_manifest(update.canonical({**manifest, 'host_admission': 'unknown'}))

    def test_package_update_builds_host_gated_bundles_and_validates_flags(self):
        pkg_spec = importlib.util.spec_from_file_location('package_update', APPLIANCE_DIR / 'package-update.py')
        package_update = importlib.util.module_from_spec(pkg_spec)
        pkg_spec.loader.exec_module(package_update)

        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'src'
            (source / 'config').mkdir(parents=True)
            (source / 'database/migrations').mkdir(parents=True)
            (source / 'config/development.php').write_text("<?php return ['version' => '0.1.0-dev.6'];\n")
            migration_bytes = b'<?php return new class {};\n'
            (source / 'database/migrations' / MIGRATION_FILE).write_bytes(migration_bytes)
            migration_hash = hashlib.sha256(migration_bytes).hexdigest()
            expected_mig = hashlib.sha256((MIGRATION_FILE + migration_hash).encode()).hexdigest()
            (source / 'config/automatic-update-migrations.json').write_text(json.dumps({
                'schema_version': 1,
                'migrations': {MIGRATION_FILE: {'sha256': migration_hash, 'classification': 'additive'}},
            }))

            web = root / 'web.oci'
            obs = root / 'observation-agent.oci'
            proxy = root / 'proxy.oci'
            for p in (web, obs, proxy):
                p.write_bytes(b'oci-content')

            digests = {web: 'sha256:' + '1' * 64, obs: 'sha256:' + '2' * 64, proxy: 'sha256:' + '3' * 64}
            import build
            with (
                patch.dict(sys.modules, {'update': update}),
                patch.object(update, 'normalized_oci', side_effect=lambda p: digests[p]),
                patch.object(build, 'inspect_payload') as inspect,
                patch.object(build, 'render_notices', return_value=b'Expected notices\n'),
            ):
                b1 = package_update.release(web, root / 'out-v1', REVISION, 10, source=source)
                with tarfile.open(b1, 'r:gz') as tar:
                    self.assertEqual(set(tar.getnames()), {'manifest.json', 'web.oci'})
                    m1 = update.verify_manifest(tar.extractfile('manifest.json').read())
                    self.assertEqual(m1['schema_version'], 3)
                    self.assertEqual(m1['host_admission'], update.HOST_ADMISSION)
                    self.assertEqual(m1['migrations_sha256'], expected_mig)

                b2 = package_update.release(web, root / 'out-v2', REVISION, 11, source=source, observation_image=obs, proxy_image=proxy)
                inspect.assert_any_call(obs, notices=b'Expected notices\n')
                with tarfile.open(b2, 'r:gz') as tar:
                    self.assertEqual(set(tar.getnames()), {'manifest.json', 'web.oci', 'observation-agent.oci', 'proxy.oci'})
                    m2 = update.verify_manifest(tar.extractfile('manifest.json').read())
                    self.assertEqual(m2['schema_version'], 3)
                    self.assertEqual(m2['host_admission'], update.HOST_ADMISSION)
                    self.assertEqual(m2['images'], {'web': '1' * 64, 'observation-agent': '2' * 64, 'proxy': '3' * 64})
                    self.assertEqual(m2['image_sha256'], '1' * 64)

                (source / 'config/automatic-update-migrations.json').write_text(json.dumps({
                    'schema_version': 1,
                    'migrations': {MIGRATION_FILE: {'sha256': '0' * 64, 'classification': 'additive'}},
                }))
                with self.assertRaises(ValueError):
                    package_update.release(web, root / 'out-bad-policy', REVISION, 12, source=source)

                (source / 'config/automatic-update-migrations.json').unlink()
                with self.assertRaises(ValueError):
                    package_update.release(web, root / 'out-missing-v2-policy', REVISION, 13, source=source, observation_image=obs, proxy_image=proxy)

    def test_forward_additive_migration_dumps_updates_v2_images_and_cleans_dump(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)
            compose_path = root / 'compose.json'
            initial = {
                'services': {
                    role: {'image': 'old-' + role}
                    for role in ('web', 'worker', 'scheduler', 'discovery-worker', 'observation-agent', 'proxy')
                }
            }
            compose_path.write_text(json.dumps(initial))

            recorded_states = []
            dump_at_release_pending = []
            original_record = updater.record

            def spy_record(**values):
                original_record(**values)
                recorded_states.append(dict(updater.state))
                if values.get('state') == 'release_pending':
                    dump_at_release_pending.append((root / 'pre-update.sql.gz').exists())

            executed_commands = []

            def fake_execute(args, **kwargs):
                executed_commands.append(args)
                if args[-2:] == ['-r', update.MIGRATIONS_MAP_PROBE]:
                    return CURRENT_PROBE
                if args[-2:] == ['-r', update.INCOMING_MIGRATIONS_PROBE]:
                    return ADDED_INCOMING_PROBE
                return b''

            def fake_dump(path):
                with gzip.open(path, 'wb') as gz:
                    gz.write(b'-- MariaDB dump\nCREATE TABLE t (id INT);\n-- Dump completed\n')
                path.chmod(0o600)

            loaded = {
                root / 'web.oci': 'sha256:new-web',
                root / 'observation-agent.oci': 'sha256:new-obs',
                root / 'proxy.oci': 'sha256:new-proxy',
            }
            updater.record = spy_record
            with patch.object(update, 'execute', side_effect=fake_execute), patch.object(update, 'load_image', side_effect=lambda p, _: loaded[p]), patch.object(updater, 'command', side_effect=[{'fence': 9}, {'backup': 'b1'}, {}]), patch.object(updater, 'dump_database', side_effect=fake_dump) as dump_mock, patch.object(updater, 'health') as health_mock:
                updater.check(root, V2_MANIFEST)

            dump_mock.assert_called_once_with(root / 'pre-update.sql.gz')
            health_mock.assert_called_once_with(V2_MANIFEST['version'], REVISION)
            self.assertEqual(dump_at_release_pending, [True])
            self.assertFalse((root / 'pre-update.sql.gz').exists())
            self.assertEqual(updater.state['state'], 'current')
            self.assertFalse(updater.state['migrations_applied'])
            self.assertIsNone(updater.state['pre_update_dump'])
            final_compose = json.loads(compose_path.read_text())
            for role in ('web', 'worker', 'scheduler', 'discovery-worker'):
                self.assertEqual(final_compose['services'][role]['image'], 'sha256:new-web')
                self.assertEqual(final_compose['services'][role]['restart'], 'no')
            self.assertEqual(final_compose['services']['observation-agent']['image'], 'sha256:new-obs')
            self.assertEqual(final_compose['services']['observation-agent']['restart'], 'no')
            self.assertEqual(final_compose['services']['proxy']['image'], 'sha256:new-proxy')
            self.assertEqual(final_compose['services']['proxy']['restart'], 'no')

            activating_state = next(st for st in recorded_states if st.get('state') == 'activating')
            self.assertTrue(activating_state['migrations_applied'])
            self.assertEqual(activating_state['pre_update_dump'], 'pre-update.sql.gz')

            stop_idx = next(i for i, cmd in enumerate(executed_commands) if 'stop' in cmd)
            web_up_idx = next(i for i, cmd in enumerate(executed_commands) if cmd[-2:] == ['180', 'web'])
            migrate_idx = next(i for i, cmd in enumerate(executed_commands) if cmd[-2:] == ['migrate', '--force'])
            rest_up_idx = next(i for i, cmd in enumerate(executed_commands) if 'worker' in cmd and 'up' in cmd)
            self.assertLess(stop_idx, web_up_idx)
            self.assertLess(web_up_idx, migrate_idx)
            self.assertLess(migrate_idx, rest_up_idx)

    def test_abort_before_activating_during_migration_restarts_and_deletes_dump(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)
            (root / 'compose.json').write_text(json.dumps({'services': {r: {'image': 'old'} for r in ('web', 'worker', 'scheduler')}}))

            def fake_execute(args, **kwargs):
                if args[-2:] == ['-r', update.MIGRATIONS_MAP_PROBE]:
                    return CURRENT_PROBE
                if args[-2:] == ['-r', update.INCOMING_MIGRATIONS_PROBE]:
                    return ADDED_INCOMING_PROBE
                return b''

            def fake_dump(path):
                with gzip.open(path, 'wb') as gz:
                    gz.write(b'-- MariaDB dump\n-- Dump completed\n')
                (root / 'update-preferences/preferences.json').write_text('{"automatic":false}')

            with patch.object(update, 'execute', side_effect=fake_execute), patch.object(update, 'load_image', return_value='sha256:new'), patch.object(updater, 'command', side_effect=[{'fence': 9}, {'backup': 'b1'}, {}]), patch.object(updater, 'dump_database', side_effect=fake_dump), patch.object(updater, 'restart') as restart:
                updater.check(root, V2_MANIFEST)
            restart.assert_called_once()
            self.assertFalse((root / 'pre-update.sql.gz').exists())
            self.assertEqual(updater.state['state'], 'disabled')

    def test_failed_compose_stop_restarts_services_before_releasing_maintenance(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)
            (root / 'compose.json').write_text(json.dumps({'services': {r: {'image': 'old'} for r in ('web', 'worker', 'scheduler')}}))

            def fake_execute(args, **kwargs):
                if args[-2:] == ['-r', update.MIGRATIONS_MAP_PROBE]:
                    return CURRENT_PROBE
                if args[-2:] == ['-r', update.INCOMING_MIGRATIONS_PROBE]:
                    return ADDED_INCOMING_PROBE
                if 'stop' in args:
                    raise subprocess.CalledProcessError(1, args)
                return b''

            with patch.object(update, 'execute', side_effect=fake_execute), patch.object(update, 'load_image', return_value='sha256:new'), patch.object(updater, 'command', side_effect=[{'fence': 9}, {'backup': 'b1'}, {}]), patch.object(updater, 'restart') as restart:
                updater.check(root, V2_MANIFEST)
            restart.assert_called_once()
            self.assertEqual(updater.state['state'], 'rejected')

    def test_rollback_after_migration_restores_verified_dump_and_holds_on_corrupt_dump(self):
        for corrupt_dump in (False, True):
            with self.subTest(corrupt_dump=corrupt_dump), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                updater = self.updater(root, enabled=True)
                initial = {'services': {r: {'image': 'old'} for r in ('web', 'worker', 'scheduler', 'observation-agent', 'proxy')}}
                (root / 'compose.json').write_text(json.dumps(initial))
                sql_payload = b'-- MariaDB dump\nINSERT INTO t VALUES (1);\n-- Dump completed\n'

                def fake_execute(args, **kwargs):
                    if args[-2:] == ['-r', update.MIGRATIONS_MAP_PROBE]:
                        return CURRENT_PROBE
                    if args[-2:] == ['-r', update.INCOMING_MIGRATIONS_PROBE]:
                        return ADDED_INCOMING_PROBE
                    if args[-2:] == ['migrate', '--force']:
                        raise subprocess.CalledProcessError(1, args)
                    return b''

                def fake_dump(path):
                    with gzip.open(path, 'wb') as gz:
                        gz.write(b'corrupted-no-footer' if corrupt_dump else sql_payload)

                restored_bytes = []

                class FakePipeProc:
                    def __init__(self, *args, **kwargs):
                        read_fd, write_fd = os.pipe()
                        self.stdin = os.fdopen(write_fd, 'wb', buffering=0)
                        self._chunks = []
                        self._reader = threading.Thread(target=self._drain, args=(read_fd,))
                        self._reader.start()

                    def _drain(self, read_fd):
                        with os.fdopen(read_fd, 'rb', buffering=0) as stream:
                            while data := stream.read(4096):
                                self._chunks.append(data)

                    def poll(self):
                        return None if self._reader.is_alive() else 0

                    def wait(self, timeout=None):
                        self._reader.join(timeout=timeout)
                        restored_bytes.append(b''.join(self._chunks))
                        return 0

                with patch.object(update, 'execute', side_effect=fake_execute), patch.object(update, 'load_image', return_value='sha256:new'), patch.object(updater, 'command', side_effect=[{'fence': 9}, {'backup': 'b1'}, {}]), patch.object(updater, 'dump_database', side_effect=fake_dump), patch.object(update.subprocess, 'Popen', side_effect=FakePipeProc) as popen_mock, patch.object(updater, 'health'):
                    updater.check(root, V2_MANIFEST)

                if corrupt_dump:
                    self.assertEqual(updater.state['state'], 'recovery_required')
                    self.assertEqual(updater.state['error'], 'rollback_failed_maintenance_held')
                    self.assertTrue((root / 'pre-update.sql.gz').exists())
                    popen_mock.assert_not_called()
                else:
                    self.assertEqual(updater.state['state'], 'rolled_back')
                    self.assertFalse((root / 'pre-update.sql.gz').exists())
                    self.assertEqual(restored_bytes, [sql_payload])

    def test_recover_only_rolls_back_interrupted_activation_before_migration(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            previous = {'services': {r: {'image': 'old-' + r} for r in ('web', 'worker', 'scheduler')}}
            candidate = {'services': {r: {'image': 'new-' + r} for r in ('web', 'worker', 'scheduler')}}
            (root / 'previous-compose.json').write_text(json.dumps(previous))
            (root / 'compose.json').write_text(json.dumps(candidate))
            dump_path = root / 'pre-update.sql.gz'
            sql_payload = b'-- MariaDB dump\nSELECT 1;\n-- Dump completed\n'
            with gzip.open(dump_path, 'wb') as gz:
                gz.write(sql_payload)
            (root / 'update-status.json').write_text(json.dumps({
                'version': '0.1.0-dev.5',
                'source_sha': 'b' * 40,
                'candidate_manifest': REVISION,
                'state': 'activating',
                'owner': '01OWNER',
                'fence': 12,
                'migrations_applied': True,
                'pre_update_dump': 'pre-update.sql.gz',
            }))
            updater = self.updater(root)
            with patch.object(update, 'GithubFeed') as feed, patch.object(updater, 'restore_database') as restore, patch.object(updater, 'restart') as restart, patch.object(updater, 'health') as health, patch.object(updater, 'command', return_value={}), patch.object(update, 'execute') as execute:
                updater.run(recover_only=True)
                feed.assert_not_called()
            restore.assert_called_once_with(dump_path)
            restart.assert_called_once()
            health.assert_called_once_with('0.1.0-dev.5', 'b' * 40)
            self.assertEqual(json.loads((root / 'compose.json').read_text()), previous)
            self.assertFalse(dump_path.exists())
            self.assertEqual(updater.state['state'], 'rolled_back')
            self.assertFalse(updater.state['migrations_applied'])

    def test_restore_database_fails_on_timeout_and_broken_pipe(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            dump_path = root / 'pre-update.sql.gz'
            # Larger than the 64 KiB Linux pipe buffer so writes block if the child stops reading.
            payload = (b'-- header\n' + (b'A' * 2048 + b'\n') * 256 + b'-- Dump completed\n')
            with gzip.open(dump_path, 'wb') as gz:
                gz.write(payload)
            updater = self.updater(root)

            read_fds = []

            class BlockedPipeProc:
                def __init__(self, *args, **kwargs):
                    read_fd, write_fd = os.pipe()
                    read_fds.append(read_fd)
                    self.stdin = os.fdopen(write_fd, 'wb', buffering=0)
                    self.pid = 999999
                    self.killed = False

                def poll(self):
                    return 137 if self.killed else None

                def wait(self, timeout=None):
                    return 0

            with patch.object(update, 'execute'), patch.object(update.subprocess, 'Popen', side_effect=BlockedPipeProc), patch.object(update.os, 'killpg') as killpg:
                try:
                    with self.assertRaisesRegex(TimeoutError, 'mariadb_restore_timed_out'):
                        updater.restore_database(dump_path, timeout=0.05)
                    killpg.assert_called_once()
                finally:
                    for fd in read_fds:
                        os.close(fd)

            class BrokenPipeProc:
                def __init__(self, *args, **kwargs):
                    read_fd, write_fd = os.pipe()
                    os.close(read_fd)
                    self.stdin = os.fdopen(write_fd, 'wb', buffering=0)
                    self.pid = 999998

                def poll(self):
                    return 0

                def wait(self, timeout=None):
                    return 0

            with patch.object(update, 'execute'), patch.object(update.subprocess, 'Popen', side_effect=BrokenPipeProc):
                with self.assertRaisesRegex(RuntimeError, 'mariadb_restore_broken_pipe'):
                    updater.restore_database(dump_path, timeout=5)

    def test_dump_unlink_failure_preserves_release_pending_for_retry_across_check_and_rollback(self):
        for simulate_rollback in (False, True):
            with self.subTest(simulate_rollback=simulate_rollback), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                initial = {'services': {r: {'image': 'old-' + r} for r in ('web', 'worker', 'scheduler')}}
                (root / 'compose.json').write_text(json.dumps(initial))
                (root / 'previous-compose.json').write_text(json.dumps(initial))
                dump_path = root / 'pre-update.sql.gz'
                with gzip.open(dump_path, 'wb') as gz:
                    gz.write(b'-- MariaDB dump\n-- Dump completed\n')

                original_unlink = Path.unlink
                fail_unlink = True

                def flaky_unlink(self_path, missing_ok=False):
                    nonlocal fail_unlink
                    if fail_unlink and self_path.name == 'pre-update.sql.gz':
                        raise PermissionError('busy')
                    return original_unlink(self_path, missing_ok=missing_ok)

                with patch.object(Path, 'unlink', flaky_unlink):
                    if simulate_rollback:
                        (root / 'update-status.json').write_text(json.dumps({
                            'version': '0.1.0-dev.5',
                            'source_sha': 'b' * 40,
                            'candidate_manifest': REVISION,
                            'state': 'activating',
                            'owner': '01OWNER',
                            'fence': 12,
                            'migrations_applied': False,
                        }))
                        updater = self.updater(root, enabled=True)
                        with patch.object(updater, 'restart'), patch.object(updater, 'health'), patch.object(updater, 'command') as cmd:
                            updater.run(recover_only=True)
                            cmd.assert_not_called()
                        expected_completion = 'rolled_back'
                    else:
                        updater = self.updater(root, enabled=True)
                        def fake_execute(args, **kwargs):
                            if args[-2:] == ['-r', update.MIGRATIONS_MAP_PROBE]:
                                return CURRENT_PROBE
                            if args[-2:] == ['-r', update.INCOMING_MIGRATIONS_PROBE]:
                                return ADDED_INCOMING_PROBE
                            return b''

                        def fake_dump(path):
                            with gzip.open(path, 'wb') as gz:
                                gz.write(b'-- MariaDB dump\n-- Dump completed\n')

                        with patch.object(update, 'execute', side_effect=fake_execute), patch.object(update, 'load_image', return_value='sha256:new'), patch.object(updater, 'command', side_effect=[{'fence': 9}, {'backup': 'b1'}, {}]) as cmd, patch.object(updater, 'dump_database', side_effect=fake_dump), patch.object(updater, 'restart'), patch.object(updater, 'health'):
                            updater.check(root, V2_MANIFEST)
                        self.assertEqual([call.args[0] for call in cmd.call_args_list], ['acquire', 'backup'])
                        expected_completion = 'current'

                self.assertEqual(updater.state['state'], 'release_pending')
                self.assertEqual(updater.state['completion_state'], expected_completion)
                self.assertTrue(dump_path.exists())

                fail_unlink = False
                retried = self.updater(root, enabled=False)
                with patch.object(retried, 'command', return_value={}) as cmd, patch.object(retried, 'restart') as restart:
                    retried.run(recover_only=True)
                    cmd.assert_called_once_with('release')
                    restart.assert_not_called()
                self.assertEqual(retried.state['state'], expected_completion)
                self.assertFalse(dump_path.exists())
