import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('update', Path(__file__).resolve().parents[1] / 'scripts/appliance/update.py')
update = importlib.util.module_from_spec(spec)
spec.loader.exec_module(update)


class DevelopmentUpdateTest(unittest.TestCase):
    def test_image_restart_clears_persisted_views_before_health_checks(self):
        for discovery in ([], ['discovery-worker']):
            with self.subTest(discovery=bool(discovery)), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                roles = ['web', 'worker', 'scheduler', *discovery]
                (root / 'compose.json').write_text(json.dumps({'services': {role: {} for role in roles}}))
                updater = update.Updater(root, root, 'http://127.0.0.1/health')
                with patch.object(update, 'execute') as execute:
                    updater.restart()
                self.assertEqual(execute.call_args_list[0].args[0], updater.compose + ['up', '-d', '--wait', '--wait-timeout', '180', *roles])
                self.assertEqual(execute.call_args_list[1].args[0], updater.compose + ['exec', '-T', 'web', 'php', 'artisan', 'view:clear'])

    def test_backup_and_release_failure_preserves_recovery_state(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'trusted-keys.json').write_text('{}')
            (root / 'candidate').mkdir()
            updater = update.Updater(root, root, 'http://127.0.0.1/health')
            manifest = {'version': '0.1.0-dev.4', 'sequence': 4, 'images': {'web': {'reference': 'example.invalid/web@sha256:' + 'a' * 64}}}
            def command(action):
                if action == 'acquire': return {'fence': 7}
                raise RuntimeError('failed ' + action)
            with patch.object(update, 'verify_candidate', return_value=manifest), patch.object(update, 'load_image', return_value='sha256:' + 'a' * 64), patch.object(update, 'execute', return_value=b'same-schema'), patch.object(updater, 'command', side_effect=command), patch.object(updater, 'restart') as restart:
                updater.check(root / 'candidate')
                restart.assert_not_called()
            self.assertEqual(updater.state['state'], 'recovery_required')
            self.assertEqual(updater.state['fence'], 7)
            self.assertEqual(updater.state['error'], 'maintenance_release_requires_inspection')

    def test_interrupted_backup_holds_maintenance_and_never_fetches(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'update-status.json').write_text('{"version":"0.1.0-dev.3","state":"backing_up","owner":"retained","fence":7}')
            updater = update.Updater(root, root, 'http://127.0.0.1/health')
            with patch.object(update, 'GithubFeed') as feed, patch.object(updater, 'command') as command:
                updater.run()
                feed.assert_not_called(); command.assert_not_called()
            self.assertEqual(updater.state['state'], 'recovery_required')
            self.assertEqual(updater.state['fence'], 7)

    def test_missing_rollback_file_records_recovery_without_releasing_maintenance(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = update.Updater(root, root, 'http://127.0.0.1/health')
            with patch.object(updater, 'command') as command:
                updater.rollback()
                command.assert_not_called()
            self.assertEqual(updater.state['state'], 'recovery_required')

    def test_feed_failure_preserves_installed_version_and_never_restarts(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for name in ('feed.json', 'trusted-keys.json', 'policy.json', 'build-lock.json'):
                (root / name).write_text('{}')
            (root / 'update-status.json').write_text('{"version":"0.1.0-dev.3","state":"current","sequence":3}')
            updater = update.Updater(root, root, 'http://127.0.0.1/health')
            with patch.object(update, 'GithubFeed', side_effect=update.FeedError('feed_access_denied')), patch.object(updater, 'restart') as restart:
                updater.run(); restart.assert_not_called()
            self.assertEqual(updater.state['version'], '0.1.0-dev.3')
            self.assertEqual(updater.state['state'], 'download_failed')
            self.assertEqual(updater.state['error'], 'feed_access_denied')

    def test_missing_trust_never_activates_and_retains_installed_version(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = update.Updater(root, root / 'trust', 'http://127.0.0.1/health')
            with patch.object(update, 'execute') as execute:
                updater.check(root / 'candidate')
                execute.assert_not_called()
            state = json.loads((root / 'update-status.json').read_text())
            self.assertEqual(state['state'], 'unconfigured')
            self.assertEqual(state['version'], '0.1.0-dev.1')

    def test_invalid_signature_is_rejected_before_docker_load(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            trust = root / 'trust'; trust.mkdir()
            candidate = root / 'candidate'; candidate.mkdir()
            (trust / 'trusted-keys.json').write_text('{}')
            (trust / 'policy.json').write_text('{"revoked_digests":[],"builder_id":"https://example.invalid/builder"}')
            (candidate / 'envelope.json').write_text('{}')
            updater = update.Updater(root, trust, 'http://127.0.0.1/health')
            with patch.object(update, 'execute') as execute:
                updater.check(candidate)
                execute.assert_not_called()
            self.assertEqual(updater.state['state'], 'rejected')

    def test_idle_denial_never_backs_up_or_restarts(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'trusted-keys.json').write_text('{}')
            (root / 'candidate').mkdir()
            updater = update.Updater(root, root, 'http://127.0.0.1/health')
            with patch.object(update, 'verify_candidate', return_value={'version': '0.1.0-dev.2', 'sequence': 2, 'images': {'web': {'reference': 'example.invalid/web@sha256:' + 'a' * 64}}}), patch.object(update, 'load_image', return_value='sha256:' + 'a' * 64), patch.object(update, 'execute', return_value=b'same-schema'), patch.object(updater, 'command', return_value={'fence': 0}) as command, patch.object(updater, 'restart') as restart:
                updater.check(root / 'candidate')
                command.assert_called_once_with('acquire')
                restart.assert_not_called()
            self.assertEqual(updater.state['state'], 'waiting_idle')

    def test_failed_rollback_keeps_maintenance_and_data(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'previous-compose.json').write_text('{"previous":true}')
            (root / 'data-evidence').write_text('retained')
            updater = update.Updater(root, root, 'http://127.0.0.1/health')
            with patch.object(updater, 'restart', side_effect=RuntimeError), patch.object(updater, 'command') as command:
                updater.rollback()
                command.assert_not_called()
            self.assertEqual(updater.state['state'], 'recovery_required')
            self.assertEqual((root / 'data-evidence').read_text(), 'retained')

    def test_interrupted_completion_never_restarts_after_maintenance_release(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            updater = update.Updater(root, root, 'http://127.0.0.1/health')
            with patch.object(updater, 'command', side_effect=KeyboardInterrupt):
                with self.assertRaises(KeyboardInterrupt):
                    updater.finish('current', version='0.1.0-dev.2', sequence=2)
            recovered = update.Updater(root, root, 'http://127.0.0.1/health')
            with patch.object(recovered, 'command', side_effect=RuntimeError('lease already released')), patch.object(recovered, 'restart') as restart:
                recovered.check(root / 'candidate')
                restart.assert_not_called()
            self.assertEqual(recovered.state['state'], 'recovery_required')
            self.assertEqual(recovered.state['version'], '0.1.0-dev.2')
            self.assertEqual(recovered.state['error'], 'maintenance_release_requires_inspection')


if __name__ == '__main__':
    unittest.main()
