"""The helper migration keeps fleet routing, isolation and trusted inputs."""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class HelperMigrationTests(unittest.TestCase):
    def test_all_jobs_use_fleet_and_five_minute_limit(self):
        for name, count in [('ci-fleet-experimental.yml', 4), ('conventional-commits.yml', 2)]:
            with self.subTest(workflow=name):
                workflow = (ROOT / '.github/workflows' / name).read_text()
                runners = ['docker-ci'] * count
                if name == 'ci-fleet-experimental.yml':
                    runners[-1] = "${{ github.event_name == 'pull_request' && github.event.pull_request.head.repo.full_name != github.repository && 'ubuntu-latest' || 'docker-ci' }}"
                self.assertEqual(re.findall(r'^    runs-on: (.+)$', workflow, re.M), runners)
                self.assertEqual(workflow.count('timeout-minutes: 5'), count)
                self.assertNotIn('actions/setup-python', workflow)
                self.assertNotIn('max-parallel', workflow)
                self.assertIn('cancel-in-progress: true', workflow)
                self.assertIn('github.event.pull_request.number || github.ref', workflow)

    def test_forks_receive_failure_before_checkout_on_a_hosted_runner(self):
        full = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        conventional = (ROOT / '.github/workflows/conventional-commits.yml').read_text()
        gate = full.split('  gate:\n', 1)[1]
        header, steps = gate.split('    steps:\n', 1)
        fork = "github.event_name == 'pull_request' && github.event.pull_request.head.repo.full_name != github.repository"
        self.assertIn('    if: ${{ always() &&', header)
        self.assertIn("runs-on: ${{ " + fork + " && 'ubuntu-latest' || 'docker-ci' }}", header)
        first = steps.split('      - name:', 2)[1]
        self.assertIn('Reject fork pull request', first)
        self.assertIn('if: ' + fork, first)
        import os
        import subprocess
        import tempfile
        import textwrap
        command = textwrap.dedent(first.split('        run: |\n', 1)[1])
        with tempfile.TemporaryDirectory() as directory:
            result = subprocess.run(['bash', '-e', '-c', command], cwd=directory,
                                    env={'PATH': os.environ['PATH']}, capture_output=True, text=True)
            self.assertEqual(result.returncode, 1)
            self.assertIn('Trusted full validation is unavailable for fork pull requests', result.stderr)
            self.assertEqual(list(Path(directory).iterdir()), [])
        self.assertNotIn('actions/upload-artifact', gate)
        commits = conventional.split('  validate-commits:\n', 1)[1].split('    steps:\n', 1)[0]
        self.assertIn("if: github.event_name == 'pull_request' && github.event.pull_request.head.repo.full_name == github.repository", commits)
        self.assertIn('runs-on: docker-ci', commits)

    def test_project_helper_has_no_host_runtime_or_bind_mounts(self):
        for name in ('ci-fleet-experimental.yml', 'conventional-commits.yml'):
            workflow = (ROOT / '.github/workflows' / name).read_text()
            with self.subTest(workflow=name):
                self.assertIn('CI_PYTHON: |', workflow)
                for isolation in ('--network', '--read-only', '--cap-drop all',
                                  '--security-opt no-new-privileges', '--user 65534:65534',
                                  '--tmpfs', '--name', '--label', '--rm',
                                  'python:3.12.11-slim-bookworm@sha256:519591d6871b7bc437060736b9f7456b8731f1499a57e22e6c285135ae657bf7'):
                    self.assertIn(isolation, workflow)
                self.assertNotRegex(workflow, re.compile(r'^          (python3|gh) ', re.M))
                self.assertNotIn('--mount', workflow)
                self.assertNotIn('--volume', workflow.split('docker run', 1)[1].split(' sh -c ', 1)[0])
                self.assertIn('trap cleanup EXIT', workflow)
                self.assertIn('225', workflow)
                self.assertIn('35s', workflow)
                self.assertIn('--kill-after=5s', workflow)
                self.assertIn('cleanup_exit_code', workflow)

    def test_shard_remains_offline_and_gate_uses_extracted_verifier(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        self.assertIn('git show "$trusted_revision:scripts/ci/gate.py"', workflow)
        self.assertIn('git show "$trusted_revision:scripts/ci/plan.json"', workflow)
        self.assertIn('CI_HELPER_NETWORK=bridge', workflow)
        self.assertIn('CI_HELPER_TOKEN', workflow)
        self.assertIn('scripts/ci/gate.py --artifacts gate-artifacts', workflow)
        self.assertIn('scripts/ci/gate.py --github-repository "$GITHUB_REPOSITORY"', workflow)
        self.assertIn('checks: read', workflow)
        self.assertNotIn('gh api', workflow)

# Replay Docker's transport and failure behavior without requiring a local daemon.
FAKE_DOCKER = r'''#!/usr/bin/env python3
import os, subprocess, sys, tempfile
from pathlib import Path
args = sys.argv[1:]
if args[:2] == ['container', 'inspect']:
    if os.environ.get('FAKE_DAEMON_ERROR'):
        sys.exit('Cannot connect to the Docker daemon')
    if os.environ.get('FAKE_COLLISION'):
        if '--format' in args:
            print('belongs-to-another-job')
            sys.exit(0)
        print('[{"Id":"unrelated"}]')
        sys.exit(0)
    prefix = 'Error response from daemon: ' if os.environ.get('FAKE_DAEMON_STYLE') else 'Error: '
    sys.exit(prefix + 'No such container: ' + args[-1])
if args[:1] == ['rm']:
    sys.exit('Unexpected resource deletion in replay')
assert args[0] == 'run', args
assert '--mount' not in args and '--volume' not in args
assert args[args.index('--network') + 1] in ('none', 'bridge')
assert args[args.index('--user') + 1] == '65534:65534'
assert '--read-only' in args and '--rm' in args
name = args[args.index('--name') + 1]
assert len(name) <= 63, name
labels = dict(args[i + 1].split('=', 1) for i, value in enumerate(args) if value == '--label')
for key, value in {
    'repository': os.environ['GITHUB_REPOSITORY'],
    'run-id': os.environ['GITHUB_RUN_ID'],
    'run-attempt': os.environ['GITHUB_RUN_ATTEMPT'],
    'task': os.environ.get('TASK', os.environ['GITHUB_JOB']),
    'shard': os.environ.get('SHARD', '1/1'),
}.items():
    assert labels['io.randomdevelopment.ci-fleet.' + key] == value, labels
image = next(i for i, value in enumerate(args) if value.startswith('python:'))
assert '@sha256:' in args[image]
assert args[image + 1:image + 3] == ['sh', '-c']
command = args[image + 5:]
env = {'PATH': os.environ['PATH']}
if 'CI_HELPER_TOKEN' in os.environ:
    env['CI_HELPER_TOKEN'] = os.environ['CI_HELPER_TOKEN']
with tempfile.TemporaryDirectory() as tmp:
    Path(tmp).chmod(0o755)
    container_tmp = Path(tmp) / 'tmp'
    container_tmp.mkdir(mode=0o1777)
    container_tmp.chmod(0o1777)
    before_mode = container_tmp.stat().st_mode
    # Execute the real extraction shell and GNU tar, with only /tmp redirected.
    shell = args[image + 3].replace('/tmp', str(container_tmp))
    result = subprocess.run(['sh', '-c', shell, 'sh', *command],
                            input=sys.stdin.buffer.read(), env=env,
                            user=65534 if os.geteuid() == 0 else None,
                            group=65534 if os.geteuid() == 0 else None)
    if os.environ.get('FAKE_REQUIRE_TMP_PERMISSIONS'):
        assert container_tmp.stat().st_mode == before_mode, 'extraction changed tmpfs root permissions'
    sys.exit(result.returncode)
'''


def helper_source(name='ci-fleet-experimental.yml'):
    import textwrap
    workflow = (ROOT / '.github/workflows' / name).read_text()
    return textwrap.dedent(workflow.split('  CI_PYTHON: |\n', 1)[1].split('\njobs:', 1)[0])


class HelperReplayTests(unittest.TestCase):
    def setUp(self):
        import tempfile
        import os
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        docker = self.root / 'docker'
        docker.write_text(FAKE_DOCKER)
        docker.chmod(0o755)
        self.input = self.root / 'input'
        self.input.mkdir()
        self.env = dict(os.environ, PATH=str(self.root) + ':' + os.environ['PATH'],
                        GITHUB_WORKSPACE=str(self.root), GITHUB_REPOSITORY='RandomDevelopment/asic-testbench',
                        GITHUB_JOB='validate-commits', GITHUB_RUN_ID='12345678901234', GITHUB_RUN_ATTEMPT='12')
        self.env.pop('CI_HELPER_TOKEN', None)

    def run_helper(self, *command, **env):
        import json
        import subprocess
        result = subprocess.run(['bash', '-c', helper_source(), '--', str(self.input), *command],
                                env=dict(self.env, **env), capture_output=True, text=True, timeout=10)
        reports = list((self.root / 'helper-results').glob('*/result.json'))
        self.assertEqual(len(reports), 1, result.stderr)
        return result, json.loads(reports[0].read_text())

    def test_workflows_share_identical_launcher(self):
        self.assertEqual(helper_source(), helper_source('conventional-commits.yml'))

    def test_shard_helper_keeps_readable_identity(self):
        result, _ = self.run_helper('python3', '-c', 'pass',
                                    TASK='database', SHARD='2/30', GITHUB_RUN_ID='12345678901')
        self.assertEqual(result.returncode, 0, result.stderr)
        report, = (self.root / 'helper-results').iterdir()
        self.assertIn('-12345678901-12-database-2of30-', report.name)

    def test_long_helper_identity_is_bounded_and_keeps_exact_labels(self):
        result, _ = self.run_helper('python3', '-c', 'pass',
                                    TASK='repository-contract', SHARD='4/8',
                                    GITHUB_RUN_ID='123456789012345678901234567890')
        self.assertEqual(result.returncode, 0, result.stderr)
        report, = (self.root / 'helper-results').iterdir()
        self.assertRegex(report.name, r'^ci-asic-testben-[a-f0-9]{16}-[a-f0-9]{12}$')

    def test_streamed_input_preserves_output_and_leaves_no_token_in_verifier(self):
        (self.input / 'data.txt').write_text('matrix=deterministic\n')
        result, report = self.run_helper('python3', '-c',
            'import os; from pathlib import Path; assert "CI_HELPER_TOKEN" not in os.environ; print(Path("data.txt").read_text(), end="")')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(result.stdout, 'matrix=deterministic\n')
        self.assertEqual(report['exit_code'], 0)
        self.assertEqual(report['cleanup_exit_code'], 0)
        self.assertEqual(report['run_id'], self.env['GITHUB_RUN_ID'])

    def test_input_extraction_preserves_existing_tmpfs_root_permissions(self):
        result, report = self.run_helper('python3', '-c', 'pass', FAKE_REQUIRE_TMP_PERMISSIONS='1')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(report['exit_code'], 0)
        self.assertEqual(report['cleanup_exit_code'], 0)

    def test_daemon_style_missing_container_response_proves_cleanup(self):
        result, report = self.run_helper('python3', '-c', 'pass', FAKE_DAEMON_STYLE='1')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(report['cleanup_exit_code'], 0)

    def test_payload_failure_is_preserved(self):
        result, report = self.run_helper('python3', '-c', 'raise SystemExit(17)')
        self.assertEqual(result.returncode, 17, result.stderr)
        self.assertEqual(report['exit_code'], 17)
        self.assertEqual(report['cleanup_exit_code'], 0)

    def test_daemon_error_cannot_prove_cleanup(self):
        result, report = self.run_helper('python3', '-c', 'pass', FAKE_DAEMON_ERROR='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(report['exit_code'], 0)
        self.assertNotEqual(report['cleanup_exit_code'], 0)

    def test_collision_never_deletes_another_jobs_container(self):
        result, report = self.run_helper('python3', '-c', 'pass', FAKE_COLLISION='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertNotEqual(report['cleanup_exit_code'], 0)
        self.assertNotIn('Unexpected resource deletion', result.stderr)

    def test_api_token_only_enters_explicit_networked_check(self):
        result, report = self.run_helper('python3', '-c',
            'import os; assert os.environ["CI_HELPER_TOKEN"] == "synthetic-token"',
            CI_HELPER_TOKEN='synthetic-token', CI_HELPER_NETWORK='bridge')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(report['cleanup_exit_code'], 0)
        self.assertNotIn('synthetic-token', result.stdout + result.stderr)

    def test_signal_cancellation_retains_exit_and_cleanup_proof(self):
        import json
        import os
        import signal
        import subprocess
        process = subprocess.Popen(['bash', '-c', helper_source(), '--', str(self.input),
                                    'python3', '-c', 'import time; print("ready", flush=True); time.sleep(30)'],
                                   env=self.env, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                                   text=True, start_new_session=True)
        try:
            self.assertEqual(process.stdout.readline().strip(), 'ready')
            os.killpg(process.pid, signal.SIGTERM)
            _, stderr = process.communicate(timeout=5)
        finally:
            if process.poll() is None:
                os.killpg(process.pid, signal.SIGKILL)
                process.wait()
        self.assertEqual(process.returncode, 143, stderr)
        report = json.loads(next((self.root / 'helper-results').glob('*/result.json')).read_text())
        self.assertEqual(report['exit_code'], 143)
        self.assertEqual(report['cleanup_exit_code'], 0)

    def test_repeated_invocations_use_distinct_resources(self):
        import subprocess
        for _ in range(2):
            subprocess.run(['bash', '-c', helper_source(), '--', str(self.input), 'python3', '-c', 'pass'],
                           env=self.env, check=True, capture_output=True, timeout=10)
        reports = list((self.root / 'helper-results').glob('*/result.json'))
        self.assertEqual(len(reports), 2)
        self.assertNotEqual(reports[0].parent.name, reports[1].parent.name)

    def test_version_tag_workflow_replay(self):
        import subprocess
        import textwrap
        workflow = (ROOT / '.github/workflows/conventional-commits.yml').read_text()
        block = textwrap.dedent(workflow.split('      - name: Validate version tag\n', 1)[1]
                                .split('        run: |\n', 1)[1].split('\n      - name:', 1)[0])
        for tag, expected in [('v1.2.3', 0), ('1.2.3-rc.1+build.5', 0),
                              ('1.2', 1), ('V1.2.3', 1), ('v01.2.3', 1)]:
            with self.subTest(tag=tag):
                result = subprocess.run(['bash', '-e', '-c', block], cwd=ROOT,
                    env=dict(self.env, CI_PYTHON=helper_source(), GITHUB_REF='refs/tags/' + tag),
                    capture_output=True, text=True, timeout=10)
                self.assertEqual(result.returncode, expected, result.stdout + result.stderr)
                self.assertIn('cleanup exit 0', result.stderr)


if __name__ == '__main__':
    unittest.main()
