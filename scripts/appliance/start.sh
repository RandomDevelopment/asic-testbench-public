#!/bin/bash
set -Eeuo pipefail
cd /opt/testbench
umask 077
mkdir -p /var/lib/testbench/instance
instance=/var/lib/testbench/instance
export PYTHONPATH="${TESTBENCH_RELEASE_DIR:-/usr/lib/testbench-release}"
if [[ ! -f "$instance/compose.json" ]]; then cp /opt/testbench/compose.json "$instance/compose.json"; fi
python3 -B - <<'PY'
import base64, json, os, re, secrets, pathlib
from contract import read_development_update_status
from printer_admission import patched_cups
p=pathlib.Path('/var/lib/testbench/instance')
host_root=pathlib.Path(os.environ.get('TESTBENCH_HOST_ROOT', '/'))
def host_bridge_supported():
    cups_conf = host_root / 'etc/cups/cupsd.conf'
    nft_conf = host_root / 'etc/nftables.conf'
    return (
        patched_cups(host_root)
        and (host_root / 'usr/sbin/cupsd').is_file()
        and (host_root / 'usr/sbin/lpadmin').is_file()
        and (host_root / 'usr/lib/testbench-release/cups-sync.py').is_file()
        and cups_conf.is_file()
        and '172.30.88.0/24' in cups_conf.read_text(errors='ignore')
        and nft_conf.is_file()
        and 'tcp dport 631 accept' in nft_conf.read_text(errors='ignore')
        and (host_root / 'etc/systemd/system/multi-user.target.wants/testbench-cups-sync.path').exists()
    )
bridge_supported = host_bridge_supported()
def replace(path, text, mode=0o600):
    temporary=path.with_suffix(path.suffix+'.tmp')
    temporary.write_bytes(text.encode());temporary.chmod(mode);temporary.replace(path)
environment=p/'instance.env'
if not environment.exists():
    values={'COMPOSE_PROJECT_NAME':'asic-testbench','APP_ENV':'production','APP_KEY':'base64:'+base64.b64encode(secrets.token_bytes(32)).decode(),'APP_URL':'http://asic-testbench','DB_DATABASE':'testbench','DB_USERNAME':'testbench','DB_PASSWORD':secrets.token_hex(24),'MARIADB_ROOT_PASSWORD':secrets.token_hex(24),'MINER_AGENT_TOKEN':secrets.token_hex(32),'TESTBENCH_APPLIANCE_MODE':'true','TESTBENCH_HTTP_PORT':'80','TESTBENCH_LIVE_ENABLED':'true','TESTBENCH_BENCH_ENABLED':'true','PRINT_LIVE_ENABLED':'false','PRINT_TOPOLOGY_REVIEWED':'false','PRINT_DENIED_NETWORKS':'','PRINT_DENIED_HOSTS':'','SESSION_SECURE_COOKIE':'false'}
    replace(environment, ''.join(k+'='+v+'\n' for k,v in values.items()))
else:
    text=environment.read_bytes().decode()
    if not re.search(r'(?m)^[\t ]*(?:export[\t ]+)?TESTBENCH_APPLIANCE_MODE[\t ]*=', text):
        replace(environment, text+('' if not text or text.endswith('\n') else '\n')+'TESTBENCH_APPLIANCE_MODE=true\n')
status = p / 'update-status.json'
status_exists = status.exists() or status.is_symlink()
existing_status = read_development_update_status(status) if status_exists else None
existing_state = existing_status['state'] if existing_status else ''
compose=p/'compose.json'
if compose.exists() and existing_state not in ('activating', 'rolling_back', 'backing_up', 'recovery_required'):
    document=json.loads(compose.read_bytes())
    changed=False
    role_env = {
        'TESTBENCH_APPLIANCE_MODE': '${TESTBENCH_APPLIANCE_MODE:-false}',
        'TESTBENCH_BENCH_ENABLED': '${TESTBENCH_BENCH_ENABLED:-false}',
        'PRINT_LIVE_ENABLED': '${PRINT_LIVE_ENABLED:-false}',
        'PRINT_TOPOLOGY_REVIEWED': '${PRINT_TOPOLOGY_REVIEWED:-false}',
        'PRINT_DENIED_NETWORKS': '${PRINT_DENIED_NETWORKS:-}',
        'PRINT_DENIED_HOSTS': '${PRINT_DENIED_HOSTS:-}',
        'PRINT_USERNAME': '${PRINT_USERNAME:-}',
        'PRINT_PASSWORD': '${PRINT_PASSWORD:-}',
        'PRINT_CREDENTIAL_URI': '${PRINT_CREDENTIAL_URI:-}',
    }
    for service in document['services'].values():
        if service.get('restart') not in (None, 'no'):
            service['restart']='no'
            changed=True
    for role in ['web', 'worker', 'scheduler']:
        application=document['services'][role].setdefault('environment', {})
        for key, value in role_env.items():
            if key not in application:
                application[key]=value
                changed=True
        if bridge_supported:
            role_networks = document['services'][role].get('networks')
            if isinstance(role_networks, dict):
                if 'printer-egress' not in role_networks:
                    role_networks['printer-egress'] = None
                    changed=True
            elif isinstance(role_networks, list):
                if 'printer-egress' not in role_networks:
                    role_networks.append('printer-egress')
                    changed=True
            else:
                document['services'][role]['networks'] = ['application', 'printer-egress']
                changed=True
        else:
            role_networks = document['services'][role].get('networks')
            if isinstance(role_networks, (list, dict)) and 'printer-egress' in role_networks:
                if isinstance(role_networks, list):
                    role_networks.remove('printer-egress')
                else:
                    del role_networks['printer-egress']
                changed=True
    networks = document.setdefault('networks', {})
    if bridge_supported and 'printer-egress' not in networks:
        networks['printer-egress'] = {
            'driver': 'bridge',
            'internal': True,
            'ipam': {'config': [{'subnet': '172.30.88.0/24', 'gateway': '172.30.88.1'}]},
        }
        changed=True
    web_volumes=document['services']['web'].setdefault('volumes', [])
    bridge_mount = f'{p}/printer-bridge:/run/testbench-printer:rw'
    if not bridge_supported and bridge_mount in web_volumes:
        web_volumes.remove(bridge_mount)
        changed=True
    mounts = [
        '/run/testbench-debug:/run/testbench-debug:ro',
        '/run/testbench-network:/run/testbench-network:ro',
        f'{p}/update-public:/run/testbench-update:ro',
        f'{p}/update-preferences:/run/testbench-update-preferences:rw',
        f'{p}/bench-config:/run/testbench-bench:rw',
    ]
    if bridge_supported:
        mounts.append(bridge_mount)
    for mount in mounts:
        if mount not in web_volumes:
            web_volumes.append(mount)
            changed=True
    if 'observation-agent' in document['services']:
        agent_service = document['services']['observation-agent']
        agent_env = agent_service.setdefault('environment', {})
        for key in ('BITMAIN_BENCH_USERNAME', 'BITMAIN_BENCH_PASSWORD', 'ASIC_RS_AUTH_JSON'):
            if key not in agent_env:
                agent_env[key] = f'${{{key}:-}}'
                changed = True
        agent_volumes = agent_service.setdefault('volumes', [])
        agent_mount = f'{p}/bench-config:/run/testbench-bench:ro'
        if agent_mount not in agent_volumes:
            agent_volumes.append(agent_mount)
            changed=True
    if changed:
        replace(compose, json.dumps(document, indent=2)+'\n')
bench_dir = p / 'bench-config'
bench_dir.mkdir(exist_ok=True)
os.chown(bench_dir, -1, 65534)
bench_dir.chmod(0o750)
bench_file = bench_dir / 'config.json'
if not bench_file.exists():
    replace(bench_file, '{}\n', mode=0o660)
os.chown(bench_file, -1, 65534)
bench_file.chmod(0o660)
if bridge_supported:
    printer_dir = p / 'printer-bridge'
    printer_dir.mkdir(exist_ok=True)
    os.chown(printer_dir, -1, 65534)
    printer_dir.chmod(0o755)
    queue_file = printer_dir / 'queue.json'
    if not queue_file.exists():
        replace(queue_file, '{}\n', mode=0o660)
    os.chown(queue_file, -1, 65534)
    queue_file.chmod(0o660)
    printer_status = printer_dir / 'status.json'
    if not printer_status.exists():
        replace(printer_status, json.dumps({'state': 'unconfigured', 'queue': None, 'target_uri': None, 'error': None}) + '\n', mode=0o644)
    printer_status.chmod(0o644)
preferences = p / 'update-preferences'
preferences.mkdir(exist_ok=True)
preferences.chmod(0o755)
policy = preferences / 'preferences.json'
if not policy.exists():
    replace(policy, '{"automatic":false}\n')
os.chown(policy, -1, 65534)
policy.chmod(0o660)
if not status_exists:
    build = json.loads(pathlib.Path('build.json').read_bytes()) if pathlib.Path('build.json').is_file() else {}
    initial = {'version': build.get('version', '0.1.0-dev.1'), 'sequence': build.get('sequence', 0), 'state': 'disabled'}
    if initial['sequence']:
        initial['source_sha'] = build['source_sha']
    replace(status, json.dumps(initial))
else:
    initial = existing_status
public = p / 'update-public'
public.mkdir(exist_ok=True)
public.chmod(0o755)
snapshot = public / 'status.json'
keys = ('version', 'source_sha', 'available_version', 'available_revision', 'state', 'error', 'checked_at', 'post_update_pending')
visible = {key: initial[key] for key in keys if key in initial}
if initial['state'] in ('release_pending', 'recovery_required'):
    visible.pop('post_update_pending', None)
replace(snapshot, json.dumps(visible), mode=0o644)
PY
update_state() {
  python3 -B - "$instance/update-status.json" <<'PYSTATE'
import pathlib, sys
from contract import read_development_update_status

print(read_development_update_status(pathlib.Path(sys.argv[1]))['state'])
PYSTATE
}
stop_app_services() {
  local roles=()
  while IFS= read -r role; do
    [[ -n "$role" ]] && roles+=("$role")
  done < <(python3 - "$instance/compose.json" <<'PYROLES'
import json, pathlib, sys
path = pathlib.Path(sys.argv[1])
if path.is_file():
    for name in json.loads(path.read_bytes()).get('services', {}):
        if name != 'database':
            print(name)
PYROLES
)
  if (( ${#roles[@]} )); then
    "${compose[@]}" stop "${roles[@]}"
  fi
}
compose=(docker compose --env-file "$instance/instance.env" -f "$instance/compose.json")
state="$(update_state)"
if [[ "$state" == 'activating' || "$state" == 'rolling_back' || "$state" == 'backing_up' || "$state" == 'recovery_required' ]]; then
  stop_app_services
fi
if [[ "$state" != recovery_required && -d "$instance/printer-bridge" ]]; then
  python3 -B "${TESTBENCH_HOST_ROOT:-}/usr/lib/testbench-release/cups-sync.py" --boot \
    --config "$instance/printer-bridge/queue.json" --status "$instance/printer-bridge/status.json" --env-file "$instance/instance.env"
fi
if [[ "$state" == 'activating' || "$state" == 'rolling_back' ]]; then
  if [[ ! -f /usr/lib/testbench-release/update.py ]]; then
    echo 'Appliance update helper is missing during interrupted update; refusing startup.' >&2
    /usr/local/sbin/testbench-console --force-tty
    exit 1
  fi
  "${compose[@]}" up -d --wait --wait-timeout 900 database
  python3 -B /usr/lib/testbench-release/update.py --instance "$instance" --recover-only
elif [[ "$state" == 'backing_up' ]]; then
  if [[ ! -f /usr/lib/testbench-release/update.py ]]; then
    echo 'Appliance update helper is missing during interrupted backup; refusing startup.' >&2
    /usr/local/sbin/testbench-console --force-tty
    exit 1
  fi
  python3 -B /usr/lib/testbench-release/update.py --instance "$instance" --recover-only
fi
state="$(update_state)"
if [[ "$state" == 'recovery_required' ]]; then
  stop_app_services
  echo 'Appliance update requires inspection before starting application services.' >&2
  /usr/local/sbin/testbench-console --force-tty
  exit 1
elif [[ "$state" == 'activating' || "$state" == 'rolling_back' || "$state" == 'backing_up' ]]; then
  stop_app_services
  echo 'Appliance update recovery did not resolve; refusing startup.' >&2
  /usr/local/sbin/testbench-console --force-tty
  exit 1
fi
# Bundled images are a development-release exception. Data stays on its own disk.
if [[ ! -f "$instance/images-loaded" ]]; then
  docker load -i /opt/testbench/initial-images.tar
  touch "$instance/images-loaded"
fi
"${compose[@]}" up -d --wait --wait-timeout 900 database web
"${compose[@]}" exec -T web php artisan config:clear
"${compose[@]}" exec -T web php artisan migrate --force
"${compose[@]}" exec -T web php artisan view:clear
"${compose[@]}" up -d --wait --wait-timeout 900
if [[ "$(update_state)" == 'release_pending' ]]; then
  if [[ ! -f /usr/lib/testbench-release/update.py ]] || ! python3 -B /usr/lib/testbench-release/update.py --instance "$instance" --recover-only || [[ "$(update_state)" == 'recovery_required' ]]; then
    stop_app_services
    /usr/local/sbin/testbench-console --force-tty
    exit 1
  fi
fi
/usr/local/sbin/testbench-console --force-tty
