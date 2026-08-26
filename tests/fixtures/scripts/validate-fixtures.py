#!/usr/bin/env python3
"""Validate replay fixtures and manifest for the ASIC Testbench."""

import hashlib
import json
import re
import sys
from pathlib import Path

FIXTURES_DIR = Path(__file__).parent.parent.resolve()
MANIFEST_PATH = FIXTURES_DIR / "manifest.json"


def sha256_file(path: Path) -> str:
    """Compute SHA-256 hex digest of a file."""
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(8192), b""):
            h.update(chunk)
    return h.hexdigest()


def canonical_source_hash(fixture: dict) -> str:
    """Canonical fixture digest: SHA-256 over the compact, key-sorted JSON
    encoding of the fixture with the self-referential ``sourceHash`` field
    removed. This keeps the hash verifiable without circularity."""
    body = {k: v for k, v in fixture.items() if k != "sourceHash"}
    encoded = json.dumps(body, sort_keys=True, separators=(",", ":"), ensure_ascii=False)
    return hashlib.sha256(encoded.encode("utf-8")).hexdigest()


def discover_fixture_files() -> list:
    """Recursively find every fixture file under the category directories,
    excluding the top-level manifest."""
    files = sorted(p for p in FIXTURES_DIR.rglob("*.json") if p.name != "manifest.json")
    return files


def validate_json_parses(path: Path):
    """Return (parsed dict or None, error string or None)."""
    try:
        with open(path) as f:
            return json.load(f), None
    except (json.JSONDecodeError, UnicodeDecodeError) as exc:
        return None, str(exc)


def validate_required_fields(fixture: dict, required: list) -> list:
    """Return list of missing required fields."""
    missing = []
    for field in required:
        if field not in fixture or fixture[field] is None:
            missing.append(field)
    return missing


REQUIRED_REDACTION_CATEGORIES = [
    "credentials",
    "pool workers",
    "serial numbers",
    "MAC addresses",
    "IP addresses",
    "private firmware URLs",
    "customer data",
    "operational addresses",
]


def validate_redaction_checklist(fixture: dict) -> list:
    """Check that redactionChecklist covers all required categories."""
    provided = set(fixture.get("redactionChecklist", []))
    missing = [c for c in REQUIRED_REDACTION_CATEGORIES if c not in provided]
    return missing


VALID_RESULTS = (
    "PASS", "FAIL", "BLOCKED", "SAFETY_ATTENTION_REQUIRED", "COMPLETED",
    "UNKNOWN", "MANUALLY_PRINTED",
)
VALID_SOURCE_CLASSES = ("sanitized-capture", "synthetic")

# Relative replay timestamps: +<non-negative integer>s
RELATIVE_TIMESTAMP_RE = re.compile(r"\+(\d+)s")


def validate_replay_inputs(fixture: dict, rel_path: str) -> list:
    """Every fixture must carry concrete replayable input events so parser and
    workflow tests can reproduce the expected result, not only metadata about
    the desired outcome.

    Each entry in eventOrder needs a matching replayInputs.events entry whose
    payload contains deterministic synthetic evidence for that event.
    """
    errors = []
    inputs = fixture.get("replayInputs")
    if not isinstance(inputs, dict):
        errors.append(f"{rel_path}: missing replayInputs object with concrete event payloads")
        return errors

    events = inputs.get("events")
    if not isinstance(events, list) or not events:
        errors.append(f"{rel_path}: replayInputs.events must be a non-empty array")
        return errors

    order = fixture.get("eventOrder", [])
    names = [e.get("event") for e in events if isinstance(e, dict)]
    if names != order:
        errors.append(
            f"{rel_path}: replayInputs.events must cover eventOrder exactly, got {names}"
        )
        return errors

    for event in events:
        name = event.get("event", "<unnamed>")
        payload = event.get("payload")
        if not isinstance(payload, dict) or not payload:
            errors.append(
                f"{rel_path}: event '{name}' has no payload with replayable evidence"
            )
            continue
        ts = payload.get("timestamp")
        if not isinstance(ts, str) or not RELATIVE_TIMESTAMP_RE.fullmatch(ts):
            errors.append(
                f"{rel_path}: event '{name}' timestamp must be relative (+s), got {ts!r}"
            )
        if "source" not in payload:
            errors.append(f"{rel_path}: event '{name}' payload must declare its evidence 'source'")

    # Timestamp-scheduled replay engines must preserve eventOrder, so the
    # relative timestamps must parse and be non-decreasing in event order.
    stamps = []
    for event in events:
        m = RELATIVE_TIMESTAMP_RE.fullmatch((event.get("payload") or {}).get("timestamp") or "")
        if not m:
            continue  # syntax errors already reported above
        stamps.append(int(m.group(1)))
    for i in range(1, len(stamps)):
        if stamps[i] < stamps[i - 1]:
            errors.append(
                f"{rel_path}: replay timestamps are not monotonic (nondecreasing "
                f"required so timestamp scheduling preserves eventOrder): {stamps}"
            )
            break

    # Cross-check: any dataTypes keys used by payloads should exist in dataTypes.
    data_types = fixture.get("dataTypes") or {}
    for event in events:
        for key in (event.get("payload") or {}):
            if key in ("timestamp", "source"):
                continue
            if data_types and key not in data_types:
                errors.append(
                    f"{rel_path}: event '{event.get('event')}' payload key "
                    f"'{key}' is absent from dataTypes"
                )
    return errors


REQUIRED_FIXTURE_FIELDS = [
    "schemaVersion", "sourceClass", "firmwareFamily", "name",
    "sourceHash", "redacted", "expectedResult", "eventOrder",
    "dataTypes", "missingVersusFalse", "relativeTiming",
    "vendorCodes", "normalizedResults", "provenance",
    "redactionChecklist", "replayInputs",
]


def validate_fixture(fixture_path: Path) -> list:
    """Validate a single fixture file. Returns list of error strings."""
    errors = []
    rel_path = str(fixture_path.relative_to(FIXTURES_DIR))

    fixture, parse_error = validate_json_parses(fixture_path)
    if parse_error:
        return [f"{rel_path}: does not parse as valid JSON ({parse_error})"]
    assert fixture is not None  # parse success guarantees a decoded object

    # 1. Required fields present
    missing = validate_required_fields(fixture, REQUIRED_FIXTURE_FIELDS)
    if missing:
        errors.append(f"{rel_path}: missing required fields: {', '.join(missing)}")

    # 2. Canonical sourceHash must be verifiable without circularity.
    expected_hash = fixture.get("sourceHash", "")
    if expected_hash:
        actual_hash = canonical_source_hash(fixture)
        if actual_hash != expected_hash:
            errors.append(
                f"{rel_path}: sourceHash mismatch: expected {expected_hash[:16]}..., "
                f"canonical hash is {actual_hash[:16]}..."
            )

    # 3. Redaction checklist completeness
    red_missing = validate_redaction_checklist(fixture)
    if red_missing:
        errors.append(
            f"{rel_path}: redaction checklist missing categories: {', '.join(red_missing)}"
        )

    # 4. Provenance and sourceClass agreement
    provenance_origin = fixture.get("provenance", {}).get("origin", "")
    source_class = fixture.get("sourceClass", "")
    if provenance_origin not in VALID_SOURCE_CLASSES:
        errors.append(
            f"{rel_path}: provenance.origin must be 'sanitized-capture' or "
            f"'synthetic', got '{provenance_origin}'"
        )
    if source_class not in VALID_SOURCE_CLASSES:
        errors.append(
            f"{rel_path}: sourceClass must be 'sanitized-capture' or "
            f"'synthetic', got '{source_class}'"
        )
    elif provenance_origin in VALID_SOURCE_CLASSES and source_class != provenance_origin:
        errors.append(
            f"{rel_path}: sourceClass '{source_class}' disagrees with "
            f"provenance.origin '{provenance_origin}'"
        )

    # 5. expectedResult enum
    if fixture.get("expectedResult") not in VALID_RESULTS:
        errors.append(
            f"{rel_path}: expectedResult must be one of {VALID_RESULTS}, "
            f"got '{fixture.get('expectedResult')}'"
        )

    # 6. Concrete replay inputs
    errors.extend(validate_replay_inputs(fixture, rel_path))

    # 7. Declared schema types: manifest.json requires dataTypes values to be strings.
    for key, value in (fixture.get("dataTypes") or {}).items():
        if not isinstance(value, str):
            errors.append(
                f"{rel_path}: dataTypes['{key}'] must be a string per "
                f"manifest.json, got {value!r}"
            )

    return errors


def validate_inventory(manifest: dict) -> list:
    """Compare the manifest's fixtureInventory with the fixtures actually on
    disk (names and canonical sourceHash values), bidirectionally."""
    errors = []
    inventory_entries = [
        entry for entry in (manifest.get("fixtureInventory") or [])
        if isinstance(entry, dict)
    ]
    # Detect duplicate names before collapsing to maps: one map entry
    # overwriting another would silently hide a copied fixture.
    seen_manifest = set()
    for entry in inventory_entries:
        name = entry.get("name", "")
        if name in seen_manifest:
            errors.append(f"manifest inventory contains duplicate fixture name: {name}")
        seen_manifest.add(name)
    inventory = {
        entry.get("name", ""): entry.get("sourceHash")
        for entry in inventory_entries
    }
    on_disk = {}
    seen_disk = set()
    for path in discover_fixture_files():
        parsed, err = validate_json_parses(path)
        if err or not isinstance(parsed, dict):
            continue
        name = parsed.get("name") or ""
        if name in seen_disk:
            errors.append(
                f"duplicate fixture name on disk: {name} ({path.name}); "
                "each fixture must have a unique internal name"
            )
        seen_disk.add(name)
        on_disk[name] = canonical_source_hash(parsed)

    for name in sorted(set(on_disk) - set(inventory)):
        errors.append(f"manifest inventory missing fixture present on disk: {name}")
    for name in sorted(set(inventory) - set(on_disk)):
        errors.append(f"manifest inventory lists fixture absent from disk: {name}")
    for name in sorted(set(inventory) & set(on_disk)):
        if inventory[name] != on_disk[name]:
            errors.append(
                f"manifest inventory sourceHash stale for {name}: manifest "
                f"{str(inventory[name])[:16]}... vs canonical {on_disk[name][:16]}..."
            )
    return errors


def validate_manifest(manifest_path=None) -> list:
    """Validate the manifest schema declaration and its fixture references."""
    errors = []
    manifest_path = manifest_path or MANIFEST_PATH

    if not manifest_path.exists():
        errors.append("manifest.json does not exist")
        return errors

    manifest, parse_error = validate_json_parses(manifest_path)
    if parse_error:
        return [f"manifest.json does not parse as valid JSON ({parse_error})"]
    assert manifest is not None  # parse success guarantees a decoded object

    properties = manifest.get("properties", {})

    sv = properties.get("schemaVersion", {})
    if sv.get("enum") != ["1.0.0"]:
        errors.append("manifest.json schemaVersion enum must be ['1.0.0']")

    sc = properties.get("sourceClass", {})
    if sc.get("enum") != ["sanitized-capture", "synthetic"]:
        errors.append("manifest.json sourceClass enum must be ['sanitized-capture', 'synthetic']")

    fixtures_schema = properties.get("fixtures", {})
    if fixtures_schema.get("type") != "array":
        errors.append("manifest.json fixtures must be type 'array'")
        return errors

    items = fixtures_schema.get("items", {})
    item_required = items.get("required", [])
    for field in ("name", "sourceHash", "redacted", "expectedResult"):
        if field not in item_required:
            errors.append(f"manifest.json fixtures.items.required must include '{field}'")

    result_enum = (
        items.get("properties", {}).get("expectedResult", {}).get("enum")
    )
    if result_enum != list(VALID_RESULTS):
        errors.append(
            f"manifest.json fixtures.expectedResult.enum must match {list(VALID_RESULTS)}"
        )

    # Manifest entries must reference real files and vice versa.
    errors.extend(validate_inventory(manifest))

    return errors


def validate_corpus():
    """Validate the whole corpus.

    Returns (errors, checked_file_count). checked counts every fixture file
    that was actually reached and validated, so an empty result can never
    mean 'no fixtures were found'.
    """
    all_errors = list(validate_manifest())
    checked = 0
    for ff in discover_fixture_files():
        all_errors.extend(validate_fixture(ff))
        checked += 1
    return all_errors, checked


def main() -> int:
    all_errors, checked = validate_corpus()
    if all_errors:
        print(f"VALIDATION FAILED: {len(all_errors)} error(s) found")
        for err in all_errors:
            print(f"  - {err}")
        return 1
    print(f"VALIDATION PASSED: {checked} fixtures and manifest are valid")
    return 0


if __name__ == "__main__":
    sys.exit(main())
