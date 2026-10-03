"""Exercise the read-only image's checked-hash Python bytecode contract."""

import importlib.util
import py_compile
import shlex
import struct
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[1]
VALIDATOR = ROOT / "tests/fixtures/scripts/validate-fixtures.py"


class ReadOnlyBytecodeTests(unittest.TestCase):
    def test_image_precompiles_after_copy_and_before_non_root_runtime(self):
        dockerfile = (ROOT / "Dockerfile.ci").read_text()
        command = ("RUN python3 -m compileall -q -f --invalidation-mode checked-hash "
                   "/workspace/scripts /workspace/tests")
        self.assertIn(command, dockerfile)
        self.assertLess(dockerfile.index("COPY tests /workspace/tests"),
                        dockerfile.index(command))
        self.assertLess(dockerfile.index(command), dockerfile.index("USER 65534:65534"))

    def test_precompiled_validator_does_not_recompile_in_read_only_mode(self):
        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "validator.py"
            source.write_bytes(VALIDATOR.read_bytes())
            py_compile.compile(str(source), doraise=True,
                               invalidation_mode=py_compile.PycInvalidationMode.CHECKED_HASH)
            spec = importlib.util.spec_from_file_location("precompiled_validator", source)
            module = importlib.util.module_from_spec(spec)
            with patch("sys.dont_write_bytecode", True), patch.object(
                spec.loader, "source_to_code", side_effect=AssertionError("recompiled source")
            ):
                spec.loader.exec_module(module)
            self.assertEqual(len(module.REQUIRED_FIXTURE_NAMES), 19)

    def test_checked_hash_rejects_stale_bytecode_after_source_change(self):
        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "validator.py"
            source.write_bytes(VALIDATOR.read_bytes())
            py_compile.compile(str(source), doraise=True,
                               invalidation_mode=py_compile.PycInvalidationMode.CHECKED_HASH)
            source.write_text(source.read_text() + "\nBYTECODE_INVALIDATION_PROBE = True\n")
            spec = importlib.util.spec_from_file_location("changed_validator", source)
            module = importlib.util.module_from_spec(spec)
            with patch("sys.dont_write_bytecode", True), patch.object(
                spec.loader, "source_to_code", wraps=spec.loader.source_to_code
            ) as compile_source:
                spec.loader.exec_module(module)
            compile_source.assert_called_once()
            self.assertTrue(module.BYTECODE_INVALIDATION_PROBE)

    def test_build_command_replaces_existing_timestamp_cache(self):
        command = next(line for line in (ROOT / "Dockerfile.ci").read_text().splitlines()
                       if line.startswith("RUN python3 -m compileall "))
        args = shlex.split(command)[1:]
        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "validator.py"
            source.write_bytes(VALIDATOR.read_bytes())
            cache = Path(py_compile.compile(str(source), doraise=True,
                         invalidation_mode=py_compile.PycInvalidationMode.TIMESTAMP))
            self.assertEqual(struct.unpack("<I", cache.read_bytes()[4:8])[0], 0)
            subprocess.run([sys.executable, *args[1:-2], str(source)], check=True)
            self.assertEqual(struct.unpack("<I", cache.read_bytes()[4:8])[0], 3,
                             "build must replace timestamp caches with checked hashes")


if __name__ == "__main__":
    unittest.main()
