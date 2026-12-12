#!/usr/bin/env python3
"""Build local OCI candidates from reviewed inputs; never publish them."""
import argparse
import base64
import hashlib
import io
import json
import os
import re
import subprocess
import sys
import tarfile
import tempfile
import uuid
import time
from pathlib import Path, PurePosixPath
from urllib.request import urlopen

from contract import canonical, decode, digest, exact, require, verify_signature
from notices import IMAGE_PATH, render as render_notices

ROOT = Path(__file__).resolve().parents[2]
PIN = re.compile(r'[a-z0-9./:_-]+@sha256:[0-9a-f]{64}')


def read_lock(path):
    return validate_lock(decode(Path(path).read_bytes()))


def validate_lock(lock):
    exact(lock, {'schema_version', 'platform', 'images', 'composer', 'packages', 'apk_files', 'proxy_apk_files',
                 'tools', 'buildkit', 'cargo_lock_sha256'})
    require(lock['schema_version'] == 1 and lock['platform'] == 'linux/amd64')
    digest(lock['cargo_lock_sha256'])
    exact(lock['images'], {'web', 'proxy', 'miner-agent', 'database'})
    for role, item in lock['images'].items():
        exact(item, {'base', 'dockerfile'})
        require(isinstance(item['base'], str) and PIN.fullmatch(item['base']) is not None)
        require(item['dockerfile'] in ('Dockerfile', 'Dockerfile.proxy', 'Dockerfile.agent', None))
    require(PIN.fullmatch(lock['composer']) is not None)
    exact(lock['packages'], {'build', 'php_runtime'})
    require(isinstance(lock['packages']['build'], list) and len(lock['packages']['build']) >= 10)
    for package in lock['packages']['build']:
        require(isinstance(package, str) and re.fullmatch(r'[a-z0-9+.-]+=[0-9][a-zA-Z0-9_.-]+-r[0-9]+', package))
    for field, branch in [('apk_files', 'v3.24'), ('proxy_apk_files', 'v3.23')]:
        require(isinstance(lock[field], dict) and len(lock[field]) >= 10)
        for name, item in lock[field].items():
            require(re.fullmatch(r'[a-zA-Z0-9+_.-]+\.apk', name) is not None)
            exact(item, {'url', 'sha256'})
            require(item['url'].startswith('https://dl-cdn.alpinelinux.org/alpine/' + branch + '/')
                    and item['url'].endswith('/' + name))
            digest(item['sha256'])
    require(isinstance(lock['packages']['php_runtime'], list) and bool(lock['packages']['php_runtime']))
    require(len(set(lock['packages']['php_runtime'])) == len(lock['packages']['php_runtime']))
    for name in lock['packages']['php_runtime']:
        require(name in lock['apk_files'])
    require(PIN.fullmatch(lock['buildkit']) is not None)
    exact(lock['tools'], {'syft', 'trivy'})
    for image in lock['tools'].values():
        require(PIN.fullmatch(image) is not None)
    return lock


def run(arguments, *, data=None, timeout=600):
    result = subprocess.run(arguments, input=data, capture_output=True, timeout=timeout)
    if result.returncode:
        # No candidate paths, tool diagnostics or secret-bearing command lines escape.
        raise ValueError('release_build_step_failed')
    return result.stdout


def source_archive(root, sha, output, paths=()):
    require(re.fullmatch(r'[0-9a-f]{40}', sha) is not None)
    require(run(['git', '-C', str(root), 'rev-parse', 'HEAD']).decode().strip() == sha)
    require(not run(['git', '-C', str(root), 'status', '--porcelain', '--untracked-files=normal']))
    raw = run(['git', '-C', str(root), 'archive', '--format=tar', sha, *paths])
    # git archive is the only source of build inputs. Host .env/vendor/untracked files cannot enter it.
    with tarfile.open(fileobj=io.BytesIO(raw)) as source:
        for member in source:
            require(not member.issym() and not member.islnk() and not member.name.startswith('/')
                    and '..' not in Path(member.name).parts)
            require(not {'firmware-private', 'firmware-artifacts', 'vendor-tools'} & set(Path(member.name).parts))
        source.extractall(output, filter='data')
    return hashlib.sha256(raw).hexdigest()


def fetch_apks(files, directory):
    directory.mkdir(mode=0o700)
    for name, item in files.items():
        with urlopen(item['url'], timeout=60) as response:
            require(response.url == item['url'] and response.status == 200)
            content = response.read(100 * 1024 * 1024 + 1)
        require(len(content) <= 100 * 1024 * 1024 and hashlib.sha256(content).hexdigest() == item['sha256'])
        (directory / name).write_bytes(content)


def dockerfile(root, lock):
    original = (root / 'Dockerfile').read_text()
    start = original.index('RUN apk add ')
    end = original.index('COPY --from=composer:', start)
    build = ('COPY release-inputs/apk /tmp/release-apk\n'
             'RUN apk add --no-network /tmp/release-apk/*.apk && rm -rf /tmp/release-apk\n'
             'ENV CFLAGS="-O2 -ffile-prefix-map=/usr/src/php=. -fdebug-prefix-map=/usr/src/php=."\n'
             'RUN docker-php-ext-install -j1 pdo_mysql pcntl\n')
    result = original[:start] + build + original[end:]
    require(original.count(lock['images']['web']['base']) == 2 and lock['composer'] in original)
    return result


def patch_runtime(recipe, lock):
    require(lock['images']['miner-agent']['base'] == lock['images']['web']['base'])
    inputs = [(lock['images']['web']['base'], lock['packages']['php_runtime'], 'apk'),
              (lock['images']['proxy']['base'], sorted(lock['proxy_apk_files']), 'proxy-apk')]
    for base, files, directory in inputs:
        patch = ('\nCOPY ' + ' '.join('release-inputs/' + directory + '/' + name for name in files)
                 + ' /tmp/release-runtime/\n'
                 'RUN apk add --no-network /tmp/release-runtime/*.apk && rm -rf /tmp/release-runtime /var/log/apk.log\n')
        recipe = re.sub(r'^(FROM ' + re.escape(base) + r'(?: AS runtime)?)$',
                        lambda match: match[0] + patch, recipe, flags=re.M)
    return recipe


def oci_identity(path):
    """Return the verified manifest and config digests of a single OCI image."""
    with tarfile.open(path) as archive:
        index = json.load(archive.extractfile('index.json'))
        manifests = [m for m in index['manifests'] if m.get('annotations', {}).get('vnd.docker.reference.type') != 'attestation-manifest']
        require(len(manifests) == 1)
        selected = manifests[0]
        digest(selected['digest'].removeprefix('sha256:'))
        raw = archive.extractfile('blobs/sha256/' + selected['digest'].split(':')[1]).read()
        require(hashlib.sha256(raw).hexdigest() == selected['digest'].split(':')[1])
        manifest = json.loads(raw)
        for descriptor in [manifest['config'], *manifest['layers']]:
            algorithm, value = descriptor['digest'].split(':')
            require(algorithm == 'sha256')
            content = archive.extractfile('blobs/sha256/' + value).read()
            require(len(content) == descriptor['size'] and hashlib.sha256(content).hexdigest() == value)
        return selected['digest'], manifest['config']['digest']


def normalized_oci(path):
    return oci_identity(path)[0]


def inspect_payload(oci, notices=None):
    forbidden = {'vendor/bin/phpunit', 'vendor/bin/phpstan', '.env', 'usr/local/bin/composer', 'usr/bin/gcc'}
    notice_path = PurePosixPath(IMAGE_PATH)
    notice_dirs = set(notice_path.parents)
    notice_entries = {}
    with tarfile.open(oci) as archive:
        index = json.load(archive.extractfile('index.json'))
        selected = next(m for m in index['manifests'] if m.get('annotations', {}).get('vnd.docker.reference.type') != 'attestation-manifest')
        manifest = json.load(archive.extractfile('blobs/sha256/' + selected['digest'].split(':')[1]))
        config = json.load(archive.extractfile('blobs/sha256/' + manifest['config']['digest'].split(':')[1]))
        require(config['config'].get('User') not in (None, '', 'root', '0', '0:0'))
        for layer_index, layer in enumerate(manifest['layers']):
            content = archive.extractfile('blobs/sha256/' + layer['digest'].split(':')[1]).read()
            with tarfile.open(fileobj=io.BytesIO(content), mode='r:*') as files:
                for item in files:
                    name = item.name.lstrip('./')
                    require(not any(name.endswith('/' + suffix) or name == suffix for suffix in forbidden))
                    if notices is not None:
                        path = PurePosixPath(item.name.lstrip('/'))
                        require('..' not in path.parts)
                        if path.name == '.wh..wh..opq':
                            # Opaque directories hide lower-layer entries only.
                            notice_entries = {
                                entry: state for entry, state in notice_entries.items()
                                if path.parent not in entry.parents or state[1] == layer_index
                            }
                        elif path.name.startswith('.wh.'):
                            # Docker applies ordinary whiteouts in tar order.
                            removed = path.parent / path.name.removeprefix('.wh.')
                            notice_entries = {
                                entry: state for entry, state in notice_entries.items()
                                if removed not in entry.parents and entry != removed
                            }
                        elif path == notice_path:
                            matches = (item.isfile() and item.size == len(notices)
                                       and files.extractfile(item).read() == notices)
                            notice_entries[path] = (matches, layer_index)
                        elif path in notice_dirs:
                            if not item.isdir():
                                notice_entries = {entry: state for entry, state in notice_entries.items()
                                                  if path not in entry.parents}
                            notice_entries[path] = (item.isdir(), layer_index)
                    if name.startswith('workspace/'):
                        relative = name[len('workspace/'):]
                        require(not relative.startswith(('previous-work/', '.git/', 'node_modules/', 'firmware-private/', 'vendor-tools/')))
                        require(not relative.startswith('tests/') or relative == 'tests/fixtures/s21/healthy-pass.json'
                                or relative in ('tests', 'tests/fixtures', 'tests/fixtures/s21'))
    require(notices is None or (notice_path in notice_entries and all(valid for valid, _ in notice_entries.values())))


def scan(lock, oci, output):
    with tempfile.TemporaryDirectory(prefix='asic-scan-layout-') as temporary:
        layout = Path(temporary)
        with tarfile.open(oci) as archive:
            members = archive.getmembers()
            names = set()
            require(len(members) <= 4096)
            for member in members:
                name = member.name.rstrip('/')
                require(name not in names and (name in ('oci-layout', 'index.json', 'blobs', 'blobs/sha256')
                        or re.fullmatch(r'blobs/sha256/[a-f0-9]{64}', name) is not None)
                        and (member.isfile() or member.isdir()))
                names.add(name)
            archive.extractall(layout, filter='data')
        common = ['docker', 'run', '--rm', '--user', str(os.getuid()) + ':' + str(os.getgid()),
                  '--cap-drop=ALL', '--security-opt=no-new-privileges:true',
                  '--mount', 'type=bind,src=' + str(layout) + ',dst=/candidate,readonly']
        sbom = run([*common, '--network=none', '--env', 'SYFT_CHECK_FOR_APP_UPDATE=false', lock['tools']['syft'],
                    'scan', 'oci-dir:/candidate', '-o', 'spdx-json'])
        report = run([*common, '--env', 'TRIVY_CACHE_DIR=/tmp/trivy-cache', lock['tools']['trivy'],
                      'image', '--input', '/candidate', '--format', 'json', '--no-progress',
                      '--scanners', 'vuln,secret', '--severity', 'UNKNOWN,LOW,MEDIUM,HIGH,CRITICAL', '--exit-code', '0'], timeout=900)
    findings = json.loads(report)
    require(isinstance(findings.get('Results'), list))
    (output / 'sbom.spdx.json').write_bytes(sbom)
    for result in findings.get('Results', []):
        result['Secrets'] = [{'rule_id': item.get('RuleID'), 'category': item.get('Category'), 'severity': item.get('Severity'), 'start_line': item.get('StartLine'), 'end_line': item.get('EndLine'), 'fingerprint': hashlib.sha256(str(item.get('Match', '')).encode()).hexdigest()} for item in result.get('Secrets', [])]
    report = json.dumps(findings, sort_keys=True, ensure_ascii=True, separators=(',', ':')).encode()
    (output / 'scan.json').write_bytes(report)
    require(bool(json.loads(sbom).get('packages')))
    validate_scan_report(findings)
    return {'sbom_sha256': hashlib.sha256(sbom).hexdigest(), 'scan_sha256': hashlib.sha256(report).hexdigest()}


def validate_scan_report(report, config_digest=None):
    require(report.get('SchemaVersion') == 2 and report.get('ArtifactType') == 'container_image'
            and isinstance(report.get('Results'), list) and bool(report['Results']))
    if config_digest is not None:
        require(report.get('Metadata', {}).get('ImageID') == config_digest
                and any(result.get('Class') == 'os-pkgs' for result in report['Results']))
    for result in report['Results']:
        require(isinstance(result.get('Vulnerabilities', []), list) and isinstance(result.get('Secrets', []), list))
        require(not result.get('Secrets') and all(
            item.get('Severity') in ('UNKNOWN', 'LOW', 'MEDIUM') for item in result.get('Vulnerabilities', [])))


def verify_image_evidence(envelope, keys, now, revoked_digests=()):
    """Verify an Ed25519-signed image evidence document using the release trust format."""
    exact(envelope, {'evidence', 'key_id', 'signature'})
    evidence = envelope['evidence']
    fields = {'schema_version', 'source_sha', 'images', 'created_at', 'expires_at', 'lock_sha256'}
    require(type(evidence['schema_version']) is int and evidence['schema_version'] in (1, 2) and type(now) is int)
    if evidence['schema_version'] == 2:
        fields.update(('compose', 'inputs_sha256'))
        digest(evidence['inputs_sha256'])
        require(evidence['inputs_sha256'] not in revoked_digests)
        exact(evidence['compose'], {'compose.json', 'compose.spdx.json', 'compose-provenance.json'})
        for value in evidence['compose'].values():
            digest(value)
            require(value not in revoked_digests)
    exact(evidence, fields)
    require(hashlib.sha256(canonical(evidence)).hexdigest() not in revoked_digests)
    require(type(evidence['created_at']) is int and type(evidence['expires_at']) is int
            and evidence['created_at'] <= now < evidence['expires_at'])
    require(re.fullmatch(r'[0-9a-f]{40}', evidence['source_sha']) is not None)
    digest(evidence['lock_sha256'])
    require(evidence['lock_sha256'] not in revoked_digests)
    exact(evidence['images'], {'web', 'proxy', 'miner-agent', 'database'})
    image_fields = {'digest', 'sbom_sha256', 'scan_sha256', 'provenance_sha256', 'reproducible'}
    if evidence['schema_version'] == 2:
        image_fields.add('archive_sha256')
    for item in evidence['images'].values():
        exact(item, image_fields)
        for field in image_fields - {'reproducible'}:
            digest(item[field])
            require(item[field] not in revoked_digests)
        require(item['reproducible'] is True)
    from contract import public_key_id
    key = keys.get(envelope['key_id'])
    require(isinstance(key, dict) and key.get('revoked') is False
            and type(key['not_before']) is int and type(key['expires_at']) is int
            and key['not_before'] <= evidence['created_at'] and now < key['expires_at']
            and public_key_id(key['public_key']) == envelope['key_id'])
    verify_signature(evidence, envelope['signature'], key['public_key'])
    return evidence


def build_images(root, sha, output, lock, epoch, builder_id, test_trust_output=None):
    from attest import git_materials, test_envelope
    from candidate import https_identifier

    https_identifier(builder_id)
    materials = git_materials(root, sha)
    require(not output.exists() and type(epoch) is int and epoch > 0)
    if test_trust_output is not None:
        require(not test_trust_output.exists() and output.resolve() not in test_trust_output.resolve().parents
                and root.resolve() not in test_trust_output.resolve().parents)
    output.mkdir(mode=0o700, parents=True)
    with tempfile.TemporaryDirectory(prefix='asic-release-build-') as temporary:
        context = Path(temporary) / 'source'
        context.mkdir()
        source_hash = source_archive(root, sha, context)
        require(canonical(lock) == canonical(read_lock(context / 'scripts/release/build-lock.json')))
        (context / 'notices.txt').write_bytes(render_notices(context))
        inputs = context / 'release-inputs'
        inputs.mkdir()
        fetch_apks(lock['apk_files'], inputs / 'apk')
        fetch_apks(lock['proxy_apk_files'], inputs / 'proxy-apk')
        with (context / '.dockerignore').open('a') as stream:
            stream.write('\n!release-inputs/\n!release-inputs/**\n!Dockerfile.release\n!notices.txt\n')
        (context / 'Dockerfile.release').write_text(dockerfile(context, lock))
        builder = 'asic-release-' + uuid.uuid4().hex[:16]
        run(['docker', 'buildx', 'create', '--name', builder, '--driver', 'docker-container', '--driver-opt', 'image=' + lock['buildkit']])
        try:
            result = _build_roles(context, lock, output, sha, epoch, source_hash, builder, builder_id, materials)
        finally:
            run(['docker', 'buildx', 'rm', '--force', builder], timeout=60)
        if test_trust_output is not None:
            now = result['created_at']
            envelope, keys = test_envelope(result, now, payload_name='evidence')
            verify_local_images(decode(envelope), keys, now, output, sha, lock, builder_id, root=root, epoch=epoch)
            (output / 'image-envelope.json').write_bytes(envelope)
            with test_trust_output.open('xb') as stream:
                stream.write(canonical(keys))
        return result


def _build_roles(context, lock, output, sha, epoch, source_hash, builder, builder_id, materials):
    from attest import compose_files, sha256, validate_image_sbom

    evidence = {}
    notices = (context / 'notices.txt').read_bytes()
    for role, definition in lock['images'].items():
        if role == 'database':
            # Repackage the exact upstream filesystem as a non-root runtime image.
            recipe = 'FROM ' + definition['base'] + '\nRUN rm /usr/local/bin/gosu\nUSER mysql\n'
        else:
            recipe = (context / ('Dockerfile.release' if role == 'web' else definition['dockerfile'])).read_text()
        recipe = patch_runtime(recipe, lock)
        recipe = re.sub(r'^(FROM .+)$', r'\1\nARG SOURCE_DATE_EPOCH\nENV SOURCE_DATE_EPOCH=$SOURCE_DATE_EPOCH', recipe, flags=re.M)
        recipe += f'\nCOPY notices.txt /{IMAGE_PATH}\n'
        (context / 'Dockerfile.release-role').write_text(recipe)
        with (context / '.dockerignore').open('a') as stream:
            stream.write('\n!Dockerfile.release-role\n')
        digests = []
        role_output = output / role
        role_output.mkdir()
        for repetition in (1, 2):
            target = role_output / ('image-' + str(repetition) + '.oci')
            run(['docker', 'buildx', 'build', '--builder', builder, '--no-cache', '--platform', lock['platform'],
                 '--build-arg', 'SOURCE_DATE_EPOCH=' + str(epoch), '--build-arg', 'APP_REVISION=' + sha,
                 '--provenance=false', '--sbom=false',
                 '--output', 'type=oci,rewrite-timestamp=true,dest=' + str(target.resolve()),
                 '--file', str(context / 'Dockerfile.release-role'), str(context)], timeout=1800)
            digests.append(normalized_oci(target))
            inspect_payload(target, notices)
        require(digests[0] == digests[1])
        archive = role_output / 'image-1.oci'
        scanned = scan(lock, archive, role_output)
        _, config = oci_identity(archive)
        validate_scan_report(json.loads((role_output / 'scan.json').read_bytes()), config)
        sbom_path = role_output / 'sbom.spdx.json'
        inventory = validate_image_sbom(context, role, json.loads(sbom_path.read_bytes()), include_frontend=True)
        inventory['creationInfo']['created'] = '1970-01-01T00:00:00Z'
        inventory['documentNamespace'] = 'https://spdx.org/spdxdocs/testbench-oci-' + role + '-' + digests[0].split(':')[1]
        sbom = json.dumps(inventory, sort_keys=True, ensure_ascii=True, separators=(',', ':')).encode()
        sbom_path.write_bytes(sbom)
        scanned['sbom_sha256'] = sha256(sbom)
        with (role_output / 'image-1.oci').open('rb') as stream:
            archive_hash = hashlib.file_digest(stream, 'sha256').hexdigest()
        provenance = image_provenance(role, digests[0].removeprefix('sha256:'), archive_hash,
                                      sha, source_hash, lock, epoch, builder_id, materials)
        provenance_bytes = canonical(provenance)
        (role_output / 'provenance.json').write_bytes(provenance_bytes)
        evidence[role] = {'digest': digests[0].split(':')[1], 'archive_sha256': archive_hash, 'reproducible': True,
                          'provenance_sha256': sha256(provenance_bytes), **scanned}
        (role_output / 'image-2.oci').unlink()
    compose = compose_files(output, evidence, sha, epoch, materials, builder_id)
    for name, raw in compose.items():
        (output / name).write_bytes(raw)
    inputs = build_inputs(sha, source_hash, lock, epoch)
    created = int(time.time())
    result = {'schema_version': 2, 'source_sha': sha, 'images': evidence, 'created_at': created,
              'compose': {name: sha256(raw) for name, raw in compose.items()}, 'inputs_sha256': sha256(inputs),
              'expires_at': created + 7 * 86400, 'lock_sha256': hashlib.sha256(canonical(lock)).hexdigest()}
    (output / 'image-evidence.json').write_bytes(canonical(result))
    (output / 'SHA256SUMS').write_bytes(image_checksums(result))
    (output / 'build-inputs.json').write_bytes(inputs)
    return result


def build_inputs(sha, source_hash, lock, epoch):
    return canonical({'source_archive_sha256': source_hash, 'source_sha': sha, 'lock': lock, 'source_date_epoch': epoch})


def image_checksums(evidence):
    from attest import checksums, sha256

    names = {'image-1.oci': 'archive_sha256', 'sbom.spdx.json': 'sbom_sha256', 'scan.json': 'scan_sha256',
             'provenance.json': 'provenance_sha256'}
    digests = {**evidence['compose'], 'image-evidence.json': sha256(canonical(evidence)),
               'build-inputs.json': evidence['inputs_sha256']}
    for role, image in evidence['images'].items():
        digests.update({role + '/' + name: image[field] for name, field in names.items()})
    return checksums(digests)


def image_provenance(role, image_digest, archive_digest, sha, source_archive_hash, lock, epoch, builder_id, materials):
    from attest import statement
    from candidate import https_identifier

    https_identifier(builder_id)
    pins = {'base': lock['images'][role]['base'], 'buildkit': lock['buildkit'], **lock['tools']}
    if role == 'web':
        pins['composer'] = lock['composer']
    dependencies = [*materials, {'uri': 'git-archive:build-context', 'digest': {'sha256': source_archive_hash}},
                    *[{'uri': 'oci:' + pin + '/' + image.split('@')[0],
                       'digest': {'sha256': image.split('@sha256:')[1]}} for pin, image in sorted(pins.items())]]
    return statement('oci', {'oci/' + role: image_digest, 'image-1.oci': archive_digest}, dependencies,
                     {'source_sha': sha, 'role': role, 'platform': lock['platform'], 'source_date_epoch': epoch},
                     builder_id)


def verify_image_provenance(provenance, *inputs):
    require(provenance == image_provenance(*inputs))


def sign_test_evidence(evidence, private_key):
    """Use only a caller-supplied disposable test key. No key is generated here."""
    from contract import public_key_id
    require(evidence['schema_version'] == 1 and private_key.is_file() and not private_key.is_symlink())
    public = run(['openssl', 'pkey', '-in', str(private_key), '-pubout'], timeout=5).decode()
    with tempfile.TemporaryDirectory(prefix='asic-image-sign-') as temporary:
        path = Path(temporary) / 'evidence.json'
        path.write_bytes(canonical(evidence))
        signature = run(['openssl', 'pkeyutl', '-sign', '-rawin', '-inkey', str(private_key), '-in', str(path)], timeout=5)
    envelope = {'evidence': evidence, 'key_id': public_key_id(public), 'signature': base64.b64encode(signature).decode()}
    verify_image_evidence(envelope, {envelope['key_id']: {'public_key': public, 'not_before': evidence['created_at'], 'expires_at': evidence['expires_at'], 'revoked': False}}, evidence['created_at'])
    return envelope


def verify_local_images(envelope, keys, now, directory, source_sha, lock, expected_builder,
                        *, root=ROOT, epoch=None, revoked_digests=()):
    from attest import commit, compose_files, git, git_materials, read_file, sha256, validate_image_sbom

    evidence = verify_image_evidence(envelope, keys, now, revoked_digests)
    require(evidence['schema_version'] == 2)
    commit_epoch = commit(root, source_sha, clean=True)
    epoch = commit_epoch if epoch is None else epoch
    materials = git_materials(root, source_sha)
    require(lock == validate_lock(decode(git(root, 'show', source_sha + ':scripts/release/build-lock.json'))))
    source_hash = sha256(git(root, 'archive', '--format=tar', source_sha))
    require(evidence['source_sha'] == source_sha and evidence['lock_sha256'] == sha256(canonical(lock)))
    require(directory.is_dir() and not directory.is_symlink())
    for role, item in evidence['images'].items():
        folder = directory / role
        require(not folder.is_symlink())
        for name in ['image-1.oci', 'sbom.spdx.json', 'scan.json', 'provenance.json']:
            require((folder / name).is_file() and not (folder / name).is_symlink())
        image = folder / 'image-1.oci'
        image_digest, config_digest = oci_identity(image)
        require(image_digest == 'sha256:' + item['digest'])
        with image.open('rb') as stream:
            archive_hash = hashlib.file_digest(stream, 'sha256').hexdigest()
        require(archive_hash == item['archive_sha256'] and archive_hash not in revoked_digests)
        sbom = read_file(folder / 'sbom.spdx.json', 16 * 1024 * 1024)
        scan = read_file(folder / 'scan.json', 16 * 1024 * 1024)
        require(sha256(sbom) == item['sbom_sha256'] and sha256(scan) == item['scan_sha256'])
        validate_image_sbom(root, role, json.loads(sbom))
        validate_scan_report(json.loads(scan), config_digest)
        raw = read_file(folder / 'provenance.json', 1024 * 1024)
        require(sha256(raw) == item['provenance_sha256'])
        verify_image_provenance(decode(raw), role, item['digest'], archive_hash, source_sha, source_hash, lock,
                                epoch, expected_builder, materials)
    inputs = build_inputs(source_sha, source_hash, lock, epoch)
    require(sha256(inputs) == evidence['inputs_sha256']
            and read_file(directory / 'build-inputs.json', len(inputs)) == inputs)
    evidence_bytes = canonical(evidence)
    require(read_file(directory / 'image-evidence.json', len(evidence_bytes)) == evidence_bytes)
    sums = image_checksums(evidence)
    require(sha256(sums) not in revoked_digests and read_file(directory / 'SHA256SUMS', len(sums)) == sums)
    composed = compose_files(directory, evidence['images'], source_sha, epoch, materials, expected_builder)
    for name, raw in composed.items():
        require(sha256(raw) == evidence['compose'][name] and read_file(directory / name, len(raw)) == raw)
    return evidence


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--lock', type=Path, default=ROOT / 'scripts/release/build-lock.json')
    commands = parser.add_subparsers(dest='command', required=True)
    commands.add_parser('validate')
    signing = commands.add_parser('sign-test-images')
    signing.add_argument('--evidence', type=Path, required=True)
    signing.add_argument('--test-private-key', type=Path, required=True)
    build = commands.add_parser('build')
    build.add_argument('--source-sha', required=True)
    build.add_argument('--output', required=True, type=Path)
    build.add_argument('--epoch', required=True, type=int)
    build.add_argument('--builder-id', required=True)
    build.add_argument('--test-trust-output', type=Path, help='write a disposable test public key policy outside the candidate')
    verify = commands.add_parser('verify-images')
    verify.add_argument('--envelope', required=True, type=Path)
    verify.add_argument('--trusted-keys', required=True, type=Path)
    verify.add_argument('--now', required=True, type=int)
    verify.add_argument('--directory', required=True, type=Path)
    verify.add_argument('--source-sha', required=True)
    verify.add_argument('--builder-id', required=True)
    verify.add_argument('--epoch', type=int, help='expected source timestamp, defaults to the Git commit time')
    verify.add_argument('--revoked-digests', type=Path)
    args = parser.parse_args()
    try:
        lock = read_lock(args.lock)
        if args.command == 'build':
            build_images(ROOT, args.source_sha, args.output, lock, args.epoch, args.builder_id, args.test_trust_output)
        elif args.command == 'verify-images':
            revoked = decode(args.revoked_digests.read_bytes()) if args.revoked_digests else []
            require(isinstance(revoked, list))
            for value in revoked:
                digest(value)
            verify_local_images(decode(args.envelope.read_bytes()), decode(args.trusted_keys.read_bytes()), args.now,
                                args.directory, args.source_sha, lock, args.builder_id, epoch=args.epoch, revoked_digests=revoked)
        elif args.command == 'sign-test-images':
            print(canonical(sign_test_evidence(decode(args.evidence.read_bytes()), args.test_private_key)).decode())
            return 0
        print(json.dumps({'checks_passed': True, 'publication_authorized': False}))
        return 0
    except (ValueError, OSError, subprocess.SubprocessError, KeyError, TypeError):
        print('release_build_rejected', file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
