# Server setup guide (Ubuntu 24.04 LTS)

Prepared 2026-12-26 for the public server; **not yet run on a real server** (the Docker and `cms.sh` parts were
rehearsed on an Ubuntu 24.04 userland, LINUX_DEPLOYMENT_VERIFICATION.md). Server choice: HOSTING_COST_COMPARISON.md.
Next steps after this guide: DEPLOYMENT_GUIDE.md §1 (the application), DOMAIN_DNS_HTTPS_GUIDE.md, EMAIL_PRODUCTION_GUIDE.md.

Placeholders: `<server-ip>` the server's public IPv4, `<you>` your personal user name (lower case, e.g. `admin1`).
Commands marked **(laptop)** run on your own computer; everything else on the server.

## 1. Create the server

In the provider's panel:
1. Ubuntu **24.04 LTS**, the size from HOSTING_COST_COMPARISON.md §6, a static IPv4 (IPv6 optional).
2. **Add your SSH public key at creation** (so the server never accepts a password). Create one if needed
   **(laptop)**: `ssh-keygen -t ed25519 -C "conference-cms server"` (keep the passphrase in your password manager);
   upload `~/.ssh/id_ed25519.pub` (Windows: `%USERPROFILE%\.ssh\id_ed25519.pub`).
3. **Provider firewall** (Vultr Firewall Group / DigitalOcean Cloud Firewall / Hetzner Cloud Firewall): inbound
   TCP 22, TCP 80, TCP 443, UDP 443 only; outbound all. Attach it to the server.
4. Enable the provider's console access (web console): it is the way back in if SSH ever fails.

## 2. First login and a personal admin user

```bash
ssh root@<server-ip>                                    # (laptop) key login, created in step 1
apt update && apt -y full-upgrade
timedatectl set-timezone UTC && timedatectl set-ntp true
adduser --gecos "" <you>                                # choose a strong password (used only for sudo)
usermod -aG sudo <you>
install -d -m 700 -o <you> -g <you> /home/<you>/.ssh
install -m 600 -o <you> -g <you> /root/.ssh/authorized_keys /home/<you>/.ssh/authorized_keys
```

**Lock-out guard:** keep this root session open. In a **second** terminal **(laptop)**: `ssh <you>@<server-ip>`, then
`sudo -v`. Continue only when both work.

## 3. SSH: keys only, no root login

```bash
cat > /etc/ssh/sshd_config.d/10-conference-cms.conf <<'EOF'
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
PubkeyAuthentication yes
MaxAuthTries 3
LoginGraceTime 30
X11Forwarding no
AllowUsers <you>
EOF
sshd -t && systemctl reload ssh
```

`sshd -t` must print nothing (a syntax error would otherwise stop SSH). Then, **without closing the old sessions**,
test a third login **(laptop)**: `ssh <you>@<server-ip>` must work, and `ssh root@<server-ip>` must be refused. If
the new login fails, fix or delete the file in the still-open session (`rm /etc/ssh/sshd_config.d/10-conference-cms.conf
&& systemctl reload ssh`). If every session is lost, use the provider's web console.

From now on work as `<you>` with `sudo`.

## 4. Firewall (second layer behind the provider firewall)

```bash
sudo apt -y install ufw
sudo ufw default deny incoming && sudo ufw default allow outgoing
sudo ufw limit 22/tcp            # SSH, with ufw's rate limit (6 attempts in 30 s per address)
sudo ufw allow 80/tcp && sudo ufw allow 443/tcp && sudo ufw allow 443/udp
sudo ufw enable && sudo ufw status verbose
```

Allow 22 **before** `ufw enable`. Docker writes its own firewall rules for published ports, which ufw does not see;
this is why only Caddy publishes ports (80/443) and nothing else is published at all. Check after the stack runs:
`sudo ss -tlnp` shows only 22, 80, 443 (plus 127.0.0.1-only ports if Grafana is on).

## 5. Repeated login attempts

```bash
sudo apt -y install fail2ban
sudo tee /etc/fail2ban/jail.d/sshd.local >/dev/null <<'EOF'
[sshd]
enabled = true
backend = systemd
maxretry = 5
findtime = 10m
bantime = 1h
EOF
sudo systemctl enable --now fail2ban && sudo fail2ban-client status sshd
```

With key-only SSH, attempts cannot succeed anyway; fail2ban keeps the logs and the load small. Application sign-in
attempts are limited by the application itself (Redis-shared rate limits per account and per address).

## 6. Automatic security updates

```bash
sudo apt -y install unattended-upgrades needrestart
sudo dpkg-reconfigure -f noninteractive unattended-upgrades
sudo tee /etc/apt/apt.conf.d/52conference-cms >/dev/null <<'EOF'
Unattended-Upgrade::Automatic-Reboot "true";
Unattended-Upgrade::Automatic-Reboot-Time "03:30";
EOF
```

A reboot (only when a kernel update needs one) happens at 03:30 UTC, after the 02:30 backup. Every container has
`restart: unless-stopped` and Docker starts at boot, so the CMS comes back by itself (test it once: §10). During a
conference week you can disable the automatic reboot (`"false"`) and reboot by hand after it.

## 7. Docker from Docker's repository (not Ubuntu's `docker.io`)

Ubuntu's own packages (Docker 27.5.1 / Compose v2.33.0) fail `cms.sh up` (FV-20). From docs.docker.com/engine/install/ubuntu:

```bash
sudo apt -y install ca-certificates curl git
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | sudo tee /etc/apt/sources.list.d/docker.list >/dev/null
sudo apt update && sudo apt -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo systemctl enable --now docker
docker --version && docker compose version     # rehearsed with Docker 29.10 and Compose v5.8.1
```

Do **not** add `<you>` to the `docker` group (that group is equivalent to root); run `sudo deploy/production/cms.sh …`.
Container logs are rotated by the compose files (`json-file`, 5 MB × 2 files per service).
Optional daemon defaults (`/etc/docker/daemon.json`): `{"log-driver":"json-file","log-opts":{"max-size":"10m","max-file":"3"},"live-restore":true}`
then `sudo systemctl restart docker` (before the stack runs).

## 8. Folders, ownership and permissions

```bash
sudo install -d -m 755 /srv/conference-cms
sudo git clone https://github.com/yukiii20/conference-project /srv/conference-cms/app
cd /srv/conference-cms/app && sudo git checkout <release branch or tag>     # after you approved the push
sudo install -d -m 700 /etc/conference-cms /var/backups/conference-cms
sudo install -m 600 deploy/production/production.env.example /etc/conference-cms/production.env
```

| Path | Owner / mode | Holds |
|---|---|---|
| `/srv/conference-cms/app` | root, 755 | the code (Git clone); no secrets |
| `/srv/conference-cms/init` | uid 999 (MySQL), 700 | the one-time MySQL first-start file (`cms.sh init`) |
| `/etc/conference-cms/production.env` | root, **600** | every secret (§9) |
| `/etc/conference-cms/restic.env` | root, **600** | off-site backup key and password |
| `/etc/conference-cms/caddy/` | root, 755 | generated alias redirects (no secrets) |
| `/var/backups/conference-cms` | root, **700** | daily backups (14 kept) |
| Docker volumes `cms_mysql-data`, `cms_storage-data`, `cms_caddy-data` | Docker | database, uploaded files, certificates |

## 9. Secrets

```bash
sudo nano /etc/conference-cms/production.env      # SITE, SITE_ALIASES, MAIL_FROM, BREVO_API_KEY, HEALTHCHECK_URL
sudo deploy/production/cms.sh secrets             # fills every EMPTY random value (40 characters); never changes a filled one
sudo deploy/production/cms.sh init                # MySQL first-start file with new passwords
```

Copy the filled `production.env` and `restic.env` into your password manager (they are the key to a rebuild, and
`RESTIC_PASSWORD` is the only way to read the off-site backups). Never send them by chat or e-mail; never commit them
(`.gitignore` refuses `deploy/production/*.env`). Rotation: PUBLIC_DEPLOYMENT_PLAN.md §19.

## 10. Checks before going on

```bash
sudo ufw status && sudo fail2ban-client status sshd && systemctl is-enabled docker unattended-upgrades
sudo sshd -T | grep -E '^(passwordauthentication|permitrootlogin|kbdinteractiveauthentication) '   # all "no"
```

After the application runs (DEPLOYMENT_GUIDE.md §1): `sudo ss -tlnp`, `sudo deploy/production/cms.sh health`, then
one `sudo reboot` and, two minutes later, `cms.sh health` again — everything must come back by itself.

## 11. Administrative access to internal services

Nothing internal is published. To reach Grafana (only when `cms.sh monitor full` runs; it listens on the server's
127.0.0.1:3000) open an SSH tunnel **(laptop)**: `ssh -L 3000:127.0.0.1:3000 <you>@<server-ip>`, then
http://localhost:3000 (user `admin`, `GRAFANA_PASSWORD`). MySQL: `sudo docker compose -p cms exec mysql mysql -uroot -p`
(prompted password = `MYSQL_ROOT_PASSWORD`; root exists only inside the container). Redis, storage and Prometheus:
`docker compose -p cms exec <service> …` only. Never add a `ports:` entry for them.

## 12. Resource limits and restart policies (already in the compose files)

Every service has a memory limit (PHP copies 640 MiB, MySQL 900 MiB, Grafana 320 MiB, the rest ≤ 256 MiB; Caddy 128 MiB),
`restart: unless-stopped`, `cap_drop: ALL` (with only the capabilities each needs), `no-new-privileges`, health
checks, and the application, worker and scheduler run as `www-data`. MySQL, Redis and storage are on the `private`
network (`internal: true`: no route to the internet).
