# Provider services

The service configurations live beside the application:

- [`nsd/`](nsd/README.md): Docker-based authoritative DNS and Certbot DNS-01 hooks.
- [`nginx/`](nginx/README.md): shared host nginx configuration, portable installation
  symlinks and certificate publishing.
- [`provisioning/`](provisioning/README.md): persistent deployment queue, automatic
  certificate issuance, nginx activation and admin status.

No checkout location is embedded in these configurations. The nginx setup command
discovers the checkout containing the command and creates `/etc/nginx/authwave`
as its stable alias. That alias also provides the fixed path used by the DNS
helper's sudoers rule. Follow the nginx setup instructions before enabling PHP
DNS provisioning, or create that alias manually as described in the NSD guide.
For automatic issuance when a deployment is saved, install the provisioning
worker after nginx and NSD; DNS-01 hooks alone do not schedule initial issuance.

## Upgrading from `container/`

The former `container/` directory is now `service/`. If the deployed DNS service
has an untracked `.env` file in the old NSD directory, move it to `service/nsd/`
before recreating the container. Run Compose commands from `service/nsd/`.

The Compose project name remains `authwave-dns`, the container remains
`authwave-dns-nsd-1`, and the `nsd-state` volume is unchanged. Keep that existing
volume; do not use `docker compose down -v` during the upgrade.
