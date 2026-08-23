#!/usr/bin/env python3
"""Build a path-preserving public-safe legacy source and skill archive."""

from __future__ import annotations

import argparse
from collections import Counter
import hashlib
import json
from pathlib import Path
import re
import shutil
from typing import Callable


SCRIPT_SUFFIXES = {".py", ".sh", ".ps1", ".mjs"}
SANITIZER_VERSION = "2026-08-22.1"

PRIVATE_IP_RE = re.compile(
    r"\b(?:10(?:\.\d{1,3}){3}|192\.168(?:\.\d{1,3}){2}|"
    r"172\.(?:1[6-9]|2\d|3[01])(?:\.\d{1,3}){2})\b"
)
MAC_RE = re.compile(r"(?i)\b(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2}\b")
MAC_KEY_RE = re.compile(r"(?i)\b[0-9a-f]{12}\b")
UUID_RE = re.compile(
    r"(?i)\b[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-"
    r"[89ab][0-9a-f]{3}-[0-9a-f]{12}\b"
)
EMAIL_RE = re.compile(r"(?i)\b[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}\b")
POOL_URL_RE = re.compile(r"(?i)stratum\+tcp://[^\s'\"\x60,;)]+")
GOOGLE_URL_RE = re.compile(
    r"(?i)https?://(?:drive|docs)\.google\.com/[^\s'\"\x60)]+"
)
BTC_ACCOUNT_RE = re.compile(
    r"(?<![A-Za-z0-9])(?:[13][a-km-zA-HJ-NP-Z1-9]{25,34}|"
    r"bc1[ac-hj-np-z02-9]{11,71})(?![A-Za-z0-9])"
)
ALT_ACCOUNT_RE = re.compile(
    r"(?<![A-Za-z0-9])(?:ltc1[ac-hj-np-z02-9]{11,71}|"
    r"[LMD][a-km-zA-HJ-NP-Z1-9]{25,50}|0x[0-9a-fA-F]{40})"
    r"(?![A-Za-z0-9])"
)
PHONE_RE = re.compile(r"(?<!\d)(?:\+?1[ .-]?)?\(?\d{3}\)?[ .-]?\d{3}[ .-]?\d{4}(?!\d)")
PRINTER_RE = re.compile(r"(?i)HP_DeskJet_2700(?:-\d+)?")

SENSITIVE_NAME = (
    r"(?:password|passwd|pwd|passphrase|token|secret|credential|creds?|"
    r"api[_-]?key|private[_-]?key|authorization|cookie|worker|"
    r"pool[_-]?(?:user|worker)|username|auth|user|pass)"
)
QUOTED_ASSIGNMENT_RE = re.compile(
    rf"(?i)(?P<prefix>(?:[\w.\-\[\]'\"]*{SENSITIVE_NAME}"
    rf"[\w.\-\[\]'\"]*)\s*(?::|=)\s*)(?P<quote>['\"])"
    rf"(?P<value>.*?)(?P=quote)"
)
CLI_SECRET_RE = re.compile(
    r"(?i)(?P<prefix>(?:--?password|--?passwd|--?token|--?secret|"
    r"--?credential|--?api-key|-Password|-Token)\s+)"
    r"(?P<quote>['\"]?)(?P<value>[^\s'\"\x60;]+)(?P=quote)"
)
PYTHON_SECRET_LIST_RE = re.compile(
    rf"(?ims)^(?P<prefix>\s*[A-Za-z_][\w]*{SENSITIVE_NAME}[\w]*\s*=\s*)"
    r"\[(?P<body>.*?)\]"
)
POWERSHELL_SECRET_ARRAY_RE = re.compile(
    rf"(?ims)^(?P<prefix>\s*\$[\w-]*{SENSITIVE_NAME}[\w-]*\s*=\s*@?\()"
    r"(?P<body>.*?)(?P<suffix>\))"
)
IDENTITY_ASSIGNMENT_RE = re.compile(
    r"(?i)(?P<prefix>\$?(?:[A-Za-z_][\w-]*?)?(?:mac|serial)[\w-]*"
    r"\s*(?::|=)\s*)(?P<quote>['\"])"
    r"(?P<value>.*?)(?P=quote)"
)


def sha256_bytes(value: bytes) -> str:
    return hashlib.sha256(value).hexdigest()


def stable_number(value: str, minimum: int, span: int) -> int:
    digest = hashlib.sha256(value.lower().encode("utf-8")).digest()
    return minimum + int.from_bytes(digest[:4], "big") % span


def replacement(
    counter: Counter[str], label: str, value: str, render: Callable[[str], str]
) -> str:
    counter[label] += 1
    return render(value)


def sanitize_path_component(component: str) -> str:
    if re.fullmatch(r"(?i)[0-9a-f]{12}", component):
        number = stable_number(component, 1, 65534)
        return f"02000000{number:04x}"
    return component


def sanitize_relative_path(path: Path) -> Path:
    return Path(*(sanitize_path_component(part) for part in path.parts))


def sanitize_text(text: str) -> tuple[str, Counter[str]]:
    counts: Counter[str] = Counter()
    pool_hosts: dict[str, int] = {}

    def private_ip(match: re.Match[str]) -> str:
        return replacement(
            counts,
            "private_ipv4",
            match.group(0),
            lambda value: f"192.0.2.{stable_number(value, 1, 254)}",
        )

    def mac(match: re.Match[str]) -> str:
        value = match.group(0)
        number = stable_number(value, 1, 65534)
        separator = ":" if ":" in value else "-"
        rendered = f"02{separator}00{separator}00{separator}00{separator}{number >> 8:02x}{separator}{number & 255:02x}"
        if value.upper() == value:
            rendered = rendered.upper()
        return replacement(counts, "mac", value, lambda _: rendered)

    def mac_key(match: re.Match[str]) -> str:
        value = match.group(0)
        number = stable_number(value, 1, 65534)
        rendered = f"02000000{number:04x}"
        if value.upper() == value:
            rendered = rendered.upper()
        return replacement(counts, "mac_key", value, lambda _: rendered)

    def pool_url(match: re.Match[str]) -> str:
        value = match.group(0)
        if value not in pool_hosts:
            pool_hosts[value] = len(pool_hosts) + 1
        rendered = f"stratum+tcp://pool{pool_hosts[value]}.example.invalid:3333"
        return replacement(counts, "pool_url", value, lambda _: rendered)

    def quoted_assignment(match: re.Match[str]) -> str:
        value = match.group("value")
        if value == "<REDACTED_SECRET>":
            return match.group(0)
        counts["secret_assignment"] += 1
        return (
            match.group("prefix")
            + match.group("quote")
            + "<REDACTED_SECRET>"
            + match.group("quote")
        )

    def cli_secret(match: re.Match[str]) -> str:
        counts["cli_secret"] += 1
        quote = match.group("quote")
        return match.group("prefix") + quote + "<REDACTED_SECRET>" + quote

    def identity_assignment(match: re.Match[str]) -> str:
        counts["identity_assignment"] += 1
        return (
            match.group("prefix")
            + match.group("quote")
            + "<REDACTED_IDENTITY>"
            + match.group("quote")
        )

    def python_secret_list(match: re.Match[str]) -> str:
        counts["secret_list"] += 1
        return match.group("prefix") + '["<REDACTED_SECRET>"]'

    def powershell_secret_array(match: re.Match[str]) -> str:
        counts["secret_array"] += 1
        return (
            match.group("prefix")
            + "\n    \"<REDACTED_SECRET>\"\n"
            + match.group("suffix")
        )

    text = PRIVATE_IP_RE.sub(private_ip, text)
    text = MAC_RE.sub(mac, text)
    text = MAC_KEY_RE.sub(mac_key, text)
    text = POOL_URL_RE.sub(pool_url, text)
    text = GOOGLE_URL_RE.sub(
        lambda match: replacement(
            counts, "private_source_url", match.group(0), lambda _: "https://source.example.invalid/redacted"
        ),
        text,
    )
    text = BTC_ACCOUNT_RE.sub(
        lambda match: replacement(
            counts, "pool_account", match.group(0), lambda _: "REDACTED_POOL_ACCOUNT"
        ),
        text,
    )
    text = ALT_ACCOUNT_RE.sub(
        lambda match: replacement(
            counts, "pool_account", match.group(0), lambda _: "REDACTED_POOL_ACCOUNT"
        ),
        text,
    )
    text = EMAIL_RE.sub(
        lambda match: replacement(
            counts, "email", match.group(0), lambda _: "operator@example.invalid"
        ),
        text,
    )
    text = PHONE_RE.sub(
        lambda match: replacement(
            counts, "phone", match.group(0), lambda _: "202-555-0100"
        ),
        text,
    )
    text = UUID_RE.sub(
        lambda match: replacement(
            counts,
            "uuid",
            match.group(0),
            lambda _: "00000000-0000-4000-8000-000000000000",
        ),
        text,
    )
    text = PRINTER_RE.sub(
        lambda match: replacement(
            counts, "printer", match.group(0), lambda _: "TEST_PRINTER"
        ),
        text,
    )
    text = re.sub(
        r"(?i)\b(?:sha256asicboost\.auto\.nicehash\.com|"
        r"mine\.ocean\.xyz|us1\.sbicrypto\.com)(?::\d+)?",
        lambda match: replacement(
            counts, "pool_host", match.group(0), lambda _: "pool.example.invalid:3333"
        ),
        text,
    )
    text = re.sub(
        r"(?i)\bpve\.localdomain\b",
        lambda match: replacement(
            counts, "internal_hostname", match.group(0), lambda _: "hypervisor.example.invalid"
        ),
        text,
    )
    text = POWERSHELL_SECRET_ARRAY_RE.sub(powershell_secret_array, text)
    text = PYTHON_SECRET_LIST_RE.sub(python_secret_list, text)
    text = QUOTED_ASSIGNMENT_RE.sub(quoted_assignment, text)
    text = CLI_SECRET_RE.sub(cli_secret, text)
    text = IDENTITY_ASSIGNMENT_RE.sub(identity_assignment, text)
    text = "\n".join(line.rstrip(" \t\r") for line in text.splitlines()).rstrip() + "\n"
    return text, counts


def write_sanitized(
    source: Path,
    destination: Path,
    entries: list[dict[str, object]],
    archive_class: str,
    logical_path: str,
) -> None:
    raw = source.read_bytes()
    text = raw.decode("utf-8-sig")
    sanitized, counts = sanitize_text(text)
    encoded = sanitized.encode("utf-8")
    destination.parent.mkdir(parents=True, exist_ok=True)
    destination.write_bytes(encoded)
    previous_work_index = destination.parts.index("previous-work")
    tracked_path = Path(*destination.parts[previous_work_index:]).as_posix()
    entries.append(
        {
            "archive_class": archive_class,
            "path": tracked_path,
            "logical_source_path": logical_path,
            "source_sha256": sha256_bytes(raw),
            "sanitized_sha256": sha256_bytes(encoded),
            "replacement_counts": dict(sorted(counts.items())),
        }
    )


def write_version_groups(
    entries: list[dict[str, object]], archive_class: str, output: Path
) -> None:
    groups: dict[str, list[str]] = {}
    for entry in entries:
        if entry["archive_class"] != archive_class:
            continue
        source_hash = str(entry["source_sha256"])
        groups.setdefault(source_hash, []).append(str(entry["path"]))
    lines = ["source_sha256\tcopy_count\ttracked_paths"]
    for source_hash, paths in sorted(groups.items()):
        lines.append(f"{source_hash}\t{len(paths)}\t{';'.join(sorted(paths))}")
    output.parent.mkdir(parents=True, exist_ok=True)
    output.write_text("\n".join(lines) + "\n", encoding="utf-8")


def validate_output(roots: tuple[Path, ...]) -> list[str]:
    failures: list[str] = []
    for root in roots:
        for path in sorted(item for item in root.rglob("*") if item.is_file()):
            text = path.read_text(encoding="utf-8")
            checks = {
                "private IPv4": PRIVATE_IP_RE,
                "Google private source URL": GOOGLE_URL_RE,
                "cryptocurrency account": BTC_ACCOUNT_RE,
                "alternate cryptocurrency account": ALT_ACCOUNT_RE,
            }
            for label, pattern in checks.items():
                if pattern.search(text):
                    failures.append(f"{path.as_posix()}: remaining {label}")
            for match in POOL_URL_RE.finditer(text):
                if ".example.invalid:" not in match.group(0):
                    failures.append(f"{path.as_posix()}: remaining live pool URL")
            for match in QUOTED_ASSIGNMENT_RE.finditer(text):
                if match.group("value") != "<REDACTED_SECRET>":
                    failures.append(f"{path.as_posix()}: remaining quoted secret assignment")
            for match in CLI_SECRET_RE.finditer(text):
                if match.group("value") != "<REDACTED_SECRET>":
                    failures.append(f"{path.as_posix()}: remaining CLI secret")
            for match in IDENTITY_ASSIGNMENT_RE.finditer(text):
                if match.group("value") != "<REDACTED_IDENTITY>":
                    failures.append(f"{path.as_posix()}: remaining identity assignment")
    return failures


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--raw-root", type=Path, required=True)
    parser.add_argument("--repo-root", type=Path, required=True)
    parser.add_argument("--replace-existing", action="store_true")
    args = parser.parse_args()

    raw_root = args.raw_root.resolve()
    repo_root = args.repo_root.resolve()
    script_root = repo_root / "previous-work/scripts/full-sanitized"
    skill_root = repo_root / "previous-work/skills/history/full-sanitized"
    manifest_path = repo_root / "previous-work/SANITIZATION-MANIFEST.json"

    existing = [path for path in (script_root, skill_root, manifest_path) if path.exists()]
    if existing and not args.replace_existing:
        parser.error(f"output already exists: {existing[0]}")
    preserved_readmes: dict[Path, str] = {}
    if args.replace_existing:
        for directory in (script_root, skill_root):
            if directory.exists():
                readme = directory / "README.md"
                if readme.is_file():
                    preserved_readmes[readme] = readme.read_text(encoding="utf-8")
                shutil.rmtree(directory)
        manifest_path.unlink(missing_ok=True)

    entries: list[dict[str, object]] = []

    script_sources = sorted(
        path
        for path in raw_root.rglob("*")
        if path.is_file() and path.suffix.lower() in SCRIPT_SUFFIXES
    )
    for source in script_sources:
        relative = source.relative_to(raw_root)
        safe_relative = sanitize_relative_path(relative)
        destination = script_root / safe_relative
        write_sanitized(
            source,
            destination,
            entries,
            "script",
            safe_relative.as_posix(),
        )

    skill_sources = sorted(path for path in raw_root.rglob("SKILL.md") if path.is_file())
    for source in skill_sources:
        relative = sanitize_relative_path(source.relative_to(raw_root))
        destination = skill_root / "source-snapshots" / relative
        write_sanitized(
            source,
            destination,
            entries,
            "skill_snapshot",
            relative.as_posix(),
        )

    proposal_root = raw_root / "openclaw-vm111/skill-workshop-proposals"
    for proposal_dir in sorted(path for path in proposal_root.iterdir() if path.is_dir()):
        safe_id = proposal_dir.name
        proposal = proposal_dir / "PROPOSAL.md"
        if proposal.is_file():
            write_sanitized(
                proposal,
                skill_root / "proposals" / safe_id / "PROPOSAL.md",
                entries,
                "skill_proposal",
                f"{safe_id}/PROPOSAL.md",
            )
        rollback = proposal_dir / "rollback.json"
        if rollback.is_file():
            data = json.loads(rollback.read_text(encoding="utf-8"))
            previous = data.get("previousContent")
            if isinstance(previous, str):
                synthetic_source = skill_root / ".rollback-source.tmp"
                synthetic_source.parent.mkdir(parents=True, exist_ok=True)
                synthetic_source.write_text(previous, encoding="utf-8")
                try:
                    write_sanitized(
                        synthetic_source,
                        skill_root / "proposals" / safe_id / "PREVIOUS.md",
                        entries,
                        "skill_previous_version",
                        f"{safe_id}/rollback.previousContent",
                    )
                finally:
                    synthetic_source.unlink(missing_ok=True)

    for readme, content in preserved_readmes.items():
        readme.parent.mkdir(parents=True, exist_ok=True)
        readme.write_text(content, encoding="utf-8")

    write_version_groups(
        entries, "script", script_root / "VERSION-GROUPS.tsv"
    )
    write_version_groups(
        entries, "skill_proposal", skill_root / "PROPOSAL-VERSION-GROUPS.tsv"
    )

    failures = validate_output((script_root, skill_root))
    if failures:
        for failure in failures:
            print(failure)
        raise SystemExit(f"sanitization validation failed with {len(failures)} finding(s)")

    summary = Counter(str(entry["archive_class"]) for entry in entries)
    manifest = {
        "schema": "asic-testbench.sanitized-archive-manifest.v1",
        "sanitizer_version": SANITIZER_VERSION,
        "source_script_count": len(script_sources),
        "archive_counts": dict(sorted(summary.items())),
        "entries": entries,
    }
    manifest_path.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
    print(json.dumps({"source_script_count": len(script_sources), "archive_counts": summary}))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
