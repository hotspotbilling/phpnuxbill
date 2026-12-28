<?php


class unpaid_order
{
    public function getWidget()
    {
        global $ui, $user;
        $unpaids = ORM::for_table('tbl_payment_gateway')
            ->where('username', $user['username'])
            ->where('status', 1)
            ->find_many();

        $active = [];
        foreach ($unpaids as $unpaid) {
            // expire payments past their expired_date, or older than 24 hours
            if (strtotime($unpaid['expired_date']) < time() || strtotime($unpaid['created_date'] . ' +24 hours') < time()) {
                // not one whose payment page is being made by another request, nor one that was paid or sent since it was read
                if (Checkout::holdOrder($unpaid['id'])) {
                    ORM::get_db()->prepare("UPDATE tbl_payment_gateway SET status = 4 WHERE id = ? AND status = 1 AND COALESCE(pg_url_payment, '') = ?")
                        ->execute([$unpaid['id'], (string) $unpaid['pg_url_payment']]);
                }
                continue;
            }
            $active[] = $unpaid;
        }

        $ui->assign('unpaids', $active);
        return $ui->fetch('widget/customers/unpaid_order.tpl');
    }
}
