"""Mock lifecycle checks never open a database or run application services."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class TestLifecycle(unittest.TestCase):
    def run_task(self, task, failure='', dirty=False, arguments=(), revision='synthetic-mock', status_failure=False, ignored=False, changed_during_run=False, artifact_collision=False, ignored_path="app/__pycache__/Probe.php", cleanup_failure=False, log_failure=False):
        with tempfile.TemporaryDirectory() as tmp:
            tmp = Path(tmp)
            fake = tmp / 'docker'
            fake.write_text('''#!/usr/bin/env python3
import json, os, sys
from pathlib import Path
state = Path(os.environ['MOCK_LOG']).parent
if sys.argv[1:3] == ['image', 'rm']:
    for tag in sys.argv[3:]:
        if not tag.startswith('-'): (state / ('removed-' + tag)).touch()
if sys.argv[1:3] == ['image', 'ls']:
    for marker in sorted(state.glob('built-*')):
        tag = marker.name.removeprefix('built-')
        if not (state / ('removed-' + tag)).exists(): print(tag)
with open(os.environ['MOCK_LOG'], 'a') as log:
    log.write(json.dumps({'project': os.environ.get('COMPOSE_PROJECT_NAME'), 'args': sys.argv[1:]}) + '\\n')
if sys.argv[1:3] == ['image', 'inspect']:
    tag = sys.argv[-1]
    if not (state / ('built-' + tag)).exists() or (state / ('removed-' + tag)).exists():
        print('Error response from daemon: No such image: ' + tag, file=sys.stderr)
        sys.exit(1)
    print('sha256:mock')
if os.environ.get('MOCK_FAILURE') == 'existing-stopped' and sys.argv[1:4] == ['container', 'ls', '-a']:
    print('synthetic-existing-container')
if sys.argv[1] == 'cp' and os.environ.get('MOCK_COLLISION') == '1':
    destination = __import__('pathlib').Path(sys.argv[-1])
    destination.mkdir(parents=True, exist_ok=True)
    (destination / 'invocation.txt').write_text('overwritten')
if 'build' in sys.argv and os.environ.get('MOCK_CHANGED') == '1':
    __import__('pathlib').Path(os.environ['MOCK_LOG']).with_name('changed').touch()
if 'build' in sys.argv:
    for service in sys.argv[sys.argv.index('build') + 1:]:
        if not service.startswith('-'): (state / ('built-' + os.environ['COMPOSE_PROJECT_NAME'] + '-' + service + ':latest')).touch()
    print('synthetic build diagnostic', file=sys.stderr)
if 'up' in sys.argv and 'web' in sys.argv:
    (state / ('built-' + os.environ['COMPOSE_PROJECT_NAME'] + '-web:latest')).touch()
if 'run' in sys.argv:
    print('synthetic diagnostic', file=sys.stderr)
    print('{"passed":true}')
if 'logs' in sys.argv:
    secrets = {name: os.environ[name] for name in ('DB_PASSWORD', 'MARIADB_ROOT_PASSWORD', 'APP_KEY', 'DB_USERNAME', 'DB_DATABASE')}
    (state / 'service-secrets.json').write_text(json.dumps(secrets))
    print('synthetic MariaDB startup error', file=sys.stderr)
    for name, value in secrets.items():
        print(name + '=' + value)
    if os.environ['MOCK_LOG_FAILURE'] == '1':
        print('synthetic incomplete service log', end='')
        sys.exit(23)
if 'down' in sys.argv and os.environ.get('MOCK_CLEANUP_FAILURE') == '1':
    sys.exit(1)
if os.environ.get('MOCK_FAILURE') and os.environ['MOCK_FAILURE'] in ' '.join(sys.argv[1:]):
    sys.exit(17)
''')
            fake.chmod(0o755)
            git = tmp / 'git'
            git.write_text("""#!/usr/bin/env python3
import fnmatch, json, os, sys
from pathlib import Path
args = sys.argv[1:]
with open(os.environ['MOCK_LOG'] + '-git', 'a') as log:
    log.write(json.dumps(args) + '\\n')
if args[0] == 'status':
    if os.environ['MOCK_STATUS_FAILURE'] == '1': sys.exit(17)
    if os.environ['MOCK_DIRTY'] == '1' or Path(os.environ['MOCK_LOG']).with_name('changed').exists(): print(' M app/Probe.php')
if args[0] == 'rev-parse' and args[1] == 'HEAD': print('synthetic-mock')
if args[0] == 'ls-files' and os.environ['MOCK_IGNORED'] == '1':
    path = os.environ['MOCK_IGNORED_PATH']
    specs = args[args.index('--') + 1:] if '--' in args else []
    if not specs or any(fnmatch.fnmatch(path, spec.removeprefix(':(glob)')) or path.startswith(spec.rstrip('/') + '/') for spec in specs): print(path)
""")
            git.chmod(0o755)
            env = dict(os.environ, PATH=f'{tmp}:{os.environ["PATH"]}',
                       MOCK_LOG=str(tmp / 'log'), MOCK_IGNORED_PATH=ignored_path, MOCK_CHANGED='1' if changed_during_run else '0', MOCK_COLLISION='1' if artifact_collision else '0', MOCK_IGNORED='1' if ignored else '0', MOCK_STATUS_FAILURE='1' if status_failure else '0', MOCK_FAILURE=failure, MOCK_DIRTY='1' if dirty else '0',
                       SOURCE_REVISION=revision, CI_ARTIFACT_ROOT=str(tmp / 'artifacts'), MOCK_CLEANUP_FAILURE='1' if cleanup_failure else '0', MOCK_LOG_FAILURE='1' if log_failure else '0')
            result = subprocess.run(['bash', 'scripts/testing/run.sh', task, *arguments], cwd=ROOT,
                                    env=env, capture_output=True, text=True)
            calls = [json.loads(line) for line in (tmp / 'log').read_text().splitlines()] if (tmp / 'log').exists() else []
            artifacts = {p.name: p.read_text() for p in (tmp / 'artifacts').rglob('*') if p.is_file()}
            invocation = list((tmp / 'artifacts').glob('testing/*/invocation.txt'))
            self.host_invocation = invocation[0].read_text() if invocation else None
            self.artifacts = artifacts
            self.service_secrets = json.loads((tmp / 'service-secrets.json').read_text()) if (tmp / 'service-secrets.json').exists() else {}
            self.artifact_modes = [p.stat().st_mode & 0o777 for p in (tmp / 'artifacts').rglob('*') if p.is_dir() and p.name.startswith('test-')]
            return result, calls

    def test_success_and_failure_remove_resources_and_verify_cleanup(self):
        for failure, expected in [('', 0), ('run --rm', 17), ('up -d', 17), ('down --remove', 1)]:
            result, calls = self.run_task('database', failure)
            self.assertEqual(result.returncode, expected, result.stderr)
            self.assertTrue(any('down' in call['args'] for call in calls))
            for kind in ('container', 'network', 'volume'):
                self.assertTrue(any(call['args'][:2] == [kind, 'ls'] for call in calls))
            cleanup = next(i for i, call in enumerate(calls)
                           if call['args'][:2] == ['volume', 'inspect'] or 'logs' in call['args'])
            for marker in ('cleanup-start ', 'cleanup-finish '):
                self.assertEqual(sum(line.startswith(marker) for line in result.stderr.splitlines()),
                                 len(calls[cleanup:]), result.stderr)

    def test_cleanup_result_is_separate_and_preserves_payload_failure(self):
        for failure, cleanup_failure, expected in [('', False, 0), ('', True, 1), ('run --rm', True, 17)]:
            result, calls = self.run_task('unit', failure, cleanup_failure=cleanup_failure)
            self.assertEqual(result.returncode, expected, result.stderr)
            metadata = json.loads(self.artifacts['result.json'])
            self.assertEqual(metadata['cleanup_exit_code'], int(cleanup_failure))
            self.assertEqual(metadata['exit_code'], expected)

    def test_failure_probe_requires_expected_evidence_and_successful_cleanup(self):
        for cleanup_status, fixture, expected in [(0, True, 0), (1, True, 1), (0, False, 1)]:
            with self.subTest(cleanup_status=cleanup_status, fixture=fixture), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                scripts = root / 'scripts/testing'
                scripts.mkdir(parents=True)
                (scripts / 'lifecycle.sh').write_text((ROOT / 'scripts/testing/lifecycle.sh').read_text())
                project = 'test-fixture-012345abcdef'
                artifact = root / 'artifacts/testing' / project
                (artifact / 'container').mkdir(parents=True)
                (artifact / 'result.json').write_text(json.dumps({'exit_code': 1, 'cleanup_exit_code': cleanup_status}, separators=(',', ':')))
                (artifact / 'container/junit.xml').write_text('<testcase name="test_controlled_failure"><failure>Expected lifecycle failure probe.</failure></testcase>' if fixture else '')
                runner = scripts / 'run.sh'
                runner.write_text(f'#!/bin/sh\necho "Task unit uses disposable project {project}"\nexit 1\n')
                runner.chmod(0o755)
                result = subprocess.run(['bash', str(scripts / 'lifecycle.sh'), '1/3'], cwd=root,
                                        env=dict(os.environ, CI_ARTIFACT_ROOT=str(root / 'artifacts')), capture_output=True, text=True)
                self.assertEqual(result.returncode, expected, result.stdout + result.stderr)

    def test_cancellation_requires_successful_cleanup_metadata(self):
        for cleanup_status, expected in [(0, 0), (1, 1)]:
            with self.subTest(cleanup_status=cleanup_status), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                scripts = root / 'scripts/testing'
                scripts.mkdir(parents=True)
                (scripts / 'cancellation.sh').write_text((ROOT / 'scripts/testing/cancellation.sh').read_text())
                runner = scripts / 'run.sh'
                runner.write_text('''#!/usr/bin/env bash
project=test-cancellation-012345abcdef
artifact="$CI_ARTIFACT_ROOT/testing/$project"
mkdir -p "$artifact"
trap 'printf "{\\"exit_code\\":143,\\"cleanup_exit_code\\":%s}\\n" "$MOCK_CLEANUP_STATUS" > "$artifact/result.json"; exit 143' TERM
echo "Task unit uses disposable project $project"
sleep 0.1
echo 'Cancellation probe ready'
while true; do sleep 0.1; done
''')
                runner.chmod(0o755)
                docker = root / 'docker'
                docker.write_text('#!/bin/sh\ncase "$*" in *com.docker.compose.service=test*) echo synthetic-probe;; esac\n')
                docker.chmod(0o755)
                env = dict(os.environ, PATH=f'{root}:{os.environ["PATH"]}',
                           CI_ARTIFACT_ROOT=str(root / 'artifacts'), MOCK_CLEANUP_STATUS=str(cleanup_status))
                result = subprocess.run(['bash', str(scripts / 'cancellation.sh')], cwd=root,
                                        env=env, capture_output=True, text=True, timeout=30)
                self.assertEqual(result.returncode, expected, result.stdout + result.stderr)

    def test_artifacts_use_a_disposable_volume_and_copy_before_cleanup(self):
        compose = (ROOT / 'compose.test.yaml').read_text()
        self.assertNotIn('${TEST_ARTIFACT_DIR', compose)
        self.assertIn('artifacts:/artifacts', compose)
        result, calls = self.run_task('unit')
        self.assertEqual(result.returncode, 0, result.stderr)
        copy = next(i for i, call in enumerate(calls) if call['args'][0] == 'cp')
        down = next(i for i, call in enumerate(calls) if 'down' in call['args'])
        self.assertLess(copy, down)

    def test_guards_run_before_database_starts(self):
        result, calls = self.run_task('database', 'run --rm')
        self.assertEqual(result.returncode, 17)
        self.assertFalse(any('up' in call['args'] for call in calls))

    def test_only_safety_guards_repeat_before_database_and_browser_setup(self):
        for task in ('database', 'browser'):
            result, calls = self.run_task(task)
            self.assertEqual(result.returncode, 0, result.stderr)
            guards = [call['args'] for call in calls if '/artifacts/guard-junit.xml' in call['args']]
            self.assertEqual(len(guards), 1)
            self.assertIn('tests/Unit/TestDatabaseGuardTest.php', guards[0])
            self.assertNotIn('--testsuite', guards[0])

    def test_application_runs_full_unit_and_feature_coverage_once_after_safety_guards(self):
        result, calls = self.run_task('application')
        self.assertEqual(result.returncode, 0, result.stderr)
        suites = [call for call in calls if 'vendor/bin/phpunit' in call['args']]
        self.assertEqual(len(suites), 2)
        self.assertIn('tests/Unit/TestDatabaseGuardTest.php', suites[0]['args'])
        self.assertIn('Unit,Feature', suites[1]['args'])
        self.assertEqual(sum('Unit,Feature' in call['args'] for call in suites), 1)
        self.assertTrue(any('up' in call['args'] for call in calls))

    def test_quality_shares_one_build_and_preserves_each_failure_and_cleanup(self):
        for failure, expected in [('', 0), ('vendor/bin/pint', 17),
                                  ('scripts/testing/syntax.php', 17), ('scripts/testing/policy.php', 17)]:
            result, calls = self.run_task('quality', failure)
            self.assertEqual(result.returncode, expected, result.stderr)
            self.assertEqual(sum('build' in call['args'] for call in calls), 1)
            self.assertTrue(any('down' in call['args'] for call in calls))
            self.assertEqual(json.loads(self.artifacts['result.json'])['exit_code'], expected)
            checks = [name for name in ('format', 'syntax', 'policy')
                      if name + '.result.json' in self.artifacts]
            self.assertEqual(json.loads(self.artifacts[checks[-1] + '.result.json'])['exit_code'], expected)
            if not failure:
                self.assertEqual(checks, ['format', 'syntax', 'policy'])

    def test_database_case_diagnostics_keep_junit_and_preserve_failure_cleanup(self):
        result, calls = self.run_task('database', '--testsuite Database')
        self.assertEqual(result.returncode, 17, result.stdout + result.stderr)
        command = next(call['args'] for call in calls if 'Database' in call['args'])
        self.assertIn('--debug', command)
        self.assertIn('/artifacts/junit.xml', command)
        metadata = json.loads(self.artifacts['result.json'])
        self.assertEqual(metadata['exit_code'], 17)
        self.assertEqual(metadata['cleanup_exit_code'], 0)
        self.assertTrue(any('down' in call['args'] for call in calls))

    def test_startup_failure_prints_redacted_service_logs_before_cleanup(self):
        for log_failure, cleanup_failure in ((False, False), (True, False), (False, True)):
            with self.subTest(log_failure=log_failure, cleanup_failure=cleanup_failure):
                result, calls = self.run_task('database', 'up -d', log_failure=log_failure, cleanup_failure=cleanup_failure)
                self.assertEqual(result.returncode, 17)
                self.assertIn('synthetic MariaDB startup error', result.stderr)
                self.assertIn('synthetic MariaDB startup error', self.artifacts['services.log'])
                if log_failure:
                    self.assertIn('synthetic incomplete service log', result.stderr)
                for name in self.service_secrets:
                    self.assertIn(name + '=[REDACTED]', result.stderr)
                    self.assertIn(name + '=[REDACTED]', self.artifacts['services.log'])
                captured = result.stdout + result.stderr + ''.join(self.artifacts.values())
                self.assertTrue(all(value not in captured for value in self.service_secrets.values()), 'Generated service credentials were retained or printed.')
                metadata = json.loads(self.artifacts['result.json'])
                self.assertEqual(metadata['exit_code'], 17)
                self.assertEqual(metadata['cleanup_exit_code'], int(cleanup_failure))
                logs = next(i for i, call in enumerate(calls) if 'logs' in call['args'])
                down = next(i for i, call in enumerate(calls) if 'down' in call['args'])
                self.assertLess(logs, down)
                self.assertFalse(any('Database' in call['args'] for call in calls))

    def test_success_does_not_collect_or_print_service_logs(self):
        result, calls = self.run_task('database')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(any('logs' in call['args'] for call in calls))
        self.assertNotIn('services.log', self.artifacts)

    def test_repeat_invocations_have_distinct_names(self):
        projects = [self.run_task('unit')[1][0]['project'] for _ in range(2)]
        self.assertNotEqual(*projects)
        for project in projects:
            self.assertRegex(project, r'^test-[a-z0-9-]+-[a-f0-9]{12}$')
            self.assertLessEqual(len(project), 63)

    def test_stopped_existing_container_blocks_provisioning_without_cleanup(self):
        result, calls = self.run_task('database', 'existing-stopped')
        self.assertEqual(result.returncode, 1)
        self.assertFalse(any('build' in call['args'] or 'up' in call['args'] or 'down' in call['args'] for call in calls))

    def test_failed_guards_keep_output_without_starting_database(self):
        result, calls = self.run_task('database', 'run --rm')
        self.assertEqual(result.returncode, 17)
        self.assertIn('synthetic diagnostic', self.artifacts['guard.log'])
        self.assertTrue(any('/artifacts/guard-junit.xml' in call['args'] for call in calls))
        self.assertFalse(any('up' in call['args'] for call in calls))

    def test_compose_stderr_does_not_contaminate_json_output(self):
        result, calls = self.run_task('policy')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(self.artifacts['output.log']), {'passed': True})
        self.assertIn('synthetic diagnostic', self.artifacts['command.stderr.log'])
        self.assertIn('source_dirty', json.loads(self.artifacts['result.json']))

    def test_dirty_tree_results_are_not_labeled_as_clean_commit_evidence(self):
        for dirty in (False, True):
            result, calls = self.run_task('unit', dirty=dirty)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertIs(json.loads(self.artifacts['result.json'])['source_dirty'], dirty)

    def test_focused_invocation_is_recorded_in_evidence(self):
        result, calls = self.run_task('test', arguments=('--filter', 'HealthTest'))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('test --filter HealthTest', self.artifacts['invocation.txt'])
        self.assertTrue(any('--filter' in call['args'] for call in calls))

    def test_unrelated_revision_override_is_rejected_before_docker(self):
        result, calls = self.run_task('unit', revision='deadbeef')
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(calls, [])

    def test_failed_git_status_is_unknown_evidence(self):
        result, calls = self.run_task('unit', status_failure=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIsNone(json.loads(self.artifacts['result.json'])['source_dirty'])

    def test_host_artifact_directory_is_private(self):
        result, calls = self.run_task('unit')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.artifact_modes, [0o700])

    def test_build_failure_keeps_diagnostics_without_starting_database(self):
        result, calls = self.run_task('database', 'build test')
        self.assertEqual(result.returncode, 17)
        self.assertIn('synthetic build diagnostic', self.artifacts['build.log'])
        self.assertFalse(any('up' in call['args'] for call in calls))

    def test_lifecycle_waits_for_both_database_probes_after_failure(self):
        for failed_probe in ('DatabaseLifecycleTest', 'CoordinationTest'):
            with self.subTest(failed_probe=failed_probe), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                scripts = root / 'scripts/testing'
                scripts.mkdir(parents=True)
                (scripts / 'lifecycle.sh').write_text((ROOT / 'scripts/testing/lifecycle.sh').read_text())
                runner = scripts / 'run.sh'
                runner.write_text("#!/bin/sh\ncase $1 in\nunit) exit 1;;\ndatabase) case $* in *" + failed_probe + "*) exit 17;; *) sleep 1; touch second-complete;; esac;;\nesac\n")
                runner.chmod(0o755)
                process = subprocess.Popen(['bash', str(scripts / 'lifecycle.sh'), '2/3'], cwd=root,
                                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
                self.assertEqual(process.wait(timeout=30), 17)
                self.assertTrue((root / 'second-complete').exists(), 'The successful probe was not reaped before failure.')

    def test_browser_arguments_and_all_built_images_are_accounted_for(self):
        result, calls = self.run_task('browser', arguments=('--grep', 'shell'))
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(any(call['args'][-6:] == ['npm', 'run', 'test:browser', '--', '--grep', 'shell'] for call in calls))
        removals = [call['args'][2:] for call in calls if call['args'][:2] == ['image', 'rm']]
        self.assertTrue(all('--no-prune' in arguments for arguments in removals))
        removed = [image.rsplit(':', 1)[0] for arguments in removals for image in arguments if not image.startswith('-')]
        for service in ('test', 'web', 'browser'):
            self.assertTrue(any(image.endswith('-' + service) for image in removed))

    def test_ignored_source_inputs_are_not_clean_commit_evidence(self):
        result, calls = self.run_task('unit', ignored=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(json.loads(self.artifacts['result.json'])['source_dirty'])

    def test_ignored_build_context_inputs_are_not_clean_commit_evidence(self):
        for path in ['docs/probe.md', 'docker/probe.conf']:
            result, calls = self.run_task('unit', ignored=True, ignored_path=path)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertTrue(json.loads(self.artifacts['result.json'])['source_dirty'], path)

    def test_container_export_cannot_replace_host_invocation_evidence(self):
        result, calls = self.run_task('unit', artifact_collision=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('run.sh unit', self.host_invocation)
        self.assertNotEqual('overwritten', self.host_invocation)

    def test_source_changed_during_build_is_not_clean_commit_evidence(self):
        result, calls = self.run_task('unit', changed_during_run=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(json.loads(self.artifacts['result.json'])['source_dirty'])

    def test_guard_probes_do_not_start_database(self):
        for task in ('unit', 'health', 'format', 'analyse'):
            result, calls = self.run_task(task)
            self.assertEqual(result.returncode, 0)
            self.assertFalse(any('up' in call['args'] for call in calls))


if __name__ == '__main__':
    unittest.main()
