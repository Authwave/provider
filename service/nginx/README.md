# Shared provider nginx service

`provider.conf` contains one shared HTTPS server block and an HTTP redirect
block. Hostname entries in `hosts/*.conf` allow it to select a certificate from
TLS SNI. Every enabled hostname serves the same provider application; the
application selects its deployment using the original request hostname.

The checkout may live anywhere. All configuration paths go through the stable
`/etc/nginx/authwave` symlink. Environment interpolation and template rendering
are not needed, and `provider.conf` stays unchanged as domains are enabled.

## Prerequisites and one-time installation

This setup targets Debian/Ubuntu-style nginx installations with systemd. Install
nginx with SSL support (1.15.9 or later), OpenSSL, Certbot, PHP CLI (including
the POSIX extension), GNU coreutils and PHP-FPM.
The nginx `http` configuration must include `/etc/nginx/sites-enabled/*`, as the
packaged Debian configuration does. The provider's dependencies and built `www/`
assets must already be present.

Determine the running PHP-FPM pool's absolute Unix socket path and the group used
by nginx workers. These are machine-specific inputs. The example below assumes
PHP 8.5 and worker group `www-data`; substitute your pool's actual socket and
worker group. Run from the deployed repository root:

```sh
sudo ./bin/authwave-nginx install \
  --php-socket /run/php/php8.5-fpm.sock \
  --worker-group www-data
```

The installer discovers the checkout location from its own file, checks that
PHP-FPM's socket exists, and creates:

| Installed path | Target or purpose |
| --- | --- |
| `/etc/nginx/authwave` | Symlink to this checkout, wherever it is deployed |
| `/etc/nginx/sites-enabled/authwave-provider` | Symlink to `/etc/nginx/authwave/service/nginx/provider.conf` |
| `/etc/nginx/authwave-php.sock` | Symlink to the socket supplied with `--php-socket` |
| `<checkout>/www/data/upload` | Relative symlink to `../../data/upload` for saved public logos |
| `/usr/local/sbin/authwave-nginx` | Root-owned copy of the certificate publishing helper |
| `/usr/local/lib/authwave/service/` | Root-owned standalone PHP service classes used by installed helpers |
| `/etc/letsencrypt/renewal-hooks/deploy/authwave-nginx` | Symlink to the installed publishing helper |
| `/etc/nginx/authwave-tls/` | Root-owned certificate snapshots readable by the supplied worker group |

It validates nginx's complete configuration before reloading, and removes newly
created links if validation or reload fails. It refuses to overwrite existing
files or links with different targets. If an older `authwave-provider` site file
already exists, back it up and move its enabled entry to a different name still
included by nginx (for example `authwave-provider-legacy`) before installing this
one. Its existing exact hostnames will continue using the legacy configuration
while you issue certificates and enable hosts in the shared configuration.
Remove legacy entries only when their replacements are ready. Inspect all
reported conflicts rather than overwriting them blindly.

The checkout, its parent directories and nginx configuration must not be writable
by the PHP-FPM or nginx worker users. Those users need read/traverse access to
the provider and its static assets; configure application runtime write access
separately. Host entries are written by the root helper, not by PHP. This matters
because nginx loads repository configuration with the master process's privileges.

The socket's own permissions must allow nginx workers to connect. Its pool must
also allow the provider's real checkout path in any PHP `open_basedir` settings.

Uploaded logos are saved under `data/upload/` and displayed through
`/data/upload/...` URLs. The installer links only that public directory into
`www/data/upload`; it does not publish other application data. This works for
the shared provider and any separate admin site using the same `www` root.
Existing links resolving to the same upload directory are retained; conflicting
files or directories are never overwritten. Keep `data/upload` writable by the
PHP-FPM user, and rebuild this link if a deployment replaces the generated `www`
directory. Rerunning the nginx installer repairs a missing link without changing
upload ownership or modifying existing logos.

There is no `AUTHWAVE_ROOT` environment variable to maintain. Rerun installation
from the checkout after changing `bin/authwave-nginx` to refresh its installed
copy. To move the checkout or change PHP versions, first update the corresponding
symlink deliberately, then rerun installation with the new socket, validate and
reload nginx. Preserve the generated `hosts/*.conf` files when moving deployments.

## Automatic issuance from the admin console

After installing nginx, install the [provisioning worker](../provisioning/README.md):

```sh
sudo ./bin/authwave-provision install --email YOUR-ACME-CONTACT-EMAIL
```

NSD must first be rebuilt with the current service files. Thereafter, saving a
public deployment queues DNS checks, certificate issuance and nginx activation.
The console shows queued, waiting, retrying, failed and ready statuses. Existing
deployments can be saved again or queued with `authwave-provision enqueue <hostname>`.
The worker uses dedicated certificate lineages and passes their paths to the
publishing helper. The steps below are optional manual diagnostics, not the
normal per-deployment workflow.

## Manual issuance and hostname activation

First configure delegation and provision its DNS zone, following
[`../nsd/README.md`](../nsd/README.md). Install the DNS-01 hook from the repository
root as described there:

```sh
sudo install -o root -g root -m 0755 bin/authwave-certbot /usr/local/sbin/authwave-certbot
```

Test DNS-01 issuance with `--dry-run` first. Then issue the real certificate,
using a certificate name that equals the provider hostname:

```sh
sudo certbot certonly --manual --preferred-challenges dns \
  --manual-auth-hook '/usr/local/sbin/authwave-certbot auth' \
  --manual-cleanup-hook '/usr/local/sbin/authwave-certbot cleanup' \
  --non-interactive --agree-tos --email YOUR-ACME-CONTACT-EMAIL \
  --cert-name login.example.com -d login.example.com

sudo /usr/local/sbin/authwave-nginx enable login.example.com
```

Replace the contact email and hostname. The publishing helper:

1. Reads `/etc/letsencrypt/live/<hostname>/fullchain.pem` and `privkey.pem`.
2. Checks hostname coverage, expiration and that the private key matches.
3. Creates an immutable certificate/key snapshot under `/etc/nginx/authwave-tls/`,
   owned by root with directory mode `0750` and file mode `0640` for the configured
   nginx worker group. Certbot's own permissions are unchanged.
4. Atomically writes `service/nginx/hosts/<hostname>.conf`, containing a single
   mapping from the hostname to the snapshot directory name.
5. Runs `nginx -t` and reloads nginx, restoring the previous mapping on failure.

The generated host entries are local deployment state and ignored by Git. Back
up the entire directory and preserve it across releases; `git clean -fdx` would
remove these files. Exceptionally long hostnames use a shortened filename with a
hash suffix to fit filesystem limits.
Certificate snapshots and private keys stay outside the repository. Older
snapshots are retained for workers draining after a reload; an operator may
remove unreferenced snapshots after those workers have exited.

The shared server does not load arbitrary SNI strings as filesystem paths: only
values in the generated hostname allowlist select certificates. Unknown valid
hostnames fail the TLS handshake or get an empty HTTP response. An HTTP Host
that differs from the enabled TLS identity receives status 421.

Existing exact `server_name` entries elsewhere in nginx take precedence over
the shared server's regex. Remove obsolete enabled site entries for hostnames
you are migrating to the shared provider after publishing their certificates;
validate and reload nginx, then test those hostnames. Other sites can remain as
they are. Before removing a legacy HTTP challenge location, also migrate any
existing HTTP-01 certificate renewal configuration to DNS-01 and verify its
renewal dry run; installing the DNS hook does not change existing lineages.
The supplied configuration listens on IPv4, matching the current DNS service.
Add IPv6 listeners through a reviewed configuration change before publishing
AAAA records.

## Renewals and removal

The installed Certbot deploy hook refreshes certificates for already enabled
hosts in `RENEWED_DOMAINS`, using `RENEWED_LINEAGE`. Unrelated certificates and
wildcard identifiers are skipped. The provisioning worker enables new hostnames
after issuing their certificates. For manually issued certificates, use `enable`
once as above. Thereafter:

```sh
sudo systemctl enable --now certbot.timer
sudo certbot renew --cert-name login.example.com --dry-run
```

Certbot normally skips deploy hooks during a dry run. To test that hook as well,
add `--run-deploy-hooks`; Certbot uses the active certificate for the deploy hook.
Keep the DNS service, installed DNS-01 hook, repository symlink and publishing
helper available for unattended renewals.

Disable a hostname with:

```sh
sudo /usr/local/sbin/authwave-nginx disable login.example.com
```

This removes its nginx mapping and reloads. It retains certificate snapshots,
the Certbot lineage and the DNS zone. Remove those separately when no remaining
deployment uses the hostname. With the provisioning worker installed, deleting
the last deployment using a host automatically queues nginx disablement and DNS
removal. Work runs outside the web request.

## Additional configuration and validation

Files in `conf.d/*.conf` are included inside the shared HTTPS server block. Keep
configuration changes in the repository and validate/reload nginx after deploying
them. Those snippets must contain server-context directives, not `map` or
`server` blocks. `hosts/*.conf` contains map entries only and is maintained by
the helper; it is not a directory of separate virtual hosts.

Variable-based certificates work on nginx 1.15.9 and later, but are loaded for
each handshake by default. On nginx 1.27.4 or later, a `conf.d` snippet may enable
`ssl_certificate_cache` if needed. Reloads still pick up refreshed hostname maps.
For exceptionally long hostname entries, nginx may ask you to increase
`map_hash_bucket_size` in the main `http` configuration; `nginx -t` reports this
before an entry is activated.

Run the integration tests from the repository root:

```sh
docker build -t authwave-nginx-test test/nginx
docker run --rm -v "$PWD:/repo:ro" authwave-nginx-test
```

They run real nginx in an isolated container with no published ports, using a
checkout location containing spaces, self-signed test certificates and a test
FastCGI responder. Production services and files are not touched.
