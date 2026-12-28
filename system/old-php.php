<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  Shown by index.php and update.php when the server's PHP is too old for this version. Keep to syntax that old PHP versions can read.
 **/

if (PHP_VERSION_ID >= 80200) {
    return;
}
if (!headers_sent()) {
    header('HTTP/1.1 503 Service Unavailable');
    header('Content-Type: text/html; charset=utf-8');
}
echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>PHP is too old</title></head>'
    . '<body style="font:16px/1.6 sans-serif;max-width:560px;margin:10vh auto;padding:0 20px;color:#1f2937">'
    . '<h1 style="font-size:24px">This site is being updated</h1>'
    . '<p>This version of PHPNuxBill needs <b>PHP 8.2 or newer</b>. This server has PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.</p>'
    . '<p>If this is your site: choose PHP 8.2 or newer in your hosting panel, or ask your hosting company to do it. Then sign in and open '
    . '<b>update.php</b> to finish the update. Your customers and settings are still in the database.</p>'
    . '<p>To go back to the old version instead, restore the backup of your files.</p></body></html>';
exit;
