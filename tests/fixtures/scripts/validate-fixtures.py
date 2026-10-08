#!/usr/bin/env python3
"""Validate replay fixtures and manifest for the ASIC Testbench."""

import hashlib
from functools import lru_cache
import ipaddress
import json
import math
from decimal import Decimal
import re
import sys
from pathlib import Path
from urllib.parse import parse_qsl, urlsplit

FIXTURES_DIR = Path(__file__).parent.parent.resolve()
MANIFEST_PATH = FIXTURES_DIR / "manifest.json"
SCHEMA_PATH = FIXTURES_DIR / "schema.json"

REQUIRED_FIXTURE_NAMES = frozenset({
    "control/already-paused",
    "control/pause-verification-failure",
    "control/resume-remains-paused",
    "firmware/braiins-restore-failure",
    "firmware/braiins-to-stock-success",
    "firmware/post-reboot-identity-mismatch",
    "firmware/stock-to-vnish-failure",
    "firmware/stock-to-vnish-success",
    "printing/accepted-never-completes",
    "printing/completed",
    "printing/manual-after-failure",
    "reporting/pass-and-fail",
    "reporting/versioned-correction",
    "s21/dead-chip-tolerated",
    "s21/dead-chip",
    "s21/dead-fan-startup",
    "s21/dead-hashboard-startup",
    "s21/failed-asic-chain",
    "s21/healthy-pass",
})


def sha256_file(path: Path) -> str:
    """Compute SHA-256 hex digest of a file."""
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(8192), b""):
            h.update(chunk)
    return h.hexdigest()


def canonical_json_number(value: float) -> str:
    """Encode a finite JSON float without runtime-specific exponent rules."""
    if not math.isfinite(value):
        if math.isnan(value):
            return "NaN"
        return "Infinity" if value > 0 else "-Infinity"
    decimal_value = getattr(
        value,
        "canonical_decimal",
        Decimal(str(value)),
    )
    if decimal_value.is_zero():
        return "0"
    encoded = format(decimal_value, "f")
    if "." in encoded:
        integer_part, fractional_part = encoded.split(".", 1)
        fractional_part = fractional_part.rstrip("0")
        encoded = (
            f"{integer_part}.{fractional_part}"
            if fractional_part
            else integer_part
        )
    return encoded


def canonical_json_key_order(key: str) -> bytes:
    """Return JavaScript-compatible UTF-16 code-unit ordering bytes."""
    return key.encode("utf-16-be")


def canonical_json_encode(value) -> str:
    """Encode JSON with sorted keys and a portable fixed-point number form."""
    if value is None:
        return "null"
    if value is True:
        return "true"
    if value is False:
        return "false"
    if isinstance(value, str):
        return json.dumps(value, ensure_ascii=False)
    if isinstance(value, int):
        return str(value)
    if isinstance(value, float):
        return canonical_json_number(value)
    if isinstance(value, (list, tuple)):
        return "[" + ",".join(canonical_json_encode(item) for item in value) + "]"
    if isinstance(value, dict):
        if not all(isinstance(key, str) for key in value):
            raise TypeError("canonical JSON object keys must be strings")
        return (
            "{"
            + ",".join(
                canonical_json_encode(key) + ":" + canonical_json_encode(child)
                for key, child in sorted(
                    value.items(),
                    key=lambda item: canonical_json_key_order(item[0]),
                )
            )
            + "}"
        )
    raise TypeError(
        f"unsupported canonical JSON value type {type(value).__name__}"
    )


def canonical_source_hash(fixture: dict) -> str:
    """Hash compact sorted JSON with a portable fixed-point number form."""
    body = {k: v for k, v in fixture.items() if k != "sourceHash"}
    encoded = canonical_json_encode(body)
    return hashlib.sha256(encoded.encode("utf-8")).hexdigest()


def canonical_json_hash(value) -> str:
    """Hash an arbitrary JSON value using the corpus canonical encoding."""
    encoded = canonical_json_encode(value)
    return hashlib.sha256(encoded.encode("utf-8")).hexdigest()


def discover_fixture_files() -> list:
    """Recursively find every category fixture, excluding only root metadata."""
    metadata_files = {
        MANIFEST_PATH.resolve(),
        SCHEMA_PATH.resolve(),
    }
    return sorted(
        path
        for path in FIXTURES_DIR.rglob("*.json")
        if path.resolve() not in metadata_files
    )


def reject_nonstandard_json_constant(value: str):
    """Reject NaN and infinities, which are not valid RFC 8259 JSON."""
    raise ValueError(f"non-standard JSON numeric constant {value!r}")


def reject_duplicate_object_members(pairs):
    """Build a JSON object while rejecting ambiguous duplicate members."""
    value = {}
    for key, child in pairs:
        if key in value:
            raise ValueError(f"duplicate JSON object member {key!r}")
        value[key] = child
    return value


class CanonicalJsonFloat(float):
    """Float carrying the exact accepted JSON decimal for canonical hashes."""

    def __new__(cls, value: float, decimal_value: Decimal):
        instance = super().__new__(cls, value)
        instance.canonical_decimal = decimal_value
        return instance


def parse_finite_json_float(value: str) -> float:
    """Decode decimals that survive parsing and retain their exact value."""
    parsed = float(value)
    decimal_value = Decimal(value)
    if not math.isfinite(parsed):
        raise ValueError(f"non-finite JSON number {value!r}")
    if decimal_value != Decimal(str(parsed)):
        raise ValueError(
            f"JSON decimal {value!r} cannot survive exact decimal canonicalization"
        )
    return CanonicalJsonFloat(parsed, decimal_value)


PORTABLE_JSON_INTEGER_MAX = (2 ** 53) - 1
PORTABLE_JSON_INTEGER_MIN = -PORTABLE_JSON_INTEGER_MAX


def parse_portable_json_int(value: str) -> int:
    """Decode only integers that remain exact in browser and PHP consumers."""
    parsed = int(value)
    if not PORTABLE_JSON_INTEGER_MIN <= parsed <= PORTABLE_JSON_INTEGER_MAX:
        raise ValueError(
            f"JSON integer {value!r} is outside the portable exact integer range"
        )
    return parsed


def reject_non_scalar_unicode(value, value_path="$"):
    """Reject decoded strings that retain an unpaired UTF-16 surrogate."""
    if isinstance(value, str):
        if any(0xD800 <= ord(character) <= 0xDFFF for character in value):
            raise ValueError(
                f"non-scalar Unicode surrogate in JSON string at {value_path}"
            )
        return
    if isinstance(value, dict):
        for key, child in value.items():
            reject_non_scalar_unicode(
                key,
                f"{value_path}.<member-name>",
            )
            reject_non_scalar_unicode(
                child,
                f"{value_path}.{key}",
            )
        return
    if isinstance(value, list):
        for index, child in enumerate(value):
            reject_non_scalar_unicode(
                child,
                f"{value_path}[{index}]",
            )


def validate_json_parses(path: Path):
    """Return (decoded JSON value or None, error string or None)."""
    try:
        with open(path) as f:
            decoded = json.load(
                f,
                object_pairs_hook=reject_duplicate_object_members,
                parse_constant=reject_nonstandard_json_constant,
                parse_float=parse_finite_json_float,
                parse_int=parse_portable_json_int,
            )
        reject_non_scalar_unicode(decoded)
        return decoded, None
    except (json.JSONDecodeError, UnicodeDecodeError, ValueError) as exc:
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


DOCUMENTATION_NETWORKS = (
    ipaddress.ip_network("192.0.2.0/24"),
    ipaddress.ip_network("198.51.100.0/24"),
    ipaddress.ip_network("203.0.113.0/24"),
    ipaddress.ip_network("2001:db8::/32"),
)
IPV4_LITERAL_RE = re.compile(
    r"(?<![0-9.])(?:[0-9]{1,3}\.){3}[0-9]{1,3}(?![0-9.])"
)
IPV6_CANDIDATE_RE = re.compile(
    r"(?<![0-9A-Fa-f:])[0-9A-Fa-f:]*:[0-9A-Fa-f:]+"
    r"(?![0-9A-Fa-f:])"
)
MAC_LITERAL_RE = re.compile(
    r"(?<![0-9A-Fa-f])(?:[0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}"
    r"(?![0-9A-Fa-f])"
)
DELIMITER_FREE_MAC_RE = re.compile(r"^[0-9A-Fa-f]{12}$")
URL_LITERAL_RE = re.compile(
    r"[A-Za-z][A-Za-z0-9+.-]*://[^\s\"'<>]+"
)
HOSTNAME_LITERAL_RE = re.compile(
    r"(?i)(?<![A-Z0-9-])"
    r"(?:[A-Z0-9](?:[A-Z0-9-]{0,61}[A-Z0-9])?\.)+"
    r"(?:[A-Z]{2,63}|invalid|example)"
    r"(?![A-Z0-9-])"
)
CREDENTIAL_ASSIGNMENT_RE = re.compile(
    r"(?i)(?:^|[\s{\[(,;])[\"']?"
    r"(?P<key>password|passwd|pass|pwd|pw|account|user(?:name)?|"
    r"worker(?:[_-]?(?:name|suffix))?|"
    r"auth[_-]?used|token|api[_-]?key|private[_-]?key|ssh[_-]?key|"
    r"cookie|set[_-]?cookie|session(?:[_-]?(?:id|key|token))?|"
    r"secret|credential|authorization|bearer)"
    r"[\"']?\s*[:=]\s*(?P<value>[^\s,;]+)"
)
OWNER_ASSIGNMENT_RE = re.compile(
    r"(?i)(?:^|[\s{\[(,;])[\"']?"
    r"(?P<key>(?:corrected[_-]?)?owner)"
    r"[\"']?\s*[:=]\s*(?P<value>[^\s,;]+)"
)
PRIVATE_KEY_BLOCK_RE = re.compile(
    r"(?i)-----BEGIN "
    r"(?:[A-Z0-9][A-Z0-9 ]* )?PRIVATE KEY(?: BLOCK)?-----"
)
EMAIL_LITERAL_RE = re.compile(
    r"(?i)(?<![A-Z0-9._%+-])[A-Z0-9._%+-]+@"
    r"[A-Z0-9.-]+\.[A-Z]{2,}(?![A-Z0-9.-])"
)
PHONE_LITERAL_RE = re.compile(
    r"(?<!\w)(?:\+[1-9]\d{0,2}[\s.-]*)?"
    r"(?:\(\d{2,4}\)|\d{2,4})[\s.-]+"
    r"\d{3,4}[\s.-]+\d{3,4}(?!\w)"
)
SENSITIVE_URL_QUERY_KEYS = {
    "access_token",
    "apikey",
    "api_key",
    "authorization",
    "bearer",
    "password",
    "passwd",
    "pass",
    "private_key",
    "privatekey",
    "cookie",
    "secret",
    "session",
    "session_id",
    "sessionid",
    "session_key",
    "sessionkey",
    "session_token",
    "sessiontoken",
    "set_cookie",
    "setcookie",
    "ssh_key",
    "sshkey",
    "token",
}
SAFE_PLACEHOLDER_MARKERS = (
    "synthetic",
    "redacted",
    "placeholder",
    "example",
    "dummy",
)
SAFE_AUTH_USED_STATUSES = {
    "none",
    "not-used",
    "not_used",
    "disabled",
    "unavailable",
}


def validate_redacted_content(fixture: dict, rel_path: str) -> list:
    """Reject deterministic private-data patterns despite checklist claims."""
    errors = []
    reported = set()

    def report(value_path, category):
        key = (value_path, category)
        if key not in reported:
            reported.add(key)
            errors.append(
                f"{rel_path}: {value_path} contains prohibited unredacted "
                f"{category}"
            )

    def documentation_address(value):
        try:
            address = ipaddress.ip_address(value)
        except ValueError:
            return False
        return any(address in network for network in DOCUMENTATION_NETWORKS)

    def safe_placeholder(value):
        lowered = value.strip().lower()
        explicit_wrappers = {
            wrapped
            for marker in SAFE_PLACEHOLDER_MARKERS
            for wrapped in (f"<{marker}>", f"[{marker}]")
        }
        if lowered in SAFE_PLACEHOLDER_MARKERS or lowered in explicit_wrappers:
            return True
        return any(
            lowered.startswith(f"{marker}{separator}")
            for marker in SAFE_PLACEHOLDER_MARKERS
            for separator in ("-", "_", ":", "/", ".", " ")
        )

    def safe_owner_value(value):
        return (
            safe_placeholder(value)
            or value.strip().lower()
            in {
                "none",
                "unassigned",
                "(unassigned)",
                "not-set",
                "not_set",
                "not set",
            }
        )

    @lru_cache(maxsize=4096)
    def string_categories(value, field_name, is_member_name):
        # Classification depends on content and context, never the diagnostic path.
        # The bounded cache lives only for this fixture validation.
        categories = []
        lowered = value.lower()
        placeholder = safe_placeholder(value)
        normalized_field = re.sub(r"[^a-z0-9]", "", field_name.lower())

        if PRIVATE_KEY_BLOCK_RE.search(value):
            categories.append("private key material")

        for match in IPV4_LITERAL_RE.finditer(value):
            literal = match.group(0)
            try:
                ipaddress.ip_address(literal)
            except ValueError:
                continue
            if not documentation_address(literal):
                categories.append("operational IP address")

        for match in IPV6_CANDIDATE_RE.finditer(value):
            literal = match.group(0)
            if literal.count(":") < 2:
                continue
            try:
                address = ipaddress.ip_address(literal)
            except ValueError:
                continue
            if address.version == 6 and not documentation_address(literal):
                categories.append("operational IPv6 address")

        for url in URL_LITERAL_RE.findall(value):
            try:
                parsed = urlsplit(url)
                hostname = parsed.hostname
            except ValueError:
                categories.append("URL")
                continue
            if parsed.username is not None or parsed.password is not None:
                categories.append("URL credentials")
            try:
                query_items = parse_qsl(
                    parsed.query, keep_blank_values=True, strict_parsing=False
                )
            except ValueError:
                query_items = []
            if any(
                key.lower() in SENSITIVE_URL_QUERY_KEYS
                for key, _ in query_items
            ):
                categories.append("URL credential parameter")
            if hostname:
                if documentation_address(hostname):
                    pass
                else:
                    try:
                        ipaddress.ip_address(hostname)
                    except ValueError:
                        safe_host = (
                            hostname.lower().endswith(".invalid")
                            or hostname.lower().endswith(".example")
                            or hostname.lower() in {
                                "example.com",
                                "example.net",
                                "example.org",
                            }
                        )
                        if not safe_host:
                            categories.append("private or operational URL")
                    else:
                        categories.append("operational IP address")

        if "://" not in lowered and not placeholder:
            for hostname in HOSTNAME_LITERAL_RE.findall(value):
                basename = value.rsplit("/", 1)[-1]
                artifact_filename = (
                    (
                        normalized_field == "ref"
                        or (
                            normalized_field.startswith("raw")
                            and normalized_field.endswith("refs")
                        )
                    )
                    and "/" in value
                    and hostname == basename
                    and basename.rsplit(".", 1)[-1].lower()
                    in {"json", "log", "txt", "csv"}
                )
                if artifact_filename:
                    continue
                safe_host = (
                    hostname.lower().endswith(".invalid")
                    or hostname.lower().endswith(".example")
                    or hostname.lower() in {
                        "example.com",
                        "example.net",
                        "example.org",
                    }
                )
                if not safe_host:
                    categories.append("operational hostname")

        if (
            MAC_LITERAL_RE.search(value)
            or (
                is_member_name
                and DELIMITER_FREE_MAC_RE.fullmatch(value)
            )
        ):
            categories.append("MAC address")
        for assignment in OWNER_ASSIGNMENT_RE.finditer(value):
            assigned_value = assignment.group("value").strip("\"'")
            if not safe_owner_value(assigned_value):
                categories.append("customer owner data")
        for assignment in CREDENTIAL_ASSIGNMENT_RE.finditer(value):
            assigned_value = assignment.group("value").strip("\"'")
            assignment_key = re.sub(
                r"[^a-z0-9]", "", assignment.group("key").lower()
            )
            pass_score = (
                assignment_key == "pass"
                and re.fullmatch(r"\d+/\d+", assigned_value)
            )
            auth_status = (
                assignment_key == "authused"
                and assigned_value.strip().lower()
                in SAFE_AUTH_USED_STATUSES
            )
            if (
                not pass_score
                and not auth_status
                and not safe_placeholder(assigned_value)
            ):
                categories.append("credential")
        email = EMAIL_LITERAL_RE.search(value)
        if email and not email.group(0).lower().endswith(".invalid"):
            categories.append("customer email address")
        if PHONE_LITERAL_RE.search(value) and not placeholder:
            categories.append("customer phone data")

        if (
            normalized_field
            in {"mac", "macaddr", "mackey", "workersuffix"}
            and DELIMITER_FREE_MAC_RE.fullmatch(value)
        ):
            categories.append("MAC address")
        auth_used_status = (
            normalized_field == "authused"
            and lowered.strip() in SAFE_AUTH_USED_STATUSES
        )
        if (
            (
                normalized_field
                in {"pw", "pwd", "pass", "account", "authused", "bearer", "session"}
                or any(
                    token in normalized_field
                    for token in (
                        "password",
                        "passwd",
                        "token",
                        "apikey",
                        "authorization",
                        "secret",
                        "credential",
                        "cookie",
                        "privatekey",
                        "sessionid",
                        "sessionkey",
                        "sshkey",
                    )
                )
            )
            and value
            and not placeholder
            and not auth_used_status
        ):
            categories.append("credential field")
        if (
            (
                normalized_field in {"user", "worker"}
                or any(
                    token in normalized_field
                    for token in (
                        "workername",
                        "workersuffix",
                        "poolworker",
                        "username",
                    )
                )
            )
            and value
            and not placeholder
        ):
            categories.append("pool worker or username")
        if (
            (
                normalized_field
                in {
                    "serial",
                    "serialno",
                    "serialnum",
                    "mac",
                    "macaddr",
                    "mackey",
                }
                or any(
                    token in normalized_field
                    for token in ("serialnumber", "macaddress")
                )
            )
            and value
            and not placeholder
        ):
            categories.append("device identifier")
        owner_field = (
            normalized_field == "owner"
            or (
                normalized_field.endswith("owner")
                and normalized_field != "leaseowner"
            )
        )
        if owner_field and value and not safe_owner_value(value):
            categories.append("customer data")
        if (
            any(
                token in normalized_field
                for token in ("customer", "emailaddress", "phone")
            )
            and value
            and not placeholder
        ):
            categories.append("customer data")
        if (
            any(
                token in normalized_field
                for token in ("address", "host", "endpoint", "pool", "url")
            )
            and value
            and not placeholder
            and not documentation_address(value)
            and "://" not in lowered
        ):
            categories.append("operational address")
        return tuple(categories)

    def inspect_string(value, value_path, field_name):
        for category in string_categories(
            value, field_name, value_path.endswith(".<member-name>")
        ):
            report(value_path, category)

    def sensitive_non_string_category(field_name, value):
        normalized = re.sub(r"[^a-z0-9]", "", field_name.lower())
        if normalized == "pass" and isinstance(value, bool):
            return None
        if (
            normalized
            in {"pw", "pwd", "pass", "account", "authused", "bearer", "session"}
            or any(
                token in normalized
                for token in (
                    "password",
                    "passwd",
                    "token",
                    "apikey",
                    "authorization",
                    "secret",
                    "credential",
                    "cookie",
                    "privatekey",
                    "sessionid",
                    "sessionkey",
                    "sshkey",
                )
            )
        ):
            return "credential field"
        if (
            normalized in {"user", "worker"}
            or any(
                token in normalized
                for token in (
                    "workername",
                    "workersuffix",
                    "poolworker",
                    "username",
                )
            )
        ):
            return "pool worker or username"
        if (
            normalized
            in {
                "serial",
                "serialno",
                "serialnum",
                "mac",
                "macaddr",
                "mackey",
            }
            or any(
                token in normalized
                for token in ("serialnumber", "macaddress")
            )
        ):
            return "device identifier"
        owner_field = (
            normalized == "owner"
            or (
                normalized.endswith("owner")
                and normalized != "leaseowner"
            )
        )
        if (
            owner_field
            or any(
                token in normalized
                for token in ("customer", "emailaddress", "phone")
            )
        ):
            return "customer data"
        return None

    def walk(value, value_path="$", field_name=""):
        if isinstance(value, dict):
            for key, child in value.items():
                inspect_string(
                    key,
                    f"{value_path}.<member-name>",
                    "",
                )
                if value_path == "$" and key in {
                    "dataTypes",
                    "redactionChecklist",
                    "sourceHash",
                }:
                    continue
                if (
                    key == "captureHash"
                    and value_path == "$.provenance"
                ):
                    continue
                child_path = f"{value_path}.{key}"
                if not isinstance(child, str):
                    category = sensitive_non_string_category(key, child)
                    if category:
                        report(child_path, category)
                walk(child, child_path, key)
        elif isinstance(value, list):
            for index, child in enumerate(value):
                walk(child, f"{value_path}[{index}]", field_name)
        elif isinstance(value, str):
            inspect_string(value, value_path, field_name)

    walk(fixture)
    return errors


VALID_RESULTS = (
    "PASS", "FAIL", "BLOCKED", "ABORTED", "CONTAMINATED",
    "SAFETY_ATTENTION_REQUIRED", "COMPLETED", "FAILED", "UNKNOWN",
    "MANUALLY_PRINTED",
)
VALID_SOURCE_CLASSES = ("sanitized-capture", "synthetic")
EXPECTED_PASS_BY_RESULT = {
    "PASS": True,
    "FAIL": False,
    "BLOCKED": False,
    "ABORTED": False,
    "CONTAMINATED": False,
    "SAFETY_ATTENTION_REQUIRED": False,
    "COMPLETED": True,
    "FAILED": False,
    "UNKNOWN": False,
    "MANUALLY_PRINTED": False,
}

# Relative replay timestamps: +<non-negative integer>s
RELATIVE_TIMESTAMP_RE = re.compile(r"\+(\d+)s")
SHA256_RE = re.compile(r"[0-9a-f]{64}")
RAW_REFERENCE_KEY_RE = re.compile(r"raw[A-Z][A-Za-z0-9]*Refs")


def parse_numeric_measurement(value, suffix):
    """Return a finite numeric measurement, or None for malformed evidence."""
    if not isinstance(value, str) or not value.endswith(suffix):
        return None
    try:
        parsed = float(value[:-len(suffix)])
    except ValueError:
        return None
    return parsed if math.isfinite(parsed) else None


def json_type_matches(value, declared_type: str) -> bool:
    """Match a decoded JSON value to one of the corpus type names."""
    if declared_type == "null":
        return value is None
    if declared_type == "boolean":
        return isinstance(value, bool)
    if declared_type == "integer":
        return isinstance(value, int) and not isinstance(value, bool)
    if declared_type == "number":
        return isinstance(value, (int, float)) and not isinstance(value, bool)
    if declared_type == "string":
        return isinstance(value, str)
    if declared_type == "array":
        return isinstance(value, list)
    if declared_type == "object":
        return isinstance(value, dict)
    return False


def validate_schema_value(value, schema: dict, path: str) -> list:
    """Validate the JSON Schema subset used by manifest.json.

    Keeping this small validator in-tree avoids a network-installed dependency
    while still enforcing required fields, JSON types, enums, patterns,
    arrays, objects, and additional-property rules in ordinary offline CI.
    """
    errors = []
    declared_type = schema.get("type")
    if declared_type and not json_type_matches(value, declared_type):
        return [
            f"{path}: schema type must be {declared_type}, "
            f"got {type(value).__name__}"
        ]

    if "enum" in schema and value not in schema["enum"]:
        errors.append(f"{path}: value {value!r} is not in {schema['enum']!r}")

    if isinstance(value, str):
        pattern = schema.get("pattern")
        if pattern and not re.fullmatch(pattern, value):
            errors.append(f"{path}: value does not match required pattern {pattern!r}")
        if schema.get("format") == "sha256" and not SHA256_RE.fullmatch(value):
            errors.append(f"{path}: value must be a lowercase 64-character SHA-256")

    if isinstance(value, list):
        if len(value) < schema.get("minItems", 0):
            errors.append(f"{path}: array must contain at least {schema['minItems']} item(s)")
        item_schema = schema.get("items")
        if isinstance(item_schema, dict):
            for index, item in enumerate(value):
                errors.extend(validate_schema_value(item, item_schema, f"{path}[{index}]"))

    if isinstance(value, dict):
        required = schema.get("required", [])
        for key in required:
            if key not in value:
                errors.append(f"{path}: missing required field '{key}'")

        properties = schema.get("properties", {})
        for key, child in value.items():
            if key in properties:
                errors.extend(
                    validate_schema_value(child, properties[key], f"{path}.{key}")
                )
                continue
            additional = schema.get("additionalProperties", True)
            if additional is False:
                errors.append(f"{path}: unexpected field '{key}'")
            elif isinstance(additional, dict):
                errors.extend(validate_schema_value(child, additional, f"{path}.{key}"))

    return errors


def load_fixture_schema():
    """Load the fixture contract from the checked-in corpus schema."""
    schema, parse_error = validate_json_parses(SCHEMA_PATH)
    if parse_error or not isinstance(schema, dict):
        return None
    return schema.get("$defs", {}).get("fixture")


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
    duplicate_names = sorted(
        name for name in set(names) if names.count(name) > 1
    )
    if duplicate_names:
        errors.append(
            f"{rel_path}: replayInputs.events contains duplicate singleton "
            f"event names: {', '.join(duplicate_names)}"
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
        source = payload.get("source")
        if not isinstance(source, str) or not source:
            errors.append(
                f"{rel_path}: event '{name}' payload evidence 'source' "
                f"must be a non-empty string, got {source!r}"
            )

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

    # Nested telemetry samples use the same fixture-relative clock. They must
    # be ordered and remain inside the interval bounded by the preceding event
    # (sampling start) and the enclosing collection event.
    for index, event in enumerate(events):
        payload = event.get("payload") or {}
        samples = payload.get("samples")
        if not isinstance(samples, list):
            continue
        sample_stamps = []
        for sample_index, sample in enumerate(samples):
            sample_time = sample.get("t") if isinstance(sample, dict) else None
            match = RELATIVE_TIMESTAMP_RE.fullmatch(sample_time or "")
            if not match:
                errors.append(
                    f"{rel_path}: event '{event.get('event')}' sample "
                    f"{sample_index} timestamp must be relative (+s), got {sample_time!r}"
                )
                continue
            sample_stamps.append(int(match.group(1)))
        if sample_stamps != sorted(sample_stamps):
            errors.append(
                f"{rel_path}: event '{event.get('event')}' nested sample timestamps "
                f"are not monotonic: {sample_stamps}"
            )
        enclosing_match = RELATIVE_TIMESTAMP_RE.fullmatch(payload.get("timestamp") or "")
        previous_match = None
        if index > 0:
            previous_payload = events[index - 1].get("payload") or {}
            previous_match = RELATIVE_TIMESTAMP_RE.fullmatch(
                previous_payload.get("timestamp") or ""
            )
        if sample_stamps and enclosing_match and previous_match:
            lower_bound = int(previous_match.group(1))
            upper_bound = int(enclosing_match.group(1))
            if sample_stamps[0] < lower_bound or sample_stamps[-1] > upper_bound:
                errors.append(
                    f"{rel_path}: event '{event.get('event')}' nested samples must "
                    f"stay within +{lower_bound}s..+{upper_bound}s, got "
                    f"+{sample_stamps[0]}s..+{sample_stamps[-1]}s"
                )

    # Raw evidence references must resolve to uniquely named, canonical-hashed
    # artifacts embedded alongside the replay events. This preserves the
    # parser boundary instead of treating normalized facts as raw input.
    raw_artifacts = inputs.get("rawArtifacts", [])
    if not isinstance(raw_artifacts, list):
        errors.append(f"{rel_path}: replayInputs.rawArtifacts must be an array")
        raw_artifacts = []
    raw_by_ref = {}
    for index, record in enumerate(raw_artifacts):
        if not isinstance(record, dict):
            errors.append(f"{rel_path}: raw artifact {index} must be an object")
            continue
        ref = record.get("ref")
        if not isinstance(ref, str) or not ref:
            errors.append(f"{rel_path}: raw artifact {index} has invalid ref {ref!r}")
            continue
        if ref in raw_by_ref:
            errors.append(f"{rel_path}: duplicate raw artifact ref {ref!r}")
        raw_by_ref[ref] = record
        if "payload" not in record:
            errors.append(f"{rel_path}: raw artifact {ref!r} has no payload")
            continue
        payload = record["payload"]
        expected_hash = canonical_json_hash(payload)
        if record.get("sha256") != expected_hash:
            errors.append(
                f"{rel_path}: raw artifact {ref!r} sha256 mismatch: "
                f"expected {expected_hash}"
            )

    referenced_raw = []

    def collect_raw_refs(value, value_path):
        if isinstance(value, dict):
            for key, child in value.items():
                child_path = f"{value_path}.{key}"
                if RAW_REFERENCE_KEY_RE.fullmatch(key):
                    if not isinstance(child, list) or not all(
                        isinstance(ref, str) and ref for ref in child
                    ):
                        errors.append(
                            f"{rel_path}: {child_path} must contain non-empty strings"
                        )
                    else:
                        referenced_raw.extend(child)
                collect_raw_refs(child, child_path)
        elif isinstance(value, list):
            for index, child in enumerate(value):
                collect_raw_refs(child, f"{value_path}[{index}]")

    for event in events:
        payload = event.get("payload") or {}
        references_before = len(referenced_raw)
        collect_raw_refs(payload, f"event '{event.get('event')}' payload")
        event_name = event.get("event")
        event_refs = referenced_raw[references_before:]
        if (
            event_refs
            and payload.get("parserVersion") != PINNED_PARSER_VERSION
        ):
            errors.append(
                f"{rel_path}: raw-backed event {event_name!r} must pin "
                f"{PINNED_PARSER_VERSION!r}"
            )
        if event_refs:
            allowed_versions = RAW_ADAPTER_VERSIONS_BY_EVENT.get(event_name)
            if allowed_versions is None:
                errors.append(
                    f"{rel_path}: raw-backed event {event_name!r} has no "
                    "pinned raw adapter contract"
                )
                continue
            for ref in event_refs:
                artifact_record = raw_by_ref.get(ref)
                artifact_payload = (
                    artifact_record.get("payload")
                    if isinstance(artifact_record, dict)
                    else None
                )
                adapter_version = (
                    artifact_payload.get(
                        "apiVersion", artifact_payload.get("format")
                    )
                    if isinstance(artifact_payload, dict)
                    else None
                )
                if adapter_version not in allowed_versions:
                    errors.append(
                        f"{rel_path}: raw artifact {ref!r} for event "
                        f"{event_name!r} must use adapter version from "
                        f"{sorted(allowed_versions)!r}, got "
                        f"{adapter_version!r}"
                    )
    for ref in referenced_raw:
        if ref not in raw_by_ref:
            errors.append(f"{rel_path}: raw artifact reference {ref!r} does not resolve")
    unreferenced = sorted(set(raw_by_ref) - set(referenced_raw))
    if unreferenced:
        errors.append(
            f"{rel_path}: unreferenced raw artifacts: {', '.join(unreferenced)}"
        )

    # Cross-check every payload key and validate every declared value,
    # including keys nested in samples, boards, identity records, and report
    # objects. ``source`` and ``timestamp`` are replay-envelope metadata with
    # dedicated checks above; every other field must have a dataTypes entry.
    data_types = fixture.get("dataTypes") or {}
    for event in events:
        payload = event.get("payload") or {}
        def validate_declared_values(value, value_path, payload_root=False):
            if isinstance(value, dict):
                for key, child in value.items():
                    child_path = f"{value_path}.{key}"
                    if payload_root and key in ("source", "timestamp"):
                        continue
                    declared = data_types.get(key)
                    if declared is None:
                        errors.append(
                            f"{rel_path}: {child_path} is absent from dataTypes"
                        )
                    elif not json_type_matches(child, declared):
                        errors.append(
                            f"{rel_path}: {child_path} declares {declared} "
                            f"but contains {type(child).__name__}"
                        )
                    validate_declared_values(child, child_path)
            elif isinstance(value, list):
                for index, child in enumerate(value):
                    validate_declared_values(child, f"{value_path}[{index}]")

        validate_declared_values(
            payload, f"event '{event.get('event')}' payload", payload_root=True
        )
    return errors


PINNED_PARSER_VERSION = "parser-synthetic-1.0.0"
PINNED_HASHCORE_TOOL_VERSION = "hashcore-synthetic-2.1"
PINNED_HASHCORE_BUILD_NAME = "vnish-synthetic target (declared, synthetic)"
PINNED_BRAIINS_TOOL_VERSION = "toolbox-synthetic-1.0"
APPROVED_HASHCORE_ARTIFACT_HASHES = {
    "sha256:000000000000000000000000000000000000000000000000000000000000abc0",
}
PINNED_HEALTHY_PROFILE_RULES = {
    "profile-synthetic-1": {
        "allowedRejectedShares": 0,
        "maximumAllowedTemperatureC": 75,
        "maximumHashrateVariabilityPercent": 5,
        "maximumPowerWatts": 3600,
        "maximumSampleHashrateThs": 205,
        "minimumAverageHashrateThs": 190,
        "minimumFanRpm": 3800,
        "minimumPowerWatts": 3300,
        "minimumSampleHashrateThs": 188,
        "minimumTemperatureC": 40,
        "requiredBoardCount": 3,
        "requiredChipCount": 324,
        "requiredContinuousHealthyMinutes": 30,
        "requiredMinutesWithinHashrateThreshold": 30,
        "requiredMinutesWithinRequiredThresholds": 30,
    },
}
RAW_ADAPTER_VERSIONS_BY_EVENT = {
    "automated-failure-timeout": {"synthetic-print-server-v1"},
    "board-detection": {"synthetic-vnish-status-v1"},
    "bounded-timeout": {"synthetic-print-server-v1"},
    "chain-detection": {"synthetic-vnish-startup-v1"},
    "chain-failure-detected": {"synthetic-vnish-startup-v1"},
    "chip-count-readback": {"synthetic-vnish-status-v1"},
    "command-plan-executed": {"synthetic-hashcore-runner-v1"},
    "completion-polled": {"synthetic-print-server-v1"},
    "execution-preflight-exact-target": {"synthetic-identity-readback-v1"},
    "exit-state-recorded": {"synthetic-hashcore-runner-v1"},
    "fail-report-rendered": {
        "synthetic-vnish-log-v1",
        "synthetic-vnish-report-evidence-v1",
    },
    "fail-run-frozen": {
        "synthetic-vnish-log-v1",
        "synthetic-vnish-report-evidence-v1",
    },
    "failure-output": {
        "synthetic-braiins-toolbox-v1",
        "synthetic-hashcore-runner-v1",
    },
    "final-pause": {
        "synthetic-control-adapter-v1",
        "synthetic-vnish-control-v1",
    },
    "final-pause-preflight": {"synthetic-identity-readback-v1"},
    "firmware-readback": {"synthetic-vnish-firmware-v1"},
    "identity-conflict": {"synthetic-identity-readback-v1"},
    "identity-match": {"synthetic-identity-readback-v1"},
    "identity-verified": {"synthetic-identity-readback-v1"},
    "job-accepted": {"synthetic-print-server-v1"},
    "loss-of-reachability": {"synthetic-control-adapter-v1"},
    "mining-evidence": {"synthetic-control-adapter-v1"},
    "mining-samples": {"synthetic-vnish-status-v1"},
    "missing-board-identified": {"synthetic-vnish-status-v1"},
    "new-immutable-report-generated": {"synthetic-report-renderer-v1"},
    "no-rise-in-hashrate": {"synthetic-control-adapter-v1"},
    "no-rise-in-power": {"synthetic-control-adapter-v1"},
    "non-zero-hashrate": {"synthetic-control-adapter-v1"},
    "non-zero-power": {"synthetic-control-adapter-v1"},
    "original-linked-superseded": {"synthetic-report-renderer-v1"},
    "original-report-generated": {"synthetic-report-renderer-v1"},
    "output-recorded": {"synthetic-braiins-toolbox-v1"},
    "pass-report-rendered": {"synthetic-vnish-report-evidence-v1"},
    "pause-acknowledged": {"synthetic-control-adapter-v1"},
    "pause-command": {"synthetic-control-adapter-v1"},
    "paused-state-readback": {"synthetic-control-adapter-v1"},
    "pool-applied": {"synthetic-vnish-pool-config-v1"},
    "pool-preflight": {"synthetic-identity-readback-v1"},
    "pool-readback-verified": {"synthetic-vnish-pool-config-v1"},
    "post-identity-evidence": {"synthetic-identity-readback-v1"},
    "post-pause-readback": {"synthetic-control-adapter-v1"},
    "post-operation-firmware-readback": {
        "synthetic-braiins-firmware-readback-v1",
    },
    "pre-identity-evidence": {"synthetic-identity-readback-v1"},
    "preflight-exact-target": {"synthetic-identity-readback-v1"},
    "print-job-submitted": {"synthetic-print-server-v1"},
    "print-job-submitted-automated": {"synthetic-print-server-v1"},
    "processing": {"synthetic-print-server-v1"},
    "processing-poll": {"synthetic-print-server-v1"},
    "rediscovery": {
        "synthetic-discovery-v1",
        "synthetic-identity-readback-v1",
    },
    "repeated-pause-readback": {"synthetic-control-adapter-v1"},
    "report-evidence": {
        "synthetic-vnish-startup-v1",
        "synthetic-vnish-status-v1",
    },
    "resume": {"synthetic-vnish-control-v1"},
    "resume-acknowledged": {"synthetic-control-adapter-v1"},
    "resume-command": {"synthetic-control-adapter-v1"},
    "resume-command-sent": {"synthetic-control-adapter-v1"},
    "resume-preflight": {"synthetic-identity-readback-v1"},
    "resume-readback-verified": {"synthetic-vnish-status-v1"},
    "resume-success": {"synthetic-control-adapter-v1"},
    "settings-applied": {"synthetic-vnish-settings-v1"},
    "settings-preflight": {"synthetic-identity-readback-v1"},
    "settings-readback-verified": {"synthetic-vnish-settings-v1"},
    "stabilization-completed": {"synthetic-vnish-report-evidence-v1"},
    "stabilization-samples": {"synthetic-vnish-status-v1"},
    "stock-firmware-readback": {"synthetic-stock-firmware-v1"},
    "stopped-state-verified": {"synthetic-miner-status-v1"},
    "target-firmware-readback": {"synthetic-vnish-firmware-v1"},
    "timed-test-completed": {"synthetic-profile-v1"},
    "tool-executed": {"synthetic-braiins-toolbox-v1"},
    "vendor-code-1005": {"synthetic-vnish-startup-v1"},
    "vendor-message": {"synthetic-vnish-startup-v1"},
}


def validate_preflight_raw_evidence(fixture: dict, rel_path: str) -> list:
    """Every exact-target preflight must parse one canonical identity response."""
    errors = []
    inputs = fixture.get("replayInputs", {})
    events = inputs.get("events") or []
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    for event in events:
        name = event.get("event") or ""
        if "preflight" not in name:
            continue
        payload = event.get("payload") or {}
        refs = payload.get("rawObservationRefs")
        if not isinstance(refs, list) or len(refs) != 1:
            errors.append(
                f"{rel_path}: preflight '{name}' must reference exactly one "
                "raw identity observation"
            )
        else:
            raw = raw_by_ref.get(refs[0])
            if not isinstance(raw, dict):
                errors.append(
                    f"{rel_path}: preflight '{name}' raw identity artifact "
                    "does not resolve to an object"
                )
            else:
                comparisons = (
                    ("identity", "observedIdentity"),
                    ("expectedIdentityManifest", "expectedIdentityManifest"),
                    ("matchingFields", "matchingFields"),
                    ("targetCount", "targetCount"),
                    ("observedAt", "timestamp"),
                )
                comparisons_match = all(
                    raw.get(raw_field) == payload.get(normalized_field)
                    for raw_field, normalized_field in comparisons
                )
                for raw_field, normalized_field in comparisons:
                    if raw.get(raw_field) != payload.get(normalized_field):
                        errors.append(
                            f"{rel_path}: preflight '{name}' raw {raw_field} "
                            f"does not match normalized {normalized_field}"
                        )
                derived_pass = (
                    comparisons_match
                    and raw.get("targetCount") == 1
                    and isinstance(raw.get("identity"), dict)
                    and raw.get("identity")
                    == raw.get("expectedIdentityManifest")
                    and isinstance(raw.get("matchingFields"), list)
                    and bool(raw.get("matchingFields"))
                )
                if payload.get("passed") is not derived_pass:
                    errors.append(
                        f"{rel_path}: preflight '{name}' passed must derive "
                        "from the raw single exact-target comparison"
                    )
        if payload.get("parserVersion") != PINNED_PARSER_VERSION:
            errors.append(
                f"{rel_path}: preflight '{name}' must pin "
                f"{PINNED_PARSER_VERSION!r}"
            )
    return errors


def validate_stopped_state_raw_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Require final paused-state claims to match fresh canonical raw status."""
    errors = []
    inputs = fixture.get("replayInputs", {})
    events = inputs.get("events") or []
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    required_stopped_state = {
        "isPaused": True,
        "hashrate": "0 TH/s",
        "power": "0 W",
        "freshEvidence": True,
        "verified": True,
        "safetyAttentionRequired": False,
    }
    normalized = fixture.get("normalizedResults") or {}
    event_payloads = {
        event.get("event"): event.get("payload") or {}
        for event in events
        if isinstance(event, dict)
    }
    event_names = {
        event.get("event") or ""
        for event in events
        if isinstance(event, dict)
    }
    safety_propagation_markers = {
        "resume-blocked",
        "failure-output",
        "startup-telemetry",
    }
    propagate_safety = bool(
        safety_propagation_markers.intersection(event_names)
        or {"finalPauseVerified", "safetyAttentionRequired"}.intersection(
            normalized
        )
    )
    for event_index, event in enumerate(events):
        if (event.get("event") or "") != "stopped-state-verified":
            continue
        payload = event.get("payload") or {}
        refs = payload.get("rawObservationRefs")
        raw = (
            raw_by_ref.get(refs[0])
            if isinstance(refs, list) and len(refs) == 1
            else None
        )
        status = raw.get("minerStatus") if isinstance(raw, dict) else None
        if not isinstance(status, dict):
            errors.append(
                f"{rel_path}: stopped-state-verified must resolve one raw "
                "minerStatus object"
            )
            continue
        for field in (
            "observedIdentity",
            "isPaused",
            "hashrate",
            "power",
            "temperature",
            "freshEvidence",
            "verified",
            "safetyAttentionRequired",
        ):
            if status.get(field) != payload.get(field):
                errors.append(
                    f"{rel_path}: stopped-state-verified raw minerStatus.{field} "
                    f"does not match normalized {field}"
                )
        for field, expected in required_stopped_state.items():
            if payload.get(field) != expected:
                errors.append(
                    f"{rel_path}: stopped-state-verified {field} must equal "
                    f"{expected!r}"
                )
        completion = event_payloads.get("timed-test-completed")
        if completion is not None:
            historical_fields = (
                "averageHashrate",
                "averagePower",
                "finalHashrate",
                "finalPower",
                "finalTemperature",
                "maximumTemperature",
                "shareCount",
            )
            for field in historical_fields:
                completion_value = completion.get(field)
                if (
                    payload.get(field) != completion_value
                    or (
                        field in normalized
                        and normalized.get(field) != completion_value
                    )
                ):
                    errors.append(
                        f"{rel_path}: stopped-state historical summary {field} "
                        "must match timed-test-completed and normalized "
                        "evaluation"
                    )
            evaluation_rules = completion.get("evaluationRules") or {}
            hardware_fields = (
                ("boardCount", "requiredBoardCount"),
                ("chipCount", "requiredChipCount"),
            )
            for field, rule_field in hardware_fields:
                if payload.get(field) != evaluation_rules.get(rule_field):
                    errors.append(
                        f"{rel_path}: stopped-state hardware summary {field} "
                        f"must match timed-test-completed {rule_field}"
                    )
            firmware_readback = event_payloads.get("firmware-readback") or {}
            firmware_version = firmware_readback.get(
                "observedFirmwareVersion"
            )
            if (
                payload.get("firmwareVersion") != firmware_version
                or fixture.get("firmwareVersion") != firmware_version
            ):
                errors.append(
                    f"{rel_path}: stopped-state firmware summary must match "
                    "the validated firmware readback"
                )
            derived_terminal_status = (
                "miner stopped after pause"
                if (
                    status.get("isPaused") is True
                    and status.get("hashrate") == "0 TH/s"
                    and status.get("power") == "0 W"
                    and status.get("verified") is True
                )
                else "miner stop not verified after pause"
            )
            if normalized.get("status") != derived_terminal_status:
                errors.append(
                    f"{rel_path}: normalized terminal status must derive "
                    "from raw-backed stopped-state evidence"
                )
            pool_readback = event_payloads.get("pool-readback-verified") or {}
            observed_pools = pool_readback.get("observedPools")
            if not isinstance(observed_pools, list) or len(observed_pools) != 1:
                errors.append(
                    f"{rel_path}: stopped-state pool summary requires one "
                    "validated observed pool"
                )
            else:
                observed_pool = observed_pools[0]
                for field in ("poolUrl", "workerName"):
                    if (
                        not isinstance(observed_pool, dict)
                        or payload.get(field) != observed_pool.get(field)
                    ):
                        errors.append(
                            f"{rel_path}: stopped-state pool summary {field} "
                            "must match the validated pool readback"
                        )
        frozen_report = event_payloads.get("samples-collected")
        if completion is None and frozen_report is not None:
            for field in ("boardCount", "chipCount", "shareCount"):
                if payload.get(field) != frozen_report.get(field):
                    errors.append(
                        f"{rel_path}: stopped-state reporting summary {field} "
                        "must match raw-derived samples-collected evidence"
                    )
        if "stoppedStateVerified" in (fixture.get("dataTypes") or {}):
            derived_stopped_state = (
                status.get("observedIdentity")
                == payload.get("observedIdentity")
                and all(
                    status.get(field) == expected
                    and payload.get(field) == expected
                    for field, expected in required_stopped_state.items()
                )
            )
            if (
                payload.get("stoppedStateVerified")
                is not derived_stopped_state
            ):
                errors.append(
                    f"{rel_path}: stopped-state-verified "
                    "stoppedStateVerified must match raw-backed safety "
                    "predicates"
                )
        if propagate_safety and (
            normalized.get("finalPauseVerified") is not True
            or normalized.get("safetyAttentionRequired") is not False
        ):
            errors.append(
                f"{rel_path}: verified stopped state must normalize to "
                "finalPauseVerified true and safetyAttentionRequired false"
            )
        raw_time = raw.get("observedAt")
        if raw_time != payload.get("timestamp"):
            errors.append(
                f"{rel_path}: stopped-state raw observedAt does not match "
                "the normalized readback"
            )
        pause_events = [
            candidate.get("payload") or {}
            for candidate in events[:event_index]
            if (candidate.get("event") or "") in {"final-pause", "pause-command"}
        ]
        pause = pause_events[-1] if pause_events else {}
        pause_match = RELATIVE_TIMESTAMP_RE.fullmatch(
            pause.get("timestamp") or ""
        )
        stopped_match = RELATIVE_TIMESTAMP_RE.fullmatch(
            raw_time if isinstance(raw_time, str) else ""
        )
        if not pause_match or not stopped_match:
            errors.append(
                f"{rel_path}: stopped-state freshness requires raw and pause times"
            )
        else:
            age = int(stopped_match.group(1)) - int(pause_match.group(1))
            if not 0 <= age <= 30:
                errors.append(
                    f"{rel_path}: stopped-state raw evidence must be observed "
                    "within 30 seconds after the pause command"
                )
    for pause_index, event in enumerate(events):
        if (event.get("event") or "") != "final-pause":
            continue
        pause = event.get("payload") or {}
        verification = next(
            (
                candidate.get("payload") or {}
                for candidate in events[pause_index + 1:]
                if (candidate.get("event") or "") == "stopped-state-verified"
            ),
            None,
        )
        command_refs = pause.get("rawCommandRefs")
        command_raw = (
            raw_by_ref.get(command_refs[0])
            if isinstance(command_refs, list) and len(command_refs) == 1
            else None
        )
        raw_command = (
            command_raw.get("command")
            if isinstance(command_raw, dict)
            else None
        )
        raw_acknowledged = (
            command_raw.get("acknowledged")
            if isinstance(command_raw, dict)
            else None
        )
        if isinstance(command_raw, dict):
            request = command_raw.get("request")
            response = command_raw.get("response")
            if isinstance(request, dict):
                raw_command = request.get("command")
            if isinstance(response, dict):
                raw_acknowledged = response.get("acknowledged")
            responses = command_raw.get("responses")
            if isinstance(responses, list):
                final_response = next(
                    (
                        item.get("body") or {}
                        for item in responses
                        if isinstance(item, dict)
                        and item.get("event") == "final-pause"
                    ),
                    {},
                )
                raw_command = final_response.get("command")
                raw_acknowledged = final_response.get("accepted")
        acknowledgement_valid = (
            raw_command == "pause" and raw_acknowledged is True
        )
        if (
            pause.get("pauseCommanded") is not True
            or pause.get("pauseAcknowledged") is not True
            or not acknowledgement_valid
        ):
            errors.append(
                f"{rel_path}: final-pause command acknowledgement must "
                "match an explicit accepted raw pause response"
            )
        if (
            isinstance(command_raw, dict)
            and "observedAt" in command_raw
            and command_raw.get("observedAt") != pause.get("timestamp")
        ):
            errors.append(
                f"{rel_path}: final-pause raw command time does not match "
                "the normalized event"
            )
        if verification is None:
            errors.append(
                f"{rel_path}: final-pause must be followed by fresh "
                "stopped-state-verified identity, hashrate, and power evidence"
            )
            continue
        if (
            verification.get("observedIdentity")
            != pause.get("expectedIdentityManifest")
        ):
            errors.append(
                f"{rel_path}: final-pause stopped-state identity must match "
                "the paused target"
            )
        if {"resume-success", "resume-blocked"}.intersection(event_names):
            miner_ids = {
                (candidate.get("payload") or {}).get("minerLeaseId")
                for candidate in events[:pause_index]
                if re.fullmatch(
                    r"(?:(.*)-)?miner-lease-acquired",
                    candidate.get("event") or "",
                )
            }
            slot_ids = {
                (candidate.get("payload") or {}).get("slotLeaseId")
                for candidate in events[:pause_index]
                if re.fullmatch(
                    r"(?:(.*)-)?slot-lease-acquired",
                    candidate.get("event") or "",
                )
            }
            if (
                verification.get("minerLeaseId")
                != pause.get("minerLeaseId")
                or verification.get("slotLeaseId")
                != pause.get("slotLeaseId")
                or pause.get("minerLeaseId") not in miner_ids
                or pause.get("slotLeaseId") not in slot_ids
            ):
                errors.append(
                    f"{rel_path}: control stopped-state lease IDs must match "
                    "the final-pause mutation and acquired leases"
                )
    return errors


def validate_vendor_fault_raw_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Known vendor fault artifacts must reproduce normalized parser events."""
    errors = []
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    startup_markers = {
        "startup-telemetry",
        "immediate-fail",
        "report-evidence",
    }
    mode_markers = {
        "fan": {"vendor-message"},
        "board": {"board-detection", "missing-board-identified"},
        "chain": {
            "chain-detection",
            "chain-failure-detected",
            "vendor-code-1005",
        },
    }
    detected_modes = {
        mode
        for mode, markers in mode_markers.items()
        if markers.intersection(events)
    }
    if startup_markers.intersection(events):
        for raw in raw_by_ref.values():
            status = raw.get("minerStatus") if isinstance(raw, dict) else None
            if not isinstance(status, dict):
                continue
            fans = status.get("fans")
            boards = status.get("boards")
            chains = status.get("chains")
            if isinstance(fans, list) and any(
                isinstance(fan, dict)
                and fan.get("required") is True
                and fan.get("rpm") == 0
                and fan.get("status") == "missing"
                for fan in fans
            ):
                detected_modes.add("fan")
            if isinstance(boards, list) and any(
                isinstance(board, dict)
                and board.get("active") is False
                for board in boards
            ):
                detected_modes.add("board")
            if isinstance(chains, list) and any(
                isinstance(chain, dict)
                and chain.get("status") == "failed"
                and chain.get("asicCount") == 0
                for chain in chains
            ):
                detected_modes.add("chain")
    if not detected_modes:
        return []
    if len(detected_modes) != 1:
        return [
            f"{rel_path}: startup hardware-fault workflow mode is ambiguous"
        ]
    mode = next(iter(detected_modes))
    required_events_by_mode = {
        "fan": {
            "startup-telemetry",
            "vendor-message",
            "immediate-fail",
            "report-evidence",
        },
        "board": {
            "startup-telemetry",
            "board-detection",
            "missing-board-identified",
            "immediate-fail",
            "report-evidence",
        },
        "chain": {
            "startup-telemetry",
            "chain-detection",
            "chain-failure-detected",
            "vendor-code-1005",
            "immediate-fail",
            "report-evidence",
        },
    }
    missing_events = sorted(required_events_by_mode[mode] - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete startup {mode} fault contract; missing "
            f"events: {', '.join(missing_events)}"
        ]

    def raw_for(event_name):
        payload = events.get(event_name) or {}
        refs = payload.get("rawObservationRefs")
        if not isinstance(refs, list) or len(refs) != 1:
            return payload, None
        return payload, raw_by_ref.get(refs[0])

    terminal_fault = False
    derived_diagnostics = {}
    fan_event = events.get("vendor-message")
    board_event = events.get("missing-board-identified")
    chain_event = events.get("chain-failure-detected")
    if isinstance(fan_event, dict) and "fanCode" in fan_event:
        payload, raw = raw_for("vendor-message")
        status = raw.get("minerStatus") if isinstance(raw, dict) else None
        fans = status.get("fans") if isinstance(status, dict) else None
        messages = status.get("messages") if isinstance(status, dict) else None
        raw_fan_code = next(
            (
                message.get("code")
                for message in messages or []
                if isinstance(message, dict)
                and message.get("level") == "error"
            ),
            None,
        )
        code_present = raw_fan_code == payload.get("fanCode")
        missing_required_fan = (
            isinstance(fans, list)
            and any(
                isinstance(fan, dict)
                and fan.get("required") is True
                and fan.get("rpm") == 0
                and fan.get("status") == "missing"
                for fan in fans
            )
        )
        terminal_fault = code_present and missing_required_fan
        derived_diagnostics = {
            "failureReason": "missing or stopped required fan",
            "fanCode": raw_fan_code,
        }
        if not terminal_fault:
            errors.append(
                f"{rel_path}: dead-fan raw artifact does not reproduce the "
                "normalized missing-fan vendor fault"
            )
        if isinstance(raw, dict) and raw.get("observedAt") != payload.get("timestamp"):
            errors.append(
                f"{rel_path}: dead-fan raw observedAt does not match vendor-message"
            )
    elif isinstance(board_event, dict) and "missingBoardIndex" in board_event:
        payload, raw = raw_for("missing-board-identified")
        projection, projection_raw = raw_for("board-detection")
        status = raw.get("minerStatus") if isinstance(raw, dict) else None
        boards = status.get("boards") if isinstance(status, dict) else None
        missing_index = payload.get("missingBoardIndex")
        missing_board = (
            isinstance(boards, list)
            and any(
                isinstance(board, dict)
                and board.get("boardId") == missing_index
                and board.get("active") is False
                for board in boards
            )
        )
        active_count = (
            sum(
                1 for board in boards
                if isinstance(board, dict) and board.get("active") is True
            )
            if isinstance(boards, list)
            else None
        )
        detected_boards = (
            sorted(
                board.get("boardId")
                for board in boards
                if isinstance(board, dict) and board.get("active") is True
            )
            if isinstance(boards, list)
            else None
        )
        if (
            projection_raw != raw
            or projection.get("boardCount") != active_count
            or projection.get("detectedBoards") != detected_boards
            or projection.get("expectedBoardCount")
            != (len(boards) if isinstance(boards, list) else None)
            or projection.get("missingBoard") is not True
        ):
            errors.append(
                f"{rel_path}: board-detection does not match the raw "
                "board-status projection"
            )
        terminal_fault = (
            payload.get("missingBoard") is True
            and missing_board
            and active_count == payload.get("reportedBoardCount")
        )
        derived_diagnostics = {
            "expectedBoardCount":
                len(boards) if isinstance(boards, list) else None,
            "failureReason": "missing or inactive hashboard",
            "missingBoard": missing_board,
            "reportedBoardCount": active_count,
        }
        if not terminal_fault:
            errors.append(
                f"{rel_path}: dead-hashboard raw artifact does not reproduce "
                "the normalized missing-board fault"
            )
    elif isinstance(chain_event, dict) and "failedChain" in chain_event:
        topology, topology_raw = raw_for("chain-detection")
        detected, raw = raw_for("chain-failure-detected")
        coded, _ = raw_for("vendor-code-1005")
        status = raw.get("minerStatus") if isinstance(raw, dict) else None
        chains = status.get("chains") if isinstance(status, dict) else None
        messages = status.get("messages") if isinstance(status, dict) else None
        raw_failed_chain = next(
            (
                chain.get("chain")
                for chain in chains or []
                if isinstance(chain, dict)
                and chain.get("status") == "failed"
                and chain.get("asicCount") == 0
            ),
            None,
        )
        failed_chain = detected.get("failedChain")
        failed = raw_failed_chain == failed_chain
        healthy_chain_ids = (
            [
                chain.get("chain")
                for chain in chains
                if isinstance(chain, dict)
                and chain.get("status") == "healthy"
            ]
            if isinstance(chains, list)
            else None
        )
        healthy_count = (
            sum(
                1 for chain in chains
                if isinstance(chain, dict) and chain.get("status") == "healthy"
            )
            if isinstance(chains, list)
            else None
        )
        code_present = (
            isinstance(messages, list)
            and any(
                isinstance(message, dict)
                and message.get("code") == coded.get("chainCode")
                and message.get("chain") == failed_chain
                for message in messages
            )
        )
        expected_chain_count = (
            len(chains) if isinstance(chains, list) else None
        )
        topology_valid = (
            topology_raw == raw
            and topology.get("chainCount") == healthy_count
            and topology.get("detectedChains") == healthy_chain_ids
            and topology.get("expectedChainCount") == expected_chain_count
            and topology.get("failedChain") == raw_failed_chain
        )
        detected_expected_count_valid = (
            detected.get("expectedChainCount") == expected_chain_count
        )
        if not detected_expected_count_valid:
            errors.append(
                f"{rel_path}: chain-failure-detected expectedChainCount "
                "must match the shared raw chain topology"
            )
        if not topology_valid:
            errors.append(
                f"{rel_path}: chain-detection must match the shared raw "
                "chain topology and failed chain"
            )
        terminal_fault = (
            topology_valid
            and detected_expected_count_valid
            and failed
            and healthy_count == detected.get("reportedChainCount")
            and coded.get("codePresent") is True
            and code_present
        )
        derived_diagnostics = {
            "expectedChainCount": expected_chain_count,
            "failedChain": raw_failed_chain,
            "failureReason": "ASIC chain detection failure",
            "reportedChainCount": healthy_count,
        }
        if not terminal_fault:
            errors.append(
                f"{rel_path}: failed-chain raw artifact does not reproduce "
                "the normalized chain fault"
            )
    if terminal_fault:
        fault_event_name = {
            "fan": "vendor-message",
            "board": "missing-board-identified",
            "chain": "chain-failure-detected",
        }[mode]
        fault_event = events.get(fault_event_name) or {}
        if (
            "failureReason" in fault_event
            and fault_event.get("failureReason")
            != derived_diagnostics.get("failureReason")
        ):
            errors.append(
                f"{rel_path}: startup {mode} parser failureReason must "
                "match the raw-derived diagnostic"
            )
        immediate = events.get("immediate-fail") or {}
        if (
            immediate.get("pass") is not False
            or immediate.get("failFast") is not True
            or immediate.get("failureReason")
            != derived_diagnostics.get("failureReason")
        ):
            errors.append(
                f"{rel_path}: startup {mode} immediate-fail must match "
                "the raw-derived terminal fault"
            )
        normalized = fixture.get("normalizedResults") or {}
        for field, expected in derived_diagnostics.items():
            if normalized.get(field) != expected:
                errors.append(
                    f"{rel_path}: normalized startup {mode} diagnostic "
                    f"{field!r} does not match raw evidence"
                )
        if (
            fixture.get("expectedResult") != "FAIL"
            or normalized.get("result") != "FAIL"
            or normalized.get("pass") is not False
        ):
            errors.append(
                f"{rel_path}: terminal raw hardware fault must produce FAIL"
            )
        fault_event_name = {
            "fan": "vendor-message",
            "board": "missing-board-identified",
            "chain": "chain-failure-detected",
        }[mode]
        fault_refs = (events.get(fault_event_name) or {}).get(
            "rawObservationRefs"
        )
        report = events.get("report-evidence") or {}
        report_refs = report.get("rawEvidenceRefs")
        report_raw = (
            raw_by_ref.get(report_refs[0])
            if isinstance(report_refs, list) and len(report_refs) == 1
            else None
        )
        report_diagnostics_match = (
            mode != "board"
            or report.get("namedMissingBoard") == missing_index
        )
        if (
            report.get("reportSaved") is not True
            or report.get("rawMessagePreserved") is not True
            or report_refs != fault_refs
            or report_raw != raw
            or not report_diagnostics_match
            or normalized.get("reportSaved") is not True
        ):
            errors.append(
                f"{rel_path}: startup {mode} report evidence must preserve "
                "the raw fault artifact and saved-report state"
            )
    return errors


HEALTHY_ORACLE_FIELDS = {
    "evaluationPassed",
    "minimumObservedFanRpm",
    "minutesWithinRequiredThresholds",
    "powerVariabilityPercent",
    "temperatureRangeC",
}


def declares_healthy_workflow_contract(fixture: dict) -> bool:
    """Dispatch healthy validation from class or normalized oracle."""
    normalized = fixture.get("normalizedResults") or {}
    return (
        fixture.get("name") == "s21/healthy-pass"
        or (
            fixture.get("expectedResult") == "PASS"
            and HEALTHY_ORACLE_FIELDS.issubset(normalized)
        )
    )


def validate_healthy_sample_raw_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Healthy stabilization and mining samples must decode from raw status."""
    errors = []
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    sample_groups = {"stabilization-samples", "mining-samples"}
    if (
        not declares_healthy_workflow_contract(fixture)
        and not sample_groups.intersection(events)
    ):
        return []
    missing_groups = sorted(sample_groups - set(events))
    if missing_groups:
        return [
            f"{rel_path}: incomplete healthy sample contract; missing events: "
            f"{', '.join(missing_groups)}"
        ]
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }

    def check_sample(sample, group_name):
        refs = sample.get("rawObservationRefs")
        raw = (
            raw_by_ref.get(refs[0])
            if isinstance(refs, list) and len(refs) == 1
            else None
        )
        status = raw.get("minerStatus") if isinstance(raw, dict) else None
        if not isinstance(status, dict):
            errors.append(
                f"{rel_path}: {group_name} sample must resolve one raw "
                "minerStatus object"
            )
            return
        boards = status.get("boards") or []
        pool_config = status.get("poolConfiguration")
        pool = status.get("pool") or {}
        profile = status.get("profile") or {}
        firmware = status.get("firmware") or {}
        hashrate = status.get("hashrate") or {}
        shares = status.get("shares") or {}
        common = {
            "observedIdentity": raw.get("identity"),
            "hashrate": f"{hashrate.get('instant_ths')} TH/s",
            "power": f"{status.get('power_w')} W",
            "temperature": status.get("temperature_c"),
            "isMining": status.get("mining"),
            "faults": status.get("faults"),
            "settings": profile.get("settings"),
            "profileVersion": profile.get("version"),
            "t": raw.get("observedAt"),
        }
        if group_name == "stabilization-samples":
            first_pool = (
                pool_config[0]
                if isinstance(pool_config, list) and pool_config
                else {}
            )
            common.update({
                "boardCount": len(boards),
                "chipCount": sum(
                    board.get("asic_count", 0)
                    for board in boards if isinstance(board, dict)
                ),
                "fanRpm": [
                    rpm
                    for board in boards if isinstance(board, dict)
                    for rpm in (board.get("fan_rpm") or [])
                ],
                "firmwareApproved": firmware.get("approved"),
                "firmwareVersion": firmware.get("version"),
                "observedPools": pool_config,
                "poolUrl": first_pool.get("poolUrl"),
                "workerName": first_pool.get("workerName"),
                "shareCount": shares.get("accepted"),
            })
        else:
            common.update({
                "boards": [
                    {
                        "boardId": board.get("chain"),
                        "chipCount": board.get("asic_count"),
                        "chipTemp": board.get("chip_temp_c"),
                        "fanRpm": board.get("fan_rpm"),
                        "pcbTemp": board.get("pcb_temp_c"),
                    }
                    for board in boards if isinstance(board, dict)
                ],
                "firmwareVersion": profile.get("firmware"),
                "messages": status.get("messages"),
                "poolUrl": pool.get("url"),
                "workerName": pool.get("worker"),
                "rollingHashrate": f"{hashrate.get('rolling_ths')} TH/s",
                "theoreticalHashrate": (
                    f"{hashrate.get('theoretical_ths')} TH/s"
                ),
                "sharesAccepted": shares.get("accepted"),
                "sharesRejected": shares.get("rejected"),
            })
        for field, expected in common.items():
            if sample.get(field) != expected:
                errors.append(
                    f"{rel_path}: {group_name} sample {field} does not match "
                    "its raw status artifact"
                )

    for group_name in ("stabilization-samples", "mining-samples"):
        samples = (events.get(group_name) or {}).get("samples")
        if not isinstance(samples, list) or not samples:
            errors.append(f"{rel_path}: {group_name} must contain samples")
            continue
        for sample in samples:
            if isinstance(sample, dict):
                check_sample(sample, group_name)
    return errors


def validate_healthy_evaluation_result(
    fixture: dict, rel_path: str
) -> list:
    """Derive the healthy terminal result from raw-backed timed samples."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    healthy_markers = {
        "pool-applied",
        "pool-readback-verified",
        "settings-applied",
        "settings-readback-verified",
        "resume",
        "resume-readback-verified",
        "stabilization-samples",
        "timed-test-started",
        "mining-samples",
        "timed-test-completed",
    }
    if (
        not declares_healthy_workflow_contract(fixture)
        and not healthy_markers.intersection(events)
    ):
        return []
    required_events = {
        "pool-applied",
        "pool-readback-verified",
        "settings-applied",
        "settings-readback-verified",
        "resume",
        "resume-readback-verified",
        "stabilization-samples",
        "stabilization-completed",
        "timed-test-started",
        "mining-samples",
        "timed-test-completed",
        "final-pause",
        "stopped-state-verified",
    }
    missing_events = sorted(required_events - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete healthy evaluation contract; missing "
            f"events: {', '.join(missing_events)}"
        ]

    sample_event = events["mining-samples"]
    evaluation = events["timed-test-completed"]
    errors = []
    if "evaluationRules" not in evaluation:
        return [
            f"{rel_path}: incomplete healthy evaluation contract; missing "
            "timed-test-completed evaluationRules"
        ]

    samples = sample_event.get("samples")
    rules = evaluation.get("evaluationRules")
    if not isinstance(samples, list) or not samples or not isinstance(rules, dict):
        return [
            f"{rel_path}: healthy evaluation requires mining samples "
            "and evaluationRules"
        ]
    required_rules = (
        "allowedRejectedShares",
        "maximumAllowedTemperatureC",
        "maximumHashrateVariabilityPercent",
        "maximumPowerWatts",
        "maximumSampleHashrateThs",
        "minimumAverageHashrateThs",
        "minimumFanRpm",
        "minimumPowerWatts",
        "minimumSampleHashrateThs",
        "minimumTemperatureC",
        "requiredBoardCount",
        "requiredChipCount",
        "requiredContinuousHealthyMinutes",
        "requiredMinutesWithinHashrateThreshold",
        "requiredMinutesWithinRequiredThresholds",
    )
    if any(
        not isinstance(rules.get(field), (int, float))
        or isinstance(rules.get(field), bool)
        for field in required_rules
    ):
        return [
            f"{rel_path}: healthy evaluation rules must provide numeric "
            "profile thresholds"
        ]
    if not all(isinstance(sample, dict) for sample in samples):
        return [f"{rel_path}: healthy evaluation samples must be objects"]

    profile_version = evaluation.get("profileVersion")
    profile_refs = evaluation.get("rawEvidenceRefs")
    raw_by_ref = {
        artifact.get("ref"): artifact
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    profile_record = (
        raw_by_ref.get(profile_refs[0])
        if isinstance(profile_refs, list) and len(profile_refs) == 1
        else None
    )
    profile_snapshot = (
        profile_record.get("payload")
        if isinstance(profile_record, dict)
        else None
    )
    if (
        not isinstance(profile_snapshot, dict)
        or profile_snapshot.get("apiVersion") != "synthetic-profile-v1"
        or profile_snapshot.get("observedAt") != evaluation.get("timestamp")
        or profile_snapshot.get("profileVersion") != profile_version
        or profile_snapshot.get("evaluationRules") != rules
    ):
        errors.append(
            f"{rel_path}: healthy evaluation rules and profileVersion must "
            "match one canonical versioned profile snapshot"
        )
    pinned_rules = PINNED_HEALTHY_PROFILE_RULES.get(profile_version)
    if pinned_rules is None or rules != pinned_rules:
        errors.append(
            f"{rel_path}: healthy evaluation rules must match the pinned "
            "profile version"
        )
    for event_name in ("settings-applied", "settings-readback-verified"):
        if events[event_name].get("profileVersion") != profile_version:
            errors.append(
                f"{rel_path}: healthy evaluation profileVersion must match "
                f"{event_name}"
            )

    stabilization = events.get("stabilization-samples") or {}
    stabilization_samples = stabilization.get("samples")
    completion = events.get("stabilization-completed") or {}
    timed_start = events.get("timed-test-started") or {}
    ready_states = []
    if isinstance(stabilization_samples, list):
        for sample in stabilization_samples:
            fan_rpm = sample.get("fanRpm") if isinstance(sample, dict) else None
            sample_ready = (
                isinstance(sample, dict)
                and sample.get("firmwareApproved") is True
                and sample.get("poolConfigurationVerified") is True
                and sample.get("isMining") is True
                and sample.get("faults") == []
                and isinstance(sample.get("boardCount"), int)
                and not isinstance(sample.get("boardCount"), bool)
                and sample.get("boardCount") > 0
                and isinstance(sample.get("chipCount"), int)
                and not isinstance(sample.get("chipCount"), bool)
                and sample.get("chipCount") > 0
                and isinstance(fan_rpm, list)
                and bool(fan_rpm)
                and all(
                    isinstance(rpm, (int, float))
                    and not isinstance(rpm, bool)
                    and rpm > 0
                    for rpm in fan_rpm
                )
            )
            ready_states.append(sample_ready)
            if isinstance(sample, dict) and sample.get("complete") is not sample_ready:
                errors.append(
                    f"{rel_path}: stabilization sample complete flag must "
                    "match its raw-backed readiness state"
                )
    consecutive_ready = 0
    for sample_ready in reversed(ready_states):
        if not sample_ready:
            break
        consecutive_ready += 1
    stabilization_ready = (
        isinstance(stabilization_samples, list)
        and len(stabilization_samples) == 5
        and len(ready_states) == 5
        and all(ready_states)
    )
    final_stabilization = (
        stabilization_samples[-1]
        if isinstance(stabilization_samples, list)
        and stabilization_samples
        and isinstance(stabilization_samples[-1], dict)
        else {}
    )
    completion_fields = {
        "boardCount": final_stabilization.get("boardCount"),
        "chipCount": final_stabilization.get("chipCount"),
        "consecutiveCompleteSamples": consecutive_ready,
        "faults": final_stabilization.get("faults"),
        "readinessSatisfied": stabilization_ready,
        "shareCount": final_stabilization.get("shareCount"),
    }
    event_sequence = [
        event.get("event")
        for event in inputs.get("events") or []
        if isinstance(event, dict)
    ]
    gate_ordered = (
        event_sequence.index("stabilization-completed")
        < event_sequence.index("timed-test-started")
    )
    if (
        any(
            completion.get(field) != expected
            for field, expected in completion_fields.items()
        )
        or completion.get("timestamp") != stabilization.get("timestamp")
        or timed_start.get("timestamp") != completion.get("timestamp")
        or timed_start.get("started") is not True
        or not stabilization_ready
        or not gate_ordered
    ):
        errors.append(
            f"{rel_path}: timed testing requires five raw-backed complete "
            "stabilization samples and a satisfied readiness gate"
        )
    start_match = RELATIVE_TIMESTAMP_RE.fullmatch(
        timed_start.get("timestamp") or ""
    )
    duration_minutes = timed_start.get("testDurationMinutes")
    sample_seconds = []
    for sample in samples:
        match = RELATIVE_TIMESTAMP_RE.fullmatch(sample.get("t") or "")
        if match:
            sample_seconds.append(int(match.group(1)))
    cadence_valid = (
        start_match is not None
        and isinstance(duration_minutes, int)
        and not isinstance(duration_minutes, bool)
        and duration_minutes > 0
        and len(samples) == duration_minutes
        and sample_seconds
        == [
            int(start_match.group(1)) + 60 * minute
            for minute in range(1, duration_minutes + 1)
        ]
        and sample_event.get("timestamp")
        == f"+{sample_seconds[-1]}s"
    )
    if not cadence_valid:
        errors.append(
            f"{rel_path}: healthy mining samples must cover every minute "
            "of testDurationMinutes at 60-second cadence"
        )

    def measurement(value, suffix):
        if not isinstance(value, str) or not value.endswith(suffix):
            raise ValueError
        return float(value[:-len(suffix)])

    try:
        hashrates = [
            measurement(sample.get("hashrate"), " TH/s")
            for sample in samples
        ]
        powers = [
            measurement(sample.get("power"), " W")
            for sample in samples
        ]
        temperatures = [sample.get("temperature") for sample in samples]
        if not all(
            isinstance(value, (int, float)) and not isinstance(value, bool)
            for value in temperatures
        ):
            raise ValueError
        all_boards = [sample.get("boards") for sample in samples]
        if not all(
            isinstance(boards, list)
            and all(isinstance(board, dict) for board in boards)
            for boards in all_boards
        ):
            raise ValueError
        fan_speeds = [
            rpm
            for boards in all_boards
            for board in boards
            for rpm in (board.get("fanRpm") or [])
        ]
        if (
            not fan_speeds
            or not all(
                isinstance(rpm, (int, float)) and not isinstance(rpm, bool)
                for rpm in fan_speeds
            )
            or not all(
                isinstance(board.get("chipCount"), (int, float))
                and not isinstance(board.get("chipCount"), bool)
                for boards in all_boards
                for board in boards
            )
            or not all(
                isinstance(sample.get("sharesRejected"), (int, float))
                and not isinstance(sample.get("sharesRejected"), bool)
                for sample in samples
            )
        ):
            raise ValueError
    except (TypeError, ValueError):
        return [
            f"{rel_path}: healthy evaluation samples contain invalid "
            "hashrate, power, temperature, board, fan, or share evidence"
        ]

    average_hashrate = sum(hashrates) / len(hashrates)
    average_power = sum(powers) / len(powers)
    if average_hashrate == 0 or average_power == 0:
        return [f"{rel_path}: healthy evaluation averages must be non-zero"]
    hashrate_variability = round(
        (max(hashrates) - min(hashrates)) / average_hashrate * 100, 1
    )
    power_variability = round(
        (max(powers) - min(powers)) / average_power * 100, 1
    )
    hashrate_ok = [
        rules["minimumSampleHashrateThs"] <= value
        <= rules["maximumSampleHashrateThs"]
        for value in hashrates
    ]
    power_ok = [
        rules["minimumPowerWatts"] <= value
        <= rules["maximumPowerWatts"]
        for value in powers
    ]
    temperature_ok = [
        rules["minimumTemperatureC"] <= value
        <= rules["maximumAllowedTemperatureC"]
        for value in temperatures
    ]
    all_rules_ok = []
    for sample, boards, hash_ok, watts_ok, temp_ok in zip(
        samples, all_boards, hashrate_ok, power_ok, temperature_ok
    ):
        sample_fans = [
            rpm for board in boards for rpm in (board.get("fanRpm") or [])
        ]
        all_rules_ok.append(
            hash_ok
            and watts_ok
            and temp_ok
            and len(boards) == rules["requiredBoardCount"]
            and sum(board.get("chipCount", 0) for board in boards)
            == rules["requiredChipCount"]
            and bool(sample_fans)
            and min(sample_fans) >= rules["minimumFanRpm"]
            and sample["sharesRejected"] <= rules["allowedRejectedShares"]
            and sample.get("isMining") is True
            and sample.get("faults") == []
        )

    longest_healthy_run = 0
    current_healthy_run = 0
    for healthy in all_rules_ok:
        current_healthy_run = current_healthy_run + 1 if healthy else 0
        longest_healthy_run = max(longest_healthy_run, current_healthy_run)

    minutes_hashrate = sum(hashrate_ok)
    minutes_power = sum(power_ok)
    minutes_temperature = sum(temperature_ok)
    minutes_all = sum(all_rules_ok)
    continuous_healthy_minutes = (
        longest_healthy_run if cadence_valid else 0
    )
    terminal_completed = evaluation.get("completed") is True
    if not terminal_completed:
        errors.append(
            f"{rel_path}: timed-test-completed must record completed true "
            "before a PASS can be derived"
        )
    derived_pass = all((
        cadence_valid,
        terminal_completed,
        average_hashrate >= rules["minimumAverageHashrateThs"],
        hashrate_variability
        <= rules["maximumHashrateVariabilityPercent"],
        minutes_hashrate
        >= rules["requiredMinutesWithinHashrateThreshold"],
        minutes_all
        >= rules["requiredMinutesWithinRequiredThresholds"],
        longest_healthy_run
        >= rules["requiredContinuousHealthyMinutes"],
    ))
    derived_fields = {
        "averageHashrate": f"{average_hashrate:.1f} TH/s",
        "averagePower": f"{average_power:.1f} W",
        "continuousHealthyMinutes": continuous_healthy_minutes,
        "evaluationPassed": derived_pass,
        "finalHashrate": f"{hashrates[-1]:.0f} TH/s",
        "finalPower": f"{powers[-1]:.0f} W",
        "finalTemperature": f"{temperatures[-1]} C",
        "hashrateVariabilityPercent": hashrate_variability,
        "maximumHashrate": f"{max(hashrates):.0f} TH/s",
        "maximumPower": f"{max(powers):.0f} W",
        "maximumTemperature": f"{max(temperatures)} C",
        "minimumHashrate": f"{min(hashrates):.0f} TH/s",
        "minimumObservedFanRpm": min(fan_speeds),
        "minimumPower": f"{min(powers):.0f} W",
        "minimumTemperature": f"{min(temperatures)} C",
        "minutesWithinHashrateThreshold": minutes_hashrate,
        "minutesWithinPowerThreshold": minutes_power,
        "minutesWithinRequiredThresholds": minutes_all,
        "minutesWithinTemperatureThreshold": minutes_temperature,
        "powerVariabilityPercent": power_variability,
        "temperatureRangeC": max(temperatures) - min(temperatures),
    }
    for field, expected in derived_fields.items():
        if evaluation.get(field) != expected:
            errors.append(
                f"{rel_path}: healthy evaluation {field} does not match "
                "the raw-backed mining samples"
            )

    normalized = fixture.get("normalizedResults") or {}
    for field in set(derived_fields) | {"profileVersion", "passReason"}:
        if (
            field in normalized
            and field in evaluation
            and normalized.get(field) != evaluation.get(field)
        ):
            errors.append(
                f"{rel_path}: normalized healthy {field} does not match "
                "timed-test-completed"
            )

    derived_result = "PASS" if derived_pass else "FAIL"
    if (
        fixture.get("expectedResult") != derived_result
        or normalized.get("result") != derived_result
        or normalized.get("pass") is not derived_pass
        or normalized.get("evaluationPassed") is not derived_pass
    ):
        errors.append(
            f"{rel_path}: raw-backed healthy evaluation must produce "
            f"{derived_result}"
        )
    reason = evaluation.get("passReason")
    if (
        not isinstance(reason, str)
        or not reason.startswith(f"{derived_result}:")
    ):
        errors.append(
            f"{rel_path}: healthy evaluation passReason must describe "
            f"{derived_result}"
        )
    return errors


def validate_failed_firmware_tool_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Failed firmware tools must preserve raw results matching the failure."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    failure = events.get("failure-output") or {}
    tool_execution = events.get("tool-executed") or {}
    hashcore_marker = (
        "command-executed" in events
        or "ambiguousExit" in failure
    )
    braiins_marker = (
        "unsupported-version" in events
        or "unsupportedVersion" in failure
        or (
            "tool-executed" in events
            and tool_execution.get("exitCode") not in (None, 0)
        )
    )
    if hashcore_marker and braiins_marker:
        return [f"{rel_path}: failed firmware workflow mode is ambiguous"]
    if hashcore_marker:
        mode = "hashcore"
        required_events = {
            "pinned-hashcore-version",
            "artifact-hash-verified",
            "command-executed",
            "failure-output",
            "ambiguous-exit-classification",
            "recovery-evidence",
        }
    elif braiins_marker:
        mode = "braiins"
        required_events = {
            "braiins-input",
            "pinned-tool-metadata",
            "tool-executed",
            "failure-output",
            "unsupported-version",
            "post-operation-firmware-readback",
            "blocked-with-evidence",
            "recovery-evidence",
        }
    else:
        return []
    mode_label = "HashCore" if mode == "hashcore" else "Braiins"
    missing_events = sorted(required_events - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete failed {mode_label} firmware contract; "
            f"missing events: {', '.join(missing_events)}"
        ]
    errors = []
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    event_sequence = [
        event.get("event")
        for event in inputs.get("events") or []
        if isinstance(event, dict)
    ]
    if mode == "hashcore":
        pinned = events.get("pinned-hashcore-version") or {}
        artifact = events.get("artifact-hash-verified") or {}
        execution_name = "command-executed"
        if (
            pinned.get("pinned") is not True
            or pinned.get("toolVersion") != PINNED_HASHCORE_TOOL_VERSION
            or pinned.get("buildName") != PINNED_HASHCORE_BUILD_NAME
            or artifact.get("verified") is not True
            or artifact.get("artifactHash")
            not in APPROVED_HASHCORE_ARTIFACT_HASHES
        ):
            errors.append(
                f"{rel_path}: failed HashCore workflow requires pinned tool "
                "metadata and an approved verified artifact hash"
            )
        prerequisites = (
            "pinned-hashcore-version",
            "artifact-hash-verified",
        )
    else:
        pinned = events.get("pinned-tool-metadata") or {}
        execution_name = "tool-executed"
        if (
            pinned.get("pinned") is not True
            or pinned.get("toolVersion") != PINNED_BRAIINS_TOOL_VERSION
            or pinned.get("toolUsed") != "Braiins Toolbox (synthetic)"
            or tool_execution.get("toolVersion")
            != pinned.get("toolVersion")
        ):
            errors.append(
                f"{rel_path}: failed Braiins workflow requires pinned "
                "tool metadata through execution"
            )
        target_input = events.get("braiins-input") or {}
        initial_preflight = events.get("preflight-exact-target") or {}
        input_record = target_input.get("inputRecord")
        preflight_identity = initial_preflight.get("identity")
        input_manifest = (
            input_record.get("expectedIdentityManifest")
            if isinstance(input_record, dict)
            else None
        )
        if (
            target_input.get("targetCount") != 1
            or not isinstance(input_record, dict)
            or input_record.get("identity") != preflight_identity
            or (
                input_manifest is not None
                and input_manifest
                != initial_preflight.get("expectedIdentityManifest")
            )
            or not isinstance(preflight_identity, str)
            or not preflight_identity
            or initial_preflight.get("passed") is not True
            or initial_preflight.get("targetCount") != 1
        ):
            errors.append(
                f"{rel_path}: failed Braiins workflow requires one input "
                "record bound to its validated preflight identity"
            )
        prerequisites = ("pinned-tool-metadata",)
    execution_index = event_sequence.index(execution_name)
    if any(
        event_sequence.index(prerequisite) >= execution_index
        for prerequisite in prerequisites
    ):
        errors.append(
            f"{rel_path}: failed firmware supply-chain prerequisites must "
            "precede execution"
        )

    failure = events.get("failure-output") or {}
    refs = failure.get("rawObservationRefs")
    raw = (
        raw_by_ref.get(refs[0])
        if isinstance(refs, list) and len(refs) == 1
        else None
    )
    if not isinstance(raw, dict):
        return [f"{rel_path}: failed firmware output must resolve to an object"]
    if mode == "hashcore":
        execution = events.get("command-executed") or {}
        result = raw.get("commandResult")
        if not isinstance(result, dict):
            errors.append(f"{rel_path}: failed HashCore commandResult is required")
        else:
            comparisons = (
                ("exitCode", execution.get("commandExitCode")),
                ("timedOut", execution.get("timedOut")),
                ("stderr", failure.get("failureReason")),
            )
            for raw_field, expected in comparisons:
                if result.get(raw_field) != expected:
                    errors.append(
                        f"{rel_path}: failed HashCore raw {raw_field} does not "
                        "match normalized failure output"
                    )
            execution_passed = (
                result.get("exitCode") == 0
                and result.get("timedOut") is False
                and result.get("state") in (None, "completed", "success", "passed")
            )
            if execution.get("passed") is not execution_passed:
                errors.append(
                    f"{rel_path}: failed HashCore execution passed flag "
                    "must match the raw command outcome"
                )
            if execution_passed:
                errors.append(
                    f"{rel_path}: failed HashCore raw outcome cannot pass"
                )
            if failure.get("ambiguousExit") is not True:
                errors.append(
                    f"{rel_path}: failed HashCore output must record ambiguousExit"
                )
        recovery = events.get("recovery-evidence") or {}
        recovery_available = (
            recovery.get("recoveryEvidenceAvailable") is True
            and isinstance(recovery.get("recoveryEvidence"), str)
            and bool(recovery.get("recoveryEvidence"))
        )
        retryable = (
            isinstance(result, dict)
            and result.get("timedOut") is True
            and failure.get("ambiguousExit") is True
            and recovery.get("manualReviewRequired") is True
            and recovery_available
        )
        classification = events.get(
            "ambiguous-exit-classification"
        ) or {}
        if (
            classification.get("classification")
            != "retryable-blocked (synthetic)"
            or classification.get("retryable") is not retryable
            or classification.get("recoveryEvidenceAvailable")
            is not recovery_available
        ):
            errors.append(
                f"{rel_path}: failed HashCore terminal classification must "
                "match the raw-derived retryable recovery state"
            )
        derived_diagnostics = {
            "failureReason": "hashcore failure or ambiguous interruption",
            "recoveryEvidenceAvailable": recovery_available,
            "retryable": retryable,
        }
        if not recovery_available or not retryable:
            errors.append(
                f"{rel_path}: failed HashCore workflow must preserve "
                "reviewable recovery evidence"
            )
    else:
        execution = events.get("tool-executed") or {}
        unsupported = events.get("unsupported-version") or {}
        result = raw.get("restoreResult")
        if not isinstance(result, dict):
            errors.append(f"{rel_path}: failed Braiins restoreResult is required")
        else:
            if result.get("exitCode") != execution.get("exitCode"):
                errors.append(
                    f"{rel_path}: failed Braiins raw exitCode does not match "
                    "normalized failure output"
                )
            if (
                result.get("status") != "unsupported-version"
                or failure.get("unsupportedVersion") is not True
            ):
                errors.append(
                    f"{rel_path}: failed Braiins raw status must reproduce "
                    "the unsupported-version failure"
                )
            if (
                result.get("reportedVersion")
                != unsupported.get("reportedVersion")
                or unsupported.get("supported") is not False
            ):
                errors.append(
                    f"{rel_path}: failed Braiins raw result must reproduce "
                    "the unsupported-version verdict"
                )
            execution_passed = (
                result.get("exitCode") == 0
                and result.get("status") in ("completed", "success", "passed")
            )
            if execution.get("passed") is not execution_passed:
                errors.append(
                    f"{rel_path}: failed Braiins execution passed flag "
                    "must match the raw tool outcome"
                )
            if execution_passed:
                errors.append(
                    f"{rel_path}: failed Braiins raw outcome cannot pass"
                )
        mismatch = events.get("post-operation-firmware-readback") or {}
        mismatch_refs = mismatch.get("rawObservationRefs")
        mismatch_raw = (
            raw_by_ref.get(mismatch_refs[0])
            if isinstance(mismatch_refs, list) and len(mismatch_refs) == 1
            else None
        )
        status = (
            mismatch_raw.get("minerStatus")
            if isinstance(mismatch_raw, dict)
            else None
        )
        firmware = (
            status.get("firmware") if isinstance(status, dict) else None
        )
        post_reboot_mismatch = (
            isinstance(firmware, dict)
            and firmware.get("build") == mismatch.get("buildName")
            and firmware.get("build") != mismatch.get("expectedFirmware")
            and mismatch.get("postOperationMismatch") is True
        )
        recovery = events.get("recovery-evidence") or {}
        recovery_saved = (
            recovery.get("recoveryEvidenceSaved") is True
            and isinstance(recovery.get("failureReason"), str)
            and recovery.get("failureReason").startswith(
                "unsupported version or tool failure"
            )
            and recovery.get("manualRecoveryRequired") is True
            and recovery.get("recoveryEvidenceAvailable") is False
            and recovery.get("retryable") is False
        )
        blocked = events.get("blocked-with-evidence") or {}
        if (
            blocked.get("blocked") is not True
            or blocked.get("evidenceSaved") is not recovery_saved
            or blocked.get("result") != "BLOCKED"
        ):
            errors.append(
                f"{rel_path}: failed Braiins terminal classification must "
                "match the raw-derived blocked recovery state"
            )
        derived_diagnostics = {
            "failureReason": "unsupported version or tool failure",
            "postOperationFirmwareMismatch": post_reboot_mismatch,
            "recoveryEvidenceSaved": recovery_saved,
        }
        if not post_reboot_mismatch or not recovery_saved:
            errors.append(
                f"{rel_path}: failed Braiins workflow must preserve the "
                "raw post-operation mismatch and recovery evidence"
            )
    normalized = fixture.get("normalizedResults") or {}
    for field, expected in derived_diagnostics.items():
        if normalized.get(field) != expected:
            errors.append(
                f"{rel_path}: normalized failed {mode_label} diagnostic "
                f"{field!r} does not match preserved evidence"
            )
    if (
        fixture.get("expectedResult") != "BLOCKED"
        or normalized.get("result") != "BLOCKED"
        or normalized.get("pass") is not False
    ):
        errors.append(
            f"{rel_path}: failed firmware raw evidence must produce BLOCKED"
        )
    return errors


def validate_vendor_code_evidence(fixture: dict, rel_path: str) -> list:
    """Every advertised vendor code must occur in preserved raw evidence."""
    observed = set()

    def collect(value):
        if isinstance(value, dict):
            for child in value.values():
                collect(child)
        elif isinstance(value, list):
            for child in value:
                collect(child)
        elif (
            isinstance(value, (str, int, float))
            and not isinstance(value, bool)
        ):
            observed.add(str(value))

    for artifact in fixture.get("replayInputs", {}).get("rawArtifacts") or []:
        if isinstance(artifact, dict):
            collect(artifact.get("payload"))
    return [
        f"{rel_path}: vendorCodes entry {code!r} has no matching raw evidence"
        for code in fixture.get("vendorCodes") or []
        if str(code) not in observed
    ]


def validate_firmware_readback_raw_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Firmware transition/readiness claims must decode from raw readbacks."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    contracts = (
        ("post-operation-firmware-readback", "mismatch"),
        ("target-firmware-readback", "target"),
        ("stock-firmware-readback", "stock"),
        ("firmware-readback", "readiness"),
    )
    selected = next(
        (
            (event_name, mode)
            for event_name, mode in contracts
            if event_name in events
        ),
        None,
    )
    if selected is None:
        return []
    event_name, mode = selected
    event = events.get(event_name) or {}
    refs = event.get("rawObservationRefs")
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    raw = (
        raw_by_ref.get(refs[0])
        if isinstance(refs, list) and len(refs) == 1
        else None
    )
    if not isinstance(raw, dict):
        return [f"{rel_path}: firmware raw readback is required"]
    firmware = raw.get("firmware")
    if not isinstance(firmware, dict):
        status = raw.get("minerStatus")
        firmware = status.get("firmware") if isinstance(status, dict) else None
    if not isinstance(firmware, dict):
        return [f"{rel_path}: firmware raw status is required"]

    errors = []
    raw_build = firmware.get("buildName", firmware.get("build"))
    comparisons = (
        (raw_build, event.get("observedBuildName", event.get("buildName")), "build"),
        (
            firmware.get("family"),
            event.get("observedFirmwareFamily", fixture.get("firmwareFamily")),
            "family",
        ),
        (
            firmware.get("version"),
            event.get(
                "observedFirmwareVersion",
                event.get("firmwareVersion", fixture.get("firmwareVersion")),
            ),
            "version",
        ),
    )
    for raw_value, normalized_value, label in comparisons:
        if raw_value != normalized_value:
            errors.append(
                f"{rel_path}: firmware raw {label} does not match "
                "the normalized readback"
            )
    projection_groups = (
        (
            raw_build,
            ("observedBuildName", "buildName"),
            "build",
        ),
        (
            firmware.get("family"),
            ("observedFirmwareFamily", "firmwareFamily"),
            "family",
        ),
        (
            firmware.get("version"),
            ("observedFirmwareVersion", "firmwareVersion"),
            "version",
        ),
    )
    for raw_value, fields, label in projection_groups:
        for field in fields:
            if field in event and event.get(field) != raw_value:
                errors.append(
                    f"{rel_path}: firmware readback {field} does not match "
                    f"raw {label}"
                )
    fixture_projections = (
        (firmware.get("family"), "firmwareFamily", "family"),
        (firmware.get("version"), "firmwareVersion", "version"),
    )
    for raw_value, field, label in fixture_projections:
        if field in fixture and fixture.get(field) != raw_value:
            errors.append(
                f"{rel_path}: fixture {field} does not match raw firmware "
                f"{label}"
            )
    optional = (
        ("apiReady", "observedApiReady", "API readiness"),
        ("controlBoard", "observedControlBoard", "control board"),
    )
    for raw_field, event_field, label in optional:
        if event_field in event and firmware.get(raw_field) != event.get(event_field):
            errors.append(
                f"{rel_path}: firmware raw {label} does not match "
                "the normalized readback"
            )
    if raw.get("observedAt") != event.get("timestamp"):
        errors.append(
            f"{rel_path}: firmware raw observation time does not match "
            "the normalized readback"
        )
    expected_pairs = (
        ("observedBuildName", "expectedBuildName"),
        ("observedFirmwareFamily", "expectedFirmwareFamily"),
        ("observedFirmwareVersion", "expectedFirmwareVersion"),
        ("observedApiReady", "expectedApiReady"),
        ("observedControlBoard", "expectedControlBoard"),
    )
    for observed_field, expected_field in expected_pairs:
        if (
            expected_field in event
            and event.get(observed_field) != event.get(expected_field)
        ):
            errors.append(
                f"{rel_path}: firmware normalized {observed_field} does not "
                f"match {expected_field}"
            )
    if mode == "readiness":
        readiness_flags = {
            "apiReady": (
                firmware.get("apiReady") is True
                and event.get("observedApiReady") is True
                and event.get("expectedApiReady") is True
            ),
            "buildVerified": (
                raw_build == event.get("observedBuildName")
                == event.get("expectedBuildName")
            ),
            "controlBoardCompatible": (
                firmware.get("controlBoard")
                == event.get("observedControlBoard")
                == event.get("expectedControlBoard")
            ),
            "firmwareFamilyVerified": (
                firmware.get("family")
                == event.get("observedFirmwareFamily")
                == event.get("expectedFirmwareFamily")
            ),
            "versionVerified": (
                firmware.get("version")
                == event.get("observedFirmwareVersion")
                == event.get("expectedFirmwareVersion")
            ),
        }
        readiness_flags["approved"] = all(readiness_flags.values())
        for field, derived in readiness_flags.items():
            if event.get(field) is not derived:
                errors.append(
                    f"{rel_path}: firmware readiness {field} contradicts "
                    "the raw-backed approval comparison"
                )
    if mode == "mismatch":
        mismatch = (
            raw_build != event.get("expectedFirmware")
            and firmware.get("family") != event.get("expectedFirmware")
            and firmware.get("version") != event.get("expectedFirmware")
        )
        if event.get("postOperationMismatch") is not mismatch:
            errors.append(
                f"{rel_path}: firmware raw readback does not support "
                "the normalized post-operation mismatch"
            )
    if mode in {"target", "stock"}:
        final = events.get("final-verification") or {}
        normalized = fixture.get("normalizedResults") or {}
        if mode == "target" and (
            "postTransitionHashrate" in final
            or "postTransitionHashrate" in normalized
        ):
            errors.append(
                f"{rel_path}: post-transition hashrate must be omitted "
                "without a dedicated raw telemetry observation"
            )
        required_final_flags = {
            "buildVerified",
            "firmwareFamilyVerified",
            "firmwareVerified",
            "identityConfirmed",
            "versionVerified",
        }
        required_expected_pairs = expected_pairs[:3]
        if mode == "target":
            required_final_flags |= {
                "apiReady",
                "controlBoardCompatible",
                "transitionSuccessful",
            }
            required_expected_pairs = expected_pairs
        else:
            required_final_flags.add("restorationSuccessful")
        raw_readback_matches = (
            all(
                raw_value == normalized_value
                for raw_value, normalized_value, _ in comparisons
            )
            and all(
                event_field not in event
                or firmware.get(raw_field) == event.get(event_field)
                for raw_field, event_field, _ in optional
            )
            and raw.get("observedAt") == event.get("timestamp")
        )
        readback_matches = (
            all(
                expected_field in event
                for _, expected_field in required_expected_pairs
            )
            and all(
                event.get(observed_field) == event.get(expected_field)
                for observed_field, expected_field in required_expected_pairs
            )
        )
        derived_pass = raw_readback_matches and readback_matches
        derived_result = "PASS" if derived_pass else "FAIL"
        normalized = fixture.get("normalizedResults") or {}
        if "final-verification" not in events:
            errors.append(
                f"{rel_path}: successful firmware readback requires "
                "final-verification"
            )
        for field in sorted(required_final_flags):
            if final.get(field) is not derived_pass:
                errors.append(
                    f"{rel_path}: final-verification.{field} contradicts "
                    "the derived firmware result"
                )
            if normalized.get(field) is not derived_pass:
                errors.append(
                    f"{rel_path}: normalizedResults.{field} contradicts "
                    "the derived firmware result"
                )
        if final.get("result") != derived_result:
            errors.append(
                f"{rel_path}: final-verification.result contradicts "
                f"the derived firmware result {derived_result}"
            )
        if (
            fixture.get("expectedResult") != derived_result
            or normalized.get("result") != derived_result
            or normalized.get("pass") is not derived_pass
        ):
            errors.append(
                f"{rel_path}: firmware readback and final verification "
                f"must produce {derived_result}"
            )
    return errors


def validate_healthy_setup_raw_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Healthy setup writes/readbacks must match their raw adapter sessions."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    required_events = {
        "pool-miner-lease-acquired",
        "pool-slot-lease-acquired",
        "pool-applied",
        "pool-readback-verified",
        "settings-miner-lease-acquired",
        "settings-slot-lease-acquired",
        "settings-applied",
        "settings-readback-verified",
        "resume",
        "mining-samples",
        "final-pause",
    }
    healthy_setup_markers = required_events - {"final-pause"}
    if (
        not declares_healthy_workflow_contract(fixture)
        and not healthy_setup_markers.intersection(events)
    ):
        return []
    missing_events = sorted(required_events - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete healthy setup contract; missing events: "
            f"{', '.join(missing_events)}"
        ]
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    errors = []

    def resolve(event_name, ref_field):
        event = events.get(event_name) or {}
        refs = event.get(ref_field)
        raw = (
            raw_by_ref.get(refs[0])
            if isinstance(refs, list) and len(refs) == 1
            else None
        )
        if not isinstance(raw, dict):
            errors.append(
                f"{rel_path}: healthy setup raw artifact for "
                f"'{event_name}' is required"
            )
            return event, {}
        if raw.get("observedAt") != event.get("timestamp"):
            errors.append(
                f"{rel_path}: healthy setup raw '{event_name}' time "
                "does not match the normalized event"
            )
        return event, raw

    pool_write, pool_write_raw = resolve("pool-applied", "rawCommandRefs")
    request = pool_write_raw.get("request") or {}
    response = pool_write_raw.get("response") or {}
    pool_write_checks = (
        (request.get("expectedIdentityManifest"),
         pool_write.get("expectedIdentityManifest"), "pool write identity"),
        (request.get("pools"), pool_write.get("expectedPools"), "pool write list"),
        (request.get("replacementMode"),
         pool_write.get("replacementMode"), "pool replacement mode"),
        (request.get("minerLeaseId"),
         pool_write.get("minerLeaseId"), "pool miner lease"),
        (request.get("slotLeaseId"),
         pool_write.get("slotLeaseId"), "pool slot lease"),
        (response.get("writeAcknowledged"),
         pool_write.get("writeAcknowledged"), "pool write acknowledgement"),
    )
    for raw_value, normalized_value, label in pool_write_checks:
        if raw_value != normalized_value:
            errors.append(
                f"{rel_path}: healthy setup raw {label} does not match "
                "the normalized event"
            )

    pool_read, pool_read_raw = resolve(
        "pool-readback-verified", "rawObservationRefs"
    )
    response = pool_read_raw.get("response") or {}
    if (
        response.get("identity") != pool_read.get("observedIdentity")
        or response.get("pools") != pool_read.get("observedPools")
        or pool_read.get("observedPools") != pool_read.get("expectedPools")
        or pool_read.get("poolConfigurationVerified") is not True
    ):
        errors.append(
            f"{rel_path}: healthy setup raw pool readback does not match "
            "the normalized verification"
        )
    pool_miner_acquired = events["pool-miner-lease-acquired"]
    pool_slot_acquired = events["pool-slot-lease-acquired"]
    if (
        pool_read.get("minerLeaseId") != pool_write.get("minerLeaseId")
        or pool_read.get("minerLeaseId")
        != pool_miner_acquired.get("minerLeaseId")
        or pool_read.get("minerLeaseId")
        != pool_slot_acquired.get("minerLeaseId")
        or pool_read.get("slotLeaseId") != pool_write.get("slotLeaseId")
        or pool_read.get("slotLeaseId")
        != pool_slot_acquired.get("slotLeaseId")
    ):
        errors.append(
            f"{rel_path}: healthy setup pool readback lease IDs must match "
            "the authorizing mutation and acquired leases"
        )

    settings_write, settings_write_raw = resolve(
        "settings-applied", "rawCommandRefs"
    )
    request = settings_write_raw.get("request") or {}
    response = settings_write_raw.get("response") or {}
    settings_write_checks = (
        (request.get("expectedIdentityManifest"),
         settings_write.get("expectedIdentityManifest"), "settings write identity"),
        (request.get("profileVersion"),
         settings_write.get("profileVersion"), "settings profile"),
        (request.get("settings"),
         settings_write.get("settings"), "settings write values"),
        (request.get("minerLeaseId"),
         settings_write.get("minerLeaseId"), "settings miner lease"),
        (request.get("slotLeaseId"),
         settings_write.get("slotLeaseId"), "settings slot lease"),
        (response.get("writeAcknowledged"), True, "settings acknowledgement"),
    )
    for raw_value, normalized_value, label in settings_write_checks:
        if raw_value != normalized_value:
            errors.append(
                f"{rel_path}: healthy setup raw {label} does not match "
                "the normalized event"
            )

    settings_read, settings_read_raw = resolve(
        "settings-readback-verified", "rawObservationRefs"
    )
    response = settings_read_raw.get("response") or {}
    if (
        response.get("identity") != settings_read.get("observedIdentity")
        or response.get("profileVersion") != settings_read.get("profileVersion")
        or response.get("settings") != settings_read.get("settings")
        or settings_read.get("settingsVerified") is not True
    ):
        errors.append(
            f"{rel_path}: healthy setup raw settings readback does not match "
            "the normalized verification"
        )
    settings_miner_acquired = events["settings-miner-lease-acquired"]
    settings_slot_acquired = events["settings-slot-lease-acquired"]
    if (
        settings_read.get("minerLeaseId")
        != settings_write.get("minerLeaseId")
        or settings_read.get("minerLeaseId")
        != settings_miner_acquired.get("minerLeaseId")
        or settings_read.get("minerLeaseId")
        != settings_slot_acquired.get("minerLeaseId")
        or settings_read.get("slotLeaseId")
        != settings_write.get("slotLeaseId")
        or settings_read.get("slotLeaseId")
        != settings_slot_acquired.get("slotLeaseId")
    ):
        errors.append(
            f"{rel_path}: healthy setup settings readback lease IDs must "
            "match the authorizing mutation and acquired leases"
        )

    for event_name, command, result_field in (
        ("resume", "resume", "resumeAcknowledged"),
        ("final-pause", "pause", "pauseCommanded"),
    ):
        event, raw = resolve(event_name, "rawCommandRefs")
        request = raw.get("request") or {}
        response = raw.get("response") or {}
        if (
            request.get("command") != command
            or request.get("expectedIdentityManifest")
            != event.get("expectedIdentityManifest")
            or request.get("minerLeaseId") != event.get("minerLeaseId")
            or request.get("slotLeaseId") != event.get("slotLeaseId")
            or response.get("acknowledged") != event.get(result_field)
        ):
            errors.append(
                f"{rel_path}: healthy setup raw {event_name} response does "
                "not match the normalized event"
            )

    resume = events.get("resume") or {}
    resume_readback, resume_raw = resolve(
        "resume-readback-verified", "rawObservationRefs"
    )
    resume_status = resume_raw.get("minerStatus")
    raw_hashrate = (
        f"{resume_status.get('hashrate_ths'):g} TH/s"
        if isinstance(resume_status, dict)
        and isinstance(resume_status.get("hashrate_ths"), (int, float))
        and not isinstance(resume_status.get("hashrate_ths"), bool)
        else None
    )
    raw_power = (
        f"{resume_status.get('power_w'):g} W"
        if isinstance(resume_status, dict)
        and isinstance(resume_status.get("power_w"), (int, float))
        and not isinstance(resume_status.get("power_w"), bool)
        else None
    )
    if (
        not isinstance(resume_status, dict)
        or resume_raw.get("identity")
        != resume_readback.get("observedIdentity")
        or resume_readback.get("observedIdentity")
        != resume_readback.get("expectedIdentityManifest")
        or resume_readback.get("expectedIdentityManifest")
        != resume.get("expectedIdentityManifest")
        or resume_readback.get("minerLeaseId") != resume.get("minerLeaseId")
        or resume_readback.get("slotLeaseId") != resume.get("slotLeaseId")
        or raw_hashrate != resume_readback.get("hashrate")
        or raw_power != resume_readback.get("power")
        or resume_status.get("temperature_c")
        != resume_readback.get("temperature")
        or resume_status.get("isMining")
        != resume_readback.get("isMining")
        or resume_status.get("isPaused")
        != resume_readback.get("isPaused")
        or resume_readback.get("resumeVerified") is not True
    ):
        errors.append(
            f"{rel_path}: healthy resume raw readback does not match "
            "the verified normalized gate"
        )
    return errors


def validate_report_source_raw_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Pass/fail reports must be reproducible from their frozen raw evidence."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    required_events = {
        "run-started",
        "stabilization-completed",
        "timed-test-sampling",
        "samples-collected",
        "report-generation",
        "pass-report-rendered",
        "fail-run-frozen",
        "fail-report-rendered",
    }
    report_markers = {
        "report-generation",
        "pass-report-rendered",
        "fail-report-rendered",
    }
    if not report_markers.intersection(events):
        return []
    missing_events = sorted(required_events - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete pass/fail report contract; missing events: "
            f"{', '.join(missing_events)}"
        ]
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    errors = []
    run_started = events.get("run-started") or {}
    stabilization = events.get("stabilization-completed") or {}
    stabilization_refs = stabilization.get("rawObservationRefs")
    stabilization_raw = (
        raw_by_ref.get(stabilization_refs[0])
        if isinstance(stabilization_refs, list)
        and len(stabilization_refs) == 1
        else None
    )
    stabilization_status = (
        stabilization_raw.get("minerStatus")
        if isinstance(stabilization_raw, dict)
        else None
    )
    stabilization_boards = (
        stabilization_status.get("boardAsicCounts")
        if isinstance(stabilization_status, dict)
        else None
    )
    stabilization_shares = (
        stabilization_status.get("shares")
        if isinstance(stabilization_status, dict)
        else None
    )
    stabilization_hashrate = parse_numeric_measurement(
        stabilization_status.get("hashrate")
        if isinstance(stabilization_status, dict)
        else None,
        " TH/s",
    )
    stabilization_power = parse_numeric_measurement(
        stabilization_status.get("power")
        if isinstance(stabilization_status, dict)
        else None,
        " W",
    )
    stabilization_healthy = (
        isinstance(stabilization_status, dict)
        and stabilization_raw.get("observedAt")
        == stabilization.get("timestamp")
        and stabilization_status.get("isMining") is True
        and isinstance(stabilization_boards, list)
        and len(stabilization_boards) == 3
        and all(
            isinstance(count, int)
            and not isinstance(count, bool)
            and count > 0
            for count in stabilization_boards
        )
        and stabilization_status.get("faults") == []
        and isinstance(stabilization_shares, dict)
        and stabilization_shares.get("rejected") == 0
        and stabilization_hashrate is not None
        and stabilization_hashrate > 0
        and stabilization_power is not None
        and stabilization_power > 0
    )
    if (
        stabilization.get("healthy") is not stabilization_healthy
        or not stabilization_healthy
    ):
        errors.append(
            f"{rel_path}: stabilization-completed healthy must derive "
            "from its raw pre-test readiness evidence"
        )
    sampling = events.get("timed-test-sampling") or {}
    frozen = events.get("samples-collected") or {}
    generation = events.get("report-generation") or {}
    samples = frozen.get("samples")
    sampling_start = RELATIVE_TIMESTAMP_RE.fullmatch(
        sampling.get("timestamp") or ""
    )
    sample_count = sampling.get("sampleCount")
    sample_interval = sampling.get("sampleIntervalSeconds")
    sample_seconds = []
    if isinstance(samples, list):
        for sample in samples:
            match = RELATIVE_TIMESTAMP_RE.fullmatch(
                (sample or {}).get("t") or ""
            )
            if match:
                sample_seconds.append(int(match.group(1)))
    cadence_valid = (
        sampling_start is not None
        and isinstance(sample_count, int)
        and not isinstance(sample_count, bool)
        and sample_count == 30
        and isinstance(sample_interval, int)
        and not isinstance(sample_interval, bool)
        and sample_interval == 60
        and sample_count * sample_interval == 1800
        and isinstance(samples, list)
        and len(samples) == sample_count
        and sample_seconds
        == [
            int(sampling_start.group(1)) + sample_interval * minute
            for minute in range(1, sample_count + 1)
        ]
        and frozen.get("timestamp") == f"+{sample_seconds[-1]}s"
    )
    if not cadence_valid:
        errors.append(
            f"{rel_path}: PASS report samples must contain 30 one-minute "
            "observations covering the full 30-minute timed test"
        )
    pass_report = events.get("pass-report-rendered") or {}
    originating_run_id = run_started.get("runId")
    originating_profile = run_started.get("profileVersion")
    if (
        not isinstance(originating_run_id, str)
        or not originating_run_id.strip()
        or not isinstance(originating_profile, str)
        or not originating_profile.strip()
        or pass_report.get("runId") != originating_run_id
        or pass_report.get("profileVersion") != originating_profile
        or frozen.get("profileVersion") != originating_profile
        or generation.get("profileVersion") != originating_profile
    ):
        errors.append(
            f"{rel_path}: PASS report must retain the started runId "
            "and profileVersion"
        )
    pass_refs = pass_report.get("rawEvidenceRefs")
    pass_raw = (
        raw_by_ref.get(pass_refs[0])
        if isinstance(pass_refs, list) and len(pass_refs) == 1
        else None
    )
    status = pass_raw.get("minerStatus") if isinstance(pass_raw, dict) else None
    if not isinstance(status, dict):
        errors.append(f"{rel_path}: PASS report raw sample evidence is required")
    else:
        samples = frozen.get("samples")
        raw_hashrates = status.get("hashrateSamplesThs")
        raw_powers = status.get("powerSamplesWatts")
        raw_temperatures = status.get("temperatureSamplesC")
        raw_boards = status.get("boardAsicCounts")
        shares = status.get("shares") or {}
        normalized_hashrates = []
        normalized_powers = []
        try:
            for sample in samples or []:
                hashrate_text = str((sample or {}).get("hashrate", ""))
                power_text = str((sample or {}).get("power", ""))
                if not hashrate_text.endswith(" TH/s") or not power_text.endswith(" W"):
                    raise ValueError
                normalized_hashrates.append(float(hashrate_text[:-5]))
                normalized_powers.append(float(power_text[:-2]))
        except (TypeError, ValueError):
            normalized_hashrates = []
            normalized_powers = []
        if (
            raw_hashrates != normalized_hashrates
            or raw_powers != normalized_powers
            or raw_temperatures
            != [sample.get("temperature") for sample in samples or []]
        ):
            errors.append(
                f"{rel_path}: PASS report raw samples do not match "
                "the frozen normalized inputs"
            )
        if (
            pass_raw.get("runId") != pass_report.get("runId")
            or pass_raw.get("runId") != originating_run_id
            or pass_raw.get("observedAt") != frozen.get("timestamp")
        ):
            errors.append(
                f"{rel_path}: PASS report raw run/time does not match "
                "the frozen inputs"
            )
        if (
            not isinstance(raw_hashrates, list)
            or not raw_hashrates
            or not isinstance(raw_powers, list)
            or not raw_powers
            or not isinstance(raw_temperatures, list)
            or not raw_temperatures
            or not isinstance(raw_boards, list)
            or not raw_boards
        ):
            errors.append(
                f"{rel_path}: PASS report raw numeric series are required"
            )
        else:
            derived = {
                "averageHashrate":
                    f"{sum(raw_hashrates) / len(raw_hashrates):.3f} TH/s",
                "averagePower":
                    f"{sum(raw_powers) / len(raw_powers):.1f} W",
                "boardCount": len(raw_boards),
                "chipCount": sum(raw_boards),
                "finalHashrate": f"{raw_hashrates[-1]:g} TH/s",
                "finalPower": f"{raw_powers[-1]:g} W",
                "finalTemperature": f"{raw_temperatures[-1]:g} C",
                "maximumTemperature": f"{max(raw_temperatures):g} C",
                "shareCount": shares.get("accepted"),
            }
            for field, expected in derived.items():
                if (
                    frozen.get(field) != expected
                    or (field in pass_report and pass_report.get(field) != expected)
                ):
                    errors.append(
                        f"{rel_path}: PASS report {field} is not derived "
                        "from raw evidence"
                    )
            expected_lines = [
                "ASIC Testbench Report",
                f"Run: {pass_report.get('runId')}",
                f"Profile: {pass_report.get('profileVersion')}",
                "Result: PASS",
                f"Boards: {derived['boardCount']}",
                f"Chips: {derived['chipCount']}",
                f"Average hashrate: {derived['averageHashrate']}",
                f"Average power: {derived['averagePower']}",
                f"Maximum temperature: {derived['maximumTemperature']}",
                f"Final hashrate: {derived['finalHashrate']}",
                f"Final power: {derived['finalPower']}",
                f"Final temperature: {derived['finalTemperature']}",
                f"Shares accepted: {derived['shareCount']}",
            ]
            expected_report = pass_report.get("expectedReport") or {}
            pdf = expected_report.get("pdf") or {}
            if (
                expected_report.get("text") != expected_lines
                or pdf.get("embeddedSummary") != expected_lines
                or pdf.get("pages") != 1
                or pdf.get("title")
                != f"ASIC Testbench Report {pass_report.get('runId')}"
            ):
                errors.append(
                    f"{rel_path}: PASS rendered report does not match "
                    "raw-derived fields"
                )
            normalized = fixture.get("normalizedResults") or {}
            for field in (
                "averageHashrate",
                "averagePower",
                "finalHashrate",
                "finalPower",
                "finalTemperature",
                "maximumTemperature",
            ):
                if normalized.get(field) != derived[field]:
                    errors.append(
                        f"{rel_path}: normalizedResults.{field} is not "
                        "derived from raw report evidence"
                    )

    fail_frozen = events.get("fail-run-frozen") or {}
    fail_report = events.get("fail-report-rendered") or {}
    fail_refs = fail_report.get("rawEvidenceRefs")
    if not isinstance(fail_refs, list) or len(fail_refs) != 2:
        errors.append(f"{rel_path}: FAIL report requires both raw artifacts")
        return errors
    chain_raw = raw_by_ref.get(fail_refs[0])
    log_raw = raw_by_ref.get(fail_refs[1])
    chain_status = (
        chain_raw.get("minerStatus") if isinstance(chain_raw, dict) else None
    )
    if not isinstance(chain_status, dict) or not isinstance(log_raw, dict):
        errors.append(f"{rel_path}: FAIL report raw fault evidence is required")
        return errors
    faults = chain_status.get("faults")
    chains = chain_status.get("chains")
    if not isinstance(faults, list) or len(faults) != 1:
        errors.append(f"{rel_path}: FAIL report raw fault is required")
        return errors
    raw_fault = faults[0]
    normalized_fault = {
        "failedChain": raw_fault.get("chain"),
        "faultCode": raw_fault.get("code"),
        "vendorCode": raw_fault.get("vendorCode"),
    }
    if (
        fail_frozen.get("normalizedFaults") != [normalized_fault]
        or fail_report.get("normalizedFaults") != [normalized_fault]
    ):
        errors.append(
            f"{rel_path}: FAIL report normalized fault does not match raw evidence"
        )
    failed_chain = next(
        (
            chain for chain in chains or []
            if isinstance(chain, dict)
            and chain.get("chain") == raw_fault.get("chain")
        ),
        None,
    )
    log_text = "\n".join(log_raw.get("lines") or [])
    if (
        not isinstance(failed_chain, dict)
        or failed_chain.get("status") != "failed"
        or failed_chain.get("asicCount") != 0
        or fail_frozen.get("runId") != fail_report.get("runId")
        or fail_frozen.get("profileVersion")
        != fail_report.get("profileVersion")
        or fail_report.get("profileVersion") != originating_profile
        or chain_raw.get("runId") != fail_report.get("runId")
        or log_raw.get("runId") != fail_report.get("runId")
        or chain_raw.get("observedAt") != fail_frozen.get("timestamp")
        or log_raw.get("observedAt") != fail_frozen.get("timestamp")
        or raw_fault.get("vendorCode") not in log_text
    ):
        errors.append(
            f"{rel_path}: FAIL report raw artifacts do not support "
            "the normalized failure"
        )
    expected_lines = [
        "ASIC Testbench Report",
        f"Run: {fail_report.get('runId')}",
        f"Profile: {fail_report.get('profileVersion')}",
        "Result: FAIL",
        f"Fault: {normalized_fault['faultCode']}",
        f"Chain: {normalized_fault['failedChain']}",
        f"Vendor code: {normalized_fault['vendorCode']}",
        f"Raw evidence: {len(fail_refs)} referenced artifacts",
    ]
    expected_report = fail_report.get("expectedReport") or {}
    pdf = expected_report.get("pdf") or {}
    if (
        expected_report.get("text") != expected_lines
        or pdf.get("embeddedSummary") != expected_lines
        or pdf.get("pages") != 1
        or pdf.get("title")
        != f"ASIC Testbench Report {fail_report.get('runId')}"
    ):
        errors.append(
            f"{rel_path}: FAIL rendered report does not match raw-derived fields"
        )
    generation = events.get("report-generation") or {}
    frozen_inputs_valid = (
        generation.get("inputsFrozen") is True
        and generation.get("reportDeterministic") is True
        and frozen.get("reportDeterministic") is True
        and fail_frozen.get("inputsFrozen") is True
        and pass_report.get("renderedFromFrozenInputs") is True
        and fail_report.get("renderedFromFrozenInputs") is True
    )
    if not frozen_inputs_valid:
        errors.append(
            f"{rel_path}: PASS and FAIL reports must preserve frozen "
            "deterministic inputs through rendering"
        )
    report_stage_results_valid = (
        frozen.get("result") == "PASS"
        and pass_report.get("result") == "PASS"
        and fail_frozen.get("result") == "FAIL"
        and fail_report.get("result") == "FAIL"
    )
    if not report_stage_results_valid:
        errors.append(
            f"{rel_path}: report stage results must preserve their "
            "raw-derived PASS and FAIL verdicts"
        )
    report_evidence_valid = not errors
    normalized = fixture.get("normalizedResults") or {}
    derived_report_flags = {
        "passReportCovered": report_evidence_valid,
        "failReportCovered": report_evidence_valid,
        "reportDeterministic": report_evidence_valid,
    }
    for field, expected in derived_report_flags.items():
        if normalized.get(field) is not expected:
            errors.append(
                f"{rel_path}: normalizedResults.{field} contradicts "
                "the validated report artifacts"
            )
    derived_pass = report_evidence_valid
    derived_result = "PASS" if derived_pass else "FAIL"
    if (
        fixture.get("expectedResult") != derived_result
        or normalized.get("result") != derived_result
        or normalized.get("pass") is not derived_pass
    ):
        errors.append(
            f"{rel_path}: raw-backed report contracts must produce "
            f"{derived_result}"
        )
    return errors


def validate_dead_chip_raw_evidence(fixture: dict, rel_path: str) -> list:
    """Per-chain chip-count contracts are detected from their replay shape."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    chip_markers = {
        "chip-count-readback",
        "chip-mismatch-identified",
        "one-chain-below-expected",
        "marginal-chip-indicator",
        "profile-dependent-threshold",
        "immediate-report",
        "tolerance-accepted",
    }
    if not chip_markers.intersection(events):
        return []
    required_events = {
        "chip-count-readback",
        "chip-mismatch-identified",
        "one-chain-below-expected",
        "marginal-chip-indicator",
        "profile-dependent-threshold",
    }
    threshold = events.get("profile-dependent-threshold") or {}
    if threshold.get("pass") is True:
        required_events.add("tolerance-accepted")
    elif threshold.get("pass") is False:
        required_events.add("immediate-report")
    missing_events = sorted(required_events - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete chip-count contract; missing events: "
            f"{', '.join(missing_events)}"
        ]
    readback = events.get("chip-count-readback")
    if not isinstance(readback, dict) or "perChainChips" not in readback:
        return [
            f"{rel_path}: chip-count-readback requires perChainChips"
        ]
    refs = readback.get("rawObservationRefs")
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    raw = (
        raw_by_ref.get(refs[0])
        if isinstance(refs, list) and len(refs) == 1
        else None
    )
    status = raw.get("minerStatus") if isinstance(raw, dict) else None
    chains = status.get("chains") if isinstance(status, dict) else None
    if not isinstance(chains, list) or not chains:
        return [f"{rel_path}: dead-chip raw chain status is required"]
    if any(
        not isinstance(chain, dict)
        or not isinstance(chain.get("chainId"), int)
        or isinstance(chain.get("chainId"), bool)
        or not isinstance(chain.get("chipCount"), int)
        or isinstance(chain.get("chipCount"), bool)
        for chain in chains
    ):
        return [f"{rel_path}: dead-chip raw chain fields must be integers"]

    ordered = sorted(chains, key=lambda chain: chain["chainId"])
    raw_counts = [chain["chipCount"] for chain in ordered]
    errors = []
    if [chain["chainId"] for chain in ordered] != list(range(len(ordered))):
        errors.append(f"{rel_path}: dead-chip raw chain IDs must be contiguous")
    if raw_counts != readback.get("perChainChips"):
        errors.append(
            f"{rel_path}: dead-chip raw per-chain counts do not match "
            "the normalized readback"
        )
    normalized = fixture.get("normalizedResults") or {}
    if len(raw_counts) != normalized.get("boardCount"):
        errors.append(
            f"{rel_path}: dead-chip raw chain count does not match "
            "normalizedResults.boardCount"
        )
    if min(raw_counts) != normalized.get("actualChipCount"):
        errors.append(
            f"{rel_path}: dead-chip raw minimum count does not match "
            "normalizedResults.actualChipCount"
        )
    threshold = events.get("profile-dependent-threshold")
    if not isinstance(threshold, dict):
        return [
            f"{rel_path}: dead-chip contract requires "
            "profile-dependent-threshold"
        ]
    expected = threshold.get("expectedChipCount")
    allowed = threshold.get("allowedMissingChipsPerChain")
    minimum = threshold.get("minimumPassingChipsPerChain")
    profile_version = threshold.get("profileVersion")
    valid_threshold = (
        isinstance(expected, int)
        and not isinstance(expected, bool)
        and expected > 0
        and isinstance(allowed, int)
        and not isinstance(allowed, bool)
        and allowed >= 0
        and isinstance(minimum, int)
        and not isinstance(minimum, bool)
        and minimum == expected - allowed
        and isinstance(profile_version, str)
        and bool(profile_version.strip())
    )
    if not valid_threshold:
        errors.append(
            f"{rel_path}: dead-chip profile threshold is inconsistent"
        )
    else:
        passed = min(raw_counts) >= minimum
        expected_result = "PASS" if passed else "FAIL"
        mismatch = events.get("chip-mismatch-identified") or {}
        below = events.get("one-chain-below-expected") or {}
        marginal = events.get("marginal-chip-indicator") or {}
        below_expected = [
            chain for chain in ordered
            if chain["chipCount"] < expected
        ]
        affected_chain = (
            below_expected[0]["chainId"]
            if len(below_expected) == 1
            else None
        )
        if (
            mismatch.get("actualChipCount") != sum(raw_counts)
            or mismatch.get("chipCount") != sum(raw_counts)
            or mismatch.get("boardCount") != len(raw_counts)
            or mismatch.get("expectedChipCount")
            != expected * len(raw_counts)
        ):
            errors.append(
                f"{rel_path}: chip-mismatch projection contradicts "
                "the ordered raw chain counts"
            )
        if (
            len(below_expected) != 1
            or below.get("actualChipCount") != min(raw_counts)
            or below.get("affectedChain") != affected_chain
            or below.get("expectedChipCount") != expected
        ):
            errors.append(
                f"{rel_path}: one-chain-below-expected projection "
                "contradicts the ordered raw chain counts"
            )
        indicator_prefix = (
            "within-profile-tolerance" if passed else "below-threshold"
        )
        if (
            marginal.get("chipStatus") != "marginal"
            or marginal.get("thresholdIsProfileData") is not True
            or not isinstance(marginal.get("indicator"), str)
            or not marginal.get("indicator").startswith(indicator_prefix)
        ):
            errors.append(
                f"{rel_path}: marginal-chip indicator metadata "
                "contradicts the raw/profile-derived outcome"
            )
        derived_fields = {
            "actualChipCount": min(raw_counts),
            "allowedMissingChipsPerChain": allowed,
            "expectedChipCount": expected,
            "minimumPassingChipsPerChain": minimum,
            "profileVersion": profile_version,
        }
        for field, value in derived_fields.items():
            if threshold.get(field) != value:
                errors.append(
                    f"{rel_path}: profile-dependent-threshold.{field} "
                    "contradicts the raw/profile evidence"
                )
            if normalized.get(field) != value:
                errors.append(
                    f"{rel_path}: normalizedResults.{field} contradicts "
                    "profile-dependent-threshold"
                )
        if threshold.get("pass") is not passed:
            errors.append(
                f"{rel_path}: profile-dependent-threshold.pass contradicts "
                "the raw chip counts"
            )
        if (
            normalized.get("pass") is not passed
            or normalized.get("result") != expected_result
            or fixture.get("expectedResult") != expected_result
        ):
            errors.append(
                f"{rel_path}: dead-chip threshold does not support "
                "the normalized result"
            )
        terminal_name = (
            "tolerance-accepted" if passed else "immediate-report"
        )
        opposite_name = (
            "immediate-report" if passed else "tolerance-accepted"
        )
        terminal = events.get(terminal_name) or {}
        terminal_valid = terminal.get("pass") is passed
        if passed:
            terminal_valid = (
                terminal_valid
                and terminal.get("profileVersion") == profile_version
                and isinstance(terminal.get("policyOutcome"), str)
                and terminal.get("policyOutcome") == threshold.get(
                    "policyOutcome"
                )
                and terminal.get("policyOutcome").startswith(expected_result)
            )
        else:
            terminal_valid = (
                terminal_valid
                and terminal.get("immediateReportIssued") is True
                and terminal.get("profileVersion") == profile_version
                and isinstance(terminal.get("failureReason"), str)
                and terminal.get("failureReason")
                == threshold.get("failureReason")
            )
        if opposite_name in events or not terminal_valid:
            errors.append(
                f"{rel_path}: dead-chip {terminal_name} contradicts "
                "the raw/profile-derived terminal outcome"
            )
        if (
            not passed
            and normalized.get("failureReason")
            != threshold.get("failureReason")
        ):
            errors.append(
                f"{rel_path}: normalized dead-chip failureReason contradicts "
                "the raw/profile-derived terminal reason"
            )
    return errors


def validate_control_session_raw_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Successful and blocked resume outcomes must decode from raw responses."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    success_events = {
        "resume-command",
        "resume-success",
        "mining-evidence",
        "final-pause",
    }
    blocked_events = {
        "resume-command-sent",
        "resume-acknowledged",
        "repeated-pause-readback",
        "no-rise-in-hashrate",
        "no-rise-in-power",
        "resume-blocked",
        "final-pause",
    }
    success_markers = success_events - {"final-pause"}
    blocked_markers = blocked_events - {"final-pause"}
    has_success_marker = bool(success_markers.intersection(events))
    has_blocked_marker = bool(blocked_markers.intersection(events))
    if has_success_marker and has_blocked_marker:
        return [f"{rel_path}: resume-control workflow mode is ambiguous"]
    if has_success_marker:
        missing_events = sorted(success_events - set(events))
        if missing_events:
            return [
                f"{rel_path}: incomplete successful resume-control contract; "
                f"missing events: {', '.join(missing_events)}"
            ]
        mode = "success"
        contract = {
            "refEvent": "resume-command",
            "commandEvent": "resume-command",
            "ackEvent": "resume-success",
            "rawAckEvent": "resume-success",
        }
    elif has_blocked_marker:
        missing_events = sorted(blocked_events - set(events))
        if missing_events:
            return [
                f"{rel_path}: incomplete blocked resume-control contract; "
                f"missing events: {', '.join(missing_events)}"
            ]
        mode = "blocked"
        contract = {
            "refEvent": "resume-command-sent",
            "commandEvent": "resume-command-sent",
            "ackEvent": "resume-acknowledged",
            "rawAckEvent": "resume-acknowledged",
        }
    else:
        return []
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    command = events.get(contract["refEvent"]) or {}
    refs = command.get("rawCommandRefs")
    raw = (
        raw_by_ref.get(refs[0])
        if isinstance(refs, list) and len(refs) == 1
        else None
    )
    responses = raw.get("responses") if isinstance(raw, dict) else None
    if not isinstance(responses, list):
        return [f"{rel_path}: control raw responses are required"]
    response_by_event = {
        response.get("event"): response.get("body") or {}
        for response in responses if isinstance(response, dict)
    }
    errors = []

    def compare(raw_value, normalized_value, label):
        if raw_value != normalized_value:
            errors.append(
                f"{rel_path}: control raw {label} does not match "
                "the normalized event"
            )

    initial_raw = response_by_event.get("paused-state-readback") or {}
    initial = events.get("paused-state-readback") or {}
    for field in ("hashrate", "isPaused", "power"):
        compare(initial_raw.get(field), initial.get(field), f"initial {field}")

    command_raw = response_by_event.get(contract["commandEvent"]) or {}
    compare(command_raw.get("command"), command.get("command"), "resume command")
    compare(
        command_raw.get("accepted"),
        command.get("sent"),
        "resume command acceptance",
    )
    compare(
        command_raw.get("accepted"),
        command.get("passed"),
        "resume command passed state",
    )
    ack_raw = response_by_event.get(contract["rawAckEvent"]) or {}
    ack = events.get(contract["ackEvent"]) or {}
    compare(
        ack_raw.get("resumeAcknowledged"),
        ack.get("resumeAcknowledged"),
        "resume acknowledgement",
    )
    if mode == "blocked":
        compare(
            ack_raw.get("resumeAcknowledged"),
            command.get("resumeAcknowledged"),
            "resume command acknowledgement",
        )
    final_raw = response_by_event.get("final-pause") or {}
    final_event = events.get("final-pause") or {}
    compare(final_raw.get("command"), "pause", "final pause command")
    compare(
        final_raw.get("accepted"),
        final_event.get("pauseCommanded"),
        "final pause acceptance",
    )

    normalized = fixture.get("normalizedResults") or {}
    if mode == "success":
        miner_acquired = events.get("miner-lease-acquired") or {}
        slot_acquired = events.get("slot-lease-acquired") or {}
        for evidence_name in ("resume-success", "mining-evidence"):
            evidence = events.get(evidence_name) or {}
            if (
                evidence.get("minerLeaseId")
                != command.get("minerLeaseId")
                or evidence.get("minerLeaseId")
                != miner_acquired.get("minerLeaseId")
                or evidence.get("minerLeaseId")
                != slot_acquired.get("minerLeaseId")
                or evidence.get("slotLeaseId")
                != command.get("slotLeaseId")
                or evidence.get("slotLeaseId")
                != slot_acquired.get("slotLeaseId")
            ):
                errors.append(
                    f"{rel_path}: successful resume {evidence_name} lease "
                    "IDs must match the authorizing command and acquisitions"
                )
        mining_raw = response_by_event.get("mining-evidence") or {}
        mining = events.get("mining-evidence") or {}
        compare(
            mining_raw.get("hashrate"),
            mining.get("postResumeHashrate"),
            "post-resume hashrate",
        )
        compare(
            mining_raw.get("power"),
            mining.get("postResumePower"),
            "post-resume power",
        )
        raw_hashrate = parse_numeric_measurement(
            mining_raw.get("hashrate"), " TH/s"
        )
        raw_power = parse_numeric_measurement(
            mining_raw.get("power"), " W"
        )
        positive_telemetry = (
            raw_hashrate is not None
            and raw_hashrate > 0
            and raw_power is not None
            and raw_power > 0
        )
        explicit_mining_state = (
            mining_raw.get("isMining") is True
            or mining_raw.get("state") == "mining"
        )
        if not positive_telemetry and not explicit_mining_state:
            errors.append(
                f"{rel_path}: successful resume requires positive raw mining "
                "telemetry or an explicit mining state"
            )
        if (
            mining_raw.get("isPaused") is not False
            or ack_raw.get("resumeAcknowledged") is not True
            or normalized.get("resumeSuccessful") is not True
            or normalized.get("minerSubsequentlyMined") is not True
        ):
            errors.append(
                f"{rel_path}: successful resume raw state does not support "
                "the normalized PASS outcome"
            )
    else:
        repeated_raw = response_by_event.get("repeated-pause-readback") or {}
        repeated = events.get("repeated-pause-readback") or {}
        compare(
            repeated_raw.get("isPaused"),
            repeated.get("isPaused"),
            "repeated pause state",
        )
        compare(
            repeated_raw.get("readbacks"),
            repeated.get("readbacks"),
            "repeated pause count",
        )
        repeated_verified = (
            repeated_raw.get("isPaused") is True
            and isinstance(repeated_raw.get("readbacks"), int)
            and not isinstance(repeated_raw.get("readbacks"), bool)
            and repeated_raw.get("readbacks") > 0
        )
        compare(
            repeated_verified,
            repeated.get("verified"),
            "repeated pause verified state",
        )
        telemetry = response_by_event.get("no-rise-telemetry") or {}
        no_hashrate = events.get("no-rise-in-hashrate") or {}
        no_power = events.get("no-rise-in-power") or {}
        compare(
            telemetry.get("hashrate"),
            no_hashrate.get("postResumeHashrate"),
            "no-rise hashrate",
        )
        compare(
            telemetry.get("power"),
            no_power.get("postResumePower"),
            "no-rise power",
        )
        initial_hashrate = parse_numeric_measurement(
            initial_raw.get("hashrate"), " TH/s"
        )
        initial_power = parse_numeric_measurement(
            initial_raw.get("power"), " W"
        )
        post_hashrate = parse_numeric_measurement(
            telemetry.get("hashrate"), " TH/s"
        )
        post_power = parse_numeric_measurement(
            telemetry.get("power"), " W"
        )
        hashrate_did_not_increase = (
            initial_hashrate is not None
            and initial_hashrate >= 0
            and post_hashrate is not None
            and post_hashrate >= 0
            and post_hashrate <= initial_hashrate
        )
        power_non_zero = post_power is not None and post_power > 0
        terminal = events.get("resume-blocked") or {}
        terminal_valid = (
            terminal.get("classification") == "BLOCKED"
            and terminal.get("reason")
            == "resume did not take effect (synthetic)"
        )
        if not terminal_valid:
            errors.append(
                f"{rel_path}: blocked resume terminal event must match "
                "the raw-derived resume failure"
            )
        if (
            initial_hashrate != 0
            or initial_power != 0
            or post_power is None
            or post_power < 0
            or repeated_raw.get("isPaused") is not True
            or not repeated_verified
            or no_hashrate.get("hashrateDidNotIncrease")
            is not hashrate_did_not_increase
            or no_power.get("powerNonZero") is not power_non_zero
            or normalized.get("resumeAcknowledged") is not True
            or normalized.get("hashrateDidNotIncrease")
            is not hashrate_did_not_increase
            or not hashrate_did_not_increase
            or power_non_zero
        ):
            errors.append(
                f"{rel_path}: blocked resume raw state does not support "
                "the normalized BLOCKED outcome"
            )
    derived_result = "PASS" if mode == "success" else "BLOCKED"
    derived_pass = mode == "success"
    if (
        fixture.get("expectedResult") != derived_result
        or normalized.get("result") != derived_result
        or normalized.get("pass") is not derived_pass
    ):
        errors.append(
            f"{rel_path}: control raw terminal state must produce "
            f"{derived_result}"
        )
    return errors


def validate_failed_pause_raw_evidence(
    fixture: dict, rel_path: str
) -> list:
    """The failed-pause safety result must decode from its raw control session."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    required_events = {
        "miner-lease-acquired",
        "slot-lease-acquired",
        "pause-command",
        "pause-acknowledged",
        "post-pause-readback",
        "non-zero-hashrate",
        "non-zero-power",
        "loss-of-reachability",
        "safety-attention-required",
        "final-pause-not-sent",
    }
    failed_pause_markers = {
        "post-pause-readback",
        "non-zero-hashrate",
        "non-zero-power",
        "loss-of-reachability",
    }
    if not failed_pause_markers.intersection(events):
        return []
    missing_events = sorted(required_events - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete failed-pause contract; missing events: "
            f"{', '.join(missing_events)}"
        ]
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    command = events.get("pause-command") or {}
    refs = command.get("rawCommandRefs")
    raw = (
        raw_by_ref.get(refs[0])
        if isinstance(refs, list) and len(refs) == 1
        else None
    )
    responses = raw.get("responses") if isinstance(raw, dict) else None
    if not isinstance(responses, list):
        return [f"{rel_path}: failed-pause raw responses are required"]
    response_by_event = {
        response.get("event"): response.get("body") or {}
        for response in responses if isinstance(response, dict)
    }
    errors = []
    miner_acquired = events.get("miner-lease-acquired") or {}
    slot_acquired = events.get("slot-lease-acquired") or {}
    miner_lease_id = command.get("minerLeaseId")
    slot_lease_id = command.get("slotLeaseId")
    lease_evidence_names = (
        "pause-acknowledged",
        "post-pause-readback",
        "non-zero-hashrate",
        "non-zero-power",
        "loss-of-reachability",
    )
    if (
        miner_acquired.get("minerLeaseId") != miner_lease_id
        or slot_acquired.get("minerLeaseId") != miner_lease_id
        or slot_acquired.get("slotLeaseId") != slot_lease_id
        or any(
            (events.get(name) or {}).get("minerLeaseId")
            != miner_lease_id
            or (events.get(name) or {}).get("slotLeaseId")
            != slot_lease_id
            for name in lease_evidence_names
        )
    ):
        errors.append(
            f"{rel_path}: failed-pause acknowledgement and safety evidence "
            "lease IDs must match the pause command and acquisitions"
        )
    command_raw = response_by_event.get("pause-command") or {}
    acknowledged = response_by_event.get("pause-acknowledged") or {}
    readback = response_by_event.get("post-pause-readback") or {}
    telemetry = response_by_event.get("non-zero-telemetry") or {}
    network = response_by_event.get("loss-of-reachability") or {}
    checks = (
        (
            command_raw.get("command"),
            command.get("command"),
            "pause command name",
        ),
        (
            command_raw.get("command"),
            "pause",
            "raw pause command name",
        ),
        (
            command_raw.get("accepted"),
            command.get("sent"),
            "pause command acceptance",
        ),
        (
            command_raw.get("accepted"),
            command.get("passed"),
            "pause command passed state",
        ),
        (
            acknowledged.get("acknowledged"),
            (events.get("pause-acknowledged") or {}).get("acknowledged"),
            "pause acknowledgement",
        ),
        (
            acknowledged.get("isPaused"),
            (events.get("pause-acknowledged") or {}).get("isPaused"),
            "acknowledged pause state",
        ),
        (
            readback.get("isPaused"),
            (events.get("post-pause-readback") or {}).get("isPaused"),
            "pause readback state",
        ),
        (
            readback.get("reachable"),
            (events.get("post-pause-readback") or {}).get("reachable"),
            "pause readback reachability",
        ),
        (
            telemetry.get("hashrate"),
            (events.get("non-zero-hashrate") or {}).get("postPauseHashrate"),
            "post-pause hashrate",
        ),
        (
            telemetry.get("power"),
            (events.get("non-zero-power") or {}).get("postPausePower"),
            "post-pause power",
        ),
        (
            network.get("reachable"),
            (events.get("loss-of-reachability") or {}).get("reachable"),
            "loss-of-reachability state",
        ),
        (
            network.get("error"),
            (events.get("loss-of-reachability") or {}).get("vendorMessage"),
            "loss-of-reachability error",
        ),
    )
    for raw_value, normalized_value, label in checks:
        if raw_value != normalized_value:
            errors.append(
                f"{rel_path}: failed-pause raw {label} does not match "
                "the normalized event"
            )
    raw_hashrate = parse_numeric_measurement(
        telemetry.get("hashrate"), " TH/s"
    )
    raw_power = parse_numeric_measurement(
        telemetry.get("power"), " W"
    )
    hashrate_non_zero = raw_hashrate is not None and raw_hashrate > 0
    power_non_zero = raw_power is not None and raw_power > 0
    reachability_lost = network.get("reachable") is False
    attention = events.get("safety-attention-required") or {}
    final_unsent = events.get("final-pause-not-sent") or {}
    terminal_records_valid = (
        attention.get("classification") == "SAFETY_ATTENTION_REQUIRED"
        and attention.get("reason") == "pause not verified (synthetic)"
        and final_unsent.get("attempted") is False
        and final_unsent.get("verified") is False
        and final_unsent.get("blockedByUnverifiableTarget") is True
        and final_unsent.get("expectedIdentityManifest")
        == command.get("expectedIdentityManifest")
        and final_unsent.get("reason")
        == "target unreachable; pause retry not sent (synthetic)"
    )
    if not terminal_records_valid:
        errors.append(
            f"{rel_path}: failed-pause terminal safety records must preserve "
            "the classification and blocked unsent pause"
        )
    normalized = fixture.get("normalizedResults") or {}
    if (
        (events.get("non-zero-hashrate") or {}).get("hashrateNonZero")
        is not hashrate_non_zero
        or normalized.get("hashrateNonZero") is not hashrate_non_zero
        or (events.get("non-zero-power") or {}).get("powerNonZero")
        is not power_non_zero
        or normalized.get("powerNonZero") is not power_non_zero
        or (events.get("loss-of-reachability") or {}).get(
            "reachabilityLost"
        ) is not reachability_lost
        or normalized.get("reachabilityLost") is not reachability_lost
        or not hashrate_non_zero
        or not power_non_zero
        or not reachability_lost
    ):
        errors.append(
            f"{rel_path}: failed-pause safety flags must be derived from "
            "raw telemetry and reachability"
        )
    if (
        fixture.get("expectedResult") != "SAFETY_ATTENTION_REQUIRED"
        or normalized.get("result") != "SAFETY_ATTENTION_REQUIRED"
        or normalized.get("pass") is not False
        or normalized.get("safetyAttentionRequired") is not True
    ):
        errors.append(
            f"{rel_path}: unsafe pause raw evidence must produce "
            "SAFETY_ATTENTION_REQUIRED"
        )
    return errors


def validate_print_raw_evidence(fixture: dict, rel_path: str) -> list:
    """Print workflow state must match the saved request/response session."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    automated_submission = "print-job-submitted-automated" in events
    regular_submission = "print-job-submitted" in events
    normalized = fixture.get("normalizedResults") or {}
    required_print_fixture = fixture.get("name") in {
        "printing/accepted-never-completes",
        "printing/completed",
        "printing/manual-after-failure",
    }
    print_oracle = normalized.get("result") in {
        "COMPLETED",
        "MANUALLY_PRINTED",
        "UNKNOWN",
    }
    if not automated_submission and not regular_submission:
        if required_print_fixture or print_oracle:
            return [
                f"{rel_path}: incomplete print workflow; missing "
                "print-job submission event"
            ]
        return []
    if automated_submission and regular_submission:
        return [f"{rel_path}: print workflow has ambiguous submission events"]
    submitted_name = (
        "print-job-submitted-automated"
        if automated_submission
        else "print-job-submitted"
    )
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    submitted = events.get(submitted_name) or {}
    refs = submitted.get("rawCommandRefs")
    raw = (
        raw_by_ref.get(refs[0])
        if isinstance(refs, list) and len(refs) == 1
        else None
    )
    request = raw.get("request") if isinstance(raw, dict) else None
    responses = raw.get("responses") if isinstance(raw, dict) else None
    if not isinstance(request, dict) or not isinstance(responses, list):
        return [f"{rel_path}: print raw request/responses are required"]
    states = [
        response.get("state")
        for response in responses if isinstance(response, dict)
    ]
    if automated_submission:
        mode = "manual"
        contract = {
            "submitted": submitted_name,
            "timeout": "automated-failure-timeout",
            "expectedStates": ["accepted", "processing", "timeout"],
            "completionCount": 0,
            "result": "MANUALLY_PRINTED",
            "pass": False,
        }
        required_events = {
            "report-version-selected",
            "job-accepted",
            "automated-failure-timeout",
            "failed-automated-attempt-recorded",
            "manual-print-attempt",
            "manual-confirmation-attributed",
            "MANUALLY_PRINTED",
        }
    elif states == ["accepted", "processing", "completed"]:
        mode = "completed"
        contract = {
            "submitted": submitted_name,
            "processing": "processing",
            "completion": "completion-polled",
            "expectedStates": states,
            "completionCount": 1,
            "result": "COMPLETED",
            "pass": True,
        }
        required_events = {
            "report-version-selected",
            "job-accepted",
            "processing",
            "completion-polled",
            "job-completed",
            "manual-confirmation",
        }
    elif states == ["accepted", "processing", "timeout"]:
        mode = "timeout"
        contract = {
            "submitted": submitted_name,
            "processing": "processing-poll",
            "timeout": "bounded-timeout",
            "expectedStates": states,
            "completionCount": 0,
            "result": "UNKNOWN",
            "pass": False,
        }
        required_events = {
            "report-version-selected",
            "job-accepted",
            "processing-poll",
            "bounded-timeout",
            "duplicate-submission-prevented",
            "unknown-state",
        }
    else:
        return [
            f"{rel_path}: raw print session has unsupported response states "
            f"{states!r}"
        ]
    errors = []
    missing_events = sorted(required_events - set(events))
    if missing_events:
        errors.append(
            f"{rel_path}: incomplete print workflow for {mode}; missing "
            f"events: {', '.join(missing_events)}"
        )
    selected = events.get("report-version-selected") or {}
    if (
        request.get("printerId") != submitted.get("printerId")
        or request.get("reportVersion") != selected.get("reportVersion")
    ):
        errors.append(
            f"{rel_path}: print raw request does not match normalized submission"
        )
    states = [
        response.get("state")
        for response in responses if isinstance(response, dict)
    ]
    if states != contract["expectedStates"]:
        errors.append(
            f"{rel_path}: print raw response states do not match normalized workflow"
        )
    accepted = events.get("job-accepted") or {}
    first = responses[0] if responses else {}
    if (
        submitted.get("submitted") is not True
        or submitted.get("externalJobId") != ""
        or accepted.get("accepted") is not True
        or first.get("externalJobId") != accepted.get("externalJobId")
    ):
        errors.append(
            f"{rel_path}: print submission and raw accepted response do not "
            "match: externalJobId must remain empty before acceptance"
        )
    if mode == "completed":
        external_job_id_captured = (
            isinstance(first.get("externalJobId"), str)
            and bool(first.get("externalJobId"))
            and first.get("externalJobId") == accepted.get("externalJobId")
        )
        if (
            accepted.get("externalJobIdCaptured")
            is not external_job_id_captured
            or (fixture.get("normalizedResults") or {}).get(
                "externalJobIdCaptured"
            ) is not external_job_id_captured
            or not external_job_id_captured
        ):
            errors.append(
                f"{rel_path}: completed print external job ID capture flags "
                "must be derived from the raw accepted response"
            )
    if "processing" in contract:
        processing = events.get(contract["processing"]) or {}
        raw_processing = responses[1] if len(responses) > 1 else {}
        if (
            raw_processing.get("completed") != processing.get("completed")
            or raw_processing.get("polls") != processing.get("polls")
            or raw_processing.get("state") != processing.get("jobState")
        ):
            errors.append(
                f"{rel_path}: print raw processing response does not match "
                "normalized polling"
            )
    timeout_duration_matches_timeline = None
    if "timeout" in contract:
        timeout = events.get(contract["timeout"]) or {}
        raw_timeout = responses[-1] if responses else {}
        session_start = events.get("report-version-selected") or {}
        start_match = RELATIVE_TIMESTAMP_RE.fullmatch(
            session_start.get("timestamp") or ""
        )
        timeout_match = RELATIVE_TIMESTAMP_RE.fullmatch(
            timeout.get("timestamp") or ""
        )
        timeline_seconds = (
            int(timeout_match.group(1)) - int(start_match.group(1))
            if start_match and timeout_match
            else None
        )
        timeout_duration_matches_timeline = (
            isinstance(timeline_seconds, int)
            and timeline_seconds > 0
            and raw_timeout.get("afterSeconds") == timeline_seconds
            and timeout.get("timeoutAfterSeconds") == timeline_seconds
        )
        if (
            raw_timeout.get("completed") is not False
            or raw_timeout.get("state") != "timeout"
            or raw_timeout.get("afterSeconds")
            != timeout.get("timeoutAfterSeconds")
            or timeout.get("timeoutOccurred") is not True
        ):
            errors.append(
                f"{rel_path}: print raw timeout response does not match "
                "normalized timeout"
            )
        if not timeout_duration_matches_timeline:
            errors.append(
                f"{rel_path}: print timeout duration must match the replay "
                "timeline"
            )
    completion_count = sum(
        response.get("completionCount", 0)
        for response in responses if isinstance(response, dict)
    )
    if completion_count != contract["completionCount"]:
        errors.append(
            f"{rel_path}: print raw completion count does not match workflow"
        )
    if "completion" in contract:
        completion = events.get(contract["completion"]) or {}
        terminal = events.get("job-completed") or {}
        raw_completion = responses[-1] if responses else {}
        if (
            raw_completion.get("completed") is not True
            or raw_completion.get("state") != completion.get("jobState")
            or completion.get("pollConfirmsCompletion") is not True
        ):
            errors.append(
                f"{rel_path}: print raw completion does not match normalized event"
            )
        if (
            terminal.get("completed") is not True
            or terminal.get("completionCount") != completion_count
            or terminal.get("duplicatePrevention") is not True
            or terminal.get("printCompletedExactlyOnce") is not True
            or terminal.get("result") != "COMPLETED"
        ):
            errors.append(
                f"{rel_path}: job-completed must preserve the raw exactly-once "
                "terminal outcome"
            )
    if mode == "manual":
        if (
            submitted.get("automated") is not True
            or submitted.get("automatedFailed") is not False
            or accepted.get("automatedFailureOccurred") is not False
        ):
            errors.append(
                f"{rel_path}: initial automated print attempt must remain "
                "active through raw acceptance before the later timeout"
            )
        raw_processing = responses[1] if len(responses) > 1 else {}
        if (
            raw_processing.get("state") != "processing"
            or raw_processing.get("completed") is not False
        ):
            errors.append(
                f"{rel_path}: manual-print processing response must remain "
                "incomplete before timeout"
            )
        attempt = events.get("manual-print-attempt") or {}
        confirmation = events.get("manual-confirmation-attributed") or {}
        if (
            attempt.get("manualAttempted") is not True
            or confirmation.get("manualConfirmation") is not True
            or confirmation.get("manualPrintAttributed") is not True
            or not isinstance(confirmation.get("attributedTo"), str)
            or not confirmation.get("attributedTo").strip()
        ):
            errors.append(
                f"{rel_path}: MANUALLY_PRINTED requires an attributed "
                "manual confirmation"
            )
        timeout = events.get("automated-failure-timeout") or {}
        history = events.get("failed-automated-attempt-recorded") or {}
        terminal = events.get("MANUALLY_PRINTED") or {}
        if (
            timeout.get("automatedFailed") is not True
            or timeout.get("automatedFailureOccurred") is not True
            or not isinstance(history.get("attemptStatus"), str)
            or not history.get("attemptStatus").startswith("failed")
            or history.get("historyPreserved") is not True
            or history.get("automatedHistoryPreserved") is not True
            or terminal.get("result") != "MANUALLY_PRINTED"
            or terminal.get("pass") is not False
            or terminal.get("automatedHistoryPreserved") is not True
            or normalized.get("automatedFailureOccurred") is not True
            or normalized.get("automatedHistoryPreserved") is not True
            or normalized.get("manualPrintAttributed") is not True
        ):
            errors.append(
                f"{rel_path}: MANUALLY_PRINTED history and terminal events "
                "must preserve the raw automated timeout and manual outcome"
            )
    if mode == "timeout":
        duplicate_guard = events.get("duplicate-submission-prevented") or {}
        raw_timeout = responses[-1] if responses else {}
        timeout = events.get("bounded-timeout") or {}
        job_accepted = (
            first.get("state") == "accepted"
            and isinstance(first.get("externalJobId"), str)
            and bool(first.get("externalJobId"))
        )
        job_never_completed = (
            completion_count == 0
            and not any(
                response.get("completed") is True
                for response in responses
                if isinstance(response, dict)
            )
        )
        timeout_after_accept = (
            job_accepted
            and raw_timeout.get("state") == "timeout"
            and isinstance(raw_timeout.get("afterSeconds"), int)
            and not isinstance(raw_timeout.get("afterSeconds"), bool)
            and raw_timeout.get("afterSeconds") > 0
        )
        if (
            duplicate_guard.get("duplicatePrevented") is not True
            or duplicate_guard.get("duplicateSubmissionPrevented") is not True
            or duplicate_guard.get("sameExternalJobId") is not True
            or normalized.get("duplicateSubmissionPrevented") is not True
        ):
            errors.append(
                f"{rel_path}: timeout print must preserve the persisted "
                "duplicate-submission guard"
            )
        terminal = events.get("unknown-state") or {}
        if (
            terminal.get("jobNeverCompleted") is not job_never_completed
            or terminal.get("neverFalseCompleted") is not job_never_completed
            or terminal.get("result") != "UNKNOWN"
        ):
            errors.append(
                f"{rel_path}: timeout print unknown-state must match the "
                "raw accepted-processing-timeout session"
            )
        if (
            normalized.get("jobAccepted") is not job_accepted
            or normalized.get("jobNeverCompleted")
            is not job_never_completed
            or normalized.get("timeoutAfterAccept")
            is not timeout_after_accept
            or timeout.get("timeoutAfterAccept")
            is not timeout_after_accept
            or (
                timeout.get("boundRespected")
                is not timeout_duration_matches_timeline
            )
            or not timeout_duration_matches_timeline
            or not job_accepted
            or not job_never_completed
            or not timeout_after_accept
        ):
            errors.append(
                f"{rel_path}: timeout print state flags must be derived "
                "from the accepted-processing-timeout raw session"
            )
    if mode == "completed":
        manual_confirmation = events.get("manual-confirmation") or {}
        if (
            manual_confirmation.get("manualConfirmation") is not False
            or manual_confirmation.get("notRequired") is not True
        ):
            errors.append(
                f"{rel_path}: completed automated print must preserve "
                "manual confirmation as false and not required"
            )
        if (
            normalized.get("duplicatePrevention") is not True
            or normalized.get("printCompletedExactlyOnce") is not True
        ):
            errors.append(
                f"{rel_path}: completed print normalized result must preserve "
                "duplicate prevention and exactly-once completion"
            )
    if (
        fixture.get("expectedResult") != contract["result"]
        or normalized.get("result") != contract["result"]
        or normalized.get("pass") is not contract["pass"]
    ):
        errors.append(
            f"{rel_path}: print raw terminal state must produce "
            f"{contract['result']}"
        )
    return errors


def validate_successful_firmware_tool_evidence(
    fixture: dict, rel_path: str
) -> list:
    """Successful firmware tools must preserve one shared raw result record."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    hashcore_markers = {"command-plan-executed", "exit-state-recorded"}
    hashcore_events = hashcore_markers | {
        "pinned-hashcore-version",
        "artifact-hash-verified",
        "reboot-observed",
    }
    braiins_events = {
        "exact-braiins-input",
        "pinned-tool-metadata",
        "tool-executed",
        "output-recorded",
        "reboot-observed",
    }
    tool_execution = events.get("tool-executed") or {}
    successful_braiins_marker = (
        "output-recorded" in events
        or (
            "tool-executed" in events
            and (
                "rawCommandRefs" in tool_execution
                or "parserVersion" in tool_execution
                or "outputRecord" in tool_execution
            )
        )
    )
    if hashcore_markers.intersection(events):
        missing_events = sorted(hashcore_events - set(events))
        if missing_events:
            return [
                f"{rel_path}: incomplete successful HashCore tool contract; "
                f"missing events: {', '.join(missing_events)}"
            ]
        mode = "hashcore"
        contract = ("command-plan-executed", "exit-state-recorded")
    elif successful_braiins_marker:
        missing_events = sorted(braiins_events - set(events))
        if missing_events:
            return [
                f"{rel_path}: incomplete successful Braiins tool contract; "
                f"missing events: {', '.join(missing_events)}"
            ]
        mode = "braiins"
        contract = ("tool-executed", "output-recorded")
    else:
        return []
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    execution_name, result_name = contract
    execution = events.get(execution_name) or {}
    result = events.get(result_name) or {}
    command_refs = execution.get("rawCommandRefs")
    observation_refs = result.get("rawObservationRefs")
    errors = []
    if mode == "hashcore":
        pinned = events.get("pinned-hashcore-version") or {}
        artifact = events.get("artifact-hash-verified") or {}
        if (
            pinned.get("pinned") is not True
            or pinned.get("toolVersion") != PINNED_HASHCORE_TOOL_VERSION
            or pinned.get("buildName") != PINNED_HASHCORE_BUILD_NAME
        ):
            errors.append(
                f"{rel_path}: successful HashCore workflow requires pinned "
                "tool metadata"
            )
        if (
            artifact.get("verified") is not True
            or artifact.get("artifactHash")
            not in APPROVED_HASHCORE_ARTIFACT_HASHES
        ):
            errors.append(
                f"{rel_path}: successful HashCore workflow requires an "
                "approved verified artifact hash"
            )
    else:
        pinned = events.get("pinned-tool-metadata") or {}
        final = events.get("final-verification") or {}
        if (
            pinned.get("pinned") is not True
            or pinned.get("toolVersion") != PINNED_BRAIINS_TOOL_VERSION
            or pinned.get("toolUsed") != "Braiins Toolbox (synthetic)"
            or final.get("toolUsed") != pinned.get("toolUsed")
        ):
            errors.append(
                f"{rel_path}: successful Braiins workflow requires pinned "
                "tool metadata"
            )
        exact_input = events.get("exact-braiins-input") or {}
        initial_preflight = events.get("preflight-exact-target") or {}
        preflight_identity = initial_preflight.get("identity")
        input_record = exact_input.get("inputRecord")
        if (
            exact_input.get("targetCount") != 1
            or not isinstance(input_record, dict)
            or input_record.get("identity") != preflight_identity
            or input_record.get("expectedIdentityManifest")
            != initial_preflight.get("expectedIdentityManifest")
            or not isinstance(preflight_identity, str)
            or not preflight_identity
            or initial_preflight.get("passed") is not True
            or initial_preflight.get("targetCount") != 1
        ):
            errors.append(
                f"{rel_path}: successful Braiins workflow requires one exact "
                "input record bound to its validated preflight identity"
            )
    reboot = events.get("reboot-observed") or {}
    downtime_seconds = reboot.get("downtimeSeconds")
    reboot_observed = (
        isinstance(downtime_seconds, int)
        and not isinstance(downtime_seconds, bool)
        and downtime_seconds > 0
        and (
            reboot.get("rebootCount") == 1
            if mode == "hashcore"
            else reboot.get("rebootObserved") is True
        )
    )
    if (
        not reboot_observed
        or (fixture.get("normalizedResults") or {}).get(
            "rebootObserved"
        ) is not reboot_observed
    ):
        errors.append(
            f"{rel_path}: successful "
            f"{'HashCore' if mode == 'hashcore' else 'Braiins'} workflow "
            "requires an observed positive-duration reboot transition"
        )
    if (
        not isinstance(command_refs, list)
        or len(command_refs) != 1
        or command_refs != observation_refs
    ):
        errors.append(
            f"{rel_path}: successful firmware tool execution/result must "
            "share exactly one raw output artifact"
        )
        raw = None
    else:
        raw = raw_by_ref.get(command_refs[0])
    for name, payload in ((execution_name, execution), (result_name, result)):
        if payload.get("parserVersion") != PINNED_PARSER_VERSION:
            errors.append(
                f"{rel_path}: firmware tool event '{name}' must pin "
                f"{PINNED_PARSER_VERSION!r}"
            )
    if not isinstance(raw, dict):
        errors.append(
            f"{rel_path}: successful firmware tool output must resolve to an object"
        )
        return errors

    raw_tool = raw.get("tool")
    if mode == "hashcore":
        raw_tool_matches = (
            isinstance(raw_tool, dict)
            and raw_tool.get("version") == pinned.get("toolVersion")
            and raw_tool.get("buildName") == pinned.get("buildName")
        )
    else:
        raw_tool_matches = (
            isinstance(raw_tool, dict)
            and raw_tool.get("name") == pinned.get("toolUsed")
            and raw_tool.get("version") == pinned.get("toolVersion")
        )
    if not raw_tool_matches:
        errors.append(
            f"{rel_path}: successful firmware raw tool identity must "
            "match the pinned name, version, and build metadata"
        )
    if mode == "braiins":
        normalized_tool = (fixture.get("normalizedResults") or {}).get(
            "toolUsed"
        )
        pinned_tool = pinned.get("toolUsed")
        raw_tool_name = (
            raw_tool.get("name") if isinstance(raw_tool, dict) else None
        )
        normalized_pinned_tool = (
            pinned_tool.removesuffix(" (synthetic)")
            if isinstance(pinned_tool, str)
            else None
        )
        if (
            raw_tool_name != pinned_tool
            or normalized_tool != normalized_pinned_tool
        ):
            errors.append(
                f"{rel_path}: normalized successful Braiins toolUsed must "
                "derive from the pinned and raw tool identity"
            )

    if mode == "hashcore":
        command_result = raw.get("commandResult")
        if not isinstance(command_result, dict):
            errors.append(f"{rel_path}: hashcore raw commandResult is required")
        else:
            comparisons = (
                ("exitCode", execution.get("commandExitCode")),
                ("allStepsRecorded", execution.get("allStepsRecorded")),
                ("planSteps", execution.get("planSteps")),
                ("exitCode", result.get("commandExitCode")),
                ("state", result.get("state")),
            )
            for raw_field, expected in comparisons:
                if command_result.get(raw_field) != expected:
                    errors.append(
                        f"{rel_path}: hashcore raw commandResult.{raw_field} "
                        "does not match normalized firmware output"
                    )
            if raw.get("observedAt") != result.get("timestamp"):
                errors.append(
                    f"{rel_path}: hashcore raw observedAt does not match "
                    "the recorded result timestamp"
                )
            if (
                command_result.get("exitCode") != 0
                or command_result.get("allStepsRecorded") is not True
                or not isinstance(command_result.get("planSteps"), int)
                or isinstance(command_result.get("planSteps"), bool)
                or command_result.get("planSteps") <= 0
                or not str(command_result.get("state", "")).startswith(
                    "completed"
                )
                or execution.get("commandExitCode") != 0
                or execution.get("allStepsRecorded") is not True
                or execution.get("passed") is not True
                or execution.get("planSteps") != command_result.get("planSteps")
                or result.get("commandExitCode") != 0
                or not str(result.get("state", "")).startswith("completed")
            ):
                errors.append(
                    f"{rel_path}: successful HashCore evidence must record "
                    "a zero-exit completed execution with all steps"
                )
    else:
        tool_result = raw.get("toolResult")
        if not isinstance(tool_result, dict):
            errors.append(f"{rel_path}: Braiins raw toolResult is required")
        else:
            if tool_result.get("exitCode") != execution.get("exitCode"):
                errors.append(
                    f"{rel_path}: Braiins raw toolResult.exitCode does not "
                    "match normalized firmware output"
                )
            if tool_result.get("outputRecord") != result.get("outputRecord"):
                errors.append(
                    f"{rel_path}: Braiins raw toolResult.outputRecord does not "
                    "match normalized firmware output"
                )
            if raw.get("observedAt") != result.get("timestamp"):
                errors.append(
                    f"{rel_path}: Braiins raw observedAt does not match "
                    "the recorded result timestamp"
                )
            if (
                tool_result.get("exitCode") != 0
                or execution.get("exitCode") != 0
                or execution.get("passed") is not True
                or not isinstance(tool_result.get("outputRecord"), dict)
                or not tool_result.get("outputRecord")
                or result.get("outputRecord") != tool_result.get("outputRecord")
            ):
                errors.append(
                    f"{rel_path}: successful Braiins evidence must record "
                    "a zero-exit passing execution with saved output"
                )
    return errors


def validate_identity_raw_evidence(fixture: dict, rel_path: str) -> list:
    """Identity decisions and rediscovery comparisons must replay raw reads."""
    errors = []
    inputs = fixture.get("replayInputs", {})
    events = inputs.get("events") or []
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    identity_capture_valid = {}
    for event in events:
        name = event.get("event") or ""
        payload = event.get("payload") or {}
        if (
            "observedIdentity" not in payload
            or ("identity" not in name and "rediscovery" not in name)
        ):
            continue
        refs = payload.get("rawObservationRefs")
        if not isinstance(refs, list) or len(refs) != 1:
            errors.append(
                f"{rel_path}: identity event '{name}' must reference exactly "
                "one raw identity observation"
            )
            raw = None
        else:
            raw = raw_by_ref.get(refs[0])
        if payload.get("parserVersion") != PINNED_PARSER_VERSION:
            errors.append(
                f"{rel_path}: identity event '{name}' must pin "
                f"{PINNED_PARSER_VERSION!r}"
            )
        if not isinstance(raw, dict):
            errors.append(
                f"{rel_path}: identity event '{name}' raw artifact must resolve "
                "to an object"
            )
            continue
        if isinstance(raw.get("discovery"), dict):
            raw_record = raw["discovery"]
            raw_identity = raw_record.get("identity")
            observed_at = raw.get("observedAt", raw_record.get("observedAt"))
            raw_expected = raw.get(
                "expectedIdentityManifest",
                raw_record.get("expectedIdentityManifest"),
            )
            raw_matching = raw.get(
                "matchingFields", raw_record.get("matchingFields")
            )
        else:
            raw_record = raw
            raw_identity = raw.get("identity")
            observed_at = raw.get("observedAt")
            raw_expected = raw.get("expectedIdentityManifest")
            raw_matching = raw.get("matchingFields")
        if raw_identity != payload.get("observedIdentity"):
            errors.append(
                f"{rel_path}: identity event '{name}' raw identity does not "
                "match normalized observedIdentity"
            )
        if observed_at != payload.get("timestamp"):
            errors.append(
                f"{rel_path}: identity event '{name}' raw observation time "
                "does not match normalized timestamp"
            )
        if raw_expected != payload.get("expectedIdentityManifest"):
            errors.append(
                f"{rel_path}: identity event '{name}' raw expected manifest "
                "does not match normalized expectedIdentityManifest"
            )
        if raw_matching != payload.get("matchingFields"):
            errors.append(
                f"{rel_path}: identity event '{name}' raw matchingFields "
                "does not match normalized matchingFields"
            )
        capture_valid = (
            isinstance(raw_identity, dict)
            and raw_identity == payload.get("observedIdentity")
            and observed_at == payload.get("timestamp")
            and raw_expected == payload.get("expectedIdentityManifest")
            and raw_matching == payload.get("matchingFields")
        )
        if name == "rediscovery":
            capture_valid = (
                capture_valid
                and isinstance(raw_record, dict)
                and (
                    "reachable" not in raw_record
                    or raw_record.get("reachable") is True
                )
            )
        identity_capture_valid[name] = capture_valid
        if (
            name == "rediscovery"
            and payload.get("reachable") is not capture_valid
        ):
            errors.append(
                f"{rel_path}: rediscovery reachable must derive from the "
                "validated raw identity capture"
            )
        if (
            "captured" in payload
            and payload.get("captured") is not capture_valid
        ):
            errors.append(
                f"{rel_path}: identity event '{name}' captured must derive "
                "from its validated raw observation"
            )
        match_confirmed = (
            capture_valid
            and payload.get("observedIdentity")
            == payload.get("expectedIdentityManifest")
        )
        if (
            "matchConfirmed" in payload
            and payload.get("matchConfirmed") is not match_confirmed
        ):
            errors.append(
                f"{rel_path}: identity event '{name}' matchConfirmed must "
                "derive from the validated raw identity match"
            )
    identity_events = {
        event.get("event"): event.get("payload") or {}
        for event in events
        if isinstance(event, dict)
    }
    pre_identity = identity_events.get("pre-identity-evidence")
    post_identity = identity_events.get("post-identity-evidence")
    if pre_identity is not None or post_identity is not None:
        if pre_identity is None or post_identity is None:
            errors.append(
                f"{rel_path}: identity transition requires both pre- and "
                "post-identity evidence"
            )
        else:
            unchanged = (
                identity_capture_valid.get("pre-identity-evidence") is True
                and identity_capture_valid.get("post-identity-evidence") is True
                and pre_identity.get("observedIdentity")
                == post_identity.get("observedIdentity")
            )
            if post_identity.get("unchanged") is not unchanged:
                errors.append(
                    f"{rel_path}: post-identity-evidence unchanged must "
                    "derive from validated pre/post identities"
                )
    return errors


def validate_versioned_correction_evidence(
    fixture: dict, rel_path: str
) -> list:
    """The correction oracle must preserve immutable linked report versions."""
    inputs = fixture.get("replayInputs", {})
    events = {
        event.get("event"): event.get("payload") or {}
        for event in inputs.get("events") or []
    }
    required_events = {
        "original-run-started",
        "original-report-generated",
        "correction-attributed",
        "sticker-rating-update",
        "owner-correction",
        "new-immutable-report-generated",
        "original-linked-superseded",
    }
    if not required_events.intersection(events):
        return []
    missing_events = sorted(required_events - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete versioned-correction contract; missing "
            f"events: {', '.join(missing_events)}"
        ]
    raw_by_ref = {
        artifact.get("ref"): artifact.get("payload")
        for artifact in (inputs.get("rawArtifacts") or [])
        if isinstance(artifact, dict) and isinstance(artifact.get("ref"), str)
    }
    run_event = events.get("original-run-started") or {}
    original_event = events.get("original-report-generated") or {}
    corrected_event = events.get("new-immutable-report-generated") or {}
    link_event = events.get("original-linked-superseded") or {}
    original = original_event.get("reportSnapshot")
    corrected = corrected_event.get("reportSnapshot")
    errors = []
    if not isinstance(original, dict) or not isinstance(corrected, dict):
        return [
            f"{rel_path}: versioned correction requires original and corrected "
            "reportSnapshot objects"
        ]
    if original == corrected or original.get("content") == corrected.get("content"):
        errors.append(
            f"{rel_path}: corrected report snapshot must change rendered content"
        )
    if original.get("immutable") is not True or corrected.get("immutable") is not True:
        errors.append(f"{rel_path}: both report snapshots must be immutable")
    if original.get("runId") != corrected.get("runId"):
        errors.append(f"{rel_path}: corrected report must retain the original runId")
    originating_run_id = run_event.get("runId")
    originating_profile = run_event.get("profileVersion")
    if (
        not isinstance(originating_run_id, str)
        or not originating_run_id.strip()
        or not isinstance(originating_profile, str)
        or not originating_profile.strip()
        or original.get("runId") != originating_run_id
        or corrected.get("runId") != originating_run_id
        or original.get("profileVersion") != originating_profile
        or corrected.get("profileVersion") != originating_profile
    ):
        errors.append(
            f"{rel_path}: report snapshots must retain the originating "
            "runId and profileVersion"
        )
    originating_owner = run_event.get("owner")
    originating_sticker = run_event.get("stickerRating")
    expected_original_owner_line = (
        f"Owner: {originating_owner}"
        if originating_owner
        else "Owner: (unassigned)"
    )
    expected_original_sticker_line = (
        f"Sticker rating: {originating_sticker}"
        if originating_sticker
        else "Sticker rating: (not set)"
    )
    original_content = original.get("content")
    if not isinstance(original_content, list):
        original_content = []
    if (
        original.get("owner") != originating_owner
        or original.get("stickerRating") != originating_sticker
        or expected_original_owner_line not in original_content
        or expected_original_sticker_line not in original_content
    ):
        errors.append(
            f"{rel_path}: original report owner and sticker rating must "
            "match the started run facts and rendered content"
        )
    if corrected.get("supersedesReportId") != original.get("reportId"):
        errors.append(
            f"{rel_path}: corrected report must identify the superseded report"
        )
    if (
        original_event.get("originalReportId") != original.get("reportId")
        or original_event.get("newReportId")
        != original.get("supersedesReportId")
    ):
        errors.append(
            f"{rel_path}: original generation report IDs must match "
            "its snapshot"
        )
    if (
        corrected_event.get("newReportId") != corrected.get("reportId")
        or corrected_event.get("supersedesReportId")
        != corrected.get("supersedesReportId")
    ):
        errors.append(
            f"{rel_path}: corrected generation report IDs must match "
            "its snapshot"
        )
    if link_event.get("supersededReportId") != original.get("reportId"):
        errors.append(f"{rel_path}: supersession link has wrong original report")
    if (
        link_event.get("newReportId") != corrected.get("reportId")
        or link_event.get("supersededByReportId")
        != corrected.get("reportId")
    ):
        errors.append(f"{rel_path}: supersession link has wrong corrected report")
    if link_event.get("linkPreserved") is not True:
        errors.append(
            f"{rel_path}: supersession link must persist linkPreserved true"
        )
    original_refs = original_event.get("rawObservationRefs")
    corrected_refs = corrected_event.get("rawObservationRefs")
    link_refs = link_event.get("rawEvidenceRefs")
    if (
        not isinstance(original_refs, list)
        or len(original_refs) != 1
        or not isinstance(corrected_refs, list)
        or len(corrected_refs) != 1
        or link_refs != original_refs + corrected_refs
    ):
        errors.append(
            f"{rel_path}: report version events must preserve both raw snapshots"
        )
    else:
        for label, event, snapshot, ref in (
            ("original", original_event, original, original_refs[0]),
            ("corrected", corrected_event, corrected, corrected_refs[0]),
        ):
            if (
                event.get("deterministic") is not True
                or event.get("result") != snapshot.get("result")
                or (
                    label == "corrected"
                    and event.get("immutable")
                    != snapshot.get("immutable")
                )
            ):
                errors.append(
                    f"{rel_path}: {label} report generation metadata must "
                    "match its deterministic raw-backed snapshot"
                )
            raw = raw_by_ref.get(ref)
            if not isinstance(raw, dict):
                errors.append(
                    f"{rel_path}: {label} raw report artifact is required"
                )
                continue
            if raw.get("report") != snapshot:
                errors.append(
                    f"{rel_path}: {label} raw report does not match "
                    "the normalized snapshot"
                )
            if raw.get("renderedAt") != event.get("timestamp"):
                errors.append(
                    f"{rel_path}: {label} raw render time does not match "
                    "the normalized event"
                )
    attribution_event = events.get("correction-attributed") or {}
    attribution_report_id = attribution_event.get("originalReportId")
    if (
        attribution_report_id != original.get("reportId")
        or attribution_report_id != run_event.get("originalReportId")
        or attribution_report_id != original_event.get("originalReportId")
        or attribution_report_id != link_event.get("supersededReportId")
    ):
        errors.append(
            f"{rel_path}: correction attribution originalReportId must "
            "match the original snapshot and supersession records"
        )
    sticker_event = events.get("sticker-rating-update") or {}
    owner_event = events.get("owner-correction") or {}
    correction_inputs = (
        (
            corrected.get("owner"),
            owner_event.get("owner"),
            "owner",
        ),
        (
            corrected.get("stickerRating"),
            sticker_event.get("stickerRating"),
            "sticker rating",
        ),
        (
            corrected.get("correctionAttributedTo"),
            attribution_event.get("attributedTo"),
            "attribution",
        ),
        (
            corrected.get("correctionReason"),
            attribution_event.get("reason"),
            "reason",
        ),
    )
    for snapshot_value, event_value, label in correction_inputs:
        if snapshot_value != event_value:
            errors.append(
                f"{rel_path}: corrected snapshot {label} does not match "
                "the correction event"
            )
    attributed_to = attribution_event.get("attributedTo")
    correction_reason = attribution_event.get("reason")
    attribution_valid = (
        isinstance(attributed_to, str)
        and bool(attributed_to.strip())
        and isinstance(correction_reason, str)
        and bool(correction_reason.strip())
        and corrected.get("correctionAttributedTo") == attributed_to
        and corrected.get("correctionReason") == correction_reason
    )
    if not attribution_valid:
        errors.append(
            f"{rel_path}: correction attribution requires non-empty "
            "attributedTo and reason values"
        )
    expected_owner_line = f"Owner: {corrected.get('owner')}"
    expected_sticker_line = f"Sticker rating: {corrected.get('stickerRating')}"
    expected_profile_line = f"Profile: {originating_profile}"
    if (
        expected_owner_line not in (corrected.get("content") or [])
        or expected_sticker_line not in (corrected.get("content") or [])
        or expected_profile_line not in (original.get("content") or [])
        or expected_profile_line not in (corrected.get("content") or [])
    ):
        errors.append(
            f"{rel_path}: corrected snapshot content does not render "
            "the correction inputs"
        )

    snapshot_changed = (
        original != corrected
        and original.get("content") != corrected.get("content")
    )
    new_immutable = (
        corrected.get("immutable") is True
        and corrected_event.get("immutable") is True
        and snapshot_changed
    )
    original_linked = (
        corrected.get("supersedesReportId") == original.get("reportId")
        and link_event.get("supersededReportId") == original.get("reportId")
        and link_event.get("newReportId") == corrected.get("reportId")
        and link_event.get("supersededByReportId")
        == corrected.get("reportId")
        and link_event.get("linkPreserved") is True
        and isinstance(original_refs, list)
        and isinstance(corrected_refs, list)
        and link_refs == original_refs + corrected_refs
    )
    sticker_rating_updated = (
        corrected.get("stickerRating") == sticker_event.get("stickerRating")
        and corrected.get("stickerRating") != original.get("stickerRating")
    )
    derived_flags = {
        "correctionAttributed": attribution_valid,
        "newImmutable": new_immutable,
        "originalLinked": original_linked,
        "stickerRatingUpdated": sticker_rating_updated,
    }
    event_flag_values = {
        "correctionAttributed": attribution_event.get("correctionAttributed"),
        "newImmutable": corrected_event.get("newImmutable"),
        "originalLinked": link_event.get("originalLinked"),
        "stickerRatingUpdated": sticker_event.get("stickerRatingUpdated"),
    }
    correction_evidence_valid = not errors and all(derived_flags.values())

    normalized = fixture.get("normalizedResults") or {}
    comparisons = {
        "originalReportId": original.get("reportId"),
        "newReportId": corrected.get("reportId"),
        "supersedesReportId": original.get("reportId"),
        "runId": originating_run_id,
        "profileVersion": originating_profile,
        "originalSnapshotHash": canonical_json_hash(original),
        "correctedSnapshotHash": canonical_json_hash(corrected),
        "correctedOwner": corrected.get("owner"),
        "correctedStickerRating": corrected.get("stickerRating"),
        "contentChanged": snapshot_changed,
    }
    for field, expected in comparisons.items():
        if normalized.get(field) != expected:
            errors.append(
                f"{rel_path}: normalizedResults.{field} must equal "
                f"{expected!r}"
            )
    for field, expected in derived_flags.items():
        if event_flag_values[field] is not expected:
            errors.append(
                f"{rel_path}: correction event flag {field} contradicts "
                "the validated correction evidence"
            )
        if normalized.get(field) is not expected:
            errors.append(
                f"{rel_path}: normalizedResults.{field} contradicts "
                "the validated correction evidence"
            )
    derived_pass = correction_evidence_valid
    derived_result = "PASS" if derived_pass else "FAIL"
    if (
        fixture.get("expectedResult") != derived_result
        or normalized.get("result") != derived_result
        or normalized.get("pass") is not derived_pass
    ):
        errors.append(
            f"{rel_path}: raw-backed correction contract must produce "
            f"{derived_result}"
        )
    return errors


def validate_identity_conflict_result(
    fixture: dict, rel_path: str
) -> list:
    """Derive exact-target safety failure from preserved identity conflict."""
    events = {
        event.get("event"): event.get("payload") or {}
        for event in fixture.get("replayInputs", {}).get("events") or []
    }
    required_events = {
        "reboot",
        "identity-conflict",
        "conflicting-result",
        "blocked-before-mutation",
        "final-pause-blocked",
        "safety-attention-required",
    }
    identity_markers = {
        "identity-conflict",
        "blocked-before-mutation",
        "final-pause-blocked",
    }
    if not identity_markers.intersection(events):
        return []
    missing_events = sorted(required_events - set(events))
    if missing_events:
        return [
            f"{rel_path}: incomplete identity-conflict contract; missing "
            f"events: {', '.join(missing_events)}"
        ]

    errors = []
    reboot = events["reboot"]
    conflict = events["identity-conflict"]
    expected = conflict.get("expectedIdentityManifest")
    observed = conflict.get("observedIdentity")
    differing_fields = (
        sorted(
            field
            for field in set(expected) | set(observed)
            if expected.get(field) != observed.get(field)
        )
        if isinstance(expected, dict) and isinstance(observed, dict)
        else []
    )
    if (
        not isinstance(expected, dict)
        or not isinstance(observed, dict)
        or expected == observed
        or sorted(conflict.get("conflictingFields") or [])
        != differing_fields
    ):
        errors.append(
            f"{rel_path}: identity-conflict must preserve the exact "
            "differing target fields"
        )

    event_sequence = [
        event.get("event")
        for event in fixture.get("replayInputs", {}).get("events") or []
        if isinstance(event, dict)
    ]
    reboot_valid = (
        reboot.get("requested") is True
        and reboot.get("observed") is True
        and reboot.get("passed") is True
        and reboot.get("expectedIdentityManifest") == expected
        and reboot.get("observedIdentity") == expected
        and (
            sorted(reboot.get("matchingFields") or []) == sorted(expected)
            if isinstance(expected, dict)
            else False
        )
    )
    if (
        not reboot_valid
        or event_sequence.index("reboot")
        >= event_sequence.index("identity-conflict")
    ):
        errors.append(
            f"{rel_path}: identity-conflict classification requires a "
            "successful matching reboot transition"
        )

    persisted_conflict = events["conflicting-result"]
    if (
        persisted_conflict.get("conflictSaved") is not True
        or not isinstance(persisted_conflict.get("detail"), str)
        or not persisted_conflict.get("detail").strip()
    ):
        errors.append(
            f"{rel_path}: identity conflict must persist a non-empty "
            "conflicting result"
        )

    blocked = events["blocked-before-mutation"]
    pause = events["final-pause-blocked"]
    attention = events["safety-attention-required"]
    if (
        blocked.get("blockedBeforeMutation") is not True
        or blocked.get("nextStageSkipped") is not True
        or blocked.get("result") != "BLOCKED"
        or pause.get("attempted") is not False
        or pause.get("blockedByIdentityConflict") is not True
        or pause.get("expectedIdentityManifest") != expected
        or pause.get("observedIdentity") != observed
        or pause.get("safetyAttentionRequired") is not True
        or attention.get("expectedIdentityManifest") != expected
        or attention.get("observedIdentity") != observed
        or attention.get("safetyAttentionRequired") is not True
        or attention.get("verified") is not False
    ):
        errors.append(
            f"{rel_path}: identity conflict must block mutation and require "
            "unverified safety attention"
        )

    normalized = fixture.get("normalizedResults") or {}
    if (
        fixture.get("expectedResult") != "SAFETY_ATTENTION_REQUIRED"
        or normalized.get("result") != "SAFETY_ATTENTION_REQUIRED"
        or normalized.get("pass") is not False
        or normalized.get("identityMismatch") is not True
        or normalized.get("blockedBeforeMutation") is not True
        or normalized.get("finalPauseVerified") is not False
        or normalized.get("safetyAttentionRequired") is not True
    ):
        errors.append(
            f"{rel_path}: identity-conflict replay evidence must produce "
            "SAFETY_ATTENTION_REQUIRED"
        )
    return errors


MUTATION_EVENT_NAMES = {
    "resume-command",
    "pause-command",
    "resume-command-sent",
    "tool-executed",
    "reboot",
    "command-executed",
    "command-plan-executed",
    "pool-applied",
    "settings-applied",
    "resume",
    "final-pause",
}

MUTATION_PREFLIGHT_BY_NAME = {
    "resume-command": "preflight-exact-target",
    "pause-command": "preflight-exact-target",
    "resume-command-sent": "preflight-exact-target",
    "tool-executed": "execution-preflight-exact-target",
    "reboot": "execution-preflight-exact-target",
    "command-executed": "execution-preflight-exact-target",
    "command-plan-executed": "execution-preflight-exact-target",
    "pool-applied": "pool-preflight",
    "settings-applied": "settings-preflight",
    "resume": "resume-preflight",
    "final-pause": "final-pause-preflight",
}


MUTATION_ACTION_TOKENS = {
    "apply",
    "applied",
    "applies",
    "applying",
    "change",
    "changed",
    "changes",
    "changing",
    "command",
    "commanded",
    "commands",
    "commanding",
    "configure",
    "configured",
    "configures",
    "configuring",
    "disable",
    "disabled",
    "disables",
    "disabling",
    "enable",
    "enabled",
    "enables",
    "enabling",
    "start",
    "started",
    "starts",
    "starting",
    "stop",
    "stopped",
    "stops",
    "stopping",
    "cycle",
    "cycled",
    "cycles",
    "cycling",
    "delete",
    "deleted",
    "deletes",
    "deleting",
    "deploy",
    "deployed",
    "deploying",
    "deploys",
    "execute",
    "executed",
    "executes",
    "executing",
    "flash",
    "flashed",
    "flashes",
    "flashing",
    "install",
    "installed",
    "installs",
    "installing",
    "modify",
    "modified",
    "modifies",
    "modifying",
    "pause",
    "paused",
    "pauses",
    "pausing",
    "reboot",
    "rebooted",
    "reboots",
    "rebooting",
    "remove",
    "removed",
    "removes",
    "removing",
    "replace",
    "replaced",
    "replaces",
    "replacing",
    "reset",
    "resets",
    "resetting",
    "restart",
    "restarted",
    "restarting",
    "restarts",
    "restore",
    "restored",
    "restores",
    "restoring",
    "resume",
    "resumed",
    "resumes",
    "resuming",
    "set",
    "sets",
    "setting",
    "update",
    "updated",
    "updates",
    "updating",
    "upgrade",
    "upgraded",
    "upgrades",
    "upgrading",
    "write",
    "writes",
    "writing",
    "written",
    "wrote",
}
MUTATION_RESOURCE_TOKENS = {
    "factory",
    "firmware",
    "hashing",
    "miner",
    "mining",
    "pool",
    "power",
    "settings",
}
KNOWN_NON_MUTATION_ACTION_EVENTS = {
    "final-pause-blocked",
    "final-pause-miner-lease-acquired",
    "final-pause-not-sent",
    "final-pause-preflight",
    "final-pause-slot-lease-acquired",
    "execution-miner-lease-acquired",
    "firmware-readback",
    "miner-lease-acquired",
    "pause-acknowledged",
    "paused-state-readback",
    "post-pause-readback",
    "post-operation-firmware-readback",
    "pool-miner-lease-acquired",
    "pool-preflight",
    "pool-readback-verified",
    "pool-slot-lease-acquired",
    "reboot-observed",
    "repeated-pause-readback",
    "resume-acknowledged",
    "resume-blocked",
    "resume-miner-lease-acquired",
    "resume-preflight",
    "resume-readback-verified",
    "resume-slot-lease-acquired",
    "resume-success",
    "settings-miner-lease-acquired",
    "settings-preflight",
    "settings-readback-verified",
    "settings-slot-lease-acquired",
    "sticker-rating-update",
    "stock-firmware-readback",
    "target-firmware-readback",
    "mining-evidence",
    "mining-samples",
    "no-rise-in-power",
    "non-zero-power",
    "original-run-started",
    "run-started",
    "stabilization-started",
    "stopped-state-verified",
    "timed-test-started",
}


def validate_mutation_classification(fixture: dict, rel_path: str) -> list:
    """Reject action-shaped events that lack a defined safety contract."""
    errors = []
    for event in fixture.get("replayInputs", {}).get("events") or []:
        name = event.get("event") or ""
        if (
            name in MUTATION_EVENT_NAMES
            or name in KNOWN_NON_MUTATION_ACTION_EVENTS
        ):
            continue
        separated_name = re.sub(
            r"([a-z0-9])([A-Z])",
            r"\1-\2",
            name,
        )
        normalized_name = re.sub(
            r"[^A-Za-z0-9]+",
            "-",
            separated_name,
        ).lower()
        tokens = {
            token for token in normalized_name.split("-") if token
        }
        if (
            tokens & MUTATION_ACTION_TOKENS
            or tokens & MUTATION_RESOURCE_TOKENS
        ):
            errors.append(
                f"{rel_path}: unclassified mutation-like event {name!r} "
                "must use a defined mutation operation"
            )
    return errors


def validate_mutation_preflights(fixture: dict, rel_path: str) -> list:
    """Bind every mutation to its latest preceding exact-target preflight."""
    errors = []
    events = fixture.get("replayInputs", {}).get("events") or []
    preflights = {}
    miner_leases = {}
    for event_index, event in enumerate(events):
        name = event.get("event") or ""
        payload = event.get("payload") or {}
        if "preflight" in name:
            preflights.setdefault(name, []).append(
                {"index": event_index, "payload": payload}
            )
        if re.fullmatch(r"(?:(.*)-)?miner-lease-acquired", name):
            lease_id = payload.get("minerLeaseId")
            if lease_id:
                miner_leases.setdefault(lease_id, []).append(
                    {"index": event_index, "payload": payload}
                )

    for mutation_index, event in enumerate(events):
        name = event.get("event") or ""
        if name not in MUTATION_EVENT_NAMES:
            continue
        expected_name = MUTATION_PREFLIGHT_BY_NAME[name]
        candidates = [
            record for record in preflights.get(expected_name, [])
            if record["index"] < mutation_index
        ]
        if not candidates:
            errors.append(
                f"{rel_path}: mutation '{name}' must follow a preceding "
                f"'{expected_name}' exact-target preflight"
            )
            continue
        preflight_record = candidates[-1]
        preflight_index = preflight_record["index"]
        preflight = preflight_record["payload"]
        preflight_time = RELATIVE_TIMESTAMP_RE.fullmatch(
            preflight.get("timestamp") or ""
        )
        mutation_time = RELATIVE_TIMESTAMP_RE.fullmatch(
            (event.get("payload") or {}).get("timestamp") or ""
        )
        if not preflight_time or not mutation_time:
            errors.append(
                f"{rel_path}: mutation '{name}' preflight and mutation "
                "timestamps must use +<seconds>s"
            )
        else:
            preflight_age = (
                int(mutation_time.group(1)) - int(preflight_time.group(1))
            )
            if not 0 <= preflight_age <= 5:
                errors.append(
                    f"{rel_path}: mutation '{name}' preflight must be no more "
                    "than 5 seconds old"
                )
        intervening_mutations = [
            candidate.get("event") or ""
            for candidate in events[preflight_index + 1:mutation_index]
            if (candidate.get("event") or "") in MUTATION_EVENT_NAMES
        ]
        if intervening_mutations:
            errors.append(
                f"{rel_path}: mutation '{name}' must use the immediately preceding "
                f"preflight; intervening mutations: {', '.join(intervening_mutations)}"
            )
        if preflight.get("passed") is not True or preflight.get("targetCount") != 1:
            errors.append(
                f"{rel_path}: mutation '{name}' preflight must pass for exactly "
                "one target"
            )
        mutation_payload = event.get("payload") or {}
        if (
            mutation_payload.get("targetCount") != 1
            or mutation_payload.get("targetCount")
            != preflight.get("targetCount")
        ):
            errors.append(
                f"{rel_path}: mutation '{name}' targetCount must equal one "
                "and match its preflight"
            )
        expected_manifest = preflight.get("expectedIdentityManifest")
        observed_manifest = preflight.get("observedIdentity")
        mutation_manifest = (event.get("payload") or {}).get(
            "expectedIdentityManifest"
        )
        if (
            not isinstance(expected_manifest, dict)
            or not isinstance(observed_manifest, dict)
            or expected_manifest != observed_manifest
        ):
            errors.append(
                f"{rel_path}: mutation '{name}' preflight identity must match "
                "its expected identity manifest"
            )
        if mutation_manifest != expected_manifest:
            errors.append(
                f"{rel_path}: mutation '{name}' expected identity manifest must "
                "match its preceding preflight"
            )
        mutation_observed = mutation_payload.get("observedIdentity")
        mutation_matching = mutation_payload.get("matchingFields")
        if (
            (
                "observedIdentity" in mutation_payload
                and mutation_observed != observed_manifest
            )
            or (
                "matchingFields" in mutation_payload
                and mutation_matching != preflight.get("matchingFields")
            )
        ):
            errors.append(
                f"{rel_path}: mutation '{name}' observed identity and "
                "matching fields must match its preceding preflight"
            )

        lease_candidates = [
            record
            for record in miner_leases.get(
                (event.get("payload") or {}).get("minerLeaseId"), []
            )
            if record["index"] < mutation_index
        ]
        if lease_candidates and isinstance(expected_manifest, dict):
            miner_lease = lease_candidates[-1]["payload"]
            canonical_manifest = json.dumps(
                expected_manifest, sort_keys=True, separators=(",", ":")
            )
            allowed_resources = {
                canonical_manifest,
                expected_manifest.get("controllerId"),
            }
            allowed_resources.discard(None)
            for records in preflights.values():
                for record in records:
                    candidate_payload = record["payload"]
                    if (
                        record["index"] < mutation_index
                        and candidate_payload.get("expectedIdentityManifest")
                        == expected_manifest
                    ):
                        candidate_identity = candidate_payload.get("identity")
                        if (
                            isinstance(candidate_identity, str)
                            and candidate_identity
                        ):
                            allowed_resources.add(candidate_identity)
            resource = miner_lease.get("leaseResourceId")
            if resource not in allowed_resources:
                errors.append(
                    f"{rel_path}: mutation '{name}' miner lease resource does "
                    "not identify its preflight target"
                )
            lease_identity = miner_lease.get("identity")
            if lease_identity is not None and lease_identity != resource:
                errors.append(
                    f"{rel_path}: mutation '{name}' miner lease identity does "
                    "not match leaseResourceId"
                )
            lease_controller = miner_lease.get("controllerId")
            if (
                lease_controller is not None
                and lease_controller != expected_manifest.get("controllerId")
            ):
                errors.append(
                    f"{rel_path}: mutation '{name}' miner lease controllerId "
                    "does not match its preflight target"
                )
            lease_manifest = miner_lease.get("expectedIdentityManifest")
            if lease_manifest is not None and lease_manifest != expected_manifest:
                errors.append(
                    f"{rel_path}: mutation '{name}' miner lease expected identity "
                    "manifest does not match its preflight target"
                )
    return errors


def validate_post_mutation_identity_binding(
    fixture: dict, rel_path: str
) -> list:
    """Bind post-mutation identity evidence to the mutation's target."""
    errors = []
    events = fixture.get("replayInputs", {}).get("events") or []
    last_mutation = None
    for event_index, event in enumerate(events):
        name = event.get("event") or ""
        payload = event.get("payload") or {}
        if name in MUTATION_EVENT_NAMES:
            last_mutation = {
                "index": event_index,
                "name": name,
                "expected": payload.get("expectedIdentityManifest"),
            }
            continue
        observed = payload.get("observedIdentity")
        if last_mutation is None or not isinstance(observed, dict):
            continue
        expected = last_mutation["expected"]
        event_expected = payload.get("expectedIdentityManifest")
        if event_expected is not None and event_expected != expected:
            errors.append(
                f"{rel_path}: post-mutation event '{name}' expected identity "
                f"manifest does not match mutation '{last_mutation['name']}'"
            )
        if observed == expected:
            continue

        # A deliberate identity-mismatch oracle may preserve the conflicting
        # observation only when the run is aborted and a matching explicit
        # identity-conflict event records the same expected/observed pair.
        normalized = fixture.get("normalizedResults") or {}
        conflict_recorded = (
            normalized.get("identityMismatch") is True
            and normalized.get("blockedBeforeMutation") is True
            and any(
                (candidate.get("event") or "") == "identity-conflict"
                and (candidate.get("payload") or {}).get(
                    "expectedIdentityManifest"
                ) == expected
                and (candidate.get("payload") or {}).get(
                    "observedIdentity"
                ) == observed
                for candidate in events[last_mutation["index"] + 1:]
            )
        )
        if name == "stopped-state-verified" or not conflict_recorded:
            errors.append(
                f"{rel_path}: post-mutation event '{name}' observed identity "
                f"does not match mutation '{last_mutation['name']}' target"
            )
    return errors


LEASE_RECOVERY_POLICY = "expire-and-reacquire-exact-target"
REQUIRED_LEASE_LIFECYCLE_FIELDS = (
    "leaseOwner",
    "expiresAt",
    "heartbeatAt",
    "heartbeatIntervalSeconds",
    "leaseState",
    "recoveryPolicy",
    "leaseResourceType",
    "leaseResourceId",
)


def validate_lease_lifecycle(fixture: dict, rel_path: str) -> list:
    """Require owned, ordered, heartbeat-live leases for every mutation."""
    errors = []
    events = fixture.get("replayInputs", {}).get("events") or []
    miner_leases = {}
    slot_leases = {}
    exclusive_leases = []

    for event_index, event in enumerate(events):
        name = event.get("event") or ""
        match = re.fullmatch(r"(?:(.*)-)?(miner|slot)-lease-acquired", name)
        if not match:
            continue
        kind = match.group(2)
        payload = event.get("payload") or {}
        missing = [
            field for field in REQUIRED_LEASE_LIFECYCLE_FIELDS
            if field not in payload
        ]
        if missing:
            errors.append(
                f"{rel_path}: event '{name}' missing lease lifecycle fields: "
                f"{', '.join(missing)}"
            )
            continue
        if payload.get("exclusive") is not True or payload.get("leaseVerified") is not True:
            errors.append(
                f"{rel_path}: event '{name}' must record a verified exclusive lease"
            )
        if not isinstance(payload.get("leaseOwner"), str) or not payload["leaseOwner"]:
            errors.append(f"{rel_path}: event '{name}' leaseOwner must be non-empty")
        if payload.get("leaseState") != "active":
            errors.append(f"{rel_path}: event '{name}' leaseState must be 'active'")
        if payload.get("recoveryPolicy") != LEASE_RECOVERY_POLICY:
            errors.append(
                f"{rel_path}: event '{name}' must use recovery policy "
                f"{LEASE_RECOVERY_POLICY!r}"
            )
        if payload.get("leaseResourceType") != kind:
            errors.append(
                f"{rel_path}: event '{name}' leaseResourceType must be {kind!r}"
            )
        if not isinstance(payload.get("leaseResourceId"), str) or not payload["leaseResourceId"]:
            errors.append(
                f"{rel_path}: event '{name}' leaseResourceId must be non-empty"
            )
        if kind == "slot":
            slot_id = payload.get("slotId")
            if not isinstance(slot_id, str) or not slot_id:
                errors.append(
                    f"{rel_path}: event '{name}' slotId must be non-empty"
                )
            elif payload.get("leaseResourceId") != slot_id:
                errors.append(
                    f"{rel_path}: event '{name}' leaseResourceId must equal slotId"
                )
        interval = payload.get("heartbeatIntervalSeconds")
        interval_valid = (
            isinstance(interval, int)
            and not isinstance(interval, bool)
            and interval > 0
        )
        if not interval_valid:
            errors.append(
                f"{rel_path}: event '{name}' heartbeatIntervalSeconds "
                "must be a positive integer"
            )
        acquired = RELATIVE_TIMESTAMP_RE.fullmatch(payload.get("timestamp") or "")
        heartbeat = RELATIVE_TIMESTAMP_RE.fullmatch(payload.get("heartbeatAt") or "")
        expiry = RELATIVE_TIMESTAMP_RE.fullmatch(payload.get("expiresAt") or "")
        if not heartbeat or not expiry or not acquired:
            errors.append(
                f"{rel_path}: event '{name}' heartbeatAt/expiresAt must use +<seconds>s"
            )
        else:
            acquired_second = int(acquired.group(1))
            heartbeat_second = int(heartbeat.group(1))
            expiry_second = int(expiry.group(1))
            if not heartbeat_second <= acquired_second < expiry_second:
                errors.append(
                    f"{rel_path}: event '{name}' lease must be live at acquisition "
                    "and expire afterward"
                )
            if interval_valid and acquired_second - heartbeat_second > interval:
                errors.append(
                    f"{rel_path}: event '{name}' heartbeat is older than "
                    "heartbeatIntervalSeconds at acquisition"
                )
        if (
            payload.get("exclusive") is True
            and acquired
            and expiry
            and isinstance(payload.get("leaseResourceId"), str)
            and payload.get("leaseResourceId")
        ):
            resource = payload["leaseResourceId"]
            if kind == "miner":
                manifest = payload.get("expectedIdentityManifest")
                controller_id = (
                    manifest.get("controllerId")
                    if isinstance(manifest, dict)
                    else payload.get("controllerId")
                )
                if not controller_id:
                    try:
                        decoded_resource = json.loads(resource)
                    except (TypeError, ValueError):
                        decoded_resource = None
                    if isinstance(decoded_resource, dict):
                        controller_id = decoded_resource.get("controllerId")
                if controller_id:
                    resource = f"controller:{controller_id}"
            exclusive_leases.append(
                {
                    "event": name,
                    "kind": kind,
                    "resource": resource,
                    "owner": payload.get("leaseOwner"),
                    "start": int(acquired.group(1)),
                    "end": int(expiry.group(1)),
                }
            )
        record = {"index": event_index, "payload": payload}
        if kind == "miner":
            lease_id = payload.get("minerLeaseId")
            if lease_id:
                miner_leases[lease_id] = record
        else:
            lease_id = payload.get("slotLeaseId")
            if lease_id:
                slot_leases[lease_id] = record

    for index, earlier in enumerate(exclusive_leases):
        for later in exclusive_leases[index + 1:]:
            same_resource = (
                earlier["kind"] == later["kind"]
                and earlier["resource"] == later["resource"]
            )
            overlaps = (
                earlier["start"] < later["end"]
                and later["start"] < earlier["end"]
            )
            if same_resource and overlaps:
                errors.append(
                    f"{rel_path}: exclusive lease '{later['event']}' overlaps "
                    f"active lease '{earlier['event']}' for the same "
                    f"{earlier['kind']} resource"
                )

    required_binding_fields = (
        "leaseOwner",
        "leaseHeartbeatAt",
        "leaseLivenessVerified",
        "leaseState",
        "minerLeaseExpiresAt",
        "slotLeaseExpiresAt",
        "recoveryPolicy",
    )
    for mutation_index, event in enumerate(events):
        name = event.get("event") or ""
        payload = event.get("payload") or {}
        if name not in MUTATION_EVENT_NAMES:
            continue
        missing_ids = [
            field for field in ("minerLeaseId", "slotLeaseId")
            if not payload.get(field)
        ]
        if missing_ids:
            errors.append(
                f"{rel_path}: mutation '{name}' requires both lease IDs; "
                f"missing {', '.join(missing_ids)}"
            )
            continue
        missing = [
            field for field in required_binding_fields if field not in payload
        ]
        if missing:
            errors.append(
                f"{rel_path}: mutation '{name}' missing lease binding fields: "
                f"{', '.join(missing)}"
            )
            continue
        miner_record = miner_leases.get(payload["minerLeaseId"])
        slot_record = slot_leases.get(payload["slotLeaseId"])
        if not miner_record or not slot_record:
            errors.append(
                f"{rel_path}: mutation '{name}' does not resolve both lease records"
            )
            continue
        if (
            miner_record["index"] >= mutation_index
            or slot_record["index"] >= mutation_index
        ):
            errors.append(
                f"{rel_path}: mutation '{name}' lease acquisition must precede "
                "the mutation in replay order"
            )
        miner = miner_record["payload"]
        slot = slot_record["payload"]
        if slot.get("minerLeaseId") != miner.get("minerLeaseId"):
            errors.append(
                f"{rel_path}: mutation '{name}' slot lease is not bound to miner lease"
            )
        if not (
            payload.get("leaseOwner")
            == miner.get("leaseOwner")
            == slot.get("leaseOwner")
        ):
            errors.append(f"{rel_path}: mutation '{name}' lease owner mismatch")
        if payload.get("leaseLivenessVerified") is not True:
            errors.append(
                f"{rel_path}: mutation '{name}' must verify lease liveness"
            )
        if miner.get("heartbeatAt") != slot.get("heartbeatAt"):
            errors.append(
                f"{rel_path}: mutation '{name}' lease heartbeat mismatch"
            )
        comparisons = (
            ("leaseHeartbeatAt", "heartbeatAt", miner),
            ("minerLeaseExpiresAt", "expiresAt", miner),
            ("slotLeaseExpiresAt", "expiresAt", slot),
            ("recoveryPolicy", "recoveryPolicy", miner),
            ("leaseState", "leaseState", miner),
        )
        for mutation_field, lease_field, record in comparisons:
            if payload.get(mutation_field) != record.get(lease_field):
                errors.append(
                    f"{rel_path}: mutation '{name}' {mutation_field} "
                    "does not match its lease record"
                )
        mutation_time = RELATIVE_TIMESTAMP_RE.fullmatch(payload.get("timestamp") or "")
        miner_heartbeat = RELATIVE_TIMESTAMP_RE.fullmatch(
            miner.get("heartbeatAt") or ""
        )
        slot_heartbeat = RELATIVE_TIMESTAMP_RE.fullmatch(
            slot.get("heartbeatAt") or ""
        )
        miner_expiry = RELATIVE_TIMESTAMP_RE.fullmatch(
            payload.get("minerLeaseExpiresAt") or ""
        )
        slot_expiry = RELATIVE_TIMESTAMP_RE.fullmatch(
            payload.get("slotLeaseExpiresAt") or ""
        )
        if (
            not mutation_time
            or not miner_heartbeat
            or not slot_heartbeat
            or not miner_expiry
            or not slot_expiry
        ):
            errors.append(
                f"{rel_path}: mutation '{name}' lease times must use +<seconds>s"
            )
        else:
            when = int(mutation_time.group(1))
            miner_heartbeat_second = int(miner_heartbeat.group(1))
            slot_heartbeat_second = int(slot_heartbeat.group(1))
            miner_interval = miner.get("heartbeatIntervalSeconds")
            slot_interval = slot.get("heartbeatIntervalSeconds")
            inside_window = (
                miner_heartbeat_second <= when < int(miner_expiry.group(1))
                and slot_heartbeat_second <= when < int(slot_expiry.group(1))
            )
            if not inside_window:
                errors.append(
                    f"{rel_path}: mutation '{name}' executed outside live lease window"
                )
            if (
                isinstance(miner_interval, int)
                and not isinstance(miner_interval, bool)
                and when - miner_heartbeat_second > miner_interval
            ):
                errors.append(
                    f"{rel_path}: mutation '{name}' miner heartbeat is older than "
                    "heartbeatIntervalSeconds"
                )
            if (
                isinstance(slot_interval, int)
                and not isinstance(slot_interval, bool)
                and when - slot_heartbeat_second > slot_interval
            ):
                errors.append(
                    f"{rel_path}: mutation '{name}' slot heartbeat is older than "
                    "heartbeatIntervalSeconds"
                )
    return errors


REQUIRED_FIXTURE_FIELDS = [
    "schemaVersion", "sourceClass", "firmwareFamily", "firmwareVersion", "name",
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
    if not isinstance(fixture, dict):
        return [
            f"{rel_path}: fixture root must be a JSON object, "
            f"got {type(fixture).__name__}"
        ]

    fixture_schema = load_fixture_schema()
    if not isinstance(fixture_schema, dict):
        return [f"{rel_path}: manifest fixture schema is unavailable"]
    schema_errors = validate_schema_value(fixture, fixture_schema, rel_path)
    if schema_errors:
        errors.extend(schema_errors)
        errors.extend(validate_redacted_content(fixture, rel_path))
        return errors

    # 1. Required fields present (kept explicit for actionable diagnostics).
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
    errors.extend(validate_redacted_content(fixture, rel_path))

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
    if source_class == "sanitized-capture":
        if fixture.get("redacted") is not True:
            errors.append(
                f"{rel_path}: sanitized-capture fixtures must set redacted to true"
            )
        capture_hash = fixture.get("provenance", {}).get("captureHash", "")
        if not re.fullmatch(r"[0-9a-f]{64}", capture_hash):
            errors.append(
                f"{rel_path}: sanitized-capture fixtures must provide a 64-character "
                f"lowercase hexadecimal provenance.captureHash"
            )
    elif source_class == "synthetic":
        if fixture.get("redacted") is not False:
            errors.append(
                f"{rel_path}: synthetic fixtures must set redacted to false"
            )
        capture_hash = fixture.get("provenance", {}).get("captureHash", "")
        if capture_hash != "":
            errors.append(
                f"{rel_path}: synthetic fixtures must use an empty "
                f"provenance.captureHash"
            )

    # 5. expectedResult enum
    if fixture.get("expectedResult") not in VALID_RESULTS:
        errors.append(
            f"{rel_path}: expectedResult must be one of {VALID_RESULTS}, "
            f"got '{fixture.get('expectedResult')}'"
        )

    # 6. Concrete replay inputs
    errors.extend(validate_replay_inputs(fixture, rel_path))
    errors.extend(validate_preflight_raw_evidence(fixture, rel_path))
    errors.extend(validate_stopped_state_raw_evidence(fixture, rel_path))
    errors.extend(validate_vendor_fault_raw_evidence(fixture, rel_path))
    errors.extend(validate_healthy_sample_raw_evidence(fixture, rel_path))
    errors.extend(validate_healthy_evaluation_result(fixture, rel_path))
    errors.extend(validate_successful_firmware_tool_evidence(fixture, rel_path))
    errors.extend(validate_failed_firmware_tool_evidence(fixture, rel_path))
    errors.extend(validate_vendor_code_evidence(fixture, rel_path))
    errors.extend(validate_firmware_readback_raw_evidence(fixture, rel_path))
    errors.extend(validate_healthy_setup_raw_evidence(fixture, rel_path))
    errors.extend(validate_report_source_raw_evidence(fixture, rel_path))
    errors.extend(validate_dead_chip_raw_evidence(fixture, rel_path))
    errors.extend(validate_control_session_raw_evidence(fixture, rel_path))
    errors.extend(validate_failed_pause_raw_evidence(fixture, rel_path))
    errors.extend(validate_print_raw_evidence(fixture, rel_path))
    errors.extend(validate_identity_raw_evidence(fixture, rel_path))
    errors.extend(validate_identity_conflict_result(fixture, rel_path))
    errors.extend(validate_versioned_correction_evidence(fixture, rel_path))
    errors.extend(validate_mutation_classification(fixture, rel_path))
    errors.extend(validate_mutation_preflights(fixture, rel_path))
    errors.extend(validate_post_mutation_identity_binding(fixture, rel_path))
    errors.extend(validate_lease_lifecycle(fixture, rel_path))

    # 7. Declared schema types apply to both replay inputs and normalized
    # evaluator outputs.
    data_types = fixture.get("dataTypes") or {}
    for key, value in data_types.items():
        if not isinstance(value, str):
            errors.append(
                f"{rel_path}: dataTypes['{key}'] must be a string per "
                f"schema.json, got {value!r}"
            )

    normalized = fixture.get("normalizedResults") or {}

    def validate_normalized_values(value, value_path):
        if isinstance(value, dict):
            for key, child in value.items():
                child_path = f"{value_path}.{key}"
                declared = data_types.get(key)
                if declared is None:
                    errors.append(
                        f"{rel_path}: {child_path} is absent from dataTypes"
                    )
                elif not json_type_matches(child, declared):
                    errors.append(
                        f"{rel_path}: {child_path} declares {declared} "
                        f"but contains {type(child).__name__}"
                    )
                validate_normalized_values(child, child_path)
        elif isinstance(value, list):
            for index, child in enumerate(value):
                validate_normalized_values(child, f"{value_path}[{index}]")

    validate_normalized_values(normalized, "normalizedResults")

    # 8. Result oracles must agree with normalized workflow outcomes.
    expected_result = fixture.get("expectedResult")
    if "result" not in normalized:
        errors.append(
            f"{rel_path}: normalizedResults.result is required for every oracle"
        )
    elif normalized["result"] != expected_result:
        errors.append(
            f"{rel_path}: normalizedResults.result {normalized['result']!r} "
            f"does not match expectedResult {expected_result!r}"
        )
    normalized_pass = normalized.get("pass")
    if expected_result in EXPECTED_PASS_BY_RESULT:
        should_pass = EXPECTED_PASS_BY_RESULT[expected_result]
        if not isinstance(normalized_pass, bool):
            errors.append(
                f"{rel_path}: normalizedResults.pass must be a boolean "
                f"when expectedResult is {expected_result}"
            )
        elif normalized_pass != should_pass:
            errors.append(
                f"{rel_path}: normalizedResults.pass must be {should_pass} "
                f"when expectedResult is {expected_result}"
            )

    return errors


def validate_inventory(manifest: dict) -> list:
    """Compare replay-selection and audit metadata in the fixture inventory
    with the fixtures actually on disk, bidirectionally."""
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
    inventory_fields = (
        "sourceHash",
        "redacted",
        "expectedResult",
        "firmwareFamily",
        "firmwareVersion",
        "expectedParserOutput",
        "redactionChecklist",
        "provenance",
        "sourceHashReferences",
    )
    inventory = {
        entry.get("name", ""): {
            field: entry.get(field) for field in inventory_fields
        }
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
        provenance = parsed.get("provenance")
        capture_hash = (
            provenance.get("captureHash")
            if isinstance(provenance, dict)
            else None
        )
        source_hash_references = (
            [capture_hash]
            if parsed.get("sourceClass") == "sanitized-capture" and capture_hash
            else []
        )
        on_disk[name] = {
            "sourceHash": canonical_source_hash(parsed),
            "redacted": parsed.get("redacted"),
            "expectedResult": parsed.get("expectedResult"),
            "firmwareFamily": parsed.get("firmwareFamily"),
            "firmwareVersion": parsed.get("firmwareVersion"),
            "expectedParserOutput": parsed.get("normalizedResults"),
            "redactionChecklist": parsed.get("redactionChecklist"),
            "provenance": provenance,
            "sourceHashReferences": source_hash_references,
        }

    missing_required = sorted(REQUIRED_FIXTURE_NAMES - set(on_disk))
    if missing_required:
        errors.append(
            "required fixture corpus is incomplete; missing: "
            + ", ".join(missing_required)
        )

    for name in sorted(set(on_disk) - set(inventory)):
        errors.append(f"manifest inventory missing fixture present on disk: {name}")
    for name in sorted(set(inventory) - set(on_disk)):
        errors.append(f"manifest inventory lists fixture absent from disk: {name}")
    for name in sorted(set(inventory) & set(on_disk)):
        for field in inventory_fields:
            if inventory[name][field] != on_disk[name][field]:
                errors.append(
                    f"manifest inventory {field} stale for {name}: manifest "
                    f"{inventory[name][field]!r} vs fixture {on_disk[name][field]!r}"
                )
    return errors


def validate_manifest(manifest_path=None, schema_path=None) -> list:
    """Validate the manifest instance, corpus schema, and fixture references."""
    errors = []
    manifest_path = manifest_path or MANIFEST_PATH
    schema_path = schema_path or SCHEMA_PATH

    if not manifest_path.exists():
        errors.append("manifest.json does not exist")
        return errors
    if not schema_path.exists():
        errors.append("schema.json does not exist")
        return errors

    manifest, parse_error = validate_json_parses(manifest_path)
    if parse_error:
        return [f"manifest.json does not parse as valid JSON ({parse_error})"]
    if not isinstance(manifest, dict):
        return [
            f"manifest.json root must be a JSON object, got {type(manifest).__name__}"
        ]
    schema, schema_error = validate_json_parses(schema_path)
    if schema_error:
        return [f"schema.json does not parse as valid JSON ({schema_error})"]
    if not isinstance(schema, dict):
        return [f"schema.json root must be a JSON object, got {type(schema).__name__}"]

    errors.extend(validate_schema_value(manifest, schema, "manifest.json"))
    items = schema.get("$defs", {}).get("fixture")
    if not isinstance(items, dict):
        errors.append("schema.json $defs.fixture is missing")
        return errors

    corpus_source_classes = set()
    for fixture_path in discover_fixture_files():
        fixture, fixture_error = validate_json_parses(fixture_path)
        if fixture_error is None and isinstance(fixture, dict):
            source_class = fixture.get("sourceClass")
            if source_class in VALID_SOURCE_CLASSES:
                corpus_source_classes.add(source_class)
    expected_manifest_source_class = (
        next(iter(corpus_source_classes))
        if len(corpus_source_classes) == 1
        else "mixed"
    )
    if manifest.get("sourceClass") != expected_manifest_source_class:
        errors.append(
            "manifest.json sourceClass "
            f"{manifest.get('sourceClass')!r} disagrees with corpus aggregate "
            f"{expected_manifest_source_class!r}"
        )
    item_required = items.get("required", [])
    for field in REQUIRED_FIXTURE_FIELDS:
        if field not in item_required:
            errors.append(f"schema.json $defs.fixture.required must include '{field}'")
    if items.get("type") != "object":
        errors.append("schema.json $defs.fixture must be type 'object'")
    if items.get("additionalProperties") is not False:
        errors.append("schema.json $defs.fixture must reject additional properties")

    result_enum = (
        items.get("properties", {}).get("expectedResult", {}).get("enum")
    )
    if result_enum != list(VALID_RESULTS):
        errors.append(
            f"schema.json fixture expectedResult enum must match {list(VALID_RESULTS)}"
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


def main(argv=None) -> int:
    argv = sys.argv[1:] if argv is None else argv
    if argv:
        if len(argv) != 2 or argv[0] != "--source-hash":
            print(
                "usage: validate-fixtures.py [--source-hash FIXTURE]",
                file=sys.stderr,
            )
            return 2
        path = Path(argv[1])
        try:
            fixture, parse_error = validate_json_parses(path)
        except OSError as exc:
            print(f"cannot read fixture: {exc}", file=sys.stderr)
            return 2
        if parse_error or not isinstance(fixture, dict):
            print(
                f"invalid fixture JSON: {parse_error or 'root must be an object'}",
                file=sys.stderr,
            )
            return 2
        print(canonical_source_hash(fixture))
        return 0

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
