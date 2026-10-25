import importlib.util
import base64
import copy
import hashlib
import json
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
sys.path.pop(0)


def manifest():
    image = {"reference": "example.invalid/testbench@sha256:" + "a" * 64, "platform": "linux/amd64"}
    return {"schema_version": 1, "version": "0.1.0-rc.1", "channel": "beta", "sequence": 2, "rollout": "available",
            "source_sha": "b" * 40, "created_at": 100, "expires_at": 300, "minimum_bootstrap": "0.1.0",
            "migrations": {"minimum": 1, "maximum": 3},
            "images": {name: dict(image) for name in sorted(contract.IMAGE_ROLES)},
            "artifacts": {name: {"sha256": hashlib.sha256(name.encode()).hexdigest(), "size": len(name)}
                          for name in sorted(contract.REQUIRED_ARTIFACTS)}}


class ReleaseContractTest(unittest.TestCase):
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
        self.assertEqual(set(result["services"]), contract.IMAGE_ROLES | {"firmware-worker"})
        for service in result["services"].values():
            self.assertIn("@sha256:", service["image"])
            for key in ("build", "privileged", "devices", "ports", "network_mode"):
                self.assertNotIn(key, service)
        self.assertEqual(result["networks"], {"application": {"internal": True}})
        self.assertEqual(result["services"]["miner-agent"]["profiles"], ["replay-agent"])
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
        self.assertIn("Not an OCI", result["documentComment"])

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
            envelope, keys, policy = self.signed(data)
            for name, content in [("envelope", envelope), ("keys", keys), ("policy", policy)]:
                (root / (name + ".json")).write_bytes(contract.canonical(content))
            command = [sys.executable, str(ROOT / "scripts/release/candidate.py"), "verify",
                       "--envelope", str(root / "envelope.json"), "--trusted-keys", str(root / "keys.json"),
                       "--policy", str(root / "policy.json"), "--artifacts", str(artifacts), "--now", "200"]
            result = subprocess.run(command, capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 0, result.stderr)
            verified = json.loads(result.stdout)
            self.assertEqual(set(verified["verified_artifacts"]), contract.REQUIRED_ARTIFACTS)
            self.assertFalse(verified["publication_authorized"])
            (artifacts / "source.tar").write_bytes(b"tampered-source")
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
