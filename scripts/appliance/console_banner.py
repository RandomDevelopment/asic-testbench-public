#!/usr/bin/env python3
"""Render the appliance console banner with an offline QR code and publish live URLs."""
import argparse
import fcntl
import ipaddress
import json
import math
import os
from pathlib import Path
import re
import socket
import struct
import subprocess
import tempfile
import sys
import time
import textwrap

VERSIONS = {
    1: {'size': 21, 'blocks': 1, 'data_per_block': 16, 'ec_per_block': 10, 'alignment': (), 'max_bytes': 14},
    2: {'size': 25, 'blocks': 1, 'data_per_block': 28, 'ec_per_block': 16, 'alignment': (6, 18), 'max_bytes': 26},
    3: {'size': 29, 'blocks': 1, 'data_per_block': 44, 'ec_per_block': 26, 'alignment': (6, 22), 'max_bytes': 42},
    4: {'size': 33, 'blocks': 2, 'data_per_block': 32, 'ec_per_block': 18, 'alignment': (6, 26), 'max_bytes': 62},
}
CONTROL_CHARS = re.compile(r'[\x00-\x1f\x7f\\]')


def _build_gf_tables():
    exp = [0] * 512
    log = [0] * 256
    value = 1
    for i in range(255):
        exp[i] = value
        log[value] = i
        value <<= 1
        if value & 0x100:
            value ^= 0x11D
    for i in range(255, 512):
        exp[i] = exp[i - 255]
    return exp, log


GF_EXP, GF_LOG = _build_gf_tables()


def _gf_mul(a, b):
    if a == 0 or b == 0:
        return 0
    return GF_EXP[GF_LOG[a] + GF_LOG[b]]


def _gf_poly_mul(a, b):
    result = [0] * (len(a) + len(b) - 1)
    for i, va in enumerate(a):
        for j, vb in enumerate(b):
            result[i + j] ^= _gf_mul(va, vb)
    return result


def _rs_remainder(data, ec_length):
    generator = [1]
    for i in range(ec_length):
        generator = _gf_poly_mul(generator, [1, GF_EXP[i]])
    buffer = list(data) + [0] * ec_length
    for i in range(len(data)):
        factor = buffer[i]
        if factor == 0:
            continue
        for j, coeff in enumerate(generator):
            buffer[i + j] ^= _gf_mul(coeff, factor)
    return buffer[len(data):]


def _append_bits(bits, value, length):
    for shift in range(length - 1, -1, -1):
        bits.append((value >> shift) & 1)


def _encode_codewords(payload_bytes, spec):
    total_data = spec['blocks'] * spec['data_per_block']
    bits = []
    _append_bits(bits, 0b0100, 4)
    _append_bits(bits, len(payload_bytes), 8)
    for byte in payload_bytes:
        _append_bits(bits, byte, 8)
    terminator = min(4, total_data * 8 - len(bits))
    if terminator > 0:
        _append_bits(bits, 0, terminator)
    while len(bits) % 8:
        bits.append(0)
    codewords = []
    for i in range(0, len(bits), 8):
        word = 0
        for b in range(8):
            word = (word << 1) | bits[i + b]
        codewords.append(word)
    pad = (0xEC, 0x11)
    pad_idx = 0
    while len(codewords) < total_data:
        codewords.append(pad[pad_idx % 2])
        pad_idx += 1

    data_blocks = []
    ec_blocks = []
    dpb = spec['data_per_block']
    epb = spec['ec_per_block']
    for block in range(spec['blocks']):
        chunk = codewords[block * dpb:(block + 1) * dpb]
        data_blocks.append(chunk)
        ec_blocks.append(_rs_remainder(chunk, epb))

    interleaved = []
    for i in range(dpb):
        for block in data_blocks:
            interleaved.append(block[i])
    for i in range(epb):
        for block in ec_blocks:
            interleaved.append(block[i])
    return interleaved


def _mask_bit(mask, r, c):
    if mask == 0:
        return (r + c) % 2 == 0
    if mask == 1:
        return r % 2 == 0
    if mask == 2:
        return c % 3 == 0
    if mask == 3:
        return (r + c) % 3 == 0
    if mask == 4:
        return ((r // 2) + (c // 3)) % 2 == 0
    if mask == 5:
        return ((r * c) % 2) + ((r * c) % 3) == 0
    if mask == 6:
        return (((r * c) % 2) + ((r * c) % 3)) % 2 == 0
    return (((r + c) % 2) + ((r * c) % 3)) % 2 == 0


def _write_format_info(modules, size, mask):
    data = mask & 0x7
    rem = data << 10
    for bit in range(14, 9, -1):
        if rem & (1 << bit):
            rem ^= 0x537 << (bit - 10)
    fmt = ((data << 10) | rem) ^ 0x5412

    for idx, col in enumerate((0, 1, 2, 3, 4, 5, 7, 8)):
        modules[8][col] = bool((fmt >> (14 - idx)) & 1)
    for idx, row in enumerate((7, 5, 4, 3, 2, 1, 0)):
        modules[row][8] = bool((fmt >> (6 - idx)) & 1)
    for i in range(7):
        modules[size - 1 - i][8] = bool((fmt >> (14 - i)) & 1)
    for i in range(8):
        modules[8][size - 8 + i] = bool((fmt >> (7 - i)) & 1)


def _evaluate_penalty(modules, size):
    penalty = 0
    for axis in (0, 1):
        for i in range(size):
            run_color = False
            run_len = 0
            line = []
            for j in range(size):
                cell = modules[i][j] if axis == 0 else modules[j][i]
                line.append(1 if cell else 0)
                if j == 0 or cell != run_color:
                    run_color = cell
                    run_len = 1
                else:
                    run_len += 1
                    if run_len == 5:
                        penalty += 3
                    elif run_len > 5:
                        penalty += 1
            for k in range(size - 10):
                segment = line[k:k + 11]
                if segment == [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0] or segment == [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1]:
                    penalty += 40
    for r in range(size - 1):
        for c in range(size - 1):
            cell = modules[r][c]
            if cell == modules[r][c + 1] == modules[r + 1][c] == modules[r + 1][c + 1]:
                penalty += 3
    dark = sum(1 for row in modules for cell in row if cell)
    percent = (dark * 100.0) / (size * size)
    prev = (int(math.floor(percent)) // 5) * 5
    nxt = prev + 5
    penalty += min(abs(prev - 50) // 5, abs(nxt - 50) // 5) * 10
    return penalty


def qr_matrix(payload):
    """Encode a UTF-8 string into an ISO/IEC 18004 EC-M QR matrix (Versions 1-4)."""
    raw = payload.encode('utf-8')
    if not raw:
        raise ValueError('QR payload cannot be empty')
    version = next((v for v, spec in VERSIONS.items() if len(raw) <= spec['max_bytes']), None)
    if version is None:
        raise ValueError('QR payload exceeds supported Version 4 capacity (62 bytes)')

    spec = VERSIONS[version]
    size = spec['size']
    modules = [[False] * size for _ in range(size)]
    reserved = [[False] * size for _ in range(size)]

    for top, left in ((0, 0), (0, size - 7), (size - 7, 0)):
        for dr in range(-1, 8):
            for dc in range(-1, 8):
                r, c = top + dr, left + dc
                if 0 <= r < size and 0 <= c < size:
                    dark = 0 <= dr <= 6 and 0 <= dc <= 6 and (
                        dr in (0, 6) or dc in (0, 6) or (2 <= dr <= 4 and 2 <= dc <= 4)
                    )
                    modules[r][c] = dark
                    reserved[r][c] = True

    for cr in spec['alignment']:
        for cc in spec['alignment']:
            if reserved[cr][cc]:
                continue
            for dr in range(-2, 3):
                for dc in range(-2, 3):
                    r, c = cr + dr, cc + dc
                    modules[r][c] = abs(dr) == 2 or abs(dc) == 2 or (dr == 0 and dc == 0)
                    reserved[r][c] = True

    for i in range(8, size - 8):
        dark = i % 2 == 0
        modules[6][i] = dark
        reserved[6][i] = True
        modules[i][6] = dark
        reserved[i][6] = True

    modules[(4 * version) + 9][8] = True
    reserved[(4 * version) + 9][8] = True

    for i in range(9):
        if i != 6:
            reserved[8][i] = True
            reserved[i][8] = True
    for i in range(size - 8, size):
        reserved[8][i] = True
    for i in range(size - 7, size):
        reserved[i][8] = True

    codewords = _encode_codewords(raw, spec)
    bits = []
    for word in codewords:
        _append_bits(bits, word, 8)

    bit_index = 0
    upward = True
    right = size - 1
    while right >= 1:
        if right == 6:
            right = 5
        for step in range(size):
            row = (size - 1 - step) if upward else step
            for offset in (0, 1):
                col = right - offset
                if reserved[row][col]:
                    continue
                modules[row][col] = bit_index < len(bits) and bits[bit_index] == 1
                bit_index += 1
        upward = not upward
        right -= 2

    best_mask = 0
    best_penalty = 10**9
    best_grid = modules
    for mask in range(8):
        candidate = [
            [
                (not modules[r][c]) if (not reserved[r][c] and _mask_bit(mask, r, c)) else modules[r][c]
                for c in range(size)
            ]
            for r in range(size)
        ]
        _write_format_info(candidate, size, mask)
        penalty = _evaluate_penalty(candidate, size)
        if penalty < best_penalty:
            best_penalty = penalty
            best_mask = mask
            best_grid = candidate

    _write_format_info(best_grid, size, best_mask)
    return best_grid


def is_usable_ipv4(address):
    """Return True when address is a usable LAN/public IPv4 (not 0/8, loopback, link-local, or >= 224/4)."""
    try:
        parsed = ipaddress.IPv4Address(address)
    except ipaddress.AddressValueError:
        return False
    value = int(parsed)
    return (
        value >= 0x01000000
        and (value >> 24) != 127
        and (value & 0xFFFF0000) != 0xA9FE0000
        and value < 0xE0000000
    )


def collect_ipv4_links():
    links = {}
    with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as connection:
        for _, name in socket.if_nameindex():
            if name == 'lo' or name.startswith(('docker', 'br-', 'veth')):
                continue
            try:
                interface = struct.pack('256s', name.encode()[:15])
                flags = struct.unpack_from('H', fcntl.ioctl(connection.fileno(), 0x8913, interface), 16)[0]
                if flags & 0x41 != 0x41:
                    continue
                address = socket.inet_ntoa(fcntl.ioctl(connection.fileno(), 0x8915, interface)[20:24])
                mask = socket.inet_ntoa(fcntl.ioctl(connection.fileno(), 0x891b, interface)[20:24])
                prefix = ipaddress.IPv4Network('0.0.0.0/' + mask).prefixlen
            except (OSError, ValueError):
                continue
            if is_usable_ipv4(address) and prefix > 0:
                links[address] = {'address': address, 'prefix': prefix}
    return links


def collect_ipv4_addresses():
    return list(collect_ipv4_links())


def publish_miner_network(directory, links):
    if not directory.is_dir():
        return
    path = directory / 'network.json'
    try:
        gateways = sorted({socket.inet_ntoa(bytes.fromhex(row[2])[::-1])
                           for line in Path('/proc/net/route').read_text().splitlines()[1:]
                           if (row := line.split()) and int(row[3], 16) & 2})
        payload = {'recorded_at': int(time.time()), 'links': list(links.values()), 'gateways': gateways}
        atomic_write(path, json.dumps(payload), mode=0o640, group=directory.stat().st_gid)
    except (OSError, ValueError):
        print('Unable to refresh appliance network status.', file=sys.stderr)


def read_http_port(env_path):
    """Read TESTBENCH_HTTP_PORT from instance.env, defaulting to 80 when absent or invalid."""
    if env_path is None or env_path.is_symlink() or not env_path.is_file():
        return 80
    try:
        raw = env_path.read_bytes()[:65536].decode('utf-8', errors='replace')
    except OSError:
        return 80
    port = 80
    for line in raw.splitlines():
        match = re.match(
            r'^[\t ]*(?:export[\t ]+)?TESTBENCH_HTTP_PORT[\t ]*=[\t ]*["\']?([0-9]{1,5})["\']?[\t ]*(?:#.*)?$',
            line,
        )
        if match:
            candidate = int(match.group(1))
            if 1 <= candidate <= 65535:
                port = candidate
    return port


def format_url(address, port=80):
    if not is_usable_ipv4(address):
        raise ValueError('Unusable IPv4 address')
    return f'http://{address}/' if port == 80 else f'http://{address}:{port}/'


def render_qr_lines(payload, quiet_zone=4):
    """Render half-block terminal QR lines with bright white foreground on black background."""
    matrix = qr_matrix(payload)
    size = len(matrix)
    padded_width = size + quiet_zone * 2
    padded = [[False] * padded_width for _ in range(quiet_zone)]
    for row in matrix:
        padded.append(([False] * quiet_zone) + row + ([False] * quiet_zone))
    bottom_quiet = quiet_zone + ((size + quiet_zone * 2) % 2)
    for _ in range(bottom_quiet):
        padded.append([False] * padded_width)

    glyphs = {
        (False, False): '\u2588',
        (False, True): '\u2580',
        (True, False): '\u2584',
        (True, True): ' ',
    }
    lines = []
    for y in range(0, len(padded), 2):
        chars = ''.join(glyphs[(padded[y][x], padded[y + 1][x])] for x in range(padded_width))
        lines.append(f'\x1b[1;37;40m{chars}\x1b[0m')
    return lines, padded_width


def sanitize_console_text(text):
    return CONTROL_CHARS.sub('', text)


def _wrap_lines(lines, width):
    wrapped = []
    for line in lines:
        clean = sanitize_console_text(line).rstrip()
        if not clean:
            wrapped.append('')
            continue
        indent = '  ' if clean.startswith('  ') else ''
        wrapped.extend(textwrap.wrap(
            clean,
            width=max(16, width),
            subsequent_indent=indent,
            break_long_words=True,
            break_on_hyphens=False,
        ) or [''])
    return wrapped


def render_banner(hostname, urls, service_lines, max_width=80):
    """Render the VM console banner side-by-side with its QR code (or text-only without IPv4)."""
    clean_host = sanitize_console_text(hostname).strip() or 'asic-testbench'
    info_lines = [
        'ASIC Testbench development appliance',
        f'Appliance host name: {clean_host}',
        'Open a browser on the same trusted LAN:',
    ]
    if urls:
        for url in urls:
            info_lines.append(f'  {url}')
        if len(urls) > 1:
            info_lines.append(f'QR encodes: {urls[0]}')
    else:
        info_lines.append('Network: waiting for an IPv4 address.')
    info_lines.append('Use bridged networking in VirtualBox for access to your miner LAN.')
    info_lines.extend(service_lines)
    info_lines.append('Open the browser to configure access or sign in.')

    if not urls:
        return '\n'.join(_wrap_lines(info_lines, max_width))

    qr_lines, qr_width = render_qr_lines(urls[0])
    text_width = max(20, max_width - qr_width - 2)
    wrapped_info = _wrap_lines(info_lines, text_width)

    combined = []
    for index in range(len(qr_lines)):
        if index < len(wrapped_info) and wrapped_info[index]:
            combined.append(f'{qr_lines[index]}  {wrapped_info[index]}')
        else:
            combined.append(qr_lines[index])
    if len(wrapped_info) > len(qr_lines):
        combined.extend(_wrap_lines(wrapped_info[len(qr_lines):], max_width))
    return '\n'.join(combined)


def collect_service_lines(instance):
    env_file = instance / 'instance.env'
    compose_file = instance / 'compose.json'
    if not (env_file.is_file() and compose_file.is_file()):
        return ['Application initialization is still in progress.']
    fallback = [
        'Service: could not check setup and database status from the console.',
        'Check the web address or the testbench-console service journal.',
    ]
    try:
        listed = subprocess.run(
            ['docker', 'ps', '--filter', f'label=com.docker.compose.project.config_files={compose_file}',
             '--filter', 'label=com.docker.compose.service=web', '--format', '{{.ID}}'],
            capture_output=True, text=True, timeout=5, check=False,
        )
        container = listed.stdout.strip()
        if listed.returncode != 0 or not re.fullmatch(r'[0-9a-f]{12,64}', container):
            print('The console could not identify one running appliance web container.', file=sys.stderr)
            return fallback
        result = subprocess.run(
            ['docker', 'exec', '--workdir', '/workspace', container, 'php', 'artisan',
             'app:setup-status', '--no-ansi', '--no-interaction'],
            capture_output=True, text=True, timeout=10, check=False,
        )
    except (OSError, subprocess.SubprocessError) as failure:
        print(f'The console setup status check failed ({type(failure).__name__}).', file=sys.stderr)
        return fallback
    if result.returncode != 0:
        print(f'The console setup status command exited with status {result.returncode}.', file=sys.stderr)
        return fallback
    status = result.stdout.strip()
    if status not in ('Setup complete.', 'Setup incomplete. Open the browser wizard.'):
        return fallback
    return ['Service: application and database available.', status]


def atomic_write(path, content, mode=0o644, group=None):
    if path.is_symlink():
        raise ValueError(f'Refusing to write through symlink: {path}')
    path.parent.mkdir(mode=0o755, parents=True, exist_ok=True)
    with tempfile.NamedTemporaryFile(dir=path.parent, prefix='.' + path.name + '.', delete=False) as stream:
        temporary = Path(stream.name)
        try:
            stream.write(content.encode('utf-8'))
            stream.flush()
            if group is not None:
                os.fchown(stream.fileno(), -1, group)
            os.fchmod(stream.fileno(), mode)
            os.fsync(stream.fileno())
            os.replace(temporary, path)
        finally:
            temporary.unlink(missing_ok=True)


def publish_address(address_file, urls):
    payload = {'url': urls[0] if urls else None, 'urls': list(urls)}
    atomic_write(address_file, json.dumps(payload, separators=(',', ':')) + '\n', mode=0o644)


def write_tty(path, content):
    try:
        descriptor = os.open(path, os.O_WRONLY | os.O_NOCTTY | os.O_NONBLOCK)
        with os.fdopen(descriptor, 'wb') as stream:
            stream.write(content.encode('utf-8'))
            stream.flush()
    except OSError:
        pass


def refresh(
    *,
    instance=Path('/var/lib/testbench/instance'),
    address_file=Path('/run/testbench-network/address.json'),
    issue_path=Path('/etc/issue'),
    tty_path=Path('/dev/tty1'),
    serial_path=Path('/dev/ttyS0'),
    force_tty=False,
    addresses=None,
    service_lines=None,
    hostname=None,
):
    if addresses is None:
        links = collect_ipv4_links()
        publish_miner_network(instance / 'bench-config', links)
        addresses = links
    resolved_addresses = [addr for addr in addresses if is_usable_ipv4(addr)]
    port = read_http_port(instance / 'instance.env')
    urls = [format_url(addr, port) for addr in resolved_addresses]
    publish_address(address_file, urls)

    resolved_host = socket.gethostname() if hostname is None else hostname
    resolved_service = collect_service_lines(instance) if service_lines is None else service_lines
    banner = render_banner(resolved_host, urls, resolved_service)
    issue_content = banner + '\n'

    previous = None
    if issue_path.is_file() and not issue_path.is_symlink():
        try:
            previous = issue_path.read_text(encoding='utf-8', errors='replace')
        except OSError:
            previous = None

    atomic_write(issue_path, issue_content, mode=0o644)
    if force_tty or previous != issue_content:
        write_tty(tty_path, '\x1b[H\x1b[2J' + issue_content)
        write_tty(serial_path, '\n' + issue_content)

    return {'urls': urls, 'banner': banner}


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--instance', type=Path, default=Path('/var/lib/testbench/instance'))
    parser.add_argument('--address-file', type=Path, default=Path('/run/testbench-network/address.json'))
    parser.add_argument('--issue', type=Path, default=Path('/etc/issue'))
    parser.add_argument('--tty', type=Path, default=Path('/dev/tty1'))
    parser.add_argument('--serial', type=Path, default=Path('/dev/ttyS0'))
    parser.add_argument('--force-tty', action='store_true')
    args = parser.parse_args(argv)
    refresh(
        instance=args.instance,
        address_file=args.address_file,
        issue_path=args.issue,
        tty_path=args.tty,
        serial_path=args.serial,
        force_tty=args.force_tty,
    )
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
