#!/usr/bin/env python3
"""Build and verify offline release evidence from reviewed Git inputs."""
import argparse
import base64
import copy
import csv
import hashlib
import io
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import sys
import tarfile
import tempfile
import time

from candidate import compose_images, https_identifier, source_sbom
from contract import MAX_DOCUMENT_BYTES, _openssl, canonical, decode, digest, exact, public_key_id, require, verify_signature
from notices import locked_dependencies, render

ROOT = Path(__file__).resolve().parents[2]
PROJECT = 'https://github.com/RandomDevelopment/asic-testbench'
WORKFLOW = '.github/workflows/release-evidence.yml'
SOURCE_BUILDER = PROJECT + '/scripts/release/attest.py'
BOOTSTRAP_BUILDER = PROJECT + '/scripts/release/bootstrap.py'
INPUTS = (WORKFLOW, '.github/workflows/development-release.yml', '.dockerignore', 'Dockerfile',
          'Dockerfile.agent', 'Dockerfile.observation', 'Dockerfile.proxy', 'compose.yaml', 'composer.lock',
          'package-lock.json', 'miner-agent/asic-rs/Cargo.lock',
          'scripts/release/build-lock.json', 'scripts/release/bootstrap.json', 'scripts/release/attest.py',
          'scripts/release/build.py', 'scripts/release/bootstrap.py', 'scripts/release/candidate.py',
          'scripts/release/contract.py', 'scripts/release/notices.py', 'docs/licenses/dependencies.json',
          'docs/licenses/livewire-frontend.json', 'docs/licenses/installed-os.tsv', 'docs/licenses/locked-apk.tsv')
SOURCE_PATHS = (*INPUTS, 'app', 'artisan', 'bootstrap/app.php', 'bootstrap/providers.php',
                'bootstrap/cache/.gitignore', 'composer.json',
                *('config/' + name + '.php' for name in (
                    'app', 'appliance', 'auth', 'cache', 'database', 'development', 'discovery',
                    'filesystems', 'livewire', 'logging', 'mail', 'miner-agent', 'printing',
                    'profiles', 'queue', 'services', 'session', 'trustedproxy')),
                'config/automatic-update-migrations.json', 'config/firmware-transitions.json', 'database/migrations', 'docker', 'docs/licenses',
                'miner-agent', 'package.json', 'public', 'resources', 'routes', 'scripts/release/refresh-cargo-notices.py',
                *('storage/' + name + '/.gitignore' for name in ('app', 'app/private', 'app/public', 'framework',
                    'framework/cache', 'framework/cache/data', 'framework/cache/locks', 'framework/sessions',
                    'framework/testing', 'framework/views', 'logs')),
                'README.md', 'THIRD_PARTY.md', 'UNLICENSE')
ARTIFACTS = ('source.tar', 'source.spdx.json', 'notices.txt', 'provenance.json')


def git(root, *args):
    result = subprocess.run(['git', '-C', str(root), *args], capture_output=True, check=False)
    require(result.returncode == 0)
    return result.stdout


def commit(root, sha, *, clean=False):
    require(re.fullmatch(r'[a-f0-9]{40}', sha) is not None)
    require(git(root, 'rev-parse', 'HEAD').decode().strip() == sha)
    if clean:
        require(not git(root, 'status', '--porcelain', '--untracked-files=normal'))
    return int(git(root, 'show', '-s', '--format=%ct', sha))


def sha256(raw):
    return hashlib.sha256(raw).hexdigest()


def git_materials(root, sha):
    return [{'uri': 'git+' + PROJECT, 'digest': {'gitCommit': sha}},
            *[{'uri': path, 'digest': {'sha256': sha256(git(root, 'show', sha + ':' + path))}}
              for path in sorted(INPUTS)]]


def statement(build_type, subjects, materials, parameters, builder):
    return {'_type': 'https://in-toto.io/Statement/v1',
            'subject': [{'name': name, 'digest': {'sha256': value}} for name, value in sorted(subjects.items())],
            'predicateType': 'https://slsa.dev/provenance/v1',
            'predicate': {'buildDefinition': {'buildType': PROJECT + '/' + build_type + '/v1',
                                              'externalParameters': parameters,
                                              'resolvedDependencies': materials},
                          'runDetails': {'builder': {'id': builder}}}}


def archive_source(root, sha):
    # Git rejects nonexistent literal pathspecs. Select the intersection for optional paths.
    entries = git(root, 'ls-tree', '-r', '-z', '--name-only', sha, '--', *SOURCE_PATHS).split(b'\0')
    paths = sorted(set(path.decode() for path in entries if path))
    require(bool(paths))
    archive = git(root, '-c', 'tar.umask=0002', 'archive', '--format=tar', sha, '--', *paths)
    with tarfile.open(fileobj=io.BytesIO(archive)) as source:
        members = set()
        for entry in source:
            path = Path(entry.name)
            require((entry.isfile() or entry.isdir()) and not path.is_absolute() and '..' not in path.parts)
            if entry.isfile():
                require(entry.name in paths and entry.name not in members
                        and not any(part.startswith('.env') or part in {'private-import', 'firmware-private', 'vendor-tools',
                                                                              'previous-work', 'node_modules'} for part in path.parts)
                        and path.suffix.lower() not in ('.pem', '.key', '.bin', '.img', '.ova', '.vmdk'))
                members.add(entry.name)
        require(members == set(paths))
    return archive


def frontend_packages(dependencies):
    for index, (key, package) in enumerate(sorted(dependencies.items())):
        if key.startswith('livewire-npm:'):
            yield {'SPDXID': 'SPDXRef-Livewire-' + str(index), 'name': key.split('node_modules/')[-1],
                   'versionInfo': package['version'], 'downloadLocation': 'NOASSERTION',
                   'licenseConcluded': 'NOASSERTION', 'licenseDeclared': package['license'],
                   'copyrightText': 'NOASSERTION', 'filesAnalyzed': False,
                   'sourceInfo': 'docs/licenses/livewire-frontend.json'}


def add_frontend(sbom, dependencies):
    packages = list(frontend_packages(dependencies))
    sbom['packages'].extend(packages)
    sbom['relationships'].extend({'spdxElementId': 'SPDXRef-DOCUMENT', 'relationshipType': 'DESCRIBES',
                                  'relatedSpdxElement': item['SPDXID']} for item in packages)


def expected_os_packages(root, role):
    base = {'miner-agent': 'php-base', 'web': 'php-base', 'proxy': 'nginx-base', 'database': 'mariadb-base'}[role]
    with (root / 'docs/licenses/installed-os.tsv').open() as stream:
        expected = {row['name']: row['version'] for row in csv.DictReader(stream, delimiter='\t')
                    if row['image_or_rootfs'] == base}
    require(bool(expected))
    with (root / 'docs/licenses/locked-apk.tsv').open() as stream:
        for row in csv.DictReader(stream, delimiter='\t'):
            if ((base == 'php-base' and row['distribution'] == 'bundled in web and miner-agent images')
                    or (base == 'nginx-base' and row['lock_group'] == 'proxy_apk_files')):
                expected[row['name']] = row['version']
    return {(name, version, 'deb' if base == 'mariadb-base' else 'apk') for name, version in expected.items()}


def validate_image_sbom(root, role, sbom, *, include_frontend=False):
    require(sbom['spdxVersion'] == 'SPDX-2.3' and sbom['dataLicense'] == 'CC0-1.0'
            and sbom['SPDXID'] == 'SPDXRef-DOCUMENT')
    ids = [item['SPDXID'] for item in sbom['packages']]
    require(len(ids) == len(set(ids)) and all(re.fullmatch(r'SPDXRef-[a-zA-Z0-9.-]+', item) for item in ids))
    observed = {(item['name'], item.get('versionInfo'), ref['referenceLocator'].split('/', 1)[0].removeprefix('pkg:'))
                for item in sbom['packages'] for ref in item.get('externalRefs', []) if ref['referenceType'] == 'purl'}
    require(expected_os_packages(root, role) <= observed)
    if role != 'web':
        return sbom
    dependencies = locked_dependencies(root)
    expected = {(key.removeprefix('composer:'), item['version'], 'composer') for key, item in dependencies.items()
                if key.startswith('composer:') and item['distribution'] == 'bundled in the application image'}
    require(expected <= observed)
    if include_frontend:
        enriched = copy.deepcopy(sbom)
        require(not any(item.startswith('SPDXRef-Livewire-') for item in ids))
        add_frontend(enriched, dependencies)
        return enriched
    require([item for item in sbom['packages'] if item['SPDXID'].startswith('SPDXRef-Livewire-')]
            == list(frontend_packages(dependencies)))
    return sbom


def compose_files(directory, images, sha, epoch, materials, builder):
    https_identifier(builder)
    exact(images, {'database', 'miner-agent', 'proxy', 'web'})
    services = {role: {'reference': 'candidate.invalid/asic-testbench/' + role + '@sha256:' + image['digest'],
                       'platform': 'linux/amd64'} for role, image in images.items()}
    for role in ('worker', 'scheduler'):
        services[role] = services['web']
    compose = canonical(compose_images(services))
    packages = []
    documents = []
    for role, image in sorted(images.items()):
        raw = read_file(directory / role / 'sbom.spdx.json', 16 * MAX_DOCUMENT_BYTES)
        require(sha256(raw) == image['sbom_sha256'])
        namespace = json.loads(raw)['documentNamespace']
        https_identifier(namespace)
        documents.append({'externalDocumentId': 'DocumentRef-' + role, 'spdxDocument': namespace,
                          'checksum': {'algorithm': 'SHA256', 'checksumValue': image['sbom_sha256']}})
        packages.append({'SPDXID': 'SPDXRef-' + role, 'name': role, 'versionInfo': image['digest'],
                         'downloadLocation': 'NOASSERTION', 'filesAnalyzed': False,
                         'checksums': [{'algorithm': 'SHA256', 'checksumValue': image['digest']}],
                         'licenseConcluded': 'NOASSERTION', 'licenseDeclared': 'NOASSERTION', 'copyrightText': 'NOASSERTION'})
    sbom = {'spdxVersion': 'SPDX-2.3', 'dataLicense': 'CC0-1.0', 'SPDXID': 'SPDXRef-DOCUMENT',
            'name': 'asic-testbench-compose', 'documentNamespace': 'https://spdx.org/spdxdocs/testbench-compose-' + sha256(compose),
            'creationInfo': {'created': '1970-01-01T00:00:00Z', 'creators': ['Tool: asic-testbench-release']},
            'packages': packages, 'externalDocumentRefs': documents,
            'relationships': [{'spdxElementId': 'SPDXRef-DOCUMENT', 'relationshipType': 'DESCRIBES',
                               'relatedSpdxElement': item['SPDXID']} for item in packages]}
    files = {'compose.json': compose, 'compose.spdx.json': canonical(sbom)}
    dependencies = [*materials,
                    *[{'uri': 'oci/' + role, 'digest': {'sha256': image['digest']}} for role, image in sorted(images.items())]]
    files['compose-provenance.json'] = canonical(statement('compose', {name: sha256(raw) for name, raw in files.items()},
                                                            dependencies, {'source_sha': sha, 'source_date_epoch': epoch}, builder))
    return files


def bootstrap_provenance(root, sha, definition, context_hash, raw_hash, sbom_hash, sbom):
    from bootstrap import build_definition

    require(definition == decode(git(root, 'show', sha + ':scripts/release/bootstrap.json')))
    require(sbom['spdxVersion'] == 'SPDX-2.3')
    installed = {(item['name'], item['versionInfo']) for item in sbom['packages']}
    require(set(definition['packages'].items()) <= installed)
    materials = [*git_materials(root, sha), {'uri': 'git-archive:bootstrap-context', 'digest': {'sha256': context_hash}},
                 {'uri': 'dockerfile:bootstrap', 'digest': {'sha256': sha256(build_definition(definition).encode())}},
                 {'uri': 'oci:debian-bootstrap-base', 'digest': {'sha256': definition['base_image'].split('@sha256:')[1]}}]
    return statement('bootstrap', {'bootstrap.raw': raw_hash, 'bootstrap.spdx.json': sbom_hash}, materials,
                     {'source_sha': sha, 'source_date_epoch': definition['source_date_epoch'],
                      'debian_snapshot': definition['snapshot'], 'architecture': definition['architecture']}, BOOTSTRAP_BUILDER)


def bootstrap_evidence(sha, definition, context_hash, raw_hash, sbom_hash):
    return canonical({'definition': definition, 'sha256': raw_hash, 'reproducible': True, 'vm_booted': False,
                      'sbom_sha256': sbom_hash, 'definition_sha256': sha256(canonical(definition)), 'source_sha': sha,
                      'source_archive_sha256': context_hash, 'format': definition['format'], 'publication_authorized': False})


def bootstrap_manifest(root, sha, directory):
    commit(root, sha)
    definition = decode(git(root, 'show', sha + ':scripts/release/bootstrap.json'))
    context_hash = sha256(git(root, 'archive', '--format=tar', sha, 'scripts/release'))
    sbom = read_file(directory / 'bootstrap.spdx.json', MAX_DOCUMENT_BYTES)
    raw_hash = hash_file(directory / 'bootstrap.raw', definition['filesystem_size_mib'] * 1024 ** 2)
    digests = {'bootstrap.raw': raw_hash, 'bootstrap.spdx.json': sha256(sbom)}
    provenance = canonical(bootstrap_provenance(root, sha, definition, context_hash, raw_hash, digests['bootstrap.spdx.json'], decode(sbom)))
    require(read_file(directory / 'bootstrap-provenance.json', len(provenance)) == provenance)
    digests['bootstrap-provenance.json'] = sha256(provenance)
    evidence = bootstrap_evidence(sha, definition, context_hash, raw_hash, digests['bootstrap.spdx.json'])
    require(read_file(directory / 'bootstrap-evidence.json', len(evidence)) == evidence)
    digests['bootstrap-evidence.json'] = sha256(evidence)
    sums = checksums(digests)
    require(read_file(directory / 'SHA256SUMS', len(sums)) == sums)
    digests['SHA256SUMS'] = sha256(sums)
    return {'schema_version': 1, 'source_sha': sha, 'artifacts': digests}


def checksums(digests):
    return ''.join(f'{value}  {name}\n' for name, value in sorted(digests.items())).encode('ascii')


def source_files(root, sha):
    epoch = commit(root, sha)
    materials = git_materials(root, sha)
    archive = archive_source(root, sha)
    with tempfile.TemporaryDirectory(prefix='asic-source-snapshot-') as temporary:
        snapshot = Path(temporary)
        with tarfile.open(fileobj=io.BytesIO(archive)) as source:
            source.extractall(snapshot, filter='data')
        notices = render(snapshot)
        sbom = source_sbom(snapshot, sha)
        add_frontend(sbom, locked_dependencies(snapshot))
        sbom['documentNamespace'] = 'https://spdx.org/spdxdocs/asic-testbench-source-' + sha256(archive)
    files = {'source.tar': archive, 'source.spdx.json': canonical(sbom), 'notices.txt': notices}
    files['provenance.json'] = canonical(statement('source', {name: sha256(raw) for name, raw in files.items()},
                                                    materials, {'source_sha': sha, 'source_date_epoch': epoch}, SOURCE_BUILDER))
    files['SHA256SUMS'] = checksums({name: sha256(raw) for name, raw in files.items()})
    return files


def source_manifest(sha, files):
    return {'schema_version': 1, 'source_sha': sha, 'artifacts': {name: sha256(raw) for name, raw in files.items()}}


def hash_file(path, expected_size):
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
        info = os.fstat(stream.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_size == expected_size)
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def read_file(path, size):
    # Bound reads before parsing metadata and refuse linked candidate files.
    with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
        info = os.fstat(stream.fileno())
        require(stat.S_ISREG(info.st_mode) and info.st_size <= size)
        return stream.read(size + 1)


def verify_envelope(path, keys, now, sha, revoked):
    envelope = decode(read_file(path, MAX_DOCUMENT_BYTES))
    exact(envelope, {'manifest', 'key_id', 'signature'})
    require(isinstance(keys, dict))
    digest(envelope['key_id'])
    key = keys.get(envelope['key_id'])
    exact(key, {'public_key', 'not_before', 'expires_at', 'revoked'})
    require(type(now) is int and now > 0 and type(key['not_before']) is int and type(key['expires_at']) is int
            and key['not_before'] <= now < key['expires_at'] and key['revoked'] is False
            and public_key_id(key['public_key']) == envelope['key_id'])
    manifest = envelope['manifest']
    verify_signature(manifest, envelope['signature'], key['public_key'])
    exact(manifest, {'schema_version', 'source_sha', 'artifacts'})
    for value in revoked:
        digest(value)
    require(type(manifest['schema_version']) is int and manifest['schema_version'] == 1 and manifest['source_sha'] == sha
            and not set(revoked).intersection([sha256(canonical(manifest)), *manifest['artifacts'].values()]))
    return manifest


def test_envelope(manifest, now, *, payload_name='manifest'):
    with tempfile.TemporaryDirectory(prefix='asic-release-sign-') as temporary:
        stage = Path(temporary)
        private = stage / 'temporary-key.pem'
        payload = stage / 'manifest.json'
        payload.write_bytes(canonical(manifest))
        _openssl(['genpkey', '-algorithm', 'ED25519', '-out', str(private)])
        public = _openssl(['pkey', '-in', str(private), '-pubout']).decode('ascii')
        key_id = public_key_id(public)
        signature = _openssl(['pkeyutl', '-sign', '-rawin', '-inkey', str(private), '-in', str(payload)])
    keys = {key_id: {'public_key': public, 'not_before': now, 'expires_at': now + 86400, 'revoked': False}}
    return canonical({payload_name: manifest, 'key_id': key_id, 'signature': base64.b64encode(signature).decode('ascii')}), keys


def verify_bootstrap(root, sha, directory, keys, now, revoked=()):
    require(directory.is_dir() and not directory.is_symlink())
    result = verify_envelope(directory / 'bootstrap-envelope.json', keys, now, sha, revoked)
    require(result == bootstrap_manifest(root, sha, directory))
    return result


def verify_source(root, sha, directory, keys, now, revoked=()):
    try:
        require(directory.is_dir() and not directory.is_symlink())
        require({path.name for path in directory.iterdir()} == {*ARTIFACTS, 'SHA256SUMS', 'source-envelope.json'})
        manifest = verify_envelope(directory / 'source-envelope.json', keys, now, sha, revoked)
        exact(manifest['artifacts'], {*ARTIFACTS, 'SHA256SUMS'})
        for name, value in manifest['artifacts'].items():
            require(sha256(read_file(directory / name, 64 * MAX_DOCUMENT_BYTES)) == value)
        files = source_files(root, sha)
        require(manifest == source_manifest(sha, files))
        return manifest
    except (KeyError, TypeError, OSError, tarfile.TarError):
        raise ValueError('invalid_release_candidate') from None


def build_test_source(root, sha, output, trust_output, now):
    commit(root, sha, clean=True)
    require(not output.exists() and not trust_output.exists() and output.resolve() not in trust_output.resolve().parents)
    require(root.resolve() not in output.resolve().parents and root.resolve() not in trust_output.resolve().parents)
    files = source_files(root, sha)
    manifest = source_manifest(sha, files)
    with tempfile.TemporaryDirectory(prefix='asic-source-sign-', dir=output.parent) as temporary:
        stage = Path(temporary)
        envelope, keys = test_envelope(manifest, now)
        candidate = stage / 'candidate'
        candidate.mkdir(mode=0o700)
        for name, raw in files.items():
            (candidate / name).write_bytes(raw)
        (candidate / 'source-envelope.json').write_bytes(envelope)
        verify_source(root, sha, candidate, keys, now)
        with trust_output.open('xb') as stream:
            stream.write(canonical(keys))
        candidate.rename(output)
    return manifest


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    commands = parser.add_subparsers(dest='command', required=True)
    for name in ('build-test-source', 'verify-source', 'verify-bootstrap'):
        command = commands.add_parser(name)
        command.add_argument('--source-sha', required=True)
        command.add_argument('--directory', type=Path, required=True)
        command.add_argument('--trusted-keys', type=Path, required=True)
        command.add_argument('--now', required=True, type=int)
    for name in ('verify-source', 'verify-bootstrap'):
        commands.choices[name].add_argument('--revoked-digests', type=Path)
    args = parser.parse_args()
    started = time.monotonic()
    try:
        if args.command == 'build-test-source':
            result = build_test_source(ROOT, args.source_sha, args.directory, args.trusted_keys, args.now)
        else:
            revoked = decode(args.revoked_digests.read_bytes()) if args.revoked_digests else []
            require(isinstance(revoked, list))
            keys = decode(args.trusted_keys.read_bytes())
            if args.command == 'verify-source':
                result = verify_source(ROOT, args.source_sha, args.directory, keys, args.now, revoked)
            else:
                result = verify_bootstrap(ROOT, args.source_sha, args.directory, keys, args.now, revoked)
        print(json.dumps({**result, 'operation': args.command, 'duration_seconds': round(time.monotonic() - started, 3),
                          'publication_authorized': False}, sort_keys=True))
        return 0
    except (OSError, ValueError, KeyError, TypeError, tarfile.TarError):
        print('release_evidence_rejected', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
