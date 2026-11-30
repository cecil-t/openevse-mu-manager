# Home-screen widget

A small read-only HTML card page, and a JSON feed, for a phone home-screen widget, or any program that can
open or fetch a web address. Both work from anywhere the site is reachable, with no login and no VPN, and
they share the same widget key.

`https://your-site/widget/card.php?k=<widget key>`

`https://your-site/widget/feed.php?k=<widget key>`

## Card page

`widget/card.php` is the page to point a home-screen widget at. It is server-rendered HTML (it does not need
JavaScript). It uses the same MU Manager look (Arial, a calm light background, the OpenEVSE title, and a green name band on each card) and shows
one card per charger: kW (or amps) in teal when charging, with a plug icon when a vehicle is connected, and for every other state the same status label and colours the MU Manager dashboard uses (Ready, Not Charging, Sleeping, Disabled, Paused, Connection Error, and the fault names), with a plug icon when a vehicle is connected. An amber question mark is shown when there is no recent data. A footer line summarizes only the chargers
on the widget. The updated time (when shown) sits in the upper left, and the OpenEVSE title is centered, so the top-right corner stays clear of a screenshot-widget refresh button. The title is a plain link to the MU Manager home page (the site address, with a trailing slash) and does not include the widget key.

Each card shows the exact MU Manager unit name, unless you set a custom name in the options. Open the address in a browser to change options (title, summary, updated time, kW or amps, smaller text,
columns and rows, and, under each load group, a checkbox and an optional custom name per charger). Submit the form; the choices (including custom names) are saved with that widget key, so each link can have its
own names and options, and MU Manager unit names are never changed. The address with just the key is enough
to paste into the widget app. Set `opts=0` (or choose "Hide this panel") so the
widget shows only the cards. Add `&opts=1` to the end of the widget link's querystring if you need the panel back. The columns × rows size is a fixed widget container sized like a Samsung One UI launcher widget (each cell about 5:6, so 4×2 is 5:3). It fits the viewport while keeping that aspect ratio and never changes when a charger is turned off or the title or summary is hidden. If fewer chargers are shown than the grid holds, the cards use fewer columns so they get wider (for example, five chargers in a 4×2 widget use three columns); card height stays based on the number of rows, and the container size does not change. At most that many chargers are shown so they stay
readable. The first N selected are used, and the options panel (and the summary, when some are left off)
says so. A blank custom name uses the unit name; custom names are stored with the widget key, not with the charger (max 15 characters, enough for two lines on the narrowest 6-column card on a 412px-wide phone). The page works without JavaScript; a small script only disables extra charger checkboxes once the
cap is reached.


## Make a key

Settings > Users > Widget feed > Make a new widget key. Copy the address into the widget. The address stays on
that page so you can copy it again later, the same way as a view-only link: a hash and an encrypted copy are kept
(`openevse.db`, table `widget_keys`, made by `collector/setup_auth.php` or on first use). Turning a key off stops
it at once. The widget key is separate from the view-only link and opens only the card page and the JSON feed.

Keys made before the encrypted copy was stored still work, but Settings cannot show their address again.

## What it sends

Only what a widget shows: each unit's id, name, a short label, status, kW, amps and plugged-in flag, plus totals and
a one-line summary. No addresses, logins, settings, history or controls. It is GET (and HEAD) only, needs `https`,
sets no cookie, never redirects, and answers `403` with the same message for a missing, wrong or turned-off key.
`Cache-Control: no-store`, `Referrer-Policy: no-referrer` and `X-Robots-Tag: noindex` are sent.

```json
{"ok":true,"stale":false,"age_s":3,"updated":"5:15 PM","time":1795900000,"charging":1,"plugged_idle":1,"unknown":0,"kw":11.1,
 "summary":"1 charging, 11.1 kW \u00b7 2 plugged in",
 "units":[{"id":1,"name":"Site: Unit 1","label":"Unit 1","status":"charging","display":"11.1","amps":46.3,"kw":11.1,"plugged":true}],
 "u":{"u1":{"id":1,"name":"Site: Unit 1","label":"Unit 1","status":"charging","display":"11.1","amps":46.3,"kw":11.1,"plugged":true}}}
```

- `units` is the list, by name. `u` is the same units keyed `u<id>`, so a widget can pick one by its id.
- `status` is `charging` (1 A or more), `plugged` (plugged in, not charging), `idle`, or `unknown`.
- In `summary`, "N plugged in" counts every connected vehicle, including the charging ones (`plugged_idle` stays the count of plugged-in, not charging).
- `display` is ready to show: kW with one decimal, a plug symbol, a dash, or `?`.
- `pill` and `pill_cls` are the dashboard status label and colour class (the card uses these for every state except charging, where the kW or amps stay visible, with a plug when a vehicle is connected).
- kW is amps times the volts MU Manager already uses for that unit (the one voltage rule in `volts_lib.php`).

## Where the numbers come from

The load balancer's heartbeat (`loadbalancer/run/heartbeat.json`, rewritten every 5 s), the same source as the home
page. The feed never calls a unit. If the heartbeat, or one unit's check-in, is older than 90 seconds, that unit is
`unknown` (and `stale` is `true` for the whole feed) instead of showing old numbers as live.

Files: `widget/card.php`, `widget/feed.php`, `widget_lib.php` (blocked from the web like the other libraries), the
Home-screen widget section in `settings.php`, and the `widget_keys` table. Test: `php tests/widget_feed_test.php`.

## Android app endpoints

The Android app (a full-screen view of the site plus a native home-screen widget) uses two more pages. Both are
additive: `card.php` and `feed.php` work exactly as before.

- `widget/cards.php?k=<widget key>`: the same gate as `feed.php` (GET or HEAD, `https`, a good key, one `403` answer
  for a missing, wrong or turned-off key). It returns what `card.php` draws, from the key's saved options only:
  `title`, `sum`, `compact`, `metric`, `cols`, `rows`, `card_cols`, `updated`, `sub`, `summary` and `cards` (the
  picked chargers in card order, each with `name` (the custom name or the exact unit name), `status`, `pill`,
  `pill_cls`, `plugged`, and `num` and `unit` while charging). Options in the address are ignored and nothing is saved.
- `widget/pair.php`: gives the app a widget key with no key pasting. It needs the app's logged-in session (the
  WebView's login cookie) and an admin login; view-only links and viewer logins are refused. `GET` returns the CSRF
  value. `POST` needs that value (double-submit, like every form) and an `X-Requested-With: OEMU-App` header; it
  returns the key the app already has if that key still works, otherwise a new key labelled
  `Android app (<phone model>)`. App keys are normal widget keys: they are listed in Settings > Users >
  Home-screen widget and turned off there, and the app's widget options page is `card.php` with that key.

Test: `php tests/widget_app_test.php`.
