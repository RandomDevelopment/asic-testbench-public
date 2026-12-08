#!/usr/bin/env python3
"""Synchronize the appliance local CUPS IPP-Everywhere queues from queue.json."""
import argparse
import fcntl
import ipaddress
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import tempfile
import time

from printer_admission import patched_cups

DEFAULT_ENV_PATH = Path('/var/lib/testbench/instance/instance.env')
MAX_QUEUES = 16
MAX_MANAGED_BYTES = 16384
QUEUE_PATTERN = re.compile(r'^[A-Za-z0-9_-]{1,64}$')
URI_PATTERN = re.compile(r'^(ipp|ipps)://([0-9]{1,3}(?:\.[0-9]{1,3}){3}):([1-9][0-9]{0,4})(/[A-Za-z0-9._~/-]{0,511})?$')
GRANTS = Path('/run/testbench-print/destinations')


class BridgeError(ValueError):
    pass


def require(condition, code='invalid_bridge_configuration'):
    if not condition:
        raise BridgeError(code)


def encode_json(payload):
    return (json.dumps(payload, sort_keys=True, separators=(',', ':')) + '\n').encode('utf-8')


def write_json_atomic(path, payload, mode=0o644):
    raw = encode_json(payload)
    temporary = path.with_suffix('.tmp')
    descriptor = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, mode)
    try:
        with os.fdopen(descriptor, 'wb') as stream:
            os.chmod(temporary, mode)
            stream.write(raw)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
        parent = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(parent)
        finally:
            os.close(parent)
    except Exception:
        temporary.unlink(missing_ok=True)
        raise


def write_status(path, payload):
    write_json_atomic(path, payload, mode=0o644)


def save_managed(path, bound_targets, active_queues):
    payload = {'bound_targets': bound_targets, 'active_queues': active_queues}
    require(len(encode_json(payload)) <= MAX_MANAGED_BYTES, 'managed_queue_limit_reached')
    write_json_atomic(path, payload, mode=0o600)


def parse_env(path):
    try:
        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except OSError as error:
        raise BridgeError('invalid_printing_policy') from error
    with os.fdopen(descriptor, 'rb') as stream:
        metadata = os.fstat(stream.fileno())
        require(stat.S_ISREG(metadata.st_mode) and metadata.st_size <= 65536, 'invalid_printing_policy')
        raw = stream.read(65537)
    require(len(raw) <= 65536, 'invalid_printing_policy')
    try:
        lines = raw.decode('utf-8').splitlines()
    except UnicodeError as error:
        raise BridgeError('invalid_printing_policy') from error
    values = {}
    for line in lines:
        stripped = line.strip()
        if not stripped or stripped.startswith('#') or '=' not in stripped:
            continue
        key, value = stripped.split('=', 1)
        key = key.strip()
        if key.startswith('export '):
            key = key[7:].strip()
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in ('"', "'"):
            value = value[1:-1]
        values[key] = value
    return values


def load_printing_policy(env_path):
    env = parse_env(env_path)
    require(env.get('PRINT_LIVE_ENABLED') == 'true' and env.get('PRINT_TOPOLOGY_REVIEWED') == 'true', 'printing_disabled')
    raw_networks = [item.strip() for item in env.get('PRINT_DENIED_NETWORKS', '').split(',') if item.strip()]
    require(len(raw_networks) >= 1 and len(raw_networks) <= 64, 'invalid_printing_policy')
    try:
        denied_networks = [str(ipaddress.ip_network(item, strict=True)) for item in raw_networks]
    except ValueError:
        raise BridgeError('invalid_printing_policy') from None
    denied_hosts = [item.strip().lower() for item in env.get('PRINT_DENIED_HOSTS', '').split(',') if item.strip()]
    return denied_networks, denied_hosts


def unique_object(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result)
        result[key] = value
    return result


def read_config(path):
    descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(descriptor, 'rb') as stream:
        fcntl.flock(stream, fcntl.LOCK_SH)
        metadata = os.fstat(stream.fileno())
        require(stat.S_ISREG(metadata.st_mode) and metadata.st_size <= 4096)
        raw = stream.read(4097)
    require(len(raw) <= 4096)
    try:
        data = json.loads(raw, object_pairs_hook=unique_object)
    except ValueError as error:
        raise BridgeError('invalid_bridge_configuration') from error
    require(isinstance(data, dict))
    return data


def read_managed(path):
    if not path.exists() and not path.is_symlink():
        return {'bound_targets': {}, 'active_queues': {}}
    try:
        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except OSError as error:
        raise BridgeError('invalid_managed_state') from error
    with os.fdopen(descriptor, 'rb') as stream:
        metadata = os.fstat(stream.fileno())
        require(stat.S_ISREG(metadata.st_mode) and metadata.st_size <= MAX_MANAGED_BYTES, 'invalid_managed_state')
        raw = stream.read(MAX_MANAGED_BYTES + 1)
    require(len(raw) <= MAX_MANAGED_BYTES, 'invalid_managed_state')
    try:
        data = json.loads(raw)
    except ValueError as error:
        raise BridgeError('invalid_managed_state') from error
    require(isinstance(data, dict) and set(data) == {'bound_targets', 'active_queues'}, 'invalid_managed_state')
    bound = data['bound_targets']
    active = data['active_queues']
    require(isinstance(bound, dict), 'invalid_managed_state')
    normalized_bound = {}
    for queue, target_uri in bound.items():
        require(isinstance(queue, str) and QUEUE_PATTERN.fullmatch(queue) is not None, 'invalid_managed_state')
        require(isinstance(target_uri, str) and len(target_uri) <= 1024, 'invalid_managed_state')
        lower_key = queue.lower()
        require(lower_key not in normalized_bound or normalized_bound[lower_key] == target_uri, 'invalid_managed_state')
        normalized_bound[lower_key] = target_uri

    normalized_active = {}
    if isinstance(active, list):
        for queue in active:
            require(isinstance(queue, str) and QUEUE_PATTERN.fullmatch(queue) is not None, 'invalid_managed_state')
            normalized_active[queue.lower()] = queue
    elif isinstance(active, dict):
        for lower_key, queue in active.items():
            require(isinstance(lower_key, str) and isinstance(queue, str) and QUEUE_PATTERN.fullmatch(queue) is not None, 'invalid_managed_state')
            require(lower_key == queue.lower(), 'invalid_managed_state')
            normalized_active[lower_key] = queue
    else:
        raise BridgeError('invalid_managed_state')

    return {'bound_targets': normalized_bound, 'active_queues': normalized_active}


def eligible_entry(queue, target_uri):
    if not isinstance(queue, str) or QUEUE_PATTERN.fullmatch(queue) is None:
        return False
    if not isinstance(target_uri, str) or len(target_uri) > 1024:
        return False
    match = URI_PATTERN.fullmatch(target_uri)
    return match is not None and match[4] is not None


def publish_grants(rows):
    GRANTS.parent.mkdir(mode=0o755, exist_ok=True)
    with tempfile.NamedTemporaryFile(dir=GRANTS.parent, prefix='.destinations-', delete=False) as stream:
        temporary = Path(stream.name)
        try:
            stream.write(rows)
            stream.flush()
            os.fchmod(stream.fileno(), 0o644)
            os.replace(temporary, GRANTS)
        finally:
            temporary.unlink(missing_ok=True)


def admit_queues(queues, denied_networks, denied_hosts):
    requested = {queue: uri for queue, uri in queues.items() if eligible_entry(queue, uri)}
    data = {'purpose': 'printing', 'queues': requested, 'denied_networks': denied_networks, 'denied_hosts': denied_hosts}
    try:
        rows = subprocess.check_output(
            ['/usr/bin/php', str(Path(__file__).with_name('destination-admission.php'))],
            input=encode_json(data), timeout=5, stderr=subprocess.DEVNULL,
        )
        grants = dict(line.split(' ', 3)[2:] for line in rows.decode('ascii').splitlines())
        require(len(rows) <= 16384 and grants.items() <= requested.items(), 'invalid_printing_policy')
        return grants, rows
    except (OSError, ValueError, IndexError, subprocess.SubprocessError):
        raise BridgeError('invalid_printing_policy') from None


def validate_entry(queue, target_uri, grants):
    require(eligible_entry(queue, target_uri), 'invalid_target_uri')
    require(grants.get(queue) == target_uri, 'denied_target_network')


def run_command(args):
    subprocess.run(args, check=True, timeout=30, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)


def queue_absent(queue):
    try:
        result = subprocess.run(
            ['lpstat', '-h', '/run/cups/cups.sock', '-p'], timeout=30, capture_output=True,
            env={**os.environ, 'LC_ALL': 'C'},
        )
    except (OSError, subprocess.SubprocessError):
        return False
    if result.returncode == 1 and result.stderr.strip() == b'lpstat: No destinations added.':
        return True
    if result.returncode:
        return False
    names = re.findall(rb'^printer ([^ \n]+) ', result.stdout, re.MULTILINE)
    return bool(names) and queue.lower().encode('ascii') not in [name.lower() for name in names]


def revoke_queue(queue):
    if not isinstance(queue, str) or QUEUE_PATTERN.fullmatch(queue) is None:
        return True
    for command in ('cupsreject', 'cupsdisable'):
        try:
            run_command([command, queue])
        except (OSError, subprocess.SubprocessError):
            continue
    try:
        run_command(['lpadmin', '-x', queue])
        return True
    except (OSError, subprocess.SubprocessError):
        return queue_absent(queue)


def revoke_queues(lower_keys, active_queues):
    ok = True
    for lower_key in sorted(lower_keys):
        if lower_key not in active_queues:
            continue
        if revoke_queue(active_queues[lower_key]):
            del active_queues[lower_key]
        else:
            ok = False
    return ok


def hold_saved_printers(path):
    # CUPS can schedule saved jobs as soon as it loads printers.conf.
    try:
        descriptor = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except FileNotFoundError:
        return
    with os.fdopen(descriptor, 'rb') as source:
        metadata = os.fstat(source.fileno())
        require(stat.S_ISREG(metadata.st_mode) and metadata.st_size <= 1024 * 1024, 'invalid_cups_printers')
        raw = source.read(1024 * 1024 + 1)
    require(len(raw) <= 1024 * 1024, 'invalid_cups_printers')
    header = rb'(?im)^<(?:Default)?Printer[ \t]+[^>\r\n]+>[ \t]*\r?$'
    section = rb'(?ims)^<((?:Default)?Printer)[ \t]+[^>\r\n]+>[ \t]*\r?\n.*?^</\1>[ \t]*\r?$'

    def stop_printer(match):
        held, count = re.subn(rb'(?im)^([ \t]*State[ \t]+)(Idle|Stopped)([ \t]*\r?)$',
                              rb'\g<1>Stopped\3', match[0])
        require(count == 1, 'invalid_cups_printers')
        return held

    held, count = re.subn(section, stop_printer, raw)
    require(count == len(re.findall(header, raw)), 'invalid_cups_printers')
    if held == raw:
        return
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.testbench-printers-', delete=False) as stream:
        temporary = Path(stream.name)
        try:
            os.fchown(stream.fileno(), metadata.st_uid, metadata.st_gid)
            os.fchmod(stream.fileno(), stat.S_IMODE(metadata.st_mode))
            stream.write(held)
            stream.flush()
            os.fsync(stream.fileno())
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)


def sync(config_path, status_path, env_path=DEFAULT_ENV_PATH, *, boot=False):
    publish_grants(b'')
    managed_path = status_path.with_name('managed.json')
    try:
        managed = read_managed(managed_path)
    except BridgeError as error:
        write_status(status_path, {
            'state': 'error',
            'queue': None,
            'target_uri': None,
            'queues': {},
            'updated_at': int(time.time()),
            'error': str(error),
        })
        return 1

    bound_targets = managed['bound_targets']
    active_queues = managed['active_queues']

    try:
        data = read_config(config_path)
    except FileNotFoundError:
        revoked = revoke_queues(list(active_queues), active_queues)
        save_managed(managed_path, bound_targets, active_queues)
        write_status(status_path, {
            'state': 'error',
            'queue': None,
            'target_uri': None,
            'queues': {},
            'updated_at': int(time.time()),
            'error': 'missing_bridge_configuration' if revoked else 'cups_revoke_failed',
        })
        return int(not boot or not revoked)
    except (OSError, BridgeError) as error:
        revoked = revoke_queues(list(active_queues), active_queues)
        save_managed(managed_path, bound_targets, active_queues)
        fallback = error.args[0] if isinstance(error, BridgeError) else 'cups_sync_failed'
        write_status(status_path, {
            'state': 'error',
            'queue': None,
            'target_uri': None,
            'queues': {},
            'updated_at': int(time.time()),
            'error': fallback if revoked else 'cups_revoke_failed',
        })
        return int(not boot or not revoked)

    if data == {} or data == {'queues': {}}:
        revoked = revoke_queues(list(active_queues), active_queues)
        save_managed(managed_path, bound_targets, active_queues)
        if not revoked:
            write_status(status_path, {
                'state': 'error',
                'queue': None,
                'target_uri': None,
                'queues': {},
                'updated_at': int(time.time()),
                'error': 'cups_revoke_failed',
            })
            return int(not boot or not revoked)
        write_status(status_path, {
            'state': 'unconfigured',
            'queue': None,
            'target_uri': None,
            'queues': {},
            'updated_at': int(time.time()),
            'error': None,
        })
        return 0

    try:
        require(patched_cups(Path(os.environ.get('TESTBENCH_HOST_ROOT', '/'))), 'cups_admission_unavailable')
        require(set(data) == {'queues'} and isinstance(data['queues'], dict) and 1 <= len(data['queues']) <= MAX_QUEUES)
        queues = data['queues']
        denied_networks, denied_hosts = load_printing_policy(env_path)
        by_name = {}
        for queue in queues:
            by_name.setdefault(queue.lower(), []).append(queue)
        candidates = {}
        for key, names in by_name.items():
            if key in active_queues and key in bound_targets:
                candidates[active_queues[key]] = bound_targets[key]
            elif len(names) == 1:
                queue = names[0]
                candidates[queue] = bound_targets.get(key, queues[queue])
        grants, rows = admit_queues(candidates, denied_networks, denied_hosts)
        publish_grants(rows)
    except BridgeError as error:
        revoked = revoke_queues(list(active_queues), active_queues)
        save_managed(managed_path, bound_targets, active_queues)
        policy_pending = revoked and str(error) == 'printing_disabled'
        write_status(status_path, {
            'state': 'pending_policy' if policy_pending else 'error',
            'queue': None,
            'target_uri': None,
            'queues': {},
            'updated_at': int(time.time()),
            'error': None if policy_pending else (str(error) if revoked else 'cups_revoke_failed'),
        })
        return int(not policy_pending and (not boot or not revoked))

    by_lower = {}
    invalid_queue_error = False
    for queue in sorted(queues, key=lambda item: str(item)):
        if isinstance(queue, str) and QUEUE_PATTERN.fullmatch(queue) is not None:
            by_lower.setdefault(queue.lower(), []).append((queue, queues[queue]))
        else:
            invalid_queue_error = True

    revoked_stale = revoke_queues([k for k in list(active_queues) if k not in by_lower], active_queues)
    revocation_failed = not revoked_stale
    had_error = revocation_failed or invalid_queue_error
    first_error = None if revoked_stale else 'cups_revoke_failed'
    if invalid_queue_error and first_error is None:
        first_error = 'invalid_queue_name'
    queue_statuses = {}

    for lower_key in sorted(by_lower):
        entries = by_lower[lower_key]
        queue, target_uri = entries[0]
        saved_queue = active_queues.get(lower_key)
        bound_target = bound_targets.get(lower_key)
        binding_changed = bound_target is not None and (
            bound_target != target_uri or (saved_queue is not None and saved_queue != queue)
        )
        if len(entries) > 1 or binding_changed:
            if saved_queue is not None:
                try:
                    require(isinstance(bound_target, str))
                    validate_entry(saved_queue, bound_target, grants)
                except BridgeError:
                    if not revoke_queues([lower_key], active_queues):
                        revocation_failed = True
                        first_error = first_error or 'cups_revoke_failed'
                else:
                    try:
                        # Startup holds saved queues until the grant is restored.
                        run_command(['cupsenable', saved_queue])
                    except (OSError, subprocess.SubprocessError):
                        first_error = first_error or 'cups_sync_failed'
            code = 'immutable_queue_target_conflict'
            first_error = first_error or code
            had_error = True
            for orig_name, orig_uri in entries:
                queue_statuses[orig_name] = {
                    'state': 'error',
                    'target_uri': bound_targets.get(lower_key, orig_uri if isinstance(orig_uri, str) else None),
                    'error': code,
                }
            continue

        try:
            validate_entry(queue, target_uri, grants)
        except BridgeError as error:
            if lower_key in active_queues and not revoke_queues([lower_key], active_queues):
                revocation_failed = True
                code = 'cups_revoke_failed'
            else:
                code = str(error)
            first_error = first_error or code
            had_error = True
            queue_statuses[queue] = {
                'state': 'error',
                'target_uri': target_uri if isinstance(target_uri, str) else None,
                'error': code,
            }
            continue

        # Record intent before invoking lpadmin so partial queue setup cannot escape future revocation.
        next_bound = {**bound_targets, lower_key: target_uri}
        next_active = {**active_queues, lower_key: queue}
        try:
            save_managed(managed_path, next_bound, next_active)
        except BridgeError as error:
            code = str(error)
            first_error = first_error or code
            had_error = True
            queue_statuses[queue] = {'state': 'error', 'target_uri': target_uri, 'error': code}
            continue
        bound_targets, active_queues = next_bound, next_active
        try:
            run_command(['lpadmin', '-p', queue, '-v', target_uri, '-m', 'everywhere'])
            run_command(['cupsaccept', queue])
            run_command(['cupsenable', queue])
        except (OSError, subprocess.SubprocessError):
            if revoke_queue(queue):
                active_queues.pop(lower_key, None)
            else:
                revocation_failed = True
            save_managed(managed_path, bound_targets, active_queues)
            first_error = first_error or 'cups_sync_failed'
            had_error = True
            queue_statuses[queue] = {
                'state': 'error',
                'target_uri': target_uri,
                'error': 'cups_sync_failed',
            }
            continue

        queue_statuses[queue] = {
            'state': 'ready',
            'target_uri': target_uri,
            'error': None,
        }

    save_managed(managed_path, bound_targets, active_queues)
    summary_queue = 'HP_DeskJet_2700' if 'HP_DeskJet_2700' in queue_statuses else (sorted(queue_statuses)[0] if queue_statuses else None)
    summary_target = queue_statuses[summary_queue]['target_uri'] if summary_queue else None
    write_status(status_path, {
        'state': 'error' if had_error else 'ready',
        'queue': summary_queue,
        'target_uri': summary_target,
        'queues': queue_statuses,
        'updated_at': int(time.time()),
        'error': first_error if had_error else None,
    })
    return int(revocation_failed if boot else had_error)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=Path, default=Path('/var/lib/testbench/instance/printer-bridge/queue.json'))
    parser.add_argument('--status', type=Path, default=Path('/var/lib/testbench/instance/printer-bridge/status.json'))
    parser.add_argument('--env-file', type=Path, default=DEFAULT_ENV_PATH)
    parser.add_argument('--boot', action='store_true', help='Fail startup if revocation remains unresolved')
    parser.add_argument('--hold-printers', type=Path, help='Pause saved queues before starting cupsd')
    args = parser.parse_args()
    if args.hold_printers is not None:
        publish_grants(b'')
        hold_saved_printers(args.hold_printers)
        hold_saved_printers(args.hold_printers.with_suffix(args.hold_printers.suffix + '.O'))
        return
    raise SystemExit(sync(args.config, args.status, args.env_file, boot=args.boot))


if __name__ == '__main__':
    main()
