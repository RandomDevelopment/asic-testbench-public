#!/bin/bash
set -Eeuo pipefail
cd /opt/testbench
umask 077
mkdir -p /var/lib/testbench/instance
instance=/var/lib/testbench/instance
if [[ ! -f "$instance/compose.json" ]]; then cp /opt/testbench/compose.json "$instance/compose.json"; fi
python3 - <<'PY'
import base64, json, os, re, secrets, pathlib
p=pathlib.Path('/var/lib/testbench/instance')
def replace(path, text, mode=0o600):
    temporary=path.with_suffix(path.suffix+'.tmp')
    temporary.write_bytes(text.encode());temporary.chmod(mode);temporary.replace(path)
environment=p/'instance.env'
if not environment.exists():
    values={'COMPOSE_PROJECT_NAME':'asic-testbench','APP_ENV':'production','APP_KEY':'base64:'+base64.b64encode(secrets.token_bytes(32)).decode(),'APP_URL':'http://asic-testbench','DB_DATABASE':'testbench','DB_USERNAME':'testbench','DB_PASSWORD':secrets.token_hex(24),'MARIADB_ROOT_PASSWORD':secrets.token_hex(24),'MINER_AGENT_TOKEN':secrets.token_hex(32),'TESTBENCH_APPLIANCE_MODE':'true','TESTBENCH_HTTP_PORT':'80','TESTBENCH_LIVE_ENABLED':'true','SESSION_SECURE_COOKIE':'false'}
    replace(environment, ''.join(k+'='+v+'\n' for k,v in values.items()))
else:
    text=environment.read_bytes().decode()
    if not re.search(r'(?m)^[\t ]*(?:export[\t ]+)?TESTBENCH_APPLIANCE_MODE[\t ]*=', text):
        replace(environment, text+('' if not text or text.endswith('\n') else '\n')+'TESTBENCH_APPLIANCE_MODE=true\n')
compose=p/'compose.json'
if compose.exists():
    document=json.loads(compose.read_bytes())
    changed=False
    for role in ['web', 'worker', 'scheduler']:
        application=document['services'][role].setdefault('environment', {})
        if 'TESTBENCH_APPLIANCE_MODE' not in application:
            application['TESTBENCH_APPLIANCE_MODE']='${TESTBENCH_APPLIANCE_MODE:-false}'
            changed=True
    web_volumes=document['services']['web'].setdefault('volumes', [])
    mounts = [
        '/run/testbench-debug:/run/testbench-debug:ro',
        f'{p}/update-public:/run/testbench-update:ro',
        f'{p}/update-preferences:/run/testbench-update-preferences:rw',
    ]
    for mount in mounts:
        if mount not in web_volumes:
            web_volumes.append(mount)
            changed=True
    if changed:
        replace(compose, json.dumps(document, indent=2)+'\n')
preferences = p / 'update-preferences'
preferences.mkdir(exist_ok=True)
preferences.chmod(0o755)
policy = preferences / 'preferences.json'
if not policy.exists():
    replace(policy, '{"automatic":false}\n')
os.chown(policy, -1, 65534)
policy.chmod(0o660)
status = p / 'update-status.json'
if not status.exists():
    build = json.loads(pathlib.Path('build.json').read_bytes()) if pathlib.Path('build.json').is_file() else {}
    initial = {'version': build.get('version', '0.1.0-dev.1'), 'sequence': build.get('sequence', 0), 'state': 'disabled'}
    if initial['sequence']:
        initial['source_sha'] = build['source_sha']
    replace(status, json.dumps(initial))
public = p / 'update-public'
public.mkdir(exist_ok=True)
public.chmod(0o755)
snapshot = public / 'status.json'
initial = json.loads(status.read_bytes())
keys = ('version', 'source_sha', 'available_version', 'available_revision', 'state', 'error', 'checked_at', 'post_update_pending')
visible = {key: initial[key] for key in keys if key in initial}
if initial['state'] in ('release_pending', 'recovery_required'):
    visible.pop('post_update_pending', None)
replace(snapshot, json.dumps(visible), mode=0o644)
PY
# Bundled images are a development-release exception. Data stays on its own disk.
if [[ ! -f "$instance/images-loaded" ]]; then
  docker load -i /opt/testbench/initial-images.tar
  touch "$instance/images-loaded"
fi
compose=(docker compose --env-file "$instance/instance.env" -f "$instance/compose.json")
"${compose[@]}" up -d --wait --wait-timeout 900 database web
"${compose[@]}" exec -T web php artisan config:clear
"${compose[@]}" exec -T web php artisan migrate --force
"${compose[@]}" exec -T web php artisan view:clear
"${compose[@]}" up -d --wait --wait-timeout 900
/usr/local/sbin/testbench-console
