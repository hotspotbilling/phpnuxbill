# Web-server hardening (production)

The application protects itself in code (CLI-only crons, installer/updater
guards), but the web server must never serve executable PHP from `system/`
(except the public API entry point), never serve `config.php`, and never
execute uploaded files. `.htaccess` rules only work on Apache — on Nginx
you must add the equivalent `location` rules.

## Apache (mod_php / php-fpm with `.htaccess` enabled)

1. Ensure the project root `.htaccess` is the shipped firewall file
   (`.htaccess_firewall` in the repo root): it denies direct PHP access
   except `index.php`, `update.php` (SuperAdmin + POST/CSRF in code) and
   `radius.php` (shared-secret/IP allowlist in code).
2. Keep `system/.htaccess` in place: it denies all PHP under `system/`
   except `system/api.php`. `cron.php` / `cron_reminder.php` are CLI-only
   and refuse web requests regardless.
3. Deny PHP execution in upload directories (add to the vhost or
   `system/uploads/.htaccess`):

```apache
<FilesMatch "\.php$">
    Require all denied
</FilesMatch>
```

4. After installation, delete or deny the whole `install/` directory.

## Nginx + php-fpm

```nginx
# Never execute or serve PHP from system/ except the public API entry point.
# Exact-match locations win over prefix locations in Nginx.
location = /system/api.php { allow all; }   # adjust if installed in a subdir
location ^~ /system/ { deny all; return 404; }

# Installer must not be reachable once installed.
location ^~ /install/ { deny all; return 404; }

# Secrets and runtime files
location = /config.php { deny all; return 404; }
location ^~ /ui/compiled/ { deny all; return 404; }
location ~* ^/system/uploads/.*\.php$ { deny all; return 404; }
location ~* ^/system/cache/.*$ { deny all; return 404; }

# The front controller handles everything else:
location / {
    try_files $uri $uri/ /index.php?$args;
}
location = /index.php { include fastcgi_params; fastcgi_pass unix:/run/php/php8.2-fpm.sock; }
location = /update.php { include fastcgi_params; fastcgi_pass unix:/run/php/php8.2-fpm.sock; }
location = /radius.php { include fastcgi_params; fastcgi_pass unix:/run/php/php8.2-fpm.sock; }
```

Notes:

- Crons run from the crontab (`php /path/to/system/cron.php`), never HTTP.
- `radius.php` additionally requires the configured shared secret
  (`X-Radius-Secret` header or `Authorization: Bearer`) and/or IP allowlist;
  see `$radius_rest_secret` in `config.sample.php`.
- Restrict the FreeRADIUS server's access to `radius.php` at the firewall
  level to the NAS/FreeRADIUS hosts where possible.
