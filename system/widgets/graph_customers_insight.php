<?php

class graph_customers_insight
{
    public function getWidget()
    {
        global $CACHE_PATH,$ui;
        $u_act = ORM::for_table('tbl_user_recharges')->where('status', 'on')->count();
        if (empty($u_act)) {
            $u_act = '0';
        }
        $ui->assign('u_act', $u_act);

        $u_all = ORM::for_table('tbl_user_recharges')->count();
        if (empty($u_all)) {
            $u_all = '0';
        }
        $ui->assign('u_all', $u_all);

        $c_all = ORM::for_table('tbl_customers')->count();
        if (empty($c_all)) {
            $c_all = '0';
        }
        $ui->assign('c_all', $c_all);

        $active = (int) $u_act;
        $expired = max((int) $u_all - $active, 0);
        $inactive = max((int) $c_all - (int) $u_all, 0);
        $total = $active + $expired + $inactive;

        $segments = [];
        if ($total > 0) {
            // Donut geometry: r=70 in a 180 viewBox, 3px gaps between arcs.
            $circ = 2 * M_PI * 70;
            $offset = 0.0;
            $defs = [
                ['key' => 'active', 'label' => Lang::T('Active Users'), 'value' => $active],
                ['key' => 'expired', 'label' => Lang::T('Expired Users'), 'value' => $expired],
                ['key' => 'inactive', 'label' => Lang::T('Inactive Users'), 'value' => $inactive],
            ];
            foreach ($defs as $d) {
                $pct = $total > 0 ? round($d['value'] / $total * 100) : 0;
                $len = $total > 0 ? $d['value'] / $total * $circ : 0;
                $visible = $len > 0 ? max($len - 3, 0) : 0;
                $segments[] = [
                    'key' => $d['key'],
                    'label' => $d['label'],
                    'value' => $d['value'],
                    'pct' => $pct,
                    'dash' => round($visible, 1),
                    'rest' => round($circ - $visible, 1),
                    'offset' => round(-$offset, 1),
                ];
                $offset += $len;
            }
        }

        if ($total >= 1000000) {
            $totalLabel = rtrim(rtrim(number_format($total / 1000000, 1, '.', ''), '0'), '.') . 'M';
        } else if ($total >= 1000) {
            $totalLabel = rtrim(rtrim(number_format($total / 1000, 1, '.', ''), '0'), '.') . 'K';
        } else {
            $totalLabel = (string) $total;
        }

        $ui->assign('insight', [
            'segments' => $segments,
            'total' => $total,
            'totalLabel' => $totalLabel,
            'empty' => $total <= 0,
            'uid' => substr(md5(uniqid('', true)), 0, 6),
        ]);
        return $ui->fetch('widget/graph_customers_insight.tpl');
    }
}
