import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch
from urllib.parse import urlsplit
import xml.etree.ElementTree as ET

APPLIANCE_DIR = Path(__file__).resolve().parents[1] / 'scripts/appliance'
sys.path.insert(0, str(APPLIANCE_DIR))
from printer_admission import CUPS_VERSION

RELEASE_TOOLS = str(APPLIANCE_DIR.parent / 'release') + ':' + str(APPLIANCE_DIR)
spec = importlib.util.spec_from_file_location('mvp', APPLIANCE_DIR / 'build-mvp.py')
mvp = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mvp)

cups_spec = importlib.util.spec_from_file_location('cups_sync', APPLIANCE_DIR / 'cups-sync.py')
cups_sync = importlib.util.module_from_spec(cups_spec)
cups_spec.loader.exec_module(cups_sync)


class AppliancePackageTest(unittest.TestCase):
    def setUp(self):
        self.admission_dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.admission_dir.cleanup)
        grants = patch.object(cups_sync, 'GRANTS', Path(self.admission_dir.name) / 'destinations')
        grants.start()
        self.addCleanup(grants.stop)
        policy = patch.object(cups_sync, 'admit_queues', side_effect=self.admission_fixture)
        policy.start()
        self.addCleanup(policy.stop)
        package = patch.object(cups_sync, 'patched_cups', return_value=True)
        package.start()
        self.addCleanup(package.stop)

    @staticmethod
    def admission_fixture(queues, denied_networks, denied_hosts):
        grants = {}
        for queue, uri in queues.items():
            if cups_sync.eligible_entry(queue, uri):
                target = urlsplit(uri)
                if target.hostname.startswith('192.0.2.') and target.port == 631 and target.hostname not in denied_hosts:
                    grants[queue] = uri
        return grants, ''.join(f'30000 1048576 {queue} {uri}\n' for queue, uri in grants.items()).encode()

    def test_web_image_with_the_same_version_must_match_the_appliance_notice_lock(self):
        version = '0.1.0-dev.5'
        revision = 'a' * 40
        lock_hash = mvp.sha(mvp.ROOT / 'composer.lock')
        with patch.object(mvp.subprocess, 'check_output', return_value=f'{version}\n{revision}\n{lock_hash}'):
            self.assertEqual(mvp.verify_web_image('image-id', version), revision)
        with patch.object(mvp.subprocess, 'check_output', return_value=f'{version}\n{revision}\n' + '0' * 64):
            with self.assertRaisesRegex(ValueError, 'Composer lock does not match'):
                mvp.verify_web_image('image-id', version)

    def test_console_checks_running_web_even_when_saved_compose_is_unreadable(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'bench-config').mkdir()
            (root / 'instance.env').touch()
            (root / 'compose.json').write_text('invalid compose file')
            docker = root / 'docker'
            docker.write_text(f'''#!/bin/bash
set -eu
case "$1" in
  ps)
    [[ "$3" == 'label=com.docker.compose.project.config_files={root}/compose.json' ]]
    [[ "$5" == 'label=com.docker.compose.service=web' ]]
    echo a0009cf3abcd ;;
  exec)
    [[ "$*" == 'exec --workdir /workspace a0009cf3abcd php artisan app:setup-status --no-ansi --no-interaction' ]]
    [[ "${{STATUS_EXIT:-0}}" == 0 ]] || exit "$STATUS_EXIT"
    echo 'Setup complete.' ;;
  *) exit 2 ;;
esac
''')
            docker.chmod(0o755)
            command = [
                'python3', '-B', str(APPLIANCE_DIR / 'console_banner.py'),
                '--instance', str(root), '--address-file', str(root / 'address.json'),
                '--issue', str(root / 'issue'), '--tty', str(root / 'tty1'), '--serial', str(root / 'ttyS0'),
            ]
            env = {**os.environ, 'PATH': f'{root}:{os.environ["PATH"]}'}
            subprocess.run(command, env=env, check=True, capture_output=True)
            self.assertIn('Setup complete.', (root / 'issue').read_text())
            self.assertIn('links', json.loads((root / 'bench-config/network.json').read_bytes()))
            failed = subprocess.run(command, env={**env, 'STATUS_EXIT': '5'}, check=True, capture_output=True, text=True)
            self.assertIn('setup status command exited with status 5', failed.stderr)
            self.assertNotIn('Setup complete.', (root / 'issue').read_text())

    def create_host_bridge_root(self, host_root):
        (host_root / 'usr/sbin').mkdir(parents=True, exist_ok=True)
        (host_root / 'usr/sbin/cupsd').write_text('')
        (host_root / 'usr/sbin/lpadmin').write_text('')
        (host_root / 'usr/lib/testbench-release').mkdir(parents=True, exist_ok=True)
        (host_root / 'usr/lib/testbench-release/cups-sync.py').write_text('')
        (host_root / 'etc/cups').mkdir(parents=True, exist_ok=True)
        (host_root / 'etc/cups/cupsd.conf').write_text('Allow 172.30.88.0/24\n')
        (host_root / 'etc/nftables.conf').write_text('ip daddr 172.30.88.1 tcp dport 631 accept;\n')
        wants = host_root / 'etc/systemd/system/multi-user.target.wants'
        wants.mkdir(parents=True, exist_ok=True)
        (wants / 'testbench-cups-sync.path').write_text('')
        status = host_root / 'var/lib/dpkg/status'
        status.parent.mkdir(parents=True, exist_ok=True)
        status.write_text(''.join(f'Package: {name}\nStatus: install ok installed\nVersion: {CUPS_VERSION}\nArchitecture: amd64\n\n'
                                  for name in ('cups-daemon', 'libcups2t64')))

    def prepare_instance(self, instance, host_root=None):
        if host_root is None:
            host_root = instance.parent / 'host-root'
            self.create_host_bridge_root(host_root)
        source = (APPLIANCE_DIR / 'start.sh').read_text()
        configuration = source.split('update_state() {', 1)[0]
        configuration = configuration.replace('cd /opt/testbench', 'cd ' + str(instance.parent))
        configuration = configuration.replace('/var/lib/testbench/instance', str(instance))
        subprocess.run(['bash', '-e'], input=configuration, text=True, check=True,
                       env={**os.environ, 'TESTBENCH_HOST_ROOT': str(host_root), 'TESTBENCH_RELEASE_DIR': RELEASE_TOOLS})

    def web_mounts(self, instance):
        return [
            '/run/testbench-debug:/run/testbench-debug:ro',
            '/run/testbench-network:/run/testbench-network:ro',
            f'{instance}/update-public:/run/testbench-update:ro',
            f'{instance}/update-preferences:/run/testbench-update-preferences:rw',
            f'{instance}/bench-config:/run/testbench-bench:rw',
            f'{instance}/printer-bridge:/run/testbench-printer:rw',
        ]

    def expected_role_env(self):
        return {
            'TESTBENCH_APPLIANCE_MODE': '${TESTBENCH_APPLIANCE_MODE:-false}',
            'TESTBENCH_BENCH_ENABLED': '${TESTBENCH_BENCH_ENABLED:-false}',
            'PRINT_LIVE_ENABLED': '${PRINT_LIVE_ENABLED:-false}',
            'PRINT_TOPOLOGY_REVIEWED': '${PRINT_TOPOLOGY_REVIEWED:-false}',
            'PRINT_DENIED_NETWORKS': '${PRINT_DENIED_NETWORKS:-}',
            'PRINT_DENIED_HOSTS': '${PRINT_DENIED_HOSTS:-}',
            'PRINT_USERNAME': '${PRINT_USERNAME:-}',
            'PRINT_PASSWORD': '${PRINT_PASSWORD:-}',
            'PRINT_CREDENTIAL_URI': '${PRINT_CREDENTIAL_URI:-}',
        }

    def test_legacy_instance_gains_appliance_mode_without_replacing_secrets_or_data(self):
        with tempfile.TemporaryDirectory() as temporary:
            instance = Path(temporary) / 'instance'
            instance.mkdir()
            original = 'APP_KEY=retained-instance-key\nDB_PASSWORD=retained-database-password\nTESTBENCH_SETUP_CODE=retained-old-code'
            (instance / 'instance.env').write_text(original)
            document = {
                'services': {
                    role: {'image': 'retained-image', 'restart': 'unless-stopped', 'environment': {'RETAINED': 'value'}}
                    for role in ['web', 'worker', 'scheduler', 'proxy', 'observation-agent']
                },
                'volumes': {'retained-data': {}},
            }
            (instance / 'compose.json').write_text(json.dumps(document))
            self.prepare_instance(instance)
            self.assertEqual((instance / 'instance.env').read_text(), original + '\nTESTBENCH_APPLIANCE_MODE=true\n')
            upgraded = json.loads((instance / 'compose.json').read_bytes())
            for service in document['services'].values():
                service['restart'] = 'no'
            for role in ['web', 'worker', 'scheduler']:
                env = upgraded['services'][role]['environment']
                for key, value in self.expected_role_env().items():
                    self.assertEqual(env.pop(key), value)
                self.assertEqual(upgraded['services'][role].pop('networks'), ['application', 'printer-egress'])
            self.assertEqual(upgraded['services']['web'].pop('volumes'), self.web_mounts(instance))
            agent_env = upgraded['services']['observation-agent']['environment']
            for key in ('BITMAIN_BENCH_USERNAME', 'BITMAIN_BENCH_PASSWORD', 'ASIC_RS_AUTH_JSON'):
                self.assertEqual(agent_env.pop(key), f'${{{key}:-}}')
            self.assertEqual(upgraded['services']['observation-agent'].pop('volumes'), [f'{instance}/bench-config:/run/testbench-bench:ro'])
            self.assertIn('printer-egress', upgraded.pop('networks'))
            self.assertEqual(upgraded, document)
            preferences = instance / 'update-preferences/preferences.json'
            self.assertEqual(json.loads(preferences.read_bytes()), {'automatic': False})
            self.assertEqual(preferences.stat().st_mode & 0o777, 0o660)
            self.assertEqual(preferences.parent.stat().st_mode & 0o777, 0o755)
            self.assertEqual((instance / 'update-public').stat().st_mode & 0o777, 0o755)
            self.assertEqual((instance / 'bench-config').stat().st_mode & 0o777, 0o750)
            self.assertEqual((instance / 'bench-config/config.json').stat().st_mode & 0o777, 0o660)
            self.assertEqual(json.loads((instance / 'bench-config/config.json').read_bytes()), {})
            self.assertEqual((instance / 'printer-bridge').stat().st_mode & 0o777, 0o755)
            self.assertEqual((instance / 'printer-bridge/queue.json').stat().st_mode & 0o777, 0o660)
            self.assertEqual(json.loads((instance / 'printer-bridge/queue.json').read_bytes()), {})
            self.assertEqual((instance / 'printer-bridge/status.json').stat().st_mode & 0o777, 0o644)
            self.assertEqual(json.loads((instance / 'printer-bridge/status.json').read_bytes())['state'], 'unconfigured')
            preferences.write_text('{"automatic":true}')
            (instance / 'update-status.json').write_text('{"state":"current","owner":"root-only","checked_at":123}')
            before = {name: (instance / name).read_bytes() for name in ['instance.env', 'compose.json']}
            self.prepare_instance(instance)
            self.assertEqual(before, {name: (instance / name).read_bytes() for name in before})
            self.assertEqual(json.loads(preferences.read_bytes()), {'automatic': True})
            self.assertEqual(json.loads((instance / 'update-public/status.json').read_bytes()), {'state': 'current', 'checked_at': 123})

    def test_existing_explicit_protection_settings_are_preserved(self):
        with tempfile.TemporaryDirectory() as temporary:
            instance = Path(temporary) / 'instance'
            instance.mkdir()
            original = 'APP_KEY=retained-key\nexport TESTBENCH_APPLIANCE_MODE="false"\n'
            (instance / 'instance.env').write_text(original)
            document = {'services': {role: {'environment': {'TESTBENCH_APPLIANCE_MODE': 'false'}} for role in ['web', 'worker', 'scheduler']}}
            (instance / 'compose.json').write_text(json.dumps(document))
            self.prepare_instance(instance)
            self.assertEqual((instance / 'instance.env').read_text(), original)
            upgraded = json.loads((instance / 'compose.json').read_bytes())
            for role in ['web', 'worker', 'scheduler']:
                self.assertEqual(upgraded['services'][role]['environment']['TESTBENCH_APPLIANCE_MODE'], 'false')
                self.assertEqual(upgraded['services'][role]['networks'], ['application', 'printer-egress'])
            self.assertEqual(upgraded['services']['web']['volumes'], self.web_mounts(instance))

    def test_legacy_instance_without_host_cups_does_not_advertise_printer_bridge(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            instance = root / 'instance'
            instance.mkdir()
            empty_host = root / 'old-host'
            empty_host.mkdir()
            (instance / 'instance.env').write_text('APP_KEY=retained-instance-key\n')
            document = {'services': {role: {'image': 'retained-image'} for role in ['web', 'worker', 'scheduler']}}
            (instance / 'compose.json').write_text(json.dumps(document))
            self.prepare_instance(instance, host_root=empty_host)
            self.assertFalse((instance / 'printer-bridge').exists())
            upgraded = json.loads((instance / 'compose.json').read_bytes())
            self.assertNotIn('printer-egress', upgraded.get('networks', {}))
            self.assertNotIn(f'{instance}/printer-bridge:/run/testbench-printer:rw', upgraded['services']['web']['volumes'])

    def test_start_sh_runs_boot_recovery_before_migrations_and_skips_compose_rewrite_during_activating(self):
        source = (APPLIANCE_DIR / 'start.sh').read_text()
        for initial_state, final_state, expect_migrate in (
            ('activating', 'rolled_back', True),
            ('downloading', 'downloading', True),
            ('activating', 'recovery_required', False),
            ('recovery_required', 'recovery_required', False),
            ('corrupt', 'recovery_required', False),
            ('unknown', 'recovery_required', False),
            ('duplicate', 'recovery_required', False),
            ('release_pending', 'recovery_required', False),
        ):
            with self.subTest(initial_state=initial_state, final_state=final_state), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary)
                instance = root / 'instance'
                instance.mkdir()
                host_root = root / 'host'
                self.create_host_bridge_root(host_root)
                (instance / 'instance.env').write_text('APP_KEY=k\n')
                (instance / 'images-loaded').write_text('')
                candidate = {'services': {role: {'image': 'candidate-image'} for role in ('database', 'web', 'worker', 'scheduler')}}
                (instance / 'compose.json').write_text(json.dumps(candidate))
                status_payloads = {'corrupt': '{', 'duplicate': '{"state":"activating","state":"disabled"}'}
                (instance / 'update-status.json').write_text(status_payloads.get(initial_state, json.dumps({'state': initial_state, 'completion_state': 'current'})))
                self.prepare_instance(instance, host_root=host_root)
                if initial_state not in ('release_pending', 'downloading'):
                    self.assertEqual(json.loads((instance / 'compose.json').read_text()), candidate)

                bin_dir = root / 'bin'
                bin_dir.mkdir()
                log_file = root / 'calls.log'
                (host_root / 'usr/lib/testbench-release/cups-sync.py').write_text(
                    f'with open({str(log_file)!r}, "a") as log: log.write("cups boot\\n")\n'
                )
                docker_bin = bin_dir / 'docker'
                docker_bin.write_text(f'#!/bin/bash\necho "docker $*" >> {json.dumps(str(log_file))}\n')
                docker_bin.chmod(0o755)
                fake_update = root / 'fake-update.py'
                fake_update.write_text(
                    'import json, pathlib, sys\n'
                    f'with open({json.dumps(str(log_file))}, "a") as f:\n'
                    '    f.write("update " + " ".join(sys.argv[1:]) + "\\n")\n'
                    f'p = pathlib.Path({json.dumps(str(instance / "update-status.json"))})\n'
                    f'p.write_text(json.dumps({{"state": {json.dumps(final_state)}}}))\n'
                )
                fake_console = root / 'fake-console'
                fake_console.write_text(f'#!/bin/bash\necho "console" >> {json.dumps(str(log_file))}\n')
                fake_console.chmod(0o755)

                script = source
                script = script.replace('cd /opt/testbench', 'cd ' + str(root))
                script = script.replace('/var/lib/testbench/instance', str(instance))
                script = script.replace('/usr/lib/testbench-release/update.py', str(fake_update))
                script = script.replace('/usr/local/sbin/testbench-console', str(fake_console))
                result = subprocess.run(['bash', '-e'], input=script, text=True, check=False,
                               env={**os.environ, 'PATH': f'{bin_dir}:' + os.environ['PATH'], 'TESTBENCH_HOST_ROOT': str(host_root), 'TESTBENCH_RELEASE_DIR': RELEASE_TOOLS})

                self.assertEqual(result.returncode, 0 if expect_migrate else 1)
                calls = log_file.read_text().splitlines()
                if initial_state == 'downloading':
                    self.assertEqual(calls[0], 'cups boot')
                    self.assertTrue(any('migrate --force' in line for line in calls))
                    self.assertFalse(any('--recover-only' in line for line in calls))
                    continue
                if initial_state == 'release_pending':
                    self.assertIn('--recover-only', calls[-3])
                    self.assertIn(' stop web worker scheduler', calls[-2])
                    self.assertEqual(calls[-1], 'console')
                    continue
                self.assertIn(' stop web worker scheduler', calls[0])
                if initial_state == 'activating':
                    self.assertEqual(calls[1], 'cups boot')
                    self.assertIn('database', calls[2])
                    self.assertIn('--recover-only', calls[3])
                if expect_migrate:
                    recover_idx = next(i for i, line in enumerate(calls) if '--recover-only' in line)
                    migrate_idx = next(i for i, line in enumerate(calls) if 'migrate --force' in line)
                    self.assertLess(calls.index('cups boot'), recover_idx)
                    self.assertLess(calls.index('cups boot'), migrate_idx)
                else:
                    self.assertFalse(any('migrate --force' in line for line in calls))
                    self.assertFalse(any(' up -d ' in line and not line.endswith(' database') for line in calls))
                    stop_calls = [i for i, line in enumerate(calls) if ' stop web worker scheduler' in line]
                    console_idx = calls.index('console')
                    self.assertGreater(len(stop_calls), 0)
                    self.assertLess(stop_calls[-1], console_idx)

        # A failing Compose stop or a missing updater helper during activating must abort startup before migrations.
        for mode in ('stop_fails', 'missing_helper'):
            with self.subTest(mode=mode), tempfile.TemporaryDirectory() as temporary:
                root = Path(temporary)
                instance = root / 'instance'
                instance.mkdir()
                host_root = root / 'host'
                self.create_host_bridge_root(host_root)
                (instance / 'instance.env').write_text('APP_KEY=k\n')
                (instance / 'images-loaded').write_text('')
                candidate = {'services': {role: {'image': 'candidate-image'} for role in ('database', 'web', 'worker', 'scheduler')}}
                (instance / 'compose.json').write_text(json.dumps(candidate))
                (instance / 'update-status.json').write_text(json.dumps({'state': 'activating'}))
                self.prepare_instance(instance, host_root=host_root)

                bin_dir = root / 'bin'
                bin_dir.mkdir()
                log_file = root / 'calls.log'
                docker_bin = bin_dir / 'docker'
                stop_exit = 1 if mode == 'stop_fails' else 0
                docker_bin.write_text(
                    '#!/bin/bash\n'
                    f'echo "docker $*" >> {json.dumps(str(log_file))}\n'
                    'for arg in "$@"; do\n'
                    f'  if [[ "$arg" == "stop" ]]; then exit {stop_exit}; fi\n'
                    'done\n'
                )
                docker_bin.chmod(0o755)
                fake_console = root / 'fake-console'
                fake_console.write_text(f'#!/bin/bash\necho "console" >> {json.dumps(str(log_file))}\n')
                fake_console.chmod(0o755)

                script = source
                script = script.replace('cd /opt/testbench', 'cd ' + str(root))
                script = script.replace('/var/lib/testbench/instance', str(instance))
                if mode == 'missing_helper':
                    script = script.replace('/usr/lib/testbench-release/update.py', str(root / 'absent-update.py'))
                script = script.replace('/usr/local/sbin/testbench-console', str(fake_console))
                res = subprocess.run(['bash', '-e'], input=script, text=True, capture_output=True,
                                     env={**os.environ, 'PATH': f'{bin_dir}:' + os.environ['PATH'], 'TESTBENCH_HOST_ROOT': str(host_root), 'TESTBENCH_RELEASE_DIR': RELEASE_TOOLS})
                self.assertNotEqual(res.returncode, 0)
                calls = log_file.read_text().splitlines()
                self.assertIn(' stop web worker scheduler', calls[0])
                self.assertFalse(any('--recover-only' in line for line in calls))
                self.assertFalse(any('migrate --force' in line for line in calls))
                self.assertFalse(any(' up -d ' in line for line in calls))

    def test_packager_installs_bounded_persistent_journal_and_debug_timer(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            units = root / 'etc/systemd/system'
            (units / 'timers.target.wants').mkdir(parents=True)
            (root / 'usr/lib/testbench-release').mkdir(parents=True)
            mvp.install_debug_logs(root)
            self.assertIn('/var/lib/testbench/journal /var/log/journal', (root / 'etc/fstab').read_text())
            self.assertIn('x-systemd.requires-mounts-for=/var/lib/testbench', (root / 'etc/fstab').read_text())
            journal = (root / 'etc/systemd/journald.conf.d/testbench.conf').read_text()
            self.assertIn('Storage=persistent', journal)
            self.assertIn('SystemMaxUse=128M', journal)
            self.assertTrue((units / 'timers.target.wants/testbench-debug-logs.timer').is_file())

    def test_build_compose_disables_automatic_restart_and_isolates_printer_egress(self):
        base = {
            'services': {
                name: {
                    'image': f'old-{name}',
                    'restart': 'unless-stopped',
                    'environment': {},
                    'healthcheck': {},
                    'networks': ['application'],
                }
                for name in ('web', 'worker', 'scheduler', 'database', 'proxy')
            },
            'volumes': {'storage': {}},
        }
        ids = {role: 'sha256:' + str(i) * 64 for i, role in enumerate(('web', 'proxy', 'observation-agent', 'database'), 1)}
        compose = mvp.build_compose(base, ids)
        for service in compose['services'].values():
            self.assertEqual(service['restart'], 'no')
        for role in ('web', 'worker', 'scheduler'):
            self.assertIn('printer-egress', compose['services'][role]['networks'])
            self.assertIn('PRINT_LIVE_ENABLED', compose['services'][role]['environment'])
        self.assertNotIn('printer-egress', compose['services']['discovery-worker']['networks'])
        self.assertIn('/run/testbench-network:/run/testbench-network:ro',
                      compose['services']['web']['volumes'])
        self.assertIn('/var/lib/testbench/instance/bench-config:/run/testbench-bench:ro',
                      compose['services']['observation-agent']['volumes'])

    def test_install_printer_bridge_writes_cups_config_and_enables_units(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            key = root / 'etc/ssl/private/ssl-cert-snakeoil.key'
            cert = root / 'etc/ssl/certs/ssl-cert-snakeoil.pem'
            for path in (key, cert):
                path.parent.mkdir(parents=True)
                path.write_bytes(b'disposable test file')
            link = cert.with_name('12345678.0')
            link.symlink_to(cert.name)
            ca = cert.with_name('ca-certificates.crt')
            ca.touch()
            mvp.install_printer_bridge(root)
            self.assertEqual(list(key.parent.iterdir()), [])
            self.assertEqual(list(cert.parent.iterdir()), [ca])
            cupsd = (root / 'etc/cups/cupsd.conf').read_text()
            self.assertIn('Listen 0.0.0.0:631', cupsd)
            self.assertIn('Allow 172.30.88.0/24', cupsd)
            self.assertIn('DefaultEncryption Never', cupsd)
            self.assertIn('<Location /jobs>', cupsd)
            self.assertIn('  <Limit CUPS-Get-Printers>\n    Order allow,deny\n    Allow localhost\n    Allow 127.0.0.1\n  </Limit>', cupsd)
            discovery_socket = root / 'etc/systemd/system/sockets.target.wants/testbench-printer-discovery.socket'
            self.assertTrue(discovery_socket.is_symlink())
            self.assertIn('SocketMode=0660', discovery_socket.read_text())
            self.assertIn('disable-publishing=yes', (root / 'etc/avahi/avahi-daemon.conf').read_text())
            self.assertNotIn('Order deny,allow', cupsd)
            policy_section = cupsd.split('<Policy default>', 1)[1].split('</Policy>', 1)[0]
            self.assertIn('JobPrivateAccess all', policy_section)
            limits = re.findall(r'<Limit ([^>]+)>(.*?)</Limit>', policy_section, flags=re.DOTALL)
            self.assertEqual(len(limits), 4)
            bridge_ops, discovery_ops, admin_ops, fallback_ops = limits
            self.assertEqual(discovery_ops[0], 'CUPS-Get-Printers')
            self.assertNotIn('172.30.88.0/24', discovery_ops[1])
            self.assertEqual(bridge_ops[0].split(), ['Print-Job', 'Get-Printer-Attributes', 'Get-Job-Attributes', 'Cancel-Job'])
            self.assertIn('Allow 172.30.88.0/24', bridge_ops[1])
            self.assertEqual(admin_ops[0].split(), ['Validate-Job', 'Cancel-Jobs', 'Cancel-My-Jobs', 'Close-Job', 'CUPS-Get-Document'])
            self.assertEqual(fallback_ops[0].split(), ['All'])
            for protected_body in (admin_ops[1], fallback_ops[1]):
                self.assertIn('AuthType Default', protected_body)
                self.assertIn('Require user @SYSTEM', protected_body)
                self.assertIn('Allow localhost', protected_body)
                self.assertNotIn('172.30.88.0/24', protected_body)
            self.assertTrue((root / 'usr/lib/testbench-release/cups-sync.py').is_file())
            service_unit = (root / 'etc/systemd/system/testbench-cups-sync.service').read_text()
            self.assertIn('StartLimitIntervalSec=0', service_unit)
            self.assertIn('ConditionPathIsDirectory=/var/lib/testbench/instance/printer-bridge', service_unit)
            self.assertNotIn('ConditionPathExists=/var/lib/testbench/instance/printer-bridge/queue.json', service_unit)
            path_unit = (root / 'etc/systemd/system/testbench-cups-sync.path').read_text()
            self.assertIn('PathModified=/var/lib/testbench/instance/printer-bridge/queue.json', path_unit)
            self.assertIn('PathModified=/var/lib/testbench/instance/instance.env', path_unit)
            wants = root / 'etc/systemd/system/multi-user.target.wants'
            self.assertTrue((wants / 'testbench-cups-sync.service').is_symlink())
            self.assertTrue((wants / 'testbench-cups-sync.path').is_symlink())
            self.assertTrue((wants / 'cups.service').is_symlink())
            dropin = (root / 'etc/systemd/system/cups.service.d/testbench-hold.conf').read_text()
            self.assertIn('ExecStartPost=/usr/bin/systemctl --no-block restart testbench-cups-sync.service', dropin)

    def test_saved_cups_queues_are_paused_before_scheduler_start(self):
        with tempfile.TemporaryDirectory() as temporary:
            path = Path(temporary) / 'printers.conf'
            original = (b'<DefaultPrinter Office>\nDeviceURI ipp://192.0.2.20:631/ipp/print\n'
                        b'State Idle\nStateMessage test\n</DefaultPrinter>\n'
                        b'<Printer Warehouse>\nState Stopped\n</Printer>\n')
            for saved in (path, path.with_suffix('.conf.O')):
                with self.subTest(saved=saved.name):
                    saved.write_bytes(original)
                    saved.chmod(0o600)
                    with patch('sys.argv', ['cups-sync.py', '--hold-printers', str(path)]):
                        cups_sync.main()
                    self.assertEqual(saved.read_bytes(), original.replace(b'State Idle', b'State Stopped'))
                    self.assertEqual(saved.stat().st_mode & 0o777, 0o600)
                    saved.unlink()

    def test_already_absent_cups_queue_requires_scheduler_confirmation(self):
        for exit_code, stdout, stderr, absent in (
            (1, b'', b'lpstat: No destinations added.\n', True),
            (0, b'printer Other is idle.\n', b'', True),
            (0, b'printer OFFICE is idle.\n', b'', False),
            (1, b'', b'lpstat: Scheduler is not running.\n', False),
        ):
            with self.subTest(stderr=stderr, stdout=stdout), patch.object(cups_sync, 'run_command', side_effect=OSError), \
                    patch.object(cups_sync.subprocess, 'run', return_value=subprocess.CompletedProcess(
                        [], exit_code, stdout, stderr)):
                self.assertEqual(cups_sync.revoke_queue('Office'), absent)

    def test_offline_cups_queue_does_not_block_boot_when_revoked(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            config, status, env_file = (root / name for name in ('queue.json', 'status.json', 'instance.env'))
            target = 'ipp://192.0.2.20:631/ipp/print'
            config.write_text(json.dumps({'queues': {'Offline': target, 'Ready': target}}))
            env_file.write_text('PRINT_LIVE_ENABLED=true\nPRINT_TOPOLOGY_REVIEWED=true\nPRINT_DENIED_NETWORKS=127.0.0.0/8\n')

            def command(args):
                if args[:3] == ['lpadmin', '-p', 'Offline']:
                    raise OSError('printer offline')

            with patch.object(cups_sync, 'run_command', side_effect=command) as run:
                self.assertEqual(cups_sync.sync(config, status, env_file, boot=True), 0)
                run.assert_any_call(['lpadmin', '-x', 'Offline'])
            queues = json.loads(status.read_text())['queues']
            self.assertEqual(queues['Offline']['error'], 'cups_sync_failed')
            self.assertEqual(queues['Ready']['state'], 'ready')

    def test_staged_cups_queue_waits_for_policy_then_activates(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            config, status, env_file = (root / name for name in ('queue.json', 'status.json', 'instance.env'))
            target = 'ipp://192.0.2.20:631/ipp/print'
            config.write_text(json.dumps({'queues': {'Office': target}}))
            with patch.object(cups_sync, 'run_command') as command:
                for live, reviewed in (('false', 'true'), ('true', 'false')):
                    env_file.write_text(f'PRINT_LIVE_ENABLED={live}\nPRINT_TOPOLOGY_REVIEWED={reviewed}\n')
                    self.assertEqual(cups_sync.sync(config, status, env_file), 0)
                    self.assertEqual(json.loads(status.read_text())['state'], 'pending_policy')
                    self.assertIsNone(json.loads(status.read_text())['error'])
                    self.assertEqual(cups_sync.GRANTS.read_bytes(), b'')
                command.assert_not_called()
                env_file.write_text('PRINT_LIVE_ENABLED=true\nPRINT_TOPOLOGY_REVIEWED=true\nPRINT_DENIED_NETWORKS=127.0.0.0/8\n')
                self.assertEqual(cups_sync.sync(config, status, env_file), 0)
                command.assert_any_call(['lpadmin', '-p', 'Office', '-v', target, '-m', 'everywhere'])
                self.assertEqual(json.loads(status.read_text())['queues']['Office']['state'], 'ready')

    def test_cups_boot_with_disabled_policy_requires_revocation(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            config, status, env_file = (root / name for name in ('queue.json', 'status.json', 'instance.env'))
            target = 'ipp://192.0.2.20:631/ipp/print'
            config.write_text(json.dumps({'queues': {'Office': target}}))
            env_file.write_text('PRINT_LIVE_ENABLED=false\n')
            managed = root / 'managed.json'
            cups_sync.save_managed(managed, {'office': target}, {'office': 'Office'})
            argv = ['cups-sync.py', '--boot', '--config', str(config), '--status', str(status), '--env-file', str(env_file)]
            with patch('sys.argv', argv):
                with patch.object(cups_sync, 'run_command', side_effect=OSError), self.assertRaises(SystemExit) as blocked:
                    cups_sync.main()
                self.assertEqual(blocked.exception.code, 1)
                self.assertEqual(json.loads(status.read_text())['error'], 'cups_revoke_failed')
                self.assertEqual(cups_sync.GRANTS.read_bytes(), b'')
                with patch.object(cups_sync, 'run_command', side_effect=OSError):
                    self.assertEqual(cups_sync.sync(config, status, env_file), 1)
                self.assertEqual(cups_sync.read_managed(managed)['active_queues'], {'office': 'Office'})
                with patch.object(cups_sync, 'run_command') as command, self.assertRaises(SystemExit) as released:
                    cups_sync.main()
                command.assert_any_call(['lpadmin', '-x', 'Office'])
                self.assertEqual(released.exception.code, 0)

    def test_unpatched_cups_revokes_existing_queue_before_dispatch(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            config, status, env_file = (root / name for name in ('queue.json', 'status.json', 'instance.env'))
            uri = 'ipp://192.0.2.20:631/ipp/print'
            config.write_text(json.dumps({'queues': {'Office': uri}}))
            cups_sync.save_managed(root / 'managed.json', {'office': uri}, {'office': 'Office'})
            with patch.object(cups_sync, 'patched_cups', return_value=False), patch.object(cups_sync, 'run_command') as command:
                self.assertEqual(cups_sync.sync(config, status, env_file, boot=True), 0)
            self.assertEqual([call.args[0] for call in command.call_args_list], [
                ['cupsreject', 'Office'], ['cupsdisable', 'Office'], ['lpadmin', '-x', 'Office'],
            ])
            self.assertEqual(json.loads(status.read_text())['error'], 'cups_admission_unavailable')
            self.assertEqual(cups_sync.GRANTS.read_bytes(), b'')

    def test_cups_binding_capacity_preserves_active_queue_revocation(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            config, status, env_file = (root / name for name in ('queue.json', 'status.json', 'instance.env'))
            env_file.write_text('PRINT_LIVE_ENABLED=true\nPRINT_TOPOLOGY_REVIEWED=true\nPRINT_DENIED_NETWORKS=127.0.0.0/8\n')
            managed = root / 'managed.json'
            target = 'ipp://192.0.2.20:631/' + 'p' * 248
            existing = {f'old_{i}': target for i in range(56)}
            cups_sync.save_managed(managed, existing, {})
            config.write_text(json.dumps({'queues': {f'new_{i}': target for i in range(8)}}))
            with patch.object(cups_sync, 'run_command'):
                self.assertEqual(cups_sync.sync(config, status, env_file), 1)
            self.assertEqual(json.loads(status.read_text())['error'], 'managed_queue_limit_reached')
            active = cups_sync.read_managed(managed)['active_queues']
            self.assertTrue(active)
            config.unlink()
            with patch.object(cups_sync, 'run_command') as run_command:
                self.assertEqual(cups_sync.sync(config, status, env_file), 1)
                for queue in active.values():
                    run_command.assert_any_call(['lpadmin', '-x', queue])
            self.assertEqual(json.loads(status.read_text())['error'], 'missing_bridge_configuration')
            self.assertEqual(cups_sync.read_managed(managed)['active_queues'], {})

    def test_cups_sync_validates_configures_revokes_and_enforces_immutability(self):
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            config = root / 'queue.json'
            status = root / 'status.json'
            managed = root / 'managed.json'
            env_file = root / 'instance.env'
            env_file.write_text(
                'PRINT_LIVE_ENABLED=true\n'
                'PRINT_TOPOLOGY_REVIEWED=true\n'
                'PRINT_DENIED_NETWORKS=127.0.0.0/8,198.51.100.0/24\n'
                'PRINT_DENIED_HOSTS=192.0.2.99\n'
            )
            config.write_text('{}\n')
            with patch.object(cups_sync, 'run_command') as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 0)
                run_cmd.assert_not_called()
            self.assertEqual(json.loads(status.read_text())['state'], 'unconfigured')

            config.write_text(json.dumps({
                'queues': {
                    'HP_DeskJet_2700': 'ipp://192.0.2.20:631/ipp/print',
                    'HP_2': 'ipp://192.0.2.21:631/ipp/print',
                }
            }))
            def assert_grant_precedes_setup(args):
                if args[0] == 'lpadmin':
                    self.assertIn(f'{args[2]} {args[4]}', cups_sync.GRANTS.read_text())

            with patch.object(cups_sync, 'run_command', side_effect=assert_grant_precedes_setup) as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 0)
            self.assertEqual(
                [call.args[0] for call in run_cmd.call_args_list],
                [
                    ['lpadmin', '-p', 'HP_2', '-v', 'ipp://192.0.2.21:631/ipp/print', '-m', 'everywhere'],
                    ['cupsaccept', 'HP_2'],
                    ['cupsenable', 'HP_2'],
                    ['lpadmin', '-p', 'HP_DeskJet_2700', '-v', 'ipp://192.0.2.20:631/ipp/print', '-m', 'everywhere'],
                    ['cupsaccept', 'HP_DeskJet_2700'],
                    ['cupsenable', 'HP_DeskJet_2700'],
                ],
            )
            ready = json.loads(status.read_text())
            self.assertEqual(ready['state'], 'ready')
            self.assertEqual(ready['queue'], 'HP_DeskJet_2700')
            self.assertEqual(managed.stat().st_mode & 0o777, 0o600)

            # A conflict cannot rebind the queue or prevent its admitted binding from resuming after restart.
            saved_printers = root / 'printers.conf'
            original_queue = 'HP_DeskJet_2700'
            original_target = 'ipp://192.0.2.20:631/ipp/print'

            def assert_grant_precedes_resume(args):
                if args == ['cupsenable', original_queue]:
                    self.assertIn(f'{original_queue} {original_target}', cups_sync.GRANTS.read_text())

            for conflict_cfg in (
                {'queues': {'HP_DeskJet_2700': 'ipp://192.0.2.30:631/ipp/print', 'HP_2': 'ipp://192.0.2.21:631/ipp/print'}},
                {'queues': {'hp_deskjet_2700': 'ipp://192.0.2.20:631/ipp/print', 'HP_2': 'ipp://192.0.2.21:631/ipp/print'}},
                {'queues': {'hp_deskjet_2700': 'ipp://192.0.2.30:631/ipp/print', 'HP_2': 'ipp://192.0.2.21:631/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://192.0.2.20:631/ipp/print', 'hp_deskjet_2700': 'ipp://192.0.2.30:631/ipp/print'}},
            ):
                config.write_text(json.dumps(conflict_cfg))
                saved_printers.write_text(f'<Printer {original_queue}>\nState Idle\n</Printer>\n')
                with patch('sys.argv', ['cups-sync.py', '--hold-printers', str(saved_printers)]):
                    cups_sync.main()
                self.assertIn('State Stopped', saved_printers.read_text())
                self.assertEqual(cups_sync.GRANTS.read_bytes(), b'')

                with patch.object(cups_sync, 'run_command', side_effect=assert_grant_precedes_resume) as run_cmd:
                    self.assertEqual(cups_sync.sync(config, status, env_file), 1)
                conflict_cmds = [call.args[0] for call in run_cmd.call_args_list
                                 if any(arg.lower() == original_queue.lower() for arg in call.args[0][1:])]
                self.assertEqual(conflict_cmds, [['cupsenable', original_queue]])
                conflict_status = json.loads(status.read_text())
                self.assertEqual(conflict_status['state'], 'error')
                self.assertEqual(conflict_status['error'], 'immutable_queue_target_conflict')

            # Revising instance.env policy while queue.json also attempts a conflicting rebind still revokes the denied active queue.
            config.write_text(json.dumps({
                'queues': {
                    'HP_DeskJet_2700': 'ipp://192.0.2.30:631/ipp/print',
                    'HP_2': 'ipp://192.0.2.21:631/ipp/print',
                }
            }))
            env_file.write_text(
                'PRINT_LIVE_ENABLED=true\n'
                'PRINT_TOPOLOGY_REVIEWED=true\n'
                'PRINT_DENIED_NETWORKS=127.0.0.0/8,198.51.100.0/24\n'
                'PRINT_DENIED_HOSTS=192.0.2.20\n'
            )
            with patch.object(cups_sync, 'run_command') as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 1)
            revoked_cmds = [call.args[0] for call in run_cmd.call_args_list]
            self.assertIn(['cupsreject', 'HP_DeskJet_2700'], revoked_cmds)
            self.assertIn(['cupsdisable', 'HP_DeskJet_2700'], revoked_cmds)
            self.assertIn(['lpadmin', '-x', 'HP_DeskJet_2700'], revoked_cmds)
            self.assertFalse(any(cmd[:1] == ['lpadmin'] and 'ipp://192.0.2.30:631/ipp/print' in cmd for cmd in revoked_cmds))

            # Deleting queue.json while HP_2 is still active revokes HP_2 cleanly.
            config.unlink()
            with patch.object(cups_sync, 'run_command') as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 1)
            self.assertEqual(
                [call.args[0] for call in run_cmd.call_args_list],
                [
                    ['cupsreject', 'HP_2'],
                    ['cupsdisable', 'HP_2'],
                    ['lpadmin', '-x', 'HP_2'],
                ],
            )
            missing_status = json.loads(status.read_text())
            self.assertEqual(missing_status['state'], 'error')
            self.assertEqual(missing_status['error'], 'missing_bridge_configuration')
            self.assertEqual(cups_sync.GRANTS.read_bytes(), b'')

            # Emptying queue.json with no active queues leaves unconfigured cleanly.
            config.write_text('{}\n')
            with patch.object(cups_sync, 'run_command') as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 0)
                run_cmd.assert_not_called()
            self.assertEqual(json.loads(status.read_text())['state'], 'unconfigured')

            # Partial failure after lpadmin preserves managed tracking for subsequent revocation when rollback fails too.
            managed.unlink()
            env_file.write_text(
                'PRINT_LIVE_ENABLED=true\n'
                'PRINT_TOPOLOGY_REVIEWED=true\n'
                'PRINT_DENIED_NETWORKS=127.0.0.0/8,198.51.100.0/24\n'
            )
            config.write_text(json.dumps({'queues': {'Partial_Q': 'ipp://192.0.2.25:631/ipp/print'}}))

            def partial_fail(args):
                if args[0] in ('cupsenable', 'cupsreject', 'cupsdisable', 'lpadmin') and args != ['lpadmin', '-p', 'Partial_Q', '-v', 'ipp://192.0.2.25:631/ipp/print', '-m', 'everywhere']:
                    if args[0] in ('cupsenable', 'cupsreject') or args[0:2] == ['lpadmin', '-x']:
                        raise subprocess.CalledProcessError(1, args)

            with patch.object(cups_sync, 'run_command', side_effect=partial_fail) as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 1)
                run_cmd.assert_any_call(['cupsdisable', 'Partial_Q'])
                run_cmd.assert_any_call(['lpadmin', '-x', 'Partial_Q'])
            env_file.write_bytes(b'\xff')
            with patch.object(cups_sync, 'run_command') as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 1)
            self.assertEqual(
                [call.args[0] for call in run_cmd.call_args_list],
                [['cupsreject', 'Partial_Q'], ['cupsdisable', 'Partial_Q'], ['lpadmin', '-x', 'Partial_Q']],
            )

            # Reset managed state for invalid target matrix, numeric queue key, and env-disable revocation checks.
            managed.unlink()
            env_file.write_text(
                'PRINT_LIVE_ENABLED=true\n'
                'PRINT_TOPOLOGY_REVIEWED=true\n'
                'PRINT_DENIED_NETWORKS=127.0.0.0/8,198.51.100.0/24\n'
                'PRINT_DENIED_HOSTS=192.0.2.20\n'
            )
            config.write_text(json.dumps({'queues': {'0': 'ipp://192.0.2.40:631/ipp/print'}}))
            with patch.object(cups_sync, 'run_command') as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 0)
            self.assertEqual(
                [call.args[0] for call in run_cmd.call_args_list],
                [
                    ['lpadmin', '-p', '0', '-v', 'ipp://192.0.2.40:631/ipp/print', '-m', 'everywhere'],
                    ['cupsaccept', '0'],
                    ['cupsenable', '0'],
                ],
            )
            config.write_text('{}\n')
            with patch.object(cups_sync, 'run_command'):
                self.assertEqual(cups_sync.sync(config, status, env_file), 0)
            managed.unlink()
            for bad in (
                {'queues': {'../bad': 'ipp://192.0.2.20:631/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://127.0.0.1:631/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://169.254.1.10:631/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://172.30.88.1:631/printers/HP_DeskJet_2700'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://198.51.100.10:631/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://192.0.2.20:631/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://printer.local:631/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://user:pass@192.0.2.20:631/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://192.0.2.20:3306/ipp/print'}},
                {'queues': {'HP_DeskJet_2700': 'ipp://192.0.2.20:631/ipp/print?q=1'}},
            ):
                config.write_text(json.dumps(bad))
                with patch.object(cups_sync, 'run_command') as run_cmd:
                    self.assertEqual(cups_sync.sync(config, status, env_file), 1)
                    run_cmd.assert_not_called()
                self.assertEqual(json.loads(status.read_text())['state'], 'error')

            config.write_text(json.dumps({'queues': {'HP_DeskJet_2700': 'ipp://192.0.2.21:631/ipp/print'}}))
            with patch.object(cups_sync, 'run_command'):
                self.assertEqual(cups_sync.sync(config, status, env_file), 0)
            for bad_env in (
                'PRINT_LIVE_ENABLED=false\nPRINT_TOPOLOGY_REVIEWED=true\nPRINT_DENIED_NETWORKS=127.0.0.0/8\n',
                'PRINT_LIVE_ENABLED=true\nPRINT_TOPOLOGY_REVIEWED=false\nPRINT_DENIED_NETWORKS=127.0.0.0/8\n',
                'PRINT_LIVE_ENABLED=true\nPRINT_TOPOLOGY_REVIEWED=true\n',
            ):
                env_file.write_text(bad_env)
                with patch.object(cups_sync, 'run_command') as run_cmd:
                    pending = '=false' in bad_env
                    self.assertEqual(cups_sync.sync(config, status, env_file), int(not pending))
                    if bad_env.startswith('PRINT_LIVE_ENABLED=false'):
                        self.assertEqual(
                            [call.args[0] for call in run_cmd.call_args_list],
                            [['cupsreject', 'HP_DeskJet_2700'], ['cupsdisable', 'HP_DeskJet_2700'], ['lpadmin', '-x', 'HP_DeskJet_2700']],
                        )
                    else:
                        run_cmd.assert_not_called()
                self.assertEqual(json.loads(status.read_text())['state'], 'pending_policy' if pending else 'error')

            config.write_text('{"queues":{"Q":"ipp://192.0.2.20:631/ipp","Q":"ipp://192.0.2.21:631/ipp"}}')
            with patch.object(cups_sync, 'run_command') as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 1)
                run_cmd.assert_not_called()

            config.unlink()
            config.symlink_to(status)
            with patch.object(cups_sync, 'run_command') as run_cmd:
                self.assertEqual(cups_sync.sync(config, status, env_file), 1)
                run_cmd.assert_not_called()

    def test_descriptor_has_disk_and_resources_but_no_fixed_mac(self):
        source = mvp.descriptor(100)
        tree = ET.fromstring(source)
        self.assertEqual(tree.tag, '{http://schemas.dmtf.org/ovf/envelope/1}Envelope')
        self.assertIn('21474836480', source)
        self.assertIn('4096', source)
        self.assertNotIn('<rasd:Address>', source.split('<rasd:Caption>Miner LAN')[1])

    def test_incomplete_ova_is_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'invalid.ova'
            with tarfile.open(path, 'w'):
                pass
            with self.assertRaises(ValueError):
                mvp.validate(path)

    def test_console_collects_ipv4_without_an_optional_ip_command(self):
        import ipaddress
        banner_spec = importlib.util.spec_from_file_location('console_banner', APPLIANCE_DIR / 'console_banner.py')
        console_banner = importlib.util.module_from_spec(banner_spec)
        banner_spec.loader.exec_module(console_banner)
        for address in console_banner.collect_ipv4_addresses():
            self.assertEqual(ipaddress.ip_address(address).version, 4)
            self.assertTrue(console_banner.is_usable_ipv4(address))
        self.assertNotIn('$(ip ', (APPLIANCE_DIR / 'console.sh').read_text())
        self.assertNotIn('$(ip ', (APPLIANCE_DIR / 'console_banner.py').read_text())

    def test_console_banner_renders_offline_qr_updates_on_ip_change_and_hides_without_ipv4(self):
        banner_spec = importlib.util.spec_from_file_location('console_banner', APPLIANCE_DIR / 'console_banner.py')
        console_banner = importlib.util.module_from_spec(banner_spec)
        banner_spec.loader.exec_module(console_banner)

        for ip in ('127.0.0.1', '169.254.1.2', '0.0.0.0', '224.0.0.1', '255.255.255.255', 'not-an-ip'):
            self.assertFalse(console_banner.is_usable_ipv4(ip))
        for ip in ('10.0.3.116', '192.168.100.250', '172.16.0.10'):
            self.assertTrue(console_banner.is_usable_ipv4(ip))

        for url, expected_size in (
            ('http://1.1.1.1', 21),
            ('http://10.0.3.116/', 25),
            ('http://192.168.100.250:8080/', 29),
            ('http://192.168.100.250:8080/long-version-four-roundtrip-check/', 33),
        ):
            qr_lines, width = console_banner.render_qr_lines(url)
            self.assertEqual(width, expected_size + 8)
            self.assertEqual(self._decode_console_qr(qr_lines, expected_size), url)

        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            instance = root / 'instance'
            instance.mkdir()
            (instance / 'instance.env').write_text('TESTBENCH_HTTP_PORT=80\n')
            address_file = root / 'network/address.json'
            issue_file = root / 'issue'
            tty_file = root / 'tty1'
            serial_file = root / 'ttyS0'
            tty_file.touch()
            serial_file.touch()

            first = console_banner.refresh(
                instance=instance, address_file=address_file, issue_path=issue_file,
                tty_path=tty_file, serial_path=serial_file,
                addresses=['127.0.0.1', '10.0.3.116', '169.254.4.5'],
                service_lines=['Service: application and database available.', 'Setup incomplete. Open the browser wizard.'],
                hostname='asic-testbench',
            )
            self.assertEqual(first['urls'], ['http://10.0.3.116/'])
            self.assertEqual(json.loads(address_file.read_text()), {'url': 'http://10.0.3.116/', 'urls': ['http://10.0.3.116/']})
            issue_lines = issue_file.read_text().splitlines()
            self.assertLessEqual(len(issue_lines), 22)
            self.assertTrue(all(len(re.sub(r'\x1b\[[0-9;]*m', '', line)) <= 80 for line in issue_lines))
            self.assertNotIn('\\', issue_file.read_text())
            self.assertIn('http://10.0.3.116/', issue_file.read_text())
            self.assertEqual(self._decode_console_qr(issue_lines, 25), 'http://10.0.3.116/')
            self.assertTrue(tty_file.read_text().startswith('\x1b[H\x1b[2J'))
            self.assertTrue(serial_file.is_file())

            # Unchanged address and status do not rewrite TTYs unless forced.
            tty_file.write_text('marker')
            serial_file.write_text('marker')
            console_banner.refresh(
                instance=instance, address_file=address_file, issue_path=issue_file,
                tty_path=tty_file, serial_path=serial_file,
                addresses=['10.0.3.116'],
                service_lines=['Service: application and database available.', 'Setup incomplete. Open the browser wizard.'],
                hostname='asic-testbench',
            )
            self.assertEqual(tty_file.read_text(), 'marker')
            self.assertEqual(serial_file.read_text(), 'marker')

            # DHCP renewal / bridged vs NAT address change refreshes both address.json and console QR.
            console_banner.refresh(
                instance=instance, address_file=address_file, issue_path=issue_file,
                tty_path=tty_file, serial_path=serial_file,
                addresses=['192.168.50.25'],
                service_lines=['Service: application and database available.', 'Setup complete.'],
                hostname='asic-testbench',
            )
            self.assertEqual(json.loads(address_file.read_text()), {'url': 'http://192.168.50.25/', 'urls': ['http://192.168.50.25/']})
            updated_lines = issue_file.read_text().splitlines()
            self.assertEqual(self._decode_console_qr(updated_lines, 25), 'http://192.168.50.25/')
            self.assertIn('http://192.168.50.25/', tty_file.read_text())
            self.assertIn('http://192.168.50.25/', serial_file.read_text())

            # Without a usable IPv4, the QR is hidden and address.json records empty urls.
            console_banner.refresh(
                instance=instance, address_file=address_file, issue_path=issue_file,
                tty_path=tty_file, serial_path=serial_file,
                addresses=['127.0.0.1', '169.254.1.2'],
                service_lines=['Application initialization is still in progress.'],
                hostname='asic-testbench',
            )
            self.assertEqual(json.loads(address_file.read_text()), {'url': None, 'urls': []})
            no_ip_banner = issue_file.read_text()
            self.assertIn('Network: waiting for an IPv4 address.', no_ip_banner)
            for glyph in ('\u2588', '\u2580', '\u2584'):
                self.assertNotIn(glyph, no_ip_banner)

            # Custom TESTBENCH_HTTP_PORT is reflected in URLs while invalid values fall back to 80.
            (instance / 'instance.env').write_text('TESTBENCH_HTTP_PORT=8080\n')
            self.assertEqual(console_banner.read_http_port(instance / 'instance.env'), 8080)
            custom_port = console_banner.refresh(
                instance=instance, address_file=address_file, issue_path=issue_file,
                tty_path=tty_file, serial_path=serial_file,
                addresses=['10.0.3.116'],
                service_lines=['Service: application and database available.'],
                hostname='asic-testbench',
            )
            self.assertEqual(custom_port['urls'], ['http://10.0.3.116:8080/'])
            self.assertEqual(self._decode_console_qr(issue_file.read_text().splitlines(), 25), 'http://10.0.3.116:8080/')
            for bad_port in ('0', '99999', 'abc'):
                (instance / 'instance.env').write_text(f'TESTBENCH_HTTP_PORT={bad_port}\n')
                self.assertEqual(console_banner.read_http_port(instance / 'instance.env'), 80)

    @staticmethod
    def _decode_console_qr(lines, expected_size):
        quiet = 4
        prefix = '\x1b[1;37;40m'
        qr_rows = []
        for line in lines:
            if not line.startswith(prefix):
                break
            body, _, _ = line[len(prefix):].partition('\x1b[0m')
            qr_rows.append(body)
        width = len(qr_rows[0])
        assert width == expected_size + (quiet * 2), f'Unexpected QR width {width}'
        assert all(len(row) == width for row in qr_rows)
        modules_rows = []
        for row in qr_rows:
            top_row, bot_row = [], []
            for ch in row:
                if ch == '\u2588':
                    top_row.append(False); bot_row.append(False)
                elif ch == '\u2580':
                    top_row.append(False); bot_row.append(True)
                elif ch == '\u2584':
                    top_row.append(True); bot_row.append(False)
                elif ch == ' ':
                    top_row.append(True); bot_row.append(True)
                else:
                    raise AssertionError(f'Unexpected QR glyph {ch!r}')
            modules_rows.extend((top_row, bot_row))
        for r in range(len(modules_rows)):
            for c in range(width):
                if r < quiet or r >= quiet + expected_size or c < quiet or c >= quiet + expected_size:
                    assert modules_rows[r][c] is False, f'Quiet zone not light at ({r}, {c})'
        matrix = [row[quiet:quiet + expected_size] for row in modules_rows[quiet:quiet + expected_size]]
        size = expected_size
        version = (size - 17) // 4

        copy1 = 0
        for col in (0, 1, 2, 3, 4, 5, 7, 8):
            copy1 = (copy1 << 1) | int(matrix[8][col])
        for row in (7, 5, 4, 3, 2, 1, 0):
            copy1 = (copy1 << 1) | int(matrix[row][8])
        copy2 = 0
        for i in range(7):
            copy2 = (copy2 << 1) | int(matrix[size - 1 - i][8])
        for i in range(8):
            copy2 = (copy2 << 1) | int(matrix[8][size - 8 + i])
        assert copy1 == copy2
        raw_fmt = copy1 ^ 0x5412
        rem = raw_fmt
        for bit in range(14, 9, -1):
            if rem & (1 << bit):
                rem ^= 0x537 << (bit - 10)
        assert rem == 0
        data_fmt = raw_fmt >> 10
        assert (data_fmt >> 3) == 0
        mask = data_fmt & 0x7

        reserved = [[False] * size for _ in range(size)]
        for top, left in ((0, 0), (0, size - 7), (size - 7, 0)):
            for dr in range(-1, 8):
                for dc in range(-1, 8):
                    if 0 <= top + dr < size and 0 <= left + dc < size:
                        reserved[top + dr][left + dc] = True
        for cr in {1: (), 2: (6, 18), 3: (6, 22), 4: (6, 26)}[version]:
            for cc in {1: (), 2: (6, 18), 3: (6, 22), 4: (6, 26)}[version]:
                if not reserved[cr][cc]:
                    for dr in range(-2, 3):
                        for dc in range(-2, 3):
                            reserved[cr + dr][cc + dc] = True
        for i in range(8, size - 8):
            reserved[6][i] = reserved[i][6] = True
        assert matrix[(4 * version) + 9][8] is True
        reserved[(4 * version) + 9][8] = True
        for i in range(9):
            reserved[8][i] = reserved[i][8] = True
        for i in range(size - 8, size):
            reserved[8][i] = True
        for i in range(size - 7, size):
            reserved[i][8] = True

        bits = []
        upward = True
        right = size - 1
        while right >= 1:
            if right == 6:
                right = 5
            for step in range(size):
                row = (size - 1 - step) if upward else step
                for offset in (0, 1):
                    col = right - offset
                    if reserved[row][col]:
                        continue
                    if mask == 0:
                        m = (row + col) % 2 == 0
                    elif mask == 1:
                        m = row % 2 == 0
                    elif mask == 2:
                        m = col % 3 == 0
                    elif mask == 3:
                        m = (row + col) % 3 == 0
                    elif mask == 4:
                        m = ((row // 2) + (col // 3)) % 2 == 0
                    elif mask == 5:
                        m = ((row * col) % 2) + ((row * col) % 3) == 0
                    elif mask == 6:
                        m = (((row * col) % 2) + ((row * col) % 3)) % 2 == 0
                    else:
                        m = (((row + col) % 2) + ((row * col) % 3)) % 2 == 0
                    bits.append(int(matrix[row][col] ^ m))
            upward = not upward
            right -= 2

        blocks, dpb, epb = {1: (1, 16, 10), 2: (1, 28, 16), 3: (1, 44, 26), 4: (2, 32, 18)}[version]
        codewords = [
            sum(bits[(i * 8) + b] << (7 - b) for b in range(8))
            for i in range(blocks * (dpb + epb))
        ]
        data_blocks = [[] for _ in range(blocks)]
        ec_blocks = [[] for _ in range(blocks)]
        idx = 0
        for _ in range(dpb):
            for b in range(blocks):
                data_blocks[b].append(codewords[idx]); idx += 1
        for _ in range(epb):
            for b in range(blocks):
                ec_blocks[b].append(codewords[idx]); idx += 1

        exp = [0] * 512
        log = [0] * 256
        val = 1
        for i in range(255):
            exp[i] = val; log[val] = i
            val <<= 1
            if val & 0x100:
                val ^= 0x11D
        for i in range(255, 512):
            exp[i] = exp[i - 255]
        for b in range(blocks):
            blk = data_blocks[b] + ec_blocks[b]
            for root in range(epb):
                eval_ = 0
                x = exp[root]
                for coeff in blk:
                    eval_ = coeff if eval_ == 0 else (exp[log[eval_] + log[x]] ^ coeff)
                assert eval_ == 0

        data_bits = [((byte >> s) & 1) for blk in data_blocks for byte in blk for s in range(7, -1, -1)]
        assert sum(data_bits[i] << (3 - i) for i in range(4)) == 0b0100
        count = sum(data_bits[4 + i] << (7 - i) for i in range(8))
        return bytes(sum(data_bits[12 + (i * 8) + b] << (7 - b) for b in range(8)) for i in range(count)).decode('utf-8')

    def test_appliance_database_retains_the_pinned_base_and_bounded_wait(self):
        source = (Path(__file__).resolve().parents[1] / 'Dockerfile.appliance-database').read_text()
        self.assertIn('mariadb:11.4@sha256:1292844148b311e4ed4300022a996d39083f415a963e970cf47cad1b3b18e3a6', source)
        self.assertIn('for i in {300..0}; do', source)
        self.assertIn('test "$(grep -Fc', source)

    def test_packaging_rejects_a_disk_still_being_built(self):
        with tempfile.TemporaryDirectory() as directory:
            with self.assertRaisesRegex(ValueError, 'not completed'):
                mvp.package(Path(directory))

    def test_package_uses_the_completed_disk_version(self):
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            (directory / 'build.json').write_text(json.dumps({'version': '0.1.0-dev.42'}))

            def convert(_):
                (directory / 'testbench.vmdk').write_bytes(b'synthetic disk')

            with patch.object(mvp, 'run', side_effect=convert):
                mvp.package(directory)
            ova = directory / 'asic-testbench-0.1.0-dev.42-amd64.ova'
            self.assertTrue(mvp.validate(ova)['archive_valid'])
            self.assertTrue((directory / (ova.name + '.sha256')).is_file())

    def test_package_rejects_a_missing_or_unsafe_version(self):
        with tempfile.TemporaryDirectory() as temporary:
            directory = Path(temporary)
            for version in ['', '../unsafe']:
                (directory / 'build.json').write_text(json.dumps({'version': version}))
                with self.assertRaisesRegex(ValueError, 'valid version'):
                    mvp.package(directory)

    def test_fresh_appliance_enables_local_access_without_generating_a_setup_code(self):
        source = (APPLIANCE_DIR / 'start.sh').read_text()
        code = source.split("<<'PY'\n", 1)[1].split('\nPY', 1)[0]
        with tempfile.TemporaryDirectory() as temporary:
            code = code.replace('/var/lib/testbench/instance', temporary)
            exec(compile(code, 'first-boot', 'exec'), {})
            environment = (Path(temporary) / 'instance.env').read_text()
            self.assertIn('TESTBENCH_APPLIANCE_MODE=true\n', environment)
            self.assertIn('TESTBENCH_BENCH_ENABLED=true\n', environment)
            self.assertIn('PRINT_LIVE_ENABLED=false\n', environment)
            self.assertIn('PRINT_TOPOLOGY_REVIEWED=false\n', environment)
            self.assertIn('PRINT_DENIED_NETWORKS=\n', environment)
            self.assertIn('PRINT_DENIED_HOSTS=\n', environment)
            self.assertNotIn('SETUP_CODE', environment)

    def test_guest_dhcp_does_not_match_docker_interfaces(self):
        import fnmatch
        source = (APPLIANCE_DIR / 'build-mvp.py').read_text()
        names = source.split('Name=', 1)[1].split('\\n', 1)[0].split()
        for name in ['enp0s3', 'ens3', 'eth0']:
            self.assertTrue(any(fnmatch.fnmatchcase(name, pattern) for pattern in names))
        for name in ['veth123abc', 'docker0', 'br-123abc']:
            self.assertFalse(any(fnmatch.fnmatchcase(name, pattern) for pattern in names))


if __name__ == '__main__':
    unittest.main()
