"""Exercise shared routing and certificate publishing in a disposable container."""

from importlib.machinery import SourceFileLoader
from importlib.util import module_from_spec, spec_from_loader
import json
import os
from pathlib import Path
import shutil
import socket
import socketserver
import ssl
import struct
import subprocess
import tempfile
import threading
import time
import unittest
from unittest.mock import patch

loader = SourceFileLoader('authwave_nginx', '/repo/bin/authwave-nginx')
nginx = module_from_spec(spec_from_loader(loader.name, loader))
loader.exec_module(nginx)


def read_exact(stream, count):
    result = b''
    while len(result) < count:
        part = stream.read(count - len(result))
        if not part:
            raise EOFError()
        result += part
    return result


def length(data, offset):
    if data[offset] & 0x80:
        return struct.unpack('!I', data[offset:offset + 4])[0] & 0x7fffffff, offset + 4
    return data[offset], offset + 1


class FastCGI(socketserver.StreamRequestHandler):
    def handle(self):
        parameters = b''
        while True:
            _, kind, request, size, padding, _ = struct.unpack('!BBHHBB', read_exact(self.rfile, 8))
            content = read_exact(self.rfile, size)
            read_exact(self.rfile, padding)
            if kind == 4:
                parameters += content
            if kind == 5 and size == 0:
                break
        values = {}
        offset = 0
        while offset < len(parameters):
            name_size, offset = length(parameters, offset)
            value_size, offset = length(parameters, offset)
            name = parameters[offset:offset + name_size].decode()
            offset += name_size
            values[name] = parameters[offset:offset + value_size].decode()
            offset += value_size
        body = b'Content-Type: application/json\r\n\r\n' + json.dumps(values).encode()
        self.wfile.write(struct.pack('!BBHHBB', 1, 6, request, len(body), 0, 0) + body)
        self.wfile.write(struct.pack('!BBHHBB', 1, 6, request, 0, 0, 0))
        self.wfile.write(struct.pack('!BBHHBB', 1, 3, request, 8, 0, 0) + b'\0' * 8)


class NginxTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        main = Path('/etc/nginx/nginx.conf')
        main.write_text(main.read_text().replace('worker_processes auto;', 'worker_processes 1;'))
        # Spaces and an arbitrary checkout location exercise the symlink design.
        cls.repository = Path(tempfile.mkdtemp(prefix='provider checkout ', dir='/opt'))
        cls.repository.chmod(0o755)
        shutil.copytree('/repo/service/nginx', cls.repository / 'service/nginx')
        (cls.repository / 'bin').mkdir()
        shutil.copy('/repo/bin/authwave-nginx', cls.repository / 'bin/authwave-nginx')
        (cls.repository / 'www').mkdir()
        (cls.repository / 'www/asset.txt').write_text('static asset')
        (cls.repository / 'www/exposed.php').write_text('private PHP source')
        nginx.__file__ = str(cls.repository / 'bin/authwave-nginx')
        cls.socket = Path('/run/authwave-test.sock')
        cls.fastcgi = socketserver.UnixStreamServer(str(cls.socket), FastCGI)
        cls.socket.chmod(0o777)
        cls.thread = threading.Thread(target=cls.fastcgi.serve_forever, daemon=True)
        cls.thread.start()
        cls.running = False
        cls.reload_count = 0

        def reload_nginx():
            nginx.run('/usr/sbin/nginx', '-t')
            if cls.running:
                master = Path('/run/nginx.pid').read_text().strip()
                children = Path(f'/proc/{master}/task/{master}/children')
                old = set(children.read_text().split())
                nginx.run('/usr/sbin/nginx', '-s', 'reload')
                for _ in range(200):
                    current = set(children.read_text().split())
                    if current and not current.intersection(old):
                        break
                    time.sleep(0.01)
            cls.reload_count += 1

        cls.reload_patch = patch.object(nginx, 'reload_nginx', reload_nginx)
        cls.reload_patch.start()
        nginx.setup(cls.socket, 'www-data')
        cls.log = open(cls.repository / 'nginx.log', 'w')
        cls.process = subprocess.Popen(['/usr/sbin/nginx', '-g', 'daemon off;'],
                                       stdout=cls.log, stderr=cls.log)
        cls.running = True
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', 80), timeout=1):
                    break
            except OSError:
                time.sleep(0.05)
        cls.first = 'login.one.example.com'
        cls.second = 'login.two.example.com'
        for name in (cls.first, cls.second):
            cls.make_certificate(name)
            nginx.publish(name, nginx.CERTBOT / name)

    @classmethod
    def make_certificate(cls, name, certificate_name=None):
        directory = nginx.CERTBOT / name
        directory.mkdir(parents=True, exist_ok=True)
        certificate_name = certificate_name or name
        nginx.run('/usr/bin/openssl', 'req', '-x509', '-newkey', 'rsa:2048',
                  '-nodes', '-days', '2', '-subj', f'/CN={certificate_name}',
                  '-addext', f'subjectAltName=DNS:{certificate_name}',
                  '-keyout', str(directory / 'privkey.pem'),
                  '-out', str(directory / 'fullchain.pem'))

    @classmethod
    def tearDownClass(cls):
        cls.process.terminate()
        cls.process.wait(timeout=10)
        cls.log.close()
        cls.reload_patch.stop()
        cls.fastcgi.shutdown()
        cls.fastcgi.server_close()

    def request(self, name, path='/', host=None, https=True):
        with socket.create_connection(('127.0.0.1', 443 if https else 80), timeout=2) as connection:
            if https:
                context = ssl.create_default_context(cafile=str(nginx.CERTBOT / name / 'fullchain.pem'))
                stream = context.wrap_socket(connection, server_hostname=name)
            else:
                stream = connection
            with stream:
                stream.sendall(f'GET {path} HTTP/1.1\r\nHost: {host or name}\r\nConnection: close\r\n\r\n'.encode())
                response = b''
                while True:
                    part = stream.recv(65536)
                    if not part:
                        break
                    response += part
                return response

    def test_portable_installation_and_static_assets(self):
        self.assertEqual(nginx.LINK.resolve(), self.repository)
        self.assertEqual(nginx.SOCKET.resolve(), self.socket)
        self.assertEqual(nginx.SITE.resolve(), self.repository / 'service/nginx/provider.conf')
        self.assertEqual(nginx.RENEW_HOOK.resolve(), nginx.HELPER)
        self.assertIn(b'static asset', self.request(self.first, '/asset.txt'))
        self.assertIn(b'404', self.request(self.first, '/exposed.php').split(b'\r\n')[0])

    def test_each_sni_uses_its_certificate_and_preserves_php_request(self):
        for name in (self.first, self.second):
            self.assertIn(b'200 OK', self.request(name, '/').split(b'\r\n')[0])
            response = self.request(name, '/login/?a=one%20two&b=3')
            self.assertIn(b'200 OK', response.split(b'\r\n')[0])
            self.assertIn(f'"SERVER_NAME": "{name}"'.encode(), response)
            self.assertIn(b'"REQUEST_URI": "/login/?a=one%20two&b=3"', response)
            self.assertIn(b'/etc/nginx/authwave/vendor/phpgt/webengine/go.php', response)

    def test_unknown_sni_fails_and_mismatched_host_is_rejected(self):
        with socket.create_connection(('127.0.0.1', 443), timeout=2) as connection:
            with self.assertRaises(ssl.SSLError):
                ssl._create_unverified_context().wrap_socket(connection, server_hostname='unknown.example.com')
        response = self.request(self.first, host=self.second)
        self.assertIn(b'421', response.split(b'\r\n')[0])

    def test_http_redirect_and_unknown_host(self):
        response = self.request(self.first, '/login/?a=1', https=False)
        self.assertIn(b'308', response.split(b'\r\n')[0])
        self.assertIn(f'Location: https://{self.first}/login/?a=1'.encode(), response)
        self.assertEqual(self.request('unknown.example.com', https=False), b'')

    def test_existing_explicit_sites_keep_precedence(self):
        configuration = Path('/etc/nginx/conf.d/other-site.conf')
        configuration.write_text('server { listen 80; server_name unrelated.example.com; '
                                 'return 200 "another site"; }\n')
        try:
            nginx.reload_nginx()
            self.assertIn(b'another site', self.request('unrelated.example.com', https=False))
        finally:
            configuration.unlink()
            nginx.reload_nginx()

    def test_long_dns_names_have_safe_mapping_filenames(self):
        name = '.'.join(['a' * 63] * 3 + ['b' * 60])
        self.assertEqual(nginx.hostname(name), name)
        self.assertLessEqual(len(nginx.host_entry(name).name), 255)
        self.assertNotEqual(nginx.host_entry(name), nginx.host_entry(name[:-1] + 'c'))

    def test_publish_rejects_wrong_hostname_and_key_without_changing_mapping(self):
        mapping = nginx.hosts() / f'{self.first}.conf'
        before = mapping.read_bytes()
        wrong = 'wrong.example.com'
        self.make_certificate(wrong)
        with self.assertRaises((ValueError, subprocess.CalledProcessError)):
            nginx.publish(self.first, nginx.CERTBOT / wrong)
        self.assertEqual(mapping.read_bytes(), before)
        source = nginx.CERTBOT / self.first
        key = (source / 'privkey.pem').read_bytes()
        try:
            (source / 'privkey.pem').write_bytes((nginx.CERTBOT / wrong / 'privkey.pem').read_bytes())
            with self.assertRaises(ValueError):
                nginx.publish(self.first, source)
        finally:
            (source / 'privkey.pem').write_bytes(key)
        self.assertEqual(mapping.read_bytes(), before)

    def test_invalid_configuration_rolls_back_published_mapping(self):
        mapping = nginx.hosts() / f'{self.first}.conf'
        before = mapping.read_bytes()
        invalid = self.repository / 'service/nginx/conf.d/invalid.conf'
        invalid.write_text('unknown_directive;\n')
        try:
            with self.assertRaises(subprocess.CalledProcessError):
                nginx.publish(self.first, nginx.CERTBOT / self.first)
        finally:
            invalid.unlink()
        self.assertEqual(mapping.read_bytes(), before)
        self.assertIn(b'static asset', self.request(self.first, '/asset.txt'))

    def test_renewal_and_disabling(self):
        name = 'renew.example.com'
        self.make_certificate(name)
        nginx.publish(name, nginx.CERTBOT / name)
        mapping = nginx.hosts() / f'{name}.conf'
        old = mapping.read_text()
        self.make_certificate(name)
        with patch.dict(os.environ, RENEWED_LINEAGE=str(nginx.CERTBOT / name),
                        RENEWED_DOMAINS=f'{name} unrelated.example.com'), \
                patch('sys.argv', ['authwave-nginx']):
            nginx.main()
        self.assertNotEqual(mapping.read_text(), old)
        self.assertIn(b'static asset', self.request(name, '/asset.txt'))
        nginx.disable(name)
        self.assertFalse(mapping.exists())
        self.assertEqual(self.request(name, https=False), b'')

    def test_setup_is_idempotent_and_conflicting_links_are_preserved(self):
        nginx.setup(self.socket, 'www-data')
        with tempfile.TemporaryDirectory() as directory:
            conflict = Path(directory) / 'existing'
            conflict.write_text('operator configuration')
            with patch.object(nginx, 'SITE', conflict):
                with self.assertRaises(ValueError):
                    nginx.setup(self.socket, 'www-data')
            self.assertEqual(conflict.read_text(), 'operator configuration')

    def test_failed_install_rolls_back_new_links(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            with patch.object(nginx, 'LINK', root / 'checkout'), \
                    patch.object(nginx, 'SITE', root / 'site'), \
                    patch.object(nginx, 'SOCKET', root / 'socket'), \
                    patch.object(nginx, 'RENEW_HOOK', root / 'renew-hook'), \
                    patch.object(nginx, 'reload_nginx', side_effect=ValueError('invalid configuration')):
                with self.assertRaises(ValueError):
                    nginx.setup(self.socket, 'www-data')
                self.assertEqual(list(root.iterdir()), [])


if __name__ == '__main__':
    unittest.main(verbosity=2)
