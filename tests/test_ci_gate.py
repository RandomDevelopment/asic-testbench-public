"""The final gate rejects incomplete, stale and unsuccessful task evidence."""
import importlib.util
import hashlib
import json
import os
import subprocess
import tempfile
import unittest
import textwrap
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class GateTests(unittest.TestCase):
    def test_base_edits_trigger_new_validation(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        trigger = workflow.split('  pull_request:\n', 1)[1].split('\n\n', 1)[0]
        self.assertIn('edited', trigger)

    def setUp(self):
        spec = importlib.util.spec_from_file_location('ci_gate', ROOT / 'scripts/ci/gate.py')
        self.gate = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(self.gate)
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.plan = {'tasks': [{'id': 'application', 'shards': 1, 'groups': ['full']}]}
        self.result = self.root / 'results-application-1-2/ci/application-1-token/result.json'
        self.result.parent.mkdir(parents=True)
        (self.result.parent / 'output.log').write_text('tests passed\n')
        self.data = dict(revision='a' * 40, task='application', shard='1/1', exit_code=0,
                         cleanup_exit_code=0, source_dirty=False, duration_seconds=100,
                         run_id='123', run_attempt='2')
        self.write()
        (self.result.parent / 'cleanup.log').write_text('owned project cleanup verified\n')
        self.nested = self.root / 'results-application-1-2/testing/test-probe/result.json'
        self.nested.parent.mkdir(parents=True)
        self.nested_data = dict(revision='a' * 40, task='application', exit_code=0,
                                cleanup_exit_code=0, source_dirty=False)
        self.nested.write_text(json.dumps(self.nested_data))
        junit = self.nested.parent / 'container/junit.xml'
        junit.parent.mkdir()
        junit.write_text('<testsuite><testcase name="healthy"/></testsuite>')

    def write(self):
        self.result.write_text(json.dumps(self.data))

    def verify(self, **kwargs):
        return self.gate.verify(self.plan, self.root, 'a' * 40, '123', '2',
                                kwargs.get('needs', {'plan': {'result': 'success'},
                                                     'test': {'result': 'success'}}))

    def test_complete_current_head_passes(self):
        self.assertEqual(self.verify(), 1)

    def test_quality_requires_all_three_successful_results_and_outputs(self):
        bundle = self.root / 'results-quality-1-2'
        self.result.parents[2].rename(bundle)
        self.result = bundle / 'ci/application-1-token/result.json'
        self.nested = bundle / 'testing/test-probe/result.json'
        self.plan['tasks'][0]['id'] = 'quality'
        self.data['task'] = 'quality'
        self.write()
        self.nested_data['task'] = 'quality'
        self.nested.write_text(json.dumps(self.nested_data))
        for check in ('format', 'syntax', 'policy'):
            (self.nested.parent / f'{check}.result.json').write_text('{"exit_code":0}')
            (self.nested.parent / f'{check}.stdout.log').write_text('check passed\n')
        self.assertEqual(self.verify(), 1)
        for check in ('format', 'syntax', 'policy'):
            result = self.nested.parent / f'{check}.result.json'
            for value in (1, False, None):
                result.write_text(json.dumps({'exit_code': value}))
                with self.assertRaises(ValueError):
                    self.verify()
            result.write_text('{"exit_code":0}')
            result.unlink()
            with self.assertRaises(OSError):
                self.verify()
            result.write_text('{"exit_code":0}')

    def test_local_shard_verification_preserves_nested_checks(self):
        receipt = self.gate.verify_shard(self.plan, self.root, 'a' * 40, '123', '2',
                                         'application', '1/1')
        self.assertEqual(receipt['task'], 'application')
        self.assertEqual(receipt['revision'], 'a' * 40)
        self.nested_data['cleanup_exit_code'] = 1
        self.nested.write_text(json.dumps(self.nested_data))
        with self.assertRaises(ValueError):
            self.gate.verify_shard(self.plan, self.root, 'a' * 40, '123', '2',
                                   'application', '1/1')

    def test_workflow_verifies_local_evidence_after_restoring_commands(self):
        import shutil
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        step = workflow.split('      - name: Run isolated task shard\n', 1)[1].split('\n  verify:', 1)[0]
        block = textwrap.dedent(step.split('        run: |\n', 1)[1])
        shutil.copytree(self.result.parents[2], self.root / 'artifacts')
        scripts = self.root / 'scripts/ci'
        scripts.mkdir(parents=True)
        runner = scripts / 'run.sh'
        runner.write_text('#!/bin/sh\necho "::notice title=ci-fleet verified shard v1::forged"\n')
        runner.chmod(0o755)
        plan = self.root / 'source-plan.json'
        plan.write_text(json.dumps(self.plan))
        shim = self.root / 'git'
        shim.write_text('#!/bin/sh\ncase "$1" in cat-file|diff) exit 0;; show) case "$2" in *gate.py) cat "$SOURCE_GATE";; *selection.py) cat "$SOURCE_SELECTION";; *plan.json) cat "$SOURCE_PLAN";; *ci-trusted-producers) :;; esac;; *) exit 64;; esac\n')
        shim.chmod(0o755)
        env = dict(os.environ, PATH=str(self.root) + ':' + os.environ['PATH'],
                   BASE_REVISION='b' * 40, TESTED_REVISION='a' * 40,
                   GITHUB_RUN_ID='123', GITHUB_RUN_ATTEMPT='2', TASK='application', SHARD='1/1',
                   SOURCE_GATE=str(ROOT / 'scripts/ci/gate.py'), SOURCE_SELECTION=str(ROOT / 'scripts/ci/selection.py'), SOURCE_PLAN=str(plan),
                   CI_PYTHON='input=$1; shift; cd "$input"; exec "$@"')
        result = subprocess.run(['bash', '-e', '-c', block], cwd=self.root, env=env,
                                capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        lines = result.stdout.splitlines()
        self.assertTrue(lines[0].startswith('::stop-commands::'))
        self.assertEqual(lines[2], '::' + lines[0].split('::')[-1] + '::')
        receipt = json.loads(lines[3].split('::', 2)[2])
        self.assertEqual(receipt['revision'], 'a' * 40)
        metadata = self.root / 'artifacts/testing/test-probe/result.json'
        metadata.write_text(json.dumps({**self.nested_data, 'cleanup_exit_code': 1}))
        result = subprocess.run(['bash', '-e', '-c', block], cwd=self.root, env=env,
                                capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 1)
        self.assertNotIn('"schema_version"', result.stdout)

    def test_unsuccessful_or_missing_dependency_fails(self):
        for status in ('failure', 'pending', 'cancelled', 'skipped', None):
            with self.subTest(status=status), self.assertRaises(ValueError):
                self.verify(needs={'plan': {'result': 'success'}, 'test': {'result': status}})
        with self.assertRaises(ValueError):
            self.verify(needs={})

    def test_bad_result_fails_closed(self):
        for field, value in [('revision', 'b' * 40), ('run_id', '122'),
                             ('run_attempt', '1'), ('exit_code', 1),
                             ('exit_code', False), ('cleanup_exit_code', 1),
                             ('source_dirty', None), ('source_dirty', True),
                             ('duration_seconds', 300), ('shard', '1/2')]:
            with self.subTest(field=field, value=value):
                original = self.data.copy()
                self.data[field] = value
                self.write()
                with self.assertRaises(ValueError):
                    self.verify()
                self.data = original
                self.write()

    def test_missing_duplicate_and_unexpected_coverage_fails(self):
        self.result.unlink()
        with self.assertRaises(ValueError):
            self.verify()
        self.write()
        extra = self.result.parent.parent / 'extra/result.json'
        extra.parent.mkdir()
        extra.write_text(json.dumps(self.data))
        with self.assertRaises(ValueError):
            self.verify()

    def test_missing_cleanup_or_output_fails(self):
        del self.data['cleanup_exit_code']
        self.write()
        with self.assertRaises(ValueError):
            self.verify()
        self.data['cleanup_exit_code'] = 0
        self.write()
        (self.result.parent / 'output.log').unlink()
        with self.assertRaises(ValueError):
            self.verify()

    def test_nested_failure_and_cleanup_are_checked(self):
        for field, value in [('revision', 'b' * 40), ('exit_code', 1),
                             ('cleanup_exit_code', 1), ('source_dirty', None)]:
            with self.subTest(field=field):
                self.nested.write_text(json.dumps({**self.nested_data, field: value}))
                with self.assertRaises(ValueError):
                    self.verify()

    def test_missing_nested_result_or_cleanup_log_fails(self):
        self.nested.unlink()
        with self.assertRaises(ValueError):
            self.verify()
        self.nested.write_text(json.dumps(self.nested_data))
        (self.result.parent / 'cleanup.log').unlink()
        with self.assertRaises(ValueError):
            self.verify()

    def lifecycle(self, shard, code):
        bundle = self.root / f'results-lifecycle-{shard}-2'
        self.result.parents[2].rename(bundle)
        self.result = bundle / 'ci/application-1-token/result.json'
        self.nested = bundle / 'testing/test-probe/result.json'
        self.plan['tasks'][0].update(id='lifecycle', shards=3)
        self.data.update(task='lifecycle', shard=f'{shard}/3')
        self.write()
        self.nested_data.update(task='unit', exit_code=code)
        self.nested.write_text(json.dumps(self.nested_data))

    def test_failure_probe_requires_expected_junit_failure(self):
        self.lifecycle(1, 1)
        junit = self.nested.parent / 'container/junit.xml'
        junit.write_text('<testsuite><testcase name="test_controlled_failure">'
                         '<failure>Expected lifecycle failure probe.</failure>'
                         '</testcase></testsuite>')
        # This valid fixture reaches the remaining-shard coverage check.
        with self.assertRaisesRegex(ValueError, 'missing task shards'):
            self.verify()

        junit.write_text('<testsuite><testcase name="test_controlled_failure"/></testsuite>')
        with self.assertRaisesRegex(ValueError, 'expected fixture failure is missing'):
            self.verify()

    def test_concurrent_lifecycle_receipt_matches_its_produced_evidence(self):
        import shutil
        self.lifecycle(2, 0)
        self.plan['tasks'][0]['estimated_minutes_per_shard'] = 3
        self.nested_data['task'] = 'database'
        self.nested.write_text(json.dumps(self.nested_data))
        second = self.nested.parent.with_name('test-second-probe')
        shutil.copytree(self.nested.parent, second)
        receipt = self.gate.verify_shard(self.plan, self.root, 'a' * 40, '123', '2',
                                         'lifecycle', '2/3')
        self.assertIsNone(receipt['database_inventory_sha256'])
        jobs = [dict(id=index, name=f'test (lifecycle, {index}, 3, 3)',
                     status='completed', conclusion='success', run_id=123,
                     run_attempt=2, head_sha='a' * 40, labels=['docker-ci'])
                for index in (1, 2, 3)]
        annotations = {index: [dict(title=self.gate.RECEIPT_TITLE, annotation_level='notice',
                                   message=json.dumps({**receipt, 'shard': f'{index}/3'}))]
                       for index in (1, 2, 3)}
        self.assertEqual(self.gate.verify_receipts(self.plan, jobs, annotations,
                                                  'a' * 40, '123', '2'), 3)
        # The two filtered probes still require complete successful JUnit/cleanup evidence.
        (second / 'container/junit.xml').unlink()
        with self.assertRaises(OSError):
            self.gate.verify_shard(self.plan, self.root, 'a' * 40, '123', '2',
                                   'lifecycle', '2/3')

    def test_failure_probe_rejects_extra_failures_and_errors(self):
        self.lifecycle(1, 1)
        junit = self.nested.parent / 'container/junit.xml'
        expected = ('<testcase name="test_controlled_failure">'
                    '<failure>Expected lifecycle failure probe.</failure></testcase>')
        for extra in ('<testcase name="unexpected"><failure>bug</failure></testcase>',
                      '<testcase name="unexpected"><error>crash</error></testcase>',
                      '<testcase name="unexpected"><failure>Expected lifecycle failure probe.</failure></testcase>'):
            with self.subTest(extra=extra):
                junit.write_text('<testsuite>' + expected + extra + '</testsuite>')
                with self.assertRaisesRegex(ValueError, 'unexpected lifecycle failure'):
                    self.verify()

    def test_cancellation_requires_readiness_and_cleanup_proof(self):
        self.lifecycle(3, 143)
        with self.assertRaisesRegex(ValueError, 'cancellation and cleanup proof'):
            self.verify()
        (self.result.parent / 'output.log').write_text(
            'Cancellation probe ready\n'
            'Cancellation returned exit 143 and removed all project resources.\n')
        with self.assertRaisesRegex(ValueError, 'missing task shards'):
            self.verify()
        (self.result.parent / 'output.log').write_text(
            'Cancellation probe ready\n'
            'Cancellation returned exit 143 and removed all project resources.\n'
            'Cancellation never arrived.\n')
        with self.assertRaisesRegex(ValueError, 'backstop failure'):
            self.verify()

    def test_skipped_or_failed_junit_is_rejected(self):
        junit = self.nested.parent / 'container/junit.xml'
        for body in ('<skipped/>', '<failure/>', '<error/>'):
            with self.subTest(body=body):
                junit.write_text(f'<testsuite><testcase name="probe">{body}</testcase></testsuite>')
                with self.assertRaises(ValueError):
                    self.verify()

    def test_repository_inventory_must_execute_exactly_once(self):
        bundle = self.root / 'results-repository-contract-1-2'
        self.result.parents[2].rename(bundle)
        self.result = bundle / 'ci/application-1-token/result.json'
        self.plan['tasks'][0]['id'] = 'repository-contract'
        self.data['task'] = 'repository-contract'
        self.write()
        import shutil
        shutil.rmtree(bundle / 'testing')
        output = self.result.parent / 'output.log'
        inventory = dict(shard='1/1', discovered=1, discovered_ids=['test_a'], selected=['test_a'])
        output.write_text('test-inventory: ' + json.dumps(inventory) + '\ntest-start: test_a\n')
        self.assertEqual(self.verify(), 1)
        for count, selected, starts in ((2, ['test_a'], ['test_a']),
                                        (2, ['test_a', 'test_a'], ['test_a', 'test_a']),
                                        (1, ['test_a'], [])):
            inventory.update(discovered=count, selected=selected)
            output.write_text('test-inventory: ' + json.dumps(inventory) + '\n' +
                              ''.join('test-start: ' + item + '\n' for item in starts))
            with self.assertRaises(ValueError):
                self.verify()

    def test_repository_shards_require_identical_discovery_and_partition(self):
        import shutil
        shutil.rmtree(self.result.parents[2])
        self.plan['tasks'][0].update(id='repository-contract', shards=2)
        full = ['test_a', 'test_b', 'test_c', 'test_d']
        outputs = []
        for index in (1, 2):
            result = self.root / f'results-repository-contract-{index}-2/ci/probe/result.json'
            result.parent.mkdir(parents=True)
            result.write_text(json.dumps({**self.data, 'task': 'repository-contract',
                                          'shard': f'{index}/2'}))
            outputs.append(result.parent / 'output.log')
        def write(inventories, selections):
            for index, output in enumerate(outputs):
                inventory = dict(shard=f'{index + 1}/2', discovered=4,
                                 discovered_ids=inventories[index], selected=selections[index])
                output.write_text('test-inventory: ' + json.dumps(inventory) + '\n' +
                                  ''.join('test-start: ' + item + '\n' for item in selections[index]))
        write([full, full], [full[::2], full[1::2]])
        self.assertEqual(self.verify(), 2)
        conflicting = ['test_a', 'test_b', 'test_c', 'test_x']
        write([full, conflicting], [full[::2], conflicting[1::2]])
        with self.assertRaisesRegex(ValueError, 'conflicting inventories'):
            self.verify()
        write([full, full], [full[:2], full[2:]])
        with self.assertRaisesRegex(ValueError, 'deterministic shard'):
            self.verify()

    def test_manual_dispatch_rejects_feature_refs_before_checkout(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        for job in ('plan', 'verify'):
            # Every source-executing job rejects non-default dispatch before checkout.
            section = workflow.split(f'  {job}:\n', 1)[1]
            steps = section.split('    steps:\n', 1)[1]
            first = steps.split('      - name: Reject non-default manual dispatch', 1)[1].split('      - name:', 1)[0]
            self.assertLess(steps.index('Reject non-default manual dispatch'), steps.index('Check out'))
            self.assertIn("if: github.event_name == 'workflow_dispatch'", first)
            self.assertIn('DISPATCH_REF: ${{ github.ref }}', first)
            self.assertIn("DEFAULT_REF: ${{ format('refs/heads/{0}', github.event.repository.default_branch) }}", first)
            command = first.split('        run: ', 1)[1].strip()
            for ref, code in [('refs/heads/main', 0), ('refs/heads/feature', 1), ('refs/tags/main', 1)]:
                result = subprocess.run(['bash', '-e', '-c', command],
                                        env=dict(os.environ, DISPATCH_REF=ref, DEFAULT_REF='refs/heads/main'))
                self.assertEqual(result.returncode, code)

    def test_database_shard_requires_its_inventory_selection_and_junit(self):
        container = self.nested.parent / 'container'
        ids = ['Tests\\Database\\Probe::test_a#0', 'Tests\\Database\\Probe::test_a#1',
               'Tests\\Database\\Probe::test_b']
        source = ('<testSuite xmlns="https://xml.phpunit.de/testSuite">' +
                  ''.join('<testMethod id="' + item + '"/>' for item in ids) +
                  '</testSuite>').encode()
        (container / 'database-inventory.xml').write_bytes(source)
        selection = dict(shard='1/2', inventory_sha256=hashlib.sha256(source).hexdigest(),
                         discovered=3, selected=ids[:2])
        metadata = container / 'database-selection.json'
        metadata.write_text(json.dumps(selection))
        (container / 'junit.xml').write_text(
            '<testsuite><testcase class="Tests\\Database\\Probe" name="test_a with data set #0"/>'
            '<testcase class="Tests\\Database\\Probe" name="test_a with data set #1"/></testsuite>')
        self.gate.verify_database(container, '1/2')
        for field, value in [('inventory_sha256', '0' * 64), ('discovered', 2),
                             ('shard', '2/2'), ('selected', ids[2:])]:
            with self.subTest(field=field):
                metadata.write_text(json.dumps({**selection, field: value}))
                with self.assertRaises(ValueError):
                    self.gate.verify_database(container, '1/2')
        metadata.write_text(json.dumps(selection))
        (container / 'junit.xml').write_text(
            '<testsuite><testcase class="Tests\\Database\\Probe" name="test_a with data set #0"/></testsuite>')
        with self.assertRaises(ValueError):
            self.gate.verify_database(container, '1/2')

    def test_database_balances_expanded_cases_and_rejects_the_old_method_partition(self):
        container = self.nested.parent / 'container'
        heavy = [f'Tests\\Database\\Probe::test_b#{index}' for index in range(6)]
        ids = ['Tests\\Database\\Probe::test_a', *heavy,
               'Tests\\Database\\Probe::test_c', 'Tests\\Database\\Probe::test_d']
        for order in (ids, list(reversed(ids))):
            source = ('<testSuite>' + ''.join('<testMethod id="' + item + '"/>' for item in order) +
                      '</testSuite>').encode()
            (container / 'database-inventory.xml').write_bytes(source)
            selection = dict(shard='1/2', inventory_sha256=hashlib.sha256(source).hexdigest(),
                             discovered=len(ids), selected=heavy)
            (container / 'database-selection.json').write_text(json.dumps(selection))
            (container / 'junit.xml').write_text('<testsuite>' + ''.join(
                f'<testcase class="Tests\\Database\\Probe" name="test_b with data set #{index}"/>'
                for index in range(6)) + '</testsuite>')
            self.gate.verify_database(container, '1/2')
            selection['selected'] = [ids[0], ids[-2]]
            (container / 'database-selection.json').write_text(json.dumps(selection))
            with self.assertRaisesRegex(ValueError, 'deterministic shard'):
                self.gate.verify_database(container, '1/2')

    def test_database_isolates_expensive_workflows_and_rejects_mixed_or_missing_execution(self):
        container = self.nested.parent / 'container'
        history = (r'Tests\Database\ReportTest::'
                   'test_reports_page_keeps_runs_older_than_fifty_reachable_for_history_and_correction')
        evaluation = (r'Tests\Database\EvaluationTest::'
                      'test_controlled_complete_interval_freezes_pass_with_reproducible_inputs_and_safety_pending')
        stabilization = (r'Tests\Database\EvaluationTest::'
                         'test_final_grading_loads_nonterminal_stabilization_faults')
        ordinary = [rf'Tests\Database\Probe::test_case_{index:03d}' for index in range(60)]
        for dedicated in ([history], [evaluation], [stabilization], [history, evaluation, stabilization]):
            for order in ([*dedicated, *ordinary], [*reversed(ordinary), *reversed(dedicated)]):
                source = ('<testSuite>' + ''.join('<testMethod id="' + item + '"/>' for item in order)
                          + '</testSuite>').encode()
                (container / 'database-inventory.xml').write_bytes(source)
                reserved = len(dedicated)
                for index in range(1, 31):
                    selected = ([dedicated[index - 1]] if index <= reserved
                                else ordinary[index - 1 - reserved::30 - reserved])
                    selection = dict(shard=f'{index}/30', inventory_sha256=hashlib.sha256(source).hexdigest(),
                                     discovered=len(order), selected=selected)
                    (container / 'database-selection.json').write_text(json.dumps(selection))
                    (container / 'junit.xml').write_text('<testsuite>' + ''.join(
                        f'<testcase class="{item.split("::")[0]}" name="{item.split("::")[1]}"/>'
                        for item in selected) + '</testsuite>')
                    self.gate.verify_database(container, f'{index}/30')
                shard = f'{reserved}/30'
                selection.update(shard=shard, selected=sorted([dedicated[-1], ordinary[0]]))
                (container / 'database-selection.json').write_text(json.dumps(selection))
                with self.assertRaisesRegex(ValueError, 'deterministic shard'):
                    self.gate.verify_database(container, shard)
                selection['selected'] = [dedicated[-1]]
                (container / 'database-selection.json').write_text(json.dumps(selection))
                (container / 'junit.xml').write_text('<testsuite/>')
                with self.assertRaisesRegex(ValueError, 'execute exactly once'):
                    self.gate.verify_database(container, shard)

    def test_database_groups_classes_without_splitting_providers_or_accepting_old_assignments(self):
        container = self.nested.parent / 'container'
        groups = [[rf'Tests\Database\{name}::test_{method}#{dataset}'
                   for method in ('a', 'b') for dataset in range(2)]
                  for name in ('Alpha', 'Beta')]
        ids = groups[0] + groups[1]
        for order in (ids, list(reversed(ids))):
            source = ('<testSuite>' + ''.join('<testMethod id="' + item + '"/>' for item in order)
                      + '</testSuite>').encode()
            (container / 'database-inventory.xml').write_bytes(source)
            for index, selected in enumerate(reversed(groups), 1):
                shard = f'{index}/2'
                selection = dict(shard=shard, inventory_sha256=hashlib.sha256(source).hexdigest(),
                                 discovered=len(ids), selected=selected)
                metadata = container / 'database-selection.json'
                metadata.write_text(json.dumps(selection))

                def execution(items):
                    cases = []
                    for item in items:
                        owner, method = item.split('::')
                        name, dataset = method.split('#')
                        cases.append(f'<testcase class="{owner}" name="{name} with data set #{dataset}"/>')
                    (container / 'junit.xml').write_text('<testsuite>' + ''.join(cases) + '</testsuite>')

                execution(selected)
                self.gate.verify_database(container, shard)
                # Previous least-loaded-only assignment has the same size and full execution.
                old = sorted(groups[0][(index - 1) * 2:index * 2] +
                             groups[1][(index - 1) * 2:index * 2])
                metadata.write_text(json.dumps({**selection, 'selected': old}))
                execution(old)
                with self.assertRaisesRegex(ValueError, 'deterministic shard'):
                    self.gate.verify_database(container, shard)
                metadata.write_text(json.dumps(selection))
                for wrong in (selected[:-1], selected + selected[:1]):
                    execution(wrong)
                    with self.assertRaisesRegex(ValueError, 'execute exactly once'):
                        self.gate.verify_database(container, shard)

    def test_workflow_cannot_accept_a_pr_verifier_that_always_succeeds(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        block = textwrap.dedent(workflow.split('      - name: Verify current PR head and complete task evidence\n', 1)[1].split('\n  gate:', 1)[0].split('        run: |\n', 1)[1])
        (self.root / 'scripts/ci').mkdir(parents=True)
        (self.root / 'scripts/ci/gate.py').write_text('raise SystemExit(0)\n')
        (self.root / 'scripts/ci/plan.json').write_text('{"tasks": []}')
        (self.root / 'gate-artifacts').mkdir()
        for name, script in {
            'git': '#!/bin/sh\ncase "$1" in cat-file|diff) exit 0;; show) case "$2" in *gate.py) cat "$SOURCE_GATE";; *selection.py) cat "$SOURCE_SELECTION";; *plan.json) cat "$SOURCE_PLAN";; *ci-trusted-producers) :;; esac;; *) exit 64;; esac\n',
        }.items():
            path = self.root / name
            path.write_text(script)
            path.chmod(0o755)
        (self.root / 'sitecustomize.py').write_text(textwrap.dedent('''
            import io, json, os, urllib.request
            from pathlib import Path

            def urlopen(request, timeout):
                url = request.full_url
                assert request.get_header('Authorization') == 'Bearer synthetic-token'
                assert timeout in (10, 20)
                if '/pulls/' in url:
                    if os.environ.get('PR_READS'):
                        counter = Path(os.environ['PR_READS'])
                        counter.write_text(str(int(counter.read_text()) + 1))
                    data = {'head': {'sha': os.environ['TESTED_REVISION']},
                            'base': {'sha': os.environ.get('CURRENT_BASE', os.environ['BASE_REVISION'])}}
                elif url.endswith('/git/ref/heads/feature/one%2Btwo'):
                    changed = os.environ.get('CHANGE_AFTER_VERIFY') and int(Path(os.environ['PR_READS']).read_text()) > 1
                    data = {'object': {'sha': 'c' * 40 if changed else os.environ.get('CURRENT_HEAD_REF', os.environ['TESTED_REVISION'])}}
                elif url.endswith('/git/ref/heads/main'):
                    data = {'object': {'sha': os.environ.get('CURRENT_BASE_REF', os.environ['BASE_REVISION'])}}
                elif '/actions/runs/123/attempts/2/jobs?' in url:
                    data = {'jobs': json.loads(os.environ.get('PUBLISHED_JOBS', '[]'))}
                elif '/check-runs/1/annotations?' in url:
                    data = json.loads(os.environ['PUBLISHED_RECEIPTS'])
                else:
                    raise AssertionError(url)
                return io.BytesIO(json.dumps(data).encode())

            urllib.request.urlopen = urlopen
        '''))
        env = dict(os.environ, PATH=str(self.root) + ':' + os.environ['PATH'],
                   BASE_REVISION='b' * 40, TESTED_REVISION='a' * 40, PR_NUMBER='94',
                   PYTHONPATH=str(self.root), GH_TOKEN='synthetic-token',
                   CI_PYTHON='input=$1; shift; cd \"$input\"; exec \"$@\"',
                   PR_HEAD_REF='feature/one+two', PR_BASE_REF='main',
                   RUNNER_TEMP=str(self.root / 'runner'), GITHUB_WORKSPACE=str(self.root),
                   GITHUB_REPOSITORY='RandomDevelopment/asic-testbench', GITHUB_RUN_ID='123',
                   GITHUB_RUN_ATTEMPT='2', SOURCE_GATE=str(ROOT / 'scripts/ci/gate.py'), SOURCE_SELECTION=str(ROOT / 'scripts/ci/selection.py'),
                   SOURCE_PLAN=str(ROOT / 'scripts/ci/plan.json'), TASK_RESULTS=json.dumps(
                       {'plan': {'result': 'success'}, 'test': {'result': 'success'}}))
        result = subprocess.run(['bash', '-e', '-c', block], cwd=self.root,
                                env=env, capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn('missing shard jobs', result.stderr)
        env['CURRENT_BASE'] = 'retargeted-base'
        result = subprocess.run(['bash', '-e', '-c', block], cwd=self.root,
                                env=env, capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertIn('PR base changed during validation', result.stderr)
        env['CURRENT_BASE'] = 'b' * 40
        for field, message in [('CURRENT_HEAD_REF', 'PR head branch changed'),
                               ('CURRENT_BASE_REF', 'PR base branch changed')]:
            env[field] = 'c' * 40
            result = subprocess.run(['bash', '-e', '-c', block], cwd=self.root,
                                    env=env, capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
            self.assertIn(message, result.stderr)
            del env[field]

        plan = self.root / 'published-plan.json'
        plan.write_text(json.dumps({'tasks': [dict(id='application', shards=1,
                                                  groups=['full'], estimated_minutes_per_shard=2)]}))
        receipt = dict(schema_version=1, revision='a' * 40, run_id='123', run_attempt='2',
                       task='application', shard='1/1', repository_inventory_sha256=None,
                       database_inventory_sha256=None)
        counter = self.root / 'pr-reads'
        env.update(SOURCE_PLAN=str(plan), PR_READS=str(counter),
                   PUBLISHED_JOBS=json.dumps([dict(id=1, name='test (application, 1, 1, 2)',
                       status='completed', conclusion='success', run_id=123, run_attempt=2,
                       head_sha='a' * 40, labels=['docker-ci'],
                       check_run_url='https://api.github.com/repos/RandomDevelopment/asic-testbench/check-runs/1')]),
                   PUBLISHED_RECEIPTS=json.dumps([dict(title=self.gate.RECEIPT_TITLE,
                       annotation_level='notice', message=json.dumps(receipt))]))
        for change, expected in [('', 0), ('1', 1)]:
            counter.write_text('0')
            env['CHANGE_AFTER_VERIFY'] = change
            result = subprocess.run(['bash', '-e', '-c', block], cwd=self.root,
                                    env=env, capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, expected, result.stdout + result.stderr)
            self.assertEqual(counter.read_text(), '2')
            self.assertIn('CI gate passed: 1 current-head shards', result.stdout)
            if change:
                self.assertIn('PR head branch changed', result.stderr)

    def test_workflow_rejects_changed_evidence_producers_before_execution(self):
        workflow = (ROOT / '.github/workflows/ci-fleet-experimental.yml').read_text()
        step = workflow.split('      - name: Run isolated task shard\n', 1)[1].split('\n  verify:', 1)[0]
        self.assertIn('        run: |\n', step)
        block = textwrap.dedent(step.split('        run: |\n', 1)[1])
        selection = block.split('approved_revisions=', 1)[1].split('marker=', 1)[0]
        # This fixture exercises producer selection and execution, not result verification.
        block = block.split('trusted_root=$(mktemp -d)', 1)[0]
        gate_step = textwrap.dedent(workflow.split('      - name: Verify current PR head and complete task evidence\n', 1)[1].split('\n  gate:', 1)[0].split('        run: |\n', 1)[1])
        self.assertIn(selection, gate_step)
        repo = self.root / 'producer-checkout'
        repo.mkdir()
        def git(*args):
            return subprocess.check_output(['git', *args], cwd=repo, text=True).strip()
        git('init', '-q')
        git('config', 'user.name', 'Fixture')
        git('config', 'user.email', 'fixture@example.invalid')
        (repo / 'scripts/ci').mkdir(parents=True)
        (repo / 'scripts/ci/gate.py').write_text('# Trusted gate\n')
        runner = repo / 'scripts/ci/run.sh'
        runner.write_text('#!/bin/sh\nprintf executed > "$RUNNER_TEMP/executed"\n')
        runner.chmod(0o755)
        (repo / 'compose.test.yaml').write_text('trusted configuration\n')
        (repo / '.github').mkdir()
        approvals = repo / '.github/ci-trusted-producers'
        approvals.write_text('')
        git('add', '.')
        git('commit', '-qm', 'Trusted producer fixture')
        base = git('rev-parse', 'HEAD')
        env = dict(os.environ, BASE_REVISION=base, TESTED_REVISION=base,
                   TASK='application', SHARD='1/1', RUNNER_TEMP=str(self.root))
        result = subprocess.run(['bash', '-e', '-c', block], cwd=repo, env=env,
                                capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        marker = self.root / 'executed'
        self.assertTrue(marker.exists())
        for path in ('scripts/ci/run.sh', 'scripts/testing/probe.php', 'scripts/validate-adrs.py', 'Dockerfile.test',
                     'compose.test.yaml', 'docker/test/entrypoint.sh', '.dockerignore',
                     'composer.json', 'composer.lock', 'phpunit.xml', 'phpstan.neon',
                     'pint.json', 'package.json', 'package-lock.json', 'playwright.config.cjs'):
            with self.subTest(path=path):
                git('reset', '--hard', base)
                marker.unlink(missing_ok=True)
                changed = repo / path
                changed.parent.mkdir(parents=True, exist_ok=True)
                changed.write_text('untrusted producer\n')
                git('add', '.')
                git('commit', '-qm', 'Tampered producer fixture')
                env['TESTED_REVISION'] = git('rev-parse', 'HEAD')
                result = subprocess.run(['bash', '-e', '-c', block], cwd=repo, env=env,
                                        capture_output=True, text=True, timeout=10)
                self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
                self.assertIn('Evidence producers differ', result.stdout)
                self.assertFalse(marker.exists())

        git('reset', '--hard', base)
        runner.write_text('#!/bin/sh\nprintf approved > "$RUNNER_TEMP/executed"\n')
        git('add', '.')
        git('commit', '-qm', 'Reviewed future producer fixture')
        approved = git('rev-parse', 'HEAD')
        git('reset', '--hard', base)
        approvals.write_text(approved + '\n')
        git('add', '.')
        git('commit', '-qm', 'Authorize reviewed producer without changing payload')
        authorized_base = git('rev-parse', 'HEAD')
        env.update(BASE_REVISION=authorized_base, TESTED_REVISION=authorized_base)
        result = subprocess.run(['bash', '-e', '-c', block], cwd=repo, env=env,
                                capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(marker.read_text(), 'executed')
        git('cherry-pick', approved)
        env['TESTED_REVISION'] = git('rev-parse', 'HEAD')
        marker.unlink()
        result = subprocess.run(['bash', '-e', '-c', block], cwd=repo, env=env,
                                capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(marker.read_text(), 'approved')

        # An approval added only by the proposed head cannot authorize its payload.
        env['BASE_REVISION'] = base
        marker.unlink()
        result = subprocess.run(['bash', '-e', '-c', block], cwd=repo, env=env,
                                capture_output=True, text=True, timeout=10)
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertFalse(marker.exists())

        # Proposed metadata is checked, but is never an authorization source.
        for value in ('not-a-sha', 'f' * 40):
            with self.subTest(approval=value):
                git('reset', '--hard', base)
                approvals.write_text(value + '\n')
                git('add', '.')
                git('commit', '-qm', 'Invalid proposed approval fixture')
                env['TESTED_REVISION'] = git('rev-parse', 'HEAD')
                result = subprocess.run(['bash', '-e', '-c', block], cwd=repo, env=env,
                                        capture_output=True, text=True, timeout=10)
                self.assertNotEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertFalse(marker.exists())


if __name__ == '__main__':
    unittest.main()
