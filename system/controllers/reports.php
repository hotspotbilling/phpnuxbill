<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

_admin();
$ui->assign('_title', Lang::T('Reports'));
$ui->assign('_system_menu', 'reports');

$action = $routes['1'];
$ui->assign('_admin', $admin);

$mdate = date('Y-m-d');
$mtime = date('H:i:s');
$tdate = date('Y-m-d', strtotime('today - 30 days'));
$firs_day_month = date('Y-m-01');
$this_week_start = date('Y-m-d', strtotime('previous sunday'));
$before_30_days = date('Y-m-d', strtotime('today - 30 days'));
$month_n = date('n');

switch ($action) {
    case 'ajax':
        $data = $routes['2'];
        $reset_day = $config['reset_day'];
        if (empty($reset_day)) {
            $reset_day = 1;
        }
        //first day of month
        if (date("d") >= $reset_day) {
            $start_date = date('Y-m-' . $reset_day);
        } else {
            $start_date = date('Y-m-' . $reset_day, strtotime("-1 MONTH"));
        }
        $sd = _req('sd', $start_date);
        $ed = _req('ed', $mdate);
        $ts = _req('ts', '00:00:00');
        $te = _req('te', '23:59:59');
        $types = ORM::for_table('tbl_transactions')->getEnum('type');
        $tps = ($_GET['tps']) ? $_GET['tps'] : $types;
        $plans = array_column(ORM::for_table('tbl_transactions')->select('plan_name')->distinct('plan_name')->find_array(), 'plan_name');
        $plns = ($_GET['plns']) ? $_GET['plns'] : $plans;
        $methods = array_column(ORM::for_table('tbl_transactions')->rawQuery("SELECT DISTINCT SUBSTRING_INDEX(`method`, ' - ', 1) as method FROM tbl_transactions;")->findArray(), 'method');
        $mts = ($_GET['mts']) ? $_GET['mts'] : $methods;
        $routers = array_column(ORM::for_table('tbl_transactions')->select('routers')->distinct('routers')->find_array(), 'routers');
        $rts = ($_GET['rts']) ? $_GET['rts'] : $routers;
        $result = [];
        switch ($data) {
            case 'type':
                // One GROUP BY instead of one COUNT(*) per type. The
                // recharged_on range is sargable (indexable); the exact
                // timestamp predicate on top preserves time-of-day bounds.
                $groupQuery = function () use ($sd, $ts, $ed, $te) {
                    return ORM::for_table('tbl_transactions')
                        ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) BETWEEN ? AND ?", [strtotime("$sd $ts"), strtotime("$ed $te")])
                        ->where_gte('recharged_on', $sd)
                        ->where_lte('recharged_on', $ed);
                };
                $query = $groupQuery()
                    ->select('type')
                    ->select_expr('COUNT(*)', 'c');
                    if (count($mts) > 0) {
                        if (count($mts) != count($methods)) {
                            $w = [];
                            $v = [];
                            foreach ($mts as $mt) {
                                $w[] = 'method';
                                $v[] = "$mt - %";
                            }
                            $query->where_likes($w, $v);
                        }
                    }
                    if (count($rts) > 0) {
                        $query->where_in('routers', $rts);
                    }
                    if (count($plns) > 0) {
                        $query->where_in('plan_name', $plns);
                    }
                $counts = [];
                foreach ($query->group_by('type')->find_array() as $row) {
                    $counts[$row['type']] = (int)$row['c'];
                }
                foreach ($tps as $tp) {
                    $count = $counts[$tp] ?? 0;
                    if ($count > 0) {
                        $result['datas'][] = $count;
                        $result['labels'][] = "$tp ($count)";
                    }
                }
                break;
            case 'plan':
                // One GROUP BY instead of one COUNT(*) per plan.
                $query = ORM::for_table('tbl_transactions')
                    ->select('plan_name')
                    ->select_expr('COUNT(*)', 'c')
                    ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) BETWEEN ? AND ?", [strtotime("$sd $ts"), strtotime("$ed $te")])
                    ->where_gte('recharged_on', $sd)
                    ->where_lte('recharged_on', $ed);
                    if (count($tps) > 0) {
                        $query->where_in('type', $tps);
                    }
                    if (count($mts) > 0) {
                        if (count($mts) != count($methods)) {
                            $w = [];
                            $v = [];
                            foreach ($mts as $mt) {
                                $w[] = 'method';
                                $v[] = "$mt - %";
                            }
                            $query->where_likes($w, $v);
                        }
                    }
                    if (count($rts) > 0) {
                        $query->where_in('routers', $rts);
                    }
                $counts = [];
                foreach ($query->group_by('plan_name')->find_array() as $row) {
                    $counts[$row['plan_name']] = (int)$row['c'];
                }
                foreach ($plns as $pln) {
                    $count = $counts[$pln] ?? 0;
                    if ($count > 0) {
                        $result['datas'][] = $count;
                        $result['labels'][] = "$pln ($count)";
                    }
                }
                break;
            case 'method':
                foreach ($mts as $mt) {
                    $query = ORM::for_table('tbl_transactions')
                        ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) >= " . strtotime("$sd $ts"))
                        ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) <= " . strtotime("$ed $te"))
                        ->where_gte('recharged_on', $sd)
                        ->where_lte('recharged_on', $ed)
                        ->where_like('method', "$mt - %");
                    if (count($tps) > 0) {
                        $query->where_in('type', $tps);
                    }
                    if (count($rts) > 0) {
                        $query->where_in('routers', $rts);
                    }
                    if (count($plns) > 0) {
                        $query->where_in('plan_name', $plns);
                    }
                    $count = $query->count();
                    if ($count > 0) {
                        $result['datas'][] = $count;
                        $result['labels'][] = "$mt ($count)";
                    }
                }
                break;
            case 'router':
                // One GROUP BY instead of one COUNT(*) per router.
                $query = ORM::for_table('tbl_transactions')
                    ->select('routers')
                    ->select_expr('COUNT(*)', 'c')
                    ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) BETWEEN ? AND ?", [strtotime("$sd $ts"), strtotime("$ed $te")])
                    ->where_gte('recharged_on', $sd)
                    ->where_lte('recharged_on', $ed);
                    if (count($tps) > 0) {
                        $query->where_in('type', $tps);
                    }
                    if (count($plns) > 0) {
                        $query->where_in('plan_name', $plns);
                    }
                $counts = [];
                foreach ($query->group_by('routers')->find_array() as $row) {
                    $counts[$row['routers']] = (int)$row['c'];
                }
                foreach ($rts as $rt) {
                    $count = $counts[$rt] ?? 0;
                    if ($count > 0) {
                        $result['datas'][] = $count;
                        $result['labels'][] = "$rt ($count)";
                    }
                }
                break;
            case 'line':
                $query = ORM::for_table('tbl_transactions')
                    ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) >= " . strtotime("$sd $ts"))
                    ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) <= " . strtotime("$ed $te"))
                    ->where_gte('recharged_on', $sd)
                    ->where_lte('recharged_on', $ed)
                    ->order_by_desc('id');
                if (count($tps) > 0) {
                    $query->where_in('type', $tps);
                }
                if (count($mts) > 0) {
                    if (count($mts) != count($methods)) {
                        $w = [];
                        $v = [];
                        foreach ($mts as $mt) {
                            $w[] = 'method';
                            $v[] = "$mt - %";
                        }
                        $query->where_likes($w, $v);
                    }
                }
                if (count($rts) > 0) {
                    $query->where_in('routers', $rts);
                }
                if (count($plns) > 0) {
                    $query->where_in('plan_name', $plns);
                }
                $datas = $query->find_array();
                $period = new DatePeriod(
                    new DateTime($sd),
                    new DateInterval('P1D'),
                    new DateTime($ed)
                );
                $dates = [];
                foreach ($period as $key => $value) {
                    $dates[] = $value->format('Y-m-d');
                }
                $dates = array_reverse($dates);
                // Preserve the historical 30-day window (the old loop stopped
                // after processing its 31st date).
                $useDates = array_slice($dates, 0, 31);
                $dateSet = array_flip($useDates);

                // Single pass over the result set. The old code rescanned all
                // rows once per (date x category) - O(days x cats x rows).
                $agg = [];
                foreach ($datas as $data) {
                    $d = $data['recharged_on'];
                    if (!isset($dateSet[$d])) {
                        continue;
                    }
                    if (in_array($data['type'], $tps, true)) {
                        $agg[$data['type']][$d] = ($agg[$data['type']][$d] ?? 0) + 1;
                    }
                    if (in_array($data['plan_name'], $plns, true)) {
                        $agg[$data['plan_name']][$d] = ($agg[$data['plan_name']][$d] ?? 0) + 1;
                    }
                    foreach ($mts as $key) {
                        if (strpos($data['method'], $key) !== false) {
                            $agg[$key][$d] = ($agg[$key][$d] ?? 0) + 1;
                        }
                    }
                    if (in_array($data['routers'], $rts, true)) {
                        $agg[$data['routers']][$d] = ($agg[$data['routers']][$d] ?? 0) + 1;
                    }
                }

                // Rebuild in the original category/date order, zero-filled.
                $temp = [];
                foreach ([$tps, $plns, $mts, $rts] as $catList) {
                    foreach ($catList as $key) {
                        if (!array_key_exists($key, $agg)) {
                            continue;
                        }
                        foreach ($useDates as $date) {
                            $temp[$key][$date] = $agg[$key][$date] ?? 0;
                        }
                    }
                }

                $result = ['labels' => $useDates];
                foreach ($temp as $key => $value) {
                    $array = ['label' => $key];
                    $total = 0;
                    foreach ($value as $k => $v) {
                        $total += $v;
                        $array['data'][] = $v;
                    }
                    if ($total > 0) {
                        $result['datas'][] = $array;
                    }
                }
                break;
            default:
                $result = ['labels' => [], 'datas' => []];
        }
        echo json_encode($result);
        die();
    case 'by-date':
    case 'activation':
        $q = trim(_post('q') ?: _get('q'));
        $keep = _post('keep');

        if (!empty($keep)) {
            ORM::raw_execute("DELETE FROM tbl_transactions WHERE date < UNIX_TIMESTAMP(DATE_SUB(NOW(), INTERVAL ? DAY))", [$keep]);
            r2(getUrl('reports/activation/'), 's', "Deleted logs older than $keep days");
        }

        $query = ORM::for_table('tbl_transactions')
            ->left_outer_join('tbl_customers', 'tbl_transactions.username = tbl_customers.username')
            ->select('tbl_transactions.*')
            ->select('tbl_customers.fullname', 'fullname')
            ->order_by_desc('tbl_transactions.id');

        if ($q !== '') {
            $query->where_like('invoice', "%$q%");
        }

        try {
            $d = Paginator::findMany($query, ['q' => $q]);
        } catch (Exception $e) {
            r2(getUrl('reports/activation/'), 'e', 'Database query failed: ' . $e->getMessage());
            $d = [];
        }

        $ui->assign('activation', $d);
        $ui->assign('q', $q);
        $ui->display('admin/reports/activation.tpl');
        break;

    case 'by-period':
        $ui->assign('mdate', $mdate);
        $ui->assign('mtime', $mtime);
        $ui->assign('tdate', $tdate);
        run_hook('view_reports_by_period'); #HOOK
        $ui->display('admin/reports/period.tpl');
        break;

    case 'period-view':
        // _req (not _post) so paginator links (GET) keep the filters.
        $fdate = _req('fdate');
        $tdate = _req('tdate');
        $stype = _req('stype');

        $d = ORM::for_table('tbl_transactions');
        $d->left_outer_join('tbl_customers', 'tbl_transactions.username = tbl_customers.username')
            ->select('tbl_transactions.*')
            ->select('tbl_customers.fullname', 'fullname')
            ->order_by_desc('tbl_transactions.id');
        if ($stype != '') {
            $d->where('type', $stype);
        }

        $d->where_gte('recharged_on', $fdate);
        $d->where_lte('recharged_on', $tdate);
        // (The qualified ORDER BY tbl_transactions.id above is kept; an
        // additional unqualified order_by_desc('id') was ambiguous with the join.)
        // Server-side pagination (was the whole period in one result set).
        $x = Paginator::findMany($d, ['fdate' => $fdate, 'tdate' => $tdate, 'stype' => $stype], 100);

        $dr = ORM::for_table('tbl_transactions');
        if ($stype != '') {
            $dr->where('type', $stype);
        }

        $dr->where_gte('recharged_on', $fdate);
        $dr->where_lte('recharged_on', $tdate);
        $xy = $dr->sum('price');

        $ui->assign('d', $x);
        $ui->assign('dr', $xy);
        $ui->assign('fdate', $fdate);
        $ui->assign('tdate', $tdate);
        $ui->assign('stype', $stype);
        run_hook('view_reports_period'); #HOOK
        $ui->display('admin/reports/period-view.tpl');
        break;

    case 'daily-report':
    default:
        $types = ORM::for_table('tbl_transactions')->getEnum('type');
        $methods = array_column(ORM::for_table('tbl_transactions')->rawQuery("SELECT DISTINCT SUBSTRING_INDEX(`method`, ' - ', 1) as method FROM tbl_transactions;")->findArray(), 'method');
        $routers = array_column(ORM::for_table('tbl_transactions')->select('routers')->distinct('routers')->find_array(), 'routers');
        $plans = array_column(ORM::for_table('tbl_transactions')->select('plan_name')->distinct('plan_name')->find_array(), 'plan_name');
        $reset_day = $config['reset_day'];
        if (empty($reset_day)) {
            $reset_day = 1;
        }
        //first day of month
        if (date("d") >= $reset_day) {
            $start_date = date('Y-m-' . $reset_day);
        } else {
            $start_date = date('Y-m-' . $reset_day, strtotime("-1 MONTH"));
        }
        $tps = ($_GET['tps']) ? $_GET['tps'] : $types;
        $mts = ($_GET['mts']) ? $_GET['mts'] : $methods;
        $rts = ($_GET['rts']) ? $_GET['rts'] : $routers;
        $plns = ($_GET['plns']) ? $_GET['plns'] : $plans;
        $sd = _req('sd', $start_date);
        $ed = _req('ed', $mdate);
        $ts = _req('ts', '00:00:00');
        $te = _req('te', '23:59:59');
        $urlquery = str_replace('_route=reports', '', $_SERVER['QUERY_STRING']);


        $query = ORM::for_table('tbl_transactions')
            ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) >= " . strtotime("$sd $ts"))
            ->whereRaw("UNIX_TIMESTAMP(CONCAT(`recharged_on`,' ',`recharged_time`)) <= " . strtotime("$ed $te"))
            ->where_gte('recharged_on', $sd)
            ->where_lte('recharged_on', $ed)
            ->left_outer_join('tbl_customers', 'tbl_transactions.username = tbl_customers.username')
            ->select('tbl_transactions.*')
            ->select('tbl_customers.fullname', 'fullname')
            ->order_by_desc('tbl_transactions.id');
        if (count($tps) > 0) {
            $query->where_in('type', $tps);
        }
        if (count($mts) > 0) {
            $w = [];
            $v = [];
            foreach ($mts as $mt) {
                $w[] = 'method';
                $v[] = "$mt - %";
            }
            $query->where_likes($w, $v);
        }
        if (count($rts) > 0) {
            $query->where_in('routers', $rts);
        }
        if (count($plns) > 0) {
            $query->where_in('plan_name', $plns);
        }
        // Total must be computed BEFORE the paginator applies LIMIT/OFFSET to
        // the shared query object (previously summed only the current page).
        $dr = $query->sum('price');
        $d = Paginator::findMany($query, [], 100, $urlquery);

        $ui->assign('methods', $methods);
        $ui->assign('types', $types);
        $ui->assign('routers', $routers);
        $ui->assign('plans', $plans);
        $ui->assign('filter', $urlquery);

        // time
        $ui->assign('sd', $sd);
        $ui->assign('ed', $ed);
        $ui->assign('ts', $ts);
        $ui->assign('te', $te);

        $ui->assign('mts', $mts);
        $ui->assign('tps', $tps);
        $ui->assign('rts', $rts);
        $ui->assign('plns', $plns);

        $ui->assign('d', $d);
        $ui->assign('dr', $dr);
        $ui->assign('mdate', $mdate);
        run_hook('view_daily_reports'); #HOOK
        $ui->display('admin/reports/list.tpl');
        break;
}
