"""Render checked-in notice text against the exact dependency pins, offline."""
import base64
import hashlib
import re
import tomllib

from contract import MAX_DOCUMENT_BYTES, decode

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
BUILD_LOCK = 'scripts/release/build-lock.json'
BUILD_INPUTS = (BUILD_LOCK, 'scripts/release/bootstrap.json')
CARGO_LOCK = 'miner-agent/asic-rs/Cargo.lock'
CARGO_SOURCE = 'registry+https://github.com/rust-lang/crates.io-index'
CARGO_EMBEDDED_LICENSES = {
    'cargo:futures-channel@0.3.34': 'BSD-2-Clause-Views',
    'cargo:libm@0.2.16': 'BSD-2-Clause AND SunPro',
    'cargo:md5crypt@1.0.0': 'BSD-2-Clause',
}
MAX_TEXT_CATALOG_BYTES = 2 * MAX_DOCUMENT_BYTES
SHA256 = re.compile(r'[a-f0-9]{64}')
SPDX_ID = re.compile(r'(?:DocumentRef-[a-zA-Z0-9.-]+:LicenseRef-[a-zA-Z0-9.-]+|[a-zA-Z0-9.-]+\+?)')


def cargo_dependencies(root):
    packages = tomllib.loads((root / CARGO_LOCK).read_text(encoding='utf-8'))['package']
    dependencies = {}
    for package in packages:
        name, version = package['name'], package['version']
        source, checksum = package.get('source'), package.get('checksum')
        if name == 'asic-rs-agent' and source is None and checksum is None:
            continue
        if (source != CARGO_SOURCE or not isinstance(checksum, str) or not SHA256.fullmatch(checksum)
                or not re.fullmatch(r'[a-zA-Z0-9_-]+', name)
                or not re.fullmatch(r'[0-9][a-zA-Z0-9.+-]*', version)):
            raise ValueError('unsupported Cargo dependency pin')
        key = f'cargo:{name}@{version}'
        if key in dependencies:
            raise ValueError(f'{key}: duplicate Cargo dependency')
        dependencies[key] = {
            'version': version,
            'source': source,
            'download': f'https://static.crates.io/crates/{name}/{name}-{version}.crate',
            'pin': checksum,
            'distribution': 'bundled in the observation-agent binary when selected for the build',
        }
    return dependencies


def cargo_license_allowed(key, expression):
    if key in CARGO_EMBEDDED_LICENSES:
        expression = f'({expression}) AND {CARGO_EMBEDDED_LICENSES[key]}'
    tokens = iter(re.findall(r'\(|\)|[^\s()]+', expression))
    current = next(tokens, None)

    def take(token):
        nonlocal current
        if current != token:
            return False
        current = next(tokens, None)
        return True

    def identifier():
        if current is None or current in ('AND', 'OR', 'WITH') or not SPDX_ID.fullmatch(current):
            raise ValueError('invalid Cargo SPDX license expression')
        value = current
        take(value)
        return value

    def term():
        if take('('):
            allowed = alternatives()
            if not take(')'):
                raise ValueError('invalid Cargo SPDX license expression')
            return allowed
        license_id = identifier()
        if take('WITH'):
            license_id += ' WITH ' + identifier()
        return license_id in PERMISSIVE

    def conjunction():
        allowed = term()
        while take('AND'):
            other = term()
            allowed = allowed and other
        return allowed

    def alternatives():
        allowed = conjunction()
        while take('OR'):
            other = conjunction()
            allowed = allowed or other
        return allowed

    allowed = alternatives()
    if current is not None:
        raise ValueError('invalid Cargo SPDX license expression')
    return allowed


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
    cargo = cargo_dependencies(root)
    inventory = decode((root / DIRECTORY / 'dependencies.json').read_bytes())
    texts = decode((root / DIRECTORY / 'dependency-text.json').read_bytes(), max_bytes=MAX_TEXT_CATALOG_BYTES)
    records = inventory['dependencies']
    exceptions = inventory['license_exceptions']
    if set(records) != set(dependencies) | set(cargo):
        raise ValueError('dependency notice catalog does not match the lockfiles')
    needs_exception = {key for key, item in dependencies.items() if item['license'] not in PERMISSIVE}
    for key, locked in cargo.items():
        license_expression = records[key]['lock']['license']
        dependencies[key] = {**locked, 'license': license_expression}
        if not cargo_license_allowed(key, license_expression):
            needs_exception.add(key)
    if set(exceptions) != needs_exception:
        raise ValueError('missing or stale dependency license-policy exception')
    if decode((root / BUILD_LOCK).read_bytes())['cargo_lock_sha256'] != file_sha256(root / CARGO_LOCK):
        raise ValueError('Cargo.lock changed; regenerate and review crate notices')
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
        if key in cargo and archive_sha != locked['pin']:
            raise ValueError(f'{key}: Cargo notice archive checksum mismatch')
        notice_files = record['files'] | record.get('supplemental_files', {}) if key in cargo else record['files']
        if not notice_files:
            raise ValueError(f'{key}: missing upstream notice text')
        exception = exceptions.get(key)
        decision = 'Redistributable under the listed terms with the notices retained.'
        if key in exceptions:
            if exception['lock'] != locked or not exception['decision'].strip():
                raise ValueError(f'{key}: license-policy exception needs review')
            decision = exception['decision']

        embedded_license = CARGO_EMBEDDED_LICENSES.get(key)
        embedded_terms = f'Embedded license terms: {embedded_license}\n' if embedded_license else ''
        output.append(f'==== {key} {locked["version"]} ====\n'
                      f'Source: {locked["source"]}\nArchive: {locked["download"]}\n'
                      f'Pin: {locked["pin"]}\nObserved archive SHA-256: {archive_sha}\n'
                      f'License: {locked["license"]}\n{embedded_terms}Distribution: {locked["distribution"]}\n'
                      f'Redistribution: {decision}')
        for path, sha in sorted(notice_files.items()):
            notice = texts.get(sha, '')
            if not notice.strip() or hashlib.sha256(notice.encode('utf-8')).hexdigest() != sha:
                raise ValueError(f'{key}: missing or changed notice text for {path}')
            used_texts.add(sha)
            output.append(f'---- {path} ----\n' + notice.rstrip('\n'))
    if used_texts != set(texts):
        raise ValueError('unused notice text remains in the dependency catalog')
    return ('\n\n'.join(output) + '\n').encode('utf-8')
