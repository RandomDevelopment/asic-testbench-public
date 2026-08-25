#!/usr/bin/env python3
"""Validate replay fixtures and manifest for the ASIC Testbench."""

import json
import hashlib
import os
import sys
from pathlib import Path

FIXTURES_DIR = Path(__file__).parent.resolve()
MANIFEST_PATH = FIXTURES_DIR / "manifest.json"
FIXTURE_PATTERN = "*.json"


def sha256_file(path: Path) -> str:
    """Compute SHA-256 hex digest of a file."""
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(8192), b""):
            h.update(chunk)
    return h.hexdigest()


def validate_json_parses(path: Path) -> bool:
    """Check that a file is valid JSON."""
    try:
        with open(path) as f:
            json.load(f)
        return True
    except (json.JSONDecodeError, UnicodeDecodeError):
        return False


def validate_required_fields(fixture: dict, required: list) -> list:
    """Return list of missing required fields."""
    missing = []
    for field in required:
        if field not in fixture or fixture[field] is None:
            missing.append(field)
    return missing


def validate_redaction_checklist(fixture: dict) -> list:
    """Check that redactionChecklist covers all required categories."""
    required_categories = [
        "credentials",
        "pool workers",
        "serial numbers",
        "MAC addresses",
        "IP addresses",
        "private firmware URLs",
        "customer data",
        "operational addresses",
    ]
    provided = set(fixture.get("redactionChecklist", []))
    missing = [c for c in required_categories if c not in provided]
    return missing


def validate_provenance(fixture: dict) -> list:
    """Validate provenance.origin is a valid source class."""
    errors = []
    provenance = fixture.get("provenance", {})
    origin = provenance.get("origin", "")
    if origin not in ("sanitized-capture", "synthetic"):
        errors.append(f"provenance.origin must be 'sanitized-capture' or 'synthetic', got '{origin}'")
    return errors


REQUIRED_FIXTURE_FIELDS = [
    "schemaVersion", "sourceClass", "firmwareFamily", "name",
    "sourceHash", "redacted", "expectedResult", "eventOrder",
    "dataTypes", "missingVersusFalse", "relativeTiming",
    "vendorCodes", "normalizedResults", "provenance", "redactionChecklist"
]


def validate_fixture(fixture_path: Path) -> list:
    """Validate a single fixture file. Returns list of error strings."""
    errors = []

    # 1. Must be valid JSON
    if not validate_json_parses(fixture_path):
        errors.append("File does not parse as valid JSON")
        return errors

    with open(fixture_path) as f:
        fixture = json.load(f)

    # 2. Check required fields
    missing = validate_required_fields(fixture, REQUIRED_FIXTURE_FIELDS)
    if missing:
        errors.append(f"Missing required fields: {', '.join(missing)}")

    # 3. Validate sourceHash matches actual file hash
    actual_hash = sha256_file(fixture_path)
    expected_hash = fixture.get("sourceHash", "")
    if expected_hash and actual_hash != expected_hash:
        errors.append(
            f"sourceHash mismatch: expected {expected_hash[:16]}..., got {actual_hash[:16]}..."
        )

    # 4. Validate redaction checklist
    red_missing = validate_redaction_checklist(fixture)
    if red_missing:
        errors.append(f"Redaction checklist missing categories: {', '.join(red_missing)}")

    # 5. Validate provenance
    prov_errors = validate_provenance(fixture)
    errors.extend(prov_errors)

    # 6. Validate sourceClass matches provenance
    source_class = fixture.get("sourceClass", "")
    provenance_origin = fixture.get("provenance", {}).get("origin", "")
    if source_class not in ("sanitized-capture", "synthetic"):
        errors.append(f"sourceClass must be 'sanitized-capture' or 'synthetic', got '{source_class}'")
    if source_class == "sanitized-capture" and provenance_origin != "sanitized-capture":
        errors.append("sourceClass is 'sanitized-capture' but provenance.origin is not 'sanitized-capture'")
    if source_class == "synthetic" and provenance_origin != "synthetic":
        errors.append("sourceClass is 'synthetic' but provenance.origin is not 'synthetic'")

    # 7. Validate expectedResult is a valid enum value
    valid_results = ("PASS", "FAIL", "BLOCKED", "SAFETY_ATTENTION_REQUIRED", "COMPLETED", "UNKNOWN")
    if fixture.get("expectedResult") not in valid_results:
        errors.append(f"expectedResult must be one of {valid_results}, got '{fixture.get('expectedResult')}'")

    return errors


def validate_manifest() -> list:
    """Validate the manifest.json file. Returns list of error strings."""
    errors = []

    if not MANIFEST_PATH.exists():
        errors.append("manifest.json does not exist")
        return errors

    with open(MANIFEST_PATH) as f:
        manifest = json.load(f)

    # Check basic structure
    if manifest.get("schemaVersion") != "1.0.0":
        errors.append("manifest.json schemaVersion must be '1.0.0'")

    if manifest.get("sourceClass") not in ("sanitized-capture", "synthetic"):
        errors.append("manifest.json sourceClass must be 'sanitized-capture' or 'synthetic'")

    if "fixtures" not in manifest or not isinstance(manifest["fixtures"], list):
        errors.append("manifest.json must contain a 'fixtures' array")
        return errors

    # Validate each fixture referenced in manifest
    fixture_files = list(FIXTURES_DIR.glob("*.json"))
    manifest_names = set()
    for entry in manifest.get("fixtures", []):
        name = entry.get("name", "")
        manifest_names.add(name)

        # Find the corresponding fixture file
        found = False
        for ff in fixture_files:
            # fixture file name should match (e.g., healthy-pass.json for name "s21/healthy-pass")
            if name in ff.name or ff.stem.replace("/", "-") == name.replace("/", "-"):
                found = True
                # Validate the fixture file
                fi_errors = validate_fixture(ff)
                if fi_errors:
                    errors.extend(fi_errors)

        if not found:
            errors.append(f"Fixture referenced in manifest but no file found: {name}")

    # Check all fixture files are referenced in manifest
    fixture_names = set()
    for ff in fixture_files:
        try:
            with open(ff) as f:
                fixture = json.load(f)
            name = fixture.get("name", "")
            fixture_names.add(name)
        except:
            errors.append(f"Could not read fixture: {ff.name}")
            continue

    for name in fixture_names:
        if name not in manifest_names:
            errors.append(f"Fixture file exists but not referenced in manifest: {name}")

    return errors


def main() -> int:
    """Run all validation checks. Returns exit code (0 = pass, 1 = fail)."""
    all_errors = []

    # Validate manifest
    manifest_errors = validate_manifest()
    all_errors.extend(manifest_errors)

    # Validate all fixture files
    fixture_files = list(FIXTURES_DIR.glob("*.json"))
    for ff in fixture_files:
        # Skip manifest itself
        if ff.name == "manifest.json":
            continue
        fi_errors = validate_fixture(ff)
        all_errors.extend(fi_errors)

    # Report results
    if all_errors:
        print(f"VALIDATION FAILED: {len(all_errors)} error(s) found")
        for err in all_errors:
            print(f"  - {err}")
        return 1
    else:
        print("VALIDATION PASSED: All fixtures and manifest are valid")
        return 0


if __name__ == "__main__":
    sys.exit(main())