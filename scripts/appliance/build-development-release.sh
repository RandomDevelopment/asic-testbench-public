#!/usr/bin/env bash
set -Eeuo pipefail

revision=$1
output=$2
test "$(git rev-parse HEAD)" = "$revision"
work=$(mktemp -d)
builder="development-${GITHUB_RUN_ID:-$$}-${GITHUB_RUN_ATTEMPT:-1}"
mkdir "$work/root" "$work/data"
loop=
cleanup() {
    status=$?
    trap - EXIT
    for mount in "$work/data" "$work/root"; do
        if mountpoint -q "$mount"; then
            sudo umount "$mount" || exit 1
        fi
    done
    if [[ -n "$loop" ]]; then
        sudo losetup --detach "$loop" || exit 1
    fi
    docker buildx rm "$builder" >/dev/null || status=1
    sudo rm -rf -- "$work"
    exit "$status"
}
docker buildx create --name "$builder" --driver docker-container
trap cleanup EXIT

for role in web observation-agent proxy database; do
    case "$role" in
        web) recipe=Dockerfile ;;
        observation-agent) recipe=Dockerfile.observation ;;
        proxy) recipe=Dockerfile.proxy ;;
        database) recipe=Dockerfile.appliance-database ;;
    esac
    exports=(--load)
    if [[ "$role" != database ]]; then
        exports+=(--output "type=oci,dest=$work/$role.oci")
    fi
    time docker buildx build --builder "$builder" --platform linux/amd64 --provenance=false --sbom=false \
        --file "$recipe" --tag "testbench-release-$role:$revision" --build-arg "APP_REVISION=$revision" "${exports[@]}" .
done
# Verify the production image's route table and deployment inputs without starting services.
docker run --rm --network none --entrypoint sh "testbench-release-web:$revision" -ec '
    test ! -e /workspace/tests
    test ! -e /workspace/.env
    export APP_ENV=production
    php artisan route:list --json
' | jq -e 'any(.[]; .uri == "bench") and all(.[]; .uri != "bench/replay")' >/dev/null
images=()
for role in web observation-agent proxy database; do
    images+=("testbench-release-$role:$revision")
done
docker image inspect "${images[@]}" | jq -e '
    all(.[].Config.Env[]; test("(?i)^[^=]*(password|secret|token|credential|app_key|db_url|setup_code)[^=]*=.+$") | not)
' >/dev/null

time BUILDX_BUILDER="$builder" python3 -B scripts/appliance/build-rootfs.py --output "$work/debian"
time sudo python3 -B scripts/appliance/build-mvp.py --rootfs "$work/debian/rootfs.tar" --output "$work/disk" \
    --web-image "testbench-release-web:$revision" --observation-image "testbench-release-observation-agent:$revision" \
    --proxy-image "testbench-release-proxy:$revision" --database-image "testbench-release-database:$revision"

# Install BIOS GRUB directly on the runner-owned image. The guest never runs.
loop=$(sudo losetup --find --show --partscan "$work/disk/testbench.raw")
sudo mount "${loop}p1" "$work/root"
sudo grub-install --target=i386-pc --boot-directory="$work/root/boot" "$loop"
sudo tee "$work/root/boot/grub/grub.cfg" >/dev/null <<'GRUB'
set timeout=1
menuentry 'ASIC Testbench' {
    search --no-floppy --label --set=root testbench-root
    linux /vmlinuz root=LABEL=testbench-root ro console=tty0 console=ttyS0,115200
    initrd /initrd.img
}
GRUB
sudo umount "$work/root"

# Inspect the finished filesystems read-only before converting the disk.
sudo e2fsck -fn "${loop}p1"
sudo e2fsck -fn "${loop}p2"
sudo mount -o ro,noload "${loop}p1" "$work/root"
sudo mount -o ro,noload "${loop}p2" "$work/data"
sudo python3 -B - "$work/root" "$work/data" <<'VERIFY'
from pathlib import Path
import stat
import sys


def inspect(base, relative, *, optional=False):
    path = base
    parts = Path(relative).parts
    for index, part in enumerate(parts):
        path /= part
        try:
            mode = path.lstat().st_mode
        except FileNotFoundError:
            if optional:
                return None
            raise
        if stat.S_ISLNK(mode) or (index < len(parts) - 1 and not stat.S_ISDIR(mode)):
            raise SystemExit(f'Invalid filesystem path: {relative}')
    return path


root, data = map(Path, sys.argv[1:])
if list(data.iterdir()) != [data / 'lost+found']:
    raise SystemExit('Data partition contains initialized state')
for base, relative in [(data, 'lost+found'), (root, 'var/lib/testbench'),
                       (root, 'etc/ssh'), (root, 'root/.ssh'), (root, 'etc/ssl/private')]:
    directory = inspect(base, relative, optional=relative not in ('lost+found', 'var/lib/testbench'))
    if directory is not None and (not directory.is_dir() or any(directory.iterdir())):
        raise SystemExit(f'Unexpected entries in {relative}')
if inspect(root, 'var/lib/systemd/random-seed', optional=True) is not None:
    raise SystemExit('Systemd random seed is initialized')
for relative in ('etc/machine-id', 'var/lib/dbus/machine-id'):
    identity = inspect(root, relative)
    if not identity.is_file() or identity.stat().st_size:
        raise SystemExit(f'Machine identity is initialized: {relative}')
for name in ('shadow', 'shadow-', 'gshadow', 'gshadow-'):
    path = inspect(root, 'etc/' + name, optional=name != 'shadow')
    if path is not None:
        rows = path.read_text().splitlines() if path.is_file() else []
        if not rows or any(row.split(':')[1] not in ('!', '!!', '*', '!*') for row in rows):
            raise SystemExit(f'Unexpected password field in {name}')
VERIFY
jq -e --arg revision "$revision" '.source_sha == $revision and .source_dirty == false and .sequence > 0' \
    "$work/root/opt/testbench/build.json" >/dev/null
jq -e '
    all(.services[].environment // {} | to_entries[];
        if (.key | test("(?i)password|secret|token|credential|app_key|db_url|setup_code"))
        then .value == "" or (.value | test("^\\$\\{[A-Z0-9_]+:(-|\\?[^}]+)\\}$"))
        else true end)
' "$work/root/opt/testbench/compose.json" >/dev/null
sudo umount "$work/data" "$work/root"
sudo losetup --detach "$loop"
loop=
echo 'Verified empty persistent storage, uninitialized machine identity, locked OS passwords and credential-free instance configuration.'

time sudo python3 -B scripts/appliance/build-mvp.py --package --release --output "$work/disk"
time python3 -B scripts/appliance/package-update.py --image "$work/web.oci" \
    --observation-image "$work/observation-agent.oci" --proxy-image "$work/proxy.oci" \
    --revision "$revision" --output "$output"
sudo mv "$work"/disk/*.ova "$work"/disk/*.ova.sha256 "$output/"
