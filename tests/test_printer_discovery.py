import importlib.util
from ipaddress import ip_network
from pathlib import Path
import subprocess
import unittest
from unittest.mock import patch


spec = importlib.util.spec_from_file_location(
    'printer_discovery', Path(__file__).resolve().parents[1] / 'scripts/appliance/printer-discovery.py')
discovery = importlib.util.module_from_spec(spec)
spec.loader.exec_module(discovery)


class PrinterDiscoveryTest(unittest.TestCase):
    def test_only_resolved_on_link_printers_with_a_resource_are_listed(self):
        records = rb"""=;enp0s3;IPv4;Deskjet\032Lab;_ipp._tcp;local;printer.local;192.168.1.20;631;"ty=DeskJet; \"Lab\" \195\169" "rp=ipp/print"
=;enp0s3;IPv4;Duplicate;_ipp._tcp;local;printer.local;192.168.1.20;631;"rp=ipp/print"
=;enp0s3;IPv4;Outside;_ipp._tcp;local;printer.local;192.168.2.20;631;"rp=ipp/print"
=;docker0;IPv4;Docker;_ipp._tcp;local;printer.local;192.168.1.21;631;"rp=ipp/print"
=;enp0s3;IPv4;Missing path;_ipp._tcp;local;printer.local;192.168.1.22;631;"ty=No path"
=;enp0s3;IPv4;Invalid path;_ipp._tcp;local;printer.local;192.168.1.22;631;"rp=../admin"
+;enp0s3;IPv4;Unresolved;_ipp._tcp;local
"""
        networks = {b'enp0s3': [ip_network('192.168.1.0/24'), ip_network('fd00:1::/64')]}
        results = discovery.parse_advertisements(records, '_ipp._tcp', networks)
        self.assertEqual(list(results), ['ipp://192.168.1.20:631/ipp/print'])
        first_line = discovery.parse_advertisements(records.splitlines()[0], '_ipp._tcp', networks)
        self.assertEqual(first_line['ipp://192.168.1.20:631/ipp/print'], {
            'name': 'Deskjet Lab', 'model': 'DeskJet; "Lab" é', 'uri': 'ipp://192.168.1.20:631/ipp/print',
        })
        secure = b'=;enp0s3;IPv6;Secure;_ipps._tcp;local;secure.local;fd00:1::20;631;"rp=/ipp/print"'
        self.assertIn('ipps://[fd00:1::20]:631/ipp/print',
                      discovery.parse_advertisements(secure, '_ipps._tcp', networks))

    @patch.object(discovery, 'cups_queues', return_value={})
    @patch.object(discovery, 'local_networks', return_value={b'eth0': [ip_network('192.168.1.0/24')]})
    @patch.object(discovery.subprocess, 'run')
    def test_empty_and_partial_failure_distinguish_errors_from_no_results(self, browse, _networks, cups):
        browse.return_value = subprocess.CompletedProcess([], 0, b'', b'')
        self.assertEqual(discovery.scan(), {'printers': [], 'error': None})
        self.assertEqual([call.args[0][-1] for call in browse.call_args_list], ['_ipp._tcp', '_ipps._tcp'])
        advertisement = b'=;eth0;IPv4;Printer;_ipp._tcp;local;printer.local;192.168.1.20;631;"rp=ipp/print"\n'
        browse.side_effect = [
            subprocess.TimeoutExpired('avahi-browse', 4, output=advertisement + b'=;eth0;partial'),
            subprocess.TimeoutExpired('avahi-browse', 4),
        ]
        queue = {'name': 'queue', 'model': '', 'uri': 'ipp://172.30.88.1:631/printers/queue'}
        cups.return_value = {queue['uri']: queue}
        outcome = discovery.scan()
        self.assertEqual(outcome['printers'], [
            queue, {'name': 'Printer', 'model': '', 'uri': 'ipp://192.168.1.20:631/ipp/print'},
        ])
        self.assertIn('IPP discovery timed out.', outcome['error'])
        self.assertIn('IPPS discovery timed out.', outcome['error'])


if __name__ == '__main__':
    unittest.main()
