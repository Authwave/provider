# Authwave authoritative DNS

This directory builds NSD in Docker. Every registered customer hostname has a
generated zone file that includes `shared.zone`, through the `authwave` pattern. Customer hostnames still need to
be registered explicitly; this is not a catch-all DNS server or a recursive resolver.

The configuration, `zone.template` and shared records are in Git. Dynamically registered domains
are stored in the `nsd-state` Docker volume at `/var/lib/nsd/zone.list`, with their
zone files in `/var/lib/nsd/zones/<hostname>.zone`. Both survive
restarts, image rebuilds, and container recreation. The volume belongs to the
`authwave-dns` Compose project; keep that project name when deploying updates.

## Start on the server

Install Docker Engine and the Docker Compose plugin, then run from the checkout:

```sh
cd /path/to/provider/service/nsd
docker compose build
```

Before building, review `shared.zone`: the A record currently targets
`67.207.70.225`; the confirmation TXT value must match the provider's
`authwave.domain_confirmation` setting (currently `dev-2611`). SOA records live
in the generated files; their serials increase automatically on updates and
container starts, including when shared records change after an image rebuild.

Optionally copy `.env.example` to `.env` to choose a host bind address. The
default publishes on all IPv4 addresses. On a host using systemd-resolved, its
loopback DNS listener can conflict with this; bind to the server's local public
or private interface address instead. For a forwarded/reserved public IP, use
the local address that receives that traffic.

When ready to replace native NSD, run as root (or use sudo):

```sh
systemctl enable --now docker.service
systemctl disable --now nsd.service
docker compose up -d
docker compose ps
docker compose logs --tail=50 nsd
```

`up -d` starts the container in the background. `restart: unless-stopped` restarts
it after failure and after a server reboot once Docker starts. If you explicitly
stop it, run `docker compose up -d` to enable it again. A failed health check is
reported but does not itself trigger a Docker restart.

Allow inbound **UDP and TCP port 53** in the server and cloud firewalls. The
control socket is internal to the container; no administrative TCP port is
published. Keep `ns1.authwave.com` and `ns2.authwave.com` pointed at the address
that routes to this DNS server. Both currently use the same server, so this
setup does not provide a second independent nameserver.

The initial zone list is empty. Native `/etc/nsd` configuration is not imported.
Register every hostname you want to continue serving, for example:

```sh
docker compose exec -T nsd authwave-zone addzone login.api.horse
docker compose exec -T nsd authwave-zone addzone login.hexform.io
docker compose exec -T nsd authwave-zone addzone dev-test.authwave.com
```

Only register customer login zones here. The shared template is not a replacement
for the parent `authwave.com` zone or dedicated nameserver address records.

Confirm readiness with real DNS queries (zone additions are queued, so retry
briefly if necessary):

```sh
dig @ns1.authwave.com login.api.horse A +norecurse
dig @ns2.authwave.com login.api.horse SOA +tcp +norecurse
dig @ns1.authwave.com authwave-confirmation.login.api.horse TXT +norecurse
dig @1.1.1.1 login.api.horse A
```

The authoritative replies should show `NOERROR` and `aa`. Expect the A address
and confirmation marker from `shared.zone`. Existing cached failures at public
resolvers can take time to expire. DNS provisioning does not configure nginx,
obtain a TLS certificate, or bind a hostname to an Authwave customer account.

Once the replacement is working, `apt remove nsd` removes the host package;
the container has its own installation. No server changes are made by these files.

## Domain lifecycle

Run these commands from this directory:

```sh
docker compose exec -T nsd authwave-zone addzone login.example.com
docker compose exec -T nsd nsd-control zonestatus login.example.com
docker compose exec -T nsd authwave-zone delzone login.example.com
```

No restart is required. The helper creates and validates a zone file before
registering it with NSD. `delzone` removes both its registration and generated
file. Repeated provisioning accepts an existing zone only when it uses the
expected `authwave` pattern; do not ignore all errors. Use `authwave-zone` for
additions and deletions rather than calling `nsd-control` directly, so files
and registrations remain consistent.
After deletion, cached answers can remain until their TTL expires.

For configuration, template or shared-record changes, rebuild and recreate:

```sh
docker compose up -d --build
```

The existing volume restores the registered domains, using the new shared file.
On startup, the helper reads active `authwave` registrations from `zone.list`,
creates any missing per-domain files and refreshes existing ones while preserving
active challenge values. This automatically migrates the former shared-zone
layout. Back up the volume before upgrading, and keep the same Compose project
name and volume. Once migrated, do not roll back to an old image during issuance:
the old image cannot serve the per-domain challenge values.
`docker compose down` keeps the volume; **`docker compose down -v` deletes it**.
Do not edit `zone.list` while NSD is running. Generated zone files are managed
data: do not edit them by hand. Shared records remain in `shared.zone`; SOA
serials and temporary DNS-01 records are maintained per domain. Other custom
per-domain records are not currently supported.

## Certbot DNS-01 validation

The image includes Python and dnspython for atomic zone updates and DNS checks.
Certbot itself runs on the host. No HTTP challenge location or port 80 is needed
for DNS-01 validation. DNS must be publicly delegated to Authwave first, and
the hostname must already be provisioned with the `authwave` pattern. The hooks
refuse to create a zone implicitly. Each certificate hostname must have its own
registered zone; arbitrary names beneath a registered zone are not supported.

Install the hook outside the application checkout as root, so a web application
cannot alter code later executed by root during renewal:

```sh
install -o root -g root -m 0755 bin/authwave-certbot /usr/local/sbin/authwave-certbot
```

Run that command from the repository root, and repeat it when the hook changes.
The hook uses the fixed container `authwave-dns-nsd-1`, matching `bin/authwave-dns`.
It requires root and Docker access; it does not grant PHP certificate management
or additional sudo privileges.

After rebuilding the container, test issuance against Let's Encrypt staging:

```sh
certbot certonly --manual --preferred-challenges dns \
  --manual-auth-hook '/usr/local/sbin/authwave-certbot auth' \
  --manual-cleanup-hook '/usr/local/sbin/authwave-certbot cleanup' \
  --non-interactive --agree-tos --email YOUR-ACME-CONTACT-EMAIL \
  --cert-name login.api.horse -d login.api.horse --dry-run
```

Replace the contact email, then remove `--dry-run` to obtain a trusted certificate.
The auth hook reads `CERTBOT_IDENTIFIER` (or `CERTBOT_DOMAIN` on older Certbot)
and `CERTBOT_VALIDATION`, adds the value to
`_acme-challenge` with a 60-second TTL, increments the SOA serial, validates the
new file using `nsd-checkzone`, atomically replaces it and reloads that zone.
Zone changes share a lock, so simultaneous requests preserve each other's TXT
values. Repeated additions and removals are safe. Cleanup removes only its own
value; DNS records are additive, not overrides of records in `shared.zone`.

Before returning success, the auth hook checks the exact TXT value at both
authoritative nameservers and public resolvers `1.1.1.1` and `8.8.8.8`. It waits
up to ten minutes for cached negative responses to expire. The host/container
must have outbound DNS access. A timeout fails validation and attempts cleanup;
fix delegation or connectivity before retrying. Interrupted processes may leave
a stale token, which can be removed with the cleanup command below. Both current
nameservers point at the same server, so these checks do not provide redundancy.

Certbot saves the manual hook paths in the certificate's renewal configuration.
Keep the installed hook and NSD container available for scheduled renewals:

```sh
systemctl enable --now certbot.timer
certbot renew --cert-name login.api.horse --dry-run
```

These changes enable unattended DNS verification; saving a deployment still
only provisions DNS. Initial certificate issuance and nginx certificate routing
are separate steps. Configure nginx to use the issued certificate, and configure
a Certbot deploy hook to validate and reload nginx after successful renewal.

For diagnostics, these root-only container commands bypass the propagation wait:

```sh
docker compose exec -T nsd authwave-zone acme-add login.api.horse VALIDATION_VALUE
dig @ns1.authwave.com _acme-challenge.login.api.horse TXT +norecurse
docker compose exec -T nsd authwave-zone acme-remove login.api.horse VALIDATION_VALUE
```

Use the actual 43-character base64url validation value from Certbot. Do not add
`_acme-challenge` records to `shared.zone`, as that would publish them in every zone.

## Deployment domain provisioning

Saving a deployment runs `authwave-zone addzone <hostname>` inline, which creates
its zone file and runs `nsd-control addzone <hostname> authwave`,
using its Authwave host. Removing a deployment runs `delzone <hostname>` if no
remaining deployment uses that hostname. Editing a host adds its replacement
and removes the previous zone when it is no longer referenced. These commands
run after the database transaction commits.

Before each operation, the provider checks whether the Compose `nsd` service is
running. If Docker is unavailable or the service is stopped, provisioning is
skipped with a warning in the PHP application log, allowing local development
without Docker. The helper prints the reason and exits with status 3. There is
no queue, worker or additional migration. Skipped operations are not retried
automatically; save a deployment again to provision its current hostname.

Hostnames are lowercased, with optional ports and trailing dots removed. IPs,
local/test names and the reserved Authwave nameserver zones are skipped. DNS
command failures from a running service are reported; the database change has
already committed. The deployment form still redirects to the saved deployment
and shows a DNS provisioning warning. Correct the helper configuration and save
the deployment again to retry; creating a duplicate deployment is unnecessary. Adding an existing zone accepts only the `authwave` pattern;
removing an absent zone is harmless.

PHP calls `bin/authwave-dns`, which elevates itself with `sudo -n` through the
stable `/etc/nginx/authwave/bin/authwave-dns` path. The [nginx installer](../nginx/README.md)
creates `/etc/nginx/authwave` as a symlink to the deployed checkout. For a DNS-only
installation, create that same alias yourself from the repository root before
enabling PHP provisioning:

```sh
sudo mkdir -p /etc/nginx
sudo ln -s -- "$PWD" /etc/nginx/authwave
```

If that path already exists, inspect its target rather than replacing it. Add the
sudoers rule documented at the top of that script using `visudo`. Keep the helper
executable and the checkout unwritable by `www-data`; no Docker group membership
is needed. The helper targets the fixed container `authwave-dns-nsd-1`. Missing
sudo permission is reported as an error rather than silently skipping provisioning. A host change skipped while
NSD is stopped requires manual removal of the old zone, as does a skipped deletion.

Verify domain still checks the delegation and confirmation records. Provisioning
DNS does not configure web routing or HTTPS. After issuance, follow the
[shared nginx setup](../nginx/README.md) to publish the certificate and enable
its hostname; that setup also installs the nginx renewal deploy hook.

## Local development

Use a different project and a high port to avoid the host's DNS service:

```sh
DNS_BIND_IP=127.0.0.1 DNS_PORT=1053 docker compose -p authwave-dns-dev up -d --build
docker compose -p authwave-dns-dev exec -T nsd authwave-zone addzone login.example.com
dig @127.0.0.1 -p 1053 login.example.com A
docker compose -p authwave-dns-dev down
```

Run the integration tests in a disposable container (from the repository root).
They check migration, real DNS answers, concurrent challenges, cleanup, rejection
of invalid input, propagation checks and restart persistence without public ACME
requests or published ports:

```sh
docker build -t authwave-dns-dns01-test service/nsd
docker run --rm --entrypoint /usr/bin/python3 \
  -v "$PWD:/repo:ro" authwave-dns-dns01-test /repo/test/dns/test_dns01.py
```

## References

- [NSD configuration and patterns](https://nsd.docs.nlnetlabs.nl/en/latest/manpages/nsd.conf.html)
- [NSD control commands and persistent zone registration](https://nsd.docs.nlnetlabs.nl/en/latest/manpages/nsd-control.html)
- [Docker restart policies](https://docs.docker.com/engine/containers/start-containers-automatically/)
- [Certbot validation hooks](https://eff-certbot.readthedocs.io/en/stable/using.html#pre-and-post-validation-hooks)
