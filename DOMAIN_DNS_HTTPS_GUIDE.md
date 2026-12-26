# Domain, DNS and HTTPS guide

Prepared 2026-12-26. **No domain bought, no DNS changed.** Server preparation: SERVER_SETUP_GUIDE.md. E-mail DNS
records (SPF, DKIM, DMARC): EMAIL_PRODUCTION_GUIDE.md §2.

## 1. Choose the address

- One canonical host name, e.g. `cms.example.org` (a subdomain keeps HSTS from affecting the rest of the domain) or
  the root `example.org`. A university subdomain (`cms.<university>.edu.np`) costs nothing if the IT office creates
  the records.
- Registrar: one with two-factor sign-in and at-cost renewals (HOSTING_COST_COMPARISON.md §4). Turn on registrar
  lock and auto-renew; put the renewal date in your calendar.
- **HSTS:** the application sends `Strict-Transport-Security: max-age=63072000; includeSubDomains`. After the first
  visit, browsers refuse plain HTTP for two years on that host **and its subdomains**. Use a host name whose
  subdomains will all be HTTPS (a dedicated `cms.` subdomain is safest).

## 2. DNS records (at the registrar or DNS host)

| Type | Name | Value | Notes |
|---|---|---|---|
| A | `cms` (or `@` for the root) | `<server IPv4>` | TTL 300 s while moving, later 3600 s |
| AAAA | `cms` | `<server IPv6>` | only if the server has IPv6 **and** the provider firewall allows it; otherwise leave it out (a wrong AAAA breaks visitors with IPv6) |
| A / AAAA | `www.cms` (or `www`) | same as above | only if you want the alias; set `SITE_ALIASES=www.cms.example.org` (301 to the canonical name) |
| CAA | `@` | `0 issue "letsencrypt.org"` | optional: only Let's Encrypt may issue certificates for the domain |
| TXT | `@` | `google-site-verification=…` | only when SEO is approved (SEO_PRODUCTION_CHECKLIST.md) |

If DNS is at Cloudflare: set the records to **DNS only** (grey cloud) — the Cloudflare proxy would change client
addresses and certificates, which this setup does not expect (`TRUST_PROXY=1` trusts exactly one proxy: Caddy).

Check from any computer: `nslookup cms.example.org` (or `dig +short cms.example.org A`) shows the server's IPv4.

## 3. Settings on the server (`/etc/conference-cms/production.env`)

```
SITE=cms.example.org                 # without https://; every link, QR code and canonical URL is built from it
SITE_ALIASES=www.cms.example.org     # optional, comma-separated; each redirects 301 to https://SITE
```

`cms.sh up` refuses a placeholder (`*.example.*`), local (`localhost`, `*.local`, `*.test`) or IP address, because
`APP_URL` (= `https://$SITE`) is written permanently into certificates and e-mails. No source code needs editing:
`compose.production.yaml` sets `APP_URL` and `CLIENT_ORIGIN` from `SITE`.

## 4. HTTPS certificate, renewal and redirects

Caddy (pinned 2.11.9, `deploy/production/Caddyfile`) does all of it by itself once DNS points at the server and ports
80/443 are open:
- obtains a Let's Encrypt certificate for `SITE` and every `SITE_ALIASES` name on the first start;
- renews it automatically about 30 days before expiry (certificates are kept in the `cms_caddy-data` volume, so
  restarts do not request new ones);
- redirects `http://` to `https://` (308) for every name; aliases redirect permanently (301) to `https://SITE`.

Check after `cms.sh up`:
```bash
curl -sI http://cms.example.org | head -3            # 308 → https://cms.example.org/
curl -sI https://www.cms.example.org | head -3       # 301 → https://cms.example.org/  (if aliased)
curl -s https://cms.example.org/api/health           # {"ok":true,…} (HTTP 200; 503 when the database is down)
echo | openssl s_client -connect cms.example.org:443 -servername cms.example.org 2>/dev/null | openssl x509 -noout -issuer -enddate
```
If the certificate is not issued: `cms.sh logs https` (common causes: DNS not yet pointing at the server, port 80
closed in the provider firewall, a wrong AAAA record). Let's Encrypt limits repeated failures, so fix the cause before
restarting many times. Expiry monitoring: MONITORING_AND_ALERTING.md §9 (external check, 14 days before).

## 5. Proxies, forwarded headers and trusted hosts

- Caddy is the only proxy. It replaces any `X-Forwarded-For/-Proto/-Host` sent from the internet with the real
  client values; the nginx gateway passes them to PHP; `TRUST_PROXY=1` makes the application trust exactly that one
  hop (client addresses in rate limits and the audit log are real; a client cannot fake its address).
- Host headers are not trusted for links: every absolute URL comes from `APP_URL`, never from the request's `Host`
  or `X-Forwarded-Host` (checked: `Host: evil.example` is not reflected in pages, canonical links or e-mails).
- Do not put another proxy or CDN in front without changing `TRUST_PROXY` to the number of proxies.

## 6. Sessions, CORS and CSRF in production

| Protection | Production behaviour (code) |
|---|---|
| Session cookie | `HttpOnly; Secure; SameSite=Lax; Path=/` (`app/Auth/Session.php`: Secure whenever `NODE_ENV=production`); server-side sessions; the token never reaches JavaScript |
| HTTPS only | start-up refuses `APP_URL`/`CLIENT_ORIGIN` without `https://`; HSTS 2 years; CSP `upgrade-insecure-requests` |
| CORS | same-origin only: the browser app and the API share `https://SITE`; `CLIENT_ORIGINS` is empty on the server, so no other origin gets CORS access |
| CSRF | every state-changing request must carry an `Origin` (or `Referer`) equal to `CLIENT_ORIGIN` (`app/Http/Kernel.php`, `TrustedOrigins.php`); cross-origin writes get 403 (rehearsed); SameSite=Lax as a second layer |
| Clickjacking | `X-Frame-Options: SAMEORIGIN`; CSP `frame-ancestors 'self'` on pages, `'none'` on API answers |

## 7. Canonical URLs and public links

All of these use `https://SITE` automatically: canonical links and the sitemap (only when `SEO_INDEXING=true`),
invitation, password-reset, e-mail-verification and set-password links, ticket and badge QR codes (`/checkin/<token>`,
drawn when requested), certificate QR codes and verification links (`/verify/<token>`), calendar feeds, uploaded
public images (`/files/public/...`, relative to the site), conference pages (`/c/<slug>`).

Two things carry the **old** address and need an action after the move:
1. **Invitations and password-reset e-mails sent from this computer** point to `localhost`: re-send pending
   invitations from the server (Members → resend) and ask people with an open reset to request a new one.
2. **Certificates issued before the move keep the QR code they were issued with** (the PDF is stored). Live has no
   certificates today (the feature is not released there), so none is affected now. If certificates are issued on
   this computer before the move, re-issue them on the server (Certificates → reissue; the old one shows "replaced").

## 8. Changing the domain later

Set the new `SITE`, add the DNS records, `cms.sh up` (Caddy gets the new certificate), keep the old name in
`SITE_ALIASES` for a few months (301 to the new one), re-issue certificates if their QR must show the new name, and
update the Brevo sender domain and webhook URL (EMAIL_PRODUCTION_GUIDE.md).
