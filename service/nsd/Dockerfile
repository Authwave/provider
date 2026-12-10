FROM debian:trixie-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends nsd php-cli bind9-dnsutils \
    && rm -rf /var/lib/apt/lists/*

COPY nsd/nsd.conf /etc/nsd/nsd.conf
COPY nsd/shared.zone /etc/nsd/shared.zone
COPY nsd/zone.template /etc/nsd/zone.template
COPY php/Runtime.php php/Zone.php /usr/local/lib/authwave/service/
COPY nsd/zone /usr/local/bin/authwave-zone
COPY nsd/entrypoint.sh /usr/local/bin/authwave-nsd-entrypoint
RUN chmod 755 /usr/local/bin/authwave-nsd-entrypoint /usr/local/bin/authwave-zone

EXPOSE 53/udp 53/tcp
ENTRYPOINT ["/usr/local/bin/authwave-nsd-entrypoint"]
