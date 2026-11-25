#!/bin/bash
set -Eeuo pipefail
cd /opt/testbench
umask 077
mkdir -p /var/lib/testbench/instance
instance=/var/lib/testbench/instance
if [[ ! -f "$instance/compose.json" ]]; then cp /opt/testbench/compose.json "$instance/compose.json"; fi
python3 - <<'PY'
import base64, json, re, secrets, pathlib
p=pathlib.Path('/var/lib/testbench/instance')
def replace(path, text):
    temporary=path.with_suffix(path.suffix+'.tmp')
    temporary.write_bytes(text.encode());temporary.chmod(0o600);temporary.replace(path)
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
    debug_mount='/run/testbench-debug:/run/testbench-debug:ro'
    if debug_mount not in web_volumes:
        web_volumes.append(debug_mount)
        changed=True
    if changed:
        replace(compose, json.dumps(document, indent=2)+'\n')
PY
# Bundled images are a development-release exception. Data stays on its own disk.
if [[ ! -f "$instance/images-loaded" ]]; then
  docker load -i /opt/testbench/initial-images.tar
  touch "$instance/images-loaded"
fi
if [[ ! -f "$instance/update-status.json" ]]; then
  printf '{"version":"%s","sequence":0,"state":"unconfigured","available_version":null,"error":"approved_signing_keys_and_feed_missing"}\n' "$(cat /opt/testbench/version)" > "$instance/update-status.json"
fi
mkdir -p "$instance/update-public"
cp "$instance/update-status.json" "$instance/update-public/status.json"
chmod 0755 "$instance/update-public"
chmod 0644 "$instance/update-public/status.json"
compose=(docker compose --env-file "$instance/instance.env" -f "$instance/compose.json")
"${compose[@]}" up -d --wait --wait-timeout 900 database web
"${compose[@]}" exec -T web php artisan config:clear
"${compose[@]}" exec -T web php artisan migrate --force
"${compose[@]}" exec -T web php artisan view:clear
"${compose[@]}" up -d --wait --wait-timeout 900
/usr/local/sbin/testbench-console
