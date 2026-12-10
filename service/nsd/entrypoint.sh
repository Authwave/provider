#!/bin/sh
set -eu

mkdir -p /run/nsd /var/lib/nsd
chown nsd:nsd /run/nsd /var/lib/nsd
# A container may restart after an unclean exit; neither file is persistent state.
rm -f /run/nsd/control.sock /run/nsd/nsd.pid
nsd-checkconf /etc/nsd/nsd.conf
# Materialise existing registrations before NSD reads its persistent zone list.
# This also migrates volumes created by the former shared-zone configuration.
/usr/local/bin/authwave-zone prepare
exec nsd -d -c /etc/nsd/nsd.conf
