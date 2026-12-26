# Developer Guide: Deploying TALA to an OVHcloud Singapore VPS-2

This guide takes TALA from this repository to a live website on one **OVHcloud Singapore `VPS-2`** (4 vCores, 8 GB RAM, 75 GB NVMe SSD, Ubuntu 24.04), paired with **Hostinger Domain & Business Email Starter** and **Cloudflare R2** client-side encrypted off-host backups, as chosen in [Architecture Specification §9.1, §9.3, §12, and §13](../architecture_specification.md). It is written for developers doing this for the first time.

## 1. The big picture

### What "deploying" means here

A VPS (virtual private server) is a rented Linux computer in a data center. When you buy it you get an IP address, a root password, and an empty Ubuntu system. Deploying means installing the programs TALA needs on that computer, copying the code there, and keeping it running.

Everything runs on that one server:

| Program | What it does for TALA |
| --- | --- |
| **Nginx** | Receives visitors' web requests and handles HTTPS |
| **PHP-FPM** | Runs the Laravel application for each request |
| **MySQL** | Stores all records |
| **Queue worker** | Runs background jobs: timetable generation, emails, notifications |
| **CP-SAT solver** | Python service that builds timetables; reachable only from the server itself |
| **Cron** | Runs Laravel's 7 scheduled tasks every minute (reservation expiry, enrollment notices, late rosters, grade-entry notices, INC lapsing, stale solver-run reconciliation, read-notification pruning) |
| **Supervisor** | Keeps the queue worker and solver running and restarts them after a crash or reboot |
| **Certbot** | Gets and renews the free HTTPS certificate from Let's Encrypt |

### Is it one click?

Almost. OVHcloud provides a clean Linux server rather than a pre-installed Laravel stack, so this repository includes scripts that set up everything automatically:

| File | When you run it |
| --- | --- |
| [`cloud/vps/provision.sh`](../../cloud/vps/provision.sh) | **Once**, on the new server. Installs everything (including `rclone` for encrypted R2 backups), creates the database, builds and starts TALA, and gets HTTPS |
| [`cloud/vps/deploy.sh`](../../cloud/vps/deploy.sh) | **Every update**. Pulls the latest `main`, rebuilds, migrates and restarts, with a short maintenance page |
| [`cloud/vps/backup.sh`](../../cloud/vps/backup.sh) | **Every 6 hours** via cron (`/usr/local/sbin/tala-backup`). Exports MySQL + private files, verifies checksums, syncs encrypted backups off-host to Cloudflare R2, and records safe evidence |
| [`cloud/vps/nginx-tala.conf`](../../cloud/vps/nginx-tala.conf) | Used by `provision.sh`: the web server settings |
| [`cloud/vps/supervisor-tala.conf`](../../cloud/vps/supervisor-tala.conf) | Used by `provision.sh`: the queue workers and solver processes |

So the first deployment is: point your domain at the server, run one command, fill in the mail settings, create the first administrator, and wire the Cloudflare R2 backup remote. Later updates are one command.

### Why not Docker?

Docker packages programs into containers. It is useful when many services run across many servers, or when a team needs identical environments. TALA runs on one 4-vCPU / 8 GB VPS, where Docker would add memory use and a layer to learn and debug without solving a problem we have. The solver's `Dockerfile` stays in the repository for testing and the optional Cloud Run fallback.

### What professionals use

Small Laravel teams commonly use one of these:

- **Shell scripts like ours**: free and transparent; you can read every step.
- **Laravel Forge or Ploi**: paid dashboards that set up servers and deploy for you, at roughly US$10–20 per month, about as much again as TALA's whole hosting budget.
- **Ansible**: automation for many servers; more than one VPS needs.

The scripts follow the same standard layout those tools produce (Nginx + PHP-FPM + Supervisor + cron), so moving to Forge later is possible.

## 2. Before you start: Account & Pre-Provisioning Setup

This phase can be completed entirely by hand or collaboratively with an AI coding assistant. Keep all real account emails, account IDs, NIC handles, API keys, and passwords strictly outside Git (use a password manager and machine-local config only).

### Human vs. agent responsibility split

| Boundary | What belongs here |
| --- | --- |
| **Human-only** | Provider signups, KYC/2FA, card verification, clicking **Activate R2**, domain/VPS checkout, and storing secrets in a password manager |
| **Manual or agent-assisted (OAuth 2.0 MCPs)** | Checking live Hostinger domain availability/catalog prices, creating the Cloudflare R2 bucket and 14-day lifecycle rule, verifying `r2.dev` Public Access is OFF, checking OVHcloud account/VPS state, and configuring DNS records |
| **SSH-only (post-purchase)** | Running `provision.sh`, `rclone config`, `deploy.sh`, and `tala:create-system-admin` directly on the provisioned VPS |

### Provider setup checklist and gotchas

1. **OVHcloud (Philippines / Asia-Pacific):**
   - Turn **OFF** any VPN/proxy before signing up at `https://www.ovhcloud.com/asia/` (VPN signups often trigger manual anti-fraud review).
   - Select Country of tax residence **`Philippines`**, Currency **`USD - $`**, and Website **`OVHcloud World (English)`** (or `OVHcloud Asia (English)` — both route to OVHcloud's **`ca`** API/MCP platform and support the **Singapore** data center).
   - Select **Private individual** unless official institutional SEC/DTI registration documents are ready for corporate KYC. Note OVHcloud's French-to-English label: **`Name`** means **Last name / Surname**. Use real legal name, billing address, and an active `+63` mobile number.
   - Enable **Two-Factor Authentication (2FA)** immediately and generate a dedicated deployment SSH keypair on your workstation:
     ```powershell
     ssh-keygen -t ed25519 -C "<admin-email>" -f "$HOME\.ssh\tala_vps_ed25519"
     ```
   - When ready to order: provision **OVHcloud Singapore `VPS-2`** (4 vCores, 8 GB RAM, 75 GB NVMe SSD, **Ubuntu 24.04** plain OS, **Singapore** data center) and attach your `.pub` SSH key.
2. **Hostinger (Domain, DNS & Transactional Mail):**
   - Create an account at `https://www.hostinger.com/ph` and enable **2FA**.
   - Decide the web address: a bounded subdomain of an existing institution domain (e.g., `sis.servitech.edu.ph`) or a clean `.asia`, `.org`, or `.com` domain registered in **Hostinger**. Avoid renewal-trap or spam-flagged TLDs (such as `.online`, `.site`, `.website`, `.top`, `.xyz`) that spike on renewal or harm Gmail verification deliverability.
   - Provision **Starter Business Email (1-year plan)** for one automated mailbox (e.g., `notifications@<your-domain>`). Hostinger auto-configures MX, SPF, and DKIM in hPanel when domain and email share the same account.
   - In Hostinger DNS, add an **A record** pointing the chosen hostname to the OVHcloud VPS IPv4 address. DNS can take from minutes to a few hours; HTTPS cannot be issued until it resolves.
3. **Cloudflare R2 (Off-Host Encrypted Backups):**
   - Create/open your institution's Cloudflare account, enable **2FA**, and activate **R2 Object Storage** once in the Cloudflare Dashboard (requires a payment method on file for `$0` verification; the first **10 GB/month** of **Standard** storage and direct egress are free).
   - Create a private bucket named **`tala-sis-backups`** with Location hint **`APAC`**, Storage class **`Standard`**, and Public Access (`r2.dev`) **OFF**.
   - Attach an **Object Lifecycle rule** (`expire-old-backups`): delete objects after **14 days** (`1,209,600` seconds, matching `RETENTION_DAYS=14` in `backup.sh`) and abort incomplete multipart uploads after **1 day** (`86,400` seconds).
   - Under **R2 → Manage API Tokens**, create a least-privilege **Account API Token** named **`tala-vps-backup`**: Permissions **Object Read & Write**, **Apply to specific buckets only → `tala-sis-backups`** (never all buckets), and leave Client IP filtering blank until the VPS IP is assigned. Save the `Account ID`, `Access Key ID`, and `Secret Access Key` in a password manager (never in Git or chat).
   - *(Optional)* Add a **\$1/month Budget Alert** in the R2 billing panel for peace of mind.

### Optional agent-assisted setup via official OAuth 2.0 MCPs

If you use an MCP-capable coding assistant, all three providers offer official **OAuth 2.0** integrations (no raw API keys need to be stored in plaintext config). Keep these entries strictly in your machine-local MCP config (for example `~/.gemini/config/mcp_config.json`) — never commit them to the repository:

| Provider | Transport / Endpoint | Scope & Notes |
| --- | --- | --- |
| **Cloudflare** | Official Cloudflare MCP / platform plugin (OAuth 2.0) | Creates `tala-sis-backups` (`APAC`, `Standard`), attaches the 14-day lifecycle rule, and verifies `r2.dev` Public Access is OFF |
| **Hostinger** | Streamable HTTP: `https://mcp.hostinger.com` *(exact URL — no `/mcp` suffix)* (OAuth 2.0) | Checks live domain availability, PH catalog prices, and manages DNS records (`A`, MX, SPF, DKIM, DMARC) |
| **OVHcloud (Asia / World / PH)** | Streamable HTTP: `https://mcp.ca.ovhcloud.com/mcp` *(Asia/PH/World accounts use `ca`, not `eu`/`us`)* (OAuth 2.0) | Verifies account auth and inspects OVHcloud VPS control-plane state |

## 3. First deployment (about 20–30 minutes of waiting)

1. Open a terminal on your laptop (PowerShell works) and connect:

   ```powershell
   ssh root@YOUR_SERVER_IP
   ```

2. Download the setup script and read it before running it. It is short and every step is labeled.

   ```sh
   curl -fsSLO https://raw.githubusercontent.com/yosoykyle/SIA-TALA/main/cloud/vps/provision.sh
   less provision.sh
   ```

3. Run it with your address and an email for certificate notices:

   ```sh
   DOMAIN=sis.example.edu.ph LETSENCRYPT_EMAIL=you@example.com bash provision.sh
   ```

   It prints numbered steps. If anything fails, read the last lines, fix the cause, and run the same command again; finished steps are skipped. If your server's SSH uses a port other than 22, add `SSH_PORT=that-port` to the command, or the firewall step will lock you out.

   The script was tested end to end on December 6, 2026 in a disposable Ubuntu 24.04 system: a full install, a second run on the same server, an update through `deploy.sh`, and a restart. It has not yet run on a provisioned production VPS.

4. **Mail settings.** Open the environment file:

   ```sh
   nano /var/www/tala/.env
   ```

   Set these values (Hostinger Email shown):

   ```dotenv
   MAIL_MAILER=smtp
   MAIL_SCHEME=null
   MAIL_HOST=smtp.hostinger.com
   MAIL_PORT=587
   MAIL_USERNAME=notifications@your-domain
   MAIL_PASSWORD=the-mailbox-password
   MAIL_FROM_ADDRESS=notifications@your-domain
   INSTITUTION_NAME="Servitech Institute Asia"
   ```

   Save (Ctrl+O, Enter, Ctrl+X), then apply the change:

   ```sh
   sudo -u tala bash /var/www/tala/cloud/vps/deploy.sh
   ```

5. **Create the first System Administrator.** It asks for a name and a password of at least 15 characters:

   ```sh
   sudo -u tala php /var/www/tala/artisan tala:create-system-admin admin@your-domain
   ```

   This command works only while no active System Administrator exists; after that, invite staff from inside the app.

6. Open `https://your-address/admin`, sign in, and set up two-factor with an authenticator app. The app requires it for every staff account.

7. **Wire Cloudflare R2 client-side encrypted off-host backups.** `provision.sh` installs `rclone` and schedules `/usr/local/sbin/tala-backup` every 6 hours. Configure an S3/R2 remote (`r2`) and a client-side `crypt` wrapper (`r2-crypt`) as `root` so every database export and private-file archive is encrypted before leaving the VPS:

   ```sh
   sudo rclone config
   ```

   Create two remotes:
   - **`r2`**: type `s3`, provider `Cloudflare`, `access_key_id` and `secret_access_key` from your scoped `tala-vps-backup` token, endpoint `https://<ACCOUNT_ID>.r2.cloudflarestorage.com`.
   - **`r2-crypt`**: type `crypt`, remote `r2:tala-sis-backups`, filename encryption `standard`, directory name encryption `true`, and a strong institution-held encryption passphrase (store a separate institutional recovery copy off the VPS).

   Then wire `/etc/default/tala-backup` and run a manual verification pass:

   ```sh
   printf '%s\n' "BACKUP_OFFHOST_CMD='rclone copy \"\$RUN_DIR\" r2-crypt:\"\$STAMP\"'" | sudo tee /etc/default/tala-backup >/dev/null
   sudo chmod 600 /etc/default/tala-backup
   sudo /usr/local/sbin/tala-backup
   ```

   Confirm encrypted files appear inside `tala-sis-backups` in Cloudflare R2 and that `/var/log/tala-backup.log` finishes without errors.

## 4. Post-provisioning acceptance checks

Run these checks immediately after first deployment and record the results:

| Check | How | Good result |
| --- | --- | --- |
| System status | Admin → System Health | App & Database, Job Queue, Mail / SMTP, and Scheduling Solver all **Available** |
| Email delivery | System Health → Mail / SMTP → Send test email | Arrives in the inbox, not spam (verify SPF/DKIM/DMARC records in Hostinger hPanel if it lands in spam) |
| Off-host encrypted backup | `sudo /usr/local/sbin/tala-backup` | Encrypted generation lands in Cloudflare R2 `tala-sis-backups` and `operational_events` records `outcome: SUCCEEDED` with `off_host_result: PASSED` |
| Timetable generation | Term Planning → Generate timetable with real term data | Draft appears in about 1–2 minutes |
| Page speed during generation | While a generation runs, open several pages as another user and note load times | Pages stay responsive (2 vCores remain free for web/DB while `SOLVER_WORKER_COUNT=2` runs on the 4-vCore `VPS-2`) |
| Restart survival | `sudo reboot`, wait a minute, open the site | Site, queue workers, and solver come back on their own |

Record the page-speed result in the formulation §11.8 or the active GitHub Issue. If pages become unusable during generation, the documented fallback is moving the solver to Cloud Run.

## 5. Updating the live site

After changes are merged to `main` and CI is green:

```sh
ssh root@YOUR_SERVER_IP
sudo -u tala bash /var/www/tala/cloud/vps/deploy.sh
```

Visitors see a short maintenance page for about a minute. The script prints the previous version's commit ID; write it down.

### Rolling back a bad update

```sh
cd /var/www/tala
sudo -u tala php artisan down
sudo -u tala git checkout PREVIOUS_COMMIT_ID
sudo -u tala composer install --no-dev --optimize-autoloader
sudo -u tala npm ci && sudo -u tala npm run build
sudo -u tala php artisan optimize
sudo -u tala php artisan queue:restart
sudo -u tala php artisan up
```

If the bad update included database migrations, do not roll the database back by hand; restore from backup only with the [Deployment and Recovery Runbook](../TALA-Deployment-Recovery-Runbook.md). When the fix is on `main`, return with `sudo -u tala git checkout main` and run `deploy.sh`.

## 6. Everyday operations

| Task | Command |
| --- | --- |
| Are the worker and solver running? | `sudo supervisorctl status` |
| Restart the solver | `sudo supervisorctl restart tala-solver` |
| Application errors | `tail -n 100 /var/www/tala/storage/logs/laravel.log` |
| Worker or solver output | `tail -n 100 /var/www/tala/storage/logs/worker-default.log` (or `worker-scheduling.log`, `solver.log`) |
| Backup output | `tail -n 100 /var/log/tala-backup.log` |
| Web server errors | `sudo tail -n 100 /var/log/nginx/error.log` |
| Disk space | `df -h /` |
| Memory | `free -h` |
| Operating system security updates | `sudo apt update && sudo apt upgrade` (monthly; reboot if asked) |

Where things live:

| Path | Contents |
| --- | --- |
| `/var/www/tala` | The application (a Git checkout of `main`) |
| `/var/www/tala/.env` | Production settings and secrets; never commit or share |
| `/var/www/tala/storage/app/private` | Uploaded documents and campus photos; must be in backups |
| `/home/tala/solver-venv` | The solver's Python environment |
| `/root/tala-secrets.txt` | The generated database password |
| `/etc/default/tala-backup` | Off-host Cloudflare R2 `BACKUP_OFFHOST_CMD` hook (root-only `0600`) |
| `/var/log/tala-backup.log` | Output of the 6-hourly backup cron job |

## 7. Troubleshooting

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| Certificate step failed | DNS does not point to the server yet | Check the A record (`nslookup your-address`), wait, then rerun the `certbot` command the script printed |
| "502 Bad Gateway" | PHP-FPM stopped | `sudo systemctl restart php8.3-fpm` |
| Generation stays "Queued" | Queue worker not running | `sudo supervisorctl status`, then `sudo supervisorctl restart all` |
| Solver shows Unavailable in System Health | Solver process down | `sudo supervisorctl restart tala-solver`, then read `solver.log` |
| Emails not arriving | Wrong mail settings or missing DNS records | Recheck `.env`, rerun `deploy.sh`, use Send test email, verify SPF/DKIM |
| Changes to `.env` have no effect | Configuration is cached | Run `deploy.sh` (or `php artisan optimize` and `php artisan queue:restart`) |

## 8. What these scripts do not do yet

- **Isolated restore drills.** OVHcloud's included provider backup is only a supplement, and configuring Cloudflare R2 via `/etc/default/tala-backup` still requires a periodic isolated restore drill to prove RPO/RTO; see the [Deployment and Recovery Runbook](../TALA-Deployment-Recovery-Runbook.md).
- **Monitoring and alerts.** Nobody is notified automatically if the site goes down; check System Health regularly, or add an external uptime monitor.
- **PHP version.** The server uses PHP 8.3 from Ubuntu's own packages, which receive Ubuntu security updates and need no third-party source. The code supports PHP 8.2 and later; CI tests 8.2 and local development uses 8.4.
- **Account ownership.** The institution should own the OVHcloud (VPS), Hostinger (Domain/DNS/Email), and Cloudflare (R2 backups) accounts with MFA enabled and developers given delegated access, as Architecture Specification §12 requires.
