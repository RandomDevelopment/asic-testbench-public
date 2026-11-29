"""Render checked-in notice text against the exact dependency pins, offline."""
import base64
import hashlib
import re

from contract import decode

DIRECTORY = 'docs/licenses'
IMAGE_PATH = 'usr/share/doc/asic-testbench/notices.txt'
PERMISSIVE = {'MIT', 'BSD-3-Clause', 'Apache-2.0'}
RETAINED_NOTICES = (
    f'{DIRECTORY}/laravel-skeleton-MIT.txt',
    f'{DIRECTORY}/dejavu-fonts.txt',
    f'{DIRECTORY}/asic-rs.txt',
    f'{DIRECTORY}/php-8.5.12.txt',
    f'{DIRECTORY}/dompdf-fonts.tsv',
)
MANUAL_NOTICES = (
    'THIRD_PARTY.md',
    f'{DIRECTORY}/report-pdf.md',
    *RETAINED_NOTICES,
    f'{DIRECTORY}/components.md',
    f'{DIRECTORY}/locked-apk.tsv',
    f'{DIRECTORY}/installed-os.tsv',
)
BUILD_INPUTS = ('scripts/release/build-lock.json', 'scripts/release/bootstrap.json')
SHA256 = re.compile(r'[a-f0-9]{64}')


def locked_dependencies(root):
    composer = decode((root / 'composer.lock').read_bytes())
    npm = decode((root / 'package-lock.json').read_bytes())
    dependencies = {}
    for group, distribution in (('packages', 'bundled in the application image'),
                                ('packages-dev', 'downloaded for development and tests')):
        for package in composer[group]:
            dist = package['dist']
            source = package.get('source', {})
            dependencies['composer:' + package['name']] = {
                'version': package['version'],
                'license': ' OR '.join(package.get('license', [])) or 'NOASSERTION',
                'source': source.get('url', dist['url']),
                'source_revision': source.get('reference', dist['reference']),
                'download': dist['url'],
                'pin': dist['reference'],
                'distribution': distribution,
            }
    frontend = decode((root / DIRECTORY / 'livewire-frontend.json').read_bytes())
    if frontend['composer_reference'] != dependencies['composer:livewire/livewire']['pin']:
        raise ValueError('Livewire changed; review its bundled frontend packages')
    for prefix, packages, distribution in (
        ('npm', npm['packages'], 'downloaded by npm; review production inclusion'),
        ('livewire-npm', frontend['packages'], 'bundled in the Livewire browser assets'),
    ):
        for path, package in packages.items():
            if path:
                dependencies[f'{prefix}:{path}'] = {
                    'version': package['version'],
                    'license': package.get('license', 'NOASSERTION'),
                    'source': package['resolved'],
                    'download': package['resolved'],
                    'pin': package['integrity'],
                    'distribution': ('downloaded for development and tests' if package.get('dev') else distribution),
                }
    return dependencies


def file_sha256(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def render(root):
    dependencies = locked_dependencies(root)
    inventory = decode((root / DIRECTORY / 'dependencies.json').read_bytes())
    texts = decode((root / DIRECTORY / 'dependency-text.json').read_bytes())
    records = inventory['dependencies']
    exceptions = inventory['license_exceptions']
    if set(records) != set(dependencies):
        raise ValueError('dependency notice catalog does not match the lockfiles')
    if set(exceptions) != {key for key, item in dependencies.items() if item['license'] not in PERMISSIVE}:
        raise ValueError('missing or stale dependency license-policy exception')
    if inventory['build_inputs'] != {path: file_sha256(root / path) for path in BUILD_INPUTS}:
        raise ValueError('release build inputs changed; review component notices')
    if inventory['retained_notices'] != {path: file_sha256(root / path) for path in RETAINED_NOTICES}:
        raise ValueError('retained upstream notice or font inventory changed')

    output = ['ASIC Testbench third-party notices']
    for path in MANUAL_NOTICES:
        output.append(f'==== {path} ====\n' + (root / path).read_text(encoding='utf-8').rstrip('\n'))
    for path in BUILD_INPUTS:
        output.append(f'==== {path} ====\nSHA-256: {inventory["build_inputs"][path]}\n'
                      + (root / path).read_text(encoding='utf-8').rstrip('\n'))

    used_texts = set()
    for key, locked in sorted(dependencies.items()):
        record = records[key]
        if record['lock'] != locked:
            raise ValueError(f'{key}: pinned dependency notice needs review')
        archive_sha = record['archive_sha256']
        if not SHA256.fullmatch(archive_sha):
            raise ValueError(f'{key}: missing upstream archive checksum')
        if key.startswith(('npm:', 'livewire-npm:')):
            raw_digest = bytes.fromhex(record['archive_sha512'])
            integrity = 'sha512-' + base64.b64encode(raw_digest).decode()
            if integrity != locked['pin']:
                raise ValueError(f'{key}: npm notice archive integrity mismatch')
        if not record['files']:
            raise ValueError(f'{key}: missing upstream notice text')
        exception = exceptions.get(key)
        decision = 'Redistributable under the listed terms with the notices retained.'
        if key in exceptions:
            if exception['lock'] != locked or not exception['decision'].strip():
                raise ValueError(f'{key}: license-policy exception needs review')
            decision = exception['decision']

        output.append(f'==== {key} {locked["version"]} ====\n'
                      f'Source: {locked["source"]}\nArchive: {locked["download"]}\n'
                      f'Pin: {locked["pin"]}\nObserved archive SHA-256: {archive_sha}\n'
                      f'License: {locked["license"]}\nDistribution: {locked["distribution"]}\n'
                      f'Redistribution: {decision}')
        for path, sha in sorted(record['files'].items()):
            notice = texts.get(sha, '')
            if not notice.strip() or hashlib.sha256(notice.encode('utf-8')).hexdigest() != sha:
                raise ValueError(f'{key}: missing or changed notice text for {path}')
            used_texts.add(sha)
            output.append(f'---- {path} ----\n' + notice.rstrip('\n'))
    if used_texts != set(texts):
        raise ValueError('unused notice text remains in the dependency catalog')
    return ('\n\n'.join(output) + '\n').encode('utf-8')
