<?php

class Voucher
{

    // show Description
    function description()
    {
        return [
            'title' => 'Voucher',
            'description' => 'This Devices will Create Voucher and send it to customer via email or SMS or whatsapp, then customer can use it to recharge their account, Set Plan for Voucher in the expired section',
            'author' => 'ibnu maksum',
            'url' => [
                'Github' => 'https://github.com/hotspotbilling/phpnuxbill/',
                'Telegram' => 'https://t.me/phpnuxbill',
                'Donate' => 'https://paypal.me/ibnux'
            ]
        ];
    }

    // Add Customer to Mikrotik/Device
    function add_customer($customer, $plan)
    {
        global $config;
        if (!empty($plan['plan_expired'])) {
            $p = ORM::for_table('tbl_plans')->where('id', $plan['plan_expired'])->find_one();
            if ($p) {
                // the voucher is redeemed on its own plan ($p), so it carries that plan's router: a RADIUS one keeps the name 'radius'
                // (routerId('radius') is null, so Package::followRename() below returns at once). Any other takes $p's router name and
                // that router's id from one read (see Package::followRename): a name given to another router meanwhile is never paired
                // with this one's id. No router has the name: null, and the code keeps the name it was made with, never another router's
                $router_name = 'radius';
                $router_id = null;
                if ($p['is_radius'] != '1') {
                    $rs = ORM::getDb()->prepare('SELECT p.routers, r.id FROM tbl_plans p LEFT JOIN tbl_routers r ON r.name = p.routers WHERE p.id = ?');
                    $rs->execute([(int) $p['id']]);
                    $rows = $rs->fetchAll(PDO::FETCH_NUM);
                    if (!$rows) {
                        r2(U . 'order', 'e', "Plan not found");
                    }
                    $router_name = (string) $rows[0][0];
                    // router names are not unique in the schema: a name two routers share does not say which one the code is for, and
                    // its redemption would be refused, so no code is issued for it (the caller reports the failure)
                    if (count($rows) > 1) {
                        throw new Exception(Lang::T('More than one router has this plan\'s router name. Contact support.'));
                    }
                    $router_id = $rows[0][1] !== null ? (int) $rows[0][1] : null;
                    if ($router_name === '') {
                        // a legacy plan with no router named: the plan sold's router, as before, not followed by id
                        $router_name = (string) $plan['routers'];
                        $router_id = null;
                    }
                }
                repeat:
                if ($config['voucher_format'] == 'numbers') {
                    $code = generateUniqueNumericVouchers(1, 10)[0];
                } else {
                    $code = strtoupper(substr(md5(time() . rand(10000, 99999)), 0, 10));
                    if ($config['voucher_format'] == 'low') {
                        $code = strtolower($code);
                    } else if ($config['voucher_format'] == 'rand') {
                        $code = Lang::randomUpLowCase($code);
                    }
                }
                $code = 'GC'.$customer['id'] . 'C' . $code;
                if (ORM::for_table('tbl_voucher')->whereRaw('BINARY `code` = ?', [$code])->find_one()) {
                    // if exist, generate another code
                    goto repeat;
                }
                $d = ORM::for_table('tbl_voucher')->create();
                $d->type = $p['type'];
                $d->routers = $router_name;
                $d->id_plan = $p['id'];
                $d->code = $code;
                $d->user = '0';
                $d->status = '0';
                $d->generated_by = $customer['id'];
                if ($d->save()) {
                    // a router renamed while this was written: the code follows to the new name (see Package). Followed by
                    // $p, the plan the router name was taken from
                    // best effort: the code is saved, and a failed follow must not keep the customer from being given it below
                    try {
                        Package::followRename('tbl_voucher', $d->id(), $router_name, $p['id'], $router_id);
                    } catch (Throwable $ignored) {
                    }
                    $v = ORM::for_table('tbl_customers_inbox')->create();
                    $v->from = "System";
                    $v->customer_id = $customer['id'];
                    $v->subject = Lang::T('New Voucher for '.$p['name_plan'].' Created');
                    $v->date_created = date('Y-m-d H:i:s');
                    $v->body = nl2br("Dear $customer[fullname],\n\nYour Internet Voucher Code is : <span style=\"user-select: all; cursor: pointer; background-color: #000\">$code</span>\n" .
                        "Internet Plan: $p[name_plan]\n" .
                        "\nYou can use this or share it with your friends.\n\nBest Regards");
                    $v->save();
                } else {
                    r2(U . 'order', 'e', "Voucher Failed to create, Please call admin");
                }
            }else{
                r2(U . 'order', 'e', "Plan not found");
            }
        }else{
            r2(U . 'order', 'e', "Plan not found");
        }
    }

    // Remove Customer to Mikrotik/Device
    function remove_customer($customer, $plan)
    {
    }

    // customer change username
    public function change_username($plan, $from, $to)
    {
    }


    // Add Plan to Mikrotik/Device
    function add_plan($plan)
    {
    }

    // Update Plan to Mikrotik/Device
    function update_plan($old_name, $plan)
    {
    }

    // Remove Plan from Mikrotik/Device
    function remove_plan($plan)
    {
    }

    // check if customer is online
    function online_customer($customer, $router_name)
    {
    }

    // make customer online
    function connect_customer($customer, $ip, $mac_address, $router_name)
    {
    }

    // make customer disconnect
    function disconnect_customer($customer, $router_name)
    {
    }
}
