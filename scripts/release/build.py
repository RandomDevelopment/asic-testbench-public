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
from datetime import datetime, timezone
from pathlib import Path
from urllib.request import urlopen

from contract import canonical, decode, digest, exact, require, verify_signed
from notices import IMAGE_PATH, render as render_notices

ROOT = Path(__file__).resolve().parents[2]
PIN = re.compile(r'[a-z0-9./:_-]+@sha256:[0-9a-f]{64}')


def read_lock(path):
    return validate_lock(decode(Path(path).read_bytes()))


def validate_lock(lock):
    exact(lock, {'schema_version', 'platform', 'images', 'composer', 'packages', 'apk_files', 'proxy_apk_files', 'tools', 'buildkit'})
    require(lock['schema_version'] == 1 and lock['platform'] == 'linux/amd64')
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


def normalized_oci(path):
    """Return actual image manifest digests, excluding generated index annotations."""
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
        return selected['digest']


def inspect_payload(oci, notices=None):
    forbidden = {'vendor/bin/phpunit', 'vendor/bin/phpstan', '.env', 'usr/local/bin/composer', 'usr/bin/gcc'}
    notice_count = 0
    with tarfile.open(oci) as archive:
        index = json.load(archive.extractfile('index.json'))
        selected = next(m for m in index['manifests'] if m.get('annotations', {}).get('vnd.docker.reference.type') != 'attestation-manifest')
        manifest = json.load(archive.extractfile('blobs/sha256/' + selected['digest'].split(':')[1]))
        config = json.load(archive.extractfile('blobs/sha256/' + manifest['config']['digest'].split(':')[1]))
        require(config['config'].get('User') not in (None, '', 'root', '0', '0:0'))
        for layer in manifest['layers']:
            content = archive.extractfile('blobs/sha256/' + layer['digest'].split(':')[1]).read()
            with tarfile.open(fileobj=io.BytesIO(content), mode='r:*') as files:
                for item in files:
                    name = item.name.lstrip('./')
                    require(not any(name.endswith('/' + suffix) or name == suffix for suffix in forbidden))
                    if name == IMAGE_PATH and notices is not None:
                        require(item.isfile() and item.size == len(notices) and files.extractfile(item).read() == notices)
                        notice_count += 1
                    if name.startswith('workspace/'):
                        relative = name[len('workspace/'):]
                        require(not relative.startswith(('previous-work/', '.git/', 'node_modules/', 'firmware-private/', 'vendor-tools/')))
                        require(not relative.startswith('tests/') or relative == 'tests/fixtures/s21/healthy-pass.json'
                                or relative in ('tests', 'tests/fixtures', 'tests/fixtures/s21'))
    require(notices is None or notice_count == 1)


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
    require(findings.get('SchemaVersion') == 2 and findings.get('ArtifactType') == 'container_image'
            and isinstance(findings.get('Results'), list) and bool(findings['Results']))
    (output / 'sbom.spdx.json').write_bytes(sbom)
    for result in findings.get('Results', []):
        result['Secrets'] = [{'rule_id': item.get('RuleID'), 'category': item.get('Category'), 'severity': item.get('Severity'), 'start_line': item.get('StartLine'), 'end_line': item.get('EndLine'), 'fingerprint': hashlib.sha256(str(item.get('Match', '')).encode()).hexdigest()} for item in result.get('Secrets', [])]
    report = json.dumps(findings, sort_keys=True, ensure_ascii=True, separators=(',', ':')).encode()
    (output / 'scan.json').write_bytes(report)
    require(bool(json.loads(sbom).get('packages')))
    for result in findings.get('Results', []):
        require(not any(item.get('Severity') in ('HIGH', 'CRITICAL') for item in result.get('Vulnerabilities', [])) and not result.get('Secrets'))
    return {'sbom_sha256': hashlib.sha256(sbom).hexdigest(), 'scan_sha256': hashlib.sha256(report).hexdigest()}


def verify_image_evidence(envelope, keys, now, revoked_digests=()):
    """Verify an Ed25519-signed image evidence document using the release trust format."""
    exact(envelope, {'evidence', 'key_id', 'signature'})
    evidence = envelope['evidence']
    exact(evidence, {'schema_version', 'source_sha', 'images', 'created_at', 'expires_at', 'lock_sha256'})
    require(type(evidence['schema_version']) is int and evidence['schema_version'] == 1 and type(now) is int)
    require(type(evidence['created_at']) is int and type(evidence['expires_at']) is int
            and evidence['created_at'] <= now < evidence['expires_at'])
    require(re.fullmatch(r'[0-9a-f]{40}', evidence['source_sha']) is not None)
    digest(evidence['lock_sha256'])
    exact(evidence['images'], {'web', 'proxy', 'miner-agent', 'database'})
    for item in evidence['images'].values():
        exact(item, {'digest', 'sbom_sha256', 'scan_sha256', 'provenance_sha256', 'reproducible'})
        digest(item['digest'])
        digest(item['sbom_sha256'])
        digest(item['scan_sha256'])
        digest(item['provenance_sha256'])
        require(item['reproducible'] is True and item['digest'] not in revoked_digests)
    from contract import public_key_id, _openssl
    key = keys.get(envelope['key_id'])
    require(isinstance(key, dict) and key.get('revoked') is False
            and type(key['not_before']) is int and type(key['expires_at']) is int
            and key['not_before'] <= evidence['created_at'] and now < key['expires_at']
            and public_key_id(key['public_key']) == envelope['key_id'])
    signature = base64.b64decode(envelope['signature'], validate=True)
    require(len(signature) == 64 and base64.b64encode(signature).decode() == envelope['signature'])
    with tempfile.TemporaryDirectory(prefix='asic-image-verify-') as temporary:
        folder = Path(temporary)
        (folder / 'public.pem').write_text(key['public_key'])
        (folder / 'evidence.json').write_bytes(canonical(evidence))
        (folder / 'signature.bin').write_bytes(signature)
        _openssl(['pkeyutl', '-verify', '-pubin', '-inkey', str(folder / 'public.pem'), '-rawin',
                  '-in', str(folder / 'evidence.json'), '-sigfile', str(folder / 'signature.bin')])
    return evidence


def build_images(root, sha, output, lock, epoch, builder_id):
    from candidate import https_identifier
    https_identifier(builder_id)
    require(not output.exists() and type(epoch) is int and epoch > 0)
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
            return _build_roles(context, lock, output, sha, epoch, source_hash, builder, builder_id)
        finally:
            run(['docker', 'buildx', 'rm', '--force', builder], timeout=60)


def _build_roles(context, lock, output, sha, epoch, source_hash, builder, builder_id):
    evidence = {}
    notices = (context / 'notices.txt').read_bytes()
    for role, definition in lock['images'].items():
        started_at = datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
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
        scanned = scan(lock, role_output / 'image-1.oci', role_output)
        provenance = image_provenance(role, digests[0], sha, source_hash, lock, epoch, builder_id, started_at)
        provenance_bytes = canonical(provenance)
        (role_output / 'provenance.json').write_bytes(provenance_bytes)
        evidence[role] = {'digest': digests[0].split(':')[1], 'reproducible': True, 'provenance_sha256': hashlib.sha256(provenance_bytes).hexdigest(), **scanned}
        (role_output / 'image-2.oci').unlink()
    created = int(time.time())
    result = {'schema_version': 1, 'source_sha': sha, 'images': evidence, 'created_at': created,
              'expires_at': created + 7 * 86400, 'lock_sha256': hashlib.sha256(canonical(lock)).hexdigest()}
    (output / 'image-evidence.json').write_bytes(canonical(result))
    (output / 'build-inputs.json').write_bytes(canonical({'source_archive_sha256': source_hash, 'source_sha': sha,
                                                      'lock': lock, 'source_date_epoch': epoch}))
    return result


def image_provenance(role, image_digest, sha, source_archive_hash, lock, epoch, builder_id, started_at):
    from candidate import https_identifier
    https_identifier(builder_id)
    now = datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%SZ')
    return {'_type': 'https://in-toto.io/Statement/v1', 'subject': [{'name': 'oci/' + role, 'digest': {'sha256': image_digest.removeprefix('sha256:')}}],
            'predicateType': 'https://slsa.dev/provenance/v1', 'predicate': {
                'buildDefinition': {'buildType': 'https://github.com/RandomDevelopment/asic-testbench/oci/v1',
                                    'externalParameters': {'source_sha': sha, 'role': role, 'platform': lock['platform'], 'source_date_epoch': epoch},
                                    'resolvedDependencies': [
                                        {'uri': 'git+https://github.com/RandomDevelopment/asic-testbench', 'digest': {'gitCommit': sha}},
                                        {'uri': 'source.tar', 'digest': {'sha256': source_archive_hash}},
                                        {'uri': 'build-lock.json', 'digest': {'sha256': hashlib.sha256(canonical(lock)).hexdigest()}},
                                        *[{'uri': item['base'].split('@')[0], 'digest': {'sha256': item['base'].split('@sha256:')[1]}} for item in lock['images'].values()]]},
                'runDetails': {'builder': {'id': builder_id}, 'metadata': {'invocationId': builder_id + '/invocations/' + uuid.uuid4().hex,
                                                                         'startedOn': started_at, 'finishedOn': now}}}}


def sign_test_evidence(evidence, private_key):
    """Use only a caller-supplied disposable test key. No key is generated here."""
    from contract import public_key_id
    require(private_key.is_file() and not private_key.is_symlink())
    public = run(['openssl', 'pkey', '-in', str(private_key), '-pubout'], timeout=5).decode()
    with tempfile.TemporaryDirectory(prefix='asic-image-sign-') as temporary:
        path = Path(temporary) / 'evidence.json'
        path.write_bytes(canonical(evidence))
        signature = run(['openssl', 'pkeyutl', '-sign', '-rawin', '-inkey', str(private_key), '-in', str(path)], timeout=5)
    envelope = {'evidence': evidence, 'key_id': public_key_id(public), 'signature': base64.b64encode(signature).decode()}
    verify_image_evidence(envelope, {envelope['key_id']: {'public_key': public, 'not_before': evidence['created_at'], 'expires_at': evidence['expires_at'], 'revoked': False}}, evidence['created_at'])
    return envelope


def verify_local_images(envelope, keys, now, directory, source_sha, lock, expected_builder):
    evidence = verify_image_evidence(envelope, keys, now)
    require(evidence['source_sha'] == source_sha and evidence['lock_sha256'] == hashlib.sha256(canonical(lock)).hexdigest())
    require(directory.is_dir() and not directory.is_symlink())
    for role, item in evidence['images'].items():
        folder = directory / role
        require(not folder.is_symlink())
        for name in ['image-1.oci', 'sbom.spdx.json', 'scan.json', 'provenance.json']:
            require((folder / name).is_file() and not (folder / name).is_symlink())
        require(normalized_oci(folder / 'image-1.oci') == 'sha256:' + item['digest'])
        require(hashlib.file_digest((folder / 'sbom.spdx.json').open('rb'), 'sha256').hexdigest() == item['sbom_sha256'])
        require(hashlib.file_digest((folder / 'scan.json').open('rb'), 'sha256').hexdigest() == item['scan_sha256'])
        raw = (folder / 'provenance.json').read_bytes()
        require(hashlib.sha256(raw).hexdigest() == item['provenance_sha256'])
        provenance = decode(raw)
        require(provenance['subject'] == [{'name': 'oci/' + role, 'digest': {'sha256': item['digest']}}]
                and provenance['predicate']['runDetails']['builder']['id'] == expected_builder
                and provenance['predicate']['buildDefinition']['externalParameters']['source_sha'] == source_sha)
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
    verify = commands.add_parser('verify-images')
    verify.add_argument('--envelope', required=True, type=Path)
    verify.add_argument('--trusted-keys', required=True, type=Path)
    verify.add_argument('--now', required=True, type=int)
    verify.add_argument('--directory', required=True, type=Path)
    verify.add_argument('--source-sha', required=True)
    verify.add_argument('--builder-id', required=True)
    args = parser.parse_args()
    try:
        lock = read_lock(args.lock)
        if args.command == 'build':
            build_images(ROOT, args.source_sha, args.output, lock, args.epoch, args.builder_id)
        elif args.command == 'verify-images':
            verify_local_images(decode(args.envelope.read_bytes()), decode(args.trusted_keys.read_bytes()), args.now, args.directory, args.source_sha, lock, args.builder_id)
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
