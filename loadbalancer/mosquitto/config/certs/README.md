# Mosquitto TLS certificates

These files are site-specific and are not in the repository (see `.gitignore`).

To turn on MQTT over TLS (MQTTS) for v5 units:

1. Put the certificate and private key here as `fullchain.pem` and `privkey.pem`.
   They must be readable by uid 1883 (the Mosquitto container user), mode 600.
   A Let's Encrypt (or other public) certificate for the host name the units will
   connect to is the usual choice. Self-signed certificates work only if you turn
   off certificate checking on the units, which this site does not do.
2. Uncomment the `listener 8883` block in `../mosquitto.conf`.
3. Recreate the Mosquitto container: from `loadbalancer/`, `sudo docker compose up -d`.
4. In `loadbalancer/.env`, set `MQTT_HOST` to that host name and `MQTT_TLS_PORT` to
   the port the units should use (8883 if they can reach this server on 8883, or
   the router port you forward to 8883). Then put a v5 unit in a load group, or
   run MQTT setup again, so it is given MQTTS. 2.x units always use plain MQTT
   on 1883.

`docker-compose.yml` already publishes 8883 on `MQTT_BIND`. Never forward port 1883.

To refresh the copy after the certificate is renewed, run
`loadbalancer/tools/mosquitto-cert-sync.sh` (see that script's comments), and
schedule it to run after each renewal.
