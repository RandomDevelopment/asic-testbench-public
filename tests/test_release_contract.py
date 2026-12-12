import importlib.util
import base64
import copy
import hashlib
import json
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("release_contract", ROOT / "scripts/release/contract.py")
contract = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(contract)
sys.path.insert(0, str(ROOT / "scripts/release"))
import candidate
import notices
sys.path.pop(0)


def manifest():
    image = {"reference": "example.invalid/testbench@sha256:" + "a" * 64, "platform": "linux/amd64"}
    return {"schema_version": 1, "version": "0.1.0-rc.1", "channel": "beta", "sequence": 2, "rollout": "available",
            "source_sha": "b" * 40, "created_at": 100, "expires_at": 300, "minimum_bootstrap": "0.1.0",
            "migrations": {"minimum": 1, "maximum": 3},
            "images": {name: dict(image) for name in sorted(contract.IMAGE_ROLES)},
            "artifacts": {name: {"sha256": hashlib.sha256(name.encode()).hexdigest(), "size": len(name)}
                          for name in sorted(contract.REQUIRED_ARTIFACTS)}}


BUILDER = "https://example.invalid/builders/synthetic-only"


def provenance(data):
    subjects = [{"name": name, "digest": {"sha256": item["sha256"]}}
                for name, item in sorted(data["artifacts"].items()) if name != "provenance.json"]
    subjects += [{"name": "oci/" + role, "digest": {"sha256": image["reference"].split("@sha256:")[1]}}
                 for role, image in sorted(data["images"].items())]
    return {"_type": "https://in-toto.io/Statement/v1", "subject": subjects,
            "predicateType": "https://slsa.dev/provenance/v1", "predicate": {
                "buildDefinition": {"buildType": "https://github.com/RandomDevelopment/asic-testbench/release/v1",
                                    "externalParameters": {key: data[key] for key in ("source_sha", "version", "channel")},
                                    "resolvedDependencies": [{"uri": "git+https://github.com/RandomDevelopment/asic-testbench",
                                                              "digest": {"gitCommit": data["source_sha"]}}]},
                "runDetails": {"builder": {"id": BUILDER},
                               "metadata": {"invocationId": "https://example.invalid/runs/synthetic-only",
                                            "startedOn": "1970-01-01T00:01:20Z", "finishedOn": "1970-01-01T00:01:40Z"}}}}


def bind_provenance(data, statement):
    raw = contract.canonical(statement)
    data["artifacts"]["provenance.json"] = {"sha256": hashlib.sha256(raw).hexdigest(), "size": len(raw)}
    return raw


class ReleaseContractTest(unittest.TestCase):
    def test_source_notices_reject_lock_drift_changed_text_and_stale_exceptions(self):
        rendered = notices.render(ROOT)
        self.assertIn(b'composer:dompdf/dompdf v3.1.6', rendered)
        self.assertIn(b'livewire-npm:node_modules/alpinejs', rendered)
        self.assertIn(b'npm:node_modules/playwright', rendered)
        self.assertIn(b'Braiins Toolbox', rendered)
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            files = set(notices.MANUAL_NOTICES + notices.BUILD_INPUTS) | {
                'composer.lock', 'package-lock.json', 'docs/licenses/livewire-frontend.json',
                'docs/licenses/dependencies.json', 'docs/licenses/dependency-text.json', notices.CARGO_LOCK,
            }
            for file in files:
                target = root / file
                target.parent.mkdir(parents=True, exist_ok=True)
                shutil.copyfile(ROOT / file, target)
            self.assertEqual(notices.render(root), rendered)

            def change_lock(data):
                data['packages']['node_modules/playwright']['version'] = '0.0.0'

            def change_text(data):
                key = next(iter(data))
                data[key] += '\nchanged'

            def remove_exception(data):
                data['license_exceptions'].pop('composer:dompdf/dompdf')

            cases = [
                ('package-lock.json', change_lock, 'pinned dependency notice needs review'),
                ('docs/licenses/dependency-text.json', change_text, 'missing or changed notice text'),
                ('docs/licenses/dependencies.json', remove_exception, 'license-policy exception'),
            ]
            for path, change, error in cases:
                with self.subTest(path=path):
                    target = root / path
                    original = target.read_bytes()
                    data = json.loads(original)
                    change(data)
                    target.write_text(json.dumps(data))
                    with self.assertRaisesRegex(ValueError, error):
                        notices.render(root)
                    target.write_bytes(original)

            (root / 'docs/licenses/asic-rs.txt').write_bytes(b'')
            with self.assertRaisesRegex(ValueError, 'retained upstream notice'):
                notices.render(root)

    def test_manifest_rejects_unsigned_or_incomplete_candidate(self):
        with self.assertRaises(ValueError):
            contract.validate_manifest({"schema_version": 1})

    def test_manifest_requires_complete_digest_pins_and_strict_types(self):
        self.assertEqual(contract.validate_manifest(manifest()), manifest())
        for path, value in [
            (["schema_version"], True), (["sequence"], True), (["channel"], "nightly"),
            (["source_sha"], "main"), (["expires_at"], 100), (["minimum_bootstrap"], "01.1.0"),
            (["version"], "1.0.0-01"), (["images", "web", "reference"], "example.invalid/testbench:latest"),
            (["images", "proxy", "platform"], "windows/amd64"), (["artifacts", "source.tar", "size"], 0),
            (["images", "proxy", "platform"], "linux/arm64"),
            (["images", "proxy", "reference"], "example.invalid//repo@sha256:" + "a" * 64),
            (["images", "proxy", "reference"], "example.invalid:65536/repo@sha256:" + "a" * 64),
            (["artifacts", "source.tar", "sha256"], "x" * 64),
            (["images", "scheduler", "reference"], "example.invalid/different@sha256:" + "c" * 64),
        ]:
            with self.subTest(path=path, value=value):
                data = manifest()
                target = data
                for part in path[:-1]:
                    target = target[part]
                target[path[-1]] = value
                with self.assertRaises(ValueError):
                    contract.validate_manifest(data)
        data = manifest()
        data["artifacts"]["../secret"] = data["artifacts"]["source.tar"]
        with self.assertRaises(ValueError):
            contract.validate_manifest(data)
        data = manifest()
        data["channel"] = "stable"
        with self.assertRaises(ValueError):
            contract.validate_manifest(data)

    def test_development_bundle_manifest_has_its_own_strict_unsigned_contract(self):
        spec = importlib.util.spec_from_file_location('development_update', ROOT / 'scripts/appliance/update.py')
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        data = {'schema_version': 1, 'version': '0.1.0-dev.6', 'sequence': 10, 'source_sha': 'a' * 40,
                'image_sha256': 'b' * 64, 'migrations_sha256': 'c' * 64}
        self.assertEqual(module.verify_manifest(contract.canonical(data)), data)
        v2 = {
            **data,
            'schema_version': 2,
            'images': {'web': 'b' * 64, 'observation-agent': 'd' * 64, 'proxy': 'e' * 64},
        }
        self.assertEqual(module.verify_manifest(contract.canonical(v2)), v2)
        for field, value in [('source_sha', 'main'), ('image_sha256', 'a'), ('migrations_sha256', None),
                             ('version', '0.1.0-dev.05'), ('sequence', False), ('signature', 'unused'),
                             ('schema_version', 3)]:
            with self.subTest(field=field), self.assertRaises(ValueError):
                module.verify_manifest(contract.canonical({**data, field: value}))
        with self.assertRaises(ValueError):
            module.verify_manifest(contract.canonical({**v2, 'images': {**v2['images'], 'web': 'f' * 64}}))
        with self.assertRaises(ValueError):
            contract.validate_manifest(data)

    def test_json_rejects_duplicate_members_constants_floats_and_oversize_input(self):
        for raw in [b'{"a":1,"a":2}', b'{"a":{"b":1,"b":2}}', b'{"a":NaN}', b'{"a":1.5}',
                    b'\xff', b' ' * (contract.MAX_DOCUMENT_BYTES + 1)]:
            with self.subTest(raw=raw[:80]), self.assertRaises(ValueError):
                contract.decode(raw)
        self.assertEqual(contract.canonical({"b": 2, "a": 1}), b'{"a":1,"b":2}')

    def test_local_artifact_verification_rejects_corruption_missing_files_and_symlinks(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            for name in contract.REQUIRED_ARTIFACTS:
                (root / name).write_bytes(name.encode())
            self.assertEqual(len(contract.verify_artifacts(manifest(), root)), len(contract.REQUIRED_ARTIFACTS))
            path = root / "source.tar"
            path.write_bytes(b"X" * len("source.tar"))
            with self.assertRaises(ValueError):
                contract.verify_artifacts(manifest(), root)
            path.unlink()
            with self.assertRaises(ValueError):
                contract.verify_artifacts(manifest(), root)
            destination = root / "outside"
            destination.write_bytes(b"source.tar")
            path.symlink_to(destination)
            with self.assertRaises(ValueError):
                contract.verify_artifacts(manifest(), root)

    def test_compose_contains_only_complete_immutable_replay_services(self):
        result = candidate.compose(manifest())
        self.assertEqual(set(result["services"]), contract.IMAGE_ROLES | {"firmware-worker", "print-worker"})
        for service in result["services"].values():
            self.assertIn("@sha256:", service["image"])
            for key in ("build", "privileged", "devices", "ports", "network_mode"):
                self.assertNotIn(key, service)
        self.assertEqual(result["networks"], {"application": {"internal": True}})
        self.assertEqual(result["services"]["miner-agent"]["profiles"], ["replay-agent"])
        self.assertTrue(result["services"]["scheduler"]["init"])
        self.assertEqual(result["services"]["scheduler"]["stop_signal"], "SIGTERM")
        self.assertIn("${DB_PASSWORD:?", result["services"]["web"]["environment"]["DB_PASSWORD"])
        self.assertIn("fpm-socket:/run/testbench-fpm", result["services"]["web"]["volumes"])
        self.assertIn("fpm-socket:/run/testbench-fpm:ro", result["services"]["proxy"]["volumes"])
        for name in ("worker", "scheduler", "database", "miner-agent", "firmware-worker"):
            self.assertFalse(any("fpm-socket" in volume for volume in result["services"][name].get("volumes", [])))
        self.assertEqual(result["services"]["firmware-worker"]["profiles"], ["disabled-adapters"])

    def test_readiness_fails_closed_and_does_not_grant_publication(self):
        data = manifest()
        evidence = {"schema_version": 1, "source_sha": data["source_sha"],
                    "manifest_sha256": hashlib.sha256(contract.canonical(data)).hexdigest(),
                    "gates": {name: {"result": "not_run", "evidence_sha256": None} for name in candidate.GATES}}
        result = candidate.readiness(data, evidence)
        self.assertFalse(result["statements_complete"])
        self.assertEqual(set(result["blocked_gates"]), candidate.GATES)
        for gate in evidence["gates"].values():
            gate.update(result="passed", evidence_sha256="d" * 64)
        result = candidate.readiness(data, evidence)
        self.assertTrue(result["statements_complete"])
        self.assertFalse(result["publication_authorized"])
        for field in ("source_sha", "manifest_sha256"):
            wrong = copy.deepcopy(evidence)
            wrong[field] = "e" * len(wrong[field])
            with self.assertRaises(ValueError):
                candidate.readiness(data, wrong)
        del evidence["gates"]["owner_approval"]
        with self.assertRaises(ValueError):
            candidate.readiness(data, evidence)

    def test_source_sbom_is_deterministic_and_covers_both_lockfiles(self):
        result = candidate.source_sbom(ROOT, "a" * 40)
        self.assertEqual(result, candidate.source_sbom(ROOT, "a" * 40))
        composer = json.loads((ROOT / "composer.lock").read_text())
        npm = json.loads((ROOT / "package-lock.json").read_text())
        self.assertEqual(len(result["packages"]), len(composer["packages"]) + len(composer["packages-dev"]) + len(npm["packages"]) - 1)
        self.assertEqual(result["spdxVersion"], "SPDX-2.3")
        self.assertIn("Not an OCI", result["comment"])

    def test_manifest_generation_binds_existing_files_and_rejects_modified_compose(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            data = manifest()
            for name in contract.REQUIRED_ARTIFACTS:
                (root / name).write_bytes(name.encode())
            (root / "compose.json").write_bytes(contract.canonical(candidate.compose(data)))
            metadata = {key: value for key, value in data.items() if key != "artifacts"}
            result = candidate.generate_manifest(metadata, root)
            self.assertEqual(candidate.generate_manifest(metadata, root), result)
            self.assertEqual(result["artifacts"]["compose.json"]["size"], (root / "compose.json").stat().st_size)
            contract.verify_artifacts(result, root)
            changed = candidate.compose(data)
            changed["services"]["web"]["privileged"] = True
            (root / "compose.json").write_bytes(contract.canonical(changed))
            with self.assertRaises(ValueError):
                candidate.generate_manifest(metadata, root)

    def test_cli_rejects_malformed_input_without_printing_candidate_details(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "manifest.json"
            path.write_text('{"private":"synthetic-do-not-echo"}')
            result = subprocess.run([sys.executable, str(ROOT / "scripts/release/candidate.py"),
                                     "compose", "--manifest", str(path)], capture_output=True, text=True, timeout=5)
            self.assertEqual(result.returncode, 1)
            self.assertEqual(result.stdout, "")
            self.assertEqual(json.loads(result.stderr), {"error": "release_candidate_rejected"})

    def test_semantic_version_order_handles_numeric_prerelease_and_stable_release(self):
        versions = ["0.1.0-1", "0.1.0-alpha", "0.1.0-rc.2", "0.1.0-rc.10", "0.1.0", "0.2.0"]
        self.assertEqual(sorted(reversed(versions), key=contract.version_order), versions)

    def test_provenance_rejects_another_source_even_with_matching_file_hash(self):
        data = manifest()
        statement = provenance(data)
        statement["predicate"]["buildDefinition"]["externalParameters"]["source_sha"] = "f" * 40
        raw = bind_provenance(data, statement)
        with self.assertRaises(ValueError):
            candidate.verify_provenance(data, raw, BUILDER)

    def test_provenance_accepts_complete_bindings_and_rejects_changed_raw_bytes(self):
        data = manifest()
        raw = bind_provenance(data, provenance(data))
        self.assertTrue(candidate.verify_provenance(data, raw, BUILDER))
        with self.assertRaises(ValueError):
            candidate.verify_provenance(data, raw + b"\n", BUILDER)

    def test_provenance_rejects_missing_duplicate_changed_and_extra_subjects(self):
        for operation in ("missing", "duplicate", "changed", "extra"):
            data = manifest()
            statement = provenance(data)
            if operation == "missing":
                statement["subject"].pop()
            elif operation == "duplicate":
                statement["subject"][-1] = statement["subject"][0]
            elif operation == "changed":
                statement["subject"][0]["digest"]["sha256"] = "e" * 64
            else:
                statement["subject"].append({"name": "unexpected", "digest": {"sha256": "e" * 64}})
            raw = bind_provenance(data, statement)
            with self.subTest(operation=operation), self.assertRaises(ValueError):
                candidate.verify_provenance(data, raw, BUILDER)

    def test_provenance_rejects_wrong_builder_material_commit_and_build_time(self):
        for path, value in [
            (["runDetails", "builder", "id"], "https://example.invalid/unapproved-builder"),
            (["runDetails", "metadata", "startedOn"], "1970-01-01T00:02:00Z"),
            (["runDetails", "metadata", "finishedOn"], "1970-01-01T00:02:00Z"),
            (["buildDefinition", "resolvedDependencies"], []),
            (["buildDefinition", "resolvedDependencies"], [{"uri": "git+https://github.com/RandomDevelopment/asic-testbench", "digest": {"gitCommit": "f" * 40}}]),
            (["buildDefinition", "externalParameters", "version"], "9.0.0"),
            (["buildDefinition", "externalParameters", "channel"], "stable"),
        ]:
            data = manifest()
            statement = provenance(data)
            target = statement["predicate"]
            for key in path[:-1]:
                target = target[key]
            target[path[-1]] = value
            raw = bind_provenance(data, statement)
            with self.subTest(path=path), self.assertRaises(ValueError):
                candidate.verify_provenance(data, raw, BUILDER)

    def test_provenance_validates_extra_materials_timestamps_and_https_identifiers(self):
        data = manifest()
        statement = provenance(data)
        dependency = {"uri": "file:composer.lock", "digest": {"sha256": "c" * 64}}
        statement["predicate"]["buildDefinition"]["resolvedDependencies"].append(dependency)
        self.assertTrue(candidate.verify_provenance(data, bind_provenance(data, statement), BUILDER))
        statement["predicate"]["buildDefinition"]["resolvedDependencies"].append(dependency)
        with self.assertRaises(ValueError):
            candidate.verify_provenance(data, bind_provenance(data, statement), BUILDER)
        for builder in ["http://example.invalid/builder", "https://user:synthetic@example.invalid/builder",
                        "https://example.invalid/builder?synthetic=query", "https://example.invalid:65536/builder"]:
            statement = provenance(data)
            statement["predicate"]["runDetails"]["builder"]["id"] = builder
            with self.subTest(builder=builder), self.assertRaises(ValueError):
                candidate.verify_provenance(data, bind_provenance(data, statement), builder)
        for timestamp in ["1970-02-30T00:00:00Z", "1970-01-01T00:01:20.1Z", "1969-12-31T23:59:59Z"]:
            statement = provenance(data)
            statement["predicate"]["runDetails"]["metadata"]["startedOn"] = timestamp
            with self.subTest(timestamp=timestamp), self.assertRaises(ValueError):
                candidate.verify_provenance(data, bind_provenance(data, statement), BUILDER)


class ReleaseSignatureTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.directory = tempfile.TemporaryDirectory()
        cls.root = Path(cls.directory.name)
        cls.private = cls.root / "ephemeral-test-only.pem"
        subprocess.run(["openssl", "genpkey", "-algorithm", "ED25519", "-out", str(cls.private)],
                       check=True, capture_output=True, timeout=5)
        cls.public = subprocess.run(["openssl", "pkey", "-in", str(cls.private), "-pubout"],
                                    check=True, capture_output=True, timeout=5).stdout.decode()
        cls.key_id = contract.public_key_id(cls.public)

    @classmethod
    def tearDownClass(cls):
        cls.directory.cleanup()

    def signed(self, data=None):
        data = manifest() if data is None else data
        path = self.root / "manifest.json"
        path.write_bytes(contract.canonical(data))
        signature = subprocess.run(["openssl", "pkeyutl", "-sign", "-rawin", "-inkey", str(self.private),
                                    "-in", str(path)], check=True, capture_output=True, timeout=5).stdout
        envelope = {"manifest": data, "key_id": self.key_id, "signature": base64.b64encode(signature).decode()}
        keys = {self.key_id: {"public_key": self.public, "not_before": 50, "expires_at": 400, "revoked": False}}
        policy = {"channel": "beta", "minimum_sequence": 2, "minimum_version": "0.1.0-rc.1", "bootstrap_version": "0.1.0", "schema_version": 2, "revoked_digests": []}
        return envelope, keys, policy

    def test_real_ed25519_verification_rejects_tampering_wrong_keys_and_unsigned_data(self):
        envelope, keys, policy = self.signed()
        self.assertEqual(contract.verify_signed(envelope, keys, 200, policy), manifest())
        wrong = copy.deepcopy(envelope)
        wrong["manifest"]["sequence"] = 3
        with self.assertRaises(ValueError):
            contract.verify_signed(wrong, keys, 200, policy)
        for wrong in [manifest(), {**envelope, "signature": ""}, {**envelope, "key_id": "a" * 64}]:
            with self.subTest(wrong=wrong.keys()), self.assertRaises(ValueError):
                contract.verify_signed(wrong, keys, 200, policy)

    def test_cli_verifies_signed_exact_artifacts_then_rejects_a_changed_file(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            artifacts = root / "candidate"
            artifacts.mkdir()
            data = manifest()
            for name in contract.REQUIRED_ARTIFACTS:
                (artifacts / name).write_bytes(name.encode())
            (artifacts / "compose.json").write_bytes(contract.canonical(candidate.compose(data)))
            data = candidate.generate_manifest({key: value for key, value in data.items() if key != "artifacts"}, artifacts)
            (artifacts / "provenance.json").write_bytes(contract.canonical(provenance(data)))
            data = candidate.generate_manifest({key: value for key, value in data.items() if key != "artifacts"}, artifacts)
            envelope, keys, policy = self.signed(data)
            for name, content in [("envelope", envelope), ("keys", keys), ("policy", policy)]:
                (root / (name + ".json")).write_bytes(contract.canonical(content))
            command = [sys.executable, str(ROOT / "scripts/release/candidate.py"), "verify",
                       "--envelope", str(root / "envelope.json"), "--trusted-keys", str(root / "keys.json"),
                       "--policy", str(root / "policy.json"), "--artifacts", str(artifacts), "--now", "200", "--builder-id", BUILDER]
            result = subprocess.run(command, capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 0, result.stderr)
            verified = json.loads(result.stdout)
            self.assertEqual(set(verified["verified_artifacts"]), contract.REQUIRED_ARTIFACTS)
            self.assertFalse(verified["publication_authorized"])
            self.assertTrue(verified["provenance_consistent"])
            self.assertFalse(verified["builder_authenticated"])
            (artifacts / "source.tar").write_bytes(b"tampered-source")
            result = subprocess.run(command, capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 1)
            self.assertEqual(json.loads(result.stderr), {"error": "release_candidate_rejected"})
            (artifacts / "source.tar").write_bytes(b"source.tar")
            wrong = provenance(data)
            wrong["predicate"]["buildDefinition"]["externalParameters"]["source_sha"] = "f" * 40
            (artifacts / "provenance.json").write_bytes(contract.canonical(wrong))
            data = candidate.generate_manifest({key: value for key, value in data.items() if key != "artifacts"}, artifacts)
            envelope, keys, policy = self.signed(data)
            (root / "envelope.json").write_bytes(contract.canonical(envelope))
            self.assertEqual(contract.verify_signed(envelope, keys, 200, policy), data)
            result = subprocess.run(command, capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 1)
            self.assertEqual(json.loads(result.stderr), {"error": "release_candidate_rejected"})

    def test_policy_rejects_expiry_revocation_downgrade_cross_channel_and_incompatible_schema(self):
        envelope, keys, policy = self.signed()
        for time in (49, 99, 300, 400):
            with self.subTest(time=time), self.assertRaises(ValueError):
                contract.verify_signed(envelope, keys, time, policy)
        for field, value in [("channel", "stable"), ("minimum_sequence", 3), ("minimum_version", "0.1.0"),
                             ("minimum_version", "0.1.0-rc.2"), ("bootstrap_version", "0.0.9"),
                             ("bootstrap_version", "0.1.0-rc.1"), ("schema_version", 0),
                             ("revoked_digests", ["a" * 64]),
                             ("revoked_digests", [hashlib.sha256(contract.canonical(envelope["manifest"])).hexdigest()])]:
            wrong = {**policy, field: value}
            with self.subTest(field=field, value=value), self.assertRaises(ValueError):
                contract.verify_signed(envelope, keys, 200, wrong)
        keys[self.key_id]["revoked"] = True
        with self.assertRaises(ValueError):
            contract.verify_signed(envelope, keys, 200, policy)


if __name__ == "__main__":
    unittest.main()
