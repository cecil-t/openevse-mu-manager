# Certificates for https:// units

Inbound HTTPS on a unit is supported but not recommended. Each TLS handshake is expensive on the
ESP32, and a few overlapping handshakes can stall the unit's single loop for seconds. The recommended
setup is a plain `http://` address on the unit, MQTTS, and HTTPS Emoncms.

MU Manager talks to a unit over HTTPS when the unit's Address (Settings > Units) starts with `https://`.
The certificate is **always** checked (no "ignore errors" setting exists). Trust comes from public PEM files here
(this folder is web-blocked by `private/.htaccess`; the load-balancer container reads it through its read-only site mount):

| File | Used for |
|------|----------|
| `<host>_<port>.pem` | that address on a non-443 port (e.g. `192.0.2.120_8443.pem`) |
| `<host>.pem` | that address (`192.0.2.120.pem`, `openevse-unit1.local.pem`); IPv6 colons become `_` |
| `trust.pem` | shared: any number of certificates / CAs pasted one after another |

The most specific file that exists is the only one used for that unit. With no file, only the normal public CAs are
trusted (a unit with a Let's Encrypt certificate and a real host name needs nothing here).
The address in the Address field must be in the certificate: an IP address needs an **IP SAN** (the units' own
self-signed certificates have one), a host name needs a matching DNS SAN.

Put the unit's own (self-signed) certificate here:

    openssl s_client -connect 192.0.2.120:443 </dev/null 2>/dev/null | openssl x509 > 192.0.2.120.pem
    openssl x509 -noout -fingerprint -sha256 -in 192.0.2.120.pem     # compare with what the unit's page shows

The `*.pem` files are site-specific and are not committed (see `private/.gitignore`). They are public certificates,
not secrets, but keep the files readable by the web user (and the coordinator container's user).
A renewed or replaced certificate on a unit needs its file replaced the same way.

Redirects are never followed. If a unit answers 301/302 (for example the unit's own HTTP to HTTPS redirect after a
certificate was loaded on it), MU Manager treats the unit as not answering and shows
"This charger redirected to <Location>. Update its address in Settings." (Settings > Units, the unit page, the home page tag,
Settings > System status, and the usual "stopped answering" email). The Location is only displayed.
