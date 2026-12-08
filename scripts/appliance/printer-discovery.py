#!/usr/bin/env python3
"""List LAN IPP advertisements and local CUPS queues for first-run setup."""
from ipaddress import ip_address, ip_network
import json
import logging
import os
import re
import subprocess


SERVICES = {'_ipp._tcp': 'ipp', '_ipps._tcp': 'ipps'}
MAX_RESULTS = 64


def unescape(value):
    data = re.sub(rb'\\([0-9]{3}|.)', lambda match: (
        bytes([int(match[1]) % 256]) if len(match[1]) == 3 else match[1]
    ), value)
    return ''.join(char for char in data.decode('utf-8', 'replace') if char.isprintable()).strip()


def parse_advertisements(output, service, networks):
    results = {}
    for line in output.splitlines():
        fields = line.split(b';', 9)
        if len(fields) != 10 or fields[0] != b'=':
            continue
        _, interface, _, label, kind, domain, _, address, port, txt = fields
        if kind != service.encode() or domain not in (b'local', b'local.'):
            continue
        try:
            ip = ip_address(address.decode('ascii'))
            number = int(port)
        except ValueError:
            continue
        if (ip.is_loopback or ip.is_multicast or ip.is_unspecified or (ip.version == 6 and ip.is_link_local)
                or not 0 < number <= 65535 or not any(ip in network for network in networks.get(interface, ()))):
            continue
        attributes = {}
        for field in re.findall(rb'"((?:[^"\\]|\\.)*)"', txt):
            key, separator, value = field.partition(b'=')
            if separator:
                attributes[key.lower()] = value
        resource = attributes.get(b'rp', b'').lstrip(b'/')
        if not re.fullmatch(rb'[A-Za-z0-9._~/-]{1,511}', resource) or b'..' in resource.split(b'/'):
            continue
        name = unescape(label)
        if not name:
            continue
        authority = f'[{ip}]' if ip.version == 6 else str(ip)
        uri = f'{SERVICES[service]}://{authority}:{number}/{resource.decode("ascii")}'
        results[uri] = {
            'name': name, 'model': unescape(attributes.get(b'ty', b'')), 'uri': uri,
        }
        if len(results) == MAX_RESULTS:
            break
    return results


def local_networks():
    output = subprocess.check_output(['/usr/sbin/ip', '-j', 'address', 'show', 'up'], timeout=1)
    return {
        adapter['ifname'].encode(): [
            ip_network(f"{address['local']}/{address['prefixlen']}", strict=False)
            for address in adapter['addr_info'] if address['family'] in ('inet', 'inet6')
        ]
        for adapter in json.loads(output)
        if adapter['ifname'].startswith(('en', 'eth'))
    }


def cups_queues():
    import cups

    connection = cups.Connection(host='/run/cups/cups.sock')
    results = {}
    for queue, attributes in connection.getPrinters().items():
        if not re.fullmatch(r'[A-Za-z0-9_-]{1,64}', queue):
            continue
        uri = f'ipp://172.30.88.1:631/printers/{queue}'
        results[uri] = {'name': queue, 'model': str(attributes.get('printer-make-and-model', ''))[:255], 'uri': uri}
    return results


def scan():
    results = {}
    errors = []
    try:
        networks = local_networks()
        if not any(networks.values()):
            errors.append('No active wired LAN address is available for discovery.')
        for service in SERVICES if any(networks.values()) else ():
            try:
                response = subprocess.run(
                    ['/usr/bin/avahi-browse', '-rtpk', '-d', 'local', service],
                    capture_output=True, timeout=4, check=True, env={**os.environ, 'LC_ALL': 'C'},
                )
                results.update(parse_advertisements(response.stdout, service, networks))
                if response.stderr:
                    errors.append(f'Some {SERVICES[service].upper()} advertisements could not be resolved.')
            except subprocess.TimeoutExpired as failure:
                complete_lines = (failure.stdout or b'').rpartition(b'\n')[0]
                results.update(parse_advertisements(complete_lines, service, networks))
                errors.append(f'{SERVICES[service].upper()} discovery timed out.')
            except (OSError, subprocess.SubprocessError):
                errors.append(f'{SERVICES[service].upper()} discovery failed.')
    except (OSError, subprocess.SubprocessError, ValueError, KeyError):
        errors.append('Could not read the appliance LAN interfaces.')
    try:
        results = cups_queues() | results
    except Exception as failure:
        logging.warning('CUPS queue discovery failed (%s)', type(failure).__name__)
        errors.append('Could not list local CUPS queues.')
    return {'printers': list(results.values())[:MAX_RESULTS], 'error': ' '.join(errors) or None}


if __name__ == '__main__':
    logging.basicConfig(format='%(levelname)s %(message)s', level=logging.INFO)
    outcome = scan()
    logging.info('Printer discovery returned %s results. %s', len(outcome['printers']), outcome['error'] or '')
    print(json.dumps(outcome))
