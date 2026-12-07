"""Publish a bounded, redacted appliance log snapshot locally."""
import fcntl
import io
import json
import os
from pathlib import Path
import re
import signal
import stat
import subprocess
import tarfile
import time
from urllib.parse import quote, quote_plus

MIB = 1024 * 1024
ARCHIVE = 'testbench-debug-logs.tar.gz'
SERVICES = ('web', 'worker', 'scheduler', 'database', 'proxy', 'observation-agent')
UNITS = ('testbench*', 'testbench.service', 'testbench-console.service', 'testbench-update.service', 'docker.service')
PUBLIC_ENV = {'APP_ENV', 'APP_REVISION', 'DB_CONNECTION', 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME',
              'MARIADB_DATABASE', 'MARIADB_USER'}
STATUS_FIELDS = ('version', 'sequence', 'state', 'available_version', 'error', 'checked_at', 'automatic',
                 'channel', 'completion_state', 'candidate_manifest', 'failed_manifest', 'backup',
                 'source_sha', 'available_revision', 'post_update_pending')
REDACTED = '[redacted]'
PRIVATE_KEY = re.compile(r'-----BEGIN [^\r\n-]*PRIVATE KEY-----.*?(?:-----END [^\r\n-]*PRIVATE KEY-----|$)', re.DOTALL)
# ponytail: Drop recognizable credential lines. Add a source-specific parser if logs need multiline redaction.
CREDENTIAL_LINE = re.compile(
    r'\b[A-Z][A-Z0-9_]*\s*=[^=]'
    r'''|\b[A-Z][A-Z0-9]*_[A-Z0-9_]+['"]?\s*(?:=>|:)'''
    r'|(?i:\b[\w-]*(?:pass(?:word|wd|phrase)?|token|secret|api[-_ ]?key|private[-_ ]?key|setup[-_ ]?code'
    r'|authorization|cookie|credential|environment|client[-_ ]?key|session[-_ ]?id|username|db_url|dsn)[\w-]*'
    r'''['"]?\s*(?:=>|[:=])|--(?:password|token|secret|api-key)\s+|\b(?:basic|bearer)\s+[A-Za-z0-9._/+~-]{8,})'''
    r'''|(?i:\b(?:key|auth|sig|signature|session|pwd)['"]?\s*(?:=>|[:=]))'''
    r'|\b[a-zA-Z][a-zA-Z0-9+.-]*://[^\s/@"<>]+@'
    r'|\b(?:gh[pousr]_|github_pat_|xox[baprs]-|sk-(?:proj-|live-|test-)?)[A-Za-z0-9_-]{12,}'
    r'|\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+'
    r'|\$2[aby]\$\d{2}\$'
    r'|(?:^|\s)#\d+\s+.*\('
    r'|(?:^|\s)[A-Za-z0-9+/]{48,}={0,2}\s*$'
)
TERMINAL_CONTROL = re.compile(r'\x1b\[[0-?]*[ -/]*[@-~]|[\x00-\x08\x0b-\x0c\x0e-\x1f\x7f]')


def capture(command, limit, *, include_stderr=False):
    """Read one extra byte to detect truncation without buffering the whole source."""
    with subprocess.Popen(
        ['timeout', '--kill-after=1s', '10s', *command],
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT if include_stderr else subprocess.DEVNULL,
        start_new_session=True,
    ) as process:
        data = process.stdout.read(limit + 1)
        if len(data) > limit:
            try:
                os.killpg(process.pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
            return data, 'truncated'
        if process.wait() != 0:
            return b'', 'unavailable'
        return data, 'collected'


def is_substring_secret(value):
    return isinstance(value, str) and len(value) >= 5 and value.lower() not in {'root', 'admin'}


def secret_variants(values):
    variants = {
        encoded
        for value in values
        if value
        for encoded in (
            value, quote(value, safe=''), quote_plus(value, safe=''),
            json.dumps(value)[1:-1], json.dumps(value)[1:-1].replace('/', r'\/'),
        )
        if encoded
    }
    return sorted(variants, key=lambda value: (-len(value), value))


def parse_json_object(raw):
    if not isinstance(raw, str) or not raw.strip().startswith('{'):
        return None
    try:
        parsed = json.loads(raw)
    except ValueError:
        return None
    return parsed if isinstance(parsed, dict) else None


def secret_values(compose_config, trust, instance=None):
    values = {value for service in compose_config['services'].values()
              for key, value in service.get('environment', {}).items()
              if key not in PUBLIC_ENV and isinstance(value, str) and len(value) >= 8}
    for service in compose_config['services'].values():
        env = service.get('environment', {})
        for env_key in ('VNISH_BENCH_PASSWORD', 'BITMAIN_BENCH_PASSWORD'):
            secret_value = env.get(env_key)
            if isinstance(secret_value, str) and secret_value != '':
                values.add(secret_value)
        if parsed_auth := parse_json_object(env.get('ASIC_RS_AUTH_JSON')):
            for entry in parsed_auth.values():
                if isinstance(entry, dict):
                    for field in ('password', 'token'):
                        secret_value = entry.get(field)
                        if isinstance(secret_value, str) and secret_value != '':
                            values.add(secret_value)
        if parsed_pools := parse_json_object(env.get('VNISH_POOL_SECRETS')):
            for secret_value in parsed_pools.values():
                if isinstance(secret_value, str) and secret_value != '':
                    values.add(secret_value)
    legacy = trust / 'github-read-token'
    if legacy.exists() or legacy.is_symlink():
        # Redact historical journal entries from guests that installed the retired private feed.
        with os.fdopen(os.open(legacy, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as source:
            metadata = os.fstat(source.fileno())
            if not stat.S_ISREG(metadata.st_mode) or metadata.st_uid != os.geteuid() or metadata.st_mode & 0o077 or metadata.st_size > 4096:
                raise ValueError('Invalid legacy credential file')
            token = source.read(4097).decode('ascii').strip()
            if token:
                values.add(token)
    if instance is not None:
        bench_config = instance / 'bench-config' / 'config.json'
        if bench_config.exists() or bench_config.is_symlink():
            with os.fdopen(os.open(bench_config, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as source:
                fcntl.flock(source, fcntl.LOCK_SH)
                metadata = os.fstat(source.fileno())
                if not stat.S_ISREG(metadata.st_mode) or metadata.st_size > 16384:
                    raise ValueError('Invalid bench configuration file')
                raw = source.read(16385)
                if len(raw) > 16384:
                    raise ValueError('Invalid bench configuration file')
                parsed = json.loads(raw)
                if not isinstance(parsed, dict):
                    raise ValueError('Invalid bench configuration file')
                for key in ('password', 'stock_password'):
                    secret_value = parsed.get(key)
                    if isinstance(secret_value, str) and secret_value != '':
                        values.add(secret_value)
                firmware_auth = parsed.get('firmware_auth')
                if isinstance(firmware_auth, dict):
                    for entry in firmware_auth.values():
                        if isinstance(entry, dict):
                            for key in ('password', 'token'):
                                secret_value = entry.get(key)
                                if isinstance(secret_value, str) and secret_value != '':
                                    values.add(secret_value)
                pool_secrets = parsed.get('pool_secrets')
                if isinstance(pool_secrets, dict):
                    for secret in pool_secrets.values():
                        if isinstance(secret, str) and secret != '':
                            values.add(secret)
    values.update(
        stripped
        for value in tuple(values)
        if value.startswith('base64:') and (stripped := value.removeprefix('base64:'))
    )
    substring_values = {value for value in values if is_substring_secret(value)}
    line_values = {value for value in values if value and not is_substring_secret(value)}
    return (secret_variants(substring_values), secret_variants(line_values))


def redact(text, secrets):
    substring_secrets, line_secrets = secrets
    text = TERMINAL_CONTROL.sub('', text)
    text = PRIVATE_KEY.sub(REDACTED, text)
    for secret in substring_secrets:
        text = text.replace(secret, REDACTED)
    multiline = [secret for secret in line_secrets if '\n' in secret or '\r' in secret]
    single_line = [secret for secret in line_secrets if '\n' not in secret and '\r' not in secret]
    for secret in multiline:
        text = text.replace(secret, REDACTED)
    return '\n'.join(
        REDACTED if len(line) > 16384 or CREDENTIAL_LINE.search(line) or any(secret in line for secret in single_line) else line
        for line in text.split('\n')
    )


def read_json(path):
    with path.open('rb') as source:
        data = source.read(64 * 1024 + 1)
    if len(data) > 64 * 1024:
        raise ValueError('Metadata exceeds size limit')
    return json.loads(data)


def collect(instance, build, destination, trust):
    started = time.monotonic()
    compose = ['docker', 'compose', '-p', 'asic-testbench', '--env-file', str(instance / 'instance.env'),
               '-f', str(instance / 'compose.json')]
    config, state = capture([*compose, 'config', '--format', 'json'], 256 * 1024)
    if state != 'collected':
        raise ValueError('Could not resolve environment for redaction')
    config = json.loads(config)
    secrets = secret_values(config, trust, instance)
    version = read_json(build)
    version['configured_images'] = {role: service['image'] for role, service in config['services'].items()
                                    if role in SERVICES and re.fullmatch(r'sha256:[0-9a-f]{64}', service.get('image', ''))}
    try:
        status = read_json(instance / 'update-status.json')
        if not isinstance(status, dict):
            raise ValueError('Invalid update status')
        status = {key: redact(value, secrets) if isinstance(value, str) else value
                  for key, value in status.items()
                  if key in STATUS_FIELDS and (value is None or type(value) in (str, bool, int))}
    except (OSError, ValueError):
        status = {'state': 'unavailable'}

    boot_list, boot_state = capture(['journalctl', '--list-boots', '--no-legend', '--no-pager'], 64 * 1024)
    previous = re.findall(rb'^\s*-\d+[ \t]+([0-9a-f]{32})\b', boot_list, re.MULTILINE)
    journal = ['journalctl', '--no-pager', '--reverse', '--utc', '--output=short-iso-precise']
    entries = {}
    pending = destination.with_suffix('.tmp')
    try:
        with pending.open('wb') as staging, tarfile.open(fileobj=staging, mode='w:gz', compresslevel=3) as archive:
            def add(name, content, state='collected'):
                data = content.encode('utf-8')
                member = tarfile.TarInfo(name)
                member.size = len(data)
                archive.addfile(member, io.BytesIO(data))
                entries[name] = state

            def log(name, command, limit, *, tail=False, include_stderr=False):
                data, state = capture(command, limit, include_stderr=include_stderr)
                if state == 'truncated':
                    data = data.partition(b'\n')[2] if tail else data[:limit].rpartition(b'\n')[0]
                add(name, redact(data.decode('utf-8', errors='replace'), secrets), state)

            log('journal/current-boot.log', [*journal, '--boot=0'], 4 * MIB)
            if previous:
                log('journal/previous-boots.log', [*journal, *('_BOOT_ID=' + boot.decode() for boot in previous)], 4 * MIB)
            else:
                add('journal/previous-boots.log', '', 'no previous boots' if boot_state == 'collected' else 'unavailable')
            log('journal/units.log', [*journal, *(f'--unit={unit}' for unit in UNITS)], 2 * MIB)
            for service in SERVICES:
                # A full discovery scan emits up to 4,096 request and response records.
                lines, size = (5000, 2 * MIB) if service == 'observation-agent' else (2000, MIB)
                log(f'compose/{service}.log', [*compose, 'logs', '--no-color', '--timestamps', f'--tail={lines}', service],
                    size, include_stderr=True)
            log('laravel.log', [*compose, 'exec', '-T', '--user', '65534:65534', 'web',
                               'tail', '-c', str(MIB + 1), '/workspace/storage/logs/laravel.log'], MIB, tail=True)
            add('update-status.json', json.dumps(status, indent=2) + '\n', 'unavailable' if status.get('state') == 'unavailable' else 'collected')
            add('version.json', json.dumps(version, indent=2) + '\n')
            add('manifest.json', json.dumps({
                'collected_at': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()),
                'duration_seconds': round(time.monotonic() - started, 3),
                'sources': entries,
            }, indent=2) + '\n')
        pending.chmod(0o644)
        pending.replace(destination)
    finally:
        pending.unlink(missing_ok=True)


if __name__ == '__main__':
    try:
        collect(Path('/var/lib/testbench/instance'), Path('/opt/testbench/build.json'),
                Path('/run/testbench-debug') / ARCHIVE, Path('/etc/testbench-release'))
    except (OSError, ValueError, KeyError, TypeError):
        raise SystemExit('Could not publish a redacted debug log archive')
