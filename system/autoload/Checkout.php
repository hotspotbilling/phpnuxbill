<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 *  What a customer pays for a plan in the portal. The page that shows the price (order/gateway) and the ones that charge it
 *  (order/buy, order/pay) both ask total(), so they cannot differ, and nothing about the price is read from the browser.
 *
 *  A coupon entered on the page is kept in the session by its code, for one plan. Its discount is worked out here from the coupon
 *  every time, and one use is counted when it is paid with (takeCoupon()), not when it is entered. The use is written on the order
 *  it is counted for (keepCharge()), so the order can give it back without the session it was made in.
 **/
class Checkout
{
    /** An order that was never sent to a gateway (status 4: given up). One with a gateway reference was sent, and may still be paid */
    private const UNSENT = "status IN (1, 4) AND COALESCE(pg_url_payment, '') = '' AND COALESCE(gateway_trx_id, '') = ''";

    /** The coupon whose use takeCoupon() counted, until it is paid with: given back if the request ends first */
    private static $held = 0;
    private static $guarded = false;

    /** The orders this request holds (holdOrder()): id => the connection its lock is on */
    private static $orders = [];

    /**
     * @return array price (before the discount), discount, bills, add_cost, tax, total, coupon (its row, or null), counted (one use of it is
     *               counted already) and error (why a coupon entered before no longer applies, or '')
     */
    public static function total($plan, $id_customer)
    {
        $price = round((float) Package::priceFor($plan, $id_customer), 2);
        $bills = [];
        $add_cost = 0;
        if ($plan['type'] !== 'Balance') { // a balance top-up has no extra bills
            list($bills, $add_cost) = User::getBills($id_customer);
        }
        $coupon = null;
        $discount = 0;
        $error = '';
        $counted = false;
        $kept = self::kept($plan, $id_customer);
        if ($kept) {
            list($coupon, $discount, $error) = self::check($kept['code'], $plan, $price, $counted = $kept['order'] > 0);
            if ($error !== '') {
                self::dropCoupon();
            }
        }
        $tax = self::tax($price - $discount);
        return ['price' => $price, 'discount' => $discount, 'bills' => $bills, 'add_cost' => $add_cost, 'tax' => $tax,
            'total' => round($price - $discount + $add_cost + $tax, 2), 'coupon' => $coupon, 'counted' => $counted, 'error' => $error];
    }

    /** The tax on an amount, by Settings > Tax (0 when it is off) */
    private static function tax($amount)
    {
        global $config;
        if (($config['enable_tax'] ?? 'no') !== 'yes') {
            return 0;
        }
        $rate = ($config['tax_rate'] ?? null) === 'custom' ? ($config['custom_tax_rate'] ?? 0) : ($config['tax_rate'] ?? 0);
        return round(Package::tax($amount, (float) $rate), 2);
    }

    /** What a purchase without a coupon costs (a staff recharge, an auto-renewal), as total() gives it */
    public static function plain($plan, $id_customer, $taxed = true)
    {
        $price = round((float) Package::priceFor($plan, $id_customer), 2);
        list($bills, $add_cost) = $plan['type'] === 'Balance' ? [[], 0] : User::getBills($id_customer); // as in total()
        $tax = $taxed ? self::tax($price) : 0;
        return ['price' => $price, 'discount' => 0, 'bills' => $bills, 'add_cost' => $add_cost, 'tax' => $tax, 'total' => round($price + $add_cost + $tax, 2)];
    }

    /**
     * Before an order is sent to its gateway: keeps what its price is made of, for the invoice once it is paid (chargeOf()), and
     * counts the use of the coupon in $sum on it. All of it is saved, or nothing is.
     * @param int $earlier the order this one replaces (another gateway chosen), or this one before it was reused
     * @return string '' or why the order may not be sent
     */
    public static function keepCharge($order, $sum, $earlier = 0)
    {
        $want = $sum['coupon'] ? (int) $sum['coupon']['id'] : 0;
        $kept = array_intersect_key($sum, array_flip(['price', 'discount', 'bills', 'add_cost', 'tax', 'total'])) + ($want ? ['coupon' => $want] : []);
        $mine = (int) ($_SESSION['order_coupon']['order'] ?? 0);
        $from = array_unique(array_filter([$sum['counted'] ? $mine : 0, (int) $earlier, (int) $order]));
        if (!self::holdAll($from)) { // another purchase with this coupon is on its way: a second use is not counted for this one
            self::leaveOrder($order); // the caller gives it up
            self::leaveOrder($earlier);
            return self::busy();
        }
        try {
            $ok = self::together(function () use ($order, $want, $kept, $from) {
                if (!self::moveOrCount($want, $from)) {
                    return false;
                }
                ORM::getDb()->prepare('UPDATE tbl_payment_gateway SET charge = ? WHERE id = ?')->execute([json_encode($kept), (int) $order]);
                return true;
            });
        } catch (Throwable $e) {
            if ($want || !self::noColumn($e)) {
                _log('Order #' . (int) $order . ' was not sent to its gateway: what it is made of could not be saved: ' . $e->getMessage(), 'Package');
                return Lang::T('Failed to create Transaction..');
            }
            $ok = true; // the database update that adds the column has not been run: the order's price is still recorded, without the details
        }
        if (!$ok) {
            unset($_SESSION['order_coupon']);
            return Lang::T('Coupon usage limit reached');
        }
        if ($want && isset($_SESSION['order_coupon'])) {
            $_SESSION['order_coupon']['order'] = (int) $order; // until it is sent or paid, the purchase can be tried again with it
        } elseif (!$want && in_array($mine, $from, true)) {
            unset($_SESSION['order_coupon']); // it was on the order this one took the place of
        }
        return '';
    }

    /**
     * Keeps an order for this request, until it ends. An order is held from before its charge is kept until its gateway has answered
     * (create_transaction() ends the request), and whoever cancels it, replaces it or takes its coupon use must hold it too: the use
     * cannot leave an order whose payment page is being made. Read the order again after it is held.
     * @return bool false when another request holds it
     */
    public static function holdOrder($order)
    {
        $order = (int) $order;
        if ($order <= 0 || !empty(self::$orders[$order])) {
            return true;
        }
        $db = self::lockDb();
        if ($db === null) {
            return false;
        }
        // the lock's name is server-wide, so the schema is in it
        $st = $db->prepare("SELECT GET_LOCK(CONCAT('pnb_send_', LEFT(MD5(DATABASE()), 12), '_', ?), 0)");
        $st->execute([$order]);
        $got = $st->fetchColumn();
        $st->closeCursor();
        if ((int) $got !== 1) { // 0: another request has it; null: the database could not give it
            return false;
        }
        if (!self::$orders) {
            // a connection kept open between requests would keep the lock too
            register_shutdown_function(function () {
                foreach (self::$orders as $id => $db) {
                    try {
                        $db->prepare("SELECT RELEASE_LOCK(CONCAT('pnb_send_', LEFT(MD5(DATABASE()), 12), '_', ?))")->execute([$id]);
                    } catch (Throwable $e) {
                        // the database lets go of it when this connection closes
                    }
                }
            });
        }
        self::$orders[$order] = $db;
        return true;
    }

    /**
     * The connection an order's lock is taken on: the app's own, or a new one for each order on a database that frees the lock a
     * connection holds when it takes another (MikrotikVpn::nestedLocks() false), so every order held stays held until the request ends.
     * null when that connection cannot be opened
     */
    private static function lockDb()
    {
        if ((class_exists('MikrotikVpn') || DeviceLoader::load('MikrotikVpn')) && MikrotikVpn::nestedLocks()) {
            return ORM::getDb();
        }
        try {
            // never persistent: a persistent handle could be the app's own session
            $opts = (array) (ORM::get_config('driver_options') ?: []);
            $opts[PDO::ATTR_PERSISTENT] = false;
            $db = new PDO(ORM::get_config('connection_string'), ORM::get_config('username'), ORM::get_config('password'), $opts);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            return $db;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function holdAll($orders)
    {
        foreach ($orders as $order) {
            if (!self::holdOrder($order)) {
                return false;
            }
        }
        return true;
    }

    /** What a customer is told when another request holds the order */
    public static function busy()
    {
        return Lang::T('This order is being sent to the payment gateway. Try again in a moment.');
    }

    /** Runs $do in a transaction (the caller's, when there is one): what it writes is saved together, or not at all when it throws */
    private static function together(callable $do)
    {
        $db = ORM::getDb();
        if ($db->inTransaction()) {
            return $do();
        }
        $db->beginTransaction();
        try {
            $done = $do();
            $db->commit();
            return $done;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** Whether the error is that the database update adding tbl_payment_gateway.charge has not been run */
    private static function noColumn($e)
    {
        return $e instanceof PDOException && (string) $e->getCode() === '42S22';
    }

    /**
     * One use of coupon $want (0: none), taken off one of the orders $from when one holds it, otherwise counted now. Any other use
     * those orders hold is given back. The orders are held already (holdAll()). One statement checks the limit and counts, so two customers cannot both take the last use.
     * @return bool false when the last use went to someone else. Call it inside together()
     */
    private static function moveOrCount($want, $from)
    {
        $have = false;
        foreach ($from as $order) {
            $coupon = self::detach($order);
            if ($coupon && $coupon === $want && !$have) {
                $have = true;
            } elseif ($coupon) {
                self::giveBack($coupon);
            }
        }
        if (!$want || $have) {
            return true;
        }
        $st = ORM::getDb()->prepare("UPDATE tbl_coupons SET usage_count = usage_count + 1 WHERE id = ? AND status = 'active' AND (max_usage <= 0 OR usage_count < max_usage)");
        $st->execute([$want]);
        return $st->rowCount() === 1;
    }

    /**
     * For Package::rechargeUser(): what was paid with the online payment this recharge is for, or null when it is for none. The
     * payment is the one named in the note (PaymentClaim::note()), or the order the page has open.
     */
    public static function chargeOf($note, $trx, $id_customer, $plan_id)
    {
        if (preg_match('/Payment ref \[(\d+):/', (string) $note, $m) && strpos($note, PaymentClaim::note($m[1])) !== false) {
            $trx = ORM::for_table('tbl_payment_gateway')->find_one((int) $m[1]);
        }
        if (!$trx || !isset($trx['gateway'], $trx['price'], $trx['plan_id'], $trx['user_id']) || (int) $trx['plan_id'] !== (int) $plan_id
            || (int) $trx['user_id'] !== (int) $id_customer || !is_numeric($trx['price'])) {
            return null;
        }
        $paid = round((float) $trx['price'], 2);
        $kept = json_decode((string) ($trx['charge'] ?? ''), true);
        if (is_array($kept) && isset($kept['total']) && round((float) $kept['total'], 2) === $paid) {
            return $kept;
        }
        // an order made before the details were kept
        list($bills, $add_cost) = ($trx['routers'] ?? '') === 'balance' ? [[], 0] : User::getBills($id_customer);
        return $paid >= $add_cost
            ? ['price' => $paid - $add_cost, 'discount' => 0, 'bills' => $bills, 'add_cost' => $add_cost, 'tax' => 0, 'total' => $paid]
            : ['price' => $paid, 'discount' => 0, 'bills' => [], 'add_cost' => 0, 'tax' => 0, 'total' => $paid];
    }

    /**
     * Whether this code may be used for this plan now.
     * @param bool $counted this customer's use of it is counted already (their order is being paid): the usage limit is not asked again
     * @return array the coupon or null, the discount, and the reason when it may not ('' when it may)
     */
    public static function check($code, $plan, $price, $counted = false)
    {
        global $config;
        $no = fn($why) => [null, 0, Lang::T($why)];
        if (($config['enable_coupons'] ?? '') !== 'yes') {
            return $no('Coupon is not active');
        }
        if ($plan['type'] === 'Balance' || $plan['routers'] === 'balance') {
            return $no('Coupon not available for Balance');
        }
        $coupon = ORM::for_table('tbl_coupons')->where('code', (string) $code)->find_one();
        if (!$coupon) {
            return $no('Coupon not found');
        }
        if ($coupon['status'] !== 'active') {
            return $no('Coupon is not active');
        }
        $today = date('Y-m-d');
        if ($today < $coupon['start_date'] || $today > $coupon['end_date']) {
            return $no('Coupon is not valid for today');
        }
        if (!$counted && $coupon['max_usage'] > 0 && $coupon['usage_count'] >= $coupon['max_usage']) {
            return $no('Coupon usage limit reached');
        }
        if ($price < $coupon['min_order_amount']) {
            return $no('The order amount does not meet the minimum requirement for this coupon');
        }
        $discount = $coupon['type'] === 'percent' ? min($price * $coupon['value'] / 100, (float) $coupon['max_discount_amount']) : (float) $coupon['value'];
        $discount = round($discount, 2);
        if ($discount >= $price) {
            return $no('Discount value exceeds the plan price');
        }
        return $discount > 0 ? [$coupon, $discount, ''] : $no('Coupon is not active');
    }

    /** Keeps a coupon that passed check() for this customer's purchase of this plan */
    public static function keepCoupon($coupon, $plan, $id_customer)
    {
        self::dropCoupon(); // another one entered before gives its use back
        $_SESSION['order_coupon'] = ['id' => (int) $coupon['id'], 'code' => (string) $coupon['code'], 'plan' => (int) $plan['id'], 'customer' => (int) $id_customer, 'order' => 0];
    }

    /**
     * Lets the coupon go. A use counted on an order that never reached a gateway is given back, so someone else can have it
     * @param bool $used it was paid with just now: its use stays counted
     */
    public static function dropCoupon($used = false)
    {
        $k = $_SESSION['order_coupon'] ?? null;
        unset($_SESSION['order_coupon']);
        if ($used) {
            self::$held = 0;
        } elseif (is_array($k) && $k['order'] > 0) {
            self::leaveOrder($k['order']);
        }
    }

    /** This order is cancelled or given up, or becomes another purchase: the use counted on it is given back, once, whatever session it was made in */
    public static function leaveOrder($order)
    {
        if ((int) $order > 0 && (int) ($_SESSION['order_coupon']['order'] ?? 0) === (int) $order) {
            unset($_SESSION['order_coupon']);
        }
        try {
            self::together(function () use ($order) {
                if ($coupon = self::detach($order)) {
                    self::giveBack($coupon);
                }
            });
        } catch (Throwable $e) {
            // the order still holds it: cancelling it again gives it back
            _log('The coupon use on order #' . (int) $order . ' was not given back: ' . $e->getMessage(), 'Package');
        }
    }

    /**
     * Takes the coupon use off an order that was never sent to a gateway: one update that only one request passes. Call it inside
     * together(), with what becomes of the use
     * @return int the coupon, or 0 when the order holds none (or was sent, or is being sent now)
     */
    private static function detach($order)
    {
        if (!self::holdOrder($order)) {
            return 0;
        }
        try {
            $st = ORM::getDb()->prepare('SELECT charge FROM tbl_payment_gateway WHERE id = ? AND ' . self::UNSENT);
            $st->execute([(int) $order]);
        } catch (Throwable $e) {
            if (self::noColumn($e)) {
                return 0;
            }
            throw $e;
        }
        $was = (string) $st->fetchColumn();
        $kept = json_decode($was, true);
        $coupon = is_array($kept) ? (int) ($kept['coupon'] ?? 0) : 0;
        if ($coupon <= 0) {
            return 0;
        }
        unset($kept['coupon']);
        $st = ORM::getDb()->prepare('UPDATE tbl_payment_gateway SET charge = ? WHERE id = ? AND charge = ? AND ' . self::UNSENT);
        $st->execute([json_encode($kept), (int) $order, $was]);
        return $st->rowCount() === 1 ? $coupon : 0;
    }

    private static function giveBack($coupon)
    {
        ORM::getDb()->prepare('UPDATE tbl_coupons SET usage_count = usage_count - 1 WHERE id = ? AND usage_count > 0')->execute([(int) $coupon]);
    }

    /**
     * Counts one use of the coupon in $sum (from total()), right before it is paid with from the balance (a gateway order counts it in
     * keepCharge()). A use counted already on an order that was never sent is moved. It is given back when the request ends before
     * dropCoupon(true), unless the recharge it was for is saved.
     * @return string '' or why nothing may be charged at the discounted price: the last use went to someone else meanwhile, or the order
     *                it is counted on is being sent to its gateway
     */
    public static function takeCoupon($sum)
    {
        if (!$sum['coupon']) {
            return '';
        }
        $id = (int) $sum['coupon']['id'];
        $from = $sum['counted'] ? [(int) ($_SESSION['order_coupon']['order'] ?? 0)] : [];
        if (!self::holdAll($from)) {
            return self::busy();
        }
        if (!self::together(fn() => self::moveOrCount($id, $from))) {
            unset($_SESSION['order_coupon']);
            return Lang::T('Coupon usage limit reached');
        }
        self::$held = $id;
        if (isset($_SESSION['order_coupon'])) {
            $_SESSION['order_coupon']['order'] = 0; // on no order now
        }
        if (!self::$guarded) {
            self::$guarded = true;
            register_shutdown_function(function () {
                if (!self::$held) {
                    return;
                }
                $db = ORM::getDb();
                if ($db->inTransaction()) {
                    $db->rollBack(); // the request ended inside it, so nothing in it is kept: the use must not be given back in it
                }
                $saved = Package::rechargeSaved();
                if ($saved === false) {
                    if (Package::rechargeWrote()) {
                        _log('A plan bought with coupon #' . self::$held . ' was not saved, and its use is given back. The access may be on the router: check the customer.', 'Package');
                    }
                    self::returnCoupon();
                } elseif ($saved === null) {
                    _log('It is not known whether a plan bought with coupon #' . self::$held . ' was saved, so its use stays counted: check the customer.', 'Package');
                }
            });
        }
        return '';
    }

    /** The payment takeCoupon() counted a use for did not go through. One that cannot be given back is tried again when the request ends */
    public static function returnCoupon()
    {
        if (!self::$held) {
            return;
        }
        try {
            self::giveBack(self::$held);
            self::$held = 0;
        } catch (Throwable $e) {
            _log('The use of coupon #' . self::$held . ' was not given back: ' . $e->getMessage(), 'Package');
        }
    }

    /** The coupon kept for this plan and customer, or null. One whose order was sent to a gateway or paid is let go */
    private static function kept($plan, $id_customer)
    {
        $k = $_SESSION['order_coupon'] ?? null;
        if (!is_array($k) || $k['plan'] !== (int) $plan['id'] || $k['customer'] !== (int) $id_customer) {
            return null;
        }
        if ($k['order'] > 0 && !self::openOrder($k)) {
            self::dropCoupon();
            return null;
        }
        return $k;
    }

    /** Whether the order the use is counted on was never sent to a gateway */
    private static function openOrder($k)
    {
        return ORM::for_table('tbl_payment_gateway')->where('id', $k['order'])->where('user_id', $k['customer'])
            ->where('plan_id', $k['plan'])->where_raw(self::UNSENT)->count() > 0;
    }
}
