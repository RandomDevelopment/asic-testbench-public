import json
"""Static container safety checks precede lifecycle execution."""
from pathlib import Path
import os
import re
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class ContainerEnvironment(unittest.TestCase):
    def test_cleanup_removes_owned_tags_without_pruning_shared_build_parents(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            scripts = root / 'scripts/testing'
            scripts.mkdir(parents=True)
            for name in ('containers.sh', 'identity.sh', 'remove-images.sh', 'cleanup-timing.sh',
                         'container-probe.php', 'backup-restore-probe.php', 'queue-timeout.php', 'agent-probe.php'):
                (scripts / name).write_text((ROOT / 'scripts/testing' / name).read_text())
            (scripts / 'remove-images.sh').chmod(0o755)
            runner = scripts / 'run.sh'
            runner.write_text('#!/bin/sh\n[ "$*" = "unit tests/Unit/TestDatabaseGuardTest.php" ] || exit 19\n')
            runner.chmod(0o755)
            parent = root / 'shared-parent'
            parent.touch()
            docker = root / 'docker'
            docker.write_text('''#!/bin/sh
case "$*" in
  *" down "*"--rmi"*) rm -f "$MOCK_PARENT"; exit 13;;
  "image inspect "*)
    for tag; do :; done
    if [ "$tag" = "$COMPOSE_PROJECT_NAME-web:latest" ] && [ ! -f "$MOCK_REMOVED" ]; then
      echo sha256:mock
    else echo "Error response from daemon: No such image: $tag" >&2; exit 1; fi;;
  "image rm "*)
    case "$*" in *"--no-prune"*) ;; *) rm -f "$MOCK_PARENT"; exit 13;; esac
    touch "$MOCK_REMOVED";;
  *"ps -q database"*)
    if [ -f "$MOCK_DATABASE" ]; then echo replacement; else touch "$MOCK_DATABASE"; echo original; fi;;
  *"ps -q scheduler"*) echo scheduler-id;;
  "inspect --format {{.State.Running}} scheduler-id") echo true;;
  "inspect --format {{.State.ExitCode}} scheduler-id") echo 143;;
esac
exit 0
''')
            docker.chmod(0o755)
            env = dict(os.environ, PATH=f'{root}:{os.environ["PATH"]}',
                       GITHUB_REPOSITORY='RandomDevelopment/asic-testbench',
                       GITHUB_RUN_ID='12345678901', GITHUB_RUN_ATTEMPT='12',
                       CI_FLEET_TASK='containers', CI_FLEET_SHARD_INDEX='2', CI_FLEET_SHARD_TOTAL='4',
                       SOURCE_REVISION='cache-proof', MOCK_PARENT=str(parent),
                       MOCK_REMOVED=str(root / 'removed'), MOCK_DATABASE=str(root / 'database'))
            result = subprocess.run(['bash', str(scripts / 'containers.sh'), 'persistence'],
                                    cwd=root, env=env, capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertTrue(parent.exists(), 'another builder still needs the shared parent')
            self.assertTrue((root / 'removed').exists())
            result_file, = (root / 'artifacts/containers').glob('*/result.json')
            self.assertEqual(json.loads(result_file.read_text())['cleanup_exit_code'], 0)
            self.assertLessEqual(len(result_file.parent.name), 63)
            self.assertIn('-12345678901-12-containers-2of4-', result_file.parent.name)

    def test_every_built_image_has_project_identity_in_its_metadata(self):
        for name in ('compose.yaml', 'compose.test.yaml', 'compose.ci.yaml'):
            lines = (ROOT / name).read_text().splitlines()
            for index, line in enumerate(lines):
                if line.strip() != 'build:':
                    continue
                indent = len(line) - len(line.lstrip())
                block = []
                for following in lines[index + 1:]:
                    if following.strip() and len(following) - len(following.lstrip()) <= indent:
                        break
                    block.append(following)
                self.assertTrue(any('asic.project:' in item and 'COMPOSE_PROJECT_NAME' in item for item in block), name)

    def test_application_services_and_disabled_adapter_boundaries_exist(self):
        compose = (ROOT / 'compose.yaml').read_text()
        for service in ('web', 'worker', 'scheduler', 'database', 'proxy', 'miner-agent', 'firmware-worker'):
            self.assertIn('  '+service+':', compose)
        self.assertIn('profiles: [disabled-adapters]', compose)
        disabled = compose.split('  firmware-worker:\n', 1)[1].split('\nvolumes:', 1)[0]
        for private in ('*application', 'environment:', 'volumes:', 'DB_PASSWORD', 'APP_KEY'):
            self.assertNotIn(private, disabled)
        self.assertIn('internal: true', compose)
        for unsafe in ('container_name:', 'network_mode: host', 'privileged:', 'devices:', 'ports:', 'external:', '/var/run/docker.sock'):
            self.assertNotIn(unsafe, compose)

    def test_proxy_configuration_is_packaged_without_host_bind_mounts(self):
        compose = (ROOT / 'compose.yaml').read_text()
        self.assertNotIn('./docker/nginx.conf:', compose)
        self.assertIn('dockerfile: Dockerfile.proxy', compose)
        proxy = (ROOT / 'Dockerfile.proxy').read_text()
        self.assertIn('COPY docker/nginx.conf /etc/nginx/nginx.conf', proxy)
        self.assertIn('COPY public /workspace/public', proxy)
        nginx = (ROOT / 'docker/nginx.conf').read_text()
        self.assertIn('try_files $uri /index.php?$query_string;', nginx)
        self.assertIn('fastcgi_pass unix:/run/testbench-fpm/php-fpm.sock;', nginx)
        self.assertIn('access_log /dev/stdout combined if=$loggable;', nginx)

    def test_fastcgi_socket_is_shared_only_by_web_and_read_only_proxy(self):
        fpm = (ROOT / 'docker/php-fpm.conf').read_text()
        self.assertIn('listen = /run/testbench-fpm/php-fpm.sock', fpm)
        self.assertIn('listen.mode = 0660', fpm)
        self.assertNotRegex(fpm, r'listen\s*=\s*(?:\d|\[|[a-zA-Z])')
        compose = (ROOT / 'compose.yaml').read_text()
        web = compose.split('  web:\n', 1)[1].split('  worker:\n', 1)[0]
        proxy = compose.split('  proxy:\n', 1)[1].split('  miner-agent:\n', 1)[0]
        self.assertIn('fpm-socket:/run/testbench-fpm', web)
        self.assertIn('fpm-socket:/run/testbench-fpm:ro', proxy)
        self.assertIn('group_add: ["65534"]', proxy)
        self.assertNotIn('fpm-socket', compose.split('services:\n', 1)[0])
        for name in ('Dockerfile', 'Dockerfile.proxy'):
            self.assertIn('/run/testbench-fpm', (ROOT / name).read_text())

    def test_runtime_is_pinned_and_non_root(self):
        dockerfile = (ROOT / 'Dockerfile').read_text()
        self.assertIn('@sha256:', dockerfile)
        self.assertIn('USER 65534:65534', dockerfile)
        self.assertIn('composer install', dockerfile)
        self.assertIn('--no-dev', dockerfile)

    def test_runtime_payload_excludes_project_development_and_build_tools(self):
        dockerfile = (ROOT / 'Dockerfile').read_text()
        runtime = dockerfile.split(' AS runtime\n', 1)[1]
        for forbidden in ('COPY . .', 'apk add', 'composer install', 'COPY scripts', 'COPY docs',
                          'COPY tests/Unit', 'COPY tests/Database', '/usr/local/bin/composer'):
            self.assertNotIn(forbidden, runtime)
        self.assertIn('COPY --from=build /workspace/vendor', runtime)
        self.assertIn('COPY tests/fixtures/s21/healthy-pass.json', runtime)
        self.assertNotIn('scripts/testing', (ROOT / 'Dockerfile.agent').read_text())

    def test_php_security_baseline_covers_every_runtime_and_composer_metadata(self):
        composer = json.loads((ROOT / 'composer.json').read_text())
        lock = json.loads((ROOT / 'composer.lock').read_text())
        baseline = composer['config']['platform']['php']
        self.assertGreaterEqual(tuple(map(int, baseline.split('.'))), (8, 5, 12))
        self.assertEqual(composer['require']['php'], '^' + baseline)
        self.assertEqual(lock['platform']['php'], composer['require']['php'])
        self.assertEqual(lock['platform-overrides']['php'], baseline)
        bases = []
        for name in ('Dockerfile', 'Dockerfile.agent', 'Dockerfile.test'):
            source = (ROOT / name).read_text()
            base = source.splitlines()[0].split()[1]
            self.assertRegex(base, rf'^php:{re.escape(baseline)}-fpm-alpine@sha256:[a-f0-9]{{64}}$')
            bases.append(base)
            if name != 'Dockerfile.agent':
                self.assertRegex(source, r'COPY --from=composer:[^\s]+@sha256:[a-f0-9]{64} /usr/bin/composer ')
        self.assertEqual(len(set(bases)), 1)

    def test_replay_agent_has_its_own_secret_free_read_only_package(self):
        compose = (ROOT / 'compose.yaml').read_text().split('  miner-agent:\n', 1)[1].split('  firmware-worker:\n', 1)[0]
        for required in ('dockerfile: Dockerfile.agent', 'profiles: [replay-agent]', 'user: "65534:65534"',
                         'read_only: true', 'cap_drop: [ALL]', 'no-new-privileges:true', 'networks: [application]'):
            self.assertIn(required, compose)
        for forbidden in ('DB_PASSWORD', 'APP_KEY', 'volumes:', 'ports:', 'devices:', 'privileged:', 'host'):
            self.assertNotIn(forbidden, compose)
        dockerfile = (ROOT / 'Dockerfile.agent').read_text()
        self.assertIn('@sha256:', dockerfile)
        self.assertIn('USER 65534:65534', dockerfile)
        self.assertIn('COPY tests/fixtures/s21/healthy-pass.json', dockerfile)
        self.assertNotIn('COPY . .', dockerfile)
        self.assertNotIn('vendor', dockerfile)
        for path in ['!Dockerfile.agent', '!miner-agent/**']:
            self.assertIn(path, (ROOT / '.dockerignore').read_text())
        self.assertIn('miner-agent php /dev/stdin < scripts/testing/agent-probe.php',
                      (ROOT / 'scripts/testing/containers.sh').read_text())

    def test_queue_timeout_and_persistence_modes_run_separate_checks(self):
        for mode, image_status, scheduler_exit in [('runtime', 0, 143), ('persistence', 0, 143),
                                                    ('persistence', 7, 143), ('persistence', 0, 137),
                                                    ('proxy-recovery', 0, 143), ('backup-restore', 0, 143)]:
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                scripts = root / 'scripts/testing'
                scripts.mkdir(parents=True)
                for name in ('containers.sh', 'identity.sh', 'remove-images.sh', 'cleanup-timing.sh',
                             'container-probe.php', 'backup-restore-probe.php', 'queue-timeout.php', 'agent-probe.php'):
                    (scripts / name).write_text((ROOT / 'scripts/testing' / name).read_text())
                (scripts / 'remove-images.sh').chmod(0o755)
                runner = scripts / 'run.sh'
                runner.write_text('#!/bin/sh\n[ "$*" = "unit tests/Unit/TestDatabaseGuardTest.php" ] || exit 19\n')
                runner.chmod(0o755)
                docker = root / 'docker'
                docker.write_text('''#!/bin/sh
printf '%s\\n' "$*" >> "$MOCK_LOG"
case "$*" in
  "image inspect "*)
    if [ "$MOCK_IMAGE_STATUS" -ne 0 ]; then
      echo 'Cannot connect to the Docker daemon' >&2; exit "$MOCK_IMAGE_STATUS"
    fi
    for tag; do :; done
    echo "Error response from daemon: No such image: $tag" >&2; exit 1;;
  *"exec -T web php /dev/stdin work"*) exit 137;;
  *"ps -q database"*)
    if [ -f "$MOCK_STATE" ]; then echo replacement; else touch "$MOCK_STATE"; echo original; fi;;
  *"ps -q web"*)
    if [ -f "$MOCK_WEB" ]; then echo web-replacement; else touch "$MOCK_WEB"; echo web-original; fi;;
  *"ps -q proxy"*) echo proxy-id;;
  *"ps -q scheduler"*) echo scheduler-id;;
  "inspect --format {{.State.Running}} scheduler-id") echo true;;
  "inspect --format {{.State.ExitCode}} scheduler-id") echo "$MOCK_SCHEDULER_EXIT";;
esac
''')
                docker.chmod(0o755)
                env = dict(os.environ, PATH=f'{root}:{os.environ["PATH"]}',
                           MOCK_LOG=str(root / 'docker.log'), MOCK_STATE=str(root / 'database-state'),
                           MOCK_WEB=str(root / 'web-state'),
                           MOCK_IMAGE_STATUS=str(image_status), MOCK_SCHEDULER_EXIT=str(scheduler_exit))
                result = subprocess.run(['bash', str(scripts / 'containers.sh'), mode], cwd=root,
                                        env=env, capture_output=True, text=True)
                self.assertEqual(result.returncode, 1 if image_status or scheduler_exit == 137 else 0,
                                 result.stdout + result.stderr)
                artifacts = list((root / 'artifacts/containers').glob('*/result.json'))
                self.assertEqual(len(artifacts), 1)
                metadata = json.loads(artifacts[0].read_text())
                self.assertEqual(metadata['cleanup_exit_code'], 1 if image_status else 0)
                calls = (root / 'docker.log').read_text()
                self.assertEqual('-f compose.runtime-test.yaml' in calls,
                                 mode in ('runtime', 'proxy-recovery', 'backup-restore'))
                self.assertEqual('exec -T web php /dev/stdin work' in calls, mode == 'runtime')
                self.assertEqual('CREATE DATABASE' in calls, mode == 'backup-restore')
                self.assertEqual('rm -f -v database' in calls,
                                 mode == 'persistence' and scheduler_exit != 137)
                cleanup_calls = calls.splitlines()
                down = next(i for i, call in enumerate(cleanup_calls) if 'down --remove-orphans' in call)
                for marker in ('cleanup-start ', 'cleanup-finish '):
                    self.assertEqual(sum(line.startswith(marker) for line in result.stderr.splitlines()),
                                     len(cleanup_calls[down:]), result.stderr)


if __name__ == '__main__':
    unittest.main()
