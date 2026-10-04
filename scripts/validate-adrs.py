#!/usr/bin/env python3
"""Validate the initial ASIC Testbench ADR set and recorded acceptance provenance."""

from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path
from urllib.parse import unquote, urlparse

REPO_ROOT = Path(__file__).resolve().parents[1]
ID_RE = re.compile(r"^ADR-(\d{4})$")
ADR_FILE_RE = re.compile(r"^(ADR-\d{4})-[a-z0-9]+(?:-[a-z0-9]+)*\.md$")
STATUS_RE = re.compile(r"^- Status:[ \t]*([^\r\n]*?)[ \t]*$", re.MULTILINE)
HEADING_RE = re.compile(r"^# (ADR-\d{4}):", re.MULTILINE)
TITLE_RE = re.compile(r"^# ADR-\d{4}: (.+?)\s*$", re.MULTILINE)
LINK_RE = re.compile(r"!?\[[^\]]*\]\(([^)]+)\)")
INDEX_ROW_RE = re.compile(
    r"^\|\s*(ADR-\d{4})\s*\|\s*\[([^\]]+)\]\(([^)]+\.md)\)\s*\|\s*([^|]+?)\s*\|\s*(?:[^|]*)\|\s*$"
)
INITIAL_ISSUE6_ADR_IDS = tuple(f"ADR-{number:04d}" for number in range(1, 12))
REQUIRED_SECTIONS = (
    "Context",
    "Decision",
    "Alternatives",
    "Consequences",
    "Security implications",
    "Testing implications",
    "Dependencies",
    "Dependent work",
    "Supersession rules",
)
ALLOWED_STATUSES = {"Proposed", "Accepted", "Superseded", "Deprecated", "Rejected"}
ACCEPTANCE_FILENAME = "acceptance-2026-10-03.json"
# This is the recorded operator decision for the fixed initial issue #6 set,
# not a mechanism for an agent to grant approval or authenticate an operator.
INITIAL_ACCEPTANCE = {
    "schema_version": 1,
    "decision": "Accepted",
    "accepted_by": "Nick Foster",
    "accepted_on": "2026-10-03",
    "approved_revision": "2d33a8896f34e78861b0be83c4a2a281a54a3e57",
    "adr_ids": list(INITIAL_ISSUE6_ADR_IDS),
    "source": {
        "kind": "explicit operator instruction",
        "context": "ASIC Testbench PR #73 architecture review",
        "request": "Do you approve this revised architecture so I can record the decisions as accepted and prepare it for merge?",
        "response": "yeah go",
    },
}


def unique_record_keys(pairs: list[tuple[str, object]]) -> dict[str, object]:
    record: dict[str, object] = {}
    for key, value in pairs:
        if key in record:
            raise ValueError(f"duplicate acceptance record key: {key}")
        record[key] = value
    return record


def validate_acceptance_record(root: Path, errors: list[str]) -> None:
    path = root / "docs" / "adr" / ACCEPTANCE_FILENAME
    try:
        record = json.loads(path.read_text(encoding="utf-8"), object_pairs_hook=unique_record_keys)
    except (OSError, ValueError) as exc:
        fail(errors, f"{path}: invalid or missing acceptance record: {exc}")
        return
    if not isinstance(record, dict) or type(record.get("schema_version")) is not int or record != INITIAL_ACCEPTANCE:
        fail(errors, f"{path}: acceptance record must match the recorded operator, date, approved revision, complete decision set, and approval source")


def fail(errors: list[str], message: str) -> None:
    errors.append(message)


def local_link_target(link: str) -> str | None:
    target = unquote(link.strip())
    parsed = urlparse(target)
    if parsed.scheme or parsed.netloc or target.startswith("#"):
        return None
    return parsed.path.split("?", 1)[0].split("#", 1)[0]


def read_metadata(text: str, path: Path, errors: list[str]) -> tuple[str | None, str | None]:
    heading = HEADING_RE.search(text)
    heading_id = heading.group(1) if heading else None
    if not heading:
        fail(errors, f"{path}: missing ADR heading")
    statuses = STATUS_RE.findall(text)
    if len(statuses) != 1:
        fail(errors, f"{path}: exactly one Status metadata field is required")
    status_match = STATUS_RE.search(text)
    status = status_match.group(1).strip() if status_match else None
    if not status_match:
        fail(errors, f"{path}: missing Status metadata")
    return heading_id, status


def validate_link(link: str, source: Path, root: Path, errors: list[str]) -> None:
    target = local_link_target(link)
    if not target:
        return
    destination = (source.parent / target).resolve()
    try:
        destination.relative_to(root.resolve())
    except ValueError:
        fail(errors, f"{source}: link escapes documentation root: {link}")
        return
    if not destination.exists():
        fail(errors, f"{source}: missing local link target: {link}")
        return
    if destination.is_dir():
        fail(errors, f"{source}: local link target is a directory: {link}")


def validate_adr_file(path: Path, root: Path, errors: list[str]) -> str | None:
    text = path.read_text(encoding="utf-8")
    heading_id, status = read_metadata(text, path, errors)
    match = ADR_FILE_RE.match(path.name)
    filename_id = match.group(1) if match else None
    if not match:
        fail(errors, f"{path}: filename must match ADR-NNNN-kebab-case-title.md")
    if heading_id and filename_id and heading_id != filename_id:
        fail(errors, f"{path}: heading ID {heading_id} does not match filename ID {filename_id}")
    if status not in ALLOWED_STATUSES:
        fail(errors, f"{path}: invalid status {status!r}")
    if status not in {"Proposed", "Accepted"}:
        fail(errors, f"{path}: initial issue #6 ADR status must be Proposed or recorded Accepted, found {status!r}; other transitions require separate operator review")
    acceptance_fields = {
        "Accepted by": INITIAL_ACCEPTANCE["accepted_by"],
        "Accepted on": INITIAL_ACCEPTANCE["accepted_on"],
        "Acceptance record": f"[Operator acceptance]({ACCEPTANCE_FILENAME})",
    }
    for field, expected in acceptance_fields.items():
        values = re.findall(rf"^- {re.escape(field)}:\s*(.*?)\s*$", text, re.MULTILINE)
        if status == "Accepted" and values != [expected]:
            fail(errors, f"{path}: acceptance metadata {field!r} must occur exactly once and match the operator acceptance record")
        if status == "Proposed" and values:
            fail(errors, f"{path}: Proposed ADR must not carry acceptance metadata")

    for section in REQUIRED_SECTIONS:
        if not re.search(rf"^## {re.escape(section)}\s*$", text, re.MULTILINE):
            fail(errors, f"{path}: missing required section ## {section}")

    for link in LINK_RE.findall(text):
        validate_link(link, path, root, errors)

    dependencies = re.search(r"^## Dependencies\s*\n(.*?)(?=^## |\Z)", text, re.MULTILINE | re.DOTALL)
    if not dependencies or not LINK_RE.search(dependencies.group(1)):
        fail(errors, f"{path}: Dependencies must contain at least one reference")
    dependent_work = re.search(r"^## Dependent work\s*\n(.*?)(?=^## |\Z)", text, re.MULTILINE | re.DOTALL)
    if not dependent_work or not dependent_work.group(1).strip():
        fail(errors, f"{path}: Dependent work must name a roadmap phase or explicitly state that no issue exists")
    return heading_id


def validate_index(index: Path, adr_files: list[Path], root: Path, errors: list[str]) -> None:
    text = index.read_text(encoding="utf-8")
    links = []
    for link in LINK_RE.findall(text):
        target = local_link_target(link)
        validate_link(link, index, root, errors)
        if not target or not target.endswith(".md"):
            continue
        if target.startswith("ADR-") and target.endswith(".md"):
            links.append(target)
    expected = [path.name for path in adr_files]
    if links != expected:
        fail(errors, f"{index}: ADR links must appear exactly once in numeric order; found {links}, expected {expected}")
    if len(links) != len(set(links)):
        fail(errors, f"{index}: duplicate ADR link detected")

    actual_metadata: dict[str, tuple[str, str | None, str | None, str | None]] = {}
    for path in adr_files:
        filename_match = ADR_FILE_RE.match(path.name)
        if not filename_match:
            continue
        adr_text = path.read_text(encoding="utf-8")
        title_match = TITLE_RE.search(adr_text)
        heading_match = HEADING_RE.search(adr_text)
        status_match = STATUS_RE.search(adr_text)
        actual_metadata[filename_match.group(1)] = (
            path.name,
            title_match.group(1).strip() if title_match else None,
            heading_match.group(1) if heading_match else None,
            status_match.group(1).strip() if status_match else None,
        )

    rows: list[tuple[str, str, str, str, int]] = []
    for line_number, line in enumerate(text.splitlines(), start=1):
        if not line.startswith("| ADR-"):
            continue
        row_match = INDEX_ROW_RE.match(line)
        if not row_match:
            fail(errors, f"{index}:{line_number}: malformed ADR index row")
            continue
        target = local_link_target(row_match.group(3))
        rows.append((row_match.group(1), row_match.group(2), target or row_match.group(3), row_match.group(4).strip(), line_number))

    seen: set[str] = set()
    for row_id, label, target, status, line_number in rows:
        if row_id in seen:
            fail(errors, f"{index}:{line_number}: duplicate ADR index row ID {row_id}")
            continue
        seen.add(row_id)
        actual = actual_metadata.get(row_id)
        if actual is None:
            fail(errors, f"{index}:{line_number}: index row {row_id} has no matching ADR file")
            continue
        filename, title, heading_id, actual_status = actual
        mismatches = []
        if label != title:
            mismatches.append(f"title {label!r} != heading {title!r}")
        if target != filename:
            mismatches.append(f"link {target!r} != file {filename!r}")
        if heading_id != row_id:
            mismatches.append(f"heading ID {heading_id!r} != row ID {row_id!r}")
        if actual_status != status:
            mismatches.append(f"status {actual_status!r} != row status {status!r}")
        if mismatches:
            fail(errors, f"{index}:{line_number}: index row {row_id} metadata does not match actual ADR metadata: {', '.join(mismatches)}")

    missing_rows = sorted(set(actual_metadata) - seen)
    extra_rows = sorted(seen - set(actual_metadata))
    if missing_rows:
        fail(errors, f"{index}: missing ADR index rows for {missing_rows}")
    if extra_rows:
        fail(errors, f"{index}: unknown ADR index rows for {extra_rows}")

    statuses = {metadata[3] for metadata in actual_metadata.values()}
    if len(statuses) != 1 or not statuses <= {"Proposed", "Accepted"}:
        fail(errors, f"{index}: initial issue #6 decision set must have one consistent Proposed or Accepted status")
    else:
        status = next(iter(statuses))
        if f"Every ADR has status `{status}`" not in text:
            fail(errors, f"{index}: index must state that all ADRs are {status}")
        if status == "Proposed" and "Operator approval is pending" not in text:
            fail(errors, f"{index}: index must state that operator approval is pending")
        if status == "Accepted" and ("Operator acceptance is recorded" not in text or ACCEPTANCE_FILENAME not in LINK_RE.findall(text)):
            fail(errors, f"{index}: index must link the recorded operator acceptance")


def validate_numbering(adr_files: list[Path], errors: list[str]) -> None:
    ids = []
    heading_ids = []
    for path in adr_files:
        match = ADR_FILE_RE.match(path.name)
        if match:
            ids.append(match.group(1))
        text = path.read_text(encoding="utf-8")
        heading = HEADING_RE.search(text)
        if heading:
            heading_ids.append(heading.group(1))
    expected = list(INITIAL_ISSUE6_ADR_IDS)
    if ids != expected:
        fail(errors, f"ADR filenames must exactly match the required initial issue #6 set {expected}; found {ids}")
    if heading_ids != expected:
        fail(errors, f"ADR headings must exactly match the required initial issue #6 set {expected}; found {heading_ids}")


def validate_template(template: Path, errors: list[str]) -> None:
    text = template.read_text(encoding="utf-8")
    for section in REQUIRED_SECTIONS:
        if f"## {section}" not in text:
            fail(errors, f"{template}: missing template section ## {section}")
    if STATUS_RE.findall(text) != ["Proposed"]:
        fail(errors, f"{template}: template must use exactly one Proposed status")


def validate_repository(root: Path) -> list[str]:
    errors: list[str] = []
    adr_dir = root / "docs" / "adr"
    index = adr_dir / "index.md"
    template = adr_dir / "template.md"
    if not adr_dir.is_dir():
        return [f"{adr_dir}: missing ADR directory"]
    if not index.is_file():
        errors.append(f"{index}: missing index")
    if not template.is_file():
        errors.append(f"{template}: missing template")

    adr_files = sorted(
        (path for path in adr_dir.glob("ADR-*.md") if path.name not in {"index.md", "template.md"}),
        key=lambda path: path.name,
    )
    if not adr_files:
        errors.append(f"{adr_dir}: no ADR files found")
    if any(status.strip() == "Accepted" for path in adr_files for status in STATUS_RE.findall(path.read_text(encoding="utf-8"))):
        validate_acceptance_record(root, errors)
    ids = []
    for path in adr_files:
        heading_id = validate_adr_file(path, root, errors)
        if heading_id:
            ids.append(heading_id)
    if len(ids) != len(set(ids)):
        errors.append(f"{adr_dir}: duplicate ADR ID detected in headings or files")
    validate_numbering(adr_files, errors)
    if index.is_file():
        validate_index(index, adr_files, root, errors)
    if template.is_file():
        validate_template(template, errors)
    return errors


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--root", type=Path, default=REPO_ROOT, help="repository root")
    args = parser.parse_args()
    errors = validate_repository(args.root.resolve())
    if errors:
        print("ADR validation failed:")
        for error in errors:
            print(f"- {error}")
        return 1
    first_adr = sorted((args.root / "docs" / "adr").glob("ADR-*.md"))[0]
    status = STATUS_RE.search(first_adr.read_text(encoding="utf-8")).group(1).strip()
    print(f"ADR validation passed: required initial issue #6 set of 11 {status} ADRs, template, index rows/metadata, links, numbering, status, acceptance provenance, and dependencies")
    return 0


if __name__ == "__main__":
    sys.exit(main())
