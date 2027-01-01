# Distributed Control Plane & Remote Site Runtimes

This guide explains how to deploy **iikiti** in a **Control Plane + Remote Site Runtimes** topology so each site runs in its own isolated execution environment with its own PostgreSQL database, credentials, file storage, and process/server boundary—while remaining centrally managed by the Global Application Admin.

> **Security Principle:** Because iikiti plugins are full Symfony bundles running inside the PHP process ([`plugin-security.md`](plugin-security.md)), **in-process PHP wrappers cannot stop malicious or compromised PHP code**. Hard isolation is enforced **outside PHP** at the OS/container, database-role, network, and filesystem layers.

---

## Architecture Overview

| Role (`APPLICATION_ROLE`) | Purpose | Owns |
| --- | --- | --- |
| `control_plane` *(recommended default)* | Global Application Admin UI & API | Fleet registry (`cp_site_runtimes`), database configs (`cp_site_database_configs`), global settings, plugin policies, SSO handoff authorization, global audit log |
| `site_runtime` | Isolated single-site web server / container | One site's PostgreSQL DB & credentials (`CONTROL_PLANE_SITE_ID`, `site_{id}_*` tables without `site_id`), one site's asset storage, read-only `runtime_projected_settings`, local site traffic |
| `api` | Standalone single-site monolithic mode | Single site only; creating a 2nd+ site is blocked by `MultiSiteControlPlaneGuard` unless running in `control_plane` mode (existing multi-site installs remain readable/manageable until migrated) |
| `consumer` | Edge/public rendering proxy | Stateless frontend rendering |

### Site-Prefixed Tables (`site_{id}_*`) & End-to-End Site Lifecycle API

- Site-scoped tables use the `site_{id}_*` prefix convention (`#[SiteScopedTable]`, `SiteTableRegistry`, `DatabaseTableNameResolver::resolveSiteTable()`, `ObjectLookupViewBuilder::buildSiteCreateSql()`, `SitePartitionManager::ensureSiteTableQuarterPartition()`) with no `site_id` column.
- Set `CONTROL_PLANE_SITE_ID=<SITE_ID>` on `site_runtime` processes so `SchemaListener` prefixes `#[SiteScopedTable]` metadata deterministically at container compile time.
- Configure `CONTROL_PLANE_ALLOWED_DB_HOSTS` (together with `CONTROL_PLANE_ALLOW_PRIVATE_NETWORK=true` only on trusted private networks) when using `SiteDatabaseBootstrapper` against internal PostgreSQL hosts.
- End-to-end site management is exposed via `/api/admin/sites` (`GET`, `GET /{id}`, `POST`, `PUT|PATCH /{id}`, `POST /{id}/database/test`, `POST /{id}/provision`, `PUT /{id}/status` for `live`/`disabled`/`maintenance`, and `DELETE /{id}`), alongside the signed `set_site_status` runtime command on `/_cp/runtime/commands`.

---

## 1. Control Plane (Global Admin) Server Setup

### 1.1 Dedicated PostgreSQL Database & Least-Privilege Role

```sql
CREATE ROLE iikiti_cp WITH LOGIN PASSWORD '<STRONG_RANDOM_CP_PASSWORD>' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE iikiti_control_plane OWNER iikiti_cp;
REVOKE CONNECT ON DATABASE iikiti_control_plane FROM PUBLIC;
GRANT CONNECT ON DATABASE iikiti_control_plane TO iikiti_cp;
```

### 1.2 Generate Purpose-Specific Keys

Generate an independent Ed25519 signing keypair for `CONTROL_PLANE_SIGNING_KEYRING` (strictly separate from `BACKUP_SIGNING_KEY` and `INSTANCE_SIGNING_KEY`; see [`application-keys.md`](application-keys.md)):

```sh
php -r '$kp = sodium_crypto_sign_keypair(); echo base64_encode(sodium_crypto_sign_secretkey($kp)).PHP_EOL;'
php bin/console iikiti:security:generate-key   # for SECRETS_KEYRING
```

### 1.3 Configure `.env.local` (`chmod 0600`)

```dotenv
APP_ENV=prod
APPLICATION_ROLE=control_plane
DATABASE_URL=postgresql://iikiti_cp:<STRONG_RANDOM_CP_PASSWORD>@db-cp.internal:5432/iikiti_control_plane

CONTROL_PLANE_SIGNING_KEYRING={"k1":"<BASE64_64BYTE_ED25519_SECRET_KEY>"}
CONTROL_PLANE_SIGNING_ACTIVE_KEY_ID=k1
CONTROL_PLANE_ALLOWED_RUNTIME_HOSTS=site-a.example.com,site-b.example.com
# Set true only if Control Plane reaches runtimes over private VPC / Docker / K8s DNS:
CONTROL_PLANE_ALLOW_PRIVATE_NETWORK=false

SECRETS_KEYRING={"k1":"<BASE64_32BYTE_KEY>"}
SECRETS_ACTIVE_KEY_ID=k1
```

In `APP_ENV=prod`, `ProductionSecretValidator` fails closed if `CONTROL_PLANE_SIGNING_KEYRING`, `CONTROL_PLANE_SIGNING_ACTIVE_KEY_ID`, or `CONTROL_PLANE_ALLOWED_RUNTIME_HOSTS` is missing.

### 1.4 Run Migrations & Reverse Proxy / TLS

```sh
php bin/console doctrine:migrations:migrate --no-interaction
php bin/console cache:warmup --env=prod
```

Configure Nginx or Caddy with HTTPS only:
- Expose `/admin`, `/api/admin/control-plane/*`, `/_cp/control-plane/sso/authorize` to administrators (optionally behind VPN/SSO).
- Optionally restrict `/_cp/control-plane/enroll`, `/_cp/control-plane/runtime/*`, and `/_cp/control-plane/sso/exchange` by source IP allow-list or mTLS in addition to Ed25519 envelope signing.

### 1.5 Workers

Run dedicated Messenger/Scheduler workers for the Control Plane:

```sh
php bin/console messenger:consume async batch_processing --time-limit=3600
```

---

## 2. Per-Site Isolated Runtime Setup — Separate Web Servers / Containers

This is the **strongest isolation model** (VMs, Docker Compose services, Kubernetes pods, or separate hosts).

### 2.1 Dedicated PostgreSQL Database & Role per Site

```sql
CREATE ROLE iikiti_site_a WITH LOGIN PASSWORD '<STRONG_RANDOM_SITE_A_PASSWORD>' NOSUPERUSER NOCREATEDB NOCREATEROLE;
CREATE DATABASE iikiti_site_a OWNER iikiti_site_a;
REVOKE CONNECT ON DATABASE iikiti_site_a FROM PUBLIC;
GRANT CONNECT ON DATABASE iikiti_site_a TO iikiti_site_a;
```

In `pg_hba.conf`, pin each role strictly to its own database and host IP:

```conf
hostssl iikiti_site_a iikiti_site_a <SITE_A_HOST_IP>/32 scram-sha-256
hostssl iikiti_site_b iikiti_site_b <SITE_B_HOST_IP>/32 scram-sha-256
```

**Why Site B cannot use `PDO` / `pg_connect` / `mysqli_` to read Site A's database:**
1. Site A's credentials never exist in Site B's `.env`, memory, or database.
2. PostgreSQL rejects Site B's role from connecting to `iikiti_site_a` (`REVOKE CONNECT ... FROM PUBLIC`).
3. Network/firewall rules restrict DB access strictly to each runtime's own host/subnet.

### 2.2 Site Runtime `.env.local` (`chmod 0600`)

```dotenv
APP_ENV=prod
APPLICATION_ROLE=site_runtime
CONTROL_PLANE_SITE_UUID=<SITE_A_UUID>
DATABASE_URL=postgresql://iikiti_site_a:<STRONG_RANDOM_SITE_A_PASSWORD>@db-host:5432/iikiti_site_a

# Unique per site runtime (encrypts runtime Ed25519/X25519 private keys at rest):
APP_SECRET=<UNIQUE_SITE_A_APP_SECRET>
SECRETS_KEYRING={"k1":"<UNIQUE_SITE_A_BASE64_32BYTE_KEY>"}
SECRETS_ACTIVE_KEY_ID=k1

# Dedicated non-public asset storage (or use iikiti-storage-s3 with a site-scoped bucket/IAM role):
ASSET_STORAGE_DRIVER=local
# Mounted exclusively for Site A:
# /var/lib/iikiti/sites/site-a/digital-assets (chmod 0700)
```

### 2.3 Dedicated Storage & Cache Isolation

- **Filesystem:** Mount only `/var/lib/iikiti/sites/site-a/` into Site A's container/VM (`chmod 0700`). Never mount the parent `/var/lib/iikiti/sites/` directory into a site runtime.
- **Object Storage (S3):** Issue per-site IAM credentials restricted to `arn:aws:s3:::bucket/sites/site-a/*` (or a dedicated bucket per site).
- **Cache/Redis:** Use a separate Redis instance/ACL user or database per site—never share a cache prefix across untrusted site runtimes.

### 2.4 Per-Site Workers & Reconciliation Cron

Run per-site Messenger consumers and schedule `iikiti:runtime:reconcile` every 5 minutes (prunes expired nonces/receipts and reconciles drifted projections):

```cron
*/5 * * * * iikiti-site-a php /srv/iikiti-site-a/bin/console iikiti:runtime:reconcile --env=prod
```

---

## 3. Per-Site Isolated Runtime Setup — Single Server (Hard OS Isolation)

When hosting multiple isolated sites on a **single Linux server**, enforce separation using dedicated Unix users, PHP-FPM pools, systemd hardening, and `hidepid=2`.

### 3.1 Dedicated Unix Users & File Permissions

```sh
sudo useradd --system --home /srv/iikiti/site-a --shell /usr/sbin/nologin iikiti-site-a
sudo useradd --system --home /srv/iikiti/site-b --shell /usr/sbin/nologin iikiti-site-b

sudo chown -R iikiti-site-a:iikiti-site-a /srv/iikiti/site-a /var/lib/iikiti/sites/site-a
sudo chmod 0700 /srv/iikiti/site-a /var/lib/iikiti/sites/site-a
sudo chmod 0600 /srv/iikiti/site-a/.env.local
```

Repeat identically for `site-b` (`iikiti-site-b`). Do **not** put `site-a` and `site-b` in a shared writable group.

### 3.2 Dedicated PHP-FPM Pools

Create `/etc/php/8.4/fpm/pool.d/iikiti-site-a.conf`:

```ini
[iikiti-site-a]
user = iikiti-site-a
group = iikiti-site-a
listen = /run/php/iikiti-site-a.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 10
php_admin_value[open_basedir] = /srv/iikiti/site-a:/var/lib/iikiti/sites/site-a:/tmp/iikiti-site-a
php_admin_value[upload_tmp_dir] = /tmp/iikiti-site-a
php_admin_value[sys_temp_dir] = /tmp/iikiti-site-a
clear_env = yes
```

*(Note: `open_basedir` is defense-in-depth; the primary boundary is the separate Unix user, `0600`/`0700` permissions, and systemd/kernel isolation.)*

### 3.3 Systemd & `/proc` Hardening

Mount `/proc` with `hidepid=2` so one site's Unix user cannot inspect another site's process list or `/proc/<pid>/environ`:

```fstab
proc /proc proc defaults,hidepid=2 0 0
```

For per-site worker units (`/etc/systemd/system/iikiti-site-a-worker.service`), enable:

```ini
[Service]
User=iikiti-site-a
Group=iikiti-site-a
ProtectSystem=strict
ProtectHome=true
PrivateTmp=true
NoNewPrivileges=true
ReadWritePaths=/srv/iikiti/site-a/var /var/lib/iikiti/sites/site-a
```

### 3.4 Reverse Proxy Vhosts (Nginx Example)

Route each site's domain strictly to its own PHP-FPM socket:

```nginx
server {
    listen 443 ssl http2;
    server_name site-a.example.com;
    root /srv/iikiti/site-a/public;

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/iikiti-site-a.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

---

## 4. Enrollment, Migration, Verification & Operations Runbooks

### 4.1 Enroll a New Remote Site Runtime

1. **On Control Plane** (requires Global Admin + Sudo Mode, or CLI):
   ```sh
   php bin/console iikiti:control-plane:enroll-token <SITE_ID>
   ```
   *(Or `POST /api/admin/control-plane/sites/{siteId}/enroll-token`.)*
2. **On Site Runtime:**
   ```sh
   php bin/console doctrine:migrations:migrate --no-interaction
   php bin/console iikiti:runtime:enroll https://control-plane.example.com \
     --token=<SINGLE_USE_TOKEN> \
     --base-url=https://site-a.example.com
   ```
   Add `--allow-private` only when enrolling over private VPC/container networks.

### 4.2 Migrate an Existing Local Site to a Remote Runtime

1. Extract the local site into a sealed, signed bundle via `SiteExtractionService` (see [`site-extraction.md`](site-extraction.md)).
2. Validate and adopt the bundle on the freshly provisioned Site Runtime (`iikiti:site:adopt`).
3. Enroll the runtime using the preserved `site_uuid` (`iikiti:runtime:enroll`).
4. Flip the Control Plane `Site` record to `site_deployment_mode = 'remote_runtime'`.
5. Verify traffic and Federated SSO (`/_cp/sso/start` -> Control Plane -> `/_cp/sso/redeem`) before archiving local site data.

### 4.3 Cross-Site Isolation Verification Checklist

Run these checks from **Site B's** Unix user/container to confirm hard isolation:
- [ ] `psql "$SITE_B_DATABASE_URL" -d iikiti_site_a -c "SELECT 1"` **fails** with permission denied.
- [ ] `cat /srv/iikiti/site-a/.env.local` **fails** with permission denied / not found.
- [ ] `ls /var/lib/iikiti/sites/site-a` **fails** with permission denied / not found.
- [ ] `curl -X POST https://site-b.example.com/api/sites` returns **403** (`RuntimeModeGuardSubscriber`).
- [ ] `curl -X PUT https://site-b.example.com/api/admin/settings/application/core` returns **403**.
- [ ] `curl -X POST https://site-b.example.com/api/admin/plugins/install` returns **403** (when `plugin_policy_mode=managed`).
- [ ] Replaying a signed `/_cp/runtime/*` request with the same nonce returns **401**.
- [ ] `GET /_cp/runtime/health` (signed by Control Plane) returns `status: "healthy"` and zero storage warnings.

### 4.4 Key Rotation & Revocation

- **Control Plane Signing Keyring Rotation:** Add new key `k2` to `CONTROL_PLANE_SIGNING_KEYRING` while keeping `k1`, switch `CONTROL_PLANE_SIGNING_ACTIVE_KEY_ID=k2`, propagate `k2`'s public key to runtimes' `control_plane_public_keys_json`, then remove `k1` after all runtimes recognize `k2`.
- **Runtime Private Key Vault Rotation:** Rotate `SECRETS_KEYRING` and run `php bin/console iikiti:security:keys:rotate` (invokes `RuntimeKeyVault::rotate()`).
- **Revoking a Compromised Runtime:** Run `POST /api/admin/control-plane/runtimes/{id}/revoke` (Global Admin + Sudo Mode) to immediately reject all signed requests and stop command/SSO issuance for that runtime.
