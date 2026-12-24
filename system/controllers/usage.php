<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

// The customer's own data usage in detail: the plans running now, and any dates by day or by month (counted by the cron: DataUsage)
_auth();
$user = User::_info();
$ui->assign('_user', $user);
$ui->assign('_title', Lang::T('Data Usage'));
$ui->assign('_system_menu', 'usage');

if (!DataUsage::enabled()) {
    r2(getUrl('home'), 'w', Lang::T('Data usage is not being counted'));
}

$today = date('Y-m-d');
$ranges = [
    'week' => [Lang::T('Last 7 days'), date('Y-m-d', strtotime('-6 days')), $today],
    'days' => [Lang::T('Last 30 days'), date('Y-m-d', strtotime('-29 days')), $today],
    'month' => [Lang::T('This month'), date('Y-m-01'), $today],
    'last' => [Lang::T('Last month'), date('Y-m-d', strtotime('first day of last month')), date('Y-m-d', strtotime('last day of last month'))],
    'year' => [Lang::T('Last 12 months'), date('Y-m-01', strtotime('first day of -11 months')), $today],
];
$date = function ($key) {
    $v = $_GET[$key] ?? '';
    return is_string($v) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null;
};
$from = $date('from') ?? $ranges['days'][1];
$to = $date('to') ?? $today;
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
// nothing is counted ahead of today, and a year at most is shown at once
$to = min($to, $today);
$from = max(min($from, $to), date('Y-m-d', strtotime($to . ' -366 days')));
$range = '';
foreach ($ranges as $k => $r) {
    if ($range === '' && $r[1] === $from && $r[2] === $to) {
        $range = $k;
    }
}
$type = in_array($_GET['type'] ?? '', ['Hotspot', 'PPPOE', 'VPN'], true) ? $_GET['type'] : '';

$now = DataUsage::forCustomer($user);
$details = DataUsage::details($user, $from, $to, $type);
if ($now === null || $details === null) {
    r2(getUrl('home'), 'e', Lang::T('Your data usage could not be read. Please try again later.'));
}
// the list under the chart, newest first and ten at a time
$rows = array_values(array_filter(array_reverse($details['chart']['days']), function ($d) {
    return !$d['unknown'];
}));
$pages = max(1, (int) ceil(count($rows) / 10));
$p = $_GET['p'] ?? '';
$page = min($pages, max(1, is_string($p) ? (int) $p : 1));
$ui->assign('rows', array_slice($rows, ($page - 1) * 10, 10));
$ui->assign('rows_count', count($rows));
$ui->assign('page', $page);
$ui->assign('pages', $pages);
$ui->assign('plans', $now['plans']);
$ui->assign('details', $details);
$ui->assign('ranges', $ranges);
$ui->assign('range', $range);
$ui->assign('title_range', $range !== '' ? $ranges[$range][0] : Lang::dateFormat($from) . ' - ' . Lang::dateFormat($to));
$ui->assign('from', $from);
$ui->assign('to', $to);
$ui->assign('today', $today);
$ui->assign('type', $type);
$ui->assign('keep', $type !== '' ? '&type=' . $type : '');
run_hook('customer_view_data_usage'); #HOOK
$ui->display('customer/data-usage.tpl');
