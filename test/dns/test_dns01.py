"""Run in a disposable NSD image; no public DNS or ACME requests are made."""

from concurrent.futures import ThreadPoolExecutor
from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
from pathlib import Path
import json
import os
import subprocess
import tempfile
import time
import unittest
from unittest.mock import patch

import dns.flags
import dns.message
import dns.query
import dns.rcode
import dns.rdatatype
import dns.rrset

loader = SourceFileLoader('authwave_zone', '/usr/local/bin/authwave-zone')
zone = module_from_spec(spec_from_loader(loader.name, loader))
loader.exec_module(zone)


class Dns01Test(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        # An old-format volume has registrations, but no per-domain files yet.
        zone.STATE.mkdir(exist_ok=True)
        (zone.STATE / 'zone.list').write_text(
            '# NSD zone list\n# name pattern\nadd migrated.example.com authwave\n'
            'del removed.example.com authwave\n')
        cls.start()

    @classmethod
    def start(cls):
        cls.log = open('/var/lib/nsd/test.log', 'a')
        cls.process = subprocess.Popen(['/usr/local/bin/authwave-nsd-entrypoint'],
                                       stdout=cls.log, stderr=cls.log)
        for _ in range(100):
            if cls.process.poll() is not None:
                raise RuntimeError(Path('/var/lib/nsd/test.log').read_text())
            if Path('/run/nsd/control.sock').exists() and zone.control('status', check=False).returncode == 0:
                return
            time.sleep(0.05)
        raise RuntimeError('NSD did not start')

    @classmethod
    def stop(cls):
        cls.process.terminate()
        cls.process.wait(timeout=10)
        cls.log.close()

    @classmethod
    def tearDownClass(cls):
        cls.stop()

    def query(self, name, kind):
        query = dns.message.make_query(name, kind)
        query.flags &= ~dns.flags.RD
        return dns.query.udp(query, '127.0.0.1', timeout=1)

    def values(self, name, kind):
        reply = self.query(name, kind)
        return {b''.join(item.strings).decode() if kind == 'TXT' else item.to_text()
                for rrset in reply.answer for item in rrset}

    def await_values(self, name, kind, expected):
        for _ in range(100):
            values = self.values(name, kind)
            if values == expected:
                return
            time.sleep(0.05)
        self.assertEqual(values, expected)

    def run_zone(self, *args, check=True):
        return subprocess.run(['/usr/local/bin/authwave-zone', *args], text=True,
                              capture_output=True, check=check)

    def test_existing_registration_migrates(self):
        self.await_values('migrated.example.com', 'A', {'67.207.70.225'})
        self.assertTrue(self.query('migrated.example.com', 'SOA').flags & dns.flags.AA)
        self.assertFalse((zone.STATE / 'zones/removed.example.com.zone').exists())
        self.await_values('authwave-confirmation.migrated.example.com', 'TXT', {'dev-2611'})

    def test_concurrent_challenges_cleanup_and_isolation(self):
        name = 'parallel.example.com'
        self.run_zone('addzone', name)
        self.await_values(name, 'A', {'67.207.70.225'})
        tokens = [letter * 43 for letter in 'abcde']
        with ThreadPoolExecutor(max_workers=5) as pool:
            list(pool.map(lambda token: self.run_zone('acme-add', name, token), tokens))
        self.await_values('_acme-challenge.' + name, 'TXT', set(tokens))
        self.assertEqual(self.values('_acme-challenge.migrated.example.com', 'TXT'), set())
        serial_before = int(zone.SERIAL.search((zone.STATE / f'zones/{name}.zone').read_text())[1])
        self.run_zone('acme-add', name, tokens[0])
        self.run_zone('acme-remove', name, tokens[0])
        self.run_zone('acme-remove', name, tokens[0])
        self.await_values('_acme-challenge.' + name, 'TXT', set(tokens[1:]))
        serial_after = int(zone.SERIAL.search((zone.STATE / f'zones/{name}.zone').read_text())[1])
        self.assertGreater(serial_after, serial_before)
        for token in tokens[1:]:
            self.run_zone('acme-remove', name, token)
        self.await_values('_acme-challenge.' + name, 'TXT', set())
        self.run_zone('delzone', name)
        self.run_zone('delzone', name)
        self.assertFalse((zone.STATE / f'zones/{name}.zone').exists())

    def test_invalid_inputs_and_unregistered_zones_fail(self):
        for name in ('../escape.com', 'ns1.authwave.com', 'foo.test', 'foo..com', 'foo.com.'):
            self.assertNotEqual(self.run_zone('addzone', name, check=False).returncode, 0)
        self.assertNotEqual(self.run_zone('acme-add', 'absent.example.com', 'a' * 43,
                                         check=False).returncode, 0)
        self.assertNotEqual(self.run_zone('acme-add', 'migrated.example.com', '"\n@ IN TXT "bad',
                                         check=False).returncode, 0)

    def test_foreign_pattern_cannot_be_adopted_or_challenged(self):
        with patch.object(zone, 'control', return_value=subprocess.CompletedProcess(
                [], 0, 'zone: foreign.example.com\npattern: foreign\n')):
            with self.assertRaises(ValueError):
                zone.main(['addzone', 'foreign.example.com'])
            with self.assertRaises(ValueError):
                zone.main(['acme-add', 'foreign.example.com', 'a' * 43])
        self.assertFalse((zone.STATE / 'zones/foreign.example.com.zone').exists())

    def test_invalid_zone_does_not_replace_good_file(self):
        name = 'migrated.example.com'
        before = (zone.STATE / f'zones/{name}.zone').read_text()
        invalid = Path('/tmp/invalid.template')
        invalid.write_text('invalid zone data\n')
        with patch.object(zone, 'TEMPLATE', invalid):
            with self.assertRaises(subprocess.CalledProcessError):
                zone.write_zone(name, {'a' * 43}, reload=True)
        self.assertEqual((zone.STATE / f'zones/{name}.zone').read_text(), before)

    def test_propagation_requires_authorities_and_recursive_answers(self):
        token = 'a' * 43
        def reply(query, address, **kwargs):
            response = dns.message.make_response(query)
            response.flags |= dns.flags.AA
            response.answer.append(dns.rrset.from_text(query.question[0].name,
                                                      60, 'IN', 'TXT', f'"{token}"'))
            return response, False
        with patch('dns.resolver.resolve', return_value=['127.0.0.1']), \
                patch('dns.query.udp_with_fallback', side_effect=reply) as query:
            zone.wait_for_dns('migrated.example.com', token, timeout=1)
            self.assertEqual(query.call_count, 4)
        with patch('dns.resolver.resolve', return_value=['127.0.0.1']), \
                patch('dns.query.udp_with_fallback', side_effect=reply), \
                patch.object(zone.time, 'sleep'), \
                patch.object(zone.time, 'monotonic', side_effect=[0, 0, 2]):
            with self.assertRaises(RuntimeError):
                zone.wait_for_dns('migrated.example.com', 'b' * 43, timeout=1)

    def test_restart_preserves_challenges_and_registrations(self):
        name = 'restart.example.com'
        self.run_zone('addzone', name)
        self.await_values(name, 'A', {'67.207.70.225'})
        self.run_zone('acme-add', name, 'z' * 43)
        self.await_values('_acme-challenge.' + name, 'TXT', {'z' * 43})
        self.stop()
        self.start()
        self.await_values(name, 'A', {'67.207.70.225'})
        self.await_values('_acme-challenge.' + name, 'TXT', {'z' * 43})


class CertbotHookTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        directory = Path(self.directory.name)
        self.log = directory / 'calls.jsonl'
        self.fail_wait = directory / 'fail-wait'
        fake = directory / 'docker'
        fake.write_text('#!/usr/bin/python3\nimport json, sys\nfrom pathlib import Path\n'
                        f'with open({str(self.log)!r}, "a") as stream:\n'
                        '    stream.write(json.dumps(sys.argv[1:]) + "\\n")\n'
                        f'if Path({str(self.fail_wait)!r}).exists() and "acme-wait" in sys.argv:\n'
                        '    sys.exit(1)\n')
        fake.chmod(0o755)
        self.hook = directory / 'hook'
        # Exercise the real shell hook with only its Docker executable substituted.
        source = Path(__file__).resolve().parents[2] / 'bin/authwave-certbot'
        self.hook.write_text(source.read_text().replace('/usr/bin/docker', str(fake)))

    def tearDown(self):
        self.directory.cleanup()

    def invoke(self, action, domain='migrated.example.com'):
        environment = dict(os.environ, CERTBOT_DOMAIN=domain, CERTBOT_VALIDATION='a' * 43)
        return subprocess.run(['/bin/bash', str(self.hook), action], env=environment,
                              capture_output=True, text=True)

    def calls(self):
        return [json.loads(line) for line in self.log.read_text().splitlines()]

    def test_auth_and_cleanup_use_fixed_container_and_wildcard_base(self):
        self.assertEqual(self.invoke('auth', '*.migrated.example.com').returncode, 0)
        self.assertEqual(self.invoke('cleanup', '*.migrated.example.com').returncode, 0)
        calls = self.calls()
        self.assertEqual([call[-3] for call in calls], ['acme-add', 'acme-wait', 'acme-remove'])
        for call in calls:
            self.assertEqual(call[:5], ['--host', 'unix:///var/run/docker.sock', 'exec',
                                       'authwave-dns-nsd-1', '/usr/local/bin/authwave-zone'])
            self.assertEqual(call[-2:], ['migrated.example.com', 'a' * 43])

    def test_failed_wait_cleans_up_and_returns_failure(self):
        self.fail_wait.touch()
        self.assertNotEqual(self.invoke('auth').returncode, 0)
        self.assertEqual([call[-3] for call in self.calls()],
                         ['acme-add', 'acme-wait', 'acme-remove'])

    def test_current_certbot_identifier_without_legacy_variable(self):
        environment = dict(os.environ, CERTBOT_IDENTIFIER='migrated.example.com',
                           CERTBOT_VALIDATION='a' * 43)
        environment.pop('CERTBOT_DOMAIN', None)
        result = subprocess.run(['/bin/bash', str(self.hook), 'auth'], env=environment,
                                capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.calls()[0][-2], 'migrated.example.com')

    def test_invalid_action_is_rejected_without_docker(self):
        self.assertNotEqual(self.invoke('issue').returncode, 0)
        self.assertFalse(self.log.exists())


if __name__ == '__main__':
    unittest.main(verbosity=2)
