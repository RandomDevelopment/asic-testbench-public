"""Keep the workflow-embedded commitlint checker aligned with scripts/ci/commitlint.py."""
import base64
import re
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
WORKFLOW = ROOT / '.github/workflows/conventional-commits.yml'
COMMITLINT = ROOT / 'scripts/ci/commitlint.py'
PAYLOAD = re.compile(r"printf %s '([A-Za-z0-9+/=]+)' \| base64 -d > ")

# Accept/reject pairs both checkers implement. The first message is the
# multiline footer value that 0f5776ba had to resync into the embedded checker.
CASES = (
    ('message', 'feat: change API\n\nRefs: issue details\ncontinued explanation\nBREAKING CHANGE: incompatible\n'),
    ('message', 'feat: change API\n\nRefs: details\nfirst continuation\nsecond continuation\nBREAKING CHANGE: incompatible\n'),
    ('message', 'feat: x\n\nRefs: #12\n  indented continuation\nBREAKING CHANGE: incompatible\n'),
    ('message', 'feat: subject\nbody without separator\n'),
    ('message', 'feat: change API\n\nBody text\nBREAKING CHANGE: incompatible\n'),
    ('message', 'feat: x\n\n  Refs: #12\nBREAKING CHANGE: incompatible\n'),
    ('message', '\nfeat: leading blanks\n'),
    ('title', 'fix(ci): scoped title'),
    ('title', 'feat: add parser\rsecond line'),
    ('title', '\nfeat: leading newline'),
)


def embedded_source(workflow_text):
    found = PAYLOAD.findall(workflow_text)
    if len(found) != 2 or found[0] != found[1]:
        raise AssertionError(
            'conventional-commits.yml must embed one identical bootstrap checker '
            'in both validation steps. Update both printf payloads together '
            '(they were hand-synced in 0f5776ba).'
        )
    return base64.b64decode(found[0])


def checker_exit(program, kind, text):
    with tempfile.TemporaryDirectory() as tmp:
        path = Path(tmp) / 'commitlint.py'
        path.write_bytes(program if isinstance(program, bytes) else Path(program).read_bytes())
        if kind == 'title':
            completed = subprocess.run(
                [sys.executable, str(path), '--pr-title', text],
                capture_output=True,
            )
        else:
            completed = subprocess.run(
                [sys.executable, str(path), '-'],
                input=text.encode(),
                capture_output=True,
            )
    if completed.returncode not in (0, 1):
        raise AssertionError(completed.stderr.decode()[:500] or 'commitlint checker crashed')
    return completed.returncode


def disagreements(workflow_text):
    embedded = embedded_source(workflow_text)
    errors = []
    for kind, text in CASES:
        canonical = checker_exit(COMMITLINT, kind, text)
        bootstrap = checker_exit(embedded, kind, text)
        if canonical != bootstrap:
            label = 'multiline footer value' if 'continued explanation' in text else text.splitlines()[0][:80]
            errors.append(
                f'{kind} {label!r}: scripts/ci/commitlint.py exits {canonical} but the '
                f'embedded checker exits {bootstrap}. Regenerate both printf payloads in '
                '.github/workflows/conventional-commits.yml from the corrected bootstrap '
                'checker (the drift fixed in 0f5776ba).'
            )
    return errors


class EmbeddedCommitlintParity(unittest.TestCase):
    def test_embedded_checker_matches_commitlint(self):
        workflow = WORKFLOW.read_text()
        errors = disagreements(workflow)
        self.assertEqual(errors, [])
        multiline = CASES[0][1]
        self.assertEqual(checker_exit(embedded_source(workflow), 'message', multiline), 0)
        self.assertEqual(checker_exit(COMMITLINT, 'message', multiline), 0)


if __name__ == '__main__':
    unittest.main()
