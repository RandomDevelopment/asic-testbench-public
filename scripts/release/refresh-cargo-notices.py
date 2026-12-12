#!/usr/bin/env python3
"""Download and verify the locked crates, then refresh their offline notice catalog."""
from concurrent.futures import ThreadPoolExecutor
import hashlib
import io
from itertools import islice
import json
from pathlib import Path, PurePosixPath
import re
import tarfile
import tomllib
from urllib.request import urlopen

from contract import decode
from notices import (BUILD_LOCK, CARGO_EMBEDDED_LICENSES, CARGO_LOCK, DIRECTORY, MAX_TEXT_CATALOG_BYTES,
                     cargo_dependencies, cargo_license_allowed, file_sha256)

ROOT = Path(__file__).resolve().parents[2]
NOTICE_NAME = re.compile(
    r'(licen[cs]es?|copying|notices?|copyright|authors|patents|unlicense|'
    r'third[ _-]?party(?:[ _-]?notices)?)([._-].*)?', re.IGNORECASE,
)
NOTICE_SUFFIX = re.compile(r'(?:\.(?:[0-9].*|html|md|rst|text|txt))?', re.IGNORECASE)
MAX_ARCHIVE_BYTES = 32 * 1024 * 1024
NOTICE_HEADERS = {
    'cargo:asic-rs-firmwares-goldshell@0.8.11': {
        'src/backends/v1/mod.rs': (1, 2),
        'src/backends/v1/web.rs': (1, 2),
    },
    'cargo:futures-channel@0.3.34': {'src/mpsc/queue.rs': (1, 26)},
    'cargo:icu_properties@2.4.0': {
        'data/PropertyValueAliases.txt': (1, 5),
        'data/prop_numbers.txt': (1, 2),
    },
    # One copy of each distinct grant, plus the CORE-MATH attribution.
    'cargo:libm@0.2.16': {
        'src/math/acos.rs': (2, 11),
        'src/math/acosf.rs': (5, 14),
        'src/math/atan2.rs': (2, 12),
        'src/math/cbrt.rs': (1, 5),
        'src/math/cos.rs': (1, 10),
        'src/math/exp.rs': (2, 10),
        'src/math/exp2.rs': (1, 25),
        'src/math/exp2f.rs': (1, 25),
        'src/math/k_cos.rs': (1, 10),
        'src/math/k_sin.rs': (1, 10),
        'src/math/k_tan.rs': (1, 9),
        'src/math/k_tanf.rs': (2, 10),
        'src/math/rem_pio2.rs': (1, 12),
        'src/math/sin.rs': (1, 10),
        'src/math/tan.rs': (1, 10),
    },
    'cargo:md5crypt@1.0.0': {'src/lib.rs': (36, 58)},
}


def crate_notices(key, locked):
    name, version = key.removeprefix('cargo:').split('@')
    with urlopen(locked['download'], timeout=30) as response:
        if response.url != locked['download']:
            raise ValueError(f'{key}: unexpected crate archive URL')
        payload = response.read(MAX_ARCHIVE_BYTES + 1)
    if len(payload) > MAX_ARCHIVE_BYTES or hashlib.sha256(payload).hexdigest() != locked['pin']:
        raise ValueError(f'{key}: Cargo notice archive checksum mismatch')

    prefix = f'{name}-{version}/'
    with tarfile.open(fileobj=io.BytesIO(payload), mode='r:gz') as archive:
        manifest = tomllib.loads(archive.extractfile(prefix + 'Cargo.toml').read().decode())['package']
        if manifest['name'] != name or manifest['version'] != version:
            raise ValueError(f'{key}: crate archive manifest does not match Cargo.lock')
        # Older Cargo releases used a slash for dual licenses.
        expression = manifest.get('license', 'NOASSERTION').replace('/', ' OR ')
        license_file = manifest.get('license-file')
        if license_file:
            license_file = str(PurePosixPath(license_file))
        files = {}
        for member in archive:
            if not member.isfile() or not member.name.startswith(prefix):
                continue
            relative = member.name.removeprefix(prefix)
            path = PurePosixPath(relative)
            if relative == license_file or (NOTICE_NAME.fullmatch(path.name) and NOTICE_SUFFIX.fullmatch(path.suffix)):
                if relative in files:
                    raise ValueError(f'{key}: duplicate notice file {relative}')
                files[relative] = archive.extractfile(member).read().decode('utf-8')
        if license_file and license_file not in files:
            raise ValueError(f'{key}: archive is missing its declared license file')
        for path, (start, end) in NOTICE_HEADERS.get(key, {}).items():
            with archive.extractfile(prefix + path) as source:
                header = b''.join(islice(source, start - 1, end))
                files[f'{path} (copyright and license header)'] = header.decode('utf-8')
    return expression, files


def write_json(path, data):
    path.write_text(json.dumps(data, indent=2, sort_keys=True, ensure_ascii=False) + '\n', encoding='utf-8')


def refresh(root):
    locked_crates = cargo_dependencies(root)
    reviewed_names = {key.rsplit('@', 1)[0] for key in NOTICE_HEADERS}
    unreviewed = sorted(key for key in locked_crates
                        if key.rsplit('@', 1)[0] in reviewed_names and key not in NOTICE_HEADERS)
    if unreviewed:
        raise ValueError(f'{", ".join(unreviewed)}: review embedded notices for these versions before refreshing')
    catalog_path = root / DIRECTORY / 'dependencies.json'
    text_path = root / DIRECTORY / 'dependency-text.json'
    catalog = decode(catalog_path.read_bytes())
    previous = catalog['dependencies']
    texts = decode(text_path.read_bytes(), max_bytes=MAX_TEXT_CATALOG_BYTES)
    records = {key: record for key, record in previous.items() if not key.startswith('cargo:')}
    previous_exceptions = catalog['license_exceptions']
    exceptions = {key: entry for key, entry in previous_exceptions.items() if not key.startswith('cargo:')}
    pending = []
    with ThreadPoolExecutor(max_workers=8) as pool:
        downloads = {key: pool.submit(crate_notices, key, locked) for key, locked in locked_crates.items()}
        for key, locked in locked_crates.items():
            expression, files = downloads[key].result()
            lock = {**locked, 'license': expression}
            record = {'lock': lock, 'archive_sha256': locked['pin'], 'files': {}}
            for path, notice in files.items():
                sha = hashlib.sha256(notice.encode('utf-8')).hexdigest()
                record['files'][path] = sha
                texts[sha] = notice
            old = previous.get(key, {})
            if old.get('lock') == lock and old.get('supplemental_files'):
                record['supplemental_files'] = old['supplemental_files']
            if not files and not record.get('supplemental_files'):
                pending.append(f'{key}: archive has no notice files; add reviewed supplemental text')
            if not cargo_license_allowed(key, expression):
                exception = previous_exceptions.get(key, {})
                if exception.get('lock') == lock and exception.get('decision', '').strip():
                    exceptions[key] = exception
                else:
                    terms = CARGO_EMBEDDED_LICENSES.get(key, expression)
                    pending.append(f'{key}: {terms} needs a reviewed license-policy exception')
            records[key] = record

    used = {sha for record in records.values()
            for section in ('files', 'supplemental_files') for sha in record.get(section, {}).values()}
    write_json(text_path, {sha: texts[sha] for sha in used})
    build_path = root / BUILD_LOCK
    build_lock = decode(build_path.read_bytes())
    build_lock['cargo_lock_sha256'] = file_sha256(root / CARGO_LOCK)
    write_json(build_path, build_lock)
    catalog['dependencies'] = records
    catalog['license_exceptions'] = exceptions
    catalog['build_inputs'][BUILD_LOCK] = file_sha256(build_path)
    write_json(catalog_path, catalog)

    print(f'Verified {len(locked_crates)} crate archives against Cargo.lock.')
    for key in sorted(locked_crates):
        if key in exceptions:
            print(f'{key}: {records[key]["lock"]["license"]}. {exceptions[key]["decision"]}')
    print(f'{sum("supplemental_files" in records[key] for key in locked_crates)} crates have reviewed supplemental notice sources.')
    for item in pending:
        print(item)
    return bool(pending)


if __name__ == '__main__':
    raise SystemExit(refresh(ROOT))
