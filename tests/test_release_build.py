import copy
import importlib.util
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'scripts/release'))


class ReleaseBuildTest(unittest.TestCase):
    def test_build_requires_complete_pinned_inputs_and_rejects_mutable_packages(self):
        import build
        lock = build.read_lock(ROOT / 'scripts/release/build-lock.json')
        self.assertEqual(set(lock['images']), {'web', 'proxy', 'miner-agent', 'database'})
        wrong = copy.deepcopy(lock)
        wrong['images']['web']['base'] = 'php:latest'
        with self.assertRaises(ValueError):
            build.validate_lock(wrong)
        wrong = copy.deepcopy(lock)
        wrong['packages']['build'] = ['autoconf']
        with self.assertRaises(ValueError):
            build.validate_lock(wrong)

        wrong_base = copy.deepcopy(lock)
        wrong_base['images']['database']['base'] = 'mariadb:11.4@sha256:' + 'a' * 64
        wrong_type = {**lock, 'schema_version': True}
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            lock_file = root / 'scripts/release/build-lock.json'
            lock_file.parent.mkdir(parents=True)
            lock_file.write_bytes(build.canonical(lock))

            def archive_lock(source, revision, output):
                target = output / lock_file.relative_to(source)
                target.parent.mkdir(parents=True)
                target.write_bytes(lock_file.read_bytes())

            for label, wrong in [('base', wrong_base), ('schema-type', wrong_type)]:
                with self.subTest(label=label), patch.object(build, 'source_archive', side_effect=archive_lock):
                    with patch.object(build, 'fetch_apks') as fetch, self.assertRaises(ValueError):
                        build.build_images(root, 'b' * 40, root / label, wrong, 100, 'https://example.invalid/builder')
                    fetch.assert_not_called()

    def test_runtime_patch_is_offline_hashed_and_limited_to_the_matching_alpine_base(self):
        import build
        lock = build.read_lock(ROOT / 'scripts/release/build-lock.json')
        for name in ('Dockerfile', 'Dockerfile.agent'):
            recipe = build.patch_runtime((ROOT / name).read_text(), lock)
            self.assertEqual(recipe.count('RUN apk add --no-network /tmp/release-runtime/*.apk'), 1)
            self.assertIn('rm -rf /tmp/release-runtime /var/log/apk.log', recipe)
            for package in lock['packages']['php_runtime']:
                self.assertIn('release-inputs/apk/' + package, recipe)
                self.assertIn(package, lock['apk_files'])
        proxy = (ROOT / 'Dockerfile.proxy').read_text()
        patched_proxy = build.patch_runtime(proxy, lock)
        self.assertIn('release-inputs/proxy-apk/', patched_proxy)
        self.assertNotIn('release-inputs/apk/', patched_proxy)
        self.assertEqual(patched_proxy.count('RUN apk add --no-network /tmp/release-runtime/*.apk'), 1)
        wrong = copy.deepcopy(lock)
        wrong['proxy_apk_files'][next(iter(wrong['proxy_apk_files']))]['url'] = 'https://dl-cdn.alpinelinux.org/alpine/v3.24/main/x86_64/other.apk'
        with self.assertRaises(ValueError):
            build.validate_lock(wrong)
        wrong = copy.deepcopy(lock)
        wrong['packages']['php_runtime'].append('unhashed.apk')
        with self.assertRaises(ValueError):
            build.validate_lock(wrong)

    def test_application_compose_template_matches_the_canonical_release_renderer(self):
        import json
        import candidate
        import test_release_contract
        manifest = test_release_contract.manifest()
        template = json.loads((ROOT / 'resources/release/compose-v1.json').read_text())
        for service in template['services'].values():
            role = service['image'].removeprefix('@image.')
            service['image'] = manifest['images'][role]['reference']
            service['platform'] = manifest['images'][role]['platform']
        self.assertEqual(template, candidate.compose(manifest))

    def test_development_package_binds_actual_oci_and_schema_to_the_named_revision(self):
        import hashlib
        import io
        import json
        import tarfile
        import build

        spec = importlib.util.spec_from_file_location('package_update', ROOT / 'scripts/appliance/package-update.py')
        package = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(package)
        from feed import unpack

        def add(archive, name, raw):
            item = tarfile.TarInfo(name)
            item.size = len(raw)
            archive.addfile(item, io.BytesIO(raw))

        def layer_bytes(*entries):
            layer = io.BytesIO()
            with tarfile.open(fileobj=layer, mode='w') as archive:
                for name, raw in entries:
                    add(archive, name, raw)
            return layer.getvalue()

        def write_oci(path, *layers):
            with tarfile.open(path, 'w') as archive:
                def blob(raw):
                    checksum = hashlib.sha256(raw).hexdigest()
                    add(archive, 'blobs/sha256/' + checksum, raw)
                    return {'digest': 'sha256:' + checksum, 'size': len(raw)}

                config = blob(build.canonical({'config': {'User': '65534:65534'}}))
                image = blob(build.canonical({'config': config, 'layers': [blob(layer) for layer in layers]}))
                add(archive, 'index.json', build.canonical({'manifests': [image]}))
            return image['digest'].removeprefix('sha256:')

        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            source = root / 'source'
            (source / 'config').mkdir(parents=True)
            (source / 'config/development.php').write_text("<?php return ['version' => '0.1.0-dev.7'];\n")
            migrations = source / 'database/migrations'
            migrations.mkdir(parents=True)
            first = b'<?php // first migration\n'
            second = b'<?php // second migration\n'
            (migrations / '002_second.php').write_bytes(second)
            (migrations / '001_first.php').write_bytes(first)
            oci = root / 'web.oci'
            expected_notices = b'Test notice bytes\n'
            base_layer = layer_bytes((build.IMAGE_PATH, expected_notices))
            image_hash = write_oci(oci, base_layer)
            build.inspect_payload(oci, expected_notices)
            with self.assertRaises(ValueError):
                build.inspect_payload(oci, b'Test notice bytez\n')
            overlay = root / 'overlay.oci'
            for name in ('usr/share/doc/asic-testbench/.wh.notices.txt',
                         './usr/share/doc/.wh.asic-testbench', './.wh..wh..opq',
                         'usr/share/doc/unused/../.wh.asic-testbench',
                         'usr/share/doc/asic-testbench'):
                with self.subTest(name=name):
                    write_oci(overlay, base_layer, layer_bytes((name, b'')))
                    with self.assertRaises(ValueError):
                        build.inspect_payload(overlay, expected_notices)
            write_oci(overlay, base_layer, layer_bytes(
                (build.IMAGE_PATH, expected_notices), ('usr/share/doc/.wh.asic-testbench', b''),
            ))
            with self.assertRaises(ValueError):
                build.inspect_payload(overlay, expected_notices)
            write_oci(overlay, base_layer, layer_bytes(
                ('usr/share/doc/asic-testbench/.wh.notices.txt', b''), (build.IMAGE_PATH, expected_notices),
            ))
            build.inspect_payload(overlay, expected_notices)
            write_oci(overlay, base_layer, layer_bytes(
                (build.IMAGE_PATH, expected_notices), ('usr/share/doc/asic-testbench/.wh..wh..opq', b''),
            ))
            build.inspect_payload(overlay, expected_notices)
            revision = 'a' * 40
            bundle = package.release(oci, root / 'output', revision, 3, source=source)
            self.assertEqual(bundle.name, f'testbench-update-3-{revision}.tar.gz')
            unpack(bundle, root / 'extracted')
            manifest = json.loads((root / 'extracted/manifest.json').read_text())
            self.assertEqual(manifest['schema_version'], 3)
            self.assertEqual(manifest['host_admission'], 'destination-admission-1')
            self.assertEqual(manifest['image_sha256'], image_hash)
            self.assertEqual(manifest['source_sha'], revision)
            self.assertEqual(manifest['sequence'], 3)
            self.assertEqual(manifest['version'], '0.1.0-dev.7')
            self.assertEqual((root / 'extracted/web.oci').read_bytes(), oci.read_bytes())
            schema = (b'001_first.php' + hashlib.sha256(first).hexdigest().encode()
                      + b'002_second.php' + hashlib.sha256(second).hexdigest().encode())
            self.assertEqual(manifest['migrations_sha256'], hashlib.sha256(schema).hexdigest())

    def test_unsigned_mismatched_and_revoked_image_evidence_is_rejected(self):
        import build
        with self.assertRaises(ValueError):
            build.verify_image_evidence({}, {}, 200)

    def test_bootstrap_definition_uses_pinned_debian_and_has_no_embedded_identity(self):
        import bootstrap
        definition = bootstrap.load_definition(ROOT / 'scripts/release/bootstrap.json')
        self.assertEqual(definition['suite'], 'trixie')
        wrong = copy.deepcopy(definition)
        wrong['snapshot'] = 'latest'
        with self.assertRaises(ValueError):
            bootstrap.validate_definition(wrong)


if __name__ == '__main__':
    unittest.main()

class BootstrapLifecycleTest(unittest.TestCase):
    def test_repeating_the_current_release_preserves_the_previous_recovery_target(self):
        import bootstrap
        import tempfile
        plan = {'manifest_sha256': 'a' * 64, 'version': '1.0.0', 'sequence': 1,
                'channel': 'stable', 'activation_authorized': False,
                'image_signatures_verified': True, 'mode': 'replay', 'state': 'verified_plan'}
        newer = {**plan, 'manifest_sha256': 'b' * 64, 'version': '1.1.0', 'sequence': 2}
        health = {'schema_version': 1, 'mode': 'replay', 'image_source_available': True,
                  'services': {role: True for role in ['web', 'worker', 'scheduler', 'proxy', 'database']}}
        with tempfile.TemporaryDirectory() as directory:
            state = bootstrap.BootstrapState(directory)
            for candidate in [plan, newer, newer]:
                state.stage(candidate)
                state.reconcile(candidate['manifest_sha256'], health)
            restarted = bootstrap.BootstrapState(directory)
            recovered = restarted.recover(plan, 'Restore the previous verified release.')
            self.assertEqual(recovered['current'], plan)
            self.assertEqual(recovered['last_known_good'], newer)

    def test_partial_health_and_restart_preserve_pending_plan_and_recovery_history(self):
        import bootstrap
        import tempfile
        plan = {'schema_version': 1, 'manifest_sha256': 'a' * 64, 'version': '1.0.0', 'sequence': 1,
                'channel': 'stable', 'images': [], 'compose_sha256': 'b' * 64,
                'activation_authorized': False, 'mode': 'replay', 'state': 'verified_plan'}
        health = {'schema_version': 1, 'mode': 'replay', 'image_source_available': True,
                  'services': {role: True for role in ['web', 'worker', 'scheduler', 'proxy', 'database']}}
        with tempfile.TemporaryDirectory() as directory:
            state = bootstrap.BootstrapState(directory)
            self.assertEqual(state.status()['state'], 'setup_required')
            state.stage(plan)
            partial = copy.deepcopy(health)
            partial['services']['database'] = False
            state.reconcile(plan['manifest_sha256'], partial)
            restarted = bootstrap.BootstrapState(directory)
            self.assertEqual(restarted.status()['state'], 'reconciliation_required')
            self.assertEqual(restarted.status()['pending_manifest'], plan['manifest_sha256'])
            restarted.reconcile(plan['manifest_sha256'], health)
            self.assertEqual(restarted.status()['state'], 'ready_replay')
            self.assertFalse(restarted.status()['activation_authorized'])
            wrong = {**plan, 'sequence': 0, 'manifest_sha256': 'c' * 64}
            with self.assertRaises(ValueError):
                restarted.stage(wrong)

    def test_rootfs_preparation_locks_accounts_removes_machine_identity_and_installs_unprivileged_status_service(self):
        import bootstrap
        import tempfile
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            (root / 'etc').mkdir()
            (root / 'etc/passwd').write_text('root:x:0:0:root:/root:/bin/bash\n')
            (root / 'etc/group').write_text('root:x:0:\n')
            (root / 'etc/shadow').write_text('root:synthetic-only:1:0:99999:7:::\n')
            (root / 'etc/machine-id').write_text('synthetic-machine-id')
            bootstrap.prepare_rootfs(root)
            self.assertEqual((root / 'etc/machine-id').read_text(), '')
            self.assertTrue((root / 'etc/shadow').read_text().startswith('root:!:'))
            service = (root / 'etc/systemd/system/testbench-bootstrap.service').read_text()
            self.assertIn('User=testbench-bootstrap', service)
            self.assertNotIn('DynamicUser=', service)
            self.assertIn('StateDirectory=testbench/bootstrap', service)
            self.assertIn('RequiresMountsFor=/var/lib/testbench', service)
            self.assertIn('testbench-bootstrap:!:1:', (root / 'etc/shadow').read_text())
            self.assertIn('/nonexistent:/usr/sbin/nologin', (root / 'etc/passwd').read_text())
            self.assertIn('RestrictAddressFamilies=AF_UNIX', service)
            self.assertNotIn('docker.sock', service)
            firewall = (root / 'etc/nftables.conf').read_text()
            self.assertIn('policy drop', firewall)
            self.assertIn('udp sport 67 udp dport 68 accept', firewall)
            self.assertIn('udp sport 547 udp dport 546 accept', firewall)
            self.assertTrue((root / 'etc/systemd/system/multi-user.target.wants/nftables.service').is_symlink())

class ImageSignatureTest(unittest.TestCase):
    def test_real_image_evidence_signature_rejects_changed_digest_unsigned_and_revoked_inputs(self):
        import build
        import base64
        import hashlib
        import subprocess
        import tempfile
        import contract
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            private = root / 'test-only.pem'
            subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', str(private)], check=True, capture_output=True)
            public = subprocess.run(['openssl', 'pkey', '-in', str(private), '-pubout'], check=True, capture_output=True).stdout.decode()
            identity = contract.public_key_id(public)
            item = {'digest': 'a' * 64, 'sbom_sha256': 'b' * 64, 'scan_sha256': 'c' * 64, 'provenance_sha256': 'f' * 64, 'reproducible': True}
            evidence = {'schema_version': 1, 'source_sha': 'd' * 40, 'images': {name: dict(item) for name in ['web', 'proxy', 'database', 'miner-agent']}, 'created_at': 100, 'expires_at': 300, 'lock_sha256': 'e' * 64}
            (root / 'evidence.json').write_bytes(contract.canonical(evidence))
            signature = subprocess.run(['openssl', 'pkeyutl', '-sign', '-rawin', '-inkey', str(private), '-in', str(root / 'evidence.json')], check=True, capture_output=True).stdout
            envelope = {'evidence': evidence, 'key_id': identity, 'signature': base64.b64encode(signature).decode()}
            keys = {identity: {'public_key': public, 'not_before': 50, 'expires_at': 400, 'revoked': False}}
            self.assertEqual(build.verify_image_evidence(envelope, keys, 200), evidence)
            wrong = copy.deepcopy(envelope)
            wrong['evidence']['images']['web']['digest'] = 'f' * 64
            with self.assertRaises(ValueError):
                build.verify_image_evidence(wrong, keys, 200)
            keys[identity]['revoked'] = True
            with self.assertRaises(ValueError):
                build.verify_image_evidence(envelope, keys, 200)

class ScannerLayoutTest(unittest.TestCase):
    def test_scanners_receive_a_checked_oci_directory_and_links_are_rejected(self):
        import build
        import io
        import json
        import tarfile
        import tempfile
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as temporary:
            root = Path(temporary)
            archive = root / 'image.oci'
            with tarfile.open(archive, 'w') as tar:
                for name, raw in [('oci-layout', b'{"imageLayoutVersion":"1.0.0"}'), ('index.json', b'{"manifests":[]}')]:
                    item = tarfile.TarInfo(name)
                    item.size = len(raw)
                    tar.addfile(item, io.BytesIO(raw))
            output = root / 'scan'
            output.mkdir()
            lock = build.read_lock(ROOT / 'scripts/release/build-lock.json')

            def scanner(arguments, **options):
                mount = next(value for value in arguments if value.startswith('type=bind,src='))
                directory = Path(mount.split('src=', 1)[1].split(',dst=', 1)[0])
                self.assertTrue((directory / 'index.json').is_file())
                self.assertNotIn('/candidate.oci', arguments)
                if lock['tools']['syft'] in arguments:
                    return json.dumps({'packages': [{'name': 'synthetic'}]}).encode()
                return json.dumps({'SchemaVersion': 2, 'ArtifactType': 'container_image', 'Results': [{'Target': 'synthetic', 'Secrets': [], 'Vulnerabilities': []}]}).encode()

            with patch.object(build, 'run', side_effect=scanner) as process:
                result = build.scan(lock, archive, output)
                self.assertEqual(process.call_count, 2)
                self.assertIn('scan_sha256', result)
            with tarfile.open(archive, 'w') as tar:
                item = tarfile.TarInfo('index.json')
                item.type = tarfile.SYMTYPE
                item.linkname = '/etc/passwd'
                tar.addfile(item)
            with patch.object(build, 'run') as process, self.assertRaises(ValueError):
                build.scan(lock, archive, output)
            process.assert_not_called()
