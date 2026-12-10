"""Validate and publish development assets to the public source mirror."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
from urllib.error import HTTPError
from urllib.request import urlopen

SOURCE = 'RandomDevelopment/asic-testbench'
TARGET = 'RandomDevelopment/asic-testbench-public'
TAG = 'development'
VERSION = r'[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9.]+)?'
SEQUENCE = r'[1-9][0-9]{0,14}'
REVISION = r'[0-9a-f]{40}'
OVA = rf'asic-testbench-{VERSION}-({SEQUENCE})-({REVISION})-amd64\.ova'
BUNDLE = rf'testbench-update-({SEQUENCE})-({REVISION})\.tar\.gz'
ASSET = re.compile(rf'(?:{OVA}(?:\.sha256)?|{BUNDLE})')
DIGEST = re.compile(r'sha256:[0-9a-f]{64}')
LIMIT = 2 * 1024 ** 3


def require(condition, message):
    if not condition:
        raise ValueError(message)


def gh(*args):
    return subprocess.check_output(['gh', *args], text=True)


def gh_json(*args):
    return json.loads(gh('api', *args))


def public_api(path):
    try:
        with urlopen('https://api.github.com/repos/' + TARGET + path, timeout=30) as response:
            return json.load(response)
    except HTTPError as error:
        if error.code == 404:
            return None
        raise


def require_source(revision, run, attempt):
    require(re.fullmatch(REVISION, revision) and run > 0 and attempt > 0, 'Invalid Full CI identity')
    pages = gh_json(f'repos/{SOURCE}/actions/runs/{run}/attempts/{attempt}/jobs', '--paginate', '--slurp')
    passed = [job['head_sha'] for page in pages for job in page['jobs']
              if job['name'] == 'Full CI gate' and job['conclusion'] == 'success']
    require(passed == [revision], 'Full CI gate did not pass at the source revision')
    relation = gh_json(f'repos/{SOURCE}/compare/{revision}...main?per_page=1')['status']
    require(relation in ('ahead', 'identical'), 'The tested revision is outside source main history')


def require_mirror(target, revision):
    require(target == TARGET, 'Unexpected release target')
    require(re.fullmatch(REVISION, revision), 'Invalid source revision')
    repo = public_api('')
    require(repo and repo['full_name'] == TARGET and repo['private'] is False, 'Release target must be the public mirror')
    relation = public_api(f'/compare/{revision}...main?per_page=1')
    require(relation and relation['status'] in ('ahead', 'identical'), 'The source revision is outside mirror main history')


def require_release_tag(revision):
    ref = public_api(f'/git/ref/tags/{TAG}')
    if ref is None:
        return
    target = ref['object']
    while target['type'] == 'tag':
        target = public_api(f'/git/tags/{target["sha"]}')['object']
    require(target['type'] == 'commit' and target['sha'] == revision,
            'The existing development tag points to a different revision')


def checksum(path):
    with path.open('rb') as content:
        return hashlib.file_digest(content, 'sha256').hexdigest()


def release_files(directory, revision, sequence):
    require(re.fullmatch(REVISION, revision) and re.fullmatch(SEQUENCE, str(sequence)), 'Invalid release identity')
    ovas = list(directory.glob('*.ova'))
    require(len(ovas) == 1, 'Expected one OVA')
    ova, = ovas
    match = re.fullmatch(OVA, ova.name)
    require(match and match.groups() == (str(sequence), revision), 'OVA filename does not match the tested revision and sequence')
    sidecar = ova.with_suffix('.ova.sha256')
    bundle = directory / f'testbench-update-{sequence}-{revision}.tar.gz'
    files = (ova, sidecar, bundle)
    require(all(path.is_file() and not path.is_symlink() for path in files), 'The OVA, its checksum and the bundle are required')
    for path in files:
        size = path.stat().st_size
        require(0 < size < LIMIT, f'{path.name} is {size:,} bytes. GitHub release assets must be less than {LIMIT:,} bytes.')
    hashes = {path.name: checksum(path) for path in files}
    require(sidecar.read_text() == f'{hashes[ova.name]}  {ova.name}\n', 'OVA checksum mismatch')
    return files, hashes


def release_assets():
    pages = gh_json(f'repos/{TARGET}/releases', '--paginate', '--slurp')
    release = next((release for page in pages for release in page if release['tag_name'] == TAG), None)
    if not release:
        return None
    require(release['prerelease'] is True and release['draft'] is False, 'The development release must be a published prerelease')
    pages = gh_json(f'repos/{TARGET}/releases/{release["id"]}/assets', '--paginate', '--slurp')
    return [asset for page in pages for asset in page]


def asset_sequence(name):
    match = ASSET.fullmatch(name)
    return int(match[1] or match[3]) if match else 0


def uploaded(assets):
    return {asset['name']: asset['digest'] for asset in assets
            if asset['state'] == 'uploaded' and DIGEST.fullmatch(asset.get('digest') or '')}


def publish(target, directory, revision, sequence):
    require_mirror(target, revision)
    files, hashes = release_files(directory, revision, sequence)
    ova, sidecar, bundle = files
    assets = release_assets()
    current = assets or []
    require(all(asset_sequence(asset['name']) <= sequence for asset in current
                if asset['state'] == 'uploaded'), 'A newer tested sequence is already published')
    require(all(asset_sequence(asset['name']) != sequence or asset['name'] in hashes for asset in current),
            'A different asset already uses this release sequence')
    command = ('--repo', TARGET)
    expected = {name: 'sha256:' + digest for name, digest in hashes.items()}
    if assets is None:
        require_release_tag(revision)
        # Create the channel before uploading so retries never inherit an unfinished draft.
        gh('api', '--method', 'POST', f'repos/{TARGET}/releases',
           '-f', f'tag_name={TAG}', '-f', f'target_commitish={revision}', '-F', 'draft=false', '-F', 'prerelease=true',
           '-f', 'name=Development downloads',
           '-f', 'body=VirtualBox appliances and opt-in application updates. Each asset filename identifies its source commit.')
    existing = uploaded(current)
    if ova.name in existing and sidecar.name in existing:
        remote = gh('release', 'download', TAG, *command, '--pattern', sidecar.name, '--output', '-')
        require(remote == f'{existing[ova.name][7:]}  {ova.name}\n', 'Published OVA and checksum disagree')
        expected.update({name: existing[name] for name in (ova.name, sidecar.name)})
    else:
        if any(asset['name'] == ova.name for asset in current):
            gh('release', 'delete-asset', TAG, ova.name, *command, '--yes')
        if existing.get(sidecar.name) != expected[sidecar.name]:
            gh('release', 'upload', TAG, str(sidecar), *command, '--clobber')
            require(uploaded(release_assets() or []).get(sidecar.name) == expected[sidecar.name],
                    'GitHub did not confirm the OVA checksum upload')
        gh('release', 'upload', TAG, str(ova), *command)
    if bundle.name in existing:
        expected[bundle.name] = existing[bundle.name]
    else:
        gh('release', 'upload', TAG, str(bundle), *command, '--clobber')
    current = release_assets() or []
    confirmed = uploaded(current)
    require(all(confirmed.get(name) == digest for name, digest in expected.items()), 'GitHub did not confirm all release asset digests')
    # Each asset type keeps the current release and its most recent complete predecessor.
    for pattern in (OVA, BUNDLE):
        complete = [name for name in confirmed if re.fullmatch(pattern, name)
                    and (pattern == BUNDLE or name + '.sha256' in confirmed)]
        keep = sorted(complete, key=asset_sequence, reverse=True)[:2]
        if pattern == OVA:
            keep += [name + '.sha256' for name in keep]
            pattern += r'(?:\.sha256)?'
        for asset in current:
            if re.fullmatch(pattern, asset['name']) and asset['name'] not in keep:
                gh('api', '--method', 'DELETE', f'repos/{TARGET}/releases/assets/{int(asset["id"])}')
    for name, digest in expected.items():
        print(f'https://github.com/{TARGET}/releases/download/{TAG}/{name} {digest}')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('mode', choices=('source', 'mirror', 'dry-run', 'publish'))
    parser.add_argument('--revision', required=True)
    parser.add_argument('--target', default=TARGET)
    parser.add_argument('--sequence', type=int)
    parser.add_argument('--directory', type=Path)
    parser.add_argument('--run', type=int)
    parser.add_argument('--attempt', type=int)
    args = parser.parse_args()
    try:
        if args.mode == 'source':
            require_source(args.revision, args.run, args.attempt)
        elif args.mode == 'mirror':
            require_mirror(args.target, args.revision)
        elif args.mode == 'dry-run':
            require(args.target == TARGET, 'Unexpected release target')
            files, hashes = release_files(args.directory, args.revision, args.sequence)
            print(f'Dry run for {args.target}')
            for path in files:
                print(f'{path.name} ({path.stat().st_size:,} bytes), SHA-256 {hashes[path.name]}')
        else:
            require(bool(os.environ.get('GH_TOKEN')), 'Provision the PUBLIC_MIRROR_RELEASE_TOKEN secret in the source repository')
            publish(args.target, args.directory, args.revision, args.sequence)
    except (ValueError, HTTPError) as error:
        parser.exit(1, f'{error}\n')


if __name__ == '__main__':
    main()
