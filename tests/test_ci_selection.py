"""Conditional coverage remains conservative and independently verified."""
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import textwrap
import unittest
from types import SimpleNamespace

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('ci_selection', ROOT / 'scripts/ci/selection.py')
selection = importlib.util.module_from_spec(spec)
spec.loader.exec_module(selection)


class SelectionTests(unittest.TestCase):
    def setUp(self):
        self.plan = json.loads((ROOT / 'scripts/ci/plan.json').read_text())

    def test_known_test_and_document_changes_omit_only_seven_scenarios(self):
        for path in ('tests/Database/Probe.php', 'tests/Feature/Probe.php',
                     'tests/Unit/Probe.php', 'docs/development/ci-fleet.md', 'README.md'):
            with self.subTest(path=path):
                selected = selection.select_plan(self.plan, [path])
                self.assertEqual(selected['tasks'], [task for task in self.plan['tasks']
                                                     if task['id'] not in ('containers', 'lifecycle')])
                self.assertEqual(sum(t['shards'] for t in self.plan['tasks']) -
                                 sum(t['shards'] for t in selected['tasks']), 7)
                self.assertIn('containers', [task['id'] for task in self.plan['tasks']])

    def test_production_inputs_keep_container_coverage_even_with_matching_tests(self):
        for path in ('app/Domain/Probe.php', 'app/Application/Probe.php',
                     'app/Models/Miner.php', 'app/Livewire/Bench.php',
                     'app/Http/Controllers/Probe.php', 'resources/views/bench.blade.php',
                     'routes/web.php', 'public/robots.txt', 'config/runtime.md'):
            with self.subTest(path=path):
                selected = selection.select_plan(self.plan, [path, 'tests/Feature/HealthTest.php'])
                self.assertEqual(selected, self.plan)

    def test_infrastructure_guards_unknown_and_mixed_changes_require_full_plan(self):
        for path in ('Dockerfile.test', 'compose.test.yaml', '.dockerignore', 'composer.lock',
                     'config/queue.php', 'bootstrap/app.php', '.github/workflows/ci.yml',
                     'scripts/testing/run.sh', 'scripts/ci/selection.py', 'docker/test/entrypoint.sh',
                     'tests/Fixtures/FailureProbe.php', 'tests/Support/ReusesDatabaseSchema.php',
                     'tests/Unit/TestDatabaseGuardTest.php', 'tests/Unit/QualityPolicyTest.php',
                     'tests/Database/DatabaseLifecycleTest.php', 'tests/Database/CoordinationTest.php',
                     'app/Infrastructure/TestDatabaseGuard.php', 'app/Jobs/Probe.php',
                     'unknown-input', '/README.md', 'docs/../Dockerfile'):
            with self.subTest(path=path):
                self.assertEqual(selection.select_plan(self.plan, ['README.md', path]), self.plan)

    def test_manual_scheduled_and_empty_diffs_require_full_plan(self):
        for paths in (None, [], ['']):
            self.assertEqual(selection.select_plan(self.plan, paths), self.plan)

    def test_cli_reads_nul_paths_and_rejects_truncated_input(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'scripts/ci').mkdir(parents=True)
            (root / 'scripts/ci/plan.json').write_text(json.dumps(self.plan))
            changes = root / 'changes'
            for content, expected in [(b'docs/space and\nnewline.md\0', 0),
                                      (b'docs/readme.md\0Dockerfile.test\0', 0),
                                      (b'docs/readme.md', 1)]:
                changes.write_bytes(content)
                result = subprocess.run([sys.executable, str(ROOT / 'scripts/ci/selection.py'),
                                         '--changes', str(changes)], cwd=root,
                                        capture_output=True, text=True)
                self.assertEqual(result.returncode, expected, result.stderr)
                if not expected:
                    paths = selection.changed_paths(changes)
                    self.assertEqual(json.loads(result.stdout), selection.select_plan(self.plan, paths))

    def test_gate_rejects_missing_or_unexpected_scenarios_for_selected_plan(self):
        spec = importlib.util.spec_from_file_location('selection_gate', ROOT / 'scripts/ci/gate.py')
        gate = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(gate)
        jobs, records = [], {}
        selected = selection.select_plan(self.plan, ['README.md'])
        for index, (name, (task, shard)) in enumerate(gate.expected_jobs(selected).items(), 1):
            jobs.append(dict(id=index, name=name, status='completed', conclusion='success',
                             run_id=123, run_attempt=1, head_sha='a' * 40, labels=['docker-ci']))
            receipt = dict(schema_version=1, revision='a' * 40, run_id='123', run_attempt='1',
                           task=task, shard=shard,
                           repository_inventory_sha256='b' * 64 if task == 'repository-contract' else None,
                           database_inventory_sha256='c' * 64 if task == 'database' else None)
            records[index] = [dict(title=gate.RECEIPT_TITLE, annotation_level='notice',
                                   message=json.dumps(receipt))]
        self.assertEqual(gate.verify_receipts(selected, jobs, records, 'a' * 40, '123', '1'), len(jobs))
        browser_jobs = [job for job in jobs if job['name'].startswith('test (browser,')]
        self.assertEqual(len(browser_jobs), 3)
        with self.assertRaisesRegex(ValueError, 'missing shard jobs'):
            gate.verify_receipts(selected, [job for job in jobs if job != browser_jobs[-1]],
                                 records, 'a' * 40, '123', '1')
        with self.assertRaisesRegex(ValueError, 'missing shard jobs'):
            gate.verify_receipts(self.plan, jobs, records, 'a' * 40, '123', '1')
        with self.assertRaisesRegex(ValueError, 'missing shard jobs'):
            gate.verify_receipts(selected, jobs[1:], records, 'a' * 40, '123', '1')
        jobs.append(dict(name='test (containers, 1, 4, 3)'))
        with self.assertRaisesRegex(ValueError, 'unexpected or duplicate'):
            gate.verify_receipts(selected, jobs, records, 'a' * 40, '123', '1')

    def test_workflow_checks_trust_before_expansion_and_recomputes_selection(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        plan = workflow.split('  plan:\n', 1)[1].split('\n  test:', 1)[0]
        gate = workflow.split('\n  verify:', 1)[1].split('\n  gate:', 1)[0]
        self.assertLess(plan.index('Evidence producers differ'), plan.index('- id: plan'))
        self.assertIn('fetch-depth: 0', plan)
        self.assertIn('plan-path: ${{ env.SELECTED_CI_PLAN }}', plan)
        for section in (plan, gate):
            self.assertIn('git show "$trusted_revision:scripts/ci/selection.py"', section)
            self.assertIn('git diff --no-ext-diff --no-renames --name-only -z', section)
            self.assertIn('"$BASE_REVISION" "$TESTED_REVISION" --', section)
        self.assertIn('"${selection_args[@]}"', gate)
        self.assertNotIn('needs.plan.outputs', gate)

    def test_actual_planning_step_rejects_unapproved_producers_before_emitting_a_plan(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        step = workflow.split('      - name: Approve producers and select required tasks\n', 1)[1]
        block = textwrap.dedent(step.split('        run: |\n', 1)[1].split('      - id: plan', 1)[0])
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)

            def git(*args):
                return subprocess.check_output(['git', *args], cwd=root, text=True).strip()

            git('init', '-q')
            git('config', 'user.name', 'Fixture')
            git('config', 'user.email', 'fixture@example.invalid')
            (root / 'scripts/ci').mkdir(parents=True)
            (root / '.github').mkdir()
            (root / '.github/ci-trusted-producers').write_text('')
            (root / 'scripts/ci/gate.py').write_text('# trusted gate\n')
            (root / 'scripts/ci/selection.py').write_text((ROOT / 'scripts/ci/selection.py').read_text())
            (root / 'scripts/ci/plan.json').write_text(json.dumps(self.plan))
            git('add', '.')
            git('commit', '-qm', 'Trusted producers')
            base = git('rev-parse', 'HEAD')
            (root / 'README.md').write_text('Documentation change\n')
            git('add', '.')
            git('commit', '-qm', 'Change documentation')
            env = dict(os.environ, BASE_REVISION=base, TESTED_REVISION=git('rev-parse', 'HEAD'),
                       IS_PR='true', RUNNER_TEMP=directory, GITHUB_ENV=str(root / 'github-env'),
                       CI_PYTHON='input=$1; shift; cd "$input"; exec "$@"')
            result = subprocess.run(['bash', '-e', '-c', block], cwd=root, env=env,
                                    capture_output=True, text=True)
            self.assertEqual(result.returncode, 0, result.stderr)
            output = root / 'selected-ci-plan.json'
            self.assertEqual(json.loads(output.read_text()), selection.select_plan(self.plan, ['README.md']))
            output.unlink()
            (root / 'scripts/ci/selection.py').write_text('raise SystemExit(0)\n')
            git('add', '.')
            git('commit', '-qm', 'Unapproved producer')
            env['TESTED_REVISION'] = git('rev-parse', 'HEAD')
            result = subprocess.run(['bash', '-e', '-c', block], cwd=root, env=env,
                                    capture_output=True, text=True)
            self.assertEqual(result.returncode, 1, result.stderr)
            self.assertIn('Evidence producers differ', result.stdout)
            self.assertFalse(output.exists())

    def test_metadata_events_neither_cancel_validation_nor_publish_a_skipped_full_gate(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        plan_if = workflow.split('  plan:\n    if: ', 1)[1].splitlines()[0]
        gate = workflow.split('\n  gate:\n', 1)[1]
        gate_if = gate.split('    if: ', 1)[1].splitlines()[0]
        gate_name = gate.split('    name: ', 1)[1].splitlines()[0]
        group = workflow.split('  group: ', 1)[1].splitlines()[0]

        def evaluate(text, action, state='open', retarget=False, event='pull_request',
                     cancelled=False, succeeded=True):
            github = SimpleNamespace(event_name=event, ref='refs/heads/main', run_id='456',
                                     repository='owner/repo', event=SimpleNamespace(action=action,
                                     changes=SimpleNamespace(base={} if not retarget else {'ref': 'old-base'}),
                                     pull_request=SimpleNamespace(number=42, state=state,
                                     head=SimpleNamespace(repo=SimpleNamespace(full_name='owner/repo')))))
            def expression(value):
                value = value.replace('&&', ' and ').replace('||', ' or ')
                value = re.sub(r'!(?!=)', ' not ', value)
                return eval(value, {'__builtins__': {}, 'github': github,
                                    'always': lambda: True, 'cancelled': lambda: cancelled,
                                    'success': lambda: succeeded})
            if '${{' not in text:
                return expression(text)
            whole = re.fullmatch(r'\$\{\{ (.*?) \}\}', text)
            if whole:
                return expression(whole.group(1))
            return re.sub(r'\$\{\{ (.*?) \}\}', lambda m: str(expression(m.group(1))), text)

        active = evaluate(group, 'synchronize')
        self.assertTrue(evaluate(gate_if, 'synchronize', succeeded=False))
        self.assertTrue(evaluate(gate_if, 'synchronize', cancelled=True))
        self.assertTrue(evaluate(gate_if, '', event='workflow_dispatch', cancelled=True))
        verification = workflow.split('\n  verify:\n', 1)[1].split('\n  gate:\n', 1)[0]
        verification_if = verification.split('    if: ', 1)[1].splitlines()[0]
        self.assertFalse(evaluate(verification_if, 'synchronize', cancelled=True))
        self.assertTrue(evaluate(verification_if, 'synchronize', succeeded=False))
        self.assertFalse(evaluate(plan_if, 'edited'))
        self.assertFalse(evaluate(gate_if, 'edited'))
        self.assertEqual(evaluate(gate_name, 'edited'), 'CI metadata edit')
        self.assertNotEqual(evaluate(group, 'edited'), active)
        self.assertTrue(evaluate(plan_if, 'edited', retarget=True))
        self.assertTrue(evaluate(gate_if, 'edited', retarget=True))
        self.assertEqual(evaluate(gate_name, 'edited', retarget=True), 'Full CI gate')
        self.assertEqual(evaluate(group, 'edited', retarget=True), active)
        self.assertNotIn('ready_for_review', workflow.split('concurrency:', 1)[0])
        self.assertFalse(evaluate(plan_if, 'edited', state='closed'))
        self.assertFalse(evaluate(gate_if, 'edited', state='closed'))
        self.assertNotEqual(evaluate(group, 'edited', state='closed'),
                            evaluate(group, '', event='workflow_dispatch'))

    def test_required_gate_rejects_incomplete_verification_and_cancellation_without_checkout(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        gate = workflow.split('\n  gate:\n', 1)[1]
        self.assertIn('needs: [verify]', gate)
        self.assertNotIn('actions/checkout', gate)
        self.assertNotIn('CI_PYTHON', gate)
        result_step = gate.split('      - name: Require successful evidence verification\n', 1)[1]
        result_header, result_command = result_step.split('        run: |\n', 1)
        result_command = textwrap.dedent(result_command.split('      - name:', 1)[0])
        self.assertIn('if: always()', result_header)
        self.assertIn('VERIFICATION_RESULT: ${{ needs.verify.result }}', result_header)
        for status in ('success', 'failure', 'cancelled', 'skipped', ''):
            with self.subTest(status=status):
                result = subprocess.run(['bash', '-e', '-c', result_command],
                                        env=dict(os.environ, VERIFICATION_RESULT=status),
                                        capture_output=True, text=True)
                self.assertEqual(result.returncode, 0 if status == 'success' else 1)
        cancellation = gate.split('      - name: Reject cancelled validation\n', 1)[1]
        header, command = cancellation.split('        run: |\n', 1)
        self.assertIn('if: cancelled()', header)
        result = subprocess.run(['bash', '-e', '-c', textwrap.dedent(command)],
                                capture_output=True, text=True)
        self.assertEqual(result.returncode, 1)


if __name__ == '__main__':
    unittest.main()
