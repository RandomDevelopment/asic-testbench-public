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
data_entries=$(sudo ls -A "$work/data")
test "$data_entries" = lost+found
for dir in "$work/data/lost+found" "$work/root/var/lib/testbench"; do
    sudo test -d "$dir"
    sudo test ! -L "$dir"
    entries=$(sudo ls -A "$dir")
    test -z "$entries"
done
for id in etc/machine-id var/lib/dbus/machine-id; do
    sudo test -f "$work/root/$id"
    sudo test ! -L "$work/root/$id"
    sudo test ! -s "$work/root/$id"
done
sudo test ! -e "$work/root/var/lib/systemd/random-seed"
sudo test ! -L "$work/root/var/lib/systemd/random-seed"
for path in etc/ssh root/.ssh etc/ssl/private; do
    sudo test ! -L "$work/root/$path"
    if sudo test -e "$work/root/$path"; then
        sudo test -d "$work/root/$path"
        entries=$(sudo find "$work/root/$path" -mindepth 1 ! -type d -print -quit)
        test -z "$entries"
    fi
done
for shadow in shadow shadow- gshadow gshadow-; do
    if sudo test -f "$work/root/etc/$shadow"; then
        sudo awk -F: '$2 !~ /^(!|!!|\*|!\*)$/ { exit 1 } END { if (!NR) exit 1 }' "$work/root/etc/$shadow"
    fi
done
sudo test -s "$work/root/etc/shadow"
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
