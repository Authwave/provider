#!/usr/bin/python3
"""Manage generated Authwave zones inside the NSD container (root only)."""

import datetime
import fcntl
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time

STATE = Path('/var/lib/nsd')
TEMPLATE = Path('/etc/nsd/zone.template')
TOKEN = re.compile(r'[A-Za-z0-9_-]{43}')
SERIAL = re.compile(r'^    (\d+) 3600 600 1209600 300 \)$', re.M)
CHALLENGE = re.compile(r'^_acme-challenge 60 IN TXT "([A-Za-z0-9_-]{43})"$', re.M)


def hostname(value):
    if (len(value) > 253 or '.' not in value or re.fullmatch(r'[0-9.]+', value)
            or value in ('authwave.com', 'ns1.authwave.com', 'ns2.authwave.com')
            or value.endswith(('.test', '.localhost', '.local', '.invalid', '.example'))
            or not all(re.fullmatch(r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?', label)
                       for label in value.split('.'))):
        raise ValueError('Invalid or reserved zone name')
    return value


def control(*args, check=True):
    result = subprocess.run(['/usr/sbin/nsd-control', *args], text=True,
                            stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=10)
    if check and result.returncode:
        raise RuntimeError(result.stdout.strip())
    return result


def registered(name):
    result = control('zonestatus', name, check=False)
    if result.returncode or not re.search(r'pattern:\s*authwave\s*$', result.stdout, re.M):
        raise ValueError('DNS-01 requires an existing zone using the authwave pattern')


def render(name, serial, tokens):
    return TEMPLATE.read_text().format(hostname=name, serial=serial) + ''.join(
        f'_acme-challenge 60 IN TXT "{token}"\n' for token in sorted(tokens))


def write_zone(name, tokens=None, reload=False, refresh=False):
    """Validate before atomic replacement; keep all other active challenges."""
    directory = STATE / 'zones'
    directory.mkdir(exist_ok=True)
    path = directory / f'{name}.zone'
    old = path.read_text() if path.exists() else None
    if old is not None and tokens is None and not refresh:
        return
    previous = SERIAL.search(old) if old else None
    if old is not None and previous is None:
        raise ValueError(f'Unrecognised managed zone file: {name}')
    serial = max(int(datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%d00')),
                 int(previous[1]) + 1 if previous else 2026112502)
    if serial > 4294967295:
        raise ValueError('SOA serial exhausted')
    if tokens is None:
        tokens = set(CHALLENGE.findall(old or ''))
    content = render(name, serial, tokens)
    # The daemon must be able to read this file after dropping privileges.
    with tempfile.NamedTemporaryFile(mode='w', dir=directory, delete=False) as stream:
        temporary = Path(stream.name)
        stream.write(content)
        stream.flush()
        os.fsync(stream.fileno())
    try:
        os.chmod(temporary, 0o644)
        subprocess.run(['/usr/sbin/nsd-checkzone', name, str(temporary)],
                       check=True, stdout=subprocess.DEVNULL, timeout=10)
        os.replace(temporary, path)
        if reload:
            control('reload', name)
    finally:
        temporary.unlink(missing_ok=True)


def prepare():
    # Check the template/includes even when the persistent registration list is empty.
    with tempfile.NamedTemporaryFile(mode='w') as stream:
        stream.write(render('validation.example.com', 2026112502, set()))
        stream.flush()
        subprocess.run(['/usr/sbin/nsd-checkzone', 'validation.example.com', stream.name],
                       check=True, stdout=subprocess.DEVNULL, timeout=10)
    listing = STATE / 'zone.list'
    if listing.exists():
        for line in listing.read_text().splitlines():
            fields = line.split()
            if len(fields) == 3 and fields[0] == 'add' and fields[2] == 'authwave':
                write_zone(hostname(fields[1].rstrip('.')), refresh=True)


def challenge(action, name, token):
    if not TOKEN.fullmatch(token):
        raise ValueError('Invalid DNS-01 validation value')
    registered(name)
    path = STATE / 'zones' / f'{name}.zone'
    if not path.exists():
        raise ValueError('Missing zone file; provision the domain first')
    tokens = set(CHALLENGE.findall(path.read_text()))
    if action == 'acme-add':
        tokens.add(token)
    else:
        tokens.discard(token)
    # Reload even on repeated operations, so a previously failed reload can be retried.
    write_zone(name, tokens, reload=True)


def wait_for_dns(name, token, timeout=600):
    """Check both authorities and recursive visibility, including cached NXDOMAIN."""
    import dns.exception
    import dns.flags
    import dns.message
    import dns.query
    import dns.resolver
    import dns.rdatatype

    record = f'_acme-challenge.{name}.'
    deadline = time.monotonic() + timeout
    targets = [('ns1.authwave.com', False), ('ns2.authwave.com', False),
               ('1.1.1.1', True), ('8.8.8.8', True)]
    while time.monotonic() < deadline:
        pending = []
        for server, recursive in targets:
            try:
                addresses = [server] if recursive else [str(a) for a in dns.resolver.resolve(
                    server, 'A', lifetime=3)]
                for address in addresses:
                    query = dns.message.make_query(record, 'TXT')
                    if not recursive:
                        query.flags &= ~dns.flags.RD
                    reply, _ = dns.query.udp_with_fallback(query, address, timeout=3)
                    values = {b''.join(item.strings).decode('ascii')
                              for rrset in reply.answer
                              if rrset.name == query.question[0].name
                              and rrset.rdtype == dns.rdatatype.TXT for item in rrset}
                    if (token not in values or (not recursive and not reply.flags & dns.flags.AA)
                            or reply.rcode() != 0):
                        raise ValueError('Challenge not visible')
            except (dns.exception.DNSException, OSError, ValueError, UnicodeError):
                pending.append(server)
        if not pending:
            return
        print('Waiting for DNS-01 at ' + ', '.join(pending), file=sys.stderr, flush=True)
        time.sleep(5)
    raise RuntimeError('Timed out waiting for public DNS-01 propagation')


def main(args):
    if os.geteuid() != 0:
        raise ValueError('Run inside the NSD container as root')
    if args == ['prepare']:
        with (STATE / 'authwave.lock').open('a') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX)
            prepare()
        return
    if len(args) not in (2, 3):
        raise ValueError('Expected operation, hostname and optional validation value')
    action, name = args[:2]
    hostname(name)
    if action == 'acme-wait' and len(args) == 3 and TOKEN.fullmatch(args[2]):
        wait_for_dns(name, args[2])
        return
    with (STATE / 'authwave.lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        if action == 'addzone' and len(args) == 2:
            # Never overwrite or adopt a zone registered with a different pattern.
            status = control('zonestatus', name, check=False)
            if status.returncode == 0:
                registered(name)
            write_zone(name)
            print(control('addzone', name, 'authwave').stdout, end='')
        elif action == 'delzone' and len(args) == 2:
            result = control('delzone', name, check=False)
            absent = result.stdout.strip() == f'warning zone {name} not present'
            if result.returncode and not absent:
                raise RuntimeError(result.stdout.strip())
            (STATE / 'zones' / f'{name}.zone').unlink(missing_ok=True)
            print(result.stdout, end='')
        elif action in ('acme-add', 'acme-remove') and len(args) == 3:
            challenge(action, name, args[2])
        else:
            raise ValueError('Unknown operation or incorrect arguments')


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except (ValueError, RuntimeError, OSError, subprocess.SubprocessError) as error:
        print(str(error), file=sys.stderr)
        sys.exit(1)
