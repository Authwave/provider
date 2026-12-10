# Automatic deployment provisioning

Once this service is installed, creating or saving a public deployment in the
admin console queues its DNS and HTTPS setup. PHP returns immediately after
writing a small job through its existing restricted sudo helper. A root worker
creates the zone, waits for public DNS delegation, obtains a certificate using
DNS-01, publishes it to the shared nginx server and checks HTTPS before reporting
`HTTPS ready` in the console. Local and `.test` hosts are excluded.

## One-time setup or upgrade

First install the [shared nginx service](../nginx/README.md), configure the DNS
helper's sudoers rule, and start the [NSD service](../nsd/README.md). The repository
and nginx configuration must not be writable by the PHP/nginx users. PHP CLI
(with POSIX), Certbot, Docker, OpenSSL, curl, GNU coreutils and systemd are required
on the host. curl needs the system CA certificates for the HTTPS readiness check.

After pulling this change, rebuild NSD to install `check-delegation`. From the
deployed repository root:

```sh
sudo docker compose --project-directory service/nsd up -d --build
sudo ./bin/authwave-provision install --email YOUR-ACME-CONTACT-EMAIL
sudo -u www-data ./bin/authwave-dns status
```

Replace the email address. Installing this service authorizes unattended
certificate requests using that contact and Let's Encrypt's terms of service.
The installer stores the contact in root-only `/etc/authwave/provisioning.json`,
installs root-owned copies of the provisioning/Certbot/nginx helpers and the
standalone PHP classes in `/usr/local/lib/authwave/service/`,
symlinks the systemd units through `/etc/nginx/authwave/service/provisioning/`,
and enables both `authwave-provision.timer` and the existing `certbot.timer`.
There is no hard-coded checkout path or application database migration.

If the server has several saved Certbot accounts, add `--account` with the full
account ID. The email address is a contact setting, not an account selector.
The installer chooses a sole existing production account automatically and
refuses ambiguous selection before changing the installed configuration:

```sh
sudo ./bin/authwave-provision install --email YOUR-ACME-CONTACT-EMAIL \
  --account YOUR_FULL_ACCOUNT_ID
```

Account IDs are the directory names under
`/etc/letsencrypt/accounts/acme-v02.api.letsencrypt.org/directory/`; existing
certificate renewal files also record their account ID. The selection is stored
in the root-only worker configuration, passed explicitly to Certbot, and
preserved when reinstalling without `--account`.

The sudoers rule remains:

```sudoers
www-data ALL=(root) NOPASSWD: /etc/nginx/authwave/bin/authwave-dns
```

Do not grant PHP access to the root worker directly or make the queue writable
by PHP. `/var/lib/authwave/provisioning/` and its job files are root-owned, with
read/traverse access for the admin status display. If the PHP pool uses
`open_basedir`, allow this directory for status reads as well as the checkout.

Rerun the installer after updating the helper scripts to refresh the installed
copies. Preserve the queue, NSD volume and nginx hostname entries across releases.

The helpers are PHP CLI programs backed by the standalone classes in
`service/php/`. They use PHP's `flock()` and atomic file replacement, and invoke
fixed system commands without a shell. Existing JSON jobs, certificate names,
hostname entries and NSD zone files are preserved when upgrading. Rebuild NSD
and rerun the installer to replace previously installed service executables;
copying just a CLI script without its installed PHP classes is not sufficient.

## Existing deployments

Open an existing deployment and click Save deployment to enqueue it. No
recreation or manually issued certificate is necessary. Alternatively, as root:

```sh
/usr/local/sbin/authwave-provision enqueue login.api.horse
systemctl start authwave-provision.service
journalctl -u authwave-provision.service -n 50 --no-pager
```

Saving new deployments invokes the same queue automatically. Once their DNS
delegation is in place, there are no per-host Certbot or nginx commands to run.

## Retries, status and removal

The timer starts work within approximately 30 seconds of an idle service. The
worker is a singleton; jobs persist across process crashes and server reboots.
It checks delegation, the provider A record and confirmation marker through
both `1.1.1.1` and `8.8.8.8` before requesting a certificate. Waiting for delegation
does not consume certificate-failure attempts and is retried every five minutes.
DNS-01 hooks additionally check authoritative and recursive TXT visibility.

Other failures use exponential backoff from one minute to one hour. After eight
failures the console reports a failed setup; save the deployment again or use
`authwave-provision retry <hostname>` after correcting the journal's reported
problem. Queue files expose only status metadata, not command output or secrets.
The console polls active status regions without replacing unsaved form fields.
When setup is ready, the admin page also runs the existing authorized DNS
verification action and persists/audits successful domain verification. The
worker has no database credentials and does not bypass that verification.

Changing a deployment's host queues its replacement and removal of the previous
host. Deleting the last deployment using a host queues nginx disablement and
DNS removal. Hosts shared by another deployment are retained. Jobs carry
revisions so a deletion or edit during issuance cannot mark a stale job ready;
the worker checks cancellation before activation and reconciles deletion again
after activation. Certificate files and renewal lineages are retained on removal.

The worker uses dedicated certificate names `authwave-<SHA256 of hostname>` to
avoid changing existing manually managed certificates. Renewals use the saved
DNS-01 hooks; the global nginx deploy hook republishes renewed certificates for
enabled hosts. Old certificates are not deleted automatically. Remove obsolete
legacy lineages separately once they are no longer used by any site.

To test a managed certificate's renewal as root:

```sh
AUTHWAVE_CERT_NAME="authwave-$(printf '%s' login.api.horse | sha256sum | cut -d ' ' -f 1)"
certbot renew --cert-name "$AUTHWAVE_CERT_NAME" --dry-run --run-deploy-hooks
```

`HTTPS ready` confirms initial TLS/application reachability; it does not replace
testing the client's authentication round trip or monitoring renewal failures.

## Tests

```sh
vendor/bin/phpunit test/phpunit/Service/ProvisionTest.php
vendor/bin/phpunit test/phpunit/Dns
docker build -f service/nsd/Dockerfile -t authwave-dns-dns01-test service
docker run --rm --entrypoint /usr/bin/php -v "$PWD:/repo:ro" \
  authwave-dns-dns01-test /repo/test/dns/test_dns01.php
docker build -t authwave-nginx-test test/nginx
docker run --rm -v "$PWD:/repo:ro" authwave-nginx-test
```

The nginx suite exercises the real save helper and queue subprocess, followed by
worker activation, actual SNI certificate selection and an HTTPS/FastCGI request.
External DNS and ACME issuance are simulated in that orchestration test; no
production certificates are requested by the tests.
