"""Owned tag cleanup must fit its deadline without scanning daemon-wide images."""
import json
import os
import re
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
HELPER = ROOT / 'scripts/testing/remove-images.sh'


class ImageCleanup(unittest.TestCase):
    def test_invalid_project_names_cannot_reach_docker(self):
        for project in ['shared', 'test-invalid', '../test-012345abcdef', 'ci-*']:
            completed = subprocess.run(['bash', str(HELPER), project], cwd=ROOT,
                                       capture_output=True, text=True)
            self.assertEqual(completed.returncode, 1)
            self.assertIn('Refusing an invalid image cleanup project', completed.stderr)

    def test_cleanup_covers_every_declared_built_image_name(self):
        expected = set()
        for name in ['compose.ci.yaml', 'compose.test.yaml', 'compose.yaml']:
            text = (ROOT / name).read_text()
            expected.update(re.findall(r'\$\{COMPOSE_PROJECT_NAME\}-([a-z-]+)', text))
            blocks = re.split(r'^  ([a-z-]+):[^\n]*\n', text, flags=re.MULTILINE)
            for service, block in zip(blocks[1::2], blocks[2::2]):
                if ('    build:' in block or '<<: *application-test' in block) and \
                        '    image:' not in block:
                    expected.add(service)
        services = re.search(r'for service in (.*); do', HELPER.read_text()).group(1).split()
        self.assertEqual(set(services), expected)

    def test_owned_tags_are_removed_and_verified_without_global_scans(self):
        project = 'test-cleanup-012345abcdef'
        for mode, expected in [('', 0), ('inspect-error', 1), ('remove-error', 1),
                               ('retained', 1), ('missing', 0), ('wrong-tag', 1),
                               ('extra-error', 1)]:
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as directory:
                root = Path(directory)
                state = root / 'state.json'
                foreign = 'another-project-web:latest'
                tags = [foreign, 'shared-parent:latest']
                if mode != 'missing':
                    tags += [project + '-test:latest', project + '-web:latest']
                state.write_text(json.dumps(tags))
                docker = root / 'docker'
                docker.write_text('''#!/usr/bin/env python3
import json, os, sys
from pathlib import Path
args = sys.argv[1:]
state = Path(os.environ['MOCK_STATE'])
tags = json.loads(state.read_text())
with open(os.environ['MOCK_LOG'], 'a') as log: log.write(json.dumps(args) + '\\n')
mode = os.environ['MOCK_MODE']
if args[:2] == ['image', 'inspect']:
    if mode == 'inspect-error':
        print('Cannot connect to the Docker daemon', file=sys.stderr); sys.exit(7)
    if mode in ('wrong-tag', 'extra-error'):
        missing = args[-1] if mode == 'extra-error' else 'another-tag:latest'
        print('Error response from daemon: No such image: ' + missing, file=sys.stderr)
        if mode == 'extra-error': print('Cannot connect to the Docker daemon', file=sys.stderr)
        sys.exit(1)
    if args[-1] in tags: print('sha256:' + 'a' * 64)
    else:
        print('\\nError response from daemon: No such image: ' + args[-1], file=sys.stderr)
        sys.exit(1)
elif args[:2] == ['image', 'rm']:
    if '--no-prune' not in args: tags.remove('shared-parent:latest')
    if mode == 'remove-error': sys.exit(9)
    if mode != 'retained': tags.remove(args[-1])
    state.write_text(json.dumps(tags))
else: sys.exit(31)
''')
                docker.chmod(0o755)
                env = dict(os.environ, PATH=f'{root}:{os.environ["PATH"]}',
                           MOCK_STATE=str(state), MOCK_LOG=str(root / 'calls'), MOCK_MODE=mode)
                completed = subprocess.run(['bash', str(HELPER), project], cwd=ROOT,
                                           env=env, capture_output=True, text=True, timeout=10)
                self.assertEqual(completed.returncode, expected, completed.stdout + completed.stderr)
                remaining = json.loads(state.read_text())
                self.assertIn(foreign, remaining)
                self.assertIn('shared-parent:latest', remaining)
                if not mode:
                    self.assertEqual(remaining, [foreign, 'shared-parent:latest'])
                calls = [json.loads(line) for line in (root / 'calls').read_text().splitlines()]
                self.assertTrue(calls)
                self.assertTrue(all(call[:2] in (['image', 'inspect'], ['image', 'rm'])
                                    for call in calls))
                self.assertTrue(all(call[-1].startswith(project + '-') for call in calls))
                starts = [line for line in completed.stderr.splitlines() if line.startswith('cleanup-start ')]
                finishes = [line for line in completed.stderr.splitlines() if line.startswith('cleanup-finish ')]
                self.assertEqual(len(starts), len(calls), completed.stderr)
                self.assertEqual(len(finishes), len(calls), completed.stderr)
                for start, finish, call in zip(starts, finishes, calls):
                    self.assertIn(' resource=' + call[-1], start)
                    self.assertIn(' resource=' + call[-1], finish)


if __name__ == '__main__':
    unittest.main()
