# Widget feed

A small read-only JSON page for a phone home-screen widget (for example the Android app KWGT), or any
program that can fetch a web address. It works from anywhere the site is reachable, with no login and no VPN.

`https://your-site/widget/feed.php?k=<widget key>`

## Make a key

Settings > Users > Widget feed > Make a new widget key. Copy the address into the widget. The address stays on
that page so you can copy it again later, the same way as a view-only link: a hash and an encrypted copy are kept
(`openevse.db`, table `widget_keys`, made by `collector/setup_auth.php` or on first use). Turning a key off stops
it at once. The widget key is separate from the view-only link and opens only this page.

Keys made before the encrypted copy was stored still work, but Settings cannot show their address again.

## What it sends

Only what a widget shows: each unit's id, name, a short label, status, kW, amps and plugged-in flag, plus totals and
a one-line summary. No addresses, logins, settings, history or controls. It is GET (and HEAD) only, needs `https`,
sets no cookie, never redirects, and answers `403` with the same message for a missing, wrong or turned-off key.
`Cache-Control: no-store`, `Referrer-Policy: no-referrer` and `X-Robots-Tag: noindex` are sent.

```json
{"ok":true,"stale":false,"age_s":3,"updated":"5:15 PM","time":1795900000,"charging":1,"plugged_idle":1,"unknown":0,"kw":11.1,
 "summary":"1 vehicle charging, 11.1 kW \u00b7 1 plugged in",
 "units":[{"id":1,"name":"Site: Unit 1","label":"Unit 1","status":"charging","display":"11.1","amps":46.3,"kw":11.1,"plugged":true}],
 "u":{"u1":{"id":1,"name":"Site: Unit 1","label":"Unit 1","status":"charging","display":"11.1","amps":46.3,"kw":11.1,"plugged":true}}}
```

- `units` is the list, by name. `u` is the same units keyed `u<id>`, so a widget can pick one by its id.
- `status` is `charging` (1 A or more), `plugged` (plugged in, not charging), `idle`, or `unknown`.
- `display` is ready to show: kW with one decimal, a plug symbol, a dash, or `?`.
- kW is amps times the volts MU Manager already uses for that unit (the one voltage rule in `volts_lib.php`).

## Where the numbers come from

The load balancer's heartbeat (`loadbalancer/run/heartbeat.json`, rewritten every 5 s), the same source as the home
page. The feed never calls a unit. If the heartbeat, or one unit's check-in, is older than 90 seconds, that unit is
`unknown` (and `stale` is `true` for the whole feed) instead of showing old numbers as live.

Files: `widget/feed.php`, `widget_lib.php` (blocked from the web like the other libraries), the Widget feed section in
`settings.php`, and the `widget_keys` table. Test: `php tests/widget_feed_test.php`.
