# Developer Guide: Deploying TALA to a Hostinger VPS

This guide takes TALA from this repository to a live website on one Hostinger KVM 2 VPS, as chosen in [Architecture Specification §9.1 and §13](../architecture_specification.md). It is written for developers doing this for the first time.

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
| **Cron** | Runs Laravel's scheduled tasks every minute (reservation expiry, late rosters, enrollment notices) |
| **Supervisor** | Keeps the queue worker and solver running and restarts them after a crash or reboot |
| **Certbot** | Gets and renews the free HTTPS certificate from Let's Encrypt |

### Is it one click?

Almost. Hostinger cannot install a custom Laravel system for you, so this repository includes scripts that do it:

| File | When you run it |
| --- | --- |
| [`cloud/vps/provision.sh`](../../cloud/vps/provision.sh) | **Once**, on the new server. Installs everything, creates the database, builds and starts TALA, and gets HTTPS |
| [`cloud/vps/deploy.sh`](../../cloud/vps/deploy.sh) | **Every update**. Pulls the latest `main`, rebuilds, migrates and restarts, with a short maintenance page |
| [`cloud/vps/nginx-tala.conf`](../../cloud/vps/nginx-tala.conf) | Used by `provision.sh`: the web server settings |
| [`cloud/vps/supervisor-tala.conf`](../../cloud/vps/supervisor-tala.conf) | Used by `provision.sh`: the queue worker and solver processes |

So the first deployment is: point your domain at the server, run one command, fill in the mail settings, and create the first administrator. Later updates are one command.

### Why not Docker?

Docker packages programs into containers. It is useful when many services run across many servers, or when a team needs identical environments. TALA runs on one 2-vCPU server, where Docker would add memory use and a layer to learn and debug without solving a problem we have. The solver's `Dockerfile` stays in the repository for testing and the optional Cloud Run fallback.

### What professionals use

Small Laravel teams commonly use one of these:

- **Shell scripts like ours**: free and transparent; you can read every step.
- **Laravel Forge or Ploi**: paid dashboards that set up servers and deploy for you, at roughly US$10–20 per month, about as much again as TALA's whole hosting budget.
- **Ansible**: automation for many servers; more than one VPS needs.

The scripts follow the same standard layout those tools produce (Nginx + PHP-FPM + Supervisor + cron), so moving to Forge later is possible.

## 2. Before you start

1. **Buy the VPS.** Hostinger KVM 2, operating system **Ubuntu 24.04** (plain, no control panel), data center closest to the school. Keep the root password safe and add your SSH public key in hPanel if you have one.
2. **Decide the web address**, for example `sis.servitech.edu.ph` or a domain bundled with the VPS.
3. **Point the address at the server.** In the domain's DNS settings, add an **A record** for that name with the VPS IP address. DNS can take from minutes to a few hours; HTTPS cannot be issued until it resolves.
4. **Create the automated mailbox** (for example `notifications@your-domain`) in Hostinger Email and note its password. TALA sends invites and notices from it.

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

   The script was tested end to end on December 6, 2026 in a disposable Ubuntu 24.04 system: a full install, a second run on the same server, an update through `deploy.sh`, and a restart. It has not yet run on a Hostinger VPS.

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

## 4. Acceptance checks in the first 30 days

Hostinger refunds the VPS within 30 days, so run these early:

| Check | How | Good result |
| --- | --- | --- |
| System status | Admin → System Health | App & Database, Job Queue, Mail and Scheduling Solver all **Available** |
| Email delivery | System Health → Mail → Send test email | Arrives in the inbox, not spam (add the domain's SPF/DKIM records in Hostinger if it lands in spam) |
| Timetable generation | Term Planning → Generate timetable with real term data | Draft appears in about 1–2 minutes |
| Page speed during generation | While a generation runs, open several pages as another user and note load times | Pages stay usable; this is the one measurement the benchmark could not make |
| Restart survival | `sudo reboot`, wait a minute, open the site | Site, worker and solver come back on their own |

Record the page-speed result in the formulation §11.8 or the Issue. If pages become unusable during generation, the documented fallback is moving the solver to Cloud Run.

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
| Worker or solver output | `tail -n 100 /var/www/tala/storage/logs/worker.log` (or `solver.log`) |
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

- **Backups.** Hostinger's free weekly snapshot is only a supplement. An encrypted copy outside Hostinger is required before real use; see the [Deployment and Recovery Runbook](../TALA-Deployment-Recovery-Runbook.md).
- **Monitoring and alerts.** Nobody is notified automatically if the site goes down; check System Health regularly, or add an uptime monitor.
- **PHP version.** The server uses PHP 8.3 from Ubuntu's own packages, which receive Ubuntu security updates and need no third-party source. The code supports PHP 8.2 and later; CI tests 8.2 and local development uses 8.4.
- **Account ownership.** The school should own the Hostinger account and domain, with developers given delegated access, as Architecture Specification §12 requires.
