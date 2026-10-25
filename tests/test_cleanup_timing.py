"""Cleanup diagnostics preserve commands and identify an interrupted call."""
import json
import os
from pathlib import Path
import re
import select
import signal
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
HELPER = ROOT / 'scripts/testing/cleanup-timing.sh'
TIMESTAMP = r'\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:?\d{2}'
RESOURCE = 'test-timing-012345abcdef-test:latest'


class CleanupTiming(unittest.TestCase):
    def test_streams_arguments_and_status_survive_direct_and_captured_calls(self):
        arguments = ['image', 'inspect', '', 'with spaces', 'line\nbreak', '*', '$HOME', 'synthetic-argument-secret']
        for capture in (False, True):
            for status in (0, 23):
                with self.subTest(capture=capture, status=status), tempfile.TemporaryDirectory() as directory:
                    root = Path(directory)
                    docker = root / 'docker'
                    docker.write_text('''#!/usr/bin/env python3
import json, os, sys, time
from pathlib import Path
Path(os.environ['MOCK_ARGS']).write_text(json.dumps(sys.argv[1:]))
time.sleep(float(os.environ['MOCK_SECONDS']))
os.write(1, b'command stdout\\n')
os.write(2, b'command stderr\\n')
sys.exit(int(os.environ['MOCK_STATUS']))
''')
                    docker.chmod(0o755)
                    date = root / 'date'
                    date.write_text('#!/bin/sh\ntouch "$MOCK_DATE"\nexit 89\n')
                    date.chmod(0o755)
                    command = f'cleanup_step image-inspect {RESOURCE} docker "$@"'
                    if capture:
                        command = f'code=0; output=$({command} 2>&1) || code=$?; printf "%s" "$output"; exit "$code"'
                    env = dict(os.environ, PATH=f'{root}:{os.environ["PATH"]}',
                               MOCK_ARGS=str(root / 'arguments.json'), MOCK_STATUS=str(status),
                               MOCK_SECONDS='1.1' if not capture and status == 0 else '0',
                               MOCK_DATE=str(root / 'date-called'), MOCK_SECRET='synthetic-environment-secret')
                    result = subprocess.run(['bash', '-euo', 'pipefail', '-c',
                                             'source "$1"; shift\n' + command,
                                             'timing-test', str(HELPER), *arguments],
                                            cwd=ROOT, env=env, capture_output=True, text=True, timeout=5)
                    self.assertEqual(result.returncode, status, result.stderr)
                    self.assertEqual(json.loads((root / 'arguments.json').read_text()), arguments)
                    self.assertEqual(result.stdout, 'command stdout\ncommand stderr' if capture else 'command stdout\n')
                    diagnostics = [line for line in result.stderr.splitlines() if line.startswith('cleanup-')]
                    self.assertEqual(len(diagnostics), 2, result.stderr)
                    self.assertRegex(diagnostics[0], rf'^cleanup-start time={TIMESTAMP} operation=image-inspect resource={re.escape(RESOURCE)}$')
                    finish = re.fullmatch(rf'cleanup-finish time={TIMESTAMP} operation=image-inspect resource={re.escape(RESOURCE)} elapsed_seconds=(\d+) exit_code={status}', diagnostics[1])
                    self.assertIsNotNone(finish, result.stderr)
                    if not capture and status == 0:
                        self.assertGreaterEqual(int(finish.group(1)), 1)
                    command_stderr = re.sub(r'^cleanup-[^\n]*\n', '', result.stderr, flags=re.MULTILINE)
                    self.assertEqual(command_stderr, '' if capture else 'command stderr\n')
                    self.assertNotIn('synthetic-argument-secret', result.stderr)
                    self.assertNotIn(env['MOCK_SECRET'], result.stderr)
                    self.assertFalse((root / 'date-called').exists())

    def test_start_precedes_slow_command_and_sigkill_leaves_it_unfinished(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            docker = root / 'docker'
            docker.write_text('#!/bin/sh\nprintf "command-ready\\n"\nexec sleep 30\n')
            docker.chmod(0o755)
            process = subprocess.Popen(['bash', '-euo', 'pipefail', '-c',
                                        'source "$1"; cleanup_step image-remove "$2" docker image rm --no-prune "$2"',
                                        'timing-test', str(HELPER), RESOURCE], cwd=ROOT,
                                       env=dict(os.environ, PATH=f'{root}:{os.environ["PATH"]}'),
                                       stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True,
                                       start_new_session=True)
            try:
                self.assertTrue(select.select([process.stderr], [], [], 5)[0], 'no cleanup start marker')
                start = process.stderr.readline()
                self.assertRegex(start, rf'^cleanup-start time={TIMESTAMP} operation=image-remove resource={re.escape(RESOURCE)}\n$')
                self.assertTrue(select.select([process.stdout], [], [], 5)[0], 'slow command did not start')
                self.assertEqual(process.stdout.readline(), 'command-ready\n')
                self.assertIsNone(process.poll())
            finally:
                if process.poll() is None:
                    os.killpg(process.pid, signal.SIGKILL)
                stdout, stderr = process.communicate(timeout=5)
            self.assertEqual(process.returncode, -signal.SIGKILL)
            self.assertEqual(stdout, '')
            self.assertNotIn('cleanup-finish', stderr)


if __name__ == '__main__':
    unittest.main()
