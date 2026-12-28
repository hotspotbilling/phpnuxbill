<?php
/**
 * PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 * by https://t.me/ibnux
 * Used to clean up stale sessions in rad_acct and radacct tables
 * Maintained by: https://t.me/focuslinkstech
 *
 * Optional: system/cron.php already does this on every run. Schedule this script only when the main cron runs less often than
 * every 5 minutes and stale sessions should be closed sooner. Running both is harmless (one conditional UPDATE).
 **/

// Check if script is run from CLI (before loading anything)
if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.");
}

include __DIR__ . "/../../init.php";

// Not tied to radius_enable (the FreeRadius MySQL module): RADIUS REST (radius.php, rad_acct) works without it, and the main cron
// closes stale sessions whatever it is set to. A table that does not exist is skipped by closeStale(), not reported as a failure.

// the same closing the main cron does on every run (RadiusSessions): this script is for a site that wants it more often
$minutes = RadiusSessions::staleMinutes($config);
if ($minutes < 1) {
    die("Clearing stale sessions is disabled in configuration.");
}
$result = RadiusSessions::closeStale($minutes);
foreach ($result['lines'] as $line) {
    echo $line . "\n";
}
echo "Cleaned up " . $result['closed'] . " stale sessions\n";
exit($result['failed'] ? 1 : 0);
