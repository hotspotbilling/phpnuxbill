<?php

class voucher_stocks
{
    public function getWidget()
    {
        global $CACHE_PATH,$ui;
        $cacheStocksfile = $CACHE_PATH . File::pathFixer('/VoucherStocks.temp');
        $cachePlanfile = $CACHE_PATH . File::pathFixer('/VoucherPlans.temp');
        //Cache for 5 minutes
        if (file_exists($cacheStocksfile) && time() - filemtime($cacheStocksfile) < 600) {
            $stocks = json_decode(file_get_contents($cacheStocksfile), true);
            $plans = json_decode(file_get_contents($cachePlanfile), true);
        } else {
            // Count stock with a single GROUP BY instead of 1 + 2 queries per
            // plan (each a full scan of tbl_voucher without the old code path).
            $tmp = ORM::for_table('tbl_plans')->select('id')->select('name_plan')->find_many();
            $counts = [];
            $countRows = ORM::for_table('tbl_voucher')
                ->select('id_plan')
                ->select('status')
                ->select_expr('COUNT(*)', 'c')
                ->group_by('id_plan')
                ->group_by('status')
                ->find_array();
            foreach ($countRows as $row) {
                $counts[$row['id_plan']][$row['status']] = (int)$row['c'];
            }
            $plans = array();
            $stocks = array("used" => 0, "unused" => 0);
            $n = 0;
            foreach ($tmp as $plan) {
                $unused = $counts[$plan['id']][0] ?? 0;
                $used = $counts[$plan['id']][1] ?? 0;
                if ($unused > 0 || $used > 0) {
                    $plans[$n]['name_plan'] = $plan['name_plan'];
                    $plans[$n]['unused'] = $unused;
                    $plans[$n]['used'] = $used;
                    $stocks["unused"] += $unused;
                    $stocks["used"] += $used;
                    $n++;
                }
            }
            file_put_contents($cacheStocksfile, json_encode($stocks));
            file_put_contents($cachePlanfile, json_encode($plans));
        }
        $ui->assign('stocks', $stocks);
        $ui->assign('plans', $plans);
        return $ui->fetch('widget/voucher_stocks.tpl');
    }
}