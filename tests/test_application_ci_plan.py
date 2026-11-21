"""The fleet plan consumes existing application commands and retains evidence."""
import json
import os
import re
import subprocess
import tempfile
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[1]


class ApplicationPlan(unittest.TestCase):
    def test_plan_contains_canonical_tasks_and_deterministic_counts(self):
        tasks = {task['id']: task for task in json.loads((ROOT / 'scripts/ci/plan.json').read_text())['tasks']}
        expected = {'repository-contract': 8, 'application': 1, 'database': 30,
                    'quality': 1, 'analyse': 1,
                    'security': 1, 'browser': 5, 'containers': 4, 'lifecycle': 3}
        self.assertEqual({key: task['shards'] for key, task in tasks.items()}, expected)
        for task in tasks.values():
            self.assertIn('full', task['groups'])
            self.assertLessEqual(task['estimated_minutes_per_shard'], 4)

    def test_database_adapter_accepts_every_new_shard_and_rejects_obsolete_totals(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            timeout = directory / 'timeout'
            timeout.write_text('#!/bin/sh\nprintf "%s\\n" "$*" >> "$MOCK_PAYLOAD"\n')
            timeout.chmod(0o755)
            git = directory / 'git'
            git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo database-adapter-probe; fi\n')
            git.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       CI_ARTIFACT_ROOT=str(directory / 'artifacts'), MOCK_PAYLOAD=str(directory / 'payload'),
                       SOURCE_REVISION='database-adapter-probe')
            for index in range(1, 31):
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'database', '--shard', f'{index}/30'],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(len((directory / 'payload').read_text().splitlines()), 30)
            for shard in ('1/6', '1/24', '31/30', '0/30'):
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'database', '--shard', shard],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, 64, result.stdout + result.stderr)
            self.assertEqual(len((directory / 'payload').read_text().splitlines()), 30)

    def test_browser_adapter_partitions_tests_and_rejects_obsolete_totals(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            timeout = directory / 'timeout'
            timeout.write_text('#!/bin/sh\nprintf "%s\\n" "$*" >> "$MOCK_PAYLOAD"\n')
            timeout.chmod(0o755)
            git = directory / 'git'
            git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo browser-adapter-probe; fi\n')
            git.chmod(0o755)
            date = directory / 'date'
            date.write_text('#!/bin/sh\necho 1025\n')
            date.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       CI_ARTIFACT_ROOT=str(directory / 'artifacts'), MOCK_PAYLOAD=str(directory / 'payload'),
                       SOURCE_REVISION='browser-adapter-probe', CI_HELPER_STARTED='1000')
            for index in range(1, 6):
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'browser', '--shard', f'{index}/5'],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            calls = (directory / 'payload').read_text().splitlines()
            self.assertEqual(len(calls), 5)
            for index, call in enumerate(calls, 1):
                self.assertEqual(call, '--signal=TERM --kill-after=5s 160s '
                                 f'./scripts/testing/run.sh browser --fully-parallel --shard {index}/5')
            results = [json.loads(path.read_text()) for path in (directory / 'artifacts/ci').glob('*/result.json')]
            self.assertEqual({result['shard'] for result in results}, {'1/5', '2/5', '3/5', '4/5', '5/5'})
            self.assertTrue(all(result['duration_seconds'] == 25 and result['exit_code'] == 0 for result in results))
            for shard in ('1/1', '1/2', '1/3', '6/5', '0/5'):
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'browser', '--shard', shard],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, 64, result.stdout + result.stderr)
            self.assertEqual(len((directory / 'payload').read_text().splitlines()), 5)

    def test_payload_timeout_is_failing_and_retains_result(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            timeout = directory / 'timeout'
            timeout.write_text('#!/bin/sh\nexit 124\n')
            timeout.chmod(0o755)
            git = directory / 'git'
            git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo timeout-probe; fi\n')
            git.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='timeout-probe')
            result = subprocess.run(['bash', 'scripts/ci/run.sh', 'format', '--shard', '1/1'],
                                    cwd=ROOT, env=env, capture_output=True, text=True)
            self.assertEqual(result.returncode, 124, result.stderr)
            artifacts = list((directory / 'artifacts/ci').glob('*/result.json'))
            self.assertEqual(len(artifacts), 1)
            recorded = json.loads(artifacts[0].read_text())
            self.assertEqual(recorded['exit_code'], 124)
            self.assertEqual(recorded['revision'], 'timeout-probe')

    def test_unrelated_revision_override_is_rejected_before_payload(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            timeout = directory / 'timeout'
            timeout.write_text('#!/bin/sh\ntouch "$MOCK_PAYLOAD"\nexit 124\n')
            timeout.chmod(0o755)
            git = directory / 'git'
            git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo timeout-probe; fi\n')
            git.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='deadbeef',
                       MOCK_PAYLOAD=str(directory / 'payload'))
            result = subprocess.run(['bash', 'scripts/ci/run.sh', 'format', '--shard', '1/1'],
                                    cwd=ROOT, env=env, capture_output=True, text=True)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn('SOURCE_REVISION does not match', result.stderr)
            self.assertFalse((directory / 'payload').exists())

    def test_shared_deadline_reserves_cleanup_and_verification_after_checkout(self):
        cases = ((None, 1000, 0, 225), ('1000', 1025, 0, 160),
                 ('1000', 1184, 0, 1), ('1000', 1185, 124, None),
                 ('1000', 1186, 124, None), ('1200', 1000, 64, None),
                 ('not-a-clock', 1000, 64, None))
        for inherited, now, expected, budget in cases:
            with self.subTest(inherited=inherited, now=now), tempfile.TemporaryDirectory() as directory:
                directory = Path(directory)
                commands = {
                    'date': '#!/bin/sh\necho "$MOCK_NOW"\n',
                    'git': '#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo clock-probe; fi\n',
                    'timeout': '#!/bin/sh\nprintf "%s\\n" "$*" >> "$MOCK_PAYLOAD"\n',
                }
                for name, content in commands.items():
                    command = directory / name
                    command.write_text(content)
                    command.chmod(0o755)
                env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                           CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='clock-probe',
                           MOCK_NOW=str(now), MOCK_PAYLOAD=str(directory / 'payload'))
                env.pop('CI_HELPER_STARTED', None)
                if inherited is not None:
                    env['CI_HELPER_STARTED'] = inherited
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'format', '--shard', '1/1'],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, expected, result.stdout + result.stderr)
                payload = directory / 'payload'
                if budget is None:
                    self.assertFalse(payload.exists())
                else:
                    self.assertIn(f'--kill-after=5s {budget}s ', payload.read_text())
                    if inherited is not None:
                        self.assertEqual(now - int(inherited) + budget + 5 + 35 + 5, 230)
                        self.assertEqual(now - int(inherited) + budget + 40, 225)
                artifacts = list((directory / 'artifacts/ci').glob('*/result.json'))
                if expected != 64:
                    self.assertEqual(len(artifacts), 1)
                    self.assertEqual(json.loads(artifacts[0].read_text())['exit_code'], expected)

    def test_concurrent_lifecycle_propagates_either_probe_failure(self):
        for failing_probe in ('DatabaseLifecycleTest', 'CoordinationTest'):
            with self.subTest(probe=failing_probe), tempfile.TemporaryDirectory() as directory:
                directory = Path(directory)
                scripts = directory / 'scripts/testing'
                scripts.mkdir(parents=True)
                (scripts / 'lifecycle.sh').write_text((ROOT / 'scripts/testing/lifecycle.sh').read_text())
                runner = scripts / 'run.sh'
                runner.write_text('#!/bin/sh\ncase "$*" in *' + failing_probe + '*) exit 7;; esac\nexit 0\n')
                runner.chmod(0o755)
                result = subprocess.run(['bash', str(scripts / 'lifecycle.sh'), '2/3'],
                                        capture_output=True, text=True, timeout=10)
                self.assertEqual(result.returncode, 7, result.stdout + result.stderr)

    def test_timeout_reaps_registered_nested_projects_after_payload_termination(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            timeout = directory / 'timeout'
            timeout.write_text("#!/bin/sh\ncase $* in *reap.sh*) exec bash scripts/testing/reap.sh \"$CI_RESOURCE_REGISTRY\";; esac\nprintf '%s\\n' test-timeout-012345abcdef > \"$CI_RESOURCE_REGISTRY\"\nexit 124\n")
            timeout.chmod(0o755)
            docker = directory / 'docker'
            docker.write_text('''#!/bin/sh
echo "$*" >> "$MOCK_LOG"
case $1-$2 in
  container-ls|network-ls|volume-ls)
    if [ ! -f "$MOCK_STATE-$1" ]; then printf 'owned-%s-one\\nowned-%s-two\\n' "$1" "$1"; fi;;
  image-inspect)
    for tag; do :; done
    if [ "$tag" = test-timeout-012345abcdef-test:latest ] && [ ! -f "$MOCK_STATE-image" ]; then
      echo sha256:mock
    else echo "Error response from daemon: No such image: $tag" >&2; exit 1; fi;;
  *-rm) touch "$MOCK_STATE-$1";;
esac
''')
            docker.chmod(0o755)
            git = directory / 'git'
            git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo timeout-probe; fi\n')
            git.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='timeout-probe',
                       MOCK_LOG=str(directory / 'log'), MOCK_STATE=str(directory / 'state'))
            result = subprocess.run(['bash', 'scripts/ci/run.sh', 'format', '--shard', '1/1'],
                                    cwd=ROOT, env=env, capture_output=True, text=True)
            self.assertEqual(result.returncode, 124, result.stderr)
            calls = (directory / 'log').read_text() if (directory / 'log').exists() else ''
            for kind in ('container', 'network', 'volume', 'image'):
                self.assertIn(kind + ' rm', calls)
            self.assertIn('label=com.docker.compose.project=test-timeout-012345abcdef', calls)
            artifact = next((directory / 'artifacts/ci').glob('*/result.json'))
            cleanup = (artifact.parent / 'cleanup.log').read_text()
            for marker in ('cleanup-start ', 'cleanup-finish '):
                self.assertEqual(sum(line.startswith(marker) for line in cleanup.splitlines()),
                                 len(calls.splitlines()), cleanup)
            for line in cleanup.splitlines():
                if line.startswith('cleanup-'):
                    self.assertRegex(line, r'^cleanup-(?:start|finish) time=\S+ operation=[a-z-]+ resource=[A-Za-z0-9_.:/,@-]+(?: elapsed_seconds=\d+ exit_code=\d+)?$')

    def test_failed_git_status_records_unknown_cleanliness(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            for name, content in {
                'timeout': '#!/bin/sh\nexit 124\n',
                'git': '#!/bin/sh\nif [ "$1" = status ]; then exit 7; fi\nif [ "$2" = HEAD ]; then echo timeout-probe; fi\n',
            }.items():
                script = directory / name
                script.write_text(content)
                script.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='timeout-probe')
            result = subprocess.run(['bash', 'scripts/ci/run.sh', 'format', '--shard', '1/1'],
                                    cwd=ROOT, env=env, capture_output=True, text=True)
            self.assertEqual(result.returncode, 124, result.stderr)
            artifact = next((directory / 'artifacts/ci').glob('*/result.json'))
            self.assertIsNone(json.loads(artifact.read_text())['source_dirty'])

    def test_source_changes_during_payload_are_not_clean_commit_evidence(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            for name, content in {
                'timeout': '#!/bin/sh\ntouch "$MOCK_STATE"\nexit 124\n',
                'git': '#!/bin/sh\nif [ "$1" = status ] && [ -f "$MOCK_STATE" ]; then echo " M app/Probe.php"; fi\nif [ "$2" = HEAD ]; then echo timeout-probe; fi\n',
            }.items():
                script = directory / name
                script.write_text(content)
                script.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='timeout-probe',
                       MOCK_STATE=str(directory / 'changed'))
            result = subprocess.run(['bash', 'scripts/ci/run.sh', 'format', '--shard', '1/1'],
                                    cwd=ROOT, env=env, capture_output=True, text=True)
            self.assertEqual(result.returncode, 124, result.stderr)
            artifact = next((directory / 'artifacts/ci').glob('*/result.json'))
            self.assertTrue(json.loads(artifact.read_text())['source_dirty'])

    def test_repository_build_retains_diagnostics_and_failure(self):
        for status in (17, 124):
            with self.subTest(status=status), tempfile.TemporaryDirectory() as directory:
                directory = Path(directory)
                docker = directory / 'docker'
                docker.write_text('#!/bin/sh\ncase "$*" in *"build test"*) echo synthetic-build-stdout; echo synthetic-build-stderr >&2; exit "$MOCK_BUILD_STATUS";; *"down --remove"*) exit 1;; esac\n')
                docker.chmod(0o755)
                git = directory / 'git'
                git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo build-probe; fi\n')
                git.chmod(0o755)
                env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                           CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='build-probe',
                           MOCK_BUILD_STATUS=str(status))
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'repository-contract', '--shard', '1/8'],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, status, result.stdout + result.stderr)
                artifact = next((directory / 'artifacts/ci').glob('*/result.json'))
                self.assertEqual(json.loads(artifact.read_text())['exit_code'], status)
                build = artifact.parent / 'build.log'
                self.assertTrue(build.is_file(), 'Docker build diagnostics were not retained')
                self.assertIn('synthetic-build-stdout', build.read_text())
                self.assertIn('synthetic-build-stderr', build.read_text())
                self.assertFalse((artifact.parent / 'output.log').exists())

    def test_repository_cleanup_failure_reports_diagnostics_and_preserves_payload_exit(self):
        for payload_status, cleanup_status in ((0, 17), (0, 124), (19, 17), (19, 124)):
            with self.subTest(payload_status=payload_status, cleanup_status=cleanup_status), tempfile.TemporaryDirectory() as directory:
                directory = Path(directory)
                timeout = directory / 'timeout'
                timeout.write_text('''#!/bin/sh
case "$*" in
  *cleanup-repository.sh*)
    echo synthetic-repository-cleanup-error >&2
    exit "$MOCK_CLEANUP_STATUS";;
  *"build test"*) exit 0;;
esac
echo synthetic-repository-payload
exit "$MOCK_PAYLOAD_STATUS"
''')
                timeout.chmod(0o755)
                docker = directory / 'docker'
                docker.write_text('#!/bin/sh\nexit 0\n')
                docker.chmod(0o755)
                git = directory / 'git'
                git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo cleanup-probe; fi\n')
                git.chmod(0o755)
                env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                           CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='cleanup-probe',
                           MOCK_PAYLOAD_STATUS=str(payload_status), MOCK_CLEANUP_STATUS=str(cleanup_status))
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'repository-contract', '--shard', '4/8'],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, payload_status or 1, result.stdout + result.stderr)
                self.assertIn('synthetic-repository-cleanup-error', result.stderr)
                self.assertIn(f'command exit {cleanup_status}', result.stderr)
                artifact = next((directory / 'artifacts/ci').glob('*/result.json'))
                recorded = json.loads(artifact.read_text())
                self.assertEqual(recorded['exit_code'], payload_status or 1)
                self.assertEqual(recorded['cleanup_exit_code'], 1)
                self.assertIn('synthetic-repository-cleanup-error', (artifact.parent / 'cleanup.log').read_text())

    def test_repository_cleanup_times_each_docker_call_even_after_failure(self):
        with tempfile.TemporaryDirectory() as directory:
            directory = Path(directory)
            docker = directory / 'docker'
            docker.write_text('''#!/bin/sh
printf '%s\\n' "$*" >> "$MOCK_LOG"
case "$*" in
  *"down --remove"*) echo synthetic-docker-cleanup-error >&2; exit 17;;
  "image inspect "*)
    for tag; do :; done
    echo "Error response from daemon: No such image: $tag" >&2
    exit 1;;
esac
''')
            docker.chmod(0o755)
            env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                       COMPOSE_PROJECT_NAME='ci-cleanup-012345abcdef', MOCK_LOG=str(directory / 'docker.log'))
            result = subprocess.run(['bash', 'scripts/ci/cleanup-repository.sh'],
                                    cwd=ROOT, env=env, capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
            self.assertIn('synthetic-docker-cleanup-error', result.stderr)
            self.assertIn('exit_code=17', result.stderr)
            calls = (directory / 'docker.log').read_text().splitlines()
            self.assertEqual(len(calls), 9)
            for marker in ('cleanup-start ', 'cleanup-finish '):
                self.assertEqual(sum(line.startswith(marker) for line in result.stderr.splitlines()), len(calls), result.stderr)

    def test_both_termination_graces_and_job_overheads_fit_five_minutes(self):
        runner = (ROOT / 'scripts/ci/run.sh').read_text()
        payload = int(re.search(r'^payload_limit=(\d+)$', runner, re.M).group(1))
        cleanup = int(re.search(r'--kill-after=5s (\d+)s ./scripts/testing/reap.sh', runner).group(1))
        self.assertLessEqual(payload + cleanup + 5 + 5 + 30, 300)

    def test_task_results_and_local_verification_are_required(self):
        runner = (ROOT / 'scripts/ci/run.sh').read_text()
        self.assertIn('result.json', runner)
        self.assertIn('duration_seconds', runner)
        self.assertIn('CI_FLEET_SHARD_INDEX', runner)
        self.assertNotIn('max-parallel', (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text())
        self.assertIn('--task "$TASK" --shard "$SHARD"', (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text())
        self.assertNotIn('upload-artifact', (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text())
        self.assertIn('if: ${{ !cancelled() &&', (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text())

    def test_slow_cleanup_preserves_payload_result_within_job_budget(self):
        for payload_status, cleanup_status in ((0, 0), (17, 0), (0, 124), (17, 124)):
            with self.subTest(payload_status=payload_status, cleanup_status=cleanup_status), tempfile.TemporaryDirectory() as directory:
                directory = Path(directory)
                timeout = directory / 'timeout'
                timeout.write_text('''#!/bin/sh
case "$*" in
  *reap.sh*)
    budget=${3%s}
    if [ "$budget" -lt 25 ]; then echo 'cleanup deadline expired' >&2; exit 124; fi
    [ "$budget" -le 35 ] || exit 17
    echo 'cleanup probe finished'
    exit "$MOCK_CLEANUP_STATUS";;
esac
printf '%s\\n' test-slow-012345abcdef > "$CI_RESOURCE_REGISTRY"
exit "$MOCK_PAYLOAD_STATUS"
''')
                timeout.chmod(0o755)
                git = directory / 'git'
                git.write_text('#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo cleanup-probe; fi\n')
                git.chmod(0o755)
                env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                           CI_ARTIFACT_ROOT=str(directory / 'artifacts'), SOURCE_REVISION='cleanup-probe',
                           MOCK_PAYLOAD_STATUS=str(payload_status), MOCK_CLEANUP_STATUS=str(cleanup_status))
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'format', '--shard', '1/1'],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                expected = payload_status or (1 if cleanup_status else 0)
                self.assertEqual(result.returncode, expected, result.stdout + result.stderr)
                artifact = next((directory / 'artifacts/ci').glob('*/result.json'))
                self.assertEqual(json.loads(artifact.read_text())['exit_code'], expected)
                self.assertIn('cleanup probe finished', (artifact.parent / 'cleanup.log').read_text())
                if cleanup_status:
                    self.assertIn('cleanup failed', result.stderr)

    def test_empty_projects_fit_cleanup_budget_with_slow_docker_queries(self):
        for projects, seconds_per_query in ((1, 6), (2, 3)):
            with self.subTest(projects=projects), tempfile.TemporaryDirectory() as directory:
                directory = Path(directory)
                registry = directory / 'projects.txt'
                registry.write_text(''.join(f'test-latency-{i}-012345abcdef\n' for i in range(projects)))
                docker = directory / 'docker'
                docker.write_text('''#!/usr/bin/env python3
import os, sys
from pathlib import Path
state = Path(os.environ['MOCK_ELAPSED'])
elapsed = int(state.read_text()) if state.exists() else 0
elapsed += 1 if sys.argv[1:3] == ['image', 'inspect'] else int(os.environ['MOCK_QUERY_SECONDS'])
state.write_text(str(elapsed))
if elapsed > 35:
    print('simulated cleanup deadline exceeded', file=sys.stderr)
    sys.exit(124)
if sys.argv[1:3] == ['image', 'inspect']:
    print('Error response from daemon: No such image: ' + sys.argv[-1], file=sys.stderr)
    sys.exit(1)
if sys.argv[2] != 'ls':
    sys.exit('empty projects must not trigger removal')
''')
                docker.chmod(0o755)
                env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}',
                           MOCK_ELAPSED=str(directory / 'elapsed'), MOCK_QUERY_SECONDS=str(seconds_per_query))
                result = subprocess.run(['bash', 'scripts/testing/reap.sh', str(registry)],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertLessEqual(int((directory / 'elapsed').read_text()), 35)

    def test_reaper_reuses_only_matching_successful_canonical_cleanup(self):
        for namespace, revision, cleanup_status, expected_queries in [(namespace, revision, status, queries) for namespace in ('testing', 'containers') for revision, status, queries in [('cleanup-probe', 0, 0), ('other-revision', 0, 16), ('cleanup-probe', 1, 16)]]:
            with self.subTest(revision=revision, cleanup_status=cleanup_status), tempfile.TemporaryDirectory() as directory:
                directory = Path(directory)
                registry = directory / 'projects.txt'
                projects = ['test-verified-0-012345abcdef', 'test-verified-1-012345abcdef']
                registry.write_text('\n'.join(projects) + '\n')
                for project in projects:
                    artifact = directory / 'artifacts' / namespace / project
                    artifact.mkdir(parents=True)
                    (artifact / 'result.json').write_text(json.dumps({'revision': revision, 'cleanup_exit_code': cleanup_status}, separators=(',', ':')))
                docker = directory / 'docker'
                docker.write_text('''#!/bin/sh
printf '%s\\n' "$*" >> "$MOCK_LOG"
if [ "$1-$2" = image-inspect ]; then
  for tag; do :; done
  echo "Error response from daemon: No such image: $tag" >&2
  exit 1
fi
''')
                docker.chmod(0o755)
                env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}', SOURCE_REVISION='cleanup-probe',
                           CI_ARTIFACT_ROOT=str(directory / 'artifacts'), MOCK_LOG=str(directory / 'docker.log'))
                result = subprocess.run(['bash', 'scripts/testing/reap.sh', str(registry)],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                queries = (directory / 'docker.log').read_text().splitlines() if (directory / 'docker.log').exists() else []
                self.assertEqual(len(queries), expected_queries)

    def test_container_shards_route_queue_persistence_and_proxy_checks(self):
        for index, mode in enumerate(('runtime', 'persistence', 'proxy-recovery', 'backup-restore'), 1):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as directory:
                directory = Path(directory)
                for name, source in {
                    'git': '#!/bin/sh\nif [ "$1" = rev-parse ] && [ "$2" = HEAD ]; then echo routing-probe; fi\n',
                    'timeout': '#!/bin/sh\nprintf "%s\\n" "$*" > "$MOCK_PAYLOAD"\n',
                }.items():
                    script = directory / name
                    script.write_text(source)
                    script.chmod(0o755)
                env = dict(os.environ, PATH=f'{directory}:{os.environ["PATH"]}', SOURCE_REVISION='routing-probe',
                           CI_ARTIFACT_ROOT=str(directory / 'artifacts'), MOCK_PAYLOAD=str(directory / 'payload'))
                result = subprocess.run(['bash', 'scripts/ci/run.sh', 'containers', '--shard', f'{index}/4'],
                                        cwd=ROOT, env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertIn(f'./scripts/testing/containers.sh {mode}', (directory / 'payload').read_text())


if __name__ == '__main__':
    unittest.main()
