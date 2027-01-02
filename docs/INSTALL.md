# PSA — Installation & Configuration Guide

Deploy your own instance of this PSA on a fresh VPS. This guide covers everything from server provisioning to first login.

---

## HelpDesk Buttons Reports API

1. In `account.helpdeskbuttons.com/api-credentials`, mint a key. Reading reports needs `view-endpoints`, `report-history`, `report-diagnostics` and `view-instant-replay`. Action permissions are optional: the PSA only reads today, each action feature switches on as it ships, and a key without that permission leaves that feature off. Scope it to the intended endpoint groups.
2. As an administrator, paste the key into **Settings → Integrations → Tier2Tickets / HelpDesk Buttons → Reports API** and save. Blank or the mask keeps the stored key; **Clear the stored API key** deletes it, even if a replacement is entered in the same save.
3. Run **Test saved API key** after saving. This makes one read of `/groups`; it does not fetch a report or prove report permissions.
4. Run `php artisan hdb:api-probe --notes=10` in the authorized application environment. It reads recent keyed notes and prints mapping booleans, counts and status codes, never ids or report content. Lists are bounded; `list_incomplete` counts walks that did not reach a null cursor. An incomplete walk cannot prove absence.
5. With a key saved and the integration enabled, the ticket tool reads `GET /reports/{pressID}` after authorizing the captured note and checks every non-null ticket binding. Without a saved key, or with the integration switched off, the tool lists as `unavailable_config`. Every API result is final: there is no second reader and no retry. `report_not_found` means HelpDesk Buttons has no report for this press yet. The result's `source` is always `api`. No report identifiers are persisted. The API supplies normalized diagnostics and the Instant Replay sprite. Sprites over the existing byte or 30 MP ceilings are omitted; smaller images use the existing 1568 px resize path.

## Dormant agreement signing

| Setting / dependency | Requirement |
|---|---|
| dompdf/dompdf | Locked dependency, minimum 3.1.6; install through the normal Composer deployment step. |
| `signing.enabled` | Defaults false (`SIGNING_ENABLED=false`). Keep disabled until Charlie approves the DRAFT client copy and the first send. Proposal acceptance and two-step agreements ship with it. No templates are seeded. |
| Templates | Created by an admin at Settings → Agreement templates (visible only when signing is enabled). Nothing is seeded. A Managed Services agreement template should use two steps with countersign. |
| Copy | Client-facing signing text lives in `lang/en/signing.php` and is marked DRAFT until approved. |
| `signing.token_ttl_days` | Defaults 14 (`SIGNING_TOKEN_TTL_DAYS=14`). |
| Font cache | Renderer creates `storage/app/private/signing-fonts` with mode 0700; application user needs write access. Default DejaVu Sans ships with dompdf. |
| PDF storage | Private local disk under `signing/`; no public filesystem mapping. |
| Change orders | `2026_12_23_000001_add_parent_document_to_signable_documents` adds one nullable column and changes no existing row. Generating one is a service method only: there is no screen for it, and a change order cannot be sent, signed or countersigned yet. The code that applies a final one to billing is in place but nothing reaches it until then. To remove the column while no change order exists, find the migration's batch in `php artisan migrate:status`, then run `php artisan migrate:rollback --path=database/migrations/2026_12_23_000001_add_parent_document_to_signable_documents.php --batch=<that batch>`. |
| Undo an apply | `php artisan signing:restore-billing <document id> --user=<admin id>` puts the profile lines that were there at that document's newest apply back as they were just before it. A line added to the profile since stays, and licence types stored outside the line's own columns are neither checked nor put back. Otherwise it refuses if one of those lines has changed since, or while a later change order is applied; restore the newest document first. A description is compared as text: any edit to it counts as a change, 365 rewritten as 365.0 or an added space included. Numbers in a column of their own are compared by value, so the same number written differently does not count as a change. Rate bands are compared as stored: 12 rewritten as 12.0 inside a band counts as a change, and the restore refuses. |
| Apply billing by hand | `php artisan signing:apply-billing <document id> --user=<admin id>` is for a final agreement or change order whose billing was refused or restored, or was never recorded. The admin named in `--user` runs it themselves; nobody runs it in someone else's name. The first run writes nothing. It prints the last billing run date, the sent date, every value it would change (old and new) and a code. Read the list, then run it again with `--apply-as-printed=<code>`. It brings every line of the recurring profile to its signed values, except what it keeps, so it **overwrites hand edits** to the rate, rate bands, pricing mode and taxable setting of any line, to the quantity of a fixed line, and to the description of a line that is linked to its signed line. A line without that link must already have the signed description, or it refuses. It keeps, and does not list, the cost override, prepaid override, position, licence types and overage settings of a line, and the quantity of a counted line. If anything on the list has moved since it was printed, it refuses and writes nothing. The profile must already have the same lines as the document: add, remove or reword rows on the profile first. The code only shows that the list was printed; it is not a secret. If it refuses with billing_run_due, a billing run is due for the profile; a profile more than one billing cycle behind keeps refusing until billing has caught up. If it refuses with change_unappliable_volume_tiers, the product's volume rate card is no longer the one the client signed. This command will not apply it, and billing stays as it was. Do not change the product's card to make it pass: the card is shared, and every client billed from it would be billed from the old card. A new change order cannot be applied while this one is unapplied, and a final document cannot be voided, so this needs a developer. It refuses with the same code when the change order added a line, or changed a line's rate, rate bands, quantity basis or volume rate card, and the change order has that line as backup storage with no rate bands and no volume rate card while the product has a card now, a card the client never signed. Do not remove the product's card to make it pass: every other client billed from it would lose it. This needs a developer too. |
| Rollback | Before first use only, remove the two columns added to `signable_documents` later, then the tables. The change-order column `parent_document_id` goes first: the Change orders row above has the command. For the other column, find the batch number of `2026_10_28_000001_add_accepted_snapshot_to_signable_documents` in `php artisan migrate:status`. Then `php artisan migrate:rollback --path=database/migrations/2026_10_28_000001_add_accepted_snapshot_to_signable_documents.php --batch=<that batch>` removes the slice 2b `accepted_snapshot_id` column. Without `--batch`, the command only looks at the newest batch, so it removes nothing once a later deploy has run migrations. Then roll back the three migrations that create the signing tables (`2026_10_22_000001` to `2026_10_22_000003`), and revert the signing commits last, because a rollback needs the migration files. After use, preserve signed evidence and obtain an explicit data-retention/rollback decision; do not drop populated tables. |

Agreement terms in this slice are rate cards, not calculated bills. For a backup-storage line that has no tiers of its own while its SKU carries volume tiers, Generate shows the SKU's volume rate card as it is at that moment. When billing is applied, that signed card is written onto the profile line as its own bands with volume pricing; a storage line signed with a flat rate and a product gets that rate as one band. Billing reads a line's own bands before the product's card, so while the line has bands of its own, a later change to the card does not change what it bills. An apply refused with frozen_volume_card_unusable changes no billing line: a tier of a signed card cannot be used, and this needs a developer.

## 1. Prerequisites

Before you begin, you need:

- **Domain name** with DNS pointed to your server (e.g., `psa.yourmsp.com`)
- **SSL certificate** — Cloudflare origin cert or Let's Encrypt
- **Microsoft Entra ID (Azure AD) tenant** — for single sign-on (SSO)

Server requirements:

| Component | Version |
|-----------|---------|
| Ubuntu | 24.04 LTS |
| PHP | 8.3+ |
| Composer | 2.x |
| MariaDB | 10.11+ (or MySQL 8.0+) |
| Nginx | Latest stable |
| ffmpeg | Latest stable (optional) | Speaker-separated call transcription |

---

## 2. Provision a VPS

**Recommended:** Vultr Cloud Compute — but any Ubuntu 24.04 VPS works (DigitalOcean, Hetzner, Linode, etc.).

**Recommended spec:** 1 vCPU, 2 GB RAM, 55 GB NVMe SSD

### Initial server setup

SSH in as root, then:

```bash
# Update packages
apt update && apt upgrade -y

# Create a non-root user
adduser deploy
usermod -aG sudo deploy

# Set up SSH key auth for the new user
mkdir -p /home/deploy/.ssh
cp ~/.ssh/authorized_keys /home/deploy/.ssh/
chown -R deploy:deploy /home/deploy/.ssh
chmod 700 /home/deploy/.ssh
chmod 600 /home/deploy/.ssh/authorized_keys

# Disable password auth
sed -i 's/#PasswordAuthentication yes/PasswordAuthentication no/' /etc/ssh/sshd_config
systemctl restart sshd

# Configure firewall
ufw allow OpenSSH
ufw allow 80
ufw allow 443
ufw enable
```

> **Tip:** If you have a static IP, restrict SSH access: `ufw allow from YOUR_IP to any port 22` instead of `ufw allow OpenSSH`.

From here on, SSH in as `deploy` (or your non-root user).

---

## 3. Install server stack

### PHP 8.3 + extensions

```bash
sudo apt install -y software-properties-common
sudo add-apt-repository ppa:ondrej/php -y
sudo apt update

sudo apt install -y \
    php8.3-fpm \
    php8.3-mbstring \
    php8.3-xml \
    php8.3-curl \
    php8.3-zip \
    php8.3-mysql \
    php8.3-bcmath \
    php8.3-intl \
    php8.3-gd
```

### Composer

```bash
cd /tmp
curl -sS https://getcomposer.org/installer | php
sudo mv composer.phar /usr/local/bin/composer
```

### Nginx

```bash
sudo apt install -y nginx
```

### MariaDB

```bash
sudo apt install -y mariadb-server
sudo mysql_secure_installation
```

During `mysql_secure_installation`: set a root password, remove anonymous users, disallow remote root login, remove test database.

### Create database and user

```bash
sudo mysql -u root -p
```

```sql
CREATE DATABASE soundit_psa CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'soundit_psa'@'localhost' IDENTIFIED BY 'YOUR_SECURE_PASSWORD';
GRANT ALL PRIVILEGES ON soundit_psa.* TO 'soundit_psa'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

---

## 4. Deploy the application

### Clone and install

```bash
sudo mkdir -p /var/www/psa
sudo chown deploy:deploy /var/www/psa

git clone https://github.com/YOUR_ORG/soundit-psa.git /var/www/psa
cd /var/www/psa

composer install --no-dev --optimize-autoloader
```

### Configure environment

```bash
cp .env.example .env
php artisan key:generate
```

Confirm `.env` is listed in `.gitignore` — **never commit your `.env` file**.

Edit `.env` and set the following:

#### Core Laravel

```ini
APP_NAME="Your MSP PSA"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://psa.yourmsp.com
```

> **Important:** `APP_DEBUG=false` in production. Debug mode exposes stack traces and environment variables.

Staff MCP install-link responses use `APP_URL` as the public root, not the MCP
request's host or scheme. Set it to the customer-reachable HTTP(S) application
URL without user information, query or fragment. Schemes are case-insensitive
HTTP or HTTPS and are rebuilt lowercase. Before parsing, the raw configured URL
must contain only printable ASCII bytes `\x21`–`\x7E`: controls, spaces, DEL and
non-ASCII bytes are refused. Configure IDN deployments in punycode. Backslashes
anywhere are refused.

A bracketed host must contain an IPv6 address accepted by PHP
`FILTER_VALIDATE_IP` with `FILTER_FLAG_IPV6`; bracketed IPv4 is refused.
An unbracketed host cannot contain `:` or end in `.` (including ordinary DNS
names and IPv4 addresses). If its last label is all digits or starts with
`0x`/`0X`, the entire
host must pass PHP `FILTER_VALIDATE_IP` with `FILTER_FLAG_IPV4` as a strict
dotted-quad address, without a terminal dot. This refuses short, hex, leading-zero
and out-of-range numeric forms rather than letting a browser reinterpret them.
Other unbracketed hosts must pass `FILTER_VALIDATE_DOMAIN` with
`FILTER_FLAG_HOSTNAME`. An explicit port must be in the range **1–65535**;
port zero is refused. The configured host and port must match the rebuilt ones
exactly: a port must be plain decimal digits with no sign, leading zero or
trailing characters, and an empty port after `:` is refused.

An optional deployment prefix must be normalized: no dot or dot-dot segments,
empty segments or backslashes. A single trailing slash is allowed as the root
separator. Prefix segments use URI path characters or valid percent escapes;
encoded dot/dot-dot segments, slashes and backslashes are refused too. The URL is
rebuilt from the validated parts, preserving the port and prefix. An invalid root
refuses issuance/retrieval without changing the client or returning its credential.
The operator must verify public reachability; syntactic validation is not a
network check. Refresh Laravel's configuration cache after an authorized change.
The MCP verb also requires an operational client (`stage=active` and
`is_active=true`), including when returning an existing link. This does not
change the staff web buttons or revoke existing public setup links. Tool grants
and live link issuance remain separate operator actions.

#### Database

```ini
DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=soundit_psa
DB_USERNAME=soundit_psa
DB_PASSWORD=YOUR_SECURE_PASSWORD
```

#### Session & cache

```ini
SESSION_DRIVER=file
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
CACHE_STORE=file
```

> **Recommended:** Set `SESSION_ENCRYPT=true` in production (the `.env.example` default is `false`).

> **Warning:** Do NOT set `SESSION_DOMAIN` to a wildcard domain (e.g., `.yourmsp.com`). The PSA uses separate session guards for staff (Entra SSO) and portal (email+password). A wildcard domain can cause session conflicts between the two auth systems. Leave `SESSION_DOMAIN` unset (the default) and let Laravel scope sessions to the app's domain automatically.

#### Microsoft SSO (REQUIRED)

```ini
MICROSOFT_CLIENT_ID=your-application-client-id
MICROSOFT_CLIENT_SECRET=your-client-secret
MICROSOFT_TENANT_ID=your-directory-tenant-id
MICROSOFT_REDIRECT_URI=https://psa.yourmsp.com/auth/microsoft/callback
```

> **SECURITY WARNING:** `MICROSOFT_TENANT_ID` is **required**. If omitted, the app defaults to accepting tokens from *any* Microsoft tenant globally. This means anyone with a Microsoft account could log in. Always set this to your organization's tenant ID.

> **Important:** `MICROSOFT_REDIRECT_URI` must exactly match the redirect URI registered in your Azure app registration, including the protocol and path.

#### Other integrations

Scheduled execution of approved actions has no settings switch: it is the optional
`execute_at` parameter an MCP client passes on one of the thirteen scheduling-capable
action tools, under the per-tool token grant (with-approval / without-approval) on the
token page. The request goes to the cockpit and the ordinary Approve admits it for the
requested window; the technician kill switch remains the emergency stop. See
[SCHEDULED-APPROVALS.md](SCHEDULED-APPROVALS.md) for the parameter, its bounds, the
fire-time checks and the stop/drain procedure. Run `php artisan
technician:scheduled-preflight` for read-only clock certification and exhaustive
privacy-safe inventory; the every-minute `technician:scheduled-sweep` must be on the
scheduler (`php artisan schedule:list`).

All other integrations (NinjaRMM, Level RMM, QuickBooks Online, Plivo) are configured via **Settings > Integrations** in the web UI after your first login. No `.env` variables are needed for these.

### Run migrations and cache

```bash
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### Create storage symlink

```bash
php artisan storage:link
```

This creates a symlink from `public/storage` to `storage/app/public`, required for serving user-uploaded files (e.g., profile pictures).

### Set file permissions

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
```

> **Never use `chmod 777`** — this makes files world-readable/writable, including cached config that contains your secrets.

---

## 5. Configure Nginx

Create the site config:

```bash
sudo nano /etc/nginx/sites-available/psa.yourmsp.com
```

Paste the following (replace `psa.yourmsp.com` with your domain and update SSL cert paths):

```nginx
server {
    listen 80;
    server_name psa.yourmsp.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl;
    server_name psa.yourmsp.com;

    # SSL — adjust paths for your certificate
    # Cloudflare origin cert:
    ssl_certificate /etc/ssl/cloudflare/yourmsp.com.pem;
    ssl_certificate_key /etc/ssl/cloudflare/yourmsp.com.key;
    # Or Let's Encrypt (managed by certbot):
    # ssl_certificate /etc/letsencrypt/live/psa.yourmsp.com/fullchain.pem;
    # ssl_certificate_key /etc/letsencrypt/live/psa.yourmsp.com/privkey.pem;

    root /var/www/psa/public;
    index index.php;
    client_max_body_size 25m;  # Required for contract document uploads
    error_page 413 /errors/413.html;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;

        add_header X-Frame-Options "DENY" always;
        add_header X-Content-Type-Options "nosniff" always;
        add_header X-XSS-Protection "1; mode=block" always;
    }

    # Deny access to dotfiles (except .well-known for certbot)
    location ~ /\.(?!well-known).* {
        deny all;
    }

    add_header X-Frame-Options "DENY" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-XSS-Protection "1; mode=block" always;
}
```

Enable the site and test:

```bash
sudo ln -s /etc/nginx/sites-available/psa.yourmsp.com /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl reload nginx
```

### Visitor addresses behind Cloudflare

The app reads the visitor's address from `X-Forwarded-For` only when the
connecting address is a trusted proxy: `127.0.0.1` plus Cloudflare's
published ranges, listed in `config/trustedproxy.php`. It trusts that one
hop only: the address is the right-most `X-Forwarded-For` entry, the one
the proxy appended (limits below). Rate limits keyed by address (guest
throttles, the API token guess limiter, every `throttle:120,1` in
`routes/api.php` (webhooks, MCP, Teams, Tier2Tickets, Huntress), none of
which signs a user in, and the
throttles on signed-in portal pages such as ticket replies and shop orders,
which the throttle keys by address because a portal sign-in is not the
default staff guard)
and the request addresses the app stores (audit
logs, token last-used address, signature evidence) use that visitor
address. Limits keyed by token or key are unchanged, and nginx's own access
log still shows the Cloudflare edge. No nginx `real_ip` setting is needed
for the app. Cloudflare's ranges change rarely; compare the list with
https://www.cloudflare.com/ips-v4 and https://www.cloudflare.com/ips-v6
when upgrading, and run `php artisan config:cache` after any change to the
file.

A request that reaches the origin through this site's Cloudflare edge is
counted under the address that edge appended, not one the caller wrote,
including a request that starts on Cloudflare's network (for example
someone else's Cloudflare Worker fetching the site). The header is cut to
its right-most entry before it is read, so entries to its left are never
used; if that entry equals the connecting address or is not a valid IP, the
address is the connecting address. One limit applies: the app cannot tell
this site's edge from any other Cloudflare address, so a connection that
reaches the origin directly from Cloudflare's network is trusted the same
way and can choose its address. Requests from any address outside
the list keep their connecting address and their `X-Forwarded-For` is
ignored.

With a local reverse proxy on `127.0.0.1` in front of PHP and Cloudflare in
front of that, the one trusted hop is the local proxy, so the address is the
right-most `X-Forwarded-For` entry that proxy delivers. If the proxy appends
or sets the address it received the request from (for nginx,
`proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;` or
`$remote_addr`), that is the Cloudflare edge: visitors behind one edge share
an allowance again, but none can choose an address. A proxy that passes the
header through unchanged (nginx's `proxy_pass` default) keeps the entry
Cloudflare appended for a request that came through Cloudflare, but lets a
caller that reaches the proxy without passing through Cloudflare choose its
address.

### SSL with Let's Encrypt (if not using Cloudflare)

```bash
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d psa.yourmsp.com
```

---

## 6. Configure cron

The Laravel scheduler handles all recurring tasks. Add one crontab entry:

```bash
sudo crontab -e -u www-data
```

Add this line:

```
* * * * * cd /var/www/psa && php artisan schedule:run >> /dev/null 2>&1
```

### What the scheduler runs

These commands execute automatically based on their schedule:

| Command | Schedule | Purpose |
|---------|----------|---------|
| `ninja:sync-devices` | Every 4 hours | Full device sync from NinjaRMM (inventory, hardware detail, status, creates, deletes) — only runs when `ninja_enabled=1` |
| `level:sync-devices` | Every 4 hours | Sync devices from Level RMM (online status updated in real-time via webhooks) — only runs while `level_enabled=1` (the default) |
| `autoelevate:sync-assets` | Hourly | Link AutoElevate computers to PSA assets by hostname within each mapped, operational client (read-only at AutoElevate; never creates assets); a run that gets through its client list then clears the AutoElevate link on assets that are not soft-deleted of clients that are not mapped and operational. Overlap lock 55 minutes. Not started while `autoelevate_enabled` is `0`. While the API key is not configured each run fails before reading or clearing anything. While the shared vendor cooldown is live (after a 429 to Sync now or an earlier run) a run that starts reads nothing and fails; the cooldown is checked at the start of a run and again before each transport retry, so a cooldown that begins mid-run does not stop the first pass over the clients. A client whose read fails with a transport (network) error is read once more after the other clients, with the same 4 s spacing, when 1 to 3 clients failed that way, the run did not stop early, no vendor cooldown is live and the 30-minute deadline has not passed; if that second read succeeds the client is synced and the run does not fail on its account. An HTTP error status is never retried this way (a 429 is retried inside each read, as before). A run that still ends with a failed or skipped client logs one warning `[AutoElevateAssetSync] run incomplete` with counts only (clients total, failed by reason, skipped, stopped-early reason). A failed run logs `[AutoElevateSyncAssets] scheduled run failed` |
| `litsrmm:sync-devices` | Every 4 hours | Sync devices from LITSRMM (Leif IT Solutions RMM) into assets and LITSRMM seats for mapped clients. **Off by default**: runs only once an admin switches on "Sync every 4 hours" under Settings > Integrations > LITSRMM (`litsrmm_sync_schedule_enabled=1`). Once switched on, and while the integration is enabled and configured, it runs even when no active client is mapped: it then syncs no devices, but still clears the LITSRMM link on every asset that is not soft-deleted and that the sync did not retire (with no client mapped and active, that is every such linked asset, including those of soft-deleted clients and those with no client; an asset the sync retired keeps its link, so the same device coming back can reactivate it) and suspends the LITSRMM seats of unmapped clients that are not soft-deleted (#5347); the seats of a soft-deleted client, and of a client still mapped but not active, are left as they are (#5346). A failed run logs `[LitsrmmSyncDevices] scheduled run failed`; the sync's own `[LitsrmmAssetSync]` lines name the client by PSA id. Each run checks its own read: a client whose device list looks short is refused on every run that reads it short, so every such scheduled run fails and logs the refusal, until it is accepted; a transient short read clears when a later read is whole, and a read whose counts, device set (which devices are listed, and which of them retired or half-retired) or releasable links changed is refused with a new code. This includes any read that would leave a client 0 LITSRMM seats, such as a single-device client whose only machine is retired in LITSRMM; a refusal of any rule that would also leave 0 seats says so. Once you have checked the change is real, run `php artisan litsrmm:sync-devices --accept-short-read=<code>` by hand. **A bare client id is rejected; paste the code exactly.** The code shape is `<PSA client id>:<rule>:<listed>:<linked>:<unlisted>:<seats held>:<seats read>:<retired listed>:d<10 hex>`, e.g. `12:b:1:5:4:5:1:0:d0123456789`; the last field is a digest of the device ids the read listed, each marked when listed retired or half-retired, and of every linked asset the accepted run could release: the unlisted links the counts show; for a listed device the read does not list as retired (a half-retired one included), every linked asset carrying its id except the first asset by id that carries it (an asset the sync stamped retired is never in the digest, but it can be that first asset, and then every other one is in); and for a listed retired device, every linked asset carrying its id that is inactive, first or not (an active one is not in the digest). It is a hash: no device id is shown. The run may release fewer of them (it relinks some by serial or hostname), never one the digest leaves out. A read with the same counts but other devices, other retired devices or other releasable links gets another code; a code printed by an earlier release for a read listing a retired or half-retired device, or one whose new digest names a linked asset carrying a listed device id, no longer matches and is refused like any other mismatched code: paste the new one. A code without that last field (the shape before #5785) is rejected: re-run the command without the option and paste the new code. The code ends each refusal message with nothing after it. The command prints each code as a line of its own (a manual run without the option prints it too). A Sync button's message shows the page's line breaks as spaces: each refusal there ends with its code, and only the last refusal's code is the last text of the message; with two or more refused clients every other code is followed by a space and the next refusal (`client N: refused ...`), so copy only the code itself. For a scheduled run (whose output is not kept) the code is in the log as a context field (the default line format and JSON write context; a log format that leaves out context shows no code): `refusal_code` of the `[LitsrmmAssetSync] refusal code for --accept-short-read` record, and `code` of the `client refused: short read` record. It applies to this run only, and only to a refusal with exactly that code, once in that run: a code given twice in one run passes nothing. Nothing marks a code used between runs, so the same code passes again on a later run whose read gives the same code. An accepted empty read (rule a: the read lists none of the client's devices) passes only if a second device list read, made 5 seconds after that client's turn in the run (after every earlier client's reads and writes), lists none of that client's devices either; otherwise the client is refused for that run. A code that passed nothing is listed by PSA client id; besides a code that matched no refusal, that happens when the code was given more than once, when the second read did not confirm an empty read, when the client was then refused as a degraded detail read, when the device list read failed (nothing was examined), or when another code for the same client passed. If a client's changes are rolled back by an error, the run stops with that error and prints no list: the PSA client ids whose codes passed nothing are only in the log record `[LitsrmmAssetSync] for each of these PSA client ids, an --accept-short-read code given for it passed nothing`; the log record lists them. A device whose detail read answers 404 is logged as skipped with the reason `detail_read_not_found` (named `left_before_detail_read` before the #5745 release: update a log filter that used the old name); exactly half of a client's detail reads failing is not a degraded read: each 404 among them is a skip, and each failure other than a 404 is an error that fails the run (as it always is); more than half failing (with a 404 among them) is a degraded read that fails the run. An asset whose LITSRMM device is retired but which another RMM still links (a Tactical agent row counts even when offline) stays active and is reported as skipped on every run, until you resolve it by hand (#5689) |
| `tactical:reconcile-alerts` | Hourly | Resolve PSA alerts whose Tactical alerts have closed — the at-least-once backstop for dropped resolve webhooks (resolves the alert only; does not auto-resolve a linked auto-ticket — only if Tactical configured) |
| `tactical:sync-devices` | Daily at 05:32 | Sync devices from Tactical RMM into `tactical_assets` and hostname-link to assets (only if configured + clients mapped to a Tactical site) |
| `tactical:sync-scripts` | Daily at 05:35 | Sync the script library from Tactical RMM (only if configured) |
| `tactical:sweep-queued-actions` | Every `tactical_offline_queue_sweep_minutes` (default 10 min) | Offline-script queue fallback (only if Tactical configured): run approved actions whose device is back online and expire stale ones. The device-sync hook + resolved-alert webhook are the low-latency triggers; this is the safety net |
| `assets:poll-watched` | Every minute | Asset watch alerts: only while Tactical is enabled AND at least one watch is armed, reads `GET agents/{agent_id}/` for watched agents only (at most `ASSET_WATCH_POLL_MAX_AGENTS`, default 25, per run, each with `ASSET_WATCH_POLL_TIMEOUT_SECONDS`, default 3) and fires watches whose state changed. Writes no asset or `tactical_assets` column |
| `assets:expire-watches` | Every 15 minutes | Mark asset watches past their `expires_at` as expired (a lapsed watch never fires either way) |
| `mesh:sync-licenses` | Daily at 04:30 | Sync license counts from Mesh Email Security. Runs only while Mesh is switched on (`mesh_enabled=1`) AND an API key is stored; see [Mesh Email Security](#mesh-email-security) for what a stored key the PSA does not send logs |
| `mesh:reap-allow-rules` | Hourly | Delete Mesh allow rules past their PSA-recorded expiry (Mesh does not expire them itself). Same gate as `mesh:sync-licenses`: Mesh switched on AND an API key stored |
| `cipp:sync-licenses` | Daily at 04:45 | Sync M365 license counts from CIPP |
| `huntress:sync-licenses` | Daily at 05:00 | Sync EDR/ITDR license counts from Huntress (only if configured) |
| `huntress:reconcile-incidents` | Hourly | Resolve bridged Huntress tickets whose incident was closed/dismissed upstream without a status webhook (only if configured) |
| `huntress:reconcile-escalations` | Hourly | Resolve bridged Huntress escalation tickets whose escalation was resolved upstream without a status webhook (only if configured) |
| `controld:sync-licenses` | Daily at 05:10 | Sync DNS security device counts from Control D (only if switched on (`controld_enabled=1`, the default) + configured + clients mapped) |
| `controld:sync-devices` | Daily at 05:12 | Sync DNS device data from Control D to local assets (only if switched on (`controld_enabled=1`, the default) + configured + clients mapped) |
| `zorus:sync-licenses` | Daily at 05:18 | Sync DNS endpoint counts from Zorus (only if switched on (`zorus_enabled=1`, the default) + configured + clients mapped) |
| `zorus:sync-devices` | Daily at 05:20 | Sync DNS endpoint data from Zorus to local assets (only if switched on (`zorus_enabled=1`, the default) + configured + clients mapped) |
| `contracts:evaluate-rules` | Daily at 05:15 | Evaluate contract assignment rules (reconciliation) |
| `ninja:sync-backup` | Daily at 05:30 | Sync backup storage usage and license counts from NinjaRMM (only if `ninja_enabled=1` and orgs mapped) |
| `screenconnect:count-licenses` | Daily at 05:30 | Count ScreenConnect Access agents per client for license quantities (only if switched on (`screenconnect_enabled=1`; the default is `0`) + configured) |
| `comet:sync-backup` | Daily at 05:40 | Sync backup storage usage and license counts from Comet Backup (only if configured + orgs mapped) |
| `servosity:sync-licenses` | Daily at 05:45 | Sync backup license counts from Servosity (only if switched on (`servosity_enabled=1`, the default) + configured + clients mapped) |
| `servosity:provision-backups` | Hourly | Provision DR backup accounts for assets awaiting Servosity One registration (only if switched on (`servosity_enabled=1`, the default) + configured + an asset has Servosity backup enabled and no DR backup id yet) |
| `appriver:sync-licenses` | Daily at 05:50 | Sync M365 subscription seat counts from AppRiver (only if connected + clients mapped). If AppRiver was connected but its login has dropped, the run is logged under `[AppRiverSync]` and raises (or refreshes) one Alerts Hub alert instead of skipping silently |
| `cipp:sync-contacts` | Daily at 05:55 | Sync M365 users as contacts + mailbox/MFA enrichment from CIPP (only if contact sync enabled + tenants mapped) |
| `cipp:sync-devices` | Daily at 05:59 | Sync Intune devices + Defender state to assets from CIPP (only if device sync enabled + tenants mapped) |
| `assets:refresh-health` | Daily at 06:30 | Recompute cached asset health scores (0-100) and the AI explanation from the overnight-synced signals (RMM, alerts, backup, patch, M365, tickets). Flags: `--no-ai` (deterministic explanation only), `--client=ID`, `--stale-hours=N`, `--limit=N`. |
| `cipp:sync-mcp-catalog` | Weekly Sunday at 06:05 | Sync the dynamic CIPP MCP tool catalog for staff MCP token grants (default off; only runs when CIPP MCP catalog auto-sync is enabled) |
| `carbon:sync-order-status` | Hourly | Read up to 25 hardware requests, with open requests (no stored status, draft, quote or payment_authorized), including failed-read-listed open requests, before paid or partly refunded requests. Paid and partly refunded requests are re-read no sooner than a day after the last successful read, only while less than 90 days old (from the request's created_at); canceled requests are never re-read. Within each status group, requests on the failed-read list sort last, least recently failed first; the others never-checked first, then the oldest checked. A refused reply leaves the request unchanged and unstamped, but records a new failure time on the failed-read list; requires the tenant hardware switch, Carbon live and the client's ordering switch. A read that throws stops that run and puts that request on the failed-read list; a read of it that returns a status takes it off. The list is kept in the default cache store. Before selection, entries expire individually 24 hours after their last failed read and are pruned when their requests are no longer selectable (including recently read settled requests, canceled requests, settled requests at least 90 days old, deleted requests and clients switched off). An expired never-successfully-read request sorts as never-checked again. An unchanged list is not saved. The row itself is unchanged by a failed read; a refused or throwing paid or partly refunded read may be tried again next hourly run, not throttled for a day. No overlapping scheduled runs. |
| `carbon:sync-mcp-catalog` | Daily at 06:07 | Sync the Carbon Connect MCP tool catalogue for staff MCP token grants (only runs while **Offer Carbon tools on MCP** is on and Carbon is signed in) |
| `billing:generate` | Daily at 06:00 | Generate recurring invoices |
| `tickets:close-resolved` | Daily at 06:00 | Auto-close resolved tickets after configured number of days |
| `qbo:sync-invoices --pull-status` | Every 4 hours | Pull payment status from QuickBooks |
| `qbo:sync-invoices --push-drafts` | Every 4 hours | Auto-push draft invoices to QuickBooks (only if enabled in Settings) |
| `qbo:sync-financials` | Daily at 05:40 | Pull bank account balances and recent expenses from QuickBooks (only if connected). Flags: `--balances`, `--expenses`, `--since=YYYY-MM-DD` |
| `stripe:sync-invoices` | Every 4 hours | Push/pull invoices to/from Stripe (if configured). Add `--import` for one-time historical import. `--full` resets incremental marker. `--since=YYYY-MM-DD` overrides start date. |
| `email:subscription-renew` | Every 2 hours | Renew Microsoft Graph webhook subscription |
| `email:poll` | Every 5 minutes | Fallback email poll (catches anything webhooks missed) |
| `email:intake-gauge` | Every 15 minutes | Check unwatched routes, pile-up risk and missing, expired or soon-expiring Graph subscriptions; email admins who have "Email intake alarms" on, and always write a critical log, on each unhealthy transition |
| `integrations:attention-notice` | Hourly | Tell the operator when an integration needs attention: one message with all open problems, by mail to the technician notify address and as a post in the operator Teams chat. Covers the AppRiver, QuickBooks, CIPP MCP and Carbon sign-ins; the daily AppRiver, CIPP, Huntress, Mesh, Control D, Zorus, Comet, Servosity, Printix and QuickBooks financial syncs (50 hours without a success); and the mail poll (2 hours without a successful read). An integration that is switched off or not set up is not reported. Sent at the next check, then every 3 days while anything is open; nothing between 23:00 and 08:00 Pacific. Reads stored state only and calls no vendor except to deliver the message. `--test` sends one message marked as a test on each channel |
| `triage:review-open` | Hourly | AI review of open tickets — assesses conversation state, writes recommendation notes. Only runs if triage auto-review is enabled in Settings. |
| `attachments:clean-orphans` | Daily at 04:00 | Deletes unlinked attachment files older than 24h (orphans from abandoned editor sessions) |
| `prepay:expire` | Daily at 04:10 | Forfeit the unconsumed remainder of expired prepaid-time credits (no-op until a contract sets an expiration policy). Use `--dry-run` to preview, `--contract=ID` to scope. |
| `prepay:check-balances` | Hourly | Check prepay contracts for low balances; trigger alerts / auto-top-ups |
| `integrations:prune-webhooks` | Daily at 04:05 | Delete processed/terminal webhook rows older than 30 days from `tactical_webhooks` and `ninja_webhooks`. Pending rows are never pruned regardless of age. Use `--dry-run` to preview counts without deleting; `--days=N` to override the retention window. |
| `model:prune --model=App\Models\ApiRequestLog` | Daily at 04:10 | Delete `api_request_logs` rows (PSA REST API request and token lifecycle audit) older than 90 days. |
| `briefing:send-daily` | Every minute; fires once per local day at `briefing_time` (default 07:00) | Email each active technician their personalized daily briefing — open tickets, SLA risks, overnight alerts, voicemails, and AI-suggested next actions. Ships dormant; only runs when `briefing_enabled=1`. Per-technician idempotency via the `daily_briefings` table. Use `--dry-run` to preview recipients, `--user=ID` to target one technician. |

**LITSRMM sync run lock (C-58).** The `litsrmm-asset-sync` lock uses the default cache store (`CACHE_STORE`). That store must be shared by every process that can run a sync and must support locks. `file` is fine on one host; `array`, `null`, or `file` across several web nodes is not. `php artisan cache:clear` drops a held lock, so do not run it while a sync is in progress. A sync killed before it finishes (a fatal, a timeout or a killed worker) refuses every Sync button and scheduled run until the lock expires, up to an hour after it was taken. Once you are sure no sync is running, `php artisan tinker --execute="Cache::lock('litsrmm-asset-sync')->forceRelease();"` frees it.

**Ad-hoc maintenance commands** (not scheduled — run manually when needed):

- `php artisan technician:scheduled-drain` — authorized persisted quiesce/wait/recovery; see [scheduled disable/drain](SCHEDULED-APPROVALS.md#disable-and-drain-safely).

| Command | Purpose |
|---------|---------|
| `contract-lines:backfill-v0 [--contract=ID] [--rollback] [--commit]` | Manual, billing-neutral v0 snapshot. Dry-run is the default: lists contract/profile ids, line counts, skip reasons and totals without writes; `--commit` prints the same plan then applies one transaction per contract. Skips inactive profiles, soft-deleted contracts, multiple active profiles, already-backfilled contracts and empty profiles (no completion activity; later runs can backfill once lines exist). Before a production commit, record the deploy backup timestamp and dry-run totals, compare totals with an independent read-only count, and obtain the designated release approver's explicit data-write go. After commit, dry-run must show 0 to write and the drift command must show 0 drift. Rollback: preview with `--rollback`, apply with `--rollback --commit`; removes exactly v0/backfill_v0 lines and activities whose action is `contract_lines_backfilled_v0` (honoring `--contract`). Equivalent unscoped data SQL: `DELETE FROM contract_lines WHERE version = 0 AND source = 'backfill_v0';` then `DELETE FROM contract_activities WHERE action = 'contract_lines_backfilled_v0';`. Prefer the command over hand SQL. Schema rollback: `php artisan migrate:rollback --step=1` drops this table when its migration is the latest; code rollback: revert the merge, with pre-merge main as deploy rollback target. Nothing in this slice reads these rows for billing. |
| `contract-lines:drift [--contract=ID]` | Read-only, unscheduled comparison of active profiles with the newest contract-line version. Contracts with more than one active profile are listed by contract and profile id as skipped and are not compared. Prints ids, changed column names and counts, never values or prices. Exit 0 even when drift is present; inspect output for failure status. A backup-storage line that names a product and has no rate bands on its contract line is listed as changed once its signed billing has been applied (`pricing_tiers` and `pricing_mode`, and `unit_price` where the signed card's first rate differs from the line's): the bands on the profile line hold the price that was signed. Do not remove them to clear the report; the line would then be priced from the product's volume rate card as it is on the day of each run, if it has one. |
| `prepay:reconcile` | Recalculate prepay balances from the transaction ledger. Use `--contract=ID` for a specific contract. |
| `version:refresh` | Re-check update availability (how many commits behind `origin/main`) and print the served commit. **The served commit needs no refresh** — it is read from the git plumbing files on every request and is never cached, so a deploy is reflected immediately. It is not scheduled and `scripts/deploy.sh` does not run it; it is a step of the manual update in [§10 Updating](#10-updating), because the update count is cached for an hour and would otherwise keep listing just-deployed commits as available. Run it by hand whenever you want the count re-checked (it fetches from the remote). |
| `tickets:recalculate-sla` | Recompute ticket SLA deadlines (`response_due_at`, `due_at`) from contract SLA terms. Open tickets only unless `--all`. See "SLA deadline recalculation" below. |

> **Note:** It's safe to have the cron entry active even before you set up any integrations, but not every command waits for its integration to be configured. `autoelevate:sync-assets` runs every hour once the cron entry is active. While the AutoElevate API key is not configured, each run fails before reading or clearing anything and logs `[AutoElevateSyncAssets] scheduled run failed` at error level. The same line is logged for every run that exits non-zero, and it does not say why. With a key saved, a run also fails when it starts during a live vendor cooldown (it reads nothing), when any client's read fails (a read that fails with a transport error is retried once when 1 to 3 clients failed that way, the run did not stop early, no vendor cooldown is live and the 30-minute deadline has not passed, as the `autoelevate:sync-assets` schedule row above says; a retry that succeeds does not fail the run), or when the run stops reading early and skips clients. A key that is saved but wrong or revoked still counts as configured, and its reads fail. So saving a key does not by itself stop the line.

---

## 7. Set up Microsoft Entra ID SSO

### Create an app registration

1. Go to [Azure Portal](https://portal.azure.com/) > **Microsoft Entra ID** > **App registrations** > **New registration**
2. **Name:** `Your MSP PSA` (or any descriptive name)
3. **Supported account types:** Accounts in this organizational directory only (single tenant)
4. **Redirect URI:** Web — `https://psa.yourmsp.com/auth/microsoft/callback`
5. Click **Register**

### Copy credentials to `.env`

- **Application (client) ID** on the Overview page → `MICROSOFT_CLIENT_ID`
- **Directory (tenant) ID** on the Overview page → `MICROSOFT_TENANT_ID`
- Go to **Certificates & secrets** > **New client secret** > copy the Value → `MICROSOFT_CLIENT_SECRET`

> **Important:** Note the client secret expiration date. Set a calendar reminder to rotate it before it expires.

### Configure API permissions

**Delegated permissions** (for SSO login):

1. Go to **API permissions** > **Add a permission**
2. Select **Microsoft Graph** > **Delegated permissions**
3. Add: `openid`, `profile`, `email`
4. Click **Grant admin consent for [Your Organization]**

**Application permissions** (for email integration — optional, only if using email features):

1. Go to **API permissions** > **Add a permission**
2. Select **Microsoft Graph** > **Application permissions**
3. Add: `Mail.Read` and `Mail.Send`
4. Click **Grant admin consent for [Your Organization]**

> **Important:** `Mail.Read` and `Mail.Send` must be **Application** permissions (not Delegated). This allows the PSA to read and send from the shared mailbox using client credentials without a user session.

**Application permissions** (for profile photo sync — optional):

1. Add **Application** permission: `User.ReadBasic.All`
2. Click **Grant admin consent for [Your Organization]**

> This allows the PSA to fetch profile photos from Entra ID for user avatars. This is the least-privileged permission that covers photos (basic profile properties only). Without it, users can still upload their own photos manually.

**Application permissions** (for calendar / scheduling tools — optional):

1. Add **Application** permission: `Calendars.Read` covers the calendar read tools; add `Calendars.ReadWrite` if you also intend the operator-approved calendar **write** tools (create/update/cancel/respond).
2. Click **Grant admin consent for [Your Organization]**

> This allows the staff MCP calendar/scheduling tools to read free/busy availability and calendar events — and, with `Calendars.ReadWrite`, to create/update/cancel events and respond to invites — on behalf of allowlisted mailboxes, using client credentials without a user session. It reuses the same Entra app registration and `MICROSOFT_*` credentials as email/SSO — no additional `.env` variables. The tools are **off by default** and only reach the mailboxes you explicitly allowlist (see Section 9). Skip this permission if you are not using the calendar tools.

**Application permissions** (for the Teams chat read tools — optional):

1. Add **Application** permission: `Chat.Read.All`
2. Click **Grant admin consent for [Your Organization]**

> The staff MCP Teams chat reads (`get_teams_chat_history`, `teams_search_channel`) and `get_teams_message_attachment` call Microsoft Graph with these same app credentials. Images pasted into a Teams chat are Graph *hosted contents*, and Microsoft documents `Chat.Read.All` as the least-privileged application permission for reading them; a resource-specific chat consent is not listed for that call. Without it the image tool answers with an HTTP 403 message that names this permission. Files shared into a chat live in SharePoint/OneDrive and are not fetched by these tools.

### Rebuild config cache

After updating `.env`:

```bash
cd /var/www/psa
php artisan config:cache
```

---

## 8. First login & post-install

1. Visit `https://psa.yourmsp.com/login`
2. Click **Sign in with Microsoft**
3. Authenticate with your Entra ID account
4. Your user is auto-created on first SSO login

### Verify the installation

```bash
curl -s https://psa.yourmsp.com/api/health | python3 -m json.tool
```

Expected output:

```json
{
    "status": "ok",
    "app": "Your MSP PSA",
    "php": "8.3.x",
    "laravel": "12.x.x",
    "database": true,
}
```

### Security check

Try logging in with a Microsoft account from a **different tenant** (e.g., a personal outlook.com account). It should be rejected. If it's not, verify that `MICROSOFT_TENANT_ID` is set correctly in `.env` and run `php artisan config:cache`.

### Next steps

Go to **Settings > Integrations** to configure your optional integrations (see Section 9).

---

## 9. Optional integrations

### Queue worker (required for background features)

Several features run as queued jobs: AI triage, call transcription, T2T webhook callbacks, and **Tactical RMM alert webhooks** (inbound Tactical alerts are persisted and processed by a queued `ProcessTacticalWebhook` job — without a worker, alerts are received and stored but never turn into PSA alerts/tickets). To process these jobs in the background:

1. Set `QUEUE_CONNECTION=database` in `.env`
2. Run `php artisan queue:work --daemon` (or set up a systemd service / supervisor)

Without this, jobs either run synchronously (blocking webhook responses) or not at all depending on the feature.

**Production systemd service** (recommended):
```ini
# /etc/systemd/system/soundit-queue.service
[Unit]
Description=Sound PSA Queue Worker
After=network.target mariadb.service

[Service]
User=www-data
WorkingDirectory=/var/www/psa
ExecStart=/usr/bin/php artisan queue:work database --sleep=3 --tries=3 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```

Then: `sudo systemctl enable --now soundit-queue`

#### AI Technician queue worker (required before enabling the AI Technician)

The AI Technician pipeline runs up to 3 LLM round-trips per ticket and must not share the worker that handles billing, email, and transcription. A dedicated `technician` queue worker is required.

Copy the bundled unit file and enable it:

```bash
sudo cp /var/www/soundit-psa/deploy/soundit-psa-technician-queue.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now soundit-psa-technician-queue
```

The bundled unit assumes the app is installed at `/var/www/soundit-psa`. If your deployment uses a different path, edit `WorkingDirectory` and `ExecStart` before `systemctl daemon-reload`.

> **IMPORTANT — enablement order:** the `technician` worker **MUST** be running before you flip `technician_enabled` or `technician_emergency_enabled` to `1` in Settings. Enabling the full Technician before the worker is up will leave Loop jobs silently queued with no processor; enabling the emergency backstop before the worker is up will trip the worker heartbeat alert.

> **IMPORTANT — after every deploy:** run `php artisan queue:restart` so the `technician` worker picks up new Loop code. Without a restart the old worker binary stays in memory and will not run any code changes deployed since it started.

To verify the worker is running:

```bash
sudo systemctl status soundit-psa-technician-queue
```

#### Emergency stop (`technician_kill_switch`)

**Settings → Integrations → Emergency stop.** Pauses the AI's **write** actions in the agent/MCP lane — GC Chet's write tools and the AI Technician's actions. Engage it when one of those is doing something you do not want it doing; within that lane you do not need to work out which tool is responsible first. It takes effect immediately and is re-checked in-flight, so an action already in progress is stopped before it executes. Nothing is lost: held actions wait for you. Engaging is one click; releasing asks for confirmation. Both transitions are logged at `WARNING` with the acting user.

Engaged, it stops:

- **GC Chet's MCP write tools** — client emails, ticket status changes, CIPP writes are **refused**.
- **The AI Technician's actions** — **held** for human approval instead of executing.

**It does NOT stop AI triage.** The junk filter's auto-close (**on by default** whenever triage is enabled) and the hourly conversation-review auto-close run in the triage lane, which this switch does not reach — turn **AI Triage** off for those. It also does not stop reads; the AI can still read and analyse, it just cannot write. Do not read this control as "stop all AI".

> The setting is `technician_kill_switch` (default off/`0`). Prior to the Settings UI it was writable only by editing the `settings` row directly; the UI is now its only writer, and it requires an explicit intent, so a malformed request can never release the brake.

**AI Technician scheduled commands** (run by the Laravel scheduler via cron — no extra setup required):

- `TechnicianPing` — every 5 min, queues a liveness ping on the dedicated `technician` queue. **Gated**: fires when `technician_enabled = 1` or `technician_emergency_enabled = 1`.
- `technician:heartbeat` — every 1 min, alerts if the `technician` worker heartbeat is stale while `technician_enabled = 1` or `technician_emergency_enabled = 1`; the review-pass staleness alarm also runs when auto-review is enabled.
- `technician:emergency-sweep` — every 1 min, runs the deterministic emergency backstop. **Gated**: fires when `technician_enabled = 1` or `technician_emergency_enabled = 1`. Configure `technician_notify_email` before enabling; Teams webhook is optional.
- `technician:reap-stale-claims` — every 1 min, returns any approval action stranded in the `executing` state (by a process death or a deploy restarting PHP-FPM mid-approval) back to the approval queue, so an approvable action is never silently lost. **Not gated** — the approval path is core, and the scan is a cheap indexed lookup; safe to always run.
- `agent:escalation-sweep` — every 30 min, re-delivers unacked flag escalations up the operator chain. **Gated**: only fires when `agent_escalation_enabled = 1`. Default-dormant: enabling the AI Technician does NOT enable escalation notifications; they must be enabled separately by setting `agent_escalation_enabled` to `1` directly in the settings store (see below) — there is no in-app UI for escalation settings yet (a UI is a follow-up).

**Escalation notification settings** (all optional, all default-dormant — no in-app UI yet; set these directly via `php artisan tinker` with `Setting::setValue('key', 'value')`, or write to the `settings` table directly):

| Setting | Description | Default |
|---------|-------------|---------|
| `agent_escalation_enabled` | Master on/off for escalation notifications. Must be `1` before the sweep command or any notify fires. | `0` |
| `technician_escalation_judgment_user` | Staff user ID routed for judgment/business-decision flags (`needs_decision` category). | — |
| `technician_escalation_handson_user` | Staff user ID routed for hands-on/overflow flags (`needs_hands_onsite`, `needs_overflow`). | — |
| `teams_escalation_conversation_id` | Teams conversation ID for the shared Day-to-Day chat where escalation pings are posted (bot proactive post). | — |
| `teams_escalation_service_url` | Teams service URL matching the conversation (required for Bot Framework proactive delivery). | — |
| `agent_escalation_reping_minutes` | Minutes before an unacknowledged escalation is re-delivered up the chain. | `120` |

### General settings

Before configuring integrations, visit **Settings > General Settings** to set your **display timezone**. All timestamps in the app display in this timezone (the database always stores UTC). For example, set `America/New_York` for US Eastern time.

All other integrations are configured through the **Settings > Integrations** page in the web UI. None require `.env` changes.

**Contact intake** (card JyBDeHPz): the **Contact intake** card on Settings > General writes `contact_intake_owner_id`, the default assignee of new web form tickets and the alert-email recipient for any web form inquiry that has no ticket yet or whose ticket has no assignee (otherwise the ticket's assignee gets it). Only active admin and tech staff can be chosen; leaving it blank keeps the default (the one active staff user named Chet). Two routable Alerts Hub event types, `intake.webform_received` and `intake.webform_verified`, carry only the submission id, ticket id, age and review link, never the visitor's text. `intake.webform_received` fires when an inquiry is added to a ticket (new or existing), before verification; `intake.webform_verified` fires when verification makes the ticket visible to automation. A route receives them only if it lists the type or uses `all`.

> **Vendor master switches also gate the AI tool surface** (psa-wzjzz). Six integration on/off switches — `ninja_enabled`, `level_enabled`, `mesh_enabled`, `cipp_enabled`, `controld_enabled`, `zorus_enabled` — do more than stop syncs, schedules and webhooks: switching one **off** also withdraws that vendor's tools from the AI surfaces, so the AI is no longer offered them and cannot call them. Ninja, Level, Mesh and CIPP feed AI triage, the staff Assistant and staff MCP; Control D and Zorus feed AI triage only. The tools are *not offered*, not deleted — the definitions stay in the catalog and switching the integration back on restores them immediately, with no migration or re-grant.
>
> **Upgrading:** `ninja_enabled` **defaults to `0`**. A deployment that has been relying on NinjaRMM AI tools without ever explicitly setting `ninja_enabled=1` will lose them on upgrade. Set `ninja_enabled` to `1` in Settings > Integrations to restore them. The same switch now also stops NinjaRMM on the asset page, Refresh and Test Connection (see the next note), so set it to `1` to keep those too. The other five default to `1`, so they are unaffected unless you deliberately switched them off.
>
> **The switches also stop the asset page, Refresh and Test Connection** (card YouDehkS). With NinjaRMM, Level or Zorus switched off, that vendor's API client refuses every call before it reaches the network, whichever page or job asked. With `ninja_enabled=0` the asset page shows the asset's stored data only (no live Ninja detail or backup jobs), and its Ninja network, storage, software and patch tabs say NinjaRMM is switched off. **Refresh** on an asset skips a switched-off RMM and says so; if the asset is also linked to an RMM that is on, that one still refreshes. Control D is checked where it is called instead: with `controld_enabled=0` the asset page lists no Control D devices to link, linking a device is refused, the asset's DNS activity view is refused, the organization mapping page and the Sync buttons are refused, the client page lists no Control D organizations, the AI triage Control D tools refuse, and its `controld:sync-*` commands skip. With `zorus_enabled=0` the asset page lists no Zorus endpoints and linking one is refused. While their switch is off, the scheduler does not start the `level:sync-devices`, `controld:sync-*` and `zorus:sync-*` commands, and a run by hand skips with a warning. **Test Connection** for NinjaRMM, Level, Control D and Zorus reports that the integration is switched off instead of testing it.
>
> A tool withdrawn this way reports as `unavailable_config` on the staff MCP `list_tool_surface` catalog — the same bucket as a genuinely unconfigured integration. If a tool you expect is missing, check the integration's switch **before** checking its credentials.
>
> **Upgrading:** `screenconnect_enabled` defaults to `0`; an install that counts ScreenConnect licenses without ever saving the switch stops counting after this upgrade; set it to `1` in Settings > Integrations to keep the daily count.

### NinjaRMM

> **Disabled by default** (psa-u97k): NinjaRMM sync is off on fresh deployments. Set the `ninja_enabled` setting to `1` in Settings > Integrations to re-enable it. Since psa-wzjzz this switch also controls whether NinjaRMM tools are offered to AI triage, the staff Assistant and staff MCP — while it is `0`, the AI has no Ninja tools at all.

1. Settings > Integrations > NinjaRMM
2. Enter your Ninja **client ID** and **client secret**
3. After connecting, go to Settings > Ninja Org Mapping to map Ninja organizations to PSA clients
4. Once orgs are mapped, backup storage usage syncs daily at 05:30. Trigger manually via **Sync Backup Usage** button or `php artisan ninja:sync-backup`

### Comet Backup

Syncs backup storage usage, device protection status, and license counts from Comet Backup. Raises **unified alerts** (Alerts page, severity Error — not tickets) for failed backup jobs via webhook: the whole vendor failed range 7000–7999 alerts (error, timeout, quota, missed schedule, cancelled, skipped because already running, abandoned, completed with warnings), deduplicated per device + protected item + storage vault; a **strictly newer** successful backup for the same device, protected item, and storage vault auto-resolves the alert (out-of-order or replayed webhook deliveries cannot resolve a newer failure or reopen a series a newer success already cleared). The webhook endpoint answers with the event's actual disposition (`alert_created`, `alert_resolved`, `ignored_non_backup`, `dropped_unmatched`, …) — a payload it cannot route is WARNING-logged and stamped on the settings card, never silently counted as processed.

1. Settings > Integrations > Comet Backup (RMM & Monitoring tab)
2. Enter your Comet server **URL**, **Admin Username**, and **Admin Password**
3. Click **Test Connection** to verify. (Auto-configuration registers the webhook subscribed to **Job completed** events only; older auto-configs that subscribed to all events keep working — the endpoint routes tolerantly.)
4. Map PSA clients to Comet organizations in the **Organization Mapping** section
5. Click **Sync Backup Usage** or wait for the daily 05:40 cron (`php artisan comet:sync-backup`)
6. **Webhook (required for real-time backup-failure alerts)** — skip only if you intentionally run without them: Click **Generate Webhook Key**, then configure a webhook event streamer in your Comet server for **Job completed** events (`SEVT_JOB_COMPLETED`) pointing to `https://psa.yourmsp.com/api/webhooks/comet` with `Authorization: Bearer <key>` header
7. **Verify against real traffic:** after setup, the **Webhook Delivery Status** stamps on the Comet settings card ("Last event received" / "Last job event recognized and routed" / "Last unmatched job event" / "Last failure alert raised") must advance as jobs complete. Received advancing while recognized stays "never" means the event streamer is not sending *Job completed* events; "Last unmatched job event" advancing means job payloads are arriving that the PSA cannot route — backup failures may be going unalerted, so check the `[Comet Alert]` WARNING lines; nothing advancing means the URL/key is wrong. `grep '\[Comet' storage/logs/laravel.log` shows the same pipeline in detail.

**Composer dependency:** `cometbackup/comet-php-sdk`

### Level RMM

1. Settings > Integrations > Level RMM
2. Enter your Level **API key**
3. After connecting, go to Settings > Level Group Mapping to map Level groups to PSA clients
4. **Webhooks (optional):** Click "Generate" to create a webhook secret, save, then follow the Webhook Setup instructions in the card to configure Level to push real-time device updates

### Tactical RMM

Self-hosted RMM (amidaware/tacticalrmm). Syncs device inventory and a script library into PSA, and ingests alert webhooks into the unified alerts inbox (which can become tickets). One PSA deployment points at one self-hosted Tactical instance; PSA clients map to Tactical client/site pairs.

1. Settings > Integrations > Tactical RMM (RMM & Monitoring tab)
2. Enter your Tactical **API URL** (e.g. `https://api-rmm.yourmsp.com`) and **API key**, then click **Test Connection**. The API key comes from Tactical under **Settings > Global Settings > API Keys**.
3. Map PSA clients to Tactical client/site pairs in **Site Mapping** (`settings.tactical-sites`). Devices only sync for clients that have a `tactical_site_id` set.
4. Click **Sync Devices** / **Sync Scripts**, or wait for the daily crons (`tactical:sync-devices` at 05:32, `tactical:sync-scripts` at 05:35).
5. **Alert → ticket pipeline (one-click provisioning):**

   PSA can create the URLAction and AlertTemplate in Tactical for you. In the Tactical settings card, click **Provision alert→ticket**. PSA will:
   - Generate a secure webhook key (stored encrypted in the PSA database, never shown in plaintext after generation).
   - Create a **URLAction** ("PSA Ticket Webhook") in Tactical pointing at `https://psa.yourmsp.com/api/webhooks/tactical`, with `X-Webhook-Key` in the request headers and the standard alert payload template in the body — wired for both failure and resolve events.
   - Create an **Alert Template** ("PSA Auto-Ticket") in Tactical that triggers the URLAction on failure and resolve for agent, check, and task alerts.
   - Set the AlertTemplate as the global default in Tactical **only if** no default is currently set (or if the current default is already PSA's template). If a different default exists it is left unchanged and you receive a warning with instructions to set it manually.

   The operation is **idempotent**: clicking Provision again updates the existing URLAction and AlertTemplate in-place rather than creating duplicates.

   **API key role permissions required for provisioning:**
   The Tactical API key used by PSA must have the following permissions to run one-click provisioning:
   - **Run URL Actions** — to create/update the URLAction
   - **Manage Alert Templates** — to create/update the AlertTemplate
   - **Core Settings** (write) — to set the global default AlertTemplate

   These permissions are only needed during provisioning (which is rare and idempotent). After a successful provision you can remove these three permissions from the service role if you want to follow a **grant-then-revoke** posture: narrow the role back to the standard least-privilege set (see below) and re-grant only when re-provisioning.

   **Opt-in auto-ticket (default OFF):** provisioning wires the alert webhook, but auto-ticket creation is opt-in. By default PSA stores the incoming alert but does **not** auto-create a ticket — you review alerts in the alerts inbox and create tickets manually. To enable auto-ticketing, turn on **Auto-create ticket** in Settings > Integrations > Tactical RMM after provisioning and after you have tuned the severity threshold. The minimum severity for auto-ticketing defaults to `error` (only error-level alerts auto-create tickets); warning/info alerts are still ingested but require manual action. Enable only after confirming your alert volume is manageable — disabling auto-ticket does not affect already-created tickets.

   **Auto-resolve (not auto-close):** when Tactical fires the resolve event for an alert, PSA sets the corresponding ticket to **Resolved** status — it does **not** close the ticket immediately. The daily `tickets:close-resolved` sweep closes resolved tickets after the configured auto-close window (so a tech still has a chance to review before closure). The no-clobber rule applies: the auto-resolve only updates the ticket if it has not been modified by a human since the alert fired.

   **Integration enabled:** Tactical runs only when API credentials are configured and `tactical_enabled` is exactly `1` (a missing setting defaults to `1`). Switching it off stops operational reads, actions, syncs and AI/MCP publication. Test Connection remains available with configured credentials. Pending webhook events are skipped, not paused or replayed. Approved offline actions stay queued without execution or reconnect-sweep dispatch; their existing expiry and reconfirmation still apply, including the expiry-only scheduled sweep while disabled.

   **Deprovision / manual cleanup:** if you disable the Tactical integration, the URLAction and AlertTemplate created by provisioning remain in Tactical. They will continue firing webhook POST requests to PSA (with a configured webhook key, PSA authenticates and persists them, then records pending events as skipped with reason `Tactical integration is disabled`; an absent webhook key is rejected with HTTP 401). To fully clean up, go to Tactical → Settings → URL Actions and delete "PSA Ticket Webhook", and Tactical → Settings → Alert Templates and delete "PSA Auto-Ticket". If PSA's template was your global default, set a new default (or clear it) in Tactical → Settings → Core Settings.

   **Manual setup (fallback):** if one-click provisioning fails (e.g. your key lacks the provisioning permissions and you prefer not to grant them), you can configure the webhook manually:
   - In the Tactical card, click **Generate Webhook Key** and copy the generated key.
   - In Tactical, create a **URLAction** (REST) pointing at `https://psa.yourmsp.com/api/webhooks/tactical` with `Content-Type: application/json` and `X-Webhook-Key: <key>` headers and the standard payload body (see below for the required fields).
   - Create an **Alert Template** in Tactical that triggers the URLAction on both failure and resolve events.
   - Set the AlertTemplate as the global default (or assign it to the relevant policies/agents).

   Tactical's outbound action has an **8-second timeout and no retry** and can double-deliver, so PSA acks immediately and processes asynchronously, deduping replays by `alert_id`. **A queue worker is required** (see "Queue worker" above) — without one, alerts are stored but never become PSA alerts/tickets. The hourly `tactical:reconcile-alerts` poll is the at-least-once backstop for dropped resolve webhooks; note that reconcile resolves the *alert* but does **not** currently auto-resolve a linked auto-created *ticket* — auto-ticket resolution happens only on the live resolve-webhook path, so if the resolve webhook is dropped, an auto-ticket may remain open until a human closes it.

   Webhook health (last alert received, 24h processed count, failed count) is shown on the Tactical settings card.

**macOS check coverage (`tactical:provision-macos-check`):** Tactical macOS/Linux agents support **script checks only** — a Windows-only script attached to a Mac (directly or via a mixed-fleet policy) fails on 100% of runs forever, leaving the Mac *visible in RMM but verified by nothing*. PSA ships a curated darwin-native check (`resources/tactical/checks/psa-macos-disk-capacity-check.sh`) and a plan-first provisioning command. The check's verdict gates on **disk capacity only** (fails at ≥90% used or <10 GB free on the data volume); uptime/load/SIP/FileVault/OS version are **report-only** facts that never affect the pass — so a pass means "disk capacity within thresholds", never a whole-device all-clear. The script refuses to run on non-Darwin hosts (fails loudly, never prints a passing verdict on the wrong OS).

```bash
php artisan tactical:provision-macos-check                 # dry-run: prints the plan, changes nothing
php artisan tactical:provision-macos-check --apply         # create the script + create checks on all synced darwin agents
php artisan tactical:provision-macos-check --client-id=12 --apply    # one client
php artisan tactical:provision-macos-check --client-id=12 --hostname=MAC-01 --apply  # one agent (must be macOS)
php artisan tactical:provision-macos-check --agent-id=<tactical-agent-id> --apply    # one agent, unambiguous form
```

Safety contract (all enforced, not advisory):

- **Plan-first:** the script decision and the full target plan are resolved read-only **before anything is written**; any ambiguity aborts with nothing changed.
- **No-clobber:** the managed script ("PSA macOS Disk Capacity Check") is created only when absent. An existing same-name script is reused **only** when its body, shell, and platform metadata exactly match the shipped definition; any drift (an operator edit, an older PSA version) **refuses and aborts, always — there is deliberately no overwrite flag**. The script object is global in Tactical (overwriting it would rewrite every check referencing it, fleet-wide, regardless of this run's `--client-id`/`--hostname` scope), and a drifted same-name body may simply be the operator's own script — so reconciliation happens **in Tactical**, where ownership is visible: rename the existing script to release the reserved name (then re-run this command to create the managed one), or deliberately edit/delete it there. Two or more same-name scripts is an ownership collision and always refuses.
- **Scope-safe:** `--hostname` must resolve to exactly **one** agent — hostnames repeat across clients, so an ambiguous match refuses and lists the candidates (narrow with `--client-id`, or use `--agent-id`). An explicitly-named non-Mac or unknown-platform host refuses. Fleet/client sweeps silently pass over non-Macs.
- **Idempotent:** agents already carrying the check are skipped; re-running is safe and is also **how newly-enrolled Macs get the check** — the command is operator-run only (never scheduled), so re-run it after enrolling new Macs (add it to your onboarding runbook).

Targets come from the synced `tactical_assets` snapshot (run `tactical:sync-devices` first). Applying requires the API key's role to include script + check **write** permissions (Manage Scripts / Manage Checks); like alert provisioning, you can grant-then-revoke.

**Verify end-to-end after `--apply` (the run is not done at "command succeeded"):**

1. The check runs on each agent's next check interval (or trigger it in Tactical: the agent's Checks tab → Run Check Now).
2. At the delivered boundary, call `tactical_get_device_checks` (MCP or triage) for one provisioned Mac: the "PSA macOS Disk Capacity Check" row should show `status: passing` with a fresh `last_run`, and the payload `checks_coverage` should read `verified`.
3. If it stays `unverified`: a `pending` status with `last_run: null` means the check has not run yet (wait one interval or Run Check Now); a `failing` status with `NOT-DARWIN` stdout means it landed on a non-Mac (should be impossible via this command — investigate); a `failing` status with disk output is a real disk-capacity problem doing its job.
4. **Clean up the legacy wrong-platform check:** the provisioner deliberately never deletes or retargets existing checks, so the old always-failing check is still there. Find it in the same `tactical_get_device_checks` payload — it is the row with `platform_mismatch: true` and a named reason — and remove it (or retarget it to Windows-only scope) in Tactical's UI. Until you do, the Mac reads `verified` (the new check passes) but keeps a permanent failing count.

> **Operational status honesty:** this rollout path has **not yet been exercised end-to-end against a real Mac** in any deployment (sync → dry-run → apply → a real agent executing the check → a fresh passing `last_run` at the delivered `tactical_get_device_checks` boundary). Until one real Mac shows that, treat macOS fleet coverage as **designed but operationally unproven** — do not report it as complete on the strength of the command succeeding or the test suite being green.

Related guardrails: the `tactical_create_check` MCP tool **fails closed** — it refuses agents whose platform is unknown to the PSA (sync first), refuses scripts whose platform metadata is missing or empty (absence of constraints is not compatibility), refuses provably platform-incompatible scripts outright, and allows a platform-bound script on a **policy** only on **server-derived membership proof**: the policy's current member agents are enumerated live from Tactical (`automation/policies/{pk}/related/` + the fleet agents list) and every one must be on a compatible platform — there is no caller-assertable override, and a refusal names the incompatible members (the same invariant is enforced again at the shared `TacticalClient::createCheck` boundary, so no code path can bypass it). Script platform metadata is resolved **inside that boundary** from the synced script catalog (or a live `getScripts` read for a not-yet-synced script) — callers cannot supply it — and the membership proof additionally requires the **structurally complete** vendor response shape: a 200 whose related payload is missing the serializer's collections/flags, whose fleet rows lack the membership join keys, or whose fleet comes back empty while the synced snapshot knows agents exist, **refuses** rather than proving "zero members" from missing evidence. A payload targeting both an agent and a policy at once is refused outright. The proof covers membership at write time; agents added to the policy later are not covered by it. Every Tactical device payload carries `checks_coverage`: **`none` = unmonitored** (zero checks — nothing verifies the device); **`unverified` = coverage cannot currently be demonstrated** (checks exist but none is passing — all failing or none reporting; a real incident or a broken check, needs inspection); `unknown` = no passing evidence (e.g. pre-upgrade snapshot); only **`verified`** (an explicitly passing check) is coverage. "None" and "unverified" are different facts — do not read either as healthy, and do not read "unverified" as merely unmonitored.

**Asset visibility — telemetry panels, freshness, and change history (P4):** a linked device's asset page surfaces live telemetry beyond the daily snapshot. The **software inventory**, **patch compliance**, and **checks-health** panels are **lazy-loaded**: nothing fetches on initial page render (which stays snapshot-fast); each panel calls the agent **on demand** only when you expand it. Every panel is **snapshot-first + live-on-demand** and bounded — a live read uses a short (~2–3 s) timeout and degrades to the snapshot rather than hanging, and each panel renders three distinct states (data / genuinely-empty / could-not-load), so a "couldn't reach the agent" never reads as "all checks passing" or "fully patched". The patch panel **leads with the pending count + a severity rollup** and keeps the full per-patch list opt-in.

- **Freshness honesty (`freshAsOf`):** the Tactical card shows the device status **adjacent to its freshness** as one unit — "Online · synced 18h ago" — never a confident status badge with the age buried elsewhere. When an "online" claim is **stale** (the snapshot is older than ~60 min), the age renders in an **amber warning** treatment, not muted grey, because a green "Online" that is really hours stale is the dangerous misread. The distinction between **"synced X ago"** (snapshot) and **"refreshed just now"** (a fresh live read) is always visible.
- **Refresh-now (manual, non-audited read):** a refresh button on the card does an **in-place AJAX refresh** (no page reload) — it re-reads the agent and updates the status + freshness on the spot. It is a **READ**: it does **not** flow through the action bus and writes **no `tactical_action_logs` audit row** (it mutates only the local snapshot, not the device). It is POST + CSRF + the same auth as the page. A live failure is a graceful "couldn't reach the agent — showing last sync" (a 200 with a degraded flag, never a 500), leaving the prior snapshot intact. **State auto-refresh (refresh-on-load / background polling) is deferred** — ship manual refresh first; revisit only if it proves insufficient.
- **`ram_gb` / `os_version` populate on detail-read / refresh-now**, **not** the daily list sync — the daily `tactical:sync-devices` writes most snapshot fields but leaves these two unfilled; they fill when you open the device detail or click refresh-now (a `getAgent` detail read). Expect them blank on a freshly-synced device until its first detail read.
- **Recent Tactical actions (ITIL change history):** a panel surfaces the last ~10 endpoint actions for the device, **newest-first, ticket-linked** ("Reboot · J.Smith · under #1423 · 2h ago") so each change ties to the incident it was performed under, with **outcome badges** (succeeded / no-op-agent-unreachable / error / blocked — different facts) and a "view all" affordance. Rows are rendered from the already-redacted `tactical_action_logs` (no re-leak).
- **`tactical_web_url` (optional):** the Tactical **web dashboard** base (e.g. `https://rmm.yourmsp.com`) — **distinct from the API URL** and a separate field on the Tactical settings card. It is the target of the asset-page **"Open in Tactical RMM"** link, which is **hidden until this is set** (no fallback to the API root). PSA **never derives it from the API URL** (spec §11) — set it explicitly. It is a plain (non-secret) DB-backed setting; the only validation is `https://` + a parseable host (it is a browser link target, not a server-side fetch).

**Least-privilege service user (required):** the API key inherits the role of the Tactical user it belongs to and **bypasses 2FA**, so create a dedicated service user with the narrowest role PSA needs and treat the key as a high-value secret. Concrete ALLOW/DENY for the service role:

- **ALLOW** — List/Read Agents (including `GET /agents/<id>/meshcentral/` for remote-control deep-links); List Agent History (`can_list_agent_history`: PSA reads a script's return code from `GET /agents/v2/<id>/history/`, or from `GET /agents/<id>/history/` on a Tactical server that does not have the first address; without it a script run whose answer carries no return code is recorded as outcome unknown, and the same run is refused for 24 hours); Run Scripts + **Send Command** + **Reboot/Shutdown** + **Recover agent services** + **Edit Agent** (the remote actions PSA ships: `POST /agents/<id>/cmd/`, `/reboot/`, `/shutdown/`, `/recover/`, and `PUT /agents/<id>/` for the maintenance-mode toggle); Manage Checks (read; **write** only while running `tactical:provision-macos-check --apply` or the `tactical_create_check` MCP tool); Manage Scripts (**write** only while running `tactical:provision-macos-check --apply` — grant-then-revoke like alert provisioning); List/Manage Alerts (read + the resolve poll); List Clients/Sites + Create Client/Site (provisioning); Run installer/deployment lookups; and, only if the MCP tools `tactical_list_audit_log` / `tactical_list_debug_log` are granted to a token, the two read permissions for the audit log (`can_view_auditlogs`) and the debug log (`can_view_debuglogs`). These map exactly to the endpoints PSA calls. Those two tools return only the rows this user may see and that Tactical has not yet deleted under its own log retention settings; the IP address field is withheld, but an address inside a message or user name can appear. On a failed login the user name and message are withheld, because Tactical stores whatever was typed as the user name and that can be a password.
- **DENY** — User Management (accounts/roles/API keys); Global Settings; Code Signing; any permission PSA does not exercise. A least-privilege key means a leaked key cannot escalate or reconfigure Tactical. **With ad-hoc command now shipped, the `Send Command` permission this role grants is what makes a leaked key an RCE foothold (see the callout below) — keep the role as narrow as PSA's endpoint list, and treat the key accordingly.**

Optionally set a key expiry and rotate periodically (no rotation runbook is automated yet).

**Action audit trail (immutable):** every endpoint-affecting action (run-script, reboot, shutdown, ad-hoc command, agent-services recovery, and the maintenance-mode toggle) flows through one audited pipeline (`TacticalActionService`) and writes an append-only row to `tactical_action_logs` (actor, action key, agent/asset/ticket, redacted params, normalized result, retcode, redacted+truncated output, correlation id). The table is immutable: a model guard blocks `update()/delete()` everywhere, and on MariaDB `BEFORE UPDATE`/`BEFORE DELETE` triggers `SIGNAL` to block raw query-builder writes too. Scope of the guarantee: it blocks **app-tier** UPDATE/DELETE (including the raw query builder); it does **not** stop `TRUNCATE`/`DROP` or a DBA. This is also the ITIL change history for endpoint actions.

> **Output-redaction caveat (important for the curated script library AND ad-hoc commands):** redaction is **best-effort, not a guarantee.** It scrubs shaped secrets — `key=value`, PEM blocks, connection strings, the argv `-Flag <secret>` form (`-Password`, `-ApiKey`, `-ServosityCredPass`, …), a few well-known command shapes (`mysql -p<secret>` / `--password=<secret>` / `net user <name> <secret>`), and bare tokens (AWS `AKIA…` keys, `Bearer <token>`, a lone run of 31 or more letters and digits, and a Control D code prefix `org-v<digits>-` in any case followed by 8 or more letters and digits, redacted whole together with any letters and digits glued in front of it, so a code after an escape such as `\u0027` or `%3D` is redacted, along with the escape's letters and digits, and a word like `xorg-v1-…` is redacted whole). These bare-token patterns apply to the typed command and the output, not to a script's argument list; a run of 31 or more letters and digits is redacted whatever it is, including a serial or one path segment. This applies to **all three places a secret could surface for an ad-hoc command: the audit `params` (the typed command), the audit `output` (its stdout/stderr), and the redacted ticket note** — none persists a recognized secret verbatim. But **short, low-entropy positional secrets** (e.g. a bare `Hunter2` typed as a positional argument with no recognizable flag/shape) can still slip through. **Do not type inline credentials into an ad-hoc command, and curated library scripts must not print bare credentials** — pass secrets as flagged args and avoid echoing them.

> **"Audit all" honesty:** every request that *reaches* the bus is audited — including capability-denied, param-rejected, confirm-blocked, and offline outcomes. Requests rejected by Laravel's `auth` middleware (truly unauthenticated) never reach the bus; those denials live in the application log, not `tactical_action_logs`.

**Destructive-action confirm flow:** the destructive actions (**reboot, shutdown, and ad-hoc command** — all shipped) require an explicit confirmation. In the UI you type the device's exact hostname (case-insensitive, trimmed) to arm the action; the server mints a short-lived (~10 min) confirm token bound to `{action, agent, actor}` and the bus refuses to execute a destructive action without a valid token. For **ad-hoc command**, the token is additionally bound to a `payloadHash` (sha256 of the canonical `{shell, cmd, timeout}`), so a confirmation for `whoami` cannot be replayed to run `format C:` — change the command and the bus blocks the stale token. The confirm modal renders the **full resolved command** in a multi-line block (nothing scrolled out of view); shutdown's modal states the device **cannot be powered back on remotely** (recovery needs physical/IPMI access). The action POSTs are CSRF-protected (web middleware group). If the token expires, the UI prompts to re-confirm. An **offline agent is a normal, surfaced result** (a clear "offline" message), never a 500 — the Tactical card always renders for a linked device and shows an "offline as of <last sync>" affordance rather than disappearing; the live action result, not the daily snapshot, is the source of truth.

> **⚠️ Ad-hoc command = arbitrary remote code execution.** "Send Command" runs an operator-supplied command directly on the endpoint, in the agent's context (**SYSTEM on Windows, root on Linux/Mac**). This is the single most dangerous capability in the integration. Because the model is **single-tier**, **any authenticated staff user** can run it on any linked device — there is no per-user reboot/cmd tier in this release. And because the Tactical API key **bypasses 2FA**, a leaked key is no longer just a data-exposure or reconfigure risk: **it is an RCE foothold across the entire linked fleet.** The compensating controls are the confirm token + typed-hostname gate + the immutable redacted audit trail + the **least-privilege service role** above — which is exactly why that role must stay as narrow as PSA's endpoint list and the key must be treated as a top-tier secret (short expiry, rotation, no sharing). On the **ticket page** the surface is ad-hoc command **only** (the "diagnostic while working the incident" flow); shutdown/recover/maintenance remain asset-page-only.

**SSRF-validated API URL:** because the API key bypasses 2FA, the **API URL** is validated on save (`App\Rules\SafeTacticalUrl`): it must be `https://`, and it is rejected if it is — or resolves to — a private/reserved/link-local/metadata address (127.0.0.0/8, 169.254.0.0/16, 10/172.16/192.168, `::1`, `fe80::/10`, `0.0.0.0`), including IPv6 and decimal-encoded literals; an unresolvable host fails closed. The outbound Tactical client also disables redirect-following so a redirect cannot bounce the key to a metadata endpoint. (Residual, deferred: request-time peer-IP re-pinning for the DNS-rebinding window — see deferred items.)

> **Maintenance mode — "forgotten-on" risk:** the maintenance toggle suppresses Tactical alerting for the device. A device left in maintenance is a **silently muted endpoint** — real failures raise no alert and create no ticket until it is toggled back off. The maintenance state is rendered on the Tactical card (a warning badge when ON), but PSA does **not yet persist or sync** `maintenance_mode` — the badge reflects only an **in-session toggle** (it resets on page reload, and a toggle made directly in Tactical won't show), so it can disagree with Tactical ground-truth. Persisting + syncing the maintenance state so the badge is truthful on load is a tracked follow-up → bead **psa-rrxj**. Until then, treat the badge as advisory and prefer toggling maintenance from PSA so the audit trail records who muted the device and when.

**Remote control — MeshCentral sessions (P6):** a linked asset's Tactical card surfaces three session-launch buttons: **Control** (remote desktop), **Terminal** (remote shell), and **File** (file browser). Clicking a button calls `GET /agents/<id>/meshcentral/` on your Tactical instance and receives short-lived, pre-authenticated deep-link URLs; those URLs are **minted at click-time and never cached** — each click produces a fresh token. The URL is opened verbatim in a new browser tab and is **never stored or logged**: only the session-open event is recorded (see audit note below).

- **Requirements:** Tactical must be configured with a MeshCentral server (`mesh_site` set in Tactical's global settings) and the agent must have a linked mesh node. If either is absent, the buttons return a clear "MeshCentral isn't available for this device" message (HTTP 422) rather than an error page.
- **Audit:** every attempt — success and failure alike — writes an append-only row to `tactical_action_logs` (actor, device, link type, timestamp, outcome; ticket-linkable). The MeshCentral URL and its embedded login token are **never recorded** in the audit row or anywhere else in PSA.
- **One-click, no-confirm (owner sign-off):** remote control opens on a **single click for any authenticated staff user, with no per-action confirmation dialog**. This is a deliberate, lower-assurance decision relative to P3's destructive-action confirm gate — accepted for daily-use convenience. Unauthenticated requests are rejected by the `auth` middleware (logged to the app log, not `tactical_action_logs`).
- **Limitation — fire-and-forget sessions:** the MeshCentral deep-link is fire-and-forget. PSA records that a session was **opened**, not its duration or when it closed. Session duration/close tracking would require a MeshCentral webhook integration, which is not in scope here.
- **Audit volume:** remote-control opens are a high-frequency action and are now the highest-volume writer to `tactical_action_logs` in day-to-day use. A `tactical_action_logs` retention policy is a tracked follow-up (no automated purge yet).
- **Least-privilege note:** the MeshCentral endpoint (`GET /agents/<id>/meshcentral/`) requires only the **Read Agents** permission already in the service role — no additional Tactical permission is needed.

**Deferred (tracked, not in this release):**
- Bulk / multi-agent actions + a queued `RunTacticalActionJob` with count-confirmation and the async result path (`recover mode=tacagent` surfacing); business-hours / maintenance-window awareness → bead **psa-d76b**. (The single-agent remote actions — reboot, shutdown, cmd, recover `mode=mesh`, maintenance toggle — shipped here; the bus's `execute()` is synchronous, so anything needing the queued/async path is tracked there.)
- Request-time peer-IP re-validation against the deny-list (DNS-rebinding TOCTOU hardening) → bead **psa-rkf6**.
- Migrating the Servosity async deploy (`enableServosityBackup`, fire-and-forget `runScriptAsync`) onto the bus → bead **psa-nfqd** (needs the async bus path, which is deferred to **psa-d76b**).
- A configurable Tactical **web** URL + fixing the asset-page "Open in Tactical RMM" link → **shipped (psa-6h5r, P4):** the `tactical_web_url` setting now targets the web dashboard (hidden when unset), see *Asset visibility* above.
- A **scheduled detail-sync cron** for `ram_gb`/`os_version` + the checks-failing count across all linked agents (so the eager fleet-compliance signals stay fresh without a manual refresh) → bead **psa-0npd**. P4 is **on-demand only** (detail-read / refresh-now); no per-agent daily fan-out is added here.
- Installer-download host check + encrypting `tactical_api_url` at rest → deferred (the save-time SSRF guard + no-redirects are the current controls).
- Optional destructive-action **reason** capture on the audit row (the "why", beyond the optional ticket link) → bead **psa-jke6**. P3 stays schema-free (no migration); for now the optional ticket link on a cmd/shutdown confirm is the per-incident traceability.
- A scheduled maintenance auto-expiry ("maintenance for 2h", then PSA un-toggles) → follow-up, not in this release.

**API schema pinning / drift guard:** Tactical exposes no versioned API contract, so PSA pins the fields it reads and ships a contract test (`tests/Feature/Tactical/TacticalSchemaDriftTest.php`) backed by **two** fixtures: `tests/Fixtures/tactical/upstream_producers.json` — the vendor's own field tuples (serializer `Meta.fields`, the `calculate_agent_checks` summary keys, model columns) captured **verbatim from the amidaware/tacticalrmm source at a pinned commit** by `python3 scripts/tactical-capture-upstream-producers.py <clone-path>` — and the human-readable trimmed contract at `tests/Fixtures/tactical/api_schema.json` (with the vendor caveats documented per schema). The drift test proves every field PSA relies on against the vendor's captured tuples, so our expectations are checked against the producer, not against a fixture we authored. Refresh by re-running the capture script against a fresh clone (and, when a live instance exists, additionally validate `api_schema.json` against a real `/api/schema/`: enable `SWAGGER_ENABLED`, `curl -s https://<tactical-host>/api/schema/`, re-trim). Both files record their provenance in `_meta`. (NIT: the P4 read shapes — `software`, `winupdate`/patches, and agent `checks` — are **not yet** pinned in that fixture; the panels read them defensively and degrade on a shape mismatch, but adding them to the drift snapshot is a follow-up.)

<!--
  P3/P4 (remote actions + visibility) — explicit setup NEGATIVES, so a future
  editor doesn't add config that isn't needed:
  - NO .env.example change: ALL Tactical config (API URL/key, web URL, site
    mapping, webhook key) is DB-backed via Setting / TacticalConfig, not env.
    P4's tactical_web_url is a plain (non-secret) Setting — same posture.
  - NO cron-table change: every P3 action is SYNCHRONOUS (the bus execute() is a
    single-target sync NATS round-trip). The bulk/async path that WOULD need a
    queued job is deferred to psa-d76b; the existing queue worker requirement is
    for webhooks/triage, unchanged here. P4 adds NO new cron either: the detail
    read (ram_gb/os_version/checks-failing) is on-demand only (refresh-now /
    detail-read); the scheduled fleet detail-sync is deferred to psa-0npd.
  - NO new PHP extensions.
  - NO README route-table change: README lists routes at the resource level and
    (by house style) omits every POST sub-action — including the already-shipped
    reboot/run-script — so the new cmd/shutdown/recover/maintenance action routes
    are intentionally NOT added there; doing so would break that consistency. P4
    adds no new ROUTES (it branches the existing asset deviceData GET + the
    refresh POST, both already controller-level), so likewise no README change.
-->

### Asset watch alerts (staff MCP tools)

Agents can ask to be told when a Tactical RMM device comes online or goes offline. The staff MCP tools `create_asset_watch`, `list_asset_watches` and `remove_asset_watch` are published only while Tactical is enabled, and each must be granted to a token by name. The legacy full-surface token never inherits them. A watch belongs to the token that created it. A fire is delivered only to that token's own signal inbox, through an MCP destination named "Asset watches for <label>" that is created on the first fire, and the token reads it with `poll_signals`. So the token must also be granted `poll_signals`. Revoking the token removes its armed watches, and a token later minted with the same label starts with none of them. The event type `asset.watch_fired` is not routable: no Alerts Hub route or relay-matrix cell delivers it to anyone else. Only assets that are linked to a Tactical agent and not also linked to NinjaOne or Level can be watched.

Optional `.env` keys: `ASSET_WATCH_POLL_MAX_AGENTS` (default 25) and `ASSET_WATCH_POLL_TIMEOUT_SECONDS` (default 3) bound the per-minute `assets:poll-watched` read. The fixed lifetimes (7 days by default, at most 30) and the 120-second freshness bound for an `online` fire are set in `config/asset_watch.php`. The `asset_watches` table is created by a migration.

### QuickBooks Online

1. Create an app in the [Intuit Developer Portal](https://developer.intuit.com/)
2. Settings > Integrations > QuickBooks Online — enter your QBO **client ID** and **client secret**
3. Click **Connect to QuickBooks** to authorize via OAuth
4. Go to Settings > QBO Client Matching to map QBO customers to PSA clients
5. **Webhooks (real-time sync, optional):** In the Intuit Developer Portal, go to your app → Webhooks
6. Set the endpoint URL to `https://psa.yourmsp.com/api/webhooks/qbo`
7. Copy the **Verifier Token** into Settings > Integrations > QBO > Webhook Verifier Token, then Save Credentials
8. Subscribe to **Invoice** events — requires a queue worker to be running (see Section 5)
9. **Autopay skip by payment term (optional, admin only):** create a payment term in QuickBooks for manually paid invoices (e.g. "Due on receipt - manual pay"), switch that term **off** in your payment processor's Invoice Skip Settings > Payment Terms, then pick it under Settings > Integrations > QuickBooks Online > **Payment term for one-off invoices** (setting `qbo_nonrecurring_sales_term_id`; the list is read live from QuickBooks). Invoices not generated by a recurring profile are then pushed with that term; recurring invoices keep the customer's default terms, and the PSA's own due date is always sent. Leaving it on *None* changes nothing.

### Microsoft Graph (Email)

1. Ensure your Entra app registration has the `Mail.Read` and `Mail.Send` **Application** permissions with admin consent (see Section 7)
2. Settings > Integrations > Microsoft Graph (Email)
3. Enter the **shared mailbox address** you want to monitor (e.g., `helpdesk@yourmsp.com`)
4. Click **Test Connection** to verify the PSA can read the mailbox
5. Emails are delivered in near-real-time via Graph webhooks, with an hourly poll as fallback
6. **(Optional)** Enable **Auto-create tickets from inbound emails** in the signature form to automatically generate tickets from known client emails that don't match an existing conversation thread. Disabled by default; auto-created tickets are P3/Incident with no assignee.

> **Note:** The Graph integration reuses the same Entra app registration and `MICROSOFT_*` credentials as SSO. No additional `.env` variables are needed.

### Calendar / Scheduling (staff MCP tools)

Calendar tools on the staff MCP surface — free/busy availability and calendar/event **reads**, plus operator-approved calendar **writes** (create / update / cancel event, and accept/decline/tentative a meeting) on behalf of an allowlisted mailbox.

1. Ensure your Entra app registration has the required **Application** permission with admin consent (see Section 7): `Calendars.Read` covers the read tools; **`Calendars.ReadWrite` is required for the write tools** (create/update/cancel/respond). The calendar tools reuse the same app registration and `MICROSOFT_*` credentials as email/SSO — **no additional `.env` variables are needed.**
2. Settings > Integrations > **Calendar / Scheduling** (AI tab)
3. Tick **Enable calendar / scheduling tools** and add one **owner/organizer mailbox UPN per line** to the allowlist, then Save.
4. Grant the tools per MCP token (Settings > MCP tokens). Reads and writes are **explicit-grant-only** — a legacy full-surface token never inherits them.

> **Off by default, and fail-closed.** The toolset ships disabled (`calendar_enabled` defaults off). The `calendar_allowed_owner_upns` allowlist is the **sole** server-side control over which mailboxes the tenant-wide Graph token may **read or act on** as calendar owner/organizer/respond-as — it replaced the Azure Application Access Policy, and it is re-checked at the moment a staged write is approved (not only when it is proposed). An **empty or unset allowlist allows no mailboxes** (nothing works until you add at least one), and only the UPNs you list are permitted. List only mailboxes you own and intend the AI to act as. External/client email addresses may be event **attendees** but must never be listed as an owner. A malformed entry is rejected on save — the list is never silently widened by dropping a bad line.
>
> **Writes are held for cockpit approval unless the token holds the per-tool *immediate* grant (the operator's control).** A **bare** grant (`calendar_create_event`) means **immediate** — its legacy pre-mode meaning (see "Staged/immediate action modes" below); `calendar_create_event:immediate` is likewise immediate. To hold **every** call for a human, grant it explicitly as **`calendar_create_event:staged`** (or simply leave the tool without an immediate grant). The token detail page always writes an explicit mode, so grants made there are unambiguous — the bare-vs-`:staged` distinction only bites when you seed a grant **by hand or via the API**, where a bare entry is silent-immediate on a tenant-wide `Calendars.ReadWrite` token. Every write **requires** a `ticket_id` (the event is back-linked to that ticket with a private audit note) and a `reason`. Cancelling a meeting is organizer-only upstream. Because these are external, non-idempotent Microsoft Graph actions, a staged write stranded mid-approval is surfaced for manual review, never auto-retried.

### AI Provider

1. Settings > Integrations > AI Provider
2. Select **Claude (Anthropic)** or **OpenAI**
3. Enter your **API key** (from [console.anthropic.com](https://console.anthropic.com/) or [platform.openai.com](https://platform.openai.com/))
4. Optionally override the default model (defaults: `claude-sonnet-4-6` for Anthropic, `gpt-4o` for OpenAI)
5. Click **Test Connection** to verify

### Staff AI Assistant

The staff-facing assistant (the chat bubble, the topbar entry, and the ticket "Ask AI" button). Toggle at **Settings > Integrations > Enable AI Assistant** (`assistant_enabled`).

- **Requires the AI Provider to be Claude (Anthropic)** — the tool loop is Anthropic-only. With any other provider, or no key, the Assistant is unavailable regardless of the toggle. The tickbox records *what you want*; whether it can actually run is a separate question, and the card states it. So an eligible install that is switched on is badged **Active**; one that is switched on but cannot run (wrong provider, or no key) is badged **Not running** and says why. Ticking the box on an ineligible install is harmless and is remembered — it takes effect as soon as the provider is fixed.
- **It is OFF by default.** A configured Anthropic key does not activate it — you must tick the box. (It previously defaulted on, so pasting a key silently enabled a write-capable assistant; changed 2026-07-21. **Upgrading from a build before that date: if your team was using the Assistant, it will be off after this deploy until someone ticks the box.**)
- **It is not read-only.** In a conversation with client or ticket context the Assistant can `create_ticket` and `add_ticket_note`. Both write immediately and are **not** held for approval, and the global `technician_kill_switch` does **not** cover this lane. In a general (no-client) conversation the tool surface is read-only.
- Turning the toggle off refuses the assistant HTTP endpoints outright, not just the on-screen chat. Existing conversations stay visible on their tickets as history.
- **What the toggle does not cover.** It stops the *staff Assistant surface* — the bubble, the ticket chat, and the `/assistant/*` endpoints. It is not a global "stop all AI writes": a staff **MCP token** granted the broad PSA tool surface can still reach `add_ticket_note` through the MCP server, which this toggle does not gate (nor does `technician_kill_switch`). To stop that lane, revoke or narrow the token grant. Knowing which control stops which lane matters most during an incident, which is exactly when someone reaches for it.

### Plivo Softphone

1. Settings > Integrations > Plivo
2. Enter your Plivo **auth ID**, **auth token**, **DID number**, **app ID**, and **webhook secret**

**IVR caller-routing endpoint (optional, used with a Plivo PHLO flow):**
PSA exposes a synchronous lookup that a Plivo PHLO HTTP-request node can call to identify the inbound caller before dialing:

- **URL:** `POST https://YOUR-PSA-DOMAIN/api/plivo/{webhook_secret}/resolve-caller`
- **Body (form-encoded — PHLO's default):** `From`, `To`, `CallUUID`
- **Response (JSON):**
  ```json
  {
    "known": true|false,      // matched anything (client/blocked/allowed)
    "client": true|false,     // matched a Person in the people table
    "blocked": true|false,
    "allowed": true|false,
    "person_id": …, "person_name": …, "person_first_name": …,
    "client_id": …, "client_name": …,
    "caller_label": "Justin – Microsoft Support" | null
  }
  ```

Suggested PHLO routing on the response: `blocked` → hang up; `allowed` → ring through (use `caller_label` in the greeting); `client` → ring through with client context; otherwise (`known` is false) → screening menu or voicemail.

**Important:** PHLO sends Plivo variables in the **request body** (form-encoded), not in headers. The endpoint reads `$request->input('From')` so either form or query string works, but the body is what PHLO uses by default.

**Phone Directory:** Manage blocked and allow-listed numbers at **Sidebar → Phone Directory** (tabs for each list, search, manual add, bulk remove). One-click block or allow from any inbound call detail page. `resolve-caller` checks the directory before the people lookup; allow-listed entries return their `caller_label` so the PHLO can announce non-client vendors and outside techs by name.

### Call Transcription

Transcribes call recordings using OpenAI Whisper (speech-to-text) and analyzes them with your configured AI provider.

1. Settings > Integrations > Call Transcription
2. Enter an **OpenAI API key** for Whisper (if your AI provider above is already OpenAI, this is optional — it reuses that key)
3. Optionally enable **Auto-transcribe** to automatically transcribe calls with recordings
4. Set a **minimum duration** (default 30 seconds) to skip short calls
5. Click **Test Whisper** to verify the key works

**Manual transcription:** On any call detail page with a recording, click the **Transcribe** button.

**Speaker identification (optional):** Install `ffmpeg` for automatic speaker labeling. Plivo recordings are stereo (one speaker per channel); ffmpeg splits them for independent transcription. Without ffmpeg, transcription works but speaker identification relies on AI heuristics (less accurate).

```bash
sudo apt install -y ffmpeg
```

**Important:** For auto-transcription to run in the background without blocking webhook responses, set `QUEUE_CONNECTION=database` in your `.env` and ensure a queue worker is running (`php artisan queue:work`). With `QUEUE_CONNECTION=sync`, transcription still works but runs synchronously after each webhook response.

**Troubleshooting:**
- "Transcription is not configured" — Add an OpenAI API key in Settings > Integrations > Call Transcription, or set your AI provider to OpenAI with a valid key
- Transcription stuck on "Processing" — Check `php artisan queue:work` is running (if `QUEUE_CONNECTION=database`), or verify the job completed in `failed_jobs` table
- "Recording too large for Whisper" — OpenAI Whisper has a 25 MB file size limit. Very long recordings may exceed this

### AI Ticket Triage

Automatically classifies, enriches, and prepares new tickets for technician review. Deterministic stages (junk filter, contact resolution, asset matching) work without an AI API key. AI stages (classification, technical analysis, conversation review) require the AI provider configured above.

1. Settings > Integrations > AI Ticket Triage
2. Enable **AI Triage** (master toggle)
3. Optionally enable **Auto-triage new tickets** to run the pipeline on every ticket creation
4. Optionally enable **Auto-review open tickets** for hourly conversation analysis (recommend-only, no auto-close)
5. Set a **Default Assignee** (fallback when the client has no primary tech)
6. Set a **System User** (the user identity AI uses for notes and status changes — defaults to the first user)

**Manual triage:** On any ticket detail page, click the **Run Triage** or **Review** button in the AI Triage sidebar card.

**Important:** Triage runs as a queued job. Set `QUEUE_CONNECTION=database` in your `.env` and ensure a queue worker is running (`php artisan queue:work`). See the queue worker setup in the Call Transcription section.

**What the pipeline does:**
- **Junk Filter** — auto-closes spam, OOO replies, bouncebacks (deterministic pattern matching)
- **Contact Resolution** — links unlinked tickets to the correct client/contact by email, hostname, or RMM device
- **Classification** — AI determines managed/break-fix/no-contract, prepaid status, coverage (requires AI)
- **Asset Assignment** — links the relevant workstation to the ticket
- **Technical Analysis** — AI writes a detailed private tech note with resolution steps, similar past tickets, device health (requires AI)
- **Conversation Review** — hourly cron assesses open ticket status and writes recommendations (requires AI)

**Cost control:** Per-run token budget (default 200K) and daily token ceiling (default 2M) prevent runaway API spend. Token usage is tracked on each triage run.

**Search keyword backfill:** Triage stamps `search_keywords` on every ticket it processes so future searches find related tickets. To populate keywords on tickets that pre-date the triage run, use:

```bash
# Open tickets + tickets closed in the last 30 days; skips tickets that already have keywords
php artisan tickets:backfill-keywords

# Common flags
php artisan tickets:backfill-keywords --limit=50 --dry-run
php artisan tickets:backfill-keywords --force        # re-run on already-keyworded tickets
```

**SLA deadline recalculation:** Ticket SLA deadlines (`response_due_at`, `due_at`) are stamped at creation from the contract's `sla_terms`, anchored on the open time. After you change a contract's SLA terms — or import tickets that lack deadlines — re-derive them with:

```bash
# Open tickets only, anchored on each ticket's opened_at (falls back to created_at)
php artisan tickets:recalculate-sla

# Preview without saving
php artisan tickets:recalculate-sla --dry-run

# Scope to one client or one ticket
php artisan tickets:recalculate-sla --client=42
php artisan tickets:recalculate-sla --ticket=1234

# Include resolved/closed tickets (rewrites historical deadlines — use deliberately)
php artisan tickets:recalculate-sla --all

# Also null a deadline when the contract no longer defines hours for the ticket's priority
php artisan tickets:recalculate-sla --clear-missing
```

Tickets without a contract, or whose contract carries no `sla_terms`, are skipped. The command is idempotent — re-running it without changing terms reports `updated=0`.

### AI Intake (front door)

The intake front door decides what an inbound **call** or **email** becomes: a brand-new ticket, or a reply attached to the ticket it belongs to. **Each channel is gated independently**, so you can hand one channel to an external agent without disturbing the other.

Settings > Integrations > **AI Intake**.

| Setting key | Default | What it gates |
|---|---|---|
| `intake_call_enabled` | *unset* → inherits `intake_enabled` | Call intake. Off ⇒ a transcribed call **never creates a PSA ticket** (`TranscriptionService` queues no `CallIntakeJob`, and `CallIntakePipeline` no-ops). The call is still recorded, transcribed and listed under Calls. |
| `intake_email_enabled` | *unset* → inherits `intake_enabled` | Email intake. Off ⇒ inbound email skips the attach-vs-create router and auto-creates a ticket exactly as it did before intake existed. |
| `intake_enabled` | *unset* (off) | **Legacy master.** Retained for backward compatibility only: it is the fallback a channel inherits when its own key has never been set. Once a channel key exists, that key wins for that channel. |

**Turn calls off when an external agent owns call→ticket.** If a Gas City / Chet-style agent is creating tickets from calls, leaving PSA-native call intake on means two systems ticket the same call — duplicates and manual merges. Switching *calls* off removes PSA from that race while inbound *email* intake keeps working.

**Upgrading an existing deployment:** nothing changes on deploy. A box that only has `intake_enabled` set keeps its exact current behaviour on both channels, because each per-channel gate inherits it while unset. The moment you press **Save** on the AI Intake card, both per-channel keys are written explicitly (an unchecked box persists `0`, not "absent"), and they take precedence from then on. `intake_enabled` is never rewritten by the card.

> **Note:** whether inbound email creates tickets *at all* is governed by the separate **Auto-create tickets from email** setting (`email_auto_ticket`), not by `intake_email_enabled`.

**Held-first:** these are enable/disable switches only. Intake never auto-acts on its own — a suggested attach is surfaced for operator review unless you separately set the (default-null) `intake_attach_auto_threshold` / `intake_spam_block_auto_threshold` thresholds.

### Daily Technician Briefing

Emails each active technician a personalized start-of-day digest: their open tickets (with age + priority), tickets at risk of an SLA breach today, alerts on their clients that broke overnight, voicemails still awaiting a callback, and one or two AI-suggested next actions. The `briefing:send-daily` command runs every minute and self-gates to fire once per operator-local day; per-technician idempotency is enforced by the `daily_briefings` table (unique per user + date), so a re-run never double-sends.

**Ships dormant** — nothing is emailed until you enable it. The feature is configured through the `settings` table (no dedicated Settings UI card yet):

| Setting key | Default | Purpose |
|-------------|---------|---------|
| `briefing_enabled` | `0` (off) | Master toggle. Set to `1` to start sending. |
| `briefing_time` | `07:00` | Operator-local time (HH:MM) the briefing fires. |
| `briefing_overnight_hours` | `16` | How far back "overnight" reaches when collecting alerts. |
| `briefing_max_tickets` | `15` | Max open tickets listed in full before collapsing to "…and N more". |
| `briefing_ai_suggestions` | `1` (on) | Whether to include AI-suggested next actions (degrades gracefully to none when AI is unconfigured). |

**Requirements / behavior:**
- **Outbound email** must be configured (the Microsoft Graph shared mailbox — see the Microsoft Graph section). Without it the command logs a warning and no-ops.
- **AI suggestions** use the configured AI provider (cheap Haiku tier). If AI is not configured the briefing still sends, just without the suggestions section.
- **Recipients** are active internal users whose role is Technician or Administrator (Billing and Contractor roles, and contractor-flagged users, are excluded). Technicians with an empty briefing (nothing to report) are skipped.
- **Opt-out** is per technician via **Settings > Notification Preferences → "Daily briefing"** (on by default).
- **"Their clients"** for the alerts/voicemails sections is resolved from each client's assigned **primary technician**; a deployment that does not set primary techs still receives the ticket-based sections.

Preview or target manually:

```bash
php artisan briefing:send-daily --dry-run          # list who would be briefed, no send
php artisan briefing:send-daily --user=42          # send only to user 42 (respects idempotency)
```

### Teams Bot (PSA-native assistant)

A PSA-native Microsoft Teams bot (Azure Bot / Bot Framework). Configure under **Settings > Integrations > Teams Bot** — no `.env` variables; the App ID and tenant ID are stored as plain settings and the Entra client secret is stored encrypted at rest (masked, write-only — leave blank to keep the current secret).

1. In the Azure portal, create an **Azure Bot** resource and point its **messaging endpoint** at `https://psa.yourmsp.com/api/teams/messages`.
2. Copy the bot's **Microsoft App ID** and **tenant ID** into the panel, and paste a fresh **client secret**.
3. Inbound messages are verified **fail-closed** against the Bot Framework signing keys (issuer `https://api.botframework.com`, audience = your bot App ID; `firebase/php-jwt`, no extra dependency). The endpoint is throttled (120/min) and rejects (401) when unconfigured or unverified.
4. Each sender is mapped to the **real staff member** by their Entra object ID (`users.microsoft_id`, set at SSO login) — never a shared service account; unknown senders are audited and ignored.
5. Ships **dormant** behind the **Enable Teams Bot** toggle (default off). While dormant the endpoint authenticates, identifies, and acks; the conversational loop is a later increment.

### Mesh Email Security

Syncs license counts from Mesh for automated billing.

1. Settings > Integrations > Mesh Email Security
2. Enter your **API key** (from the Mesh admin portal under Settings > API)
3. Optionally change the **Base URL** (defaults to `https://hub-us.emailsecurity.app`)
4. Click **Test Connection** to verify
5. Go to Settings > Mesh Customer Mapping to map Mesh customers to PSA clients
6. Licenses sync daily at 04:30, or run `php artisan mesh:sync-licenses` manually

**Quarantine release (staff MCP).** `mesh_release_quarantined_email` sends plain **Deliver only**, never an “& Allow” variant and never an allow rule, for one queue id returned by that client's `mesh_search_email_logs` within 24 hours. Pass `client_id`, a matching `ticket_id`, `queue_id` and a non-empty `reason`; optional `recipient` narrows the served row's recipients. Release only when Charlie has said to release that specific item; release on a clean verdict alone remains undecided. The tool requires a named token grant (grant changes are Charlie's), Mesh switched on and a configured key with customer-admin access or `partner_access`; otherwise the release is answered 401/403, the tool reports failed and does not retry. Every reported HTTP status is worded as answered by the Mesh host (or something in front of it), because the PSA does not measure which of them answered. A 4xx answer, or a request refused before anything left the PSA, reports failed; a 3xx, 5xx, transport error after sending or any other error reports outcome-unknown, because Mesh may have acted on it. It appends an attempted audit row before sending, a correlated outcome row afterwards, and an internal ticket note with recipient count only. Delivery is confirmed only by fresh “Email delivered” events covering every targeted recipient; a 2xx without that proof reports “Mesh accepted the release; delivery not yet confirmed in the log”, including a failed read-back. Read-back is once, immediately; no PATCH is automatically retried. Delivered, requested-not-confirmed and outcome-unknown audit outcomes refuse another release for the same queue id, as does an attempted row with no correlated outcome (for example after the outcome write failed or the worker stopped mid-call); only a failed outcome leaves the queue id releasable. ISO year/week (`oW`) is derived from the served timestamp; that derivation remains unverified against Mesh. No new settings or schedule are added.

**Scheduled Mesh commands.** `mesh:sync-licenses` (daily at 04:30) and `mesh:reap-allow-rules` (hourly) are scheduled only while Mesh is switched on (`mesh_enabled=1`, the default) AND a `mesh_api_key` row is stored. The schedule checks only that the row exists; it does not decrypt or check the key. With Mesh switched off, or no key stored at all, neither runs and neither logs anything.

When a key IS stored but the PSA does not send it, each scheduled run refuses before any Mesh call, exits with failure status (1), and logs one warning. This covers a blank key, `0`, a key holding a carriage return or line feed, and a row that no longer decrypts (for example after an `APP_KEY` change). The warnings are:

- `[MeshSyncLicenses] Mesh has a stored API key the PSA does not send (<reason>). Replace it in Settings → Integrations. No Mesh licenses were synced on this run.`
- `[MeshReapAllowRules] Mesh has a stored API key the PSA does not send (<reason>). Replace it in Settings → Integrations. No allow rules were reaped; expired rules are not being removed and may still be live upstream.`

For a blank key, `Mesh is not configured. Add API key in Settings → Integrations.` (reaper: `Add the API key`) stands in place of `Mesh has a stored API key … Integrations.`. A row that does not decrypt also logs `[MeshConfig] The stored Mesh API key could not be decrypted (<exception class>); …` once per run. With a usable key, `mesh:sync-licenses` exits 1 when its result counts any client error, and `mesh:reap-allow-rules` exits 1 when any expired rule was left unresolved or failed; a run that completes with none exits 0. Run by hand while Mesh is switched off, `mesh:sync-licenses` prints that Mesh is switched off, syncs nothing and exits 0.

### CIPP / Microsoft 365

Syncs M365 license counts from CIPP (CyberDrain Improved Partner Portal) for automated billing.

1. Create an Azure AD app registration with **client credentials** (client_id + client_secret)
2. Settings > Integrations > CIPP / Microsoft 365
3. Enter your **CIPP API URL** (e.g., `https://your-cipp.azurewebsites.net`), **Azure AD Tenant ID**, **Client ID**, **Client Secret**, and optionally **Application ID** (defaults to Client ID)
4. Optional MCP relay: create a dedicated CIPP API client with MCP Access + Readonly, store its **MCP Client ID** and **MCP Client Secret**, then enable **MCP relay enabled** after a smoke test. The relay uses `POST /api/ExecMCP?tools=...` for the existing `cipp_*` read tools and is disabled by default.
   **CIPP v11 and later** no longer accept that app-only sign-in at ExecMCP. They take a *delegated* token for the shared **CIPP-MCP** resource app, and the PSA obtains one once through **Connect CIPP MCP**:
   - Set **MCP backend host** to the CIPP-MCP app's Application ID URI (stored as `cipp_mcp_backend_host`). The sign-in requests `openid profile <that URI>/user_impersonation offline_access` (`openid profile` so Microsoft returns the signed-in account); refreshes request `<that URI>/user_impersonation offline_access`.
   - On the MCP client app registration (the API client with MCP Access), add the PSA callback `https://<your-psa>/auth/cipp-mcp/callback` as a redirect URI. Whenever an **MCP Client Secret** is saved, the PSA sends it with the sign-in and every refresh. Choose one:
     - **Public (Mobile/desktop) redirect:** a public client must send no secret, so if one is saved (for example from the pre-v11 app-only setup), an admin ticks **Remove stored MCP client secret** under the MCP Client Secret field and saves **before** clicking Connect. From then on neither the sign-in nor any refresh sends a secret.
     - **Web redirect:** keep the secret saved and current. It is sent with the sign-in and every refresh.
   - An admin clicks **Connect CIPP MCP** and signs in as a dedicated CIPP service account holding a Readonly or custom role, never a personal admin. The flow is authorization code + PKCE (S256).
   - The refresh token is stored encrypted (`cipp_mcp_connector_refresh_token`) and refreshed silently, and a rotated token is saved. The panel shows the signed-in account, when it connected, and the access-token expiry.
   - If a refresh fails, the panel shows **Refresh failed** with the vendor error code, and ONE operator alert (source CIPP, titled "CIPP MCP sign-in expired: reconnect required") is raised per failure episode. It resolves on the next successful refresh. Reconnect to fix it.
   - After any failed MCP sign-in, further sign-ins are skipped for 60 seconds, and the curated `cipp_*` reads are answered over the REST API meanwhile.

   **Connect CIPP MCP: one-time checklist, in order.** The **MCP Client ID** is required for Connect; only the MCP Client Secret is optional (legacy/Web redirect).
   1. **Save the IDs.** Azure AD Tenant ID (Entra → Overview → Tenant ID) and MCP Client ID (CIPP → Integrations → CIPP-API, the client with MCP Access). Both are GUIDs.
   2. **Save the MCP backend host as the bare Application ID URI** from Entra → App registrations → All applications → CIPP-MCP → Expose an API → Application ID URI, e.g. `api://…` or `https://<cipp-backend>.azurewebsites.net`. Do **not** paste the MCP connector URL (`…/api/ExecMCP`). On save the PSA strips any path, trailing slash and whitespace.
   3. **Register the PSA callback.** Entra → App registrations → *your MCP client app* → Authentication → Add a platform → **Mobile and desktop applications** → add `https://<your-psa>/auth/cipp-mcp/callback` exactly as the panel shows it (AADSTS500113 = no redirect URI at all; AADSTS50011 = this URI missing or different). CIPP's MCP tab **Save Redirect URIs** does not add the PSA callback.
   4. **Public client flows (no secret).** Same Authentication page → Advanced settings → **Allow public client flows: Yes**. A Mobile and desktop redirect must send no secret, so if an MCP Client Secret is stored, tick **Remove stored MCP client secret** and save. AADSTS7000218 means Microsoft required a secret and the PSA sent none (the PSA sends one whenever one is stored). If the callback is registered under **Web**, which requires a secret, move it to **Mobile and desktop applications** or save the app's secret as the MCP Client Secret. (Web redirect instead: keep the secret saved and register the callback under Web. Public client flows are not needed.)
   5. **Consent.** If Microsoft returns AADSTS65001, run CIPP → Integrations → CIPP-API → MCP → Actions → **Save to Azure**, or grant admin consent on the MCP client app's API permissions.
   6. **Conditional Access (AADSTS53003, one-time).** 53003 at the code exchange means your own Conditional Access policy blocked the token redeem from the PSA server (its IP is not a trusted location / not a compliant device). Create a **dedicated CIPP service account** (Readonly or custom CIPP role), exclude it from the blocking policy (Entra → Protection → Conditional Access → Policies → *the policy* → Users → Exclude), and sign in as that account when you Connect. Do not exclude a personal admin.
   7. Click **Check setup** on the CIPP panel (admin only). It shows one pass / fail / can't-check line per item above, each with its fix. Steps 3–4 and the client app's existence are shown as **can't check**: the PSA has no permission to read app registrations and asks you to confirm them in Entra. Then click **Connect CIPP MCP**.

   A failed sign-in shows the AADSTS code with one plain-English sentence and its fix (500113, 50011, 53003, 65001, 7000218); any other code is shown as the code with a generic line. Microsoft's error text is never shown.
5. Click **Test Connection** to verify OAuth2 and tenant list retrieval
6. Go to Settings > CIPP Tenant Mapping to map CIPP tenants to PSA clients (uses `defaultDomainName` as the tenant filter)
7. Licenses sync daily at 04:45, or run `php artisan cipp:sync-licenses` manually
8. **Contact sync** (optional): Enable "Sync M365 users to contacts" toggle in the CIPP card on the Integrations page. This syncs M365 users as client contacts (daily at 05:55). On the Tenant Mapping page, optionally select a security group per tenant to filter which users sync — if no group is selected, all tenant users are synced. Synced contacts are created with portal access disabled. Run `php artisan cipp:sync-contacts` manually, or use `--dry-run` to preview changes before writing. Use `--client=X` to sync a single client.
**Password reset request claims (B2):** This is the first migration in the cooldown-removal series. Before enabling this code, run the normal deployment migrations and verify `password_reset_claims_target_unique` exists on `password_reset_claims`, covering `(client_id, person_id)` uniquely. The claim is an atomic unique-key insert at direct execution and held approval; staging does not claim. It has no expiry or reaper. A definite CIPP answer releases it; transport exceptions, 5xx and unrecognised answers retain it. It measures the request window, not eventual Microsoft/on-prem password writeback.

If a refusal names a retained claim, **check CIPP logs for that user first** and establish that no reset request remains in progress. An authorised shell operator can then run `php artisan cipp:clear-reset-claim <claim-id> --operator='<your name>' --reason='<reconciliation reason>' --checked-cipp-log`. The operator label is the shell operator's attestation, not web authentication. Do not put a password in either option. The command records the claim id, original holder/start, operator and reason in the MCP audit log and clears that exact id in one transaction. Never clear merely because time passed: clearing an active request permits another mint. Do not roll back/drop this table with held claims without operator reconciliation; reverting application code alone reinstates the old timer, not in-flight exclusion.

9. **MCP catalog sync** (optional): Click **Sync MCP Catalog** to import CIPP's currently-advertised MCP tool list for staff MCP token grants. Dynamic read-only tools require explicit per-token grants; CIPP write-class tools are grouped as sensitive and fail closed at execution time. Enable **Auto-sync MCP catalog weekly** only after MCP credentials are saved, or run `php artisan cipp:sync-mcp-catalog` manually.

### Carbon Connect (MCP)

**Staff approved hardware lists:** after the normal migrations, Settings > Integrations > Carbon also has **Client hardware ordering (Carbon)** (default off) and **Hardware shipping country** (default `USA`). An admin can enable the switch only while Carbon MCP is live. Clients > Hardware lets staff map an existing Carbon customer, maintain approved models and sell prices, and set the separate per-client ordering flag (default off). Mapping reads and writes require the hardware tenant switch as well as Carbon MCP live. After the normal migrations create `client_hardware_orders`, the portal Hardware page shows approved sell prices and the client's PSA address with the tenant country. The page and its submit return 404 unless the hardware tenant switch, Carbon MCP live, the client's Carbon mapping and its ordering flag are all on. Only company-wide contacts can submit, at most 3 submits per 5 minutes; personal-access contacts are read-only and see only their own requests. Each submit reserves a PSA idempotency key before one `create_draft_order` attempt and opens a ticket. Ambiguous responses remain reserved: check Carbon before any manual retry. The hourly `carbon:sync-order-status` read stores Carbon's order status without showing it to clients; "Your requests" keeps the PSA submission label. Open requests (no stored status, draft, quote or payment_authorized), including those on the failed-read list, always come before paid or partly refunded requests within the 25-request cap. Paid and partly refunded requests are re-read no sooner than a day after the last successful read, only while less than 90 days old (from the request's created_at). A refused or throwing read leaves the row unchanged and may be tried again next hourly run; this is not an attempt limit. Both record the latest failure time in the default cache, sorting after unfailed requests within their status group, least recently failed first. Entries expire individually after 24 hours without another failed read and are pruned before selection when no longer selectable; successful reads remove their entries. Cache loss resets this ordering. Canceled requests are never re-read. No additional credentials are needed. Approved-list maintenance uses only `list_customers` and `get_product`; ambiguous/configurable products are refused. Below-cost prices require explicit confirmation. The `hardware_*` tools require explicit staff token grants under PSA reads / records, a required `client_id`, and both tenant switches on. Client-facing copy remains draft pending approval.

Passes every tool Carbon Systems' Carbon Connect MCP server publishes (product sourcing, configuration, quotes and draft orders) through to staff MCP tokens as `carbon_*` tools, the same way CIPP's catalogue tools are passed through. Carbon's REST `/v1` API and its API key are not used.

1. Settings > Integrations > **Carbon Connect (MCP)** > **Connect Carbon** (admin only). PSA reads Carbon's OAuth metadata from `https://api.carbonsys.com/mcp`, registers itself once with Carbon (dynamic client registration; the client id and the encrypted client secret are stored as `carbon_mcp_client_id` / `carbon_mcp_client_secret`), then sends you to Carbon to sign in. The flow is authorization code + PKCE (S256) and requests all five Carbon scopes: `mcp:read mcp:products:write mcp:orders:draft mcp:companies:write mcp:customers:write`.
2. Sign in with the Carbon Connect account PSA should act as. The refresh token is stored encrypted (`carbon_mcp_refresh_token`) and refreshed silently; a rotated token is saved. The card shows who connected, when, the granted scopes and the access-token expiry. If a refresh fails, the card shows **Refresh failed** with the error code: the last refresh failed and PSA retries it on the next Carbon call, so a passing outage clears itself; if it keeps failing, an admin reconnects.
3. The tool catalogue loads as part of the sign-in: back on Settings the message says how many Carbon tools were loaded. If loading fails, the sign-in is kept and the message says so; click **Sync tools now** (or run `php artisan carbon:sync-mcp-catalog`) to retry, and use the same button whenever Carbon adds or removes tools. Every tool Carbon advertises is added or updated, and a tool Carbon stops advertising is deactivated. A tool whose `readOnlyHint` annotation is `true` is a read; anything else (no annotations, `readOnlyHint` false or missing) is a sensitive write, exactly as for CIPP's catalogue. The catalogue also syncs daily at 06:07.
4. Turn on **Offer Carbon tools on MCP**. It cannot be turned on before a sign-in. While it is off, or Carbon is signed out, no token can list or call a `carbon_*` tool and the daily sync is skipped.
5. Grant tools per token on Settings > MCP tokens, under the **Carbon Connect** card (reads in its Read tier, everything else under **Write & draft**). Carbon tools are explicit-grant-only: the legacy full-surface token never gets them. There is no further approval step; the grant is the decision.
6. Every call writes one staff MCP audit row with the tool name, outcome and duration. Its arguments are recorded as names only (`argument_keys`), and Carbon's results and error text are never written to the audit log or the application log.
7. **Sign out** (admin only) deletes the local connection. When a readable refresh token is stored and Carbon's metadata names a revocation endpoint, PSA first asks Carbon to revoke it; otherwise nothing is sent to Carbon. The message shown after sign-out says which happened: the token was revoked at Carbon (Carbon answered the revocation with success), nothing was sent to Carbon, or Carbon did not confirm the revocation. The local token is deleted in every case.

### Stripe (Invoicing)

Alternative to QuickBooks Online for invoice creation and payment tracking. Each MSP deployment uses one billing backend (QBO or Stripe), not both.

1. Get your **Secret Key** from [Stripe Dashboard → API keys](https://dashboard.stripe.com/apikeys) (starts with `sk_test_` or `sk_live_`)
2. Settings > Integrations > Stripe
3. Enter your **Secret Key** and select **Mode** (Test or Live)
4. Click **Test Connection** to verify
5. Go to Settings > Stripe Customer Matching to map Stripe customers to PSA clients (auto-match available by name or email)
6. Generate an invoice from a recurring profile, then use the **Push to Stripe** button on the invoice detail page
7. Optionally enable **Auto-push draft invoices** to push automatically every 4 hours
8. Payment status syncs every 4 hours — paid invoices in Stripe are marked Paid in the PSA
9. Stripe Tax: if enabled in your Stripe account, tax is automatically calculated when invoices are finalized. Tax amounts sync back to the PSA.
10. Product sync: `php artisan stripe:sync-products --import` imports Stripe Products as SKUs, `--push` pushes local SKUs to Stripe
11. **Import historical invoices**: Click **Import Invoices** on Settings > Integrations (Stripe card), or run `php artisan stripe:sync-invoices --import`. To re-import from scratch: `php artisan stripe:sync-invoices --import --full`

### BenjiPays (portal Pay Online)

Optional. Lets the client portal's **Pay Online** button open a BenjiPays *applied* (invoice-tied) payment link instead of the Stripe hosted page, so a partially paid QuickBooks invoice is presented with its remaining balance. See `docs/benjipays-stage1.md` and `docs/benjipays-stage2.md`.

1. Generate an API key in your BenjiPays merchant account with the `organizations:payment-links:create` scope (the key owner needs the `companyAdmin` mapping)
2. Settings > Integrations > BenjiPays: enter the **API Key** (stored encrypted; admin only) and click **Test connection**
3. On a client-payable invoice with a QuickBooks id, an administrator can click **Preview BenjiPays link** on the invoice page to mint a link and see the amount the vendor presents. Minting takes no payment.
4. Turn on **Use BenjiPays for portal Pay Online** (admin only; setting `benjipays_pay_online`, default off). Invoices without a QuickBooks id, and every invoice while the switch is off, keep the Stripe link.

**Auto Processing Forecast read (optional).** The staff MCP read tool `benjipays_autopay_forecast` asks BenjiPays whether one QuickBooks invoice will be auto-charged on a run date and why (`GET /v2/autoprocessing-forecast`, read-only). It uses the same stored key, which needs the additional scope `organizations:autoprocessing:read`; without it the tool answers with a plain 403 message naming that scope. Like every PSA read tool it must be granted to a token explicitly. It returns no customer, amount or payment-method details.

**Client payment reads (optional).** Three more staff MCP read tools use the same stored key, each needing its own extra scope: `benjipays_list_transactions` (`organizations:transactions:read`), `benjipays_get_invoice` (`organizations:invoices:read`) and `benjipays_get_customer_payment_methods` (`organizations:payment-methods:read`). All are GET-only. They take a PSA client or PSA invoice, never a BenjiPays id, and refuse a client with no QuickBooks customer mapping. Payment methods and transactions are reduced to method type and last four digits. A missing scope gives a plain 403 message naming it. Each must be granted to a token explicitly.

**Sent emails and settings reads (optional).** `benjipays_list_sent_emails` (`organizations:emails:read`) lists the emails BenjiPays sent about one PSA client (date, type, status, recipient masked to its first letter and domain); it uses the same client fence. `benjipays_get_settings` (`organizations:settings:read`) reads the merchant organization's own auto-processing, skip, surcharge and portal flags; it has no client fence because the settings are organization-wide, and it returns no keys, URLs, addresses or free text. Both are GET-only and must be granted to a token explicitly.

No BenjiPays call is made from tests or CI.

### Tier2Tickets / HelpDesk Buttons

Desktop shortcut/application that lets MSP clients submit support tickets directly from their workstation. Uses a ConnectWise Manage API compatibility layer built into Sound PSA.

**PSA-side setup:**
1. Settings > Integrations > Tier2Tickets / HelpDesk Buttons
2. Click **Generate New API Key** — copy the key immediately (it won't be shown again)
3. Optionally select a **System User** for audit trail attribution on T2T-created tickets
4. Note the **API URL** shown in the card (e.g., `https://psa.yourmsp.com/api/tier2tickets`)

**T2T-side setup:**
1. In Tier2Tickets admin panel, set **Integration Type** to **ConnectWise Manage**
2. Enter the API URL from the PSA settings card as the **Server URL**
3. Enter any value for **CompanyId** (e.g., your MSP name) and **PublicKey** (e.g., `t2t`)
4. Enter the generated API key as the **PrivateKey**
5. Submit a test ticket from a real HelpDeskButton device to verify

**Notes:**
- Tickets created via T2T appear with source "Helpdesk Button" and are automatically linked to the contact (by email) and asset (by hostname)
- Status updates in the PSA are pushed back to T2T via webhook callbacks (requires a queue worker — see Call Transcription section for queue setup)
- The API URL path includes `v4_6_release/apis/3.0/` — this is normal and matches the ConnectWise Manage API format that T2T expects

**Press report read over staff MCP (optional).** The staff MCP read tool `get_hdb_report` returns the HelpDesk Buttons report for one press (normalized diagnostics plus the Instant Replay sprite) from the HDB note the PSA captured on a ticket. It is published only when the card's **Integration enabled** switch is on and a **Reports API** key is saved in the same settings card; otherwise it lists as `unavailable_config`. The tool returns end-user desktop screenshots, so like `get_ticket_attachment` it is never inherited by a full-surface token and must be granted to a token by name.

### Huntress (License Sync)

Sync EDR agent counts and ITDR user counts from Huntress for license billing.

1. Settings > Integrations > Huntress EDR / ITDR (Licensing tab)
2. In the Huntress portal, create a **user API key** for the Huntress user the PSA should act as (Huntress has deprecated the account-level API key), and enter it as the **API key** and **API secret**. The key carries that user's permissions: a read-only user's key gives reads only, and escalation resolution needs a user whose role may resolve them.
3. Click **Test Connection** to verify
4. Go to **Organization Mapping** to map Huntress organizations to local clients
5. Click **Sync Licenses Now** or wait for the daily 05:00 cron
6. Escalation resolution uses the same key pair. It is available only to MCP tokens granted it on Settings > MCP tokens, and every resolve waits for a person's approval in the cockpit. An install that saved a separate user API key pair before the card moved to one key pair keeps resolving with that earlier pair until an administrator ticks **Clear the earlier user API key pair** and saves.
7. Optional, only if Huntress is deployed through Tactical RMM: run `php artisan huntress:setup-tactical-org-key-field` once. Huntress must be switched on, and Tactical configured and switched on, in Settings > Integrations. It shows what it would do and changes nothing; add `--write` to apply it. It finds the Tactical client text field `huntress_org_key`, creates it if it is missing, and saves its ID in the PSA. It only creates or records the field definition and writes no client's value. It refuses a field that has a text default, because a script would get that default for every client without its own key; clear the default in Tactical first (if the field is marked Required, untick that too). It also refuses a text field that holds a checkbox or list default, which Tactical's form does not show for a text field (the message names the API call that clears it). If the field has both kinds of default, the message names both things to clear. It also refuses a field whose defaults Tactical's answer does not show, or shows in an unexpected form. If it created the field in the same run and then refuses it, the field stays in Tactical; the command does not delete it. If a different ID is already saved it refuses too: run it with `--clear --write`, which clears the saved ID and leaves the field in Tactical, then run it again.

**Read tools:** Staff MCP reads cover organizations, escalations, incident reports and their comments/remediations, SIEM queries and log sources (including misconfigured sources), identities, signals, unwanted access rules, known VPNs, agents, external ports, remote access connections, summary reports and platform actions. SIEM query requires the account's SIEM feature. Some endpoints require a key with wider scope; on those reads a 403 returns an error saying the API key in Settings may lack access to that endpoint, never an empty list. In the 2026-11-12 UTC check, the current key returned 403 on six families: SIEM log sources, identities, unwanted access rules, known VPNs, external ports and remote access connections. Remote access connections require a mapped client and rely on the vendor-side organization filter because rows have no organization field; results are capped at 500 newest rows without paging. Known VPNs are account-level and refuse client-scoped calls. Unwanted access rules return only rules applied to a mapped organization; account-level and other rule scopes are dropped and counted on every call, scoped or not, and refused on get. A platform actions list scoped to one client or organization drops and counts actions shared with another organization. No new settings or schedule are required.

### Huntress (Incident Tickets)

Receive security incident reports from Huntress as tickets via ConnectWise-compatible webhooks.

**PSA-side setup:**
1. Settings > Integrations > Huntress Incident Reports (Communications tab)
2. Click **Generate New Credentials** — copy all four values immediately
3. Optionally select a **System User** for audit trail attribution

**Huntress-side setup:**
1. In the Huntress portal, go to **Integrations > ConnectWise Manage**
2. Enter the **ConnectWise Host** from the PSA settings card
3. Enter the **Company ID** and **Public Key** from the PSA settings card
4. Enter the **Private Key** from the PSA settings card
5. Huntress will automatically send incident reports as tickets

**Notes:**
- Incident severity maps to priority: CRITICAL → P1, HIGH → P2, LOW → P3
- Tickets are created with source "Huntress" and type "Incident"
- Assets are linked by hostname match when available
- Post-remediation updates set tickets to "Resolved" (not "Closed") for human verification

### UniFi (Network Telemetry — read-only)

Give the AI technician read-only visibility into client network and WAN/ISP state, so an
internet or access-point fault can be evidenced without opening the UniFi console by hand.

Uses the **UniFi Site Manager API** (`https://api.ui.com`) — one API key covers every
console the UI account administers, so no per-site VPN or network reachability is needed.

1. Sign in at [unifi.ui.com](https://unifi.ui.com) with the account that administers your
   clients' consoles, and create an API key (**Settings > Admins & Users >** your admin
   **> Control Plane API Key**)
2. Settings > Integrations > UniFi (RMM tab) — paste the **API Key**, click **Test
   Connection**, and switch UniFi **on** (`unifi_enabled`, off by default). An optional
   **Base URL** override is available for non-default endpoints; blank means the default.
3. Click **Site Mapping** to map UniFi sites to PSA clients (**Auto-Match by Name**
   matches sites whose UniFi display name equals a client name). The page is one row per
   UniFi site with a client dropdown; **a client with several locations can map to several
   UniFi sites** — choose the same client on each of its site rows (a site still maps to at
   most one client). Mappings live in the `client_unifi_sites` table as the site +
   console (`unifi_host_id`) pair; the console id — which device reads require — is
   resolved server-side from the vendor's site listing, never from the form. The
   `unifi_list_sites` MCP tool shows the same list agent-side, annotated with each site's
   mapped PSA client.

**Settings keys:** `unifi_api_key` (encrypted), `unifi_enabled`, `unifi_base_url`
(optional override, defaults to `https://api.ui.com`).

**MCP tools** (all read-only, and **ungranted by default** — grant them per token under
Settings > MCP Tokens):

| Tool | Scope | Returns |
|------|-------|---------|
| `unifi_list_sites` | Account-wide | Site metadata + mapped PSA client (or null). Metadata only — no telemetry |
| `unifi_get_site_health` | Mapped client | Per-site array (`site_count` + `sites[]`) — for each of the client's sites: ISP name, WAN uptime %, open internet issues, gateway model, device counts |
| `unifi_list_devices` | Mapped client | Gateways/switches/APs (up/down status, model, IP, firmware), each tagged with its console (`host_id`); plus `consoles[]` and `skipped[]` (consoles that can't be attributed to this client alone, with a reason) |
| `unifi_get_isp_metrics` | Mapped client | WAN latency, packet loss, downtime and throughput per 5m or 1h period |

**Notes:**
- **Read-only by design.** No write, config or restart capability is implemented. The
  vendor's generic console passthrough endpoint is deliberately not exposed.
- **OFF=OFF.** Switching `unifi_enabled` off withdraws the tools from the AI surface
  entirely — it does not merely stop background work.
- **Telemetry is mapped-sites-only.** Health, device and ISP data are returned only for
  clients mapped to a UniFi site; site *metadata* is account-wide so unmapped sites can
  be discovered and mapped.
- Device state is reported per **console**, not per site — UniFi does not tag devices with
  a site. Devices are attributed to a client only from a console serving **only that
  client's** sites; a console shared with another PSA client (or serving an unmapped site)
  is **skipped** for that client — listed under `skipped[]` with a reason — while the
  client's other consoles still return their devices. A client with several locations
  aggregates devices across all its consoles.
- ISP metric retention is set by the vendor: 5-minute samples for at least 24 hours,
  1-hour samples for at least 30 days.

### Servosity (Backup Licensing)

Syncs backup account counts (M365 mailboxes, DR servers, etc.) from Servosity for license billing.

1. Settings > Integrations > Servosity Backup (Licensing tab)
2. Enter your **API Token** (from the Servosity portal)
3. Click **Test Connection** to verify
4. Go to **Company Mapping** to map Servosity companies to local clients
5. Click **Sync Licenses Now** or wait for the daily 05:45 cron

### AutoElevate (Privilege Management — read-only)

Shows a client's AutoElevate computers on its client page. Read-only against the vendor:
the PSA never writes to AutoElevate, and nothing here is billed or licensed.

**Schema:** the stage-2 migration adds one nullable, indexed column,
`clients.autoelevate_company_id` (the AutoElevate company UUID). Ids are lowercased when the
vendor list is read, so stored values are lowercase in practice -- but nothing in the schema
enforces that, so compare case-insensitively rather than relying on it. It is nullable with no backfill, so existing rows are untouched and no
client is mapped until an admin maps it. Run `php artisan migrate --force` on deploy as
usual. The mapping screens require the column and will fail with a column-not-found error if
migrate is skipped; the read-only computers panel on the client page degrades quietly to
"Not mapped" instead, so a skipped migration is not uniformly loud.

1. Settings > Integrations > **RMM & Monitoring** tab > AutoElevate
2. In `msp.autoelevate.com`, open **Users > Add User** and create a **Service** user (this
   requires the Administrator role), then generate its API key. The in-app setup guide
   specifies an **AE-BEARER** key with read-only scopes; a key of another type or with
   narrower scopes will save here and then fail at Test connection. If Service or API Keys is
   missing, request Partner API (Beta) access from AutoElevate support.
3. Paste the key into **API Key** and save
4. Click **Test connection** — it reads a single company (`companyView`) and verifies nothing else
5. Click **Map companies** to map AutoElevate companies to local clients — **Auto-Match by
   Name** fills only unmapped rows. Its ambiguity guard compares within the unmapped
   operational clients it considers, so a normalized name shared with a client that is
   already mapped, or that is inactive, is not treated as ambiguous and can still auto-map.
   Review what it filled before saving.
6. Open any mapped client to see its AutoElevate computers panel
7. **Integration enabled** (setting `autoelevate_enabled`, default `1`; admin-only, shown once a key is stored) stops exactly these AutoElevate calls: the hourly `autoelevate:sync-assets` schedule is not started, the command skips if run by hand, and the client panel and the asset page's Sync now make no AutoElevate call. **Verify connection** and **Map companies** still call AutoElevate while it is off. Sync now and the hourly run share a vendor cooldown, started by a 429 from either: Sync now checks it before every read, and the hourly run checks it when it starts and again before each transport retry. A run that starts during a cooldown reads nothing, logs `[AutoElevateSyncAssets] scheduled run failed` and exits FAILURE; a cooldown that begins mid-run does not stop that run's first pass over the clients, but no transport retry is made while it is live.

**Notes:**
- One client holds at most one company, and mapping is saved clear-then-apply over the
  companies the screen listed. If the vendor lists zero companies the screen withholds Save
  and keeps existing mappings rather than clearing them. (A missing key or a failed read does
  not reach that screen at all — both redirect back to Integrations with an error.)
- **Caveat, clear-then-apply:** the refusal covers only a wholly empty list. If the vendor
  returns a PARTIAL list — some companies present, others omitted — saving still applies
  over what was listed, and mappings for the omitted companies are cleared. Do not save the
  mapping screen while the vendor is returning an incomplete company list.
- Because the form drives the write, a mapping whose company the vendor no longer lists has
  no row on this screen — and that absence does not protect it: the save clears every
  existing mapping before re-applying the ones the screen listed, so an unlisted company's
  mapping is dropped by the next save. It can only be set again once the vendor lists the
  company.
- **Caveat, a mapping can become unremovable through the UI.** While the vendor lists zero
  companies the screen withholds Save (above) and a submission carrying no company keys is
  refused, so an existing mapping cannot be removed from this screen in that state. It is
  held, not lost; it becomes removable again as soon as the vendor lists the company. No
  other screen clears it: the client record shows the mapping only as a read-only badge and
  its AutoElevate panel is read-only, so while the list is empty there is no in-app way to
  clear a mapping. Wait for the vendor to list the company again, or clear
  `clients.autoelevate_company_id` directly in the database.
- **Caveat, the save depends on the page's JavaScript.** The client dropdowns are populated
  by script on the mapping screen. If that script does not run, the form still submits, but
  every company posts an empty value — which is a non-empty submission, so the empty-list
  refusal does not apply and the clear-then-apply write removes every mapping while reporting
  "Saved 0 mapping(s)". Do not save this screen if the dropdowns are not populated.
- If the API key is missing or empty, saving the mapping form is refused outright and
  redirects to Integrations without changing any mapping.
- All mapping routes are admin-only; the client panel is read-only for any user who can see
  the client.

### Control D (DNS Security)

The standard migration adds two nullable encrypted client attributes for future
onboarding: `controld_provisioning_code` and `controld_deactivation_pin`. They use
Laravel encryption with the application's `APP_KEY`; retain that key with encrypted
backups. They are excluded from normal Client array/JSON serialization and generic
mass assignment. This storage layer does not create a code, populate a client,
expose a new UI/tool, or enable onboarding. No additional settings or grants are
required for storage alone.

For an application rollback, revert callers only: leave these additive columns AND
Client's encrypted casts/hidden attributes in place while the columns exist. The
migration `down()` now refuses any populated row (including soft-deleted clients);
an empty-table rollback drops both columns. Never use it as an application rollback.
Neither dropping a column nor clearing a local secret revokes an upstream code.
Soft deletion retains the encrypted secrets for reconciliation; it does not revoke
a code or permit onboarding a deleted client.

The caller-less B1 `ControlDOnboarding` writer handles already mapped clients only;
no route, command, button, sub-org creation or Tactical fan-out is enabled. All SIX
panel defaults must be present: Tactical client field id, enforced profile, expiry
days, device headroom, analytics level and intercept mode. Blank analytics/intercept
refuses before any vendor request; dashboard defaults are never adopted. The badge
means local defaults present, not vendor validation or authorization. Analytics is
explicitly `0`, `1` or `2`; provisioning owns the vendor allowlists. Asset count plus
headroom is bounded to 1..10000 (a local dashboard-derived safety ceiling, not a
verified API maximum); expiry arithmetic refuses overflow and dates beyond year
9999. Icon is an explicit writer argument; PIN/prefix are optional explicit inputs.
A stored code or PIN refuses re-cut. The writer returns no secret-bearing result.

A typed `ControlDWriteUncertainException` carries only org, provision PK when known,
and phase after a possibly successful POST, failed read-back or failed local commit.
Do not automatically retry or delete: reconcile upstream and local state first. A
POST explicitly rejected by the vendor envelope (HTTP 4xx, JSON `success === false`
with an error object containing an integer code) is distinguished from unknown transport
outcomes. No production pilot or live vendor write is authorized by installation.

The separate caller-less B2 `ControlDOnboardingOrganization` service creates NEW
sub-organizations only. It requires a server-resolved active Admin User and explicit
name, contact email, MFA choice and analytics-region PK (no inferred defaults).
It refuses ambient database transactions and every existing client mapping. A disabled
master switch or a missing API key refuses definitely before any request is sent and is
never reported as an uncertain vendor outcome. Vendor
POST and parent-enumeration read-back occur outside the database transaction; only
the exact POST PK, listed once with the sent name, may be persisted. Under a client
row lock it re-reads authorization and mapping state and checks PK conflicts across
soft-deleted clients too. A `ControlDOrganizationUncertainException` carries optional
org PK and phase (`post`, `readback`, `local-persistence`) for manual reconciliation;
never automatically retry or delete an orphan. The audit contains only actor/client
IDs and org PK. No route, command, MCP grant, activation or pilot is installed.
The direct B1/B2 methods remain caller-less and do not themselves provide B3 admission.
Rollback before any authorized caller: leave the branch unmerged; after a separately
authorized release, revert callers/service through normal review, never delete vendor
organizations or overwrite mappings as an automatic rollback.

The dark B3 `ControlDOnboardingStaged` service provides separate `stageOrganization`
and `stageCode` intents plus one-shot `execute` under the same server-resolved active
Admin identity. Nothing publishes a route, command, MCP grant or UI. Staging commits
an encrypted, serialization-hidden payload to the additive `controld_onboarding_intents`
table. Its unique `active_client_id` is a durable per-client lock acquired BEFORE any
vendor request; a second intent is refused, not queued. Vendor requests hold no SQL
transaction. Execution atomically admits only `staged` to `posted`, at the last moment
before the intended write: local eligibility/settings refusals and read-only preflight
failures happen while the intent is still `staged`, stay definite refusals that record no
possible POST, and leave it executable once the cause is fixed. Once admitted, `posted`
means the POST may have happened, NOT that it succeeded. Own-POST PK checkpoints precede
read-back;
verified client binding and `bound` commit together. Rejected/bound intents release the
lock. Uncertain and crash-left posted/staged records retain it indefinitely; no automatic
retry, timeout release, cleanup or resume is installed for admitted intents. An
`uncertain` organization, global-profile or code intent can be resolved with the Admin
**Reconcile** below, which reads only, never writes to Control D, and never re-cuts. An
`uncertain` **invalidate** intent, and a `posted` intent of any step (its write may still
be in flight, or the process stopped after it), are held for a by-hand ruling: there is
no in-app way out for them yet. The one exception is a NEVER-ADMITTED intent (state
`staged`, phase `preflight`, no vendor PK): an active Admin may release it from the
client page's Control D onboarding card with a reason (XULQ2iix). That card, and so the
release form, is shown only while Control D and client onboarding are enabled and
configured, and the release route itself answers 404 otherwise (the same gate as the
stage route), so nothing is released while the integration is off. One conditional UPDATE, scoped to that client and its lock,
moves it to the terminal state `released` and frees the lock, so a `posted`,
`uncertain`, `bound` or `rejected` intent, or one admitted concurrently, is refused and
left unchanged; the release writes a `controld_release_intent` audit row (the reason
passes through the same redactor as other onboarding audit rows) and makes no vendor
call.

**Reconcile an uncertain intent (P7A74iGD (a)).** On the client page's Control D
onboarding card an active Admin sees a **Reconcile with Control D** button for each
`uncertain` intent that still holds that client's lock (route
`POST /clients/{client}/controld/intents/{intent}/reconcile`, Admin-only, 404 unless
onboarding is enabled and configured, and 404 for another client's intent). A `posted`
intent gets no button and is refused with nothing changed: `posted` is set just before
the write and the outcome is recorded after it, so a read then could race a write still
in flight. It sends
GETs only, never a PUT, POST or DELETE, and never retries the write. Each list is the one
a single GET returns, and it is treated as the complete list: no paging or truncation check
is made (the recorded fixtures carry no paging marker). What is compared, per step:
- *organization*: the parent's sub-organization list. A match is exactly one row with the
  intent's org PK (when one was recorded) or the payload name, named as the payload and
  carrying the **currently configured** global profile. Only the name, the recorded PK and
  that profile are compared; the contact email, MFA and stats settings the intent sent are
  not.
- *global-profile*: the org's row. A match is a `parent_profile` equal to the profile PK the
  intent sent; unset is absent; any other profile is refused.
- *code*: the org's `GET provision` list. A match is exactly one row with the recorded code
  PK, active and equal to the exact fields that intent sent. A listed row that is not active
  at Control D (status not 1, or expired flag not 0; an invalidated code has status -1) is
  refused as not active, without naming a cause, and held for a by-hand ruling. Without a recorded PK,
  only a well-formed EMPTY list counts as absent, and any row refuses.
A failed, unconfirmed or malformed response (a missing list, or any malformed row) always
refuses, because a lost code is worse than a held lock.

Outcomes:
- **Match**: binds with exactly the end state a confirmed write would have written (the
  mapping, the stored code, or nothing local for the global profile). This happens in one
  transaction that locks the intent and the client and re-checks the state, the lock and the
  payload.
- **Strict absence**: releases the intent (state `released`) and frees the lock.
- **Anything else**: refuses and changes nothing.

Each outcome writes a `controld_reconcile_intent` audit row (ids and status only): a bind or
release writes it in the same transaction, so neither commits without it. A failure to write
a refusal's row is logged (ids and the exception class), not retried. A
**code intent recorded before this release** did not keep the exact fields it sent. If
Control D shows its PK, it cannot be rebuilt exactly from a read, so reconcile refuses and
leaves it held ("cannot reconstruct; leave held"). A by-hand ruling is still needed for that
case. Undoing a reconcile works the same as undoing a confirmed step:
- A bound code can be removed by **Invalidate code** below.
- A bound organization mapping is reserved like any onboarded one. The client-page unlink
  refuses it, so changing it needs a by-hand ruling.
- A release leaves any vendor object in place, because reconcile never deletes anything at
  Control D. Staging the step again proposes a fresh write.

**Invalidate code (P7A74iGD (a)).** On an onboarded client whose code was cut by onboarding (its
bound code intent recorded the code's Control D PK), the card offers **Stage invalidating this
code for approval** (route `POST /clients/{client}/controld/invalidate`, Admin-only, 404 unless
onboarding is active). It stages a cockpit proposal on the same action type
(`controld_stage_onboard_client`, step `invalidate`, with the org PK and the code PK pinned).
A **second** Admin approves it; there is no MCP verb for it. On approval:
1. One `GET provision` must list the pinned code PK exactly once, carrying the code the
   client record stores. Otherwise approval refuses before any write: the code and PIN are
   kept, and the staged intent can be released from the card. So a PK left from an earlier
   code (already invalidated, or replaced by a code stored by another path) never removes a
   different stored code.
2. One `PUT provision/{PK}/invalidate` is sent.
3. The code is read back, and the read-back must show status -1.
4. Only a confirmed read-back removes the code and deactivation PIN from the client record,
   in one guarded transaction, which re-checks that the client still stores that code.

A vendor error, or a read-back that does not confirm, ends the intent `uncertain`. The code
and PIN are kept, and nothing is retried. The intent keeps the client's onboarding lock and
is held for a by-hand ruling: Reconcile does not take an invalidate intent, so there is no
in-app way out for it yet.
Invalidating stops the code working for new enrollments. **Devices already enrolled with it
are NOT removed.** A code with no recorded PK (stored by another path), or whose recorded PK
was already invalidated through onboarding, cannot be invalidated from here; it is never looked up at Control D by its value. The code value never appears in
the proposal, the audit or the result, and the tests find it in no record written through
the application logger on the invalidate and reconcile paths they cover. Invalidation cannot be undone. To keep
onboarding devices, stage the onboarding verb again for a new code.

**Code values pinned at staging (P7A74iGD (a), item E).** A code-step proposal now pins its
derived values on the sealed payload and shows them on the card: device limit (asset count +
headroom), expiry days, analytics level, intercept mode and enforced profile. Approval
re-derives them from the current settings and asset count. If any of the five differs,
approval refuses, says to stage again, and nothing is changed at Control D (approval has
already made its step-ordering read, a GET). A settings or asset-count change that leaves
all five values unchanged is not treated as drift. Approval still refuses, with its own
message, if the values can no longer be derived (an onboarding default missing or invalid,
or the asset count plus headroom outside 1..10000), and on its other checks. The values that
execute are the pinned ones. **A code proposal staged before this release has no pins and is
refused with a re-stage message** (since P7A74iGD (b), any single-step proposal is refused
that way). Deny it and stage again after the deploy. The code
intent's encrypted payload now also keeps the exact wire fields it sent (no secret), for
reconcile.

**Control D's message on the client page.** The onboarding card shows the most recent rejected
intent's `reason_detail`, labelled as Control D's message, escaped, and only when it is
non-null. No new column is added.

**Global Profile (XULQ2iix).** Both organization writers (B2 and the B3
`organization` step) send `parent_profile` = the Enforced profile ID default
(`controld_default_profile_id`) on POST `organizations/suborg`, refuse before any
request when it is unset, and bind only when the parent's GET `sub_organizations`
lists the new org once with `parent_profile.PK` equal to it; anything else after the
POST is uncertain and never retried. An organization with NO `parent_profile` gets a
separate `global-profile` intent that only fills the absent field. Its proposal pins the
organization PK and profile PK shown on the approval card; approval and execution refuse
before any write if either no longer matches the client's mapping or the setting. A
read-only GET confirms the org is listed once and still has no `parent_profile`
(already enforced is a no-op refusal that releases the intent with a
`controld_release_intent` audit row), then one PUT `organizations` under
`X-Force-Org-Id` with the pinned `parent_profile`, then the same read-back and the same
locked bind re-checks as the other steps; an HTTP 4xx vendor envelope rejection is
`rejected`, any other failure after admission is uncertain and terminal (or stays
`posted` when that outcome cannot be recorded). If an organization
already enforces a DIFFERENT global profile when staging, approval or the
pre-admission read looks, onboarding refuses with no write, and an operator changes it
in Control D (or changes the setting) first. This code sends an unconditional PUT, so a
profile set after the pre-admission read is not detected and the PUT may replace it.
Only a refusal in the vendor error envelope (an HTTP 4xx whose body has `success:false`
and an integer `error.code`) ends the intent `rejected`; every other response the
client refuses (a 4xx without that envelope; a 1xx, 3xx or 5xx, since redirects are not
followed; a 2xx whose body is not JSON or lacks `success:true`), an unknown outcome, or
a read-back that does not show the configured profile ends it uncertain. If that
outcome cannot be saved, or the process stops after admission and before the outcome
is recorded, the intent stays `posted`. `posted` and `uncertain` intents keep the
client's lock and are never retried. The
code preflight accepts the profile when it is exactly one of the sub-organization's
own profiles, or, when it is not listed there at all, the sub-organization's
`parent_profile.PK` (read live from the parent inventory); listed more than once is
refused as ambiguous. When neither holds, a third arm (iii) accepts the profile only when
it equals `controld_code_profile_id` (and differs from `controld_default_profile_id`) and one
read-only GET `/profiles` of the MAIN organization (no `X-Force-Org-Id`) lists it exactly
once with its `shared` option on; anything else, including an unreadable or malformed main
inventory, refuses before the POST with a reason naming arm (iii). An HTTP 4xx refusal of POST `/provision` in the vendor error
envelope is a definite rejection, and any other refusal of that POST is uncertain.

**Code profile (eGIRKv51).** Control D does not accept a sub-organization's Global Profile
as the device profile inside that sub-organization (a code cut with it was rejected with
error 40003), so the onboarding code step no longer sends the Global Profile. It sends the
setting **`controld_code_profile_id`** as the code's `profile_id`: the PK of a profile in the
MAIN organization, toggled **Shared** in Control D, and **different from**
`controld_default_profile_id`. A blank (allow-all) shared profile is enough; the Global
Profile is still enforced on every device through the sub-organization. The setting has no
field on the settings panel and no default: set it directly in the `settings` table (key
`controld_code_profile_id`; surrounding whitespace is trimmed). While it is unset,
whitespace-only, not a well-formed PK, or equal to the Global Profile, staging any
onboarding plan that includes the code step **refuses with nothing staged** (no Control D
call, no intent, no run) and the message names `controld_code_profile_id`; approving a card
staged earlier refuses the same way and asks for a new proposal. The plan card names the
code profile used and the inherited Global Profile. The organization and global-profile
steps still send `controld_default_profile_id` unchanged. The plan card calls the code profile the
"shared baseline profile". A production read (card eGIRKv51) did not list the shared
baseline among a sub-organization's own profiles, so the code preflight is expected to accept
it through arm (iii) above, which requires it to be the configured `controld_code_profile_id`
and the main organization to list it exactly once with sharing on. Arm (iii) is consulted
only when arms (i) and (ii) both miss: if arm (i) or (ii) accepts the code profile (for
example, a sub-organization's own profiles list it exactly once), no GET `/profiles` of the
main organization is made (arm (i) does read the parent's `sub_organizations` inventory), so
neither its listing in the main organization nor its sharing is checked on that path. If arm (iii) is consulted and refuses, the step refuses before the POST with
nothing written at Control D; that code intent stays `staged` and holds the client's
onboarding lock until an Admin releases it from the client page. The first approved
production run (card eGIRKv51) proved that POST `/provision` accepts a shared main-organization
profile through arm (iii): the code was cut and bound. A vendor refusal of that POST is still
recorded as usual. Rollback: clear `controld_code_profile_id` and the code step stops at staging.
Do not revert to the Global Profile: Control D refuses a code cut with it (error 40003).

Capability is observed ONLY at the intended write. HTTP403 with vendor `success:false`
and integer `error.code:40301` records terminal `rejected`, phase `post`, reason code
40301 and fixed reason `vendor key is read-only`, with no created PK or follow-up GET.
Other POST failures preserve envelope-only rejection versus uncertainty. A `rejected`
intent also keeps the vendor's own `error.message` in the nullable `reason_detail`
column (migration `2026_10_10_000001`), and the approval result and action-log row
quote it as "Control D's message (code N)" (a JSON-escaped string, so an embedded
double quote cannot end the quote). Only a string is kept, with control and format
characters replaced with a space, whitespace collapsed and a 200-character cap. As a
secret guard, it is dropped (null) when it contains the API key, the PIN, the name
prefix, the contact email or organization name sent, or a code-shaped run: 31 or more
letters and digits, or `org-v` in any case (whatever stands before it), digits
and a hyphen followed by 8 or more letters and digits (both also when split by a zero-width character), or 31 or more
letters and digits split by whitespace into pieces that each hold a digit or are 16 or
more characters long. 31 is the shortest provisioning code Control D has been observed
to issue. ctrld's own `--cd-org` input check allows 6 to 64 characters
(`provisionTokenMinLen` and `provisionTokenMaxLen` in ctrld v1.5.12 `cmd/cli/cli.go`);
that is ctrld's check, not vendor documentation, so the floor of 31 is our
observation, not a documented minimum. Uncertain and transport
outcomes keep nothing and leave that column out of their write. On a rejected approval
the log lines written are status-only and do not carry it. The message parameters of
`ControlDClient::vendorMessage()`, the rejection exception's constructor and the
writer's `finish()` are `#[\SensitiveParameter]`, so the stack trace of a failed
rejected-outcome write does not show it as an argument. No key-type
probe or cached capability exists: changing token type in place can affect a later
explicit intent, never cause an automatic retry. No schema operation here authorizes
a production migration or caller activation. The existing manual mapping writer remains
a separate activation dependency (#2010), not covered by the new lock. Direct B1/B2
calls also do not share B3 admission; every future caller must use B3.

Retain the intent table, encrypted payload/hidden model and APP_KEY on rollback.
Its `down()` refuses any populated table: intent evidence must not be deleted by a code
rollback or client/user deletion. No FK cascade exists. Revert callers only through
normal review; do not delete vendor objects, clear mappings or release uncertain locks.

**One-approval onboarding plan and the Tactical deploy (P7A74iGD (b)).** `controld_onboard_client`
(MCP) and the client-page button now stage ONE plan per client, approved ONCE. The plan is
the not-yet-bound subset of these steps, in this order: `organization` (or `global-profile`
for a mapped organization with no global profile), `code`, and, only when a deploy scope is
chosen at staging, `deploy`. An organization created by the plan already carries the
configured global profile, so it never needs the `global-profile` step. A client that is
already onboarded (mapped, code stored) may stage a deploy-only plan. Everything the plan
will run is pinned in the sealed proposal: the steps, the organization step's inputs (client
name, contact email, analytics region and configured global profile, which that step then
sends), the global-profile step's organization and profile PKs, the code values (item E
above), the deploy scope with the Tactical client custom field ID and deploy script ID (the
deploy step refuses, with no Tactical request, if either setting no longer equals its pin),
and for a selected deploy each PSA asset's Tactical agent id. Approval derives the plan again from the current state
and refuses, with nothing written at Control D or in Tactical, if any of it differs (a step
already done, a changed setting or pinned value, a changed asset-to-agent link): deny and
stage again. Steps then run in order through the existing B3 intents, one intent per Control D
step: `bound` continues; `rejected` or `uncertain` stops the plan and nothing after it runs.
A rejected stop spends the proposal; staging again proposes only the steps not yet bound. An
uncertain step keeps the client's lock until it is reconciled and is never retried. Audit: one
row per step outcome and one plan summary row (ids and status only).

**A run that did not complete says so.** The approved run closes with state `done` whether
or not every step succeeded (no new run state is added here; a proper failed state is a
separate ticket), so `done` alone does not mean success. When a step did not succeed (stopped
on an error, or a deploy that was not fully started), the approval result (on the cockpit's
error channel), the plan summary audit row and the client page's Control D card each say
"the onboarding run did not complete" and name the failed step and how it ended. The outcome is
recorded before the run is closed; if closing then fails, or this request no longer holds the
run, the result says the run was not closed (and does not say it reads done), and the card
shows the run's actual state. A plan
refused before anything was written goes back to awaiting approval.

**The deploy step** runs ONLY when the plan's code step bound in the same approval, or the
client already stored its code; otherwise it makes no Tactical request at all. It needs the
Tactical integration enabled and two settings on the Control D card: the existing **Tactical
client custom field ID** (`controld_tactical_client_field_id`) and the new **Tactical deploy
script ID** (`controld_tactical_deploy_script_id`, a positive integer). Either unset refuses
the deploy (fail closed); neither has a default. The client's Tactical client is found by the
name of its Tactical mapping (exactly one exact-case match). Then:
1. Read the client record's custom field. **If it already holds a value different from the
   client's provisioning code, the deploy refuses and writes nothing** (an existing value is
   never overwritten). If it equals the code, it is left as it is.
2. If it is empty, write the code (decrypted only for that request) and read it back. A failed
   write or a read-back that does not equal the code ends the deploy `uncertain` and no script
   runs; nothing is retried.
3. List the Tactical client's agents. `all` targets every agent Tactical lists under that
   client at approval; a selected list targets only its pinned agents, each refused unless
   Tactical lists it under that client and its asset link still matches the pin.
4. Request the deploy script on each target with **the script's own stored argument list**,
   read from Tactical at staging and pinned with the plan (a list changed by approval is drift
   and refuses). That list must contain `{{client.ControlDOrgCode}}`; Tactical fills that
   placeholder from the client custom field named ControlDOrgCode (inferred from Tactical's
   source), so the **Tactical client custom field ID** setting must hold that field's ID. Per agent the result is `started` (Tactical accepted
   the request; it does NOT mean Control D was installed), `refused` or `failed`.
The code never appears in the arguments the PSA sends (they carry the placeholder), the
proposal, the audit, logs or the result.

**Undo.** From the PSA only the provisioning code can be undone (Invalidate code, above); devices
already enrolled are not removed, and the organization, its global profile and the Tactical
custom field stay as they are.

**Deploy note: re-stage proposals staged before this release.** A single-step onboarding
proposal staged before this release refuses at approval with nothing written ("staged as a
single step ... stage again"); deny it and stage again after the deploy. Code intents
recorded before (a) with no sent fields still refuse Reconcile and stay held for a by-hand
ruling. No schedule changes.

**Client onboarding enabled** behaviour, the second-Admin rule and the per-lane staging rules
below are unchanged.

**B4 caller (staged verb + client-page button), shipped INERT.** The MCP verb
`controld_onboard_client` and the Admin-only "Control D onboarding" card on the client
page are the only callers of the B3 service. Both are inert unless BOTH hold: the six
Client Onboarding Defaults above are complete AND the separate **Client onboarding
enabled** switch on the Control D card (setting `controld_onboarding_enabled`, default
OFF, rendered beside the "Defaults complete" badge) is on. The switch refuses to turn
on while any default is missing. Turning it on in production, granting the verb to an
MCP token and the first run against a real client are operator decisions taken
deliberately; installation and deployment do none of them. The verb is held-only:
it has no immediate lane whatever mode is granted (`controld_onboard_client:immediate`
is rejected as a grant), is explicit-grant-only (never inherited by a legacy
full-surface token), and requires `staged=true`, a `ticket_id` belonging to the client
and a `reason`. **Since P7A74iGD (b) each proposal is ONE PLAN approved once** (see
"One-approval onboarding plan" below); the steps it runs are decided by the server from the
client record: `organization` when the client has no `controld_org_id` (creates the
sub-organization from the client's name and contact email, two-factor required, the
panel's auto-detected analytics region; binds the returned id), then `code` once
mapped and its sub-organization already enforces the configured Global Profile
(`global-profile` comes first when it has none, so up to three steps; deciding which is a
read-only GET of the parent organization list at staging and again at approval, and an
unreadable list or a different global profile refuses) (cuts one provisioning code enforcing the shared baseline profile `controld_code_profile_id`, with the panel's expiry, device headroom, analytics level and intercept mode, icon `desktop-windows`, no
deactivation PIN and no hostname prefix — both deferred to a later leg and never
accepted from callers). Approval happens in the AI Technician cockpit under an active
Admin, and the two-person rule is applied per lane (B4.1, #2043): a proposal staged from
the client-page button records the Admin who staged it and refuses that same person as
approver; a proposal staged through the MCP verb can only come from a token marked
**ai_actor** (the agent stages, one human approves) — a token that is not an ai_actor
is refused at staging with an audited reason and is pointed at the button, and is not
shown the verb in `tools/list` at all (B4.2, #2056). Say it plainly: token-lane staging
requires an Admin-managed ai_actor token, and a single Admin who both controls that token
and approves its proposals acts alone — that is the residual the operator accepts by
granting the verb; the guarantee that a second person approves belongs to the button
lane. Every route under Settings → MCP Tokens that mutates a token (mint,
rename, grant, trust flags, directive, activate, pause, resume, regenerate, revoke,
signal-destination link/unlink) is Admin-only (B4.2); the token list and token pages stay
readable by any staff user. That gate covers those routes and nothing else — it is not a
claim that no non-Admin can touch a token's wiring. The Alerts Hub (Settings → Alerts)
has its own check: creating, changing, switching or testing a destination, creating,
changing or switching a route, and every change in the relay matrix are Admin-only; the
overview, the matrix and the destination and route pages stay readable by any staff user.
What the token lane's authority actually rests on — the ai_actor flag and the tool
grants — is Admin-only. The staging token's id is
sealed into the held proposal and re-checked at approval (a token whose ai_actor flag
was cleared, or that was revoked, paused, deleted or had the grant removed after staging,
is refused — the re-read applies the same liveness gate and the same normalised grant
list authentication applies). A non-Admin can neither
stage from the button nor approve. Approval re-derives the
plan from live state and refuses if it changed. Per step, outcomes: `bound` executes and the plan continues; a vendor
`40301` read-only rejection is terminal for that proposal with nothing created and the
fix named (replace the API key with a Write token), a fresh proposal may follow; an
uncertain outcome is terminal, is never re-armed, and leaves the B3 intent holding the
client's onboarding lock for manual reconciliation. The provisioning code and any PIN
never appear in a proposal card, audit row, tool result or page. Rollback of this leg
is reverting the callers through normal review; it changes no schema (no migration
ships with B4) and must not clear mappings, delete vendor objects or release locks.

The manual **Organization Mapping** page and the client-page **Link/Unlink** for Control
D now refuse (with a visible error, never a silent skip) to clear or re-point a mapping
the onboarding writers bound, or to hand a bound, soft-deleted or otherwise still-mapped
client's organization to another client (#2010). The refusal renders on both pages, names the conflicting
client/organization, and saves nothing. A mapping the mapping page could not have carried
(its organization was not listed — deleted upstream or outside the listing — or its owner
is not among the active clients the select offers) is left untouched rather than read as
a clear, so one stale mapping cannot block unrelated saves. A manual mapping with no
onboarding evidence stays removable from the client page.

**Activating Control D onboarding.** Installation and deployment leave onboarding dark;
turning it on is a deliberate operator act, taken in this order, each step its own
decision. **Precondition: the release carrying B4.1 (#2043, the ai_actor binding on the
MCP lane described above) must be live before any token is granted the verb** — on a
build without it, a proposal staged through a token records no stager and one Admin could
stage and approve alone; the button lane was never affected. Then:

1. **The switch.** Settings → Integrations → Control D: complete the six Client
   Onboarding Defaults (the badge beside them reads "Defaults complete"), then turn on
   **Client onboarding enabled** (`controld_onboarding_enabled`), the switch beside that
   badge. It refuses to turn on while any default is missing. Nothing is created by
   turning it on; it only makes the verb and the button reachable.
2. **The grant.** Choose ONE lane for the first client. For the agent lane, grant
   `controld_onboard_client:staged` to exactly ONE MCP token that has the **ai_actor**
   trust flag set on its token page (Settings → MCP Tokens → the token → "AI
   attribution for notes and wiki writes"); a token without that flag is granted
   nothing useful — its calls are refused at staging and audited. The verb is
   explicit-grant-only and staged-only; `:immediate` is rejected as a grant. For the
   human lane, grant nothing: an Admin uses the **Control D onboarding** card on the
   client page instead, and a second Admin approves.
   **Deny and re-stage anything staged before B4.1 first.** On an instance where the verb
   was ever granted before the B4.1 release, a token-lane proposal staged then carries no
   staging token in its payload; approval refuses it ("names no staging token") and it
   stays waiting forever. Before granting, an Admin opens the AI Technician cockpit,
   denies every waiting `controld_stage_onboard_client` proposal that names no stager,
   and has it re-staged by the ai_actor token (or the button). This is procedure, not a
   migration: nothing is rewritten in place. On an instance where the verb was never
   granted or published before B4.1, there is nothing to drain (the count is 0).
3. **The first client, one approval, a second Admin watching.** Pick one client whose
   record has a valid contact email and no `controld_org_id`. Stage the onboarding plan —
   by the token with a `ticket_id` belonging to that client and a `reason` (and `deploy`
   only if you mean it), or by the button on a ticket of that client. Approve it in the AI
   Technician cockpit: on the token lane any active Admin; on the button lane an Admin other
   than the one who staged it. Have a second Admin present for the first run either way. The
   one approval runs the organization step and then the code step. Refusals before any write
   leave the proposal waiting; deny and re-stage after fixing the cause. A step that Control
   D rejects stops the plan and spends the proposal; staging again resumes from that step.
   An `uncertain` outcome stops here and is reconciled — do not re-stage over it.
4. **Readback.** In the Control D admin portal, confirm exactly one new sub-organization
   (the client's name, contact email, two-factor required) and exactly one provisioning
   code under it, and that they match the intent rows the PSA recorded for that client
   (`controld_onboarding_intents`: one `organization` and one `code` row, both `bound`,
   with the same organization id the client record carries). Only after that readback
   is a second client onboarded. The code itself is never displayed anywhere in the PSA.

Turning the switch back off returns both lanes to inert without touching vendor objects,
mappings, stored codes or intent rows; revoking the grant does the same for the token lane.

**Operator runbook: onboarding one client end to end (P7A74iGD).** Once onboarding is active,
this is the whole repeatable sequence for one client. Each step names who acts. No step is
automatic beyond what its single approval runs, and nothing is retried on its own.

1. **Settings (operator, once per instance).** On Settings → Integrations → Control D:
   complete the Client Onboarding Defaults and turn on **Client onboarding enabled**. Set the
   Global Profile (`controld_default_profile_id`) and the Tactical client custom field ID: the
   field ID is one of the six required onboarding defaults even when no deploy is planned, and
   while it is unset `ControlDConfig::isOnboardingActive()` stays false. For a deploy, also set
   the Tactical deploy script ID. Then set
   **`controld_code_profile_id`**. It has **no panel field**, so set it directly in the
   `settings` table (key `controld_code_profile_id`). Its value is the PK of a profile in the
   MAIN organization that is toggled Shared and differs from the Global Profile; a blank
   shared profile is enough. **Undo:** delete that row or blank its value. While it is unset,
   staging any plan with a code step refuses with nothing staged, and the message names the
   setting. **Read-back before the first client:**
   - in `php artisan tinker`, `ControlDConfig::codeProfileId()` returns the PK;
   - `ControlDOnboardingStaged::codeProfile()` returns it without refusing;
   - `ControlDConfig::isOnboardingActive()` is true;
   - a read-only GET `/profiles` of the main organization (no `X-Force-Org-Id`) lists that PK
     exactly once with its `shared` option on.
2. **Stage (the granted ai_actor token, or an Admin with the client-page button).** Stage ONE
   plan for the client, against a ticket of that client and with a reason. Add `deploy` only
   if the deploy is meant to run in the same approval. Staging decides the steps from the
   client record (organization or global profile, then code, then deploy) and pins every
   input. A refusal at staging writes nothing; fix the cause it names and stage again.
3. **Approve once (the owner, an active Admin in the AI Technician cockpit).** One approval
   runs the whole plan in order. On the button lane the approver must be a different Admin
   from the one who staged it. A step that Control D rejects stops the plan and spends the
   proposal; staging again proposes only the steps not yet bound. `done` alone is not success:
   read the result, and the client page's Control D card, for the failed step. An `executed`
   label in the tool history is not proof either: one approval can write more than one
   `executed` row (the plan and its code step), which can look like two codes. For the
   organization, global-profile and code steps the proof is the state of the client's rows in
   `controld_onboarding_intents`; the deploy step writes no intent row (see step 5).
4. **An `uncertain` organization, global-profile or code step goes to Reconcile (an Admin, on
   the client page).** It is never retried and never re-staged over. **Reconcile with Control
   D** re-reads the vendor state (GETs only). It binds the intent when that state matches it and
   releases it only when Control D shows the object absent. On any other read (for example a
   mismatch, more than one candidate, an inactive code or a failed read) it refuses and changes
   nothing, and the intent keeps the client's lock, so staging again is refused (see
   **Reconcile** above). An `uncertain` invalidate intent or a `posted` intent cannot be
   reconciled: it is held for a by-hand ruling, and there is no in-app way out for it yet. A
   refused reconcile also goes to a by-hand ruling, never to a re-stage. A deploy step that ends
   `uncertain` holds no lock and needs no reconcile: check the devices and
   the client custom field named ControlDOrgCode (the tool's `controld_org_id` key) in Tactical.
5. **The Tactical deploy (owner-approved, never automatic).** Writing the code into the
   Tactical client custom field is the deploy trigger for every agent under that client. The
   runbook writes it only through the plan's `deploy` step (chosen at staging, run by the same
   one approval) or through a separately staged `tactical_set_client_custom_field` write for
   the `controld_org_id` key, which the owner approves in the cockpit. Both write the same
   field, and neither staged path runs on its own. `tactical_set_client_custom_field` also has
   an explicit `:immediate` grant lane that writes the field unstaged (`staged=false`), with a
   caller-supplied value and no refusal when the field already holds a different value. This
   runbook never uses that lane. Granting it is the owner's call; audit any such grant as a
   fleet-wide deploy trigger. A deploy writes no intent row, so read it back in Tactical:
   the client custom field named ControlDOrgCode (the tool's `controld_org_id` key) and the deploy script run on the client's agents.
6. **Undo (the owner's call).** Only the provisioning code can be undone from the PSA:
   **Stage invalidating this code for approval** on the client page, then a second Admin
   approves (see **Invalidate code** above). Devices already enrolled stay enrolled, and the
   sub-organization, its Global Profile and the Tactical field are left as they are.

This runbook covers PSA onboarding only. Moving a client's endpoints over (the pre-reads, any
local holds, and keeping the old DNS filter until cut-over) follows the separate Control D
migration plan, so the deploy in step 5 does not by itself migrate a client.

**Lesson behind the code profile (error 40003).** A code is cut by POST `/provision` inside
the client's sub-organization, so its `profile_id` must be a profile that sub-organization
can use. The Global Profile is enforced on the sub-organization but is not accepted as a
device profile there: a code cut with it was rejected with error 40003 ("This Profile does
not exist") and nothing was created. A shared main-organization profile works. It does not
appear in the sub-organization's own profile list, so the code preflight accepts it through
arm (iii). The first approved run with it bound its code. **Read-back after an approved
run:** the result names no failed step. `controld_onboarding_intents` holds one `bound` row
for each organization or code step that ran, with the organization id the client record
carries. When the plan has a global-profile step, a successful run shows that row `bound`. A
`released` global-profile row is not success: the profile was already enforced, so that step
refused as a no-op and the plan stopped there, and no code was cut. Read the result, deny any
proposal still waiting, and stage the client again. A deploy writes no row, so check it in Tactical (step 5). The client
record holds a stored code, which is never displayed. **Optional vendor-side read-back:** one
read-only GET `provision` scoped to the client's sub-organization (`X-Force-Org-Id`) should list
exactly one active code, whose `profile_id` is `controld_code_profile_id` and whose device
limit and expiry match the values the plan pinned from the settings (asset count plus headroom;
the configured expiry days). Only then is the next client onboarded.

Syncs endpoint and router device counts from Control D sub-organizations for license billing.

1. Settings > Integrations > Control D DNS Security (Licensing tab)
2. Enter your **API Key** (Bearer token from the Control D admin portal)
3. Click **Test Connection** to verify
4. Go to **Organization Mapping** to map Control D sub-organizations to local clients (Auto-Match available for exact name matches)
5. Click **Sync Licenses Now** or wait for the daily 05:10 cron
6. Optionally click **Sync Devices** to enrich local assets with DNS agent data

### Zorus (DNS Security)

Syncs DNS endpoint counts and agent data from Zorus for license billing and asset enrichment.

1. Settings > Integrations > Zorus DNS Security
2. Enter your **API Key** (Impersonation key from the Zorus developer portal)
3. Click **Test Connection** to verify
4. Go to **Customer Mapping** to map Zorus customers to local clients (Auto-Match available for exact name matches)
5. Click **Sync Licenses Now** or wait for the daily 05:18 cron
6. Click **Sync Devices** to enrich local assets with Zorus agent data

### ScreenConnect (ConnectWise Control)

Webhook-based integration for real-time device status, activity audit, and remote access deep links. No API key required — ScreenConnect pushes data via webhook automations.

1. Settings > Integrations > ScreenConnect (RMM tab)
2. Enter your **Instance URL** (e.g., `https://yourcompany.screenconnect.com`) and save to generate a webhook secret
3. Copy the displayed **Webhook URL**
4. In ScreenConnect Admin > Automations, create a Session Event automation
5. Configure it to POST JSON to the webhook URL (JSON template provided in the settings UI)
6. Enable the integration toggle

**Scheduled commands:**
- `screenconnect:count-licenses` — daily at 05:30, counts Access agents per client (only while ScreenConnect is switched on, `screenconnect_enabled=1`, and configured)

**MCP tools** (read-only, and **ungranted by default** — grant them per token under
Settings > MCP Tokens). Both answer from the local webhook-fed snapshot; no live
ScreenConnect call is made:

| Tool | Scope | Returns |
|------|-------|---------|
| `screenconnect_get_session_state` | Client | One device's online/offline flag with when that state was reported, last webhook activity, session id/link, and recent session events — distinguishes an idle machine from a dead one |
| `screenconnect_list_devices` | Client | ScreenConnect-linked devices with per-device state + report time, and fleet totals by online/offline/unknown |

**Notes:**
- **OFF=OFF.** Switching the integration off withdraws the tools from the AI surface
  entirely — the local snapshot stops answering too.
- **client_id is required.** Devices are read only from that client's assets; another
  client's hostname, asset or session id is "not found". For one device, `asset_id` is
  the primary key and `hostname` a fallback; a hostname matching more than one of the
  client's ScreenConnect-linked devices is an error naming the candidate asset ids.
- **State is event-driven.** Online/offline reflects the last Connected/Disconnected
  webhook, not a live poll; every answer pairs the flag with its report timestamp, and
  an online flag older than 24h carries an explicit staleness warning.

### AppRiver / OpenText (M365 Licensing)

Syncs M365 subscription seat counts from AppRiver (reseller-side view). Shows assigned vs total for utilization tracking. Supports inline seat count changes for onboarding/offboarding.

1. Settings > Integrations > AppRiver (OpenText) M365 Licensing (Licensing tab)
2. Enter your **Client ID** and **Client Secret** (from the OpenText Cloud Management Portal at cp.appriver.com > Integrations > API)
3. Click **Test Connection** to verify OAuth2 credentials
4. Go to **Customer Mapping** to map AppRiver customers to local clients (Auto-Match available for exact name matches)
5. Click **Sync Licenses Now** or wait for the daily 05:50 cron. The manual sync runs as a detached `php artisan appriver:sync-licenses --manual` process, not on the queue worker, so the worker's `--timeout` does not bound it; its result (success or failure, with the time) shows on the AppRiver card when it finishes
6. View license utilization on the Licenses page — filter "Waste only" to find unused seats
7. Click the edit icon next to an AppRiver license quantity to adjust seat counts (pushes to AppRiver API)
8. If the AppRiver login drops (its refresh token is rejected and the stored tokens are cleared), an **AppRiver** alert opens in the Alerts Hub naming the fix: *Reconnect in Settings > Integrations > AppRiver*. There is one alert per dropped-login episode, and it resolves itself on reconnect. Active AppRiver rows on the Licenses page last synced more than 48 hours ago carry a **Stale** badge (vendor-held Suspended/Pending rows, rows that are no longer active, rows of clients that are not operational (stage other than Active, or inactive), and rows of clients the last sync skipped as CustomerType Referred are not flagged: a healthy sync does not re-stamp them)

**Note:** If you also use CIPP, both integrations coexist — CIPP shows the tenant-side M365 view while AppRiver shows the reseller-side view. They use separate vendor/license type records.

### Client Portal

A self-service portal where your clients can view tickets, invoices, devices, and service agreements. Clients log in with email+password at `/portal` — completely separate from staff SSO.

**Prerequisites:**
- **Microsoft Graph email** must be configured (Section 9 > Microsoft Graph) — required for sending portal invites and password resets
- **Queue worker** must be running — portal notification emails are dispatched as queued jobs

**Setup:**

1. Settings > General > Branding: set your **Company Name** (shown in portal header, emails, and login page)
2. Optionally set a **Logo URL** there for portal branding
3. Settings > Integrations > Client Portal
4. Enable **Client Portal**
5. Optionally set **Billing Portal URL** and **Label** (for MSPs using external billing like BenjiPays)
6. Optionally set **Prepaid Order URL** (supports `{client_id}` placeholder, shown as "Purchase Prepaid Time" link)
7. Optionally enable **Product Shop** to let clients order hardware/services from a catalog (see below)
8. Optionally enable the **AI Chatbot** — adds an "Ask AI" assistant to the portal that answers each client's questions about their own tickets, invoices, devices, and service agreements. It is read-only (it cannot create or change anything) and strictly scoped to the logged-in contact's client. Requires the AI Provider to be configured for **Claude (Anthropic)** (Section 9 > AI Provider) — the tool loop is Anthropic-only. Off by default (`portal_chatbot_enabled` setting).

**Creating portal users:**

1. Navigate to a client's detail page and click **Portal**
2. Click **Invite** next to a contact with an email address
3. The contact receives a welcome email with a link to set their password
4. After setting a password, the contact can log in at `/portal`

**Access levels:**

- **Own tickets** (default): Contact sees only tickets where they are the contact
- **Company-wide**: Contact sees all tickets for their client. Toggle via the access level button on the Portal management page

**Portal features for clients:**
- **Dashboard**: Open ticket count, outstanding balance, prepaid balance, recent tickets and invoices
- **Tickets**: View, create, reply. Urgency toggle (Normal/Urgent). Confirm Resolved or Reopen resolved tickets
- **Invoices**: View posted/paid invoices with line items (no cost data). "Pay Online" button for Stripe invoices
- **Devices**: View active devices (hostname, type, OS, online/offline status)
- **Service Agreements**: View active contracts with prepaid balance and assigned devices/people
- **Shop** (optional): Browse a product catalog and place an order for one or more items. Placing an order creates a Posted invoice and (if a billing backend is mapped) a payment link. See below
- **Ask AI** (optional): A read-only AI assistant that answers questions about the client's own tickets, invoices, devices, and agreements. Enabled per-deployment and requires an Anthropic AI provider
- **Account**: Update name and phone. Change password

**Product Shop (optional):**

Lets portal contacts self-order hardware/services from a catalog of SKUs, beyond prepaid time.

1. Settings > Integrations > Client Portal > enable **Product Shop**
2. For each product you want to expose, open the SKU (Products/SKUs) and tick **Orderable in client portal shop**. Optionally add a client-friendly **Portal Description**
3. Portal users see a **Shop** nav item, choose quantities, and place an order
4. The order becomes a single Posted invoice (one line per product, `contract_id` null). If the client is mapped to Stripe or QBO, the invoice is pushed and a payment link is shown; staff are notified via the **Portal product orders** notification event
5. Taxes are calculated by the billing backend on push (the local invoice carries subtotal == total until synced)

**Portal notifications:**
When enabled, portal-enabled contacts automatically receive email notifications when:
- A technician posts a public reply on their ticket
- Their ticket is marked Resolved (with a link to confirm or reopen)
- Their ticket is set to Pending Client (with a link to reply)

### PSA REST API — bearer-token surface (`/api/v1`)

A small REST API for service consumers (first consumer: LITS RMM). Tokens are managed under
**Settings → API Tokens** (admin-only writes). The API needs no `.env` variable or setting:
with no token minted, every request gets 401.

- **Paths.** `/api/v1/*` is canonical. `/api/rmm/*` is a compatibility alias on the same
  handler and grant, because the LITS RMM client calls `/api/rmm/*`.
- **Auth.** `Authorization: Bearer <secret>`, nothing else (no query-string token, no
  cookie or session). The PSA stores only `sha256(secret)`; the secret (`psa-api-…`) is
  shown once at mint or regenerate.
- **Lifecycle.** A new token is an inactive draft with no endpoints. Grant endpoints on its
  Endpoints tab, then Activate. Pause, Resume, Regenerate and Revoke work as on MCP tokens.
  Expiry is optional with no default.
- **Refusals.** Every authentication failure (missing, malformed, unknown, draft, paused,
  revoked, expired) gets the same `401 {"error":"Unauthorized"}`. A valid token calling an
  endpoint it was not granted gets `403 {"error":"Forbidden"}`. The cause is recorded in
  `api_request_logs` and the server log, never in the response. 401s for a draft, paused,
  revoked or expired token, and 403s, also appear in that token's Activity tab.
- **Limits.** 60 failed authentications per IP per minute, and 120 requests per token per
  minute, both answered with 429 and `Retry-After`.
- **Audit.** `api_request_logs` keeps the endpoint, status, cause, duration and source IP
  per request (never bodies), plus lifecycle actions. It is pruned after 90 days.

| Endpoint (grant) | Method and path | Alias |
|---|---|---|
| `clients.read` | `GET /api/v1/clients` | `GET /api/rmm/clients` |
| `assets.read` | `GET /api/v1/assets` | `GET /api/rmm/assets` |
| `alerts.leif_rmm.raise` | `POST /api/v1/alerts/leif-rmm` | `POST /api/rmm/alerts` |
| `alerts.leif_rmm.resolve` | `POST /api/v1/alerts/leif-rmm/resolve` | `POST /api/rmm/alerts/resolve` |

The endpoint list lives in `App\Support\ApiEndpointRegistry`. A new endpoint needs one
registry entry and its route lines in `routes/api.php`; a test keeps the two in step.

**LITS RMM setup** (after deploy): mint a token labelled `lits-rmm`, grant the four
endpoints above, and activate it. On the RMM server, set `PSA_BASE_URL` (the PSA's public
URL), `PSA_API_KEY` (the secret) and `PSA_INTERNAL_CLIENT_ID`. To cut the RMM off, pause the
token. This is separate from `litsrmm_api_key`, which is the PSA's outbound credential to
the RMM.

### MCP server — staff tool surface

An MCP (Model Context Protocol) server is exposed at `POST /api/mcp/staff`, intended for use as a remote MCP endpoint by staff automation clients via Anthropic's MCP connector beta. The surface is token-scoped: read/data tools remain the default shape, while sensitive write tools are only exposed when explicitly granted.

Held proposals such as `propose_close`, `send_reply`, and `propose_merge` never execute directly from MCP. They create held cockpit proposals for a human operator to approve. Client-scoped staff tokens must pass `client_id` for these actions, and supplied bodies are held verbatim for cockpit review.

**Staged/immediate action modes.** Every stageable action ships as ONE tool (its immediate name — `send_email`, `write_public_note`, `tactical_run_script`, `cipp_convert_mailbox`, …) with a `staged` boolean parameter: `staged=true` holds the action as a cockpit proposal for human approval, `staged=false` (the default) executes it now. Each token grants a per-tool mode, encoded in the grant entry: `send_email:staged` (staged-only — every call is held; `staged=false` is automatically downgraded to a staged proposal and the response carries `downgraded_to_staged: true`) or `send_email:immediate` (immediate execution allowed; staging remains available since it is strictly the safer path). A bare legacy entry (`send_email`) keeps its pre-mode meaning: immediate. The retired paired names (`stage_email`, `stage_public_note`, `tactical_stage_*`, `cipp_stage_*`) remain valid as call-time aliases that force `staged=true` and as stored grant entries that resolve to the staged-only mode, so existing tokens and clients keep working; they no longer appear in `tools/list` or the grant catalog. `whoami` reports the per-tool modes in `tool_modes`. On the token detail page, each granted stageable tool has an "Allow immediate execution" checkbox — unchecked (the default) is staged-only.

PSA action tools are sensitive and must be explicitly granted per token. `send_email` sends a ticket email immediately, and `write_public_note` publishes a client-visible ticket note immediately; both derive recipient/visibility server-side, require a `reason`, append the AI disclosure, honor the Technician kill-switch, write `TechnicianActionLog` executed rows, dedupe identical ticket/body content, and rate-limit per ticket. The cooldown settings are `mcp_direct_send_email_cooldown_seconds` (default 300) and `mcp_direct_write_public_note_cooldown_seconds` (default 60). `send_email` also accepts optional `to`/`cc` (PSA person IDs or addresses already on the ticket's email thread); recipients are validated server-side against the ticket contact, the client's contacts, and the ticket's email-thread participants — arbitrary addresses are rejected. Three AI Technician settings (Settings → Integrations → AI Technician, all default off) govern this: `allow_arbitrary_email_recipients_staged` permits custom addresses outside those validated sources on STAGED (human-approved) sends only — the staged `to`/`cc` proposal is validated at stage time, prefilled on the cockpit approval card with anything outside known contacts highlighted, and re-validated at approval; `allow_arbitrary_email_recipients` permits arbitrary addresses on all paths — though an immediate off-thread send additionally needs `direct_email_new_recipients` (prefer the staged-only switch); and `direct_email_new_recipients` permits the direct path to add a recipient not already on the thread (otherwise stage the email for review). Prefer staged mode (`staged=true`, or a staged-only grant) for cockpit-reviewed client-facing output.

**Who signs the AI disclosure.** The client-facing tagline names the acting token's Teams persona (Settings → Teams Personas) when that token has one — a persona's `mcp_token_label` is matched against the authenticated token's label — otherwise it falls back to the configured AI actor name (`triage_system_user_id`). Deployments with no personas are unaffected. Two shapes:

- **Auto-sent** (the AI sent it unreviewed — auto-acknowledge, max-hold): `— Sent by <AI>, an AI assistant for our team.` The auto paths are not token-driven, so these always use the configured AI actor name.
- **AI-drafted, human-approved** (staged in the cockpit, then approved and sent): `— Drafted by <AI>, an AI assistant for our team. Reviewed and sent by <Technician>.` The `<AI>` half names the persona of the token that drafted it; an approver who is not a named user degrades to the auto-sent shape. A reply the *native drafter* wrote (a bodyless `send_reply`) is in the configured actor's voice and is credited to it, not to the calling token's persona.

Both shapes embed the same fixed disclosure sentence, which a fail-closed pre-send scan requires — a client-facing AI message can never go out undisclosed.

The `request_tool` grant lets a staff MCP client record an internal tooling gap against a ticket. It only writes a `ToolingGap` row for later operator triage; it does not mutate the ticket, create a Technician run, send email, or trigger follow-up work directly.

CIPP's dynamic MCP catalog can be imported from Settings > Integrations > CIPP with **Sync MCP Catalog** or via `php artisan cipp:sync-mcp-catalog`. Imported read-only tools appear in the Integration group and still require explicit scoped-token grants. CIPP write-class catalog entries appear under the sensitive CIPP write group but are not executable from staff MCP in this release.

Per-tool MSP custom instructions are configured on the Settings -> MCP Tokens page. These instructions are appended to the matching tool description only in `tools/list`; the base tool descriptions remain platform defaults. Token directives remain per-token and are returned by `whoami`.

**Enable:**
1. Mint a **scoped** bearer token — every token carries an explicit tool allowlist, and an unscoped mint is refused (a token with no allowlist would inherit the full tool surface):

   ```bash
   php artisan mcp:rotate-staff-token --label=chet --tools=list_open_tickets,get_ticket_detail,send_email:staged
   ```

   Grant only the tools this consumer needs (`--tool` repeats, `--tools` comma-separates; a stageable action takes a `:staged` / `:immediate` suffix — bare means immediate). The token is displayed once. Rotating the same `--label` replaces that label's token; grants can also be edited afterwards on Settings → MCP Tokens. To delete a pre-existing legacy full-surface token (break-glass on a leak is retirement, not rotation): `php artisan mcp:rotate-staff-token --retire-legacy` — scoped tokens are unaffected.
2. In the client configuration, add an entry with `url: "https://your-psa-domain/api/mcp/staff"` and the generated token as `authorization_token`
3. The remote identity is treated as a single service account; gate end-user access in the calling client

**Audit log:** every MCP call (initialize / tools/list / tools/call) is logged to the `mcp_audit_logs` table with method, tool, arguments, status, duration, and source IP. Useful for forensics and cost tracking.

**Protocol notes:** JSON-RPC 2.0 over HTTP. Implements `initialize`, `tools/list`, `tools/call` only — the MCP connector beta only supports tool calls. Tool input schemas are translated at the boundary (`input_schema` → `inputSchema`) to match the MCP spec.

### MCP server — client-portal tool surface

A second MCP server is exposed at `POST /api/mcp/portal` for a client-facing "Teams agent": an AI assistant that end users at a client talk to (e.g. in Microsoft Teams) which acts on their behalf against the PSA. It is the client-facing sibling of the staff server and is dormant until a token is minted.

**Identity model (two parts):**
1. A shared **bearer token** authenticates the trusted bridge (the client Teams agent connector). Without it the endpoint returns 401 — nobody can call it and impersonate a portal user.
2. The **end user** is identified per-request by the `X-Mcp-Portal-Object-Id` header, carrying the Teams sender's Entra (Azure AD) Object ID. It is resolved to a portal contact via `people.cipp_user_id` (stamped by the CIPP contact sync) and must be an active, portal-enabled contact of an Active client — the same gate a browser portal login enforces. The identity never comes from tool arguments, so the model cannot choose which user it acts as.

Every tool is **client-locked** to the resolved contact's client (and, for tickets, honours company-wide access exactly like the web portal). The fixed tool surface is: `list_my_open_tickets`, `get_my_ticket`, `search_my_tickets`, `create_ticket`, `add_my_ticket_reply`, `list_my_assets`. There are no cross-client, admin, billing, or vendor (CIPP/Ninja/Tactical) tools. `create_ticket` opens a `Portal`-source service request with the caller as contact; `add_my_ticket_reply` posts an end-user reply — both reuse the same `TicketService` paths as the web portal.

**Enable:**
1. Generate a bearer token: `php artisan mcp:rotate-portal-token` (token only displayed once).
2. Configure the bridge with `url: "https://your-psa-domain/api/mcp/portal"`, the generated token as the bearer, and the `X-Mcp-Portal-Object-Id` header set to the Teams sender's validated `from.aadObjectId` on each request.
3. Ensure the CIPP contact sync is populating `people.cipp_user_id`, and that the contacts you want reachable are portal-enabled on an Active client.

**Audit log:** shares the `mcp_audit_logs` table (`server_name = 'portal'`, `actor_label = portal:{person_id}`). Ticket subjects and bodies are redacted to length placeholders in the audit trail.

**Protocol notes:** identical JSON-RPC 2.0 shape to the staff server (`initialize`, `tools/list`, `tools/call`; `input_schema` → `inputSchema`).

---

## 10. Updating

**Local checkout is separate:** the repository's remote deploy script installs dependencies on the remote target, not in the invoking local checkout. After a lock bump, see [local vendor freshness](LOCAL-VENDOR.md) for development-only refresh, stale installed-metadata recovery, mode preservation and byte/boot acceptance. That procedure grants no production repair or deployment authority; the production update instructions below are a separate workflow.

When a new version is available:

```bash
cd /var/www/psa

# Put the site in maintenance mode
php artisan down

# Pull latest code and rebuild
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart

# Re-check update availability; the cached count otherwise lists the commits just pulled
php artisan version:refresh

# Bring the site back up
php artisan up
```

Verify after update:

```bash
curl -s https://psa.yourmsp.com/api/health | python3 -m json.tool
```

---

## 11. Troubleshooting

### 502 Bad Gateway

PHP-FPM is not running or the socket path doesn't match.

```bash
# Check if PHP-FPM is running
sudo systemctl status php8.3-fpm

# Restart it
sudo systemctl restart php8.3-fpm

# Verify the socket path matches your Nginx config
ls -la /var/run/php/php8.3-fpm.sock
```

### File upload fails (413 or blank error)

Check Nginx `client_max_body_size` and PHP upload limits:

```bash
# Nginx: ensure client_max_body_size is set in the server block
# (should already be in the config template above)
sudo nginx -t && sudo systemctl reload nginx

# PHP: check upload limits
php -i | grep -E 'upload_max_filesize|post_max_size'
# If too low, edit /etc/php/8.3/fpm/php.ini:
#   upload_max_filesize = 20M
#   post_max_size = 25M
sudo systemctl restart php8.3-fpm
```

### SSO redirect URI mismatch

The `MICROSOFT_REDIRECT_URI` in `.env` must **exactly** match the redirect URI registered in Azure — including protocol (`https://`), domain, and path (`/auth/microsoft/callback`).

After changing `.env`, always rebuild the config cache:

```bash
php artisan config:cache
```

### Storage permission errors

```bash
sudo chown -R www-data:www-data storage bootstrap/cache
sudo chmod -R 775 storage bootstrap/cache
```

### Viewing Laravel logs

```bash
tail -f /var/www/psa/storage/logs/laravel.log
```

### Cron not running

```bash
# Verify crontab exists
sudo crontab -l -u www-data

# Test the scheduler manually
cd /var/www/psa && php artisan schedule:run
```

### Prepay balances not appearing

Prepay balances are calculated from the transaction ledger. If balances look wrong, run `php artisan prepay:reconcile` (or `--contract=ID` for a specific contract) to recalculate from all transactions. Auto-deposits happen when invoices are generated from recurring profiles with SKUs that have `prepaid_time_minutes` set. Check the SKU and profile line configuration if deposits aren't appearing.

**Historical invoices missing prepaid time:** Invoices generated before a SKU had `prepaid_time_minutes` configured carry no prepaid time on their lines, so no deposit is created when they are paid. Backfill them from the current SKU configuration:

```bash
# Preview: fill prepaid_time_minutes on PSA-native invoice lines from their linked SKU
php artisan billing:backfill-prepaid-time --dry-run

# Apply (only fills lines never set; never overwrites existing values)
php artisan billing:backfill-prepaid-time

# Also create the missing prepay deposits for invoices that were ALREADY paid
# (unpaid invoices deposit automatically when they are later marked Paid)
php artisan billing:backfill-prepaid-time --deposit-paid

# Include Halo-imported invoices too (default: PSA-native only)
php artisan billing:backfill-prepaid-time --include-halo
```

The command mirrors the generation-time formula (`quantity × sku.prepaid_time_minutes`). Deposit creation reuses the idempotent auto-deposit path, so re-running it never double-deposits.

### 403 Forbidden when sending email (reply or compose)

The Entra app registration is missing the `Mail.Send` Application permission. Go to Azure Portal > App registrations > your app > API permissions, add `Mail.Send` under Microsoft Graph Application permissions, and grant admin consent. See Section 7.

### Portal password reset emails not arriving

1. Verify Microsoft Graph email is configured: Settings > Integrations > Microsoft Graph — test connection
2. Check that the `graph_mailbox` setting is set (this is the "from" address for all portal emails)
3. Check `storage/logs/laravel.log` for `[PortalNotification]` errors
4. Verify the queue worker is running: `sudo systemctl status soundit-queue` (portal emails are queued jobs)
5. Check `failed_jobs` table: `php artisan queue:failed`

### APP_KEY not set

If you see "No application encryption key has been specified":

```bash
cd /var/www/psa
php artisan key:generate
php artisan config:cache
```
