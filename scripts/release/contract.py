"""Offline release contracts. No registry, credential-store or deployment access."""
import base64
import hashlib
import json
import os
import re
import stat
import subprocess
import tempfile
from pathlib import Path

MAX_DOCUMENT_BYTES = 1024 * 1024
IMAGE_ROLES = {"web", "worker", "scheduler", "proxy", "database", "miner-agent"}
REQUIRED_ARTIFACTS = {
    "compose.json", "release-notes.md", "sbom.spdx.json", "provenance.json", "notices.txt",
    "source.tar", "bootstrap.raw", "appliance.ova",
}
SEMVER = re.compile(r"(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?")
SHA256 = re.compile(r"[0-9a-f]{64}")
REGISTRY_LABEL = r"[a-z0-9](?:[a-z0-9-]*[a-z0-9])?"
REPOSITORY_COMPONENT = r"[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*"
IMAGE = re.compile(rf"{REGISTRY_LABEL}(?:\.{REGISTRY_LABEL})*(?::([1-9][0-9]{{0,4}}))?/"
                   rf"{REPOSITORY_COMPONENT}(?:/{REPOSITORY_COMPONENT})*@sha256:[0-9a-f]{{64}}")


def require(condition):
    if not condition:
        # Never echo candidate input, filenames, credentials or parser errors.
        raise ValueError("invalid_release_candidate")


def exact(value, keys):
    require(isinstance(value, dict) and set(value) == set(keys))


def integer(value, minimum=0, maximum=2**53 - 1):
    require(type(value) is int and minimum <= value <= maximum)


def digest(value):
    require(isinstance(value, str) and SHA256.fullmatch(value) is not None)


def version(value):
    require(isinstance(value, str) and len(value) <= 96)
    match = SEMVER.fullmatch(value)
    require(match is not None)
    for part in (match[4] or "").split("."):
        require(not (len(part) > 1 and part.isdigit() and part.startswith("0")))
    return tuple(int(match[index]) for index in (1, 2, 3))


def version_order(value):
    release = version(value)
    suffix = SEMVER.fullmatch(value)[4]
    identifiers = tuple((0, int(part)) if part.isdigit() else (1, part)
                        for part in suffix.split(".")) if suffix else ()
    return release + (1 if suffix is None else 0, identifiers)


def _pairs(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result)
        result[key] = value
    return result


def decode(raw, *, max_bytes=MAX_DOCUMENT_BYTES):
    require(isinstance(raw, bytes) and 0 < len(raw) <= max_bytes)
    try:
        return json.loads(raw, object_pairs_hook=_pairs,
                          parse_float=lambda _: require(False),
                          parse_constant=lambda _: require(False))
    except (ValueError, UnicodeError, RecursionError):
        raise ValueError("invalid_release_candidate") from None


DEVELOPMENT_UPDATE_STATES = {
    'disabled', 'checking', 'downloading', 'current', 'download_failed', 'waiting_idle', 'acquiring',
    'backing_up', 'activating', 'rolling_back', 'release_pending', 'rolled_back',
    'rejected', 'recovery_required',
}


def read_development_update_status(path):
    try:
        status = decode(path.read_bytes())
        require(isinstance(status, dict) and isinstance(status.get('state'), str)
                and status['state'] in DEVELOPMENT_UPDATE_STATES)
        if status['state'] == 'release_pending':
            require(status.get('completion_state') in ('disabled', 'waiting_idle', 'current', 'rolled_back', 'rejected'))
        return status
    except (OSError, ValueError):
        return {'state': 'recovery_required'}


def canonical(value):
    try:
        raw = json.dumps(value, sort_keys=True, ensure_ascii=True, separators=(",", ":"),
                         allow_nan=False).encode("ascii")
        require(decode(raw) == value)
        return raw
    except (TypeError, ValueError, RecursionError):
        raise ValueError("invalid_release_candidate") from None


def validate_manifest(value):
    exact(value, {"schema_version", "version", "channel", "sequence", "source_sha",
                  "created_at", "expires_at", "minimum_bootstrap", "migrations", "images", "artifacts", "rollout"})
    require(value["schema_version"] == 1 and type(value["schema_version"]) is int)
    version(value["version"])
    require(value["channel"] in ("stable", "beta"))
    require(value["rollout"] in ("candidate", "available", "revoked"))
    require(value["channel"] != "stable" or "-" not in value["version"])
    integer(value["sequence"], 1)
    require(isinstance(value["source_sha"], str) and re.fullmatch(r"[0-9a-f]{40}", value["source_sha"]) is not None)
    integer(value["created_at"], 1)
    integer(value["expires_at"], value["created_at"] + 1)
    version(value["minimum_bootstrap"])
    exact(value["migrations"], {"minimum", "maximum"})
    integer(value["migrations"]["minimum"])
    integer(value["migrations"]["maximum"], value["migrations"]["minimum"])
    exact(value["images"], IMAGE_ROLES)
    for role, image in value["images"].items():
        exact(image, {"reference", "platform"})
        require(isinstance(image["reference"], str) and len(image["reference"]) <= 512
                and IMAGE.fullmatch(image["reference"]) is not None)
        port = IMAGE.fullmatch(image["reference"])[1]
        require(port is None or int(port) <= 65535)
        require(image["platform"] in ("linux/amd64", "linux/arm64"))
    require(len({image["platform"] for image in value["images"].values()}) == 1)
    require(all(value["images"][role] == value["images"]["web"] for role in ("worker", "scheduler")))
    exact(value["artifacts"], REQUIRED_ARTIFACTS)
    for artifact in value["artifacts"].values():
        exact(artifact, {"sha256", "size"})
        digest(artifact["sha256"])
        integer(artifact["size"], 1, 64 * 1024**3)
    return value


def _openssl(arguments):
    try:
        result = subprocess.run(["openssl", *arguments], capture_output=True, timeout=5, check=False)
        require(result.returncode == 0)
        return result.stdout
    except (OSError, subprocess.TimeoutExpired):
        raise ValueError("release_crypto_unavailable") from None


def public_key_id(pem):
    require(isinstance(pem, str) and pem.isascii() and 0 < len(pem) <= 256 and "PRIVATE" not in pem)
    with tempfile.TemporaryDirectory(prefix="asic-release-key-") as directory:
        key = Path(directory) / "public.pem"
        key.write_text(pem, encoding="ascii")
        der = _openssl(["pkey", "-pubin", "-in", str(key), "-outform", "DER"])
    # RFC 8410 SubjectPublicKeyInfo prefix for a raw 32-byte Ed25519 public key.
    require(len(der) == 44 and der[:12] == bytes.fromhex("302a300506032b6570032100"))
    return hashlib.sha256(der).hexdigest()


def verify_signed(envelope, trusted_keys, now, policy):
    """Trusted keys, time and installed state must come from outside the candidate."""
    exact(envelope, {"manifest", "key_id", "signature"})
    manifest = validate_manifest(envelope["manifest"])
    digest(envelope["key_id"])
    integer(now, 1)
    require(isinstance(trusted_keys, dict) and envelope["key_id"] in trusted_keys)
    key = trusted_keys[envelope["key_id"]]
    exact(key, {"public_key", "not_before", "expires_at", "revoked"})
    integer(key["not_before"], 1)
    integer(key["expires_at"], key["not_before"] + 1)
    require(key["revoked"] is False and key["not_before"] <= manifest["created_at"] <= now
            < min(key["expires_at"], manifest["expires_at"]))
    require(public_key_id(key["public_key"]) == envelope["key_id"])
    exact(policy, {"channel", "minimum_sequence", "minimum_version", "bootstrap_version", "schema_version", "revoked_digests"})
    require(policy["channel"] in ("stable", "beta"))
    integer(policy["minimum_sequence"], 1)
    integer(policy["schema_version"])
    require(isinstance(policy["revoked_digests"], list))
    for revoked in policy["revoked_digests"]:
        digest(revoked)
    require(manifest["rollout"] == "available" and manifest["channel"] == policy["channel"]
            and manifest["sequence"] >= policy["minimum_sequence"]
            and version_order(manifest["version"]) >= version_order(policy["minimum_version"])
            and version(policy["bootstrap_version"]) >= version(manifest["minimum_bootstrap"])
            and "-" not in policy["bootstrap_version"]
            and manifest["migrations"]["minimum"] <= policy["schema_version"] <= manifest["migrations"]["maximum"])
    content_digests = [artifact["sha256"] for artifact in manifest["artifacts"].values()]
    content_digests += [image["reference"].split("@sha256:")[1] for image in manifest["images"].values()]
    content_digests.append(hashlib.sha256(canonical(manifest)).hexdigest())
    require(not set(content_digests).intersection(policy["revoked_digests"]))
    verify_signature(manifest, envelope["signature"], key["public_key"])
    return manifest


def verify_signature(payload, encoded, public_key):
    """Verify a detached Ed25519 signature over canonical JSON."""
    try:
        require(isinstance(encoded, str) and len(encoded) == 88)
        signature = base64.b64decode(encoded, validate=True)
        require(len(signature) == 64 and base64.b64encode(signature).decode() == encoded)
    except (ValueError, TypeError):
        raise ValueError("invalid_release_candidate") from None
    with tempfile.TemporaryDirectory(prefix="asic-release-verify-") as directory:
        files = {name: Path(directory) / name for name in ("public.pem", "manifest.json", "signature.bin")}
        files["public.pem"].write_text(public_key, encoding="ascii")
        files["manifest.json"].write_bytes(canonical(payload))
        files["signature.bin"].write_bytes(signature)
        _openssl(["pkeyutl", "-verify", "-pubin", "-inkey", str(files["public.pem"]), "-rawin",
                  "-in", str(files["manifest.json"]), "-sigfile", str(files["signature.bin"])])


def verify_artifacts(manifest, directory):
    """Check supplied local files without extracting archives or following symlinks."""
    validate_manifest(manifest)
    directory = Path(directory)
    require(directory.is_dir() and not directory.is_symlink())
    verified = {}
    for name, expected in manifest["artifacts"].items():
        path = directory / name
        result = hashlib.sha256()
        try:
            descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        except OSError:
            raise ValueError("invalid_release_candidate") from None
        with os.fdopen(descriptor, "rb") as stream:
            metadata = os.fstat(stream.fileno())
            require(stat.S_ISREG(metadata.st_mode) and metadata.st_size == expected["size"])
            received = 0
            while block := stream.read(1024 * 1024):
                received += len(block)
                require(received <= expected["size"])
                result.update(block)
        require(received == expected["size"] and result.hexdigest() == expected["sha256"])
        verified[name] = result.hexdigest()
    return verified
