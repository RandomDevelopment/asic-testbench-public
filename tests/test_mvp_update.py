import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('update', Path(__file__).resolve().parents[1] / 'scripts/appliance/update.py')
update = importlib.util.module_from_spec(spec)
spec.loader.exec_module(update)

REVISION = 'a' * 40
SCHEMA = 'b' * 64
MANIFEST = {'version': '0.1.0-dev.5', 'sequence': 4, 'source_sha': REVISION,
            'image_sha256': 'c' * 64, 'migrations_sha256': SCHEMA}


class DevelopmentUpdateTest(unittest.TestCase):
    def updater(self, root, *, enabled=False):
        if enabled:
            preferences = root / 'update-preferences'
            preferences.mkdir()
            (preferences / 'preferences.json').write_text('{"automatic":true}')
        return update.Updater(root, 'http://127.0.0.1/health')

    def test_image_restart_clears_persisted_views_before_health_checks(self):
        for discovery in ([], ['discovery-worker']):
            with self.subTest(discovery=bool(discovery)), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                roles = ['web', 'worker', 'scheduler', *discovery]
                (root / 'compose.json').write_text(json.dumps({'services': {role: {} for role in roles}}))
                updater = self.updater(root)
                with patch.object(update, 'execute') as execute:
                    updater.restart()
                self.assertEqual(execute.call_args_list[0].args[0], updater.compose + ['up', '-d', '--wait', '--wait-timeout', '180', *roles])
                self.assertEqual(execute.call_args_list[1].args[0], updater.compose + ['exec', '-T', 'web', 'php', 'artisan', 'view:clear'])

    def test_backup_and_release_failure_preserves_recovery_state(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)

            def command(action):
                if action == 'acquire':
                    return {'fence': 7}
                raise RuntimeError('failed ' + action)

            with patch.object(update, 'load_image', return_value='sha256:' + 'a' * 64), patch.object(update, 'execute', return_value=SCHEMA.encode()), patch.object(updater, 'command', side_effect=command), patch.object(updater, 'restart') as restart:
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
                '{"version":"0.1.0-dev.5","state":"current","checked_at":123}')
            updater = self.updater(root)
            with patch.object(update, 'GithubFeed') as feed, patch.object(update, 'execute') as execute:
                updater.run()
                feed.assert_not_called()
                execute.assert_not_called()
            self.assertEqual(updater.state['state'], 'disabled')
            self.assertEqual(updater.state['checked_at'], 123)

    def test_schema_mismatch_is_rejected_before_image_load(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)
            with patch.object(update, 'execute', return_value=b'different-migrations'), patch.object(update, 'load_image') as load:
                updater.check(root, MANIFEST)
                load.assert_not_called()
            self.assertEqual(updater.state['error'], 'schema_migration_required')

    def test_idle_denial_never_backs_up_or_restarts(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = self.updater(root, enabled=True)
            with patch.object(update, 'load_image', return_value='sha256:' + 'a' * 64), patch.object(update, 'execute', return_value=SCHEMA.encode()), patch.object(updater, 'command', return_value={'fence': 0}) as command, patch.object(updater, 'restart') as restart:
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
            with patch.object(update, 'load_image'), patch.object(update, 'execute', return_value=SCHEMA.encode()), patch.object(updater, 'command', side_effect=command), patch.object(updater, 'restart') as restart:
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

                with patch.object(update, 'load_image', return_value='sha256:' + 'a' * 64), patch.object(update, 'execute', return_value=SCHEMA.encode()), patch.object(updater, 'command', side_effect=[{'fence': 7}, {'backup': 'verified'}, {}]), patch.object(updater, 'restart') as restart, patch.object(updater, 'health', side_effect=health) as verify_health:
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
