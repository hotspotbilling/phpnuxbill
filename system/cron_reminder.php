<?php

/**
 * PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 * This file for reminding user about expiration
 * Example to run every at 7:00 in the morning
 * 0 7 * * * /usr/bin/php /var/www/system/cron_reminder.php
 **/

// CLI-only: this script sends SMS/WhatsApp/email reminders. It must never
// run from a web request.
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}

include "../init.php";

// Single-instance lock so overlapping runs cannot double-send reminders.
$lockFile = $CACHE_PATH . DIRECTORY_SEPARATOR . "cron_reminder.lock";
if (!is_dir($CACHE_PATH)) {
    echo "Directory '$CACHE_PATH' does not exist. Exiting...\n";
    exit(1);
}
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Script is already running. Exiting...\n";
    if ($lock !== false) {
        fclose($lock);
    }
    exit(1);
}
register_shutdown_function(function () use ($lock) {
    flock($lock, LOCK_UN);
    fclose($lock);
});

$isCli = true; // guaranteed CLI by the guard at the top of this file

$d = ORM::for_table('tbl_user_recharges')->where('status', 'on')->whereNotEqual('customer_id', '0')->find_many();

run_hook('cronjob_reminder'); #HOOK


echo "PHP Time\t" . date('Y-m-d H:i:s') . "\n";
$res = ORM::raw_execute('SELECT NOW() AS WAKTU;');
$statement = ORM::get_last_statement();
$rows = [];
while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
    echo "MYSQL Time\t" . $row['WAKTU'] . "\n";
}


$day7 = date('Y-m-d', strtotime("+7 day"));
$day3 = date('Y-m-d', strtotime("+3 day"));
$day1 = date('Y-m-d', strtotime("+1 day"));
print_r([$day1, $day3, $day7]);
foreach ($d as $ds) {
    if (in_array($ds['expiration'], [$day1, $day3, $day7])) {
        $u = ORM::for_table('tbl_user_recharges')->where('id', $ds['id'])->find_one();
        $p = ORM::for_table('tbl_plans')->where('id', $u['plan_id'])->find_one();
        $c = ORM::for_table('tbl_customers')->where('id', $ds['customer_id'])->find_one();
        if ($p['validity_unit'] == 'Period') {
            // Postpaid price from field
            $add_inv = User::getAttribute("Invoice", $ds['customer_id']);
            if (empty($add_inv) or $add_inv == 0) {
                $price = $p['price'];
            } else {
                $price = $add_inv;
            }
        } else {
            $price = $p['price'];
        }
        if ($ds['expiration'] == $day7 && $config['notification_reminder_7days'] !== 'no') {
            try {
                echo Message::sendPackageNotification(
                    $c,
                    $p['name_plan'],
                    $price,
                    Message::getMessageType($p['type'], Lang::getNotifText('reminder_7_day')),
                    $config['user_notification_reminder']
                ) . "\n";
				sleep(1); // Add 1 second delay after sending notification
            } catch (Exception $e) {
                sendTelegram("Cron Reminder failed to send 7-day reminder to " . $ds['username'] . " Error: " . $e->getMessage());
            }
        } else if ($ds['expiration'] == $day3 && $config['notification_reminder_3days'] !== 'no') {
            try {
                echo Message::sendPackageNotification(
                    $c,
                    $p['name_plan'],
                    $price,
                    Message::getMessageType($p['type'], Lang::getNotifText('reminder_3_day')),
                    $config['user_notification_reminder']
                ) . "\n";
				sleep(1); // Add 1 second delay after sending notification
            } catch (Exception $e) {
                sendTelegram("Cron Reminder failed to send 3-day reminder to " . $ds['username'] . " Error: " . $e->getMessage());
            }
        } else if ($ds['expiration'] == $day1 && $config['notification_reminder_1day'] !== 'no') {
            try {
                echo Message::sendPackageNotification(
                    $c,
                    $p['name_plan'],
                    $price,
                    Message::getMessageType($p['type'], Lang::getNotifText('reminder_1_day')),
                    $config['user_notification_reminder']
                ) . "\n";
				sleep(1); // Add 1 second delay after sending notification
            } catch (Exception $e) {
                sendTelegram("Cron Reminder failed to send 1-day reminder to " . $ds['username'] . " Error: " . $e->getMessage());
            }
        }
    }
}
