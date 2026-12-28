# Railway Deployment, Additive Migration & Rollback Guide (Canadian Invoicing SaaS V1)

This build preserves full compatibility with the existing Railway SolidInvoice 3.1.4 wrapper deployment (`INAPP-Mobile/solidinvoice`):

- **Persistent volume:** `/etc/solidinvoice` (`SOLIDINVOICE_CONFIG_DIR`, `.railway-installed` marker, Symfony secrets vault, and symlinked `/app/var/exports`)
- **Database:** Existing private Railway PostgreSQL service (`79063be5-60ae-4252-a96a-c79d062c7b10`) over Railway's private network (`PG_HOST` / `PG_PASSWORD`, never exposed publicly)
- **Healthcheck:** `GET /health` -> `200 OK` (unauthenticated, handled by `Caddyfile`)
- **Port:** Automatically honors Railway's injected `$PORT`

---

## Required & Recommended Environment Variables

### Existing Railway Variables (Preserve — Do Not Overwrite)
- `PG_HOST`: Private hostname of PostgreSQL service (`${{postgres.RAILWAY_PRIVATE_DOMAIN}}`)
- `PG_PASSWORD`: Existing PostgreSQL password (`${{postgres.POSTGRES_PASSWORD}}`)
- `ADMIN_PASSWORD`: Existing admin password (used only on fresh installs without `.railway-installed`)

### New / Canadian SaaS V1 Variables
| Variable | Default | Purpose |
| --- | --- | --- |
| `SOLIDINVOICE_LOCALE` | `fr` | Default application language (`fr` or `en`) |
| `SOLIDINVOICE_DEFAULT_TIMEZONE` | `America/Toronto` | Default timezone for new company workspaces |
| `SOLIDINVOICE_ALLOW_REGISTRATION` | `false` | Keeps public self-registration disabled for private beta (invitations still work) |
| `SOLIDINVOICE_PLATFORM_OWNERS` | `""` | **Required for `/platform/access`**: comma-separated platform-owner email(s), e.g. `owner@yourdomain.ca` |
| `SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT` | `1` | Enforces 12-month manual commercial access (`pending` / `active` / `expired` / `suspended`) server-side |
| `SOLIDINVOICE_PAYMENT_LINK_URL` | `""` | Optional external Stripe Payment Link URL (leave empty until live links are ready) |
| `SOLIDINVOICE_MAILER_DSN` | `null://null` | Production SMTP DSN (e.g. `smtp://user:pass@smtp.provider.com:587`) |
| `SOLIDINVOICE_MAILER_SENDER` | `SolidInvoice <no-reply@solidinvoice.co>` | Default From header for outbound emails |

---

## Staging Deployment Procedure (Recommended First)

1. Create an isolated **staging** environment in Railway project `549648bc-be1b-488b-9d39-928ead7935ec` (do not target production `f3172cf3-1751-4a13-901d-c1a810261f45` first).
2. Point the staging service to branch `canadian-invoicing-v1` with **Dockerfile path**: `Dockerfile.railway`.
3. Attach a dedicated staging PostgreSQL service and persistent volume mounted at `/etc/solidinvoice`.
4. Set `SOLIDINVOICE_PLATFORM_OWNERS`, `SOLIDINVOICE_MAILER_DSN` (use a sandbox/Mailpit SMTP for staging), `SOLIDINVOICE_LOCALE=fr`, `SOLIDINVOICE_ALLOW_REGISTRATION=false`, `SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT=1`.
5. Deploy and verify:
   - `GET /health` returns `200 OK`
   - Login renders in French with FR/EN switcher
   - Company creation uses CAD only
   - Québec TPS 5% + TVQ 9.975% preset, PDF download in FR and EN, Interac instructions, cross-company isolation, and restart persistence all pass.

---

## Production Cutover Procedure (Zero Data Reset)

1. **Take a PostgreSQL backup first** inside Railway's private network (or via Railway DB snapshot) before deploying:
   ```bash
   pg_dump "$SOLIDINVOICE_DATABASE_URL" --format=custom --file="solidinvoice-pre-v1-$(date +%Y%m%d-%H%M%S).dump"
   ```
2. **Preserve all existing secrets, `PG_*` variables, and the `/etc/solidinvoice` volume** on service `3967facc-461a-4265-a9c6-0deb64f713ab`.
3. Add the new variables (`SOLIDINVOICE_PLATFORM_OWNERS`, `SOLIDINVOICE_LOCALE=fr`, `SOLIDINVOICE_ALLOW_REGISTRATION=false`, `SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT=1`, and your SMTP `SOLIDINVOICE_MAILER_DSN`).
4. Update the service source to this repository branch (`canadian-invoicing-v1`) with **Dockerfile path**: `Dockerfile.railway`.
5. On startup, `/railway-entrypoint.sh`:
   - Detects `/etc/solidinvoice/.railway-installed` and **skips** the installer.
   - Runs additive migration `DoctrineMigrations\Version30104_2`, which adds new nullable columns/tables and marks existing companies as `active` pilot workspaces so no existing business is locked out.
   - Starts FrankenPHP serving `/health` (`200 OK`).

---

## Rollback Procedure

Because `Version30104_2` is strictly **additive** (no existing columns dropped or renamed, no historical invoice values or currencies mutated):

1. **Fast Application Rollback (Zero Downtime / Zero Data Loss):**
   - Redeploy the previous Railway deployment (the official `solidinvoice/solidinvoice:3.1.4` wrapper image).
   - Stock SolidInvoice 3.1.4 safely ignores the extra nullable columns on `clients`, `addresses`, `companies` and the new `products` table.
2. **Optional Schema Rollback (only if you want to remove the new columns/table completely):**
   ```bash
   php /app/bin/console doctrine:migrations:execute 'DoctrineMigrations\Version30104_2' --down --no-interaction
   ```
   Or restore the pre-deployment `pg_dump` backup if needed.
