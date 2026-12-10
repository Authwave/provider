FROM debian:trixie-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends nsd python3 python3-dnspython \
    && rm -rf /var/lib/apt/lists/*

COPY nsd.conf /etc/nsd/nsd.conf
COPY shared.zone /etc/nsd/shared.zone
COPY zone.template /etc/nsd/zone.template
COPY zone.py /usr/local/bin/authwave-zone
COPY entrypoint.sh /usr/local/bin/authwave-nsd-entrypoint
RUN chmod 755 /usr/local/bin/authwave-nsd-entrypoint /usr/local/bin/authwave-zone

EXPOSE 53/udp 53/tcp
ENTRYPOINT ["/usr/local/bin/authwave-nsd-entrypoint"]
