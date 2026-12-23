<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  Maintained by https://t.me/focuslinkstech
 **/

// Run before every request. The reverse proxy in front of this container ends HTTPS and says so in X-Forwarded-Proto:
// PHPNuxBill then builds https:// links (APP_URL, secure cookies) as on a server that has the certificate itself.
// The header is believed because the container's port is published on 127.0.0.1 only (compose.yml), so only the
// proxy on the same server can reach it.
if (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['SERVER_PORT'] = 443;
    $_SERVER['REQUEST_SCHEME'] = 'https';
}
