# PHPNuxBill on Docker

Runs PHPNuxBill with its database, its scheduled jobs and, optionally, FreeRADIUS. The site is published by nginx (or another reverse proxy) on the same server.

## What runs

| Service | What it does |
|---|---|
| `app` | PHP 8.3 and Apache serving PHPNuxBill, on `127.0.0.1:APP_PORT` only. Has `radclient`, which PHPNuxBill uses to disconnect RADIUS customers. |
| `db` | MariaDB 11.4. Its data is kept in the `db` volume. Reachable from this server only (`127.0.0.1:DB_LOCAL_PORT`). |
| `cron` | Runs `system/cron.php` every 5 minutes, `system/cron_reminder.php` once a day at `REMINDER_TIME`, and the Marketplace sync every 6 hours. Once a day at `BACKUP_TIME`, it writes a compressed database dump to `BACKUP_DIR` and keeps `BACKUP_DAYS` days of them. The dumps hold customer passwords, so only root can read them (use `sudo`). |
| `freeradius` | FreeRADIUS 3.2 on ports 1812 and 1813, using PHPNuxBill's RADIUS tables. It starts only with `COMPOSE_PROFILES=radius`. |

The code isn't copied into the image. It is the folder `APP_DIR`, mounted into `app` and `cron`. The in-app updater, the Marketplace, uploads and language files therefore survive a rebuild, as on a normal server.

## Install

1. Put this folder somewhere outside the web folder, for example `/opt/phpnuxbill`. Put PHPNuxBill's code in `app/` next to it, or point `APP_DIR` at it.
2. Copy `.env.example` to `.env` and fill it in, with long random passwords.
3. Run `docker compose up -d --build`.
4. Add `nginx/phpnuxbill.conf` to the server's nginx, with your domain and certificate (and, if you changed `APP_PORT`, the same port in its `proxy_pass` line). Reload nginx.
5. Open `https://your-domain/install`. For the database, use host `db` and the name, user and password from `.env`. Tick RADIUS if you use it.
6. In `config.php`, replace the `define("APP_URL", ...)` line with your address, for example `define("APP_URL", "https://billing.example.com");`. The scheduled jobs have no web address of their own, so without this they build wrong links.
7. In Settings > Localisation, set the same time zone as `TZ` in `.env`.

## RADIUS

FreeRADIUS reads customers, plans and the NAS list straight from the database (MySQL mode). Use the **Radius** device for RADIUS plans.

- **Vouchers are activated on their first login.** For a name the tables don't know, FreeRADIUS asks `radius.php` once. If the name is an unused voucher, `radius.php` activates it. The account is then read from the tables like any other, so its password, expiry, time limit and data limit always come from the tables.
- **Routers come from Radius > NAS.** FreeRADIUS restarts by itself within 20 seconds of a NAS being added, changed or removed.
- **Limits:**
  - The time limit (`Max-All-Session`) is sent to the router as `Session-Timeout`.
  - The data limit (`Max-Data`) is sent as `Mikrotik-Total-Limit`; data above 4 GiB goes in `Mikrotik-Total-Limit-Gigawords`.
  - Both are counted from the customer's sessions in `radacct`.
- **Expiry is read in PHPNuxBill's time zone** (Settings > Localisation). FreeRADIUS restarts in the new zone within 20 seconds of it being changed.
- **Each session is stored under the router address it arrives from, not the NAS-IP-Address inside the packet.** With routers on a VPN, that is the router's tunnel address. Add each router as a NAS at that address, with its own secret, so disconnects find it.
- **REST secret:** if Settings > FreeRadius has one, put the same value in `RADIUS_REST_SECRET`. Use letters and digits only: FreeRADIUS refuses to start with any other character in it.

FreeRADIUS uses the server's own network. The server's firewall therefore decides who can reach ports 1812 and 1813: open them only to your routers, or only on the VPN interface. The Routely Full VPN join script does the latter. Routers send RADIUS to the server's real IP or VPN address. Cloudflare does not carry RADIUS.

## Everyday commands

```bash
docker compose ps                          # what is running
docker compose logs -f freeradius          # FreeRADIUS, including NAS reloads
docker compose logs cron                   # scheduled jobs and backups
docker compose pull db && docker compose build --pull && docker compose up -d   # newer images (MariaDB, and the bases of the built ones)
sudo gunzip -c backups/FILE.sql.gz | docker compose exec -T db sh -c 'mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"'   # restore a backup
```

Updates to PHPNuxBill itself go through `/update.php`, as on any server.
