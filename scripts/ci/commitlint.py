#!/usr/bin/env python3
"""
Conventional Commits 1.0.0 and Semantic Versioning 2.0.0 validator.

Validates:
- Commit messages follow Conventional Commits 1.0.0 specification
- Version tags follow Semantic Versioning 2.0.0 specification
- PR titles follow Conventional Commits format

Public API contract for this repository:
- CLI: `python3 scripts/ci/commitlint.py <commit-message-file>`
- CLI: `python3 scripts/ci/commitlint.py --pr-title "<title>"`
- CLI: `python3 scripts/ci/commitlint.py --version-tag "<tag>"`
- Exit codes: 0 = valid, 1 = invalid, 2 = usage error

Configuration:
- Allowed types: build, chore, ci, docs, feat, fix, perf, refactor, revert, style, test
- Scopes: optional, lowercase alphanumeric with hyphens
- Breaking changes: '!' after type/scope or 'BREAKING CHANGE:' in body/footer
- Version tags: optional 'v' prefix, valid SemVer 2.0.0
"""

import re
import sys
from pathlib import Path
from typing import Optional


# Conventional Commits 1.0.0 allowed types (per spec + common extensions)
ALLOWED_TYPES = frozenset({
    "build", "chore", "ci", "docs", "feat", "fix", "perf",
    "refactor", "revert", "style", "test"
})

# Regex for Conventional Commits header: <type>[optional scope][!]: <description>
# Type: lowercase, scope: lowercase alphanumeric + hyphens (in parentheses)
# Optional ! for breaking change
# Description: any non-empty string not starting with whitespace
# Spec requires exactly one space after colon
HEADER_PATTERN = re.compile(
    r"^(?P<type>[a-z][a-z0-9]*)"          # type: lowercase, starts with letter
    r"(?:\((?P<scope>[a-z0-9][a-z0-9-]*)\))?"  # optional (scope)
    r"(?P<breaking>!)?"                    # optional !
    r": "                                   # colon + exactly one literal space
    r"(?P<description>\S.*)$"               # description: first char non-whitespace, then anything
)

# Body/footer: free-form text, but BREAKING CHANGE: must be followed by description
BREAKING_CHANGE_PATTERN = re.compile(
    r"^BREAKING CHANGE:\s+.+$",
    re.MULTILINE
)

# Also match BREAKING CHANGE: at end of line (no description)
BREAKING_CHANGE_EMPTY_PATTERN = re.compile(
    r"^BREAKING CHANGE:\s*$",
    re.MULTILINE
)

# Footer pattern: token: value (token is alphanumeric + hyphens, case-insensitive)
FOOTER_PATTERN = re.compile(
    r"^(?P<token>[A-Za-z0-9-]+):\s+(?P<value>.+)$",
    re.MULTILINE
)


# Semantic Versioning 2.0.0 regex (from semver.org)
# Optional 'v' prefix, then major.minor.patch[-prerelease][+build]
# Use explicit [0-9] instead of \d to reject Unicode digits
SEMVER_PATTERN = re.compile(
    r"^v?(?P<major>0|[1-9][0-9]*)\."
    r"(?P<minor>0|[1-9][0-9]*)\."
    r"(?P<patch>0|[1-9][0-9]*)"
    r"(?:-(?P<prerelease>(?:0|[1-9][0-9]*|[0-9]*[a-zA-Z-][0-9a-zA-Z-]*)"
    r"(?:\.(?:0|[1-9][0-9]*|[0-9]*[a-zA-Z-][0-9a-zA-Z-]*))*))?"
    r"(?:\+(?P<build>[0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$"
)


class ValidationError(Exception):
    """Raised when validation fails with a descriptive message."""
    pass


def validate_commit_message(message: str) -> list[str]:
    """
    Validate a full commit message against Conventional Commits 1.0.0.
    Returns list of error messages (empty if valid).
    """
    errors = []
    # Split lines without stripping leading whitespace - leading blank lines are invalid
    lines = message.splitlines()

    if not lines:
        errors.append("Commit message is empty")
        return errors

    # Leading blank lines are not allowed - header must be first line
    if lines[0].strip() == "":
        errors.append("Commit message must not start with blank lines")
        return errors

    # Validate header (first line)
    header = lines[0].rstrip()
    header_match = HEADER_PATTERN.match(header)
    if not header_match:
        errors.append(
            f"Invalid commit header: '{header}'. "
            f"Expected format: <type>[<scope>][!]: <description>"
        )
    else:
        commit_type = header_match.group("type")
        if commit_type not in ALLOWED_TYPES:
            errors.append(
                f"Invalid commit type: '{commit_type}'. "
                f"Allowed: {', '.join(sorted(ALLOWED_TYPES))}"
            )

        scope = header_match.group("scope")
        if scope and not re.fullmatch(r"[a-z0-9][a-z0-9-]*", scope):
            errors.append(
                f"Invalid scope: '{scope}'. "
                f"Scope must be lowercase alphanumeric with hyphens, starting with alphanumeric"
            )

        description = header_match.group("description")
        if not description or description.startswith(" "):
            errors.append("Commit description must not be empty or start with whitespace")

        if header_match.group("breaking"):
            # Header has ! - breaking change indicated
            pass

    # Conventional Commits 1.0.0: the body begins after exactly one blank line
    # following the header. A nonempty line immediately after the header is a
    # missing separator.
    if len(lines) > 1 and lines[1].strip() != "":
        errors.append(
            "Commit message must have a blank line between header and body"
        )

    # Validate body/footer for BREAKING CHANGE and footers
    body_footer = "\n".join(lines[1:]) if len(lines) > 1 else ""

    # Check for BREAKING CHANGE in body/footer
    has_breaking_footer = bool(BREAKING_CHANGE_PATTERN.search(body_footer))

    # Footers must begin after a blank line separating them from the body:
    # a BREAKING CHANGE footer directly below nonempty body text is a missing
    # separator (Conventional Commits 1.0.0). A preceding footer line is part
    # of the same contiguous footer block and does not need its own separator.
    # Both footer separator forms count as footers: "token: value" and the
    # alternate "token <space>#value" (Conventional Commits 1.0.0).
    # Conventional Commits 1.0.0 also permits a footer value to span
    # multiple lines: a continuation line that is not itself token-shaped
    # belongs to the preceding footer's value and must be skipped when
    # walking back through the contiguous footer block.
    ALT_FOOTER_PATTERN = re.compile(r"^[A-Za-z0-9-]+ #.+")

    # A footer token must begin at column 0; stripping the leading
    # whitespace would let indented body text (e.g. "  Refs: #12") masquerade
    # as a footer and hide a missing BREAKING CHANGE separator (Codex P2
    # 3875591473). Match the raw line, not its stripped form.
    def is_footer_line(text):
        if BREAKING_CHANGE_PATTERN.match(text) or \
                BREAKING_CHANGE_EMPTY_PATTERN.match(text):
            return True
        return bool(
            FOOTER_PATTERN.match(text) or ALT_FOOTER_PATTERN.match(text)
        )

    for i in range(2, len(lines)):
        if lines[i].startswith("BREAKING CHANGE:") and lines[i - 1].strip() != "":
            # Walk back to the beginning of the contiguous footer block; the
            # blank-line separator is required before the block as a whole.
            # A footer value may span multiple continuation lines. A line is
            # part of the block if it is a footer token, or a non-blank line
            # whose immediately preceding line is also part of the block
            # (i.e. a continuation of the footer value) (Codex P2 3875591466).
            j = i - 1
            while j >= 2:
                if lines[j].strip() == "":
                    break
                if is_footer_line(lines[j]):
                    j -= 1
                    continue
                # Non-footer, non-blank: it is a continuation only if the line
                # above it is itself part of the block (footer or continuation).
                if j - 1 >= 1 and (is_footer_line(lines[j - 1]) or
                                    (lines[j - 1].strip() != "" and j - 1 > 1)):
                    j -= 1
                    continue
                break
            if not (j == 1 and lines[1].strip() == ""):
                errors.append(
                    "Commit message must have a blank line before the "
                    "BREAKING CHANGE footer"
                )
            break

    # Validate footers (token: value format)
    # Skip the BREAKING CHANGE line when checking footers
    footer_lines = [
        line for line in lines[1:]
        if not BREAKING_CHANGE_PATTERN.match(line)
    ]
    for line in footer_lines:
        line = line.strip()
        if not line:
            continue
        if not FOOTER_PATTERN.match(line):
            # Allow any non-empty line that doesn't match footer format
            # but is not BREAKING CHANGE - this is lenient for body text
            pass

    # Check for BREAKING CHANGE without description
    if BREAKING_CHANGE_EMPTY_PATTERN.search(body_footer):
        errors.append("BREAKING CHANGE: must be followed by a description")

    return errors


def validate_pr_title(title: str) -> list[str]:
    """
    Validate a PR title against Conventional Commits format.
    PR title must be a valid conventional commit header (single line).
    """
    errors = []

    # Reject leading/trailing whitespace before any normalization: the title
    # as supplied must already be clean.
    if title != title.strip():
        errors.append("PR title must not have leading or trailing whitespace")
        return errors

    if not title:
        errors.append("PR title is empty")
        return errors

    # PR title must be a single line. splitlines() recognizes every line
    # boundary (\n, \r, \r\n, and Unicode separators), not just \n.
    if len(title.splitlines()) != 1:
        errors.append("PR title must be a single line")
        return errors

    header_match = HEADER_PATTERN.match(title)
    if not header_match:
        errors.append(
            f"Invalid PR title: '{title}'. "
            f"Expected format: <type>[<scope>][!]: <description>"
        )
    else:
        commit_type = header_match.group("type")
        if commit_type not in ALLOWED_TYPES:
            errors.append(
                f"Invalid commit type in PR title: '{commit_type}'. "
                f"Allowed: {', '.join(sorted(ALLOWED_TYPES))}"
            )

        scope = header_match.group("scope")
        if scope and not re.fullmatch(r"[a-z0-9][a-z0-9-]*", scope):
            errors.append(
                f"Invalid scope in PR title: '{scope}'. "
                f"Scope must be lowercase alphanumeric with hyphens, starting with alphanumeric"
            )

        description = header_match.group("description")
        if not description or description.startswith(" "):
            errors.append("PR title description must not be empty or start with whitespace")

    return errors


def validate_version_tag(tag: str) -> list[str]:
    """
    Validate a version tag against Semantic Versioning 2.0.0.
    Returns list of error messages (empty if valid).
    """
    errors = []
    if not tag:
        errors.append("Version tag is empty")
        return errors
    if tag != tag.strip():
        errors.append(
            f"Invalid version tag: '{tag}'. "
            f"Expected SemVer 2.0.0 format: v?MAJOR.MINOR.PATCH[-PRERELEASE][+BUILD]"
        )
        return errors
    match = SEMVER_PATTERN.match(tag)
    if not match:
        errors.append(
            f"Invalid version tag: '{tag}'. "
            f"Expected SemVer 2.0.0 format: v?MAJOR.MINOR.PATCH[-PRERELEASE][+BUILD]"
        )
        return errors

    # Additional semantic checks. Major/minor/patch are already validated by
    # the regex (no leading zeros, ASCII digits), so the regex-validated
    # strings are authoritative. Converting them to int() is unnecessary and
    # raises ValueError on inputs exceeding Python's digit-conversion limit
    # (Codex P2 3875591482); drop the dead conversions.
    prerelease = match.group("prerelease")
    if prerelease:
        # Check each prerelease identifier
        for ident in prerelease.split("."):
            if re.fullmatch(r"\d+", ident):
                # Numeric identifier - no leading zeros allowed (regex enforces this)
                if len(ident) > 1 and ident.startswith("0"):
                    errors.append(f"Prerelease numeric identifier must not have leading zeros: '{ident}'")
            elif not re.fullmatch(r"[0-9a-zA-Z-]+", ident):
                errors.append(f"Prerelease identifier contains invalid characters: '{ident}'")

    build = match.group("build")
    if build:
        for ident in build.split("."):
            if not re.fullmatch(r"[0-9a-zA-Z-]+", ident):
                errors.append(f"Build metadata identifier contains invalid characters: '{ident}'")

    return errors


def main():
    import sys
    
    if len(sys.argv) < 2:
        print("Usage:", file=sys.stderr)
        print("  python3 scripts/ci/commitlint.py <commit-message-file>", file=sys.stderr)
        print("  python3 scripts/ci/commitlint.py --pr-title \"<title>\"", file=sys.stderr)
        print("  python3 scripts/ci/commitlint.py --version-tag \"<tag>\"", file=sys.stderr)
        print("  echo \"<message>\" | python3 scripts/ci/commitlint.py -", file=sys.stderr)
        sys.exit(2)

    if sys.argv[1] == "--pr-title":
        if len(sys.argv) != 3:
            print("Usage: python3 scripts/ci/commitlint.py --pr-title \"<title>\"", file=sys.stderr)
            sys.exit(2)
        title = sys.argv[2]
        errors = validate_pr_title(title)
        if errors:
            for err in errors:
                print(f"ERROR: {err}", file=sys.stderr)
            sys.exit(1)
        print("PR title is valid")
        sys.exit(0)

    if sys.argv[1] == "--version-tag":
        if len(sys.argv) != 3:
            print("Usage: python3 scripts/ci/commitlint.py --version-tag \"<tag>\"", file=sys.stderr)
            sys.exit(2)
        tag = sys.argv[2]
        errors = validate_version_tag(tag)
        if errors:
            for err in errors:
                print(f"ERROR: {err}", file=sys.stderr)
            sys.exit(1)
        print(f"Version tag '{tag}' is valid")
        sys.exit(0)

    # Read commit message from file or stdin
    if sys.argv[1] == "-":
        message = sys.stdin.read()
    else:
        commit_file = Path(sys.argv[1])
        if not commit_file.is_file():
            print(f"Error: File not found: {commit_file}", file=sys.stderr)
            sys.exit(2)

        try:
            message = commit_file.read_text(encoding="utf-8")
        except OSError as e:
            print(f"Error reading commit message file: {e}", file=sys.stderr)
            sys.exit(2)

    errors = validate_commit_message(message)
    if errors:
        for err in errors:
            print(f"ERROR: {err}", file=sys.stderr)
        sys.exit(1)

    print("Commit message is valid")
    sys.exit(0)


if __name__ == "__main__":
    main()