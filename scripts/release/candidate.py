#!/usr/bin/env python3
"""Inspect a supplied release candidate offline. Never publish or activate it."""
import argparse
from datetime import datetime
import hashlib
import json
import re
import sys
from pathlib import Path
from urllib.parse import urlsplit

from contract import MAX_DOCUMENT_BYTES, REQUIRED_ARTIFACTS, canonical, decode, digest, exact, require, validate_manifest, verify_artifacts, verify_signed


def compose(manifest):
    validate_manifest(manifest)
    return compose_images(manifest["images"])


def compose_images(images):
    environment = {
        "APP_ENV": "production", "APP_DEBUG": "false", "APP_KEY": "${APP_KEY:?supply an instance key}",
        "APP_URL": "${APP_URL:?supply an instance URL}", "DB_CONNECTION": "mariadb", "DB_HOST": "database",
        "DB_PORT": "3306", "DB_DATABASE": "${DB_DATABASE:?supply a database name}",
        "DB_USERNAME": "${DB_USERNAME:?supply a database user}", "DB_PASSWORD": "${DB_PASSWORD:?supply a database password}",
        "DB_URL": "", "QUEUE_CONNECTION": "database", "CACHE_STORE": "database", "SESSION_DRIVER": "database",
        "MINER_AGENT_TOKEN": "${MINER_AGENT_TOKEN:?supply an agent token}",
        "PRINT_LIVE_ENABLED": "false", "PRINT_TOPOLOGY_REVIEWED": "false",
    }
    services = {}
    for role in sorted(images):
        image = images[role]
        service = {
            "image": image["reference"], "platform": image["platform"], "restart": "unless-stopped",
            "cap_drop": ["ALL"], "security_opt": ["no-new-privileges:true"], "networks": ["application"], "mem_limit": "512m", "cpus": "1.0",
        }
        if role in ("web", "worker", "scheduler"):
            service.update({"user": "65534:65534", "environment": dict(environment),
                            "volumes": ["application-storage:/workspace/storage"],
                            "depends_on": {"database": {"condition": "service_healthy"}}})
        if role == "web":
            service["volumes"].append("fpm-socket:/run/testbench-fpm")
            service["healthcheck"] = {"test": ["CMD", "php-fpm", "-t"], "interval": "5s", "timeout": "3s", "retries": 12}
        elif role == "worker":
            service["command"] = ["php", "artisan", "queue:work", "--queue=default,printing", "--sleep=1", "--tries=3", "--timeout=30"]
            service["healthcheck"] = {"test": ["CMD", "php", "artisan", "about", "--only=environment"], "interval": "30s", "timeout": "5s", "retries": 3}
        elif role == "scheduler":
            service.update({"init": True, "stop_signal": "SIGTERM"})
            service["command"] = ["php", "artisan", "schedule:work"]
            service["healthcheck"] = {"test": ["CMD", "php", "artisan", "about", "--only=environment"], "interval": "30s", "timeout": "5s", "retries": 3}
        elif role == "proxy":
            service.update({"user": "101:101", "read_only": True, "tmpfs": ["/tmp"],
                            "group_add": ["65534"], "volumes": ["fpm-socket:/run/testbench-fpm:ro"],
                            "depends_on": {"web": {"condition": "service_healthy"}},
                            "healthcheck": {"test": ["CMD", "wget", "-q", "-O", "/dev/null", "http://127.0.0.1:8080/health"],
                                            "interval": "5s", "timeout": "3s", "retries": 12}})
        elif role == "database":
            # The official entrypoint needs its normal initialization capabilities.
            service.pop("cap_drop")
            service["mem_limit"] = "1g"
            service["cpus"] = "2.0"
            service.update({"environment": {"MARIADB_DATABASE": environment["DB_DATABASE"],
                                           "MARIADB_USER": environment["DB_USERNAME"],
                                           "MARIADB_PASSWORD": environment["DB_PASSWORD"],
                                           "MARIADB_ROOT_PASSWORD": "${MARIADB_ROOT_PASSWORD:?supply a database root password}"},
                            "volumes": ["database-data:/var/lib/mysql"],
                            "healthcheck": {"test": ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"],
                                            "interval": "2s", "timeout": "2s", "retries": 30}})
        elif role == "miner-agent":
            service.update({"profiles": ["replay-agent"], "user": "65534:65534", "read_only": True,
                            "environment": {"MINER_AGENT_TOKEN": environment["MINER_AGENT_TOKEN"]}})
        services[role] = service
    services["print-worker"] = {**services["worker"], "profiles": ["printing"], "command": ["php", "artisan", "queue:work", "--queue=printing", "--sleep=1", "--tries=1", "--timeout=25"]}
    services["firmware-worker"] = {
        "image": images["web"]["reference"], "platform": images["web"]["platform"],
        "profiles": ["disabled-adapters"], "user": "65534:65534", "read_only": True,
        "cap_drop": ["ALL"], "security_opt": ["no-new-privileges:true"], "networks": ["application"],
        "command": ["php", "-r", "fwrite(STDERR, 'Firmware worker is disabled.'); exit(78);"],
    }
    return {"name": "${COMPOSE_PROJECT_NAME:?choose an instance name}", "services": services,
            "volumes": {"database-data": {}, "application-storage": {}, "fpm-socket": {}},
            "networks": {"application": {"internal": True}}}


def generate_manifest(metadata, directory):
    """Bind supplied build metadata to existing local artifacts, without signing."""
    require(isinstance(metadata, dict) and "artifacts" not in metadata)
    directory = Path(directory)
    require(directory.is_dir() and not directory.is_symlink())
    artifacts = {}
    for name in sorted(REQUIRED_ARTIFACTS):
        path = directory / name
        require(path.is_file() and not path.is_symlink())
        result = hashlib.sha256()
        size = 0
        with path.open("rb") as stream:
            while block := stream.read(1024 * 1024):
                result.update(block)
                size += len(block)
                require(size <= 64 * 1024**3)
        artifacts[name] = {"sha256": result.hexdigest(), "size": size}
    manifest = validate_manifest({**metadata, "artifacts": artifacts})
    require(decode((directory / "compose.json").read_bytes()) == compose(manifest))
    return manifest


def source_sbom(root, source_sha):
    """Source dependency inventory only. Runtime OS inventories remain required."""
    root = Path(root)
    require(isinstance(source_sha, str) and len(source_sha) == 40 and all(c in "0123456789abcdef" for c in source_sha))
    lock = decode((root / "composer.lock").read_bytes())
    npm = decode((root / "package-lock.json").read_bytes())
    packages = []
    for package in lock["packages"] + lock["packages-dev"]:
        name = package["name"]
        licenses = package.get("license", [])
        expression = " OR ".join(licenses) if licenses else "NOASSERTION"
        item = {"name": name, "versionInfo": package["version"],
                "downloadLocation": "NOASSERTION", "licenseConcluded": "NOASSERTION",
                "licenseDeclared": expression, "copyrightText": "NOASSERTION", "filesAnalyzed": False,
                "sourceInfo": "composer.lock; " + package.get("source", package.get("dist", {})).get("reference", "NOASSERTION")}
        packages.append(item)
    for path, package in npm["packages"].items():
        if not path:
            continue
        name = path.split("node_modules/")[-1]
        packages.append({"name": name, "versionInfo": package["version"], "downloadLocation": "NOASSERTION",
                         "licenseDeclared": package.get("license", "NOASSERTION"), "licenseConcluded": "NOASSERTION",
                         "copyrightText": "NOASSERTION", "filesAnalyzed": False, "sourceInfo": "package-lock.json"})
    packages.sort(key=lambda item: (item["name"], item["versionInfo"]))
    for index, package in enumerate(packages):
        package["SPDXID"] = "SPDXRef-Package-" + str(index + 1)
    identity = hashlib.sha256(canonical(packages)).hexdigest()
    return {"spdxVersion": "SPDX-2.3", "dataLicense": "CC0-1.0", "SPDXID": "SPDXRef-DOCUMENT",
            "name": "asic-testbench-source-dependencies",
            "documentNamespace": "https://spdx.org/spdxdocs/asic-testbench-" + source_sha + "-" + identity,
            "creationInfo": {"created": "1970-01-01T00:00:00Z", "creators": ["Tool: asic-testbench-candidate-v1"]},
            "comment": "Locked source dependencies only. Not an OCI, OS, bootstrap or OVA SBOM. No vendor tools are bundled.",
            "packages": packages,
            "relationships": [{"spdxElementId": "SPDXRef-DOCUMENT", "relationshipType": "DESCRIBES",
                               "relatedSpdxElement": item["SPDXID"]} for item in packages]}


def verify_provenance(manifest, raw, expected_builder):
    """Check signed-manifest bindings; this does not authenticate a builder's identity."""
    validate_manifest(manifest)
    expected = manifest["artifacts"]["provenance.json"]
    require(isinstance(raw, bytes) and 0 < len(raw) <= MAX_DOCUMENT_BYTES
            and len(raw) == expected["size"] and hashlib.sha256(raw).hexdigest() == expected["sha256"])
    statement = decode(raw)
    exact(statement, {"_type", "subject", "predicateType", "predicate"})
    require(statement["_type"] == "https://in-toto.io/Statement/v1"
            and statement["predicateType"] == "https://slsa.dev/provenance/v1")
    subjects = {name: item["sha256"] for name, item in manifest["artifacts"].items() if name != "provenance.json"}
    subjects.update({"oci/" + role: image["reference"].split("@sha256:")[1]
                     for role, image in manifest["images"].items()})
    require(isinstance(statement["subject"], list) and len(statement["subject"]) == len(subjects))
    actual = {}
    for subject in statement["subject"]:
        exact(subject, {"name", "digest"})
        exact(subject["digest"], {"sha256"})
        name = subject["name"]
        require(isinstance(name, str) and name in subjects and name not in actual)
        digest(subject["digest"]["sha256"])
        actual[name] = subject["digest"]["sha256"]
    require(actual == subjects)
    predicate = statement["predicate"]
    exact(predicate, {"buildDefinition", "runDetails"})
    definition = predicate["buildDefinition"]
    exact(definition, {"buildType", "externalParameters", "resolvedDependencies"})
    require(definition["buildType"] == "https://github.com/RandomDevelopment/asic-testbench/release/v1")
    require(definition["externalParameters"] == {key: manifest[key] for key in ("source_sha", "version", "channel")})
    dependencies = definition["resolvedDependencies"]
    require(isinstance(dependencies, list) and 1 <= len(dependencies) <= 256)
    source_uri = "git+https://github.com/RandomDevelopment/asic-testbench"
    materials = set()
    for dependency in dependencies:
        exact(dependency, {"uri", "digest"})
        uri = dependency["uri"]
        require(isinstance(uri, str) and uri.isascii() and 0 < len(uri) <= 1024
                and all(33 <= ord(character) <= 126 for character in uri) and uri not in materials)
        materials.add(uri)
        if uri == source_uri:
            require(dependency["digest"] == {"gitCommit": manifest["source_sha"]})
        else:
            exact(dependency["digest"], {"sha256"})
            digest(dependency["digest"]["sha256"])
    require(source_uri in materials)
    details = predicate["runDetails"]
    exact(details, {"builder", "metadata"})
    exact(details["builder"], {"id"})
    https_identifier(expected_builder)
    require(details["builder"]["id"] == expected_builder)
    metadata = details["metadata"]
    exact(metadata, {"invocationId", "startedOn", "finishedOn"})
    https_identifier(metadata["invocationId"])
    started = provenance_time(metadata["startedOn"])
    finished = provenance_time(metadata["finishedOn"])
    require(0 <= started <= finished <= manifest["created_at"])
    return True


def https_identifier(value):
    require(isinstance(value, str) and value.isascii() and 0 < len(value) <= 1024
            and "\\" not in value and all(33 <= ord(character) <= 126 for character in value))
    try:
        parsed = urlsplit(value)
        require(parsed.scheme == "https" and bool(parsed.hostname) and parsed.username is None
                and parsed.password is None and not parsed.query and not parsed.fragment
                and (parsed.port is None or 1 <= parsed.port <= 65535))
    except ValueError:
        raise ValueError("invalid_release_candidate") from None


def provenance_time(value):
    require(isinstance(value, str) and re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z", value) is not None)
    try:
        return int(datetime.fromisoformat(value.replace("Z", "+00:00")).timestamp())
    except ValueError:
        raise ValueError("invalid_release_candidate") from None


GATES = {
    "current_head_ci", "independent_review", "image_reproducibility", "image_signatures", "runtime_sboms",
    "provenance", "lifecycle", "security_review", "threat_model", "sanitization", "notices", "documentation",
    "native_merge_enforcement", "owner_approval",
}


def readiness(manifest, evidence):
    validate_manifest(manifest)
    exact(evidence, {"schema_version", "source_sha", "manifest_sha256", "gates"})
    require(type(evidence["schema_version"]) is int and evidence["schema_version"] == 1)
    require(evidence["source_sha"] == manifest["source_sha"]
            and evidence["manifest_sha256"] == hashlib.sha256(canonical(manifest)).hexdigest())
    exact(evidence["gates"], GATES)
    failed = []
    for name, gate in sorted(evidence["gates"].items()):
        exact(gate, {"result", "evidence_sha256"})
        require(gate["result"] in ("passed", "failed", "not_run"))
        reference = gate["evidence_sha256"]
        if gate["result"] == "passed":
            require(isinstance(reference, str) and len(reference) == 64 and all(c in "0123456789abcdef" for c in reference))
        else:
            require(reference is None)
            failed.append(name)
    # This is a completeness check on supplied statements. It cannot authenticate reviewers or owner approval.
    return {"source_sha": manifest["source_sha"], "statements_complete": not failed, "blocked_gates": failed,
            "publication_authorized": False}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest="command", required=True)
    sbom = commands.add_parser("source-sbom", help="inventory locked source dependencies, not runtime packages")
    sbom.add_argument("--root", type=Path, required=True)
    sbom.add_argument("--source-sha", required=True)
    notices = commands.add_parser("notices", help="check the pinned notice inventory and render notices.txt")
    notices.add_argument("--root", type=Path, required=True)
    render = commands.add_parser("compose", help="render candidate input, without claiming signature verification")
    render.add_argument("--manifest", type=Path, required=True)
    generate = commands.add_parser("manifest", help="hash existing local artifacts into an unsigned candidate manifest")
    generate.add_argument("--metadata", type=Path, required=True)
    generate.add_argument("--artifacts", type=Path, required=True)
    verify = commands.add_parser("verify", help="verify a supplied signed envelope and all local artifacts")
    verify.add_argument("--envelope", type=Path, required=True)
    verify.add_argument("--trusted-keys", type=Path, required=True)
    verify.add_argument("--policy", type=Path, required=True)
    verify.add_argument("--artifacts", type=Path, required=True)
    verify.add_argument("--now", type=int, required=True)
    verify.add_argument("--builder-id", required=True, help="expected public builder ID from trusted operator policy")
    gate = commands.add_parser("readiness", help="fail closed on incomplete evidence statements")
    gate.add_argument("--manifest", type=Path, required=True)
    gate.add_argument("--evidence", type=Path, required=True)
    args = parser.parse_args(argv)
    try:
        if args.command == "source-sbom":
            result = source_sbom(args.root, args.source_sha)
        elif args.command == "notices":
            from notices import render as render_notices
            sys.stdout.buffer.write(render_notices(args.root))
            return 0
        elif args.command == "compose":
            result = compose(decode(args.manifest.read_bytes()))
        elif args.command == "manifest":
            result = generate_manifest(decode(args.metadata.read_bytes()), args.artifacts)
        elif args.command == "verify":
            manifest = verify_signed(decode(args.envelope.read_bytes()), decode(args.trusted_keys.read_bytes()),
                                     args.now, decode(args.policy.read_bytes()))
            hashes = verify_artifacts(manifest, args.artifacts)
            require(decode((args.artifacts / "compose.json").read_bytes()) == compose(manifest))
            with (args.artifacts / "provenance.json").open("rb") as stream:
                verify_provenance(manifest, stream.read(MAX_DOCUMENT_BYTES + 1), args.builder_id)
            result = {"source_sha": manifest["source_sha"], "verified_artifacts": hashes,
                      "provenance_consistent": True, "builder_authenticated": False, "publication_authorized": False}
        else:
            result = readiness(decode(args.manifest.read_bytes()), decode(args.evidence.read_bytes()))
        print(canonical(result).decode())
        return 1 if result.get("blocked_gates") else 0
    except (OSError, ValueError, KeyError, TypeError):
        print('{"error":"release_candidate_rejected"}', file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
