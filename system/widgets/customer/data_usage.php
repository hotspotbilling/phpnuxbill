<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

class data_usage
{
    public function getWidget()
    {
        global $ui, $user;
        $usage = DataUsage::forCustomer($user);
        // nothing to show: counting is off, or no plan of theirs that runs now is counted (past days are on the Data Usage page)
        if (!$usage || !$usage['plans']) {
            return '';
        }
        $ui->assign('data_usage', $usage);
        return $ui->fetch('widget/customers/data_usage.tpl');
    }
}
