#!/usr/bin/env python3
"""Create test-only signed metadata around an actual local application image.

Other role metadata and scan/reproducibility statements are synthetic fixtures.
This is an activation/authenticity integration probe, never release acceptance.
The private key is disposable, local to this probe and deleted after signing.
"""
import argparse
import base64
import hashlib
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'scripts/release'))
from contract import canonical, public_key_id, REQUIRED_ARTIFACTS, IMAGE_ROLES

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--image', required=True)
parser.add_argument('--source-sha', required=True)
parser.add_argument('--version', required=True)
parser.add_argument('--sequence', type=int, required=True)
parser.add_argument('--output', type=Path, required=True)
args = parser.parse_args()
args.output.mkdir(mode=0o700, parents=True, exist_ok=False)
folder = args.output / 'candidate'; folder.mkdir()
trust = args.output / 'test-only-trust'; trust.mkdir()
now = int(time.time())
builder = 'https://example.invalid/test-only-development-update-probe'
lock = json.loads((ROOT / 'scripts/release/build-lock.json').read_bytes())
(trust / 'build-lock.json').write_bytes(canonical(lock))
(trust / 'policy.json').write_bytes(canonical({'builder_id': builder, 'revoked_digests': []}))


def digest(raw):
    return hashlib.sha256(raw).hexdigest()


def add(archive, name, raw):
    item = tarfile.TarInfo(name); item.size = len(raw)
    archive.addfile(item, io.BytesIO(raw))


with tempfile.TemporaryDirectory(prefix='asic-update-test-key-') as temporary:
    work = Path(temporary)
    subprocess.run(['docker', 'save', '-o', str(work / 'docker.tar'), args.image], check=True)
    web = folder / 'web'; web.mkdir()
    with tarfile.open(work / 'docker.tar') as source, tarfile.open(web / 'image-1.oci', 'w') as target:
        image = json.load(source.extractfile('manifest.json'))[0]
        config = source.extractfile(image['Config']).read()
        add(target, 'blobs/sha256/' + digest(config), config)
        layers = []
        for name in image['Layers']:
            raw = source.extractfile(name).read()
            identity = digest(raw)
            add(target, 'blobs/sha256/' + identity, raw)
            layers.append({'mediaType': 'application/vnd.oci.image.layer.v1.tar', 'digest': 'sha256:' + identity, 'size': len(raw)})
        manifest = canonical({'schemaVersion': 2, 'mediaType': 'application/vnd.oci.image.manifest.v1+json', 'config': {'mediaType': 'application/vnd.oci.image.config.v1+json', 'digest': 'sha256:' + digest(config), 'size': len(config)}, 'layers': layers})
        manifest_hash = digest(manifest)
        add(target, 'blobs/sha256/' + manifest_hash, manifest)
        add(target, 'index.json', canonical({'schemaVersion': 2, 'manifests': [{'mediaType': 'application/vnd.oci.image.manifest.v1+json', 'digest': 'sha256:' + manifest_hash, 'size': len(manifest)}]}))
        add(target, 'oci-layout', b'{"imageLayoutVersion":"1.0.0"}')
    sbom = canonical({'fixture_only': True, 'release_acceptance': False})
    scan = canonical({'fixture_only': True, 'release_acceptance': False})
    provenance = canonical({'subject': [{'name': 'oci/web', 'digest': {'sha256': manifest_hash}}], 'predicate': {'runDetails': {'builder': {'id': builder}}, 'buildDefinition': {'externalParameters': {'source_sha': args.source_sha}}}})
    evidence_images = {}
    for role in ['web', 'proxy', 'miner-agent', 'database']:
        role_folder = folder / role; role_folder.mkdir(exist_ok=True)
        if role != 'web':
            os.link(web / 'image-1.oci', role_folder / 'image-1.oci')
        role_provenance = canonical({**json.loads(provenance), 'subject': [{'name': 'oci/' + role, 'digest': {'sha256': manifest_hash}}]})
        for name, raw in [('sbom.spdx.json', sbom), ('scan.json', scan), ('provenance.json', role_provenance)]:
            (role_folder / name).write_bytes(raw)
        evidence_images[role] = {'digest': manifest_hash, 'sbom_sha256': digest(sbom), 'scan_sha256': digest(scan), 'provenance_sha256': digest(role_provenance), 'reproducible': True}
    evidence = {'schema_version': 1, 'source_sha': args.source_sha, 'images': evidence_images, 'created_at': now, 'expires_at': now + 3600, 'lock_sha256': digest(canonical(lock))}
    manifest = {'schema_version': 1, 'version': args.version, 'channel': 'beta', 'sequence': args.sequence, 'source_sha': args.source_sha,
                'created_at': now, 'expires_at': now + 3600, 'minimum_bootstrap': '1.0.0', 'migrations': {'minimum': 1, 'maximum': 1}, 'rollout': 'available',
                'images': {role: {'reference': 'example.invalid/test-only-application@sha256:' + manifest_hash, 'platform': 'linux/amd64'} for role in IMAGE_ROLES},
                'artifacts': {name: {'size': len(name), 'sha256': digest(name.encode())} for name in REQUIRED_ARTIFACTS}}
    subprocess.run(['openssl', 'genpkey', '-algorithm', 'ED25519', '-out', str(work / 'test-private.pem')], check=True)
    public = subprocess.check_output(['openssl', 'pkey', '-in', str(work / 'test-private.pem'), '-pubout']).decode()
    identity = public_key_id(public)
    (trust / 'trusted-keys.json').write_bytes(canonical({identity: {'public_key': public, 'not_before': now - 1, 'expires_at': now + 3600, 'revoked': False}}))
    for name, field, document in [('envelope.json', 'manifest', manifest), ('image-envelope.json', 'evidence', evidence)]:
        (work / 'signed.json').write_bytes(canonical(document))
        signature = subprocess.check_output(['openssl', 'pkeyutl', '-sign', '-inkey', str(work / 'test-private.pem'), '-rawin', '-in', str(work / 'signed.json')])
        (folder / name).write_bytes(canonical({field: document, 'key_id': identity, 'signature': base64.b64encode(signature).decode()}))
(args.output / 'PROBE-ONLY.txt').write_text(__doc__)
print(json.dumps({'candidate': str(folder), 'trust': str(trust), 'actual_image': args.image, 'version': args.version, 'release_acceptance': False}))
