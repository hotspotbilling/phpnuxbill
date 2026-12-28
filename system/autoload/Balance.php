<?php
/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/
/**
 *  This script is for managing user balance
 **/

class Balance
{

    /** $before: set to the balance this credit was added to, read by the same statement (null when it is not known) */
    public static function plus($id_customer, $amount, &$before = null)
    {
        $before = null;
        // one atomic increment (never read, added and written back): two credits for one customer at once cannot overwrite each other.
        // The balance it replaced is kept in a session variable by that same statement, under its row lock: what this credit was
        // added to, whatever other credit runs before or after it (a receipt then shows only its own credit)
        try {
            $db = ORM::getDb();
            $db->exec('SET @pnb_balance_before = NULL');
            $st = $db->prepare('UPDATE tbl_customers SET balance = (@pnb_balance_before := balance) + ? WHERE id = ?');
            $st->execute([(float) $amount, (int) $id_customer]);
            try {
                // credited already: a failure to read it back leaves $before unknown, never turns the credit into a failure
                $prior = $db->query('SELECT @pnb_balance_before')->fetchColumn();
                if ($prior !== null && $prior !== false) {
                    $before = (float) $prior;
                }
            } catch (Throwable $e) {
            }
            if ($st->rowCount() === 1) {
                return true;
            }
            // no row changed: the customer is gone (not credited), or the amount was 0 (nothing to add)
            return (bool) ORM::for_table('tbl_customers')->select('id')->find_one((int) $id_customer);
        } catch (Throwable $e) {
            return false; // false: not credited (the callers that check it stop)
        }
    }

    public static function transfer($id_customer, $phoneTarget, $amount)
    {
        global $config;
        $amount = round(floatval($amount), 2);
        if ($amount <= 0) {
            return false;
        }
        $c = ORM::for_table('tbl_customers')->where('id', $id_customer)->find_one();
        if (!$c || floatval($c['balance']) < $amount) {
            return false;
        }
        $target = ORM::for_table('tbl_customers')->where('username', $phoneTarget)->find_one();
        if (!$target) {
            return false;
        }
        if (Balance::min($id_customer, $amount)) {
            return Balance::plusByPhone($phoneTarget, $amount);
        } else {
            return false;
        }
    }

    public static function min($id_customer, $amount)
    {
        $amount = round(floatval($amount), 2);
        if ($amount < 0) {
            // never allow a negative amount to credit the balance
            return false;
        }
        $c = ORM::for_table('tbl_customers')->where('id', $id_customer)->find_one();
        if (!$c) {
            return false;
        }
        $c->balance = $c['balance'] - $amount;
        $c->save();
        return true;
    }

    public static function plusByPhone($phone_customer, $amount)
    {
        $amount = round(floatval($amount), 2);
        if ($amount <= 0) {
            return false;
        }
        $c = ORM::for_table('tbl_customers')->where('username', $phone_customer)->find_one();
        if ($c) {
            $c->balance = $amount + $c['balance'];
            $c->save();
            return true;
        }
        return false;
    }

    public static function minByPhone($phone_customer, $amount)
    {
        $c = ORM::for_table('tbl_customers')->where('username', $phone_customer)->find_one();
        if ($c && $c['balance'] >= $amount) {
            $c->balance = $c['balance'] - $amount;
            $c->save();
            return true;
        } else {
            return false;
        }
    }
}
