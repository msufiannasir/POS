# Elite POS — DNS & SSL for Custom Domains (Phase 5 infra)

The application layer (Phase 5) is done and tested: `company_domains` table,
`ResolveTenantFromDomain` middleware, add/verify endpoints, auto-subdomain on
signup. What remains is **server infrastructure** — the parts that can't run inside
XAMPP/sandbox. This document + the templates in this folder cover them.

Four layers must agree for `abx.com` to reach a tenant: **DNS → Web server → Laravel → SSL.**

---

## 1. DNS (the client does this, once per custom domain)

Give the client one of these to add at their registrar for `abx.com`:

```
Type: A       Host: @    Value: <your server public IP>
   — or, behind a CDN/LB —
Type: CNAME   Host: @    Value: edge.eliteposapp.com
```

Plus the ownership TXT record we generate (`CompanyDomainController@add`):

```
Type: TXT     Host: @    Value: eliteposapp-verify=<token>
```

Propagation: minutes → a few hours. The onboarding UI should say "waiting for DNS".

## 2. Web server — accept any host, route to one app

Pick ONE:

- **Apache catch-all** (`apache-catchall.conf`) — keeps XAMPP/Apache; one VirtualHost
  with no `ServerName` restriction serves every host. Onboarding a domain becomes a
  DB row only. TLS via certbot (layer 4B).
- **Caddy/Traefik reverse proxy** (`Caddyfile`) — RECOMMENDED. On-demand TLS issues
  certs automatically per domain on first hit. Zero-ops. Put it in front of the app.

## 3. Laravel — already done ✅

`ResolveTenantFromDomain` (registered first in the `web` group) maps the incoming
Host to a verified `company_domains` row and binds the tenant. Safe-by-default: if
the table is missing (pre-migration) it no-ops.

## 4. SSL — pick a model and set `.env` `SSL_MODE`

| Model | `.env` | How certs are obtained | Ops |
|-------|--------|------------------------|-----|
| **Proxy on-demand** (recommended) | `SSL_MODE=proxy` | Caddy/Traefik fetches on first request | none |
| **certbot** (keep Apache) | `SSL_MODE=certbot` + `CERTBOT_EMAIL=...` | `IssueSslCertificateJob` shells out to certbot, reloads Apache | queue worker + certbot installed |

Your own `*.eliteposapp.com` subdomains: one **wildcard cert** (Let's Encrypt DNS-01)
covers all of them — issue once, no per-signup work.

---

## Wiring the verification + SSL jobs

1. **After a client adds a domain**, dispatch verification (e.g. in `CompanyDomainController@add`):
   ```php
   \App\Jobs\VerifyCompanyDomainJob::dispatch($domain->id);
   ```
2. **Poll still-pending domains** — add to `app/Console/Kernel.php@schedule`:
   ```php
   $schedule->call(function () {
       \App\Models\CompanyDomain::whereNull('verified_at')
           ->where('created_at', '>', now()->subHours(48))
           ->each(fn ($d) => \App\Jobs\VerifyCompanyDomainJob::dispatch($d->id));
   })->everyFiveMinutes();
   ```
3. On success `VerifyCompanyDomainJob` marks the domain verified + primary and
   dispatches `IssueSslCertificateJob`, which issues (certbot) or no-ops (proxy).
4. Run a queue worker: `php artisan queue:work` (and `php artisan schedule:work`).

## Local testing without real DNS/SSL (§9.9)

Add to `C:\Windows\System32\drivers\etc\hosts`:
```
127.0.0.1   abx.local
127.0.0.1   xyz.local
```
Add matching verified rows to `company_domains`, then hit `http://abx.local:8890`.
Use the dev-only `POST /company/domains/{id}/force-verify` to mark `.local` domains
verified without DNS. (This is exactly how Phase 5 was tested.)

## `.env` keys introduced
```
PLATFORM_DOMAIN=eliteposapp.com   # base for auto subdomains
SSL_MODE=proxy                    # proxy | certbot
CERTBOT_EMAIL=admin@yourco.com    # only if SSL_MODE=certbot
```
