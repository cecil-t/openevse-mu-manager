#!/bin/sh
# Copy a TLS certificate and key into loadbalancer/mosquitto/config/certs/ and
# ask the Mosquitto container to reload them (SIGHUP). Does nothing if the
# files are already the same. Run as root after the source certificate is renewed.
#
#   sudo loadbalancer/tools/mosquitto-cert-sync.sh \
#     --src /path/to/live-certs \
#     --dest /path/to/site/loadbalancer/mosquitto/config/certs
#
# --src is a directory that contains fullchain.pem and privkey.pem
# (or pass --fullchain and --key). --dest defaults to ../mosquitto/config/certs
# relative to this script. --container defaults to openevse-mosquitto (or
# ${OEV_NAME}-mosquitto if OEV_NAME is set).
#
# The script never prints the key. It checks that the key matches the certificate
# before replacing the copy. Destination files are owner 1883, mode 600.
set -u

SRC=""; DEST=""; FULL=""; KEY=""
CONTAINER="${OEV_NAME:+${OEV_NAME}-}mosquitto"
[ "$CONTAINER" = "mosquitto" ] && CONTAINER=openevse-mosquitto
DOCKER="${OEV_DOCKER:-docker}"
HERE=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
DEST=$(CDPATH= cd -- "$HERE/../mosquitto/config/certs" && pwd)

log() { if command -v logger >/dev/null 2>&1; then logger -t mosquitto-cert-sync "$*"; else echo "$*"; fi; }

while [ $# -gt 0 ]; do
	case "$1" in
		--src) SRC=$2; shift 2 ;;
		--dest) DEST=$2; shift 2 ;;
		--fullchain) FULL=$2; shift 2 ;;
		--key) KEY=$2; shift 2 ;;
		--container) CONTAINER=$2; shift 2 ;;
		--docker) DOCKER=$2; shift 2 ;;
		-h|--help) sed -n '2,18p' "$0"; exit 0 ;;
		*) echo "unknown option: $1" >&2; exit 2 ;;
	esac
done

if [ -z "$FULL" ] || [ -z "$KEY" ]; then
	[ -n "$SRC" ] || { echo "pass --src DIR, or --fullchain and --key" >&2; exit 2; }
	FULL=$SRC/fullchain.pem
	KEY=$SRC/privkey.pem
fi
[ -r "$FULL" ] && [ -r "$KEY" ] || { log "source cert or key is not readable, nothing done"; exit 1; }
mkdir -p "$DEST" || { log "cannot create $DEST"; exit 1; }

# The key must match the certificate
a=$(openssl x509 -in "$FULL" -noout -pubkey 2>/dev/null | sha256sum)
b=$(openssl pkey -in "$KEY" -pubout 2>/dev/null | sha256sum)
[ -n "$a" ] && [ "$a" = "$b" ] || { log "key does not match certificate, nothing done"; exit 1; }

if [ -f "$DEST/fullchain.pem" ] && [ -f "$DEST/privkey.pem" ] \
	&& cmp -s "$FULL" "$DEST/fullchain.pem" && cmp -s "$KEY" "$DEST/privkey.pem"; then
	exit 0
fi

umask 077
cp "$FULL" "$DEST/.fullchain.new" && cp "$KEY" "$DEST/.privkey.new" || { log "copy failed"; rm -f "$DEST"/.*.new; exit 1; }
chown 1883:1883 "$DEST/.fullchain.new" "$DEST/.privkey.new"
chmod 600 "$DEST/.fullchain.new" "$DEST/.privkey.new"
mv -f "$DEST/.privkey.new" "$DEST/privkey.pem" && mv -f "$DEST/.fullchain.new" "$DEST/fullchain.pem"
if "$DOCKER" kill -s HUP "$CONTAINER" >/dev/null 2>&1; then
	log "cert copy refreshed, sent SIGHUP to $CONTAINER"
else
	log "cert copy refreshed but SIGHUP to $CONTAINER failed (restart it manually)"
	exit 1
fi
