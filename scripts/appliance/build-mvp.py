#!/usr/bin/env python3
"""Package a local development appliance. Never changes host networking or mounts disks."""
import argparse
import hashlib
import json
import os
import re
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import tempfile
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[2]
MIB = 1024 * 1024


def run(args, **kwargs):
    return subprocess.run(args, check=True, **kwargs)


def sha(path):
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').hexdigest()


def verify_web_image(image, version):
    command = ("require 'vendor/autoload.php'; echo (require 'config/development.php')['version'], "
               "PHP_EOL, getenv('APP_REVISION'), PHP_EOL, hash_file('sha256', 'composer.lock');")
    image_version, revision, lock_sha256 = subprocess.check_output(
        ['docker', 'run', '--rm', '--network', 'none', '--entrypoint', 'php', image, '-r', command],
        text=True,
    ).split('\n', 2)
    if image_version != version:
        raise ValueError('Web image version does not match appliance source version')
    if lock_sha256 != sha(ROOT / 'composer.lock'):
        raise ValueError('Web image Composer lock does not match appliance notices')
    return revision.strip()


def descriptor(size):
    return f'''<?xml version="1.0" encoding="UTF-8"?>
<Envelope xmlns="http://schemas.dmtf.org/ovf/envelope/1" xmlns:ovf="http://schemas.dmtf.org/ovf/envelope/1" xmlns:rasd="http://schemas.dmtf.org/wbem/wscim/1/cim-schema/2/CIM_ResourceAllocationSettingData" xmlns:vssd="http://schemas.dmtf.org/wbem/wscim/1/cim-schema/2/CIM_VirtualSystemSettingData">
<References><File ovf:id="disk1" ovf:href="testbench.vmdk" ovf:size="{size}"/></References>
<DiskSection><Info>Persistent development appliance disk</Info><Disk ovf:diskId="disk1" ovf:fileRef="disk1" ovf:capacity="21474836480" ovf:format="http://www.vmware.com/interfaces/specifications/vmdk.html#streamOptimized"/></DiskSection>
<NetworkSection><Info>Select bridged networking after import</Info><Network ovf:name="Miner LAN"><Description>Bridged adapter, select your physical LAN interface</Description></Network></NetworkSection>
<VirtualSystem ovf:id="asic-testbench"><Info>ASIC Testbench development appliance</Info><Name>ASIC Testbench development</Name><OperatingSystemSection ovf:id="96"><Info>Debian GNU/Linux AMD64</Info><Description>Debian_64</Description></OperatingSystemSection>
<VirtualHardwareSection><Info>2 CPUs and 4096 MiB RAM recommended</Info><System><vssd:ElementName>Virtual hardware</vssd:ElementName><vssd:InstanceID>0</vssd:InstanceID><vssd:VirtualSystemIdentifier>ASIC Testbench development</vssd:VirtualSystemIdentifier><vssd:VirtualSystemType>virtualbox-2.2</vssd:VirtualSystemType></System>
<Item><rasd:Caption>2 virtual CPUs</rasd:Caption><rasd:InstanceID>1</rasd:InstanceID><rasd:ResourceType>3</rasd:ResourceType><rasd:VirtualQuantity>2</rasd:VirtualQuantity></Item>
<Item><rasd:Caption>4096 MiB memory</rasd:Caption><rasd:InstanceID>2</rasd:InstanceID><rasd:ResourceType>4</rasd:ResourceType><rasd:AllocationUnits>MegaBytes</rasd:AllocationUnits><rasd:VirtualQuantity>4096</rasd:VirtualQuantity></Item>
<Item><rasd:Caption>SATA controller</rasd:Caption><rasd:InstanceID>3</rasd:InstanceID><rasd:ResourceType>20</rasd:ResourceType><rasd:ResourceSubType>AHCI</rasd:ResourceSubType><rasd:Address>0</rasd:Address></Item>
<Item><rasd:Caption>Persistent disk</rasd:Caption><rasd:InstanceID>4</rasd:InstanceID><rasd:Parent>3</rasd:Parent><rasd:AddressOnParent>0</rasd:AddressOnParent><rasd:ResourceType>17</rasd:ResourceType><rasd:HostResource>/disk/disk1</rasd:HostResource></Item>
<Item><rasd:Caption>Miner LAN</rasd:Caption><rasd:InstanceID>5</rasd:InstanceID><rasd:ResourceType>10</rasd:ResourceType><rasd:ResourceSubType>E1000</rasd:ResourceSubType><rasd:Connection>Miner LAN</rasd:Connection><rasd:AutomaticAllocation>true</rasd:AutomaticAllocation></Item>
</VirtualHardwareSection></VirtualSystem></Envelope>'''


def validate(ova):
    with tarfile.open(ova) as archive:
        names = archive.getnames()
        if names != ['testbench.ovf', 'testbench.mf', 'testbench.vmdk']:
            raise ValueError('Unexpected OVA members')
        for member in archive:
            if not member.isfile():
                raise ValueError('Only regular archive members are accepted')
        ET.fromstring(archive.extractfile('testbench.ovf').read())
        manifest = archive.extractfile('testbench.mf').read().decode()
        for name in ['testbench.ovf', 'testbench.vmdk']:
            digest = hashlib.file_digest(archive.extractfile(name), 'sha256').hexdigest()
            if f'SHA256({name})= {digest}\n' not in manifest:
                raise ValueError('Manifest mismatch')
    return {'archive_valid': True, 'virtualbox_import_tested': False}


def package(directory):
    if not (directory / 'build.json').is_file():
        raise ValueError('Disk build has not completed')
    version = json.loads((directory / 'build.json').read_text()).get('version', '')
    if not re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+(?:-[a-z0-9.]+)?', version):
        raise ValueError('Disk build has no valid version')
    disk = directory / 'testbench.raw'
    vmdk = directory / 'testbench.vmdk'
    run(['qemu-img', 'convert', '-f', 'raw', '-O', 'vmdk', '-o', 'subformat=streamOptimized,compat6=on', str(disk), str(vmdk)])
    (directory / 'testbench.ovf').write_text(descriptor(vmdk.stat().st_size))
    (directory / 'testbench.mf').write_text(''.join('SHA256(' + name + ')= ' + sha(directory / name) + '\n' for name in ['testbench.ovf', 'testbench.vmdk']))
    path = directory / f'asic-testbench-{version}-amd64.ova'
    with tarfile.open(path, 'w', format=tarfile.USTAR_FORMAT) as archive:
        for name in ['testbench.ovf', 'testbench.mf', 'testbench.vmdk']:
            archive.add(directory / name, arcname=name)
    validate(path)
    (directory / (path.name + '.sha256')).write_text(sha(path) + '  ' + path.name + '\n')
    print(path)


def install_debug_logs(root):
    source = ROOT / 'scripts/appliance'
    config = root / 'etc/systemd/journald.conf.d'
    config.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(source / 'journald.conf', config / 'testbench.conf')
    (root / 'var/log/journal').mkdir(parents=True, exist_ok=True)
    units = root / 'etc/systemd/system'
    flush = units / 'systemd-journal-flush.service.d'
    flush.mkdir()
    (flush / 'testbench.conf').write_text('[Unit]\nConditionPathIsMountPoint=/var/log/journal\n')
    with (root / 'etc/fstab').open('a') as fstab:
        fstab.write('/var/lib/testbench/journal /var/log/journal none bind,nofail,x-systemd.requires-mounts-for=/var/lib/testbench 0 0\n')
    shutil.copyfile(source / 'debug-logs.py', root / 'usr/lib/testbench-release/debug-logs.py')
    for name in ['testbench-debug-logs.service', 'testbench-debug-logs.timer']:
        shutil.copyfile(source / name, units / name)
    (units / 'timers.target.wants/testbench-debug-logs.timer').symlink_to('../testbench-debug-logs.timer')


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--rootfs', type=Path)
    parser.add_argument('--output', type=Path, required=True)
    parser.add_argument('--web-image')
    parser.add_argument('--proxy-image')
    parser.add_argument('--observation-image')
    parser.add_argument('--database-image')
    parser.add_argument('--validate', action='store_true')
    parser.add_argument('--package', action='store_true')
    parser.add_argument('--boot-files', type=Path)
    parser.add_argument('--boot-sector', type=Path)
    args = parser.parse_args()
    if args.validate:
        print(json.dumps(validate(args.output)))
        return
    if args.package:
        package(args.output)
        return
    args.output.mkdir(parents=True, exist_ok=False)
    build(args)


def build(args):
    sys.path.insert(0, str(ROOT / 'scripts/release'))
    from notices import render as render_notices

    source_notices = render_notices(ROOT)
    destination = args.output.resolve()
    with tempfile.TemporaryDirectory(prefix='asic-mvp-root-', dir=destination) as temporary:
        root = Path(temporary)
        with tarfile.open(args.rootfs) as archive:
            archive.extractall(root, filter='fully_trusted')
        app = root / 'opt/testbench'
        app.mkdir(parents=True)
        base = json.loads(subprocess.check_output(
            ['docker', 'compose', '--env-file', '/dev/null', '-f', str(ROOT / 'compose.yaml'),
             '-f', str(ROOT / 'compose.dhcp.yaml'), 'config', '--no-interpolate', '--format', 'json'],
            env={**os.environ, 'COMPOSE_PROJECT_NAME': 'asic-testbench'},
        ))
        ids = {}
        sources = {'web': args.web_image, 'proxy': args.proxy_image, 'observation-agent': args.observation_image,
                   'database': args.database_image or 'mariadb:11.4@sha256:1292844148b311e4ed4300022a996d39083f415a963e970cf47cad1b3b18e3a6'}
        for role, source in sources.items():
            ids[role] = subprocess.check_output(['docker', 'image', 'inspect', source, '--format', '{{.Id}}']).decode().strip()
        services = {name: base['services'][name] for name in ['web', 'worker', 'scheduler', 'database', 'proxy']}
        for name, service in services.items():
            for field in ['build', 'profiles', 'labels']:
                service.pop(field, None)
            service['image'] = ids.get(name, ids['web'])
            service['pull_policy'] = 'never'
        for role in ('web', 'worker', 'scheduler'):
            services[role]['environment']['DISCOVERY_QUEUE'] = 'discovery'
        services['discovery-worker'] = {
            **services['worker'], 'scale': 4,
            'command': ['php', 'artisan', 'queue:work', '--queue=discovery', '--sleep=1', '--tries=3', '--timeout=10'],
        }
        for role in ['web', 'proxy']:
            services[role]['healthcheck'].update({'interval': '10s', 'timeout': '30s', 'start_period': '120s', 'retries': 60})
        services['database']['healthcheck'].update({'interval': '10s', 'timeout': '30s', 'start_period': '120s', 'retries': 60})
        services['database']['environment']['MARIADB_INITDB_SKIP_TZINFO'] = '1'
        services['proxy']['ports'] = ['80:8080']
        services['proxy']['networks'] = ['application', 'ingress']
        services['observation-agent'] = {'image': ids['observation-agent'], 'pull_policy': 'never', 'environment': {'MINER_AGENT_TOKEN': '${MINER_AGENT_TOKEN:?required}', 'VNISH_BENCH_PASSWORD': '${VNISH_BENCH_PASSWORD:-}', 'VNISH_POOL_SECRETS': '${VNISH_POOL_SECRETS:-}', 'VNISH_BENCH_NETWORK': '${VNISH_BENCH_NETWORK:-}', 'VNISH_BENCH_DENIED_NETWORKS': '${VNISH_BENCH_DENIED_NETWORKS:-}'}, 'user': '65534:65534', 'read_only': True, 'cap_drop': ['ALL'], 'security_opt': ['no-new-privileges:true'], 'restart': 'unless-stopped', 'networks': ['application', 'miner-read']}
        compose = {'name': 'asic-testbench', 'services': services, 'volumes': {key: {} for key in base['volumes']}, 'networks': {'application': {'internal': True}, 'ingress': {}, 'miner-read': {}}}
        version = re.search(r"'version' => '([^']+)'", (ROOT / 'config/development.php').read_text()).group(1)
        image_revision = verify_web_image(ids['web'], version)
        metadata = {'version': version, 'source_sha': subprocess.check_output(['git', '-C', str(ROOT), 'rev-parse', 'HEAD']).decode().strip(), 'source_dirty': bool(subprocess.check_output(['git', '-C', str(ROOT), 'status', '--porcelain'])), 'images': ids}
        if not metadata['source_dirty'] and image_revision == metadata['source_sha']:
            metadata['sequence'] = int(subprocess.check_output(['git', '-C', str(ROOT), 'rev-list', '--first-parent', '--count', metadata['source_sha']]))
        (app / 'version').write_text(version)
        (app / 'build.json').write_text(json.dumps(metadata, indent=2))
        (app / 'compose.json').write_text(json.dumps(compose, indent=2))
        (app / 'notices.txt').write_bytes(source_notices)
        run(['docker', 'save', '-o', str(app / 'initial-images.tar'), *sorted(set(ids.values()))])
        shutil.copyfile(ROOT / 'scripts/appliance/update.py', root / 'usr/lib/testbench-release/update.py')
        shutil.copyfile(ROOT / 'scripts/appliance/feed.py', root / 'usr/lib/testbench-release/feed.py')
        (app / 'image-ids.json').write_text(json.dumps(ids, indent=2))
        for source, target in [('start.sh', 'testbench-start'), ('console.sh', 'testbench-console')]:
            path = root / 'usr/local/sbin' / target
            shutil.copyfile(ROOT / 'scripts/appliance' / source, path)
            path.chmod(0o755)
        units = root / 'etc/systemd/system'
        (units / 'testbench.service').write_text('[Unit]\nDescription=ASIC Testbench development application\nAfter=docker.service network-online.target\nRequires=docker.service\nRequiresMountsFor=/var/lib/testbench\n[Service]\nType=oneshot\nRemainAfterExit=yes\nExecStart=/usr/local/sbin/testbench-start\nTimeoutStartSec=1800\nRestart=on-failure\nRestartSec=30\nStandardOutput=journal+console\n[Install]\nWantedBy=multi-user.target\n')
        (units / 'multi-user.target.wants/testbench.service').symlink_to('../testbench.service')
        (units / 'testbench-console.service').write_text('[Unit]\nDescription=ASIC Testbench console URL\nAfter=network-online.target\n[Service]\nType=oneshot\nExecStart=/usr/local/sbin/testbench-console\n')
        (units / 'testbench-console.timer').write_text('[Unit]\nDescription=Refresh appliance address\n[Timer]\nOnBootSec=15\nOnUnitActiveSec=30\n[Install]\nWantedBy=timers.target\n')
        (units / 'timers.target.wants').mkdir(exist_ok=True)
        (units / 'timers.target.wants/testbench-console.timer').symlink_to('../testbench-console.timer')
        for name in ['testbench-update.service', 'testbench-update.timer']:
            shutil.copyfile(ROOT / 'scripts/appliance' / name, units / name)
        (units / 'timers.target.wants/testbench-update.timer').symlink_to('../testbench-update.timer')
        # First direct-kernel packaging boot installs GRUB. This also works on a blank new disk.
        (units / 'testbench-bootloader.service').write_text('[Unit]\nDescription=Install appliance BIOS bootloader\nBefore=testbench.service\nConditionPathExists=!/boot/grub/grub.cfg\n[Service]\nType=oneshot\nExecStart=/usr/sbin/grub-install --target=i386-pc --recheck /dev/sda\nExecStart=/usr/sbin/update-grub\n[Install]\nWantedBy=multi-user.target\n')
        (units / 'multi-user.target.wants/testbench-bootloader.service').symlink_to('../testbench-bootloader.service')
        if args.boot_files:
            shutil.copytree(args.boot_files, root / 'boot/grub', dirs_exist_ok=True)
        (root / 'etc/default/grub').write_text('GRUB_TIMEOUT=1\nGRUB_CMDLINE_LINUX="console=tty0 console=ttyS0,115200"\n')
        (root / 'etc/fstab').write_text('LABEL=testbench-root / ext4 defaults 0 1\nLABEL=testbench-data /var/lib/testbench ext4 defaults,nodev,nosuid 0 2\n')
        install_debug_logs(root)
        # Matching Docker veth interfaces makes networkd detach them from their bridges.
        (root / 'etc/systemd/network/20-wired.network').write_text('[Match]\nName=en* eth*\nType=ether\n\n[Network]\nDHCP=yes\n')
        firewall = root / 'etc/nftables.conf'
        firewall.write_text(firewall.read_text().replace('policy drop; }\n}', 'policy drop; iifname "docker0" accept; oifname "docker0" accept; iifname "br-*" accept; oifname "br-*" accept; }\n}'))
        disk = destination / 'testbench.raw'
        with disk.open('wb') as stream:
            stream.truncate(20 * 1024 * MIB)
        run(['sfdisk', str(disk)], input=b'label: dos\nunit: sectors\n\nstart=2048, size=8388608, type=83, bootable\nstart=8390656, type=83\n')
        for name, size, label, content, offset in [('root.ext4', 4096 * MIB, 'testbench-root', root, MIB), ('data.ext4', 20 * 1024 * MIB - 4097 * MIB, 'testbench-data', None, 4097 * MIB)]:
            filesystem = destination / name
            with filesystem.open('wb') as stream:
                stream.truncate(size)
            command = ['mke2fs', '-q', '-F', '-t', 'ext4', '-L', label, '-E', 'lazy_itable_init=0,lazy_journal_init=0']
            if content:
                command += ['-d', str(content)]
            if label == 'testbench-root' and args.boot_files:
                config = (args.boot_files / 'grub.cfg').read_text()
                identifier = re.search(r'root=UUID=([a-f0-9-]{36})', config).group(1)
                command += ['-U', identifier]
            run(command + [str(filesystem)])
            with filesystem.open('rb') as source, disk.open('r+b') as target:
                target.seek(offset)
                while chunk := source.read(MIB):
                    if chunk == bytes(len(chunk)):
                        target.seek(len(chunk), 1)
                    else:
                        target.write(chunk)
            filesystem.unlink()
        if args.boot_sector:
            with args.boot_sector.open('rb') as source, disk.open('r+b') as target:
                content = source.read(MIB)
                require_length = len(content) == MIB
                if not require_length:
                    raise ValueError('Incomplete boot sector')
                # Keep the new partition table and copy only BIOS code and the GRUB embedding area.
                target.write(content[:440])
                target.seek(512)
                target.write(content[512:])
        (destination / 'build.json').write_text(json.dumps({**metadata, 'boot_tested': False, 'bundled_images_development_exception': True}, indent=2))
    print(disk)


if __name__ == '__main__':
    main()
