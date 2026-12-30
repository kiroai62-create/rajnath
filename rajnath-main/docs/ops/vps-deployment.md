# VPS deployment

Tested here: the application, tests and builds. **Not tested here:** Docker, because the build
sandbox cannot run containers. Run the steps below on the VPS and send me any error output.

## 1. Server
- Ubuntu 24.04 LTS, minimum 2 vCPU / 4 GB RAM / 40 GB SSD. Video calling (planned) needs more; it will be measured later, not guessed.
- DNS: `A` records for `astrorajnathjha.com` and `www` pointing to the VPS IP.
- Firewall: allow only 22 (SSH, key-only), 80 and 443.
  ```bash
  sudo ufw allow OpenSSH && sudo ufw allow 80,443/tcp && sudo ufw enable
  ```
- Install Docker Engine and the Compose plugin (docs.docker.com/engine/install/ubuntu).

## 2. First install (one command)
```bash
sudo git clone https://github.com/kiroaiwebdev-oss/rajnath.git /opt/arj && cd /opt/arj
sudo deploy/install.sh astrorajnathjha.com owner@example.com "Acharya Dr. Rajnath Jha"
```
`install.sh` creates `deploy/.env.production` with a new `APP_KEY` and random database passwords,
builds the images, runs migrations and seeders, starts the site with HTTPS (Caddy gets the
certificate automatically once DNS points at the server) and prints a one-time owner link.
Open the link within 30 minutes and set the password and authenticator app.

Everything else is entered in the admin. No file editing is needed:
- **Admin → Settings**: phone numbers, WhatsApp, email, address, map location, social links, Google/Bing verification codes.
- **Admin → Email & SMS**: SMTP (or another mail provider) and Twilio / Fast2SMS. Send the test message on that page.
- **Admin → Payments setup**: Razorpay keys (test first, then live), GSTIN and tax rates, RazorpayX, Shiprocket. Add the webhook URL shown on that page in the Razorpay dashboard.
- **Admin → Push** (Firebase), **Calling** (LiveKit or Zoom/Meet links), **AI assistant** (optional).

In-app video calls on your own LiveKit server need `RTC_DOMAIN` in `deploy/.env.production`
(for example `rtc.astrorajnathjha.com` with its own DNS record), then `deploy/deploy.sh`. See `livekit-on-vps.md`.
The site is English only (`SITE_LOCALES=en`). Hindi and 8 more languages are translated in `backend/lang/`; to switch Hindi back on, set `SITE_LOCALES=en,hi` and run `deploy/deploy.sh`.

Website content is also managed in the admin:
- **Admin → About & awards**: biography, stats (years, clients, awards), home-page text, the two portraits, and the lists for education, positions, awards (with photos), expertise, research, books and media. Each text has an optional Hindi box.
- **Admin → Gallery**: albums for pujas and anushthans, awards, events, media and the office. Upload up to 10 photos at a time (resized, location data removed) and add YouTube links. Authors upload; a content publisher publishes and picks albums for the home page.
- **Admin → Settings**: also the opening hours (per day, morning and evening) and the city, state and PIN code.
- **Admin → Catalogue**: each service can have an uploaded photo.
- **Admin → Reviews**: customers review paid orders from their account or the app; nothing is public until someone with the reviewer role publishes it. Staff can add a review received offline with a note of how permission was given, reply publicly, and pick reviews for the home page.
- **Admin → Legal pages**: privacy policy, terms, cancellation and refund policy, and shipping policy (English, optional Hindi). Publishing creates a new dated version (password + authenticator needed); old versions stay readable. The refund and shipping pages start as drafts: check and publish them before asking Razorpay for live payments.

The first deploy fills About and Gallery with the current biography, 14 awards and the office photos. Later deploys never overwrite the owner's edits.

## 2a. Search engines (SEO / AEO / GEO)
The site serves `/sitemap.xml` (all public pages, with Hindi alternates), `/robots.txt`,
`/llms.txt` and `/llms-full.txt` (summaries for AI answer engines), canonical and hreflang tags,
Open Graph cards, geo tags and schema.org data (LocalBusiness, Person, Service, Product, FAQPage, BreadcrumbList).
After going live:
1. Google Search Console: add the domain, paste the verification code in **Admin → Settings**, submit `https://<domain>/sitemap.xml`.
2. Bing Webmaster Tools: the same, with the Bing code.
3. Google Business Profile: use exactly the same name, address and phone as **Admin → Settings**.
4. Test a service page with Google's Rich Results Test.

**APP_KEY warning:** keep a copy of `APP_KEY` in a safe place. Losing it makes saved provider secrets and MFA secrets unreadable.

## 3. Backups
`install.sh` installs the nightly backup (`/etc/cron.d/arj-backup`, 02:15 server time, log `/var/log/arj-backup.log`).
Each run writes `db-<TS>.sql.gz.enc`, `files-<TS>.tar.gz.enc` and `<TS>.sha256` to `/opt/arj-backups` (kept 14 days),
encrypted (AES-256, `openssl`) with the key `/etc/arj/backup.key`.
- **Copy `/etc/arj/backup.key` into a password manager now.** Without it no backup can be restored. Keep `APP_KEY`
  (in `deploy/.env.production`) there too.
- **Off-server copy:** create an executable `/etc/arj/backup-offsite`. `backup.sh` runs it after every nightly backup
  with the backup folder as `$1`; when it fails the cron run fails. Example with rclone (set up `rclone config` first):
  ```bash
  printf '#!/bin/sh\nrclone copy --max-age 25h "$1" remote:arj-backups\n' | sudo tee /etc/arj/backup-offsite
  sudo chmod 755 /etc/arj/backup-offsite
  ```
- Older installs: run `bash deploy/backup.sh --init` once (deploy.sh also does it) and replace any old `crontab` line
  with `/etc/cron.d/arj-backup` (see `install.sh`).
- **Restore:** `deploy/restore.sh <timestamp>`. It checks the files, asks you to type `RESTORE`, first backs up the
  current state (printed timestamp, so the restore can be undone), then restores in maintenance mode. Rehearse it once.

## 4. Updates and rollback
- Update: `git pull && deploy/deploy.sh` (or `deploy/deploy.sh <tag>`). Order: build, maintenance mode, encrypted
  backup, migrations, seed, restart, site back on, check of `/ready` and `/`. Queue workers finish their current
  job before they restart, so a deploy during a broadcast can wait up to 30 minutes.
- If it fails, it prints the rollback options and the backup timestamp it took:
  - Old code on the current database: `deploy/deploy.sh <previous-tag>`. Safe only when the new release's
    migrations only added tables or columns; migrations are never undone automatically.
  - Old code and the database as it was before the deploy: `deploy/deploy.sh <previous-tag>`, then
    `deploy/restore.sh <timestamp>`. Orders and messages made after the backup are lost.
- Redis needs a password from this version on: `deploy.sh` adds `REDIS_PASSWORD` to `deploy/.env.production` itself.

## 5. Monitoring
- Point an external uptime monitor (for example UptimeRobot) at `https://astrorajnathjha.com/ready`. Alert by email or SMS on a non-200 response.
- Logs: `docker compose -f deploy/docker-compose.yml logs -f app queue queue-ai scheduler` (20 MB × 5 files kept per container).
- `docker compose -f deploy/docker-compose.yml ps` shows each container's health. `queue` runs the default queue,
  `queue-ai` the long AI report and palm drafts. Both show "unhealthy" while the site is in maintenance mode.
- The scheduler runs payment reconciliation every 10 minutes. Findings appear in **Admin → Finance**.
