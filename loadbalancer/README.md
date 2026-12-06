# OpenEVSE load balancer (Docker)

Shares one circuit's amps between the chargers in a load group (openevse.db `load_groups`,
`evses.loadgroupid`). Two containers: **mosquitto** (MQTT broker, LAN only) and
**coordinator** (PHP, reuses the site's tagged/retrying RAPI + HTTP helpers).

The four current limits are named in [MQTT_NOTES.md](MQTT_NOTES.md): the unit's own pilot
menu, Max current (`evses.breaker`), the pilot setting saved on the unit, and the temporary
limit the coordinator sets.

## Rules it follows
- Equal share among plugged-in units, capped at Max current (`evses.breaker`) and the unit's
  pilot setting, min 6 A.
- Units with nothing plugged in get the leftover amps up to the fair share (limit / units in
  the group, e.g. 80 / 4 = 20 A), never below 6 A, so the temporary limits always add up to
  the group limit or less. While the units stay powered, the coordinator being down cannot
  overload the circuit. A unit that loses power comes back on its pilot setting.
- Headroom: amps of charging units are read every 5 s (charging units only). A car drawing
  4+ A under its share for 2 min (not in its first 2 min, or 2 min after a raise) is capped
  at draw + 4 A (min 6 A); the spare goes to the other cars, then idle units.
  The cap is lifted when the car draws within 2 A of it for 15 s (others lowered first).
  Max one cut per 5 min, one raise per 30 s per unit, changes under 2 A ignored; raises wait
  5 s after a lower. Those changes are temporary limits (`$SC N V` on WiFi 2.x, a claim on
  v5). After a reboot the unit is back on its pilot setting until the coordinator sets the
  temporary limit again. Tuning: `LB_HR` in lb_core.php.
- Schedules: a unit asleep on its schedule counts as idle even with a car plugged in; when it
  wakes, MQTT reports it and it gets its share (others lowered first). The coordinator never
  sends schedule or sleep commands; every RAPI command passes a whitelist ($SC >= 6, $FD,
  $FE, reads) in lb_core.php.
- Pause (only if cars don't fit at 6 A each): WiFi 2.x `$FD`, resume `$FE`
  (`$FS` isn't used: the schedule timer would wake it). v5: claim
  {"state":"disabled"}, resume is a claim without a state. Neither writes the pilot
  setting. A claim can't go above the pilot setting.
- Tests: `php coordinator/tests.php -v` (split, headroom, second-by-second simulation).
- If cars don't fit at 6 A each, the lowest priority pauses (first plugged in = highest
  priority, unless an optional integer column `evses.lb_priority` is set; lower = first).
- Writes only on change, lowers before raises, confirms each write with a tagged read,
  re-sends when a unit announces "connected" on MQTT (reboot). Every decision is logged.
- Dry run: `LB_DRY_RUN=1` in `.env` (or `dry_run = 1` in `coordinator/lb.ini` when LB_DRY_RUN is blank)
  logs "would set" and never writes. Set 0 to go live, then `docker compose up -d`.

## Layout
- `docker-compose.yml`, `.env` (paths, IDs, port, optional MQTT_HOST / MQTT_TLS_PORT, container name prefix, dry run; no secrets; copy from `env.example`)
- `coordinator/` code + `lb.ini` + `tests.php` (`php coordinator/tests.php`)
- `mosquitto/config/` broker config + ACL (units: only their own `openevse/u<id>/#`;
  coordinator login `lb`: all of `openevse/#`). Optional TLS certs in `mosquitto/config/certs/` (not committed)
- `secrets/` (mode 700, never in backups you share): `mqtt_users.json` (plain logins),
  `coordinator.env`, `mosquitto_passwd` (hashed, owner 1883)
- `run/` coordinator.log, heartbeat.json (every 5 s), state.json (plug-in times)
- `tools/make_logins.php`, `tools/setup_units.php` (one-off unit MQTT setup)
- `.htaccess` deny-all (this folder sits under the web root)

## New install
Done by the main README's setup steps (`setup.sh`, then `docker compose up -d --build` here).
By hand: `cp env.example .env` and edit it, then `sudo -u <web user> php tools/make_logins.php`,
make `secrets/mosquitto_passwd` (owner 1883, mode 600), touch `secrets/reload.flag` (the jobs task
hashes the logins into the broker), `chown -R 1883:1883 mosquitto/data mosquitto/log`, and
`docker compose up -d --build`. Units get MQTT turned on automatically when you put them in a load
group (Settings > Units); `tools/setup_units.php <broker LAN IP> <unit id> ...` is the old one-off way.
Check `run/coordinator.log` and the site's `lbstatus.php`.

Never forward the MQTT port (1883) on the router.

## MQTT over TLS (optional, v5 units)

`docker-compose.yml` publishes 8883 on `MQTT_BIND`. To turn the listener on, put
`fullchain.pem` and `privkey.pem` in `mosquitto/config/certs/` and uncomment the
`listener 8883` block in `mosquitto/config/mosquitto.conf`, then
`sudo docker compose up -d`. See `mosquitto/config/certs/README.md`.

In `.env`, set `MQTT_HOST` to the host name on the certificate and `MQTT_TLS_PORT`
to the port the units should use (8883, or a router port you forward to 8883).
When both are set, MQTT setup for v5 units uses MQTTS to that host and port.
Leave both unset to keep plain MQTT to `MQTT_BIND`:`MQTT_PORT`. 2.x units always
use plain MQTT. After a certificate renewal, run `tools/mosquitto-cert-sync.sh`.

## Day to day
- Status: `<site web address>lbstatus.php` (and the group header on the home page)
- Restart: `docker compose restart coordinator`. Logs: `run/coordinator.log`, `docker logs openevse-mosquitto`
- Dry-run checks without touching units: `php coordinator/coordinator.php --once`
  and `--once --pretend=3,5` (pretend those units have a car plugged in).
