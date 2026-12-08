#!/usr/bin/env python3
"""
Tests for commitlint.py - Conventional Commits + SemVer validator.
Uses only Python standard library.
"""

import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


SCRIPT = Path(__file__).resolve().parent.parent / "scripts" / "ci" / "commitlint.py"


def run_commitlint(args: list[str], input_text: str | None = None) -> tuple[int, str, str]:
    """Run commitlint.py with given args, return (exit_code, stdout, stderr)."""
    import tempfile
    cmd = [sys.executable, str(SCRIPT)] + args
    if input_text is not None:
        with tempfile.NamedTemporaryFile(mode='w', suffix='.txt', delete=False) as f:
            f.write(input_text)
            temp_path = f.name
        try:
            cmd_with_file = [sys.executable, str(SCRIPT), temp_path]
            result = subprocess.run(cmd_with_file, capture_output=True)
        finally:
            Path(temp_path).unlink(missing_ok=True)
    else:
        result = subprocess.run(cmd, capture_output=True)
    return result.returncode, result.stdout.decode().strip(), result.stderr.decode().strip()


def assert_valid_commit(msg: str, desc: str):
    """Assert a commit message is valid."""
    code, out, err = run_commitlint([], input_text=msg)
    if code != 0:
        raise AssertionError(f"{desc}: expected valid, got exit {code}: {err}\nMessage:\n{msg}")
    print(f"  PASS: {desc}")


def assert_invalid_commit(msg: str, desc: str, expected_error_substr: str | None = None):
    """Assert a commit message is invalid."""
    code, out, err = run_commitlint([], input_text=msg)
    if code == 0:
        raise AssertionError(f"{desc}: expected invalid, got valid\nMessage:\n{msg}")
    if expected_error_substr and expected_error_substr not in err:
        raise AssertionError(f"{desc}: expected error containing '{expected_error_substr}', got: {err}")
    print(f"  PASS: {desc} (correctly rejected)")


def assert_valid_pr_title(title: str, desc: str):
    """Assert a PR title is valid."""
    code, out, err = run_commitlint(["--pr-title", title])
    if code != 0:
        raise AssertionError(f"{desc}: expected valid, got exit {code}: {err}")
    print(f"  PASS: {desc}")


def assert_invalid_pr_title(title: str, desc: str, expected_error_substr: str | None = None):
    """Assert a PR title is invalid."""
    code, out, err = run_commitlint(["--pr-title", title])
    if code == 0:
        raise AssertionError(f"{desc}: expected invalid, got valid")
    if expected_error_substr and expected_error_substr not in err:
        raise AssertionError(f"{desc}: expected error containing '{expected_error_substr}', got: {err}")
    print(f"  PASS: {desc} (correctly rejected)")


def assert_valid_version(tag: str, desc: str):
    """Assert a version tag is valid."""
    code, out, err = run_commitlint(["--version-tag", tag])
    if code != 0:
        raise AssertionError(f"{desc}: expected valid, got exit {code}: {err}")
    print(f"  PASS: {desc}")


def assert_invalid_version(tag: str, desc: str, expected_error_substr: str | None = None):
    """Assert a version tag is invalid."""
    code, out, err = run_commitlint(["--version-tag", tag])
    if code == 0:
        raise AssertionError(f"{desc}: expected invalid, got valid")
    if expected_error_substr and expected_error_substr not in err:
        raise AssertionError(f"{desc}: expected error containing '{expected_error_substr}', got: {err}")
    print(f"  PASS: {desc} (correctly rejected)")


def test_commit_messages():
    """Test conventional commit message validation."""
    print("\n=== Commit Message Tests ===")

    # Valid: basic feat
    assert_valid_commit(
        "feat: add new feature\n",
        "basic feat"
    )

    # Valid: fix
    assert_valid_commit(
        "fix: resolve bug in parser\n",
        "basic fix"
    )

    # Valid: with scope
    assert_valid_commit(
        "feat(parser): add new feature\n",
        "feat with scope"
    )
    assert_valid_commit(
        "fix(ci): resolve workflow issue\n",
        "fix with scope"
    )

    # Valid: breaking change via !
    assert_valid_commit(
        "feat!: breaking change introduced\n",
        "breaking change via !"
    )
    assert_valid_commit(
        "feat(api)!: breaking change in API\n",
        "breaking change with scope via !"
    )

    # Valid: breaking change via footer
    assert_valid_commit(
        "feat: add new feature\n\nBREAKING CHANGE: this changes the API\n",
        "breaking change via BREAKING CHANGE footer"
    )

    # Valid: with body
    assert_valid_commit(
        "feat: add new feature\n\nThis is a longer description\nthat spans multiple lines\nand explains the change\n",
        "feat with body"
    )

    # Valid: with footer
    assert_valid_commit(
        "feat: add new feature\n\nCloses: #123\nRefs: #456\n",
        "feat with footers"
    )

    # Valid: all allowed types
    for t in ["build", "chore", "ci", "docs", "feat", "fix", "perf", "refactor", "revert", "style", "test"]:
        assert_valid_commit(
            f"{t}: example commit\n",
            f"valid type: {t}"
        )

    # Valid: scope with hyphens
    assert_valid_commit(
        "feat(my-scope): something\n",
        "scope with hyphens"
    )

    # Invalid: empty
    assert_invalid_commit(
        "",
        "empty message",
        "empty"
    )

    # Invalid: missing colon
    assert_invalid_commit(
        "feat add feature\n",
        "missing colon",
        "Invalid commit header"
    )

    # Invalid: missing type
    assert_invalid_commit(
        ": add feature\n",
        "missing type",
        "Invalid commit header"
    )

    # Invalid: invalid type
    assert_invalid_commit(
        "feature: add feature\n",
        "invalid type 'feature'",
        "Invalid commit type"
    )

    # Invalid: uppercase type
    assert_invalid_commit(
        "FEAT: add feature\n",
        "uppercase type",
        "Invalid commit header"
    )

    # Invalid: empty description
    assert_invalid_commit(
        "feat:\n",
        "empty description",
        "Invalid commit header"
    )

    # Invalid: description starts with space
    assert_invalid_commit(
        "feat:  add feature\n",
        "description starts with space",
        "Invalid commit header"
    )

    # Invalid: scope with uppercase
    assert_invalid_commit(
        "feat(MyScope): add feature\n",
        "uppercase scope",
        "Invalid commit header"
    )

    # Invalid: scope with underscore
    assert_invalid_commit(
        "feat(my_scope): add feature\n",
        "underscore in scope",
        "Invalid commit header"
    )

    # Invalid: scope starting with hyphen
    assert_invalid_commit(
        "feat(-scope): add feature\n",
        "scope starting with hyphen",
        "Invalid commit header"
    )

    # Invalid: BREAKING CHANGE without description
    assert_invalid_commit(
        "feat: add feature\n\nBREAKING CHANGE:\n",
        "BREAKING CHANGE without description",
        "must be followed by a description"
    )


def test_pr_titles():
    """Test PR title validation."""
    print("\n=== PR Title Tests ===")

    assert_valid_pr_title("feat: add new feature", "valid PR title")
    assert_valid_pr_title("fix(ci): resolve workflow issue", "valid PR title with scope")
    assert_valid_pr_title("feat!: breaking change", "valid PR title with breaking !")

    assert_invalid_pr_title("", "empty PR title", "empty")
    assert_invalid_pr_title("feat: add\n\nbody", "multi-line PR title", "single line")
    assert_invalid_pr_title("feature: add feature", "invalid type in PR title", "Invalid commit type")
    assert_invalid_pr_title("feat:", "empty description in PR title", "Invalid PR title")


def test_version_tags():
    """Test SemVer version tag validation."""
    print("\n=== Version Tag Tests ===")

    # Valid versions
    assert_valid_version("1.0.0", "basic version")
    assert_valid_version("v1.0.0", "version with v prefix")
    assert_valid_version("0.1.0", "initial development version")
    assert_valid_version("0.0.0", "zero version (SemVer 2.0.0 allows)")
    assert_valid_version("10.20.30", "large numbers")
    assert_valid_version("1.0.0-alpha", "prerelease")
    assert_valid_version("1.0.0-alpha.1", "prerelease with numeric")
    assert_valid_version("1.0.0-alpha.beta", "prerelease with multiple identifiers")
    assert_valid_version("1.0.0-rc.1", "rc prerelease")
    assert_valid_version("1.0.0+build", "build metadata")
    assert_valid_version("1.0.0+build.1", "build metadata with dot")
    assert_valid_version("1.0.0-alpha+build", "prerelease and build")
    assert_valid_version("v1.0.0-alpha.1+build.2", "full version with v prefix")

    # Invalid versions
    assert_invalid_version("", "empty version", "empty")
    assert_invalid_version("1.0", "incomplete version", "Invalid version tag")
    assert_invalid_version("1.0.0.0", "too many parts", "Invalid version tag")
    assert_invalid_version("v1.0", "incomplete with v", "Invalid version tag")
    assert_invalid_version("1.0.0-", "trailing hyphen", "Invalid version tag")
    assert_invalid_version("1.0.0+", "trailing plus", "Invalid version tag")
    assert_invalid_version("01.0.0", "leading zero in major", "Invalid version tag")
    assert_invalid_version("1.01.0", "leading zero in minor", "Invalid version tag")
    assert_invalid_version("1.0.01", "leading zero in patch", "Invalid version tag")
    assert_invalid_version("1.0.0-01", "leading zero in prerelease numeric", "Invalid version tag")
    assert_invalid_version("1.0.0-alpha!", "invalid char in prerelease", "Invalid version tag")
    assert_invalid_version("1.0.0+build!", "invalid char in build", "Invalid version tag")
    assert_invalid_version("1.0.0-alpha..beta", "double dot in prerelease", "Invalid version tag")
    assert_invalid_version("1.0.0+build..1", "double dot in build", "Invalid version tag")
    # Version-like tags that don't match the old trigger globs must still be rejected
    assert_invalid_version("1.2", "two-part version", "Invalid version tag")
    assert_invalid_version("V1.2.3", "uppercase V prefix", "Invalid version tag")


def test_cli_usage():
    """Test CLI usage errors."""
    print("\n=== CLI Usage Tests ===")

    # No args
    code, out, err = run_commitlint([])
    assert code == 2, f"Expected exit 2 for no args, got {code}"

    # Unknown flag
    code, out, err = run_commitlint(["--unknown"])
    assert code == 2, f"Expected exit 2 for unknown flag, got {code}"

    # --pr-title without value
    code, out, err = run_commitlint(["--pr-title"])
    assert code == 2, f"Expected exit 2 for missing pr-title value, got {code}"

    # --version-tag without value
    code, out, err = run_commitlint(["--version-tag"])
    assert code == 2, f"Expected exit 2 for missing version-tag value, got {code}"

    # Nonexistent file
    code, out, err = run_commitlint(["/nonexistent/file"])
    assert code == 2, f"Expected exit 2 for nonexistent file, got {code}"

    print("  PASS: CLI usage errors")


def test_unicode_digit_rejection():
    """Test that Unicode digits are rejected in SemVer tags."""
    print("\n=== Unicode Digit Rejection Tests ===")
    
    # Unicode digits should be rejected
    assert_invalid_version("1٠.0.0", "Unicode digit \\u0660 in major", "Invalid version tag")
    assert_invalid_version("1.0.0٠", "Unicode digit in patch", "Invalid version tag")
    assert_invalid_version("1.0.0-alpha٠", "Unicode digit in prerelease", "Invalid version tag")
    
    # ASCII digits should still work
    assert_valid_version("1.0.0", "basic version")
    assert_valid_version("1.0.0-alpha.1", "prerelease with ASCII digits")
    assert_valid_version("1.0.0+build.1", "build metadata with ASCII digits")


def test_single_space_after_colon():
    """Test that exactly one space is required after header colon."""
    print("\n=== Single Space After Colon Tests ===")
    
    # Single space should work
    assert_valid_commit("feat: add new feature\n", "feat with single space")
    assert_valid_pr_title("feat: add new feature", "PR title with single space")
    
    # Tab after colon should be rejected
    assert_invalid_commit("feat:\tadd feature\n", "tab after colon", "Invalid commit header")
    assert_invalid_pr_title("feat\tadd feature", "tab after colon in PR title", "Invalid PR title")
    
    # Double space after colon should be rejected
    assert_invalid_commit("feat:  add feature\n", "double space after colon", "Invalid commit header")
    assert_invalid_pr_title("feat:  add feature", "double space after colon in PR title", "Invalid PR title")

    # Leading/trailing whitespace must be rejected without normalization
    assert_invalid_pr_title("\nfeat: add parser", "leading newline in PR title", "whitespace")
    assert_invalid_pr_title("feat: add parser ", "trailing space in PR title", "whitespace")
    assert_invalid_pr_title(" feat: add parser", "leading space in PR title", "whitespace")


def test_no_strip_before_header():
    """Test that leading blank lines are not stripped before header selection."""
    print("\n=== No Strip Before Header Tests ===")
    
    # Commit with leading blank lines should fail
    assert_invalid_commit(
        "\n\nfeat: add new feature\n",
        "commit with leading blank lines",
        "Commit message must not start with blank lines"
    )
    
    # Commit with trailing newlines should still work
    assert_valid_commit(
        "feat: add new feature\n\n\n",
        "feat with trailing newlines"
    )
    
    # Commit with blank lines in body should work
    assert_valid_commit(
        "feat: add new feature\n\nBREAKING CHANGE: this changes the API\n",
        "feat with BREAKING CHANGE footer"
    )


def test_blank_line_between_header_and_body():
    """Regression: Codex P2 finding - missing blank line before body must fail."""
    print("\n=== Blank Line Between Header and Body Tests ===")

    # Body directly after header without blank line should fail
    assert_invalid_commit(
        "feat: add new feature\nbody without separator\n",
        "missing blank line before body",
        "Commit message must have a blank line between header and body"
    )

    # Footer directly after header without blank line should also fail
    assert_invalid_commit(
        "fix: correct parser\nRefs: #12\n",
        "footer immediately after header",
        "Commit message must have a blank line between header and body"
    )

    # Properly separated body should pass
    assert_valid_commit(
        "feat: add new feature\n\nBody paragraph explaining the change.\n",
        "blank line separated body"
    )

    # Properly separated footer block should pass
    assert_valid_commit(
        "feat: add new feature\n\nBREAKING CHANGE: API changed.\nRefs: #12\n",
        "blank line separated footers"
    )


def test_line_separator_pr_titles():
    """Regression: Codex P2 finding - internal carriage returns must fail."""
    print("\n=== Line Separator PR Title Tests ===")

    assert_invalid_pr_title(
        "feat: add parser\rsecond line",
        "carriage return inside PR title",
        "single line"
    )
    assert_invalid_pr_title(
        "feat: add parser\r\nsecond line",
        "CRLF inside PR title",
        "single line"
    )
    assert_valid_pr_title("feat: add parser", "plain single-line title")


def test_blank_line_before_breaking_footer():
    """Regression: Codex P2 finding - BREAKING CHANGE footer directly after
    body text must fail."""
    print("\n=== Blank Line Before Breaking Footer Tests ===")

    assert_invalid_commit(
        "feat: change API\n\nBody text\nBREAKING CHANGE: incompatible\n",
        "breaking footer directly after body text",
        "blank line before the BREAKING CHANGE footer"
    )

    # Consecutive footers form one block: BREAKING CHANGE may follow another
    # footer without an extra blank line (Codex P2)
    assert_valid_commit(
        "feat: change API\n\nRefs: #12\nBREAKING CHANGE: incompatible\n",
        "breaking footer after another footer"
    )

    assert_valid_commit(
        "feat: change API\n\nRefs #12\nBREAKING CHANGE: incompatible\n",
        "breaking footer after space-hash footer"
    )

    # An unseparated ordinary footer does not legitimize the block: body text
    # directly above the footer block is still an error (Codex P2)
    assert_invalid_commit(
        "feat: change API\n\nBody text\nRefs: #12\nBREAKING CHANGE: incompatible\n",
        "footer block without separator from body",
        "blank line before the BREAKING CHANGE footer"
    )

    # Properly separated breaking footer still passes
    assert_valid_commit(
        "feat: change API\n\nBody text\n\nBREAKING CHANGE: incompatible\n",
        "breaking footer separated by blank line"
    )

    # Footer as first line after header still passes (header/footer separator)
    assert_valid_commit(
        "feat: change API\n\nBREAKING CHANGE: incompatible\n",
        "breaking footer immediately after blank line"
    )


def test_multiline_footer_value_before_breaking_footer():
    """Regression: Codex P2 finding 3862314916 - Preserve multiline footer
    values when finding the footer-block boundary."""
    print("\n=== Multiline Footer Value Before Breaking Footer Tests ===")

    # A footer value can span multiple lines; the next footer token terminates it.
    # The continuation line is not itself token-shaped, but it is part of the
    # preceding footer's value, so the block boundary walk-back must skip it.
    assert_valid_commit(
        "feat: change API\n\nRefs: issue details\ncontinued explanation\nBREAKING CHANGE: incompatible\n",
        "multiline footer value followed by BREAKING CHANGE"
    )

    # Indented continuation lines are also part of the footer value.
    assert_valid_commit(
        "feat: change API\n\nCloses: #123\n  continuation with indentation\nBREAKING CHANGE: incompatible\n",
        "indented multiline footer value followed by BREAKING CHANGE"
    )


def test_version_tag_rejects_surrounding_whitespace():
    """Regression: Codex P2 finding 3862314926 - Reject surrounding
    whitespace in version inputs."""
    print("\n=== Version Tag Whitespace Rejection Tests ===")

    assert_invalid_version(
        " 1.2.3 ",
        "version tag with leading and trailing spaces",
        "Invalid version tag"
    )
    assert_invalid_version(
        " 1.2.3",
        "version tag with leading space",
        "Invalid version tag"
    )
    assert_invalid_version(
        "1.2.3 ",
        "version tag with trailing space",
        "Invalid version tag"
    )
    assert_invalid_version(
        "  v1.2.3  ",
        "version tag with v prefix and surrounding spaces",
        "Invalid version tag"
    )


def test_multiline_footer_multiple_continuation_lines():
    """Regression: Codex P2 finding 3875591466 - Walk through every
    multiline footer continuation, not just one."""
    assert_valid_commit(
        "feat: change API\n\nRefs: details\nfirst continuation\n"
        "second continuation\nBREAKING CHANGE: incompatible\n",
        "footer value with two continuation lines"
    )


def test_indented_body_not_classified_as_footer():
    """Regression: Codex P2 finding 3875591473 - Indented body text must
    not be mistaken for a footer token at column 0."""
    # An indented token-shaped line is NOT a footer, so a following
    # BREAKING CHANGE has no separator and must be rejected.
    assert_invalid_commit(
        "feat: x\n\n  Refs: #12\nBREAKING CHANGE: incompatible\n",
        "indented body line must not count as a footer",
        "blank line before the BREAKING CHANGE footer"
    )
    # A footer at column 0 may still carry an indented multiline value.
    assert_valid_commit(
        "feat: x\n\nRefs: #12\n  indented continuation\nBREAKING CHANGE: incompatible\n",
        "footer at column 0 with indented continuation value"
    )


def test_huge_semver_does_not_crash():
    """Regression: Codex P2 finding 3875591482 - A valid SemVer with very
    large numeric components must validate without an int() ValueError."""
    big = "1" * 5000 + ".0.0"
    assert_valid_version(big, "SemVer with oversized major component")


def main():
    try:
        test_commit_messages()
        test_pr_titles()
        test_version_tags()
        test_cli_usage()
        test_unicode_digit_rejection()
        test_single_space_after_colon()
        test_no_strip_before_header()
        test_blank_line_between_header_and_body()
        test_line_separator_pr_titles()
        test_blank_line_before_breaking_footer()
        test_multiline_footer_value_before_breaking_footer()
        test_version_tag_rejects_surrounding_whitespace()
        test_multiline_footer_multiple_continuation_lines()
        test_indented_body_not_classified_as_footer()
        test_huge_semver_does_not_crash()
        print("\n=== ALL TESTS PASSED ===")
        return 0
    except AssertionError as e:
        print(f"\n=== TEST FAILED ===\n{e}")
        return 1
    except Exception as e:
        print(f"\n=== TEST ERROR ===\n{e}")
        return 1


class CommitlintContractTests(unittest.TestCase):
    def test_commitlint_contract(self):
        self.assertEqual(main(), 0)


if __name__ == "__main__":
    sys.exit(main())