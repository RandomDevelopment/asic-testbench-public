import base64
import hashlib
import json
import io
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'scripts/release'))


class SourceAttestationTest(unittest.TestCase):
    def setUp(self):
        from notices import BUILD_INPUTS, CARGO_LOCK, MANUAL_NOTICES

        work = self.enterContext(tempfile.TemporaryDirectory())
        self.work = Path(work)
        self.root = self.work / 'source'
        self.root.mkdir()
        for name in (*BUILD_INPUTS, *MANUAL_NOTICES, CARGO_LOCK, 'composer.lock', 'package-lock.json',
                     'docs/licenses/livewire-frontend.json', 'docs/licenses/dependencies.json',
                     'docs/licenses/dependency-text.json', 'Dockerfile', 'Dockerfile.agent',
                     'Dockerfile.observation', 'Dockerfile.proxy', 'scripts/release/build.py', 'scripts/release/attest.py',
                     'scripts/release/bootstrap.py', 'scripts/release/candidate.py',
                     'scripts/release/contract.py', 'scripts/release/notices.py', '.dockerignore',
                     'compose.yaml', '.github/workflows/development-release.yml'):
            target = self.root / name
            target.parent.mkdir(parents=True, exist_ok=True)
            # The fixture only needs these bytes as a build input.
            if name == 'scripts/release/attest.py':
                target.write_text('# Test-only fixture\n')
            else:
                shutil.copyfile(ROOT / name, target)
        for name in ('.github/workflows/release-evidence.yml', 'config/bench.local.json',
                     'previous-work/legacy.txt', 'docs/development/evidence/history.txt', 'storage/firmware-private/firmware.txt'):
            target = self.root / name
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text('test-only\n')
        (self.root / 'config/automatic-update-migrations.json').write_bytes(b'{"schema_version":1,"migrations":{}}\n')
        self.git('init', '-q')
        self.git('add', '.')
        self.git('-c', 'user.name=Test', '-c', 'user.email=test@example.invalid',
                 '-c', 'commit.gpgsign=false', 'commit', '-qm', 'source')
        self.sha = self.git('rev-parse', 'HEAD')
        self.output = self.work / 'candidate'
        self.trust_path = self.work / 'trusted-keys.json'
        self.now = 1800000000

    def git(self, *args):
        return subprocess.check_output(['git', '-C', str(self.root), *args], text=True).strip()

    def build(self):
        from attest import build_test_source

        return build_test_source(self.root, self.sha, self.output, self.trust_path, self.now)

    def verify(self, *, sha=None, trust=None, revoked=()):
        from attest import verify_source

        return verify_source(self.root, sha or self.sha, self.output,
                             json.loads(self.trust_path.read_bytes()) if trust is None else trust,
                             self.now, revoked)

    def test_deterministic_exact_source_inventory_and_build_inputs(self):
        first = self.build()
        self.assertEqual(self.verify(), first)
        other = self.work / 'second'
        from attest import build_test_source

        self.assertEqual(build_test_source(self.root, self.sha, other, self.work / 'other-keys.json', self.now), first)
        for name in ('source.tar', 'source.spdx.json', 'notices.txt', 'provenance.json', 'SHA256SUMS'):
            self.assertEqual((self.output / name).read_bytes(), (other / name).read_bytes())
        with tarfile.open(self.output / 'source.tar') as archive:
            self.assertIn('composer.lock', archive.getnames())
            policy = 'config/automatic-update-migrations.json'
            self.assertEqual(archive.extractfile(policy).read(), (self.root / policy).read_bytes())
            self.assertIn('docs/licenses/livewire-frontend.json', archive.getnames())
            for name in ('config/bench.local.json', 'previous-work/legacy.txt', 'docs/development/evidence/history.txt', 'storage/firmware-private/firmware.txt'):
                self.assertNotIn(name, archive.getnames())
        parsed = json.loads((self.output / 'source.spdx.json').read_bytes())
        self.assertTrue({'laravel/framework', 'playwright', 'alpinejs'} <= {item['name'] for item in parsed['packages']})

    def test_rejects_tampering_unsigned_wrong_commit_and_revoked_candidates(self):
        result = self.build()
        for name in ('source.tar', 'source.spdx.json', 'notices.txt', 'provenance.json', 'SHA256SUMS'):
            with self.subTest(name=name):
                path = self.output / name
                raw = path.read_bytes()
                path.unlink()
                with self.assertRaises(ValueError):
                    self.verify()
                path.write_bytes(raw + b'changed')
                with self.assertRaises(ValueError):
                    self.verify()
                path.write_bytes(raw)
        with self.assertRaises(ValueError):
            self.verify(sha='a' * 40)
        with self.assertRaises(ValueError):
            self.verify(revoked=[result['artifacts']['source.tar']])
        trust = json.loads(self.trust_path.read_bytes())
        next(iter(trust.values()))['revoked'] = True
        with self.assertRaises(ValueError):
            self.verify(trust=trust)
        signature = self.output / 'source-envelope.json'
        original = signature.read_bytes()
        signature.unlink()
        with self.assertRaises(ValueError):
            self.verify()
        envelope = json.loads(original)
        envelope['signature'] = base64.b64encode(b'x' * 64).decode()
        signature.write_text(json.dumps(envelope))
        with self.assertRaises(ValueError):
            self.verify()

    def test_rejects_re_signed_manual_source_even_with_a_trusted_test_key(self):
        from attest import checksums, sha256, test_envelope

        result = self.build()
        tar = self.output / 'source.tar'
        tar.write_bytes(tar.read_bytes() + b'manually altered')
        digests = result['artifacts']
        del digests['SHA256SUMS']
        digests['source.tar'] = sha256(tar.read_bytes())
        sums = checksums(digests)
        (self.output / 'SHA256SUMS').write_bytes(sums)
        digests['SHA256SUMS'] = sha256(sums)
        envelope, keys = test_envelope(result, self.now)
        (self.output / 'source-envelope.json').write_bytes(envelope)
        with self.assertRaises(ValueError):
            self.verify(trust=keys)

    def test_refuses_dirty_inputs_and_missing_workflow_before_writing(self):
        workflow = '.github/workflows/release-evidence.yml'
        (self.root / workflow).write_text('uncommitted\n')
        with self.assertRaises(ValueError):
            self.build()
        self.assertFalse(self.output.exists())
        self.git('restore', workflow)
        self.git('rm', workflow)
        self.git('-c', 'user.name=Test', '-c', 'user.email=test@example.invalid',
                 '-c', 'commit.gpgsign=false', 'commit', '-qm', 'remove workflow')
        self.sha = self.git('rev-parse', 'HEAD')
        with self.assertRaises(ValueError):
            self.build()
        self.assertFalse(self.output.exists())

    def test_oci_provenance_rejects_mismatched_recipe_lock_base_and_archive(self):
        from attest import git_materials
        from build import image_provenance, read_lock, verify_image_provenance

        materials = git_materials(self.root, self.sha)
        lock = read_lock(self.root / 'scripts/release/build-lock.json')
        inputs = ('database', 'a' * 64, 'b' * 64, self.sha, 'c' * 64, lock, self.now,
                  'https://example.invalid/test-builder', materials)
        expected = image_provenance(*inputs)
        self.assertEqual(image_provenance(*inputs), expected)
        verify_image_provenance(expected, *inputs)
        for index in (1, 2, 4, 6, 7):
            changed = list(inputs)
            changed[index] = self.now + 1 if index == 6 else ('https://example.invalid/other' if index == 7 else 'f' * 64)
            with self.subTest(input=index), self.assertRaises(ValueError):
                verify_image_provenance(expected, *changed)
        changed = list(inputs)
        changed[8] = materials[1:]
        with self.assertRaises(ValueError):
            verify_image_provenance(expected, *changed)

    def runtime_sbom(self, role):
        from attest import expected_os_packages
        from notices import locked_dependencies

        packages = sorted(expected_os_packages(self.root, role))
        if role == 'web':
            packages += [(key.removeprefix('composer:'), item['version'], 'composer')
                         for key, item in locked_dependencies(self.root).items()
                         if key.startswith('composer:') and item['distribution'] == 'bundled in the application image']
        entries = [{'SPDXID': f'SPDXRef-Package-{index}', 'name': name, 'versionInfo': version,
                    'externalRefs': [{'referenceType': 'purl', 'referenceLocator': f'pkg:{kind}/{name}@{version}'}]}
                   for index, (name, version, kind) in enumerate(packages)]
        return {'spdxVersion': 'SPDX-2.3', 'dataLicense': 'CC0-1.0', 'SPDXID': 'SPDXRef-DOCUMENT',
                'documentNamespace': f'https://example.invalid/sbom/{role}', 'packages': entries, 'relationships': []}

    def test_oci_sbom_rejects_missing_or_mismatched_runtime_components(self):
        from attest import validate_image_sbom

        sbom = self.runtime_sbom('web')
        entries = sbom['packages']
        full = validate_image_sbom(self.root, 'web', sbom, include_frontend=True)
        self.assertIn('alpinejs', {item['name'] for item in full['packages']})
        self.assertEqual(validate_image_sbom(self.root, 'web', full), full)
        for missing in ('musl', 'livewire/livewire'):
            with self.subTest(missing=missing), self.assertRaises(ValueError):
                validate_image_sbom(self.root, 'web',
                                    {**sbom, 'packages': [p for p in entries if p['name'] != missing]}, include_frontend=True)
        with self.assertRaises(ValueError):
            validate_image_sbom(self.root, 'web', sbom)

    def test_compose_evidence_covers_each_image_and_refuses_changed_input_inventories(self):
        from attest import compose_files, git_materials

        images = {}
        for index, role in enumerate(('database', 'miner-agent', 'proxy', 'web')):
            folder = self.output / role
            folder.mkdir(parents=True)
            raw = json.dumps({'documentNamespace': f'https://example.invalid/sbom/{role}'}).encode()
            (folder / 'sbom.spdx.json').write_bytes(raw)
            images[role] = {'digest': str(index) * 64, 'sbom_sha256': hashlib.sha256(raw).hexdigest()}
        materials = git_materials(self.root, self.sha)
        files = compose_files(self.output, images, self.sha, self.now, materials, 'https://example.invalid/test')
        compose = json.loads(files['compose.json'])
        refs = {item['image'].split('@sha256:')[1] for item in compose['services'].values()}
        self.assertEqual(refs, {item['digest'] for item in images.values()})
        sbom = json.loads(files['compose.spdx.json'])
        self.assertEqual(len(sbom['externalDocumentRefs']), len(images))
        for ref in sbom['externalDocumentRefs']:
            role = ref['externalDocumentId'].removeprefix('DocumentRef-')
            self.assertEqual(ref['checksum']['checksumValue'], images[role]['sbom_sha256'])
        (self.output / 'database/sbom.spdx.json').write_bytes(b'{"documentNamespace":"https://example.invalid/other"}')
        with self.assertRaises(ValueError):
            compose_files(self.output, images, self.sha, self.now, materials, 'https://example.invalid/test')

    def test_bootstrap_provenance_rejects_missing_or_mismatched_debian_packages(self):
        from attest import bootstrap_provenance
        from bootstrap import load_definition

        definition = load_definition(self.root / 'scripts/release/bootstrap.json')
        sbom = {'spdxVersion': 'SPDX-2.3', 'packages': [
            {'name': name, 'versionInfo': version} for name, version in definition['packages'].items()
        ]}
        inputs = (self.root, self.sha, definition, 'a' * 64, 'b' * 64, 'c' * 64)
        first = bootstrap_provenance(*inputs, sbom)
        self.assertEqual(first, bootstrap_provenance(*inputs, sbom))
        self.assertEqual(first['subject'][0], {'name': 'bootstrap.raw', 'digest': {'sha256': 'b' * 64}})
        with self.assertRaises(ValueError):
            bootstrap_provenance(*inputs, {**sbom, 'packages': sbom['packages'][1:]})
        sbom['packages'][0]['versionInfo'] = 'wrong'
        with self.assertRaises(ValueError):
            bootstrap_provenance(*inputs, sbom)

    def test_signed_oci_verifier_rejects_failed_or_mismatched_scan_and_revoked_sbom(self):
        from attest import compose_files, git, git_materials, sha256, test_envelope, validate_image_sbom
        from build import build_inputs, image_checksums, image_provenance, read_lock, verify_local_images
        from contract import canonical, decode

        lock = read_lock(self.root / 'scripts/release/build-lock.json')
        materials = git_materials(self.root, self.sha)
        context_hash = sha256(git(self.root, 'archive', '--format=tar', self.sha))
        epoch = int(self.git('show', '-s', '--format=%ct', self.sha))
        builder = 'https://example.invalid/synthetic-builder'
        evidence = {'schema_version': 2, 'source_sha': self.sha, 'images': {}, 'created_at': self.now,
                    'expires_at': self.now + 3600, 'lock_sha256': sha256(canonical(lock))}
        inputs = build_inputs(self.sha, context_hash, lock, epoch)
        evidence['inputs_sha256'] = sha256(inputs)
        reports = {}
        for role in lock['images']:
            folder = self.output / role
            folder.mkdir(parents=True)
            config = canonical({'config': {'User': '65534:65534', 'Labels': {'role': role}}})
            config_hash = sha256(config)
            manifest = canonical({'config': {'digest': 'sha256:' + config_hash, 'size': len(config)}, 'layers': []})
            image = sha256(manifest)
            index = canonical({'manifests': [{'digest': 'sha256:' + image}]})
            archive = folder / 'image-1.oci'
            with tarfile.open(archive, 'w') as tar:
                for name, raw in [('index.json', index), ('blobs/sha256/' + config_hash, config),
                                  ('blobs/sha256/' + image, manifest)]:
                    member = tarfile.TarInfo(name)
                    member.size = len(raw)
                    tar.addfile(member, io.BytesIO(raw))
            archive_hash = sha256(archive.read_bytes())
            sbom = canonical(validate_image_sbom(self.root, role, self.runtime_sbom(role), include_frontend=True))
            provenance = canonical(image_provenance(role, image, archive_hash, self.sha, context_hash,
                                                    lock, epoch, builder, materials))
            reports[role] = {'SchemaVersion': 2, 'ArtifactType': 'container_image',
                             'Metadata': {'ImageID': 'sha256:' + config_hash}, 'Results': [{'Class': 'os-pkgs'}]}
            (folder / 'sbom.spdx.json').write_bytes(sbom)
            (folder / 'provenance.json').write_bytes(provenance)
            evidence['images'][role] = {'digest': image, 'archive_sha256': archive_hash, 'reproducible': True,
                                        'sbom_sha256': sha256(sbom), 'provenance_sha256': sha256(provenance)}
        compose = compose_files(self.output, evidence['images'], self.sha, epoch, materials, builder)
        evidence['compose'] = {name: sha256(raw) for name, raw in compose.items()}
        for name, raw in compose.items():
            (self.output / name).write_bytes(raw)
        (self.output / 'build-inputs.json').write_bytes(inputs)

        def verify(revoked=()):
            for role, report in reports.items():
                raw = canonical(report)
                (self.output / role / 'scan.json').write_bytes(raw)
                evidence['images'][role]['scan_sha256'] = sha256(raw)
            (self.output / 'image-evidence.json').write_bytes(canonical(evidence))
            (self.output / 'SHA256SUMS').write_bytes(image_checksums(evidence))
            envelope, keys = test_envelope(evidence, self.now, payload_name='evidence')
            return verify_local_images(decode(envelope), keys, self.now, self.output, self.sha, lock, builder,
                                       root=self.root, revoked_digests=revoked)

        self.assertEqual(verify(), evidence)
        for revoked in (evidence['images']['web']['sbom_sha256'], evidence['lock_sha256'], sha256(image_checksums(evidence))):
            with self.subTest(revoked=revoked), self.assertRaises(ValueError):
                verify([revoked])
        report = reports['database']
        report['Results'][0]['Vulnerabilities'] = [{'Severity': 'HIGH'}]
        with self.assertRaises(ValueError):
            verify()
        del report['Results'][0]['Vulnerabilities']
        image_id = report['Metadata']['ImageID']
        report['Metadata']['ImageID'] = reports['web']['Metadata']['ImageID']
        with self.assertRaises(ValueError):
            verify()
        report['Metadata']['ImageID'] = image_id
        (self.output / 'build-inputs.json').write_bytes(b'{}')
        with self.assertRaises(ValueError):
            verify()

    def test_signed_bootstrap_verifier_checks_artifact_and_build_evidence(self):
        from attest import (bootstrap_evidence, bootstrap_provenance, checksums, git, hash_file, sha256,
                            test_envelope, verify_bootstrap)
        from bootstrap import load_definition
        from contract import canonical

        self.output.mkdir()
        definition = load_definition(self.root / 'scripts/release/bootstrap.json')
        context = sha256(git(self.root, 'archive', '--format=tar', self.sha, 'scripts/release'))
        raw = self.output / 'bootstrap.raw'
        raw_bytes = b'test-only bootstrap filesystem'
        raw.write_bytes(raw_bytes)
        raw_hash = sha256(raw_bytes)
        sbom = {'spdxVersion': 'SPDX-2.3', 'packages': [
            {'name': name, 'versionInfo': version} for name, version in definition['packages'].items()
        ]}
        sbom_raw = canonical(sbom)
        sbom_hash = sha256(sbom_raw)
        files = {'bootstrap.spdx.json': sbom_raw,
                 'bootstrap-provenance.json': canonical(bootstrap_provenance(
                     self.root, self.sha, definition, context, raw_hash, sbom_hash, sbom)),
                 'bootstrap-evidence.json': bootstrap_evidence(self.sha, definition, context, raw_hash, sbom_hash)}
        for name, data in files.items():
            (self.output / name).write_bytes(data)
        digests = {'bootstrap.raw': raw_hash, **{name: sha256(data) for name, data in files.items()}}
        sums = checksums(digests)
        (self.output / 'SHA256SUMS').write_bytes(sums)
        manifest = {'schema_version': 1, 'source_sha': self.sha, 'artifacts': {**digests, 'SHA256SUMS': sha256(sums)}}
        envelope, keys = test_envelope(manifest, self.now)
        (self.output / 'bootstrap-envelope.json').write_bytes(envelope)
        with self.assertRaises(ValueError):
            verify_bootstrap(self.root, self.sha, self.output, keys, self.now)

        # Exercise real hashing, with a small fixture in place of the production disk geometry.
        def hash_fixture(path, size):
            self.assertEqual(size, definition['filesystem_size_mib'] * 1024**2)
            return hash_file(path, len(raw_bytes))

        with patch('attest.hash_file', side_effect=hash_fixture):
            self.assertEqual(verify_bootstrap(self.root, self.sha, self.output, keys, self.now), manifest)
            (self.output / 'bootstrap-evidence.json').write_bytes(b'{}')
            with self.assertRaises(ValueError):
                verify_bootstrap(self.root, self.sha, self.output, keys, self.now)
