#!/usr/bin/env python3
"""Check the current literal COPY/deny-default allowlist without Docker."""
import ast
import fnmatch
import shlex
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


class ImageInputsTest(unittest.TestCase):
    def test_private_storage_is_excluded_even_through_parent_directory_rules(self):
        rules = (ROOT / ".dockerignore").read_text().splitlines()
        allowed = [rule[1:].rstrip("/") for rule in rules if rule.startswith("!")]
        for name in ("storage/firmware-private/01ARZ3NDEKTSV4RRFFQ69G5FAV",
                     "storage/firmware-private/tmp/livewire-tmp/private-upload",
                     "storage/firmware-private/tmp/livewire-tmp/private-upload.json",
                     "storage/app/private/private-upload"):
            with self.subTest(path=name):
                path = Path(name)
                # Allowing a directory also allows its descendants in Docker's context.
                candidates = [path.as_posix(), *(parent.as_posix() for parent in path.parents)]
                self.assertFalse(any(fnmatch.fnmatchcase(candidate, rule)
                                     for candidate in candidates for rule in allowed))

    def test_validator_inputs_are_packaged(self):
        rules = (ROOT / ".dockerignore").read_text().splitlines()
        self.assertEqual(rules[0], "*")
        # This repository uses only explicit negated paths after deny-all.
        self.assertTrue(all(rule.startswith("!") for rule in rules[1:] if rule))
        allowed = [rule[1:].rstrip("/") for rule in rules[1:] if rule]
        packaged = set()
        for line in (ROOT / "Dockerfile.ci").read_text().splitlines():
            if not line.startswith("COPY "):
                continue
            _, *sources, destination = shlex.split(line)
            self.assertTrue(destination.startswith("/workspace/"))
            for source in sources:
                path = ROOT / source
                files = path.rglob("*") if path.is_dir() else [path]
                for file in files:
                    if not file.is_file():
                        continue
                    relative = file.relative_to(ROOT).as_posix()
                    if any(fnmatch.fnmatchcase(relative, rule) for rule in allowed):
                        target = Path(destination).relative_to("/workspace")
                        if path.is_dir():
                            target /= file.relative_to(path)
                        elif destination.endswith("/"):
                            target /= file.name
                        packaged.add(target.as_posix())
        tree = ast.parse((ROOT / "scripts/ci/check-repository.py").read_text())
        required = next(ast.literal_eval(node.value) for node in tree.body
                        if isinstance(node, ast.Assign)
                        and any(isinstance(t, ast.Name) and t.id == "REQUIRED" for t in node.targets))
        # Inputs read by the contract regression and the other copied tests.
        required += ["REPORT.md", "compose.runtime-test.yaml", "scripts/ci/check-repository.py",
                     "scripts/ci/commitlint.py", ".github/workflows/conventional-commits.yml",
                     "Dockerfile.appliance-database", "scripts/appliance/build-mvp.py",
                     "scripts/appliance/console.sh", "scripts/appliance/start.sh",
                     "scripts/appliance/update.py"]
        self.assertFalse(set(required) - packaged,
                         f"missing image inputs: {sorted(set(required) - packaged)}")
        self.assertFalse(any(p.startswith(("previous-work/", ".git/")) for p in packaged))


if __name__ == "__main__":
    unittest.main()
