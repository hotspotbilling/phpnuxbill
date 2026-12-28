<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/



class Package
{
    /** The customer credential lock of the recharge running: 'none' (not needed), 'held', 'busy' (not got in time), 'released' */
    private static $pwState = 'none';

    /** Customers whose credential lock rechargeUser() holds right now: released at exit if the request ends inside the recharge (r2()/_alert() exit, and a finally block does not run on exit) */
    private static $exitLocks = [];

    /** Whether the recharge running has gone past its checks to where it changes anything (a device, the recharge or the transaction) */
    private static $wrote = false;

    /** Whether the recharge running is saved: true once its transaction is committed, null while that is not known (see rechargeSaved()) */
    private static $saved = false;

    /** Progress markers of the voucher claims being redeemed, innermost last (see redeemVoucher): each claim has its own */
    private static $claims = [];

    /** How many rechargeUser() calls are running inside each other (a hook of the finished recharge can start another) */
    private static $depth = 0;

    /** How many rechargeUser() calls have started in this request: tells a recharge whether a hook ran another one meanwhile */
    private static $runs = 0;

    /** The recharge running did not get its access onto the device (an error, a disabled router, no driver file): saved, not provisioned */
    private static $sendFailed = false;

    /** $sendFailed of the last rechargeUser() call that returned (redeemVoucher reads it to tell a full activation from a partial one) */
    private static $lastSendFailed = false;

    /**
     * redeemVoucher(): the recharge began to write and then failed (an exception, or a refusal after it wrote). The voucher stays used
     * and cannot be redeemed again, so this is not a failed activation: truthy, so a caller that only tests success treats it as
     * done; a caller that can tell the customer compares with it and says part of the activation needs an admin.
     */
    const REDEEM_PARTIAL = 2;

    /** Starts a transaction unless one is already running; true when this call started it (see txEnd) */
    private static function txBegin()
    {
        $db = ORM::get_db();
        if ($db->inTransaction()) {
            return false;
        }
        $db->beginTransaction();
        return true;
    }

    /** Ends what txBegin() started: kept ($ok) or taken back. Nothing when an outer transaction owns it. */
    private static function txEnd($own, $ok)
    {
        $db = ORM::get_db();
        if ($ok) {
            self::$saved = null; // until the commit has answered, or for good when it is the caller's to do
        }
        if ($own && $db->inTransaction()) {
            $ok ? $db->commit() : $db->rollBack();
        }
        if ($ok && $own) {
            self::$saved = true;
        }
    }

    /** Whether the transaction the caller had open ($was) is gone: a deadlock rolls it back whole, what the caller saved included */
    private static function txLost($was)
    {
        if (!$was) {
            return false;
        }
        ORM::get_db()->query('SELECT 1')->fetchAll(); // (the connection learns it from an answer, not from the error)
        return !ORM::get_db()->inTransaction();
    }

    /** Before a recharge is saved: with the caller's transaction gone, it is not saved apart from what the caller has to undo */
    private static function txKept($was)
    {
        if (self::txLost($was)) {
            throw new RuntimeException('The database transaction was ended while the device was set up: the recharge was not saved');
        }
    }

    /** True once the last recharge started to change things: a voucher it was for must then stay used, whatever happened after */
    public static function rechargeWrote()
    {
        return self::$wrote;
    }

    /**
     * Whether the last recharge is on record (its transaction and plan): true, false when nothing of it was kept, null when the
     * database did not say. Unlike rechargeWrote(), a recharge that began and was rolled back is false, though its device may have
     * been given the access.
     */
    public static function rechargeSaved()
    {
        return self::$saved;
    }

    /**
     * @param int   $id_customer String user identifier
     * @param string $router_name router name for this package
     * @param int   $plan_id plan id for this package
     * @param string $gateway payment gateway name
     * @param string $channel channel payment gateway
     * @param array $pgids payment gateway ids
     * @param int|null $router_id the id the router had under $router_name when the caller read it (optional): the active recharge
     *        is then found, and the renewal saved, on that router through a rename made since, never on another router that
     *        took the old name. Without it the id is looked up from the name, as before.
     * @param array|null $charge what the caller takes for it, as Checkout::total() returns it (price, discount, bills, add_cost, tax,
     *        total): recorded on the transaction as it is. 'postpaid' (optional): not paid now when it is the customer's first period.
     *        Without it: what the online payment it is for took (Checkout::chargeOf()), or else the plan price and bills
     * @return boolean
     */
    public static function rechargeUser($id_customer, $router_name, $plan_id, $gateway, $channel, $note = '', $router_id = null, $charge = null)
    {
        // A recharge reads the customer's credential and sends it to the device (add_customer), so it takes the lock a password
        // change holds (passwordLock) before reading the customer and keeps it through the device write: a change that commits
        // meanwhile is not overwritten on the device with the old password, and the recharge does not send one half-changed.
        // The wait is bounded: a password change holds it for the time its devices take, and never waits for a recharge. Not got
        // in time, the device is not written (said as the failure to sync by hand, like any device error), the recharge is saved.
        $was = self::$pwState;
        // a recharge started from a hook of another one must not clear what the outer one already wrote: the outer voucher
        // is released at shutdown by that flag, and an inner refusal would otherwise give back a voucher already saved
        $outerWrote = self::$depth > 0 && self::$wrote;
        $outerSaved = self::$depth > 0 ? self::$saved : false;
        // the globals rechargeUserRun() fills ($c customer, $p plan, $b recharge ...) belong to the outer recharge while a nested one
        // runs (a hook): saved here and put back when the nested one returns, so the outer one never continues with the inner's values
        $outerState = null;
        if (self::$depth > 0) {
            $outerState = [];
            foreach (['c', 'p', 'b', 't', 'd', 'zero', 'trx', 'isChangePlan'] as $g) {
                $outerState[$g] = array_key_exists($g, $GLOBALS) ? [$GLOBALS[$g]] : null;
            }
        }
        self::$depth++;
        self::$runs++;
        self::$wrote = false;
        self::$saved = false;
        self::$pwState = 'none';
        $voucher = trim((string) $gateway) == 'Voucher' && $id_customer == 0;
        if (!$voucher && (int) $id_customer > 0 && !in_array($router_name, ['balance', 'Custom Balance'], true)) {
            self::$pwState = self::passwordLock($id_customer, true, 10) ? 'held' : 'busy';
            if (self::$pwState === 'held') {
                if (!self::$exitLocks) {
                    register_shutdown_function(function () {
                        foreach (array_keys(self::$exitLocks) as $cid) {
                            try {
                                ORM::getDb()->query("SELECT RELEASE_LOCK('phpnuxbill_pw_c_" . (int) $cid . "')");
                            } catch (Throwable $ignored) {
                            }
                        }
                        self::$exitLocks = [];
                    });
                }
                self::$exitLocks[(int) $id_customer] = true;
            }
        }
        // this run's "the device was not sent the access" flag, apart from an outer recharge's (a hook can run this one inside it)
        $outerSendFailed = self::$sendFailed;
        self::$sendFailed = false;
        try {
            if (self::$pwState === 'busy') {
                // the lock was not got in time (a password change for this customer is still running): refused before anything is
                // read or written, so no recharge, transaction or invoice is made and the caller can try again. A balance purchase
                // takes the balance only after a success; a payment-gateway callback leaves the payment unpaid (status 1), so its next
                // status check runs this again without charging again (a paid one, status 2, is never recharged twice)
                try {
                    _log('Recharge of customer #' . (int) $id_customer . ' refused: a password change for this customer is in progress, try again', 'Package');
                } catch (Throwable $ignored) {
                }
                return false;
            }
            return self::rechargeUserRun($id_customer, $router_name, $plan_id, $gateway, $channel, $note, $router_id, $charge);
        } finally {
            self::$lastSendFailed = self::$sendFailed;
            self::$sendFailed = $outerSendFailed;
            self::$depth--;
            if ($outerState !== null) {
                foreach ($outerState as $g => $v) {
                    if ($v === null) {
                        unset($GLOBALS[$g]);
                    } else {
                        $GLOBALS[$g] = $v[0];
                    }
                }
            }
            if ($outerWrote) {
                self::$wrote = true;
            }
            if (self::$depth > 0) {
                self::$saved = $outerSaved; // the outer recharge's own answer
            }
            if (self::$pwState === 'held') {
                self::passwordLock($id_customer, false);
            }
            if (self::$pwState === 'held' || self::$pwState === 'released') {
                unset(self::$exitLocks[(int) $id_customer]);
            }
            self::$pwState = $was;
        }
    }

    /**
     * Redeems a voucher: claimed first, by one update that only an unused voucher passes (so two requests with the same code
     * cannot both use it), and recharged only by the request that got the claim. Returns false when it was claimed by another
     * request or the recharge was refused (the voucher is then unused again). A recharge that ends the request before it wrote
     * anything (a disabled plan or an inactive customer redirects with r2() or _alert()) also gives the voucher back, at the end
     * of the request. A failure once the recharge began to write keeps it used (part of the recharge may have happened, so an
     * admin checks it, told by the log) and returns REDEEM_PARTIAL, never false: the claim cannot be retried.
     * $customerId: the customer's id, or 0 (an int) for a voucher redeemed on its own. Anything else (null or '' from a lookup that
     * found nobody) is refused before the claim, never taken for 0.
     * $username: the customer's username saved on the voucher, null to leave it as it is.
     */
    public static function redeemVoucher($v, $customerId, $username, $code)
    {
        // a missing customer is refused before anything is claimed or written: null == 0 would otherwise make it a voucher-only
        // redemption (the code itself as the account) instead of the customer's recharge
        if (!is_int($customerId) && !(is_string($customerId) && ctype_digit($customerId))) {
            return false;
        }
        if ((int) $customerId > 0 && !ORM::for_table('tbl_customers')->select('id')->find_one((int) $customerId)) {
            return false;
        }
        $db = ORM::get_db();
        $outerTx = $db->inTransaction();
        // One router for the whole redemption: the voucher's. The recharge looks up and saves the customer's plans on the router it is
        // given (the voucher's) while the device is sent to the router the plan is on: a plan moved to another router since the
        // voucher was made would split the two. Refused then, before the voucher is claimed, so it stays unused. (A RADIUS plan has
        // no router of its own.)
        // with the id of the router the plan is on, read in the same statement: handed to the recharge, which refuses (before it
        // writes, so the voucher is given back) a plan moved to another router since this check; a rename keeps the id and passes
        $vp = ORM::for_table('tbl_plans')->select('tbl_plans.routers', 'routers')->select('tbl_plans.is_radius', 'is_radius')
            ->select('tbl_routers.id', '_router_id')->left_outer_join('tbl_routers', ['tbl_routers.name', '=', 'tbl_plans.routers'])
            ->where('tbl_plans.id', (int) $v['id_plan'])->find_one();
        // a RADIUS plan's codes go to 'radius', whatever router name its legacy routers column still holds: only 'radius' (or that
        // legacy name, for codes made before) is its destination. A router plan's codes must name the router the plan is on now
        $radiusOk = $vp && (int) $vp['is_radius'] === 1
            && in_array((string) $v['routers'], ['radius', (string) $vp['routers']], true);
        if ($vp && !$radiusOk && (string) $vp['routers'] !== '' && (string) $vp['routers'] !== (string) $v['routers']) {
            try {
                _log("Voucher #{$v['id']} not redeemed: its plan is now on router " . $vp['routers'] . ', the voucher is for ' . $v['routers'], 'Voucher');
            } catch (Throwable $ignored) {
            }
            return false;
        }
        $claimedAt = date('Y-m-d H:i:s');
        $st = $db->prepare("UPDATE `tbl_voucher` SET `status` = '1', `used_date` = ?" . ($username !== null ? ', `user` = ?' : '') . " WHERE `id` = ? AND `status` = '0'");
        $st->execute(array_merge([$claimedAt], $username !== null ? [$username] : [], [(int) $v['id']]));
        if ($st->rowCount() !== 1) {
            return false;
        }
        $id = (int) $v['id'];
        $finished = false;
        $mark = new stdClass();
        $mark->wrote = false;
        $claimAt = (string) $claimedAt;
        // Gives the voucher back, only while this operation's own claim still holds it (same used date). True when it is unused
        // again; false when that could not be confirmed (an admin must reconcile it).
        $release = function () use (&$finished, $db, $id, $mark, $claimAt) {
            // only a refusal before anything was changed gives the voucher back; once the recharge began to write it stays used
            if ($finished || $mark->wrote) {
                return true;
            }
            try {
                $st = $db->prepare("UPDATE `tbl_voucher` SET `status` = '0', `used_date` = NULL, `user` = '0' WHERE `id` = ? AND `status` = '1' AND `used_date` = ?");
                $st->execute([$id, $claimAt]);
                if ($st->rowCount() === 1) {
                    $finished = true; // only once it is given back: a failed reset is tried again by the next call
                    return true;
                }
                $finished = true; // no longer this claim's to reset
                $why = 'the claim is no longer held by this request';
            } catch (Throwable $e) {
                $finished = true; // not tried again at shutdown after an error, but never silent
                $why = $e->getMessage();
            }
            try {
                _log("Voucher #{$id} could not be given back after a refused recharge, check it: " . $why, 'Voucher');
            } catch (Throwable $ignored) {
            }
            return false;
        };
        register_shutdown_function($release);
        self::$claims[] = $mark;
        try {
            // a RADIUS plan's recharge is under 'radius' whatever router name a legacy code carries: an unexpired one is extended, never doubled
            // the router checked above, by id (none for a RADIUS plan, nor when the name is shared: the recharge refuses that itself)
            $checkedRouter = null;
            if ($vp && (int) $vp['is_radius'] !== 1 && (int) $vp['_router_id'] > 0
                && ORM::for_table('tbl_routers')->where('name', (string) $vp['routers'])->count() === 1) {
                $checkedRouter = (int) $vp['_router_id'];
            }
            $ok = self::rechargeUser($customerId, ($vp && (int) $vp['is_radius'] === 1) ? 'radius' : $v['routers'], $v['id_plan'], 'Voucher', $code, '', $checkedRouter);
        } catch (Throwable $e) {
            // refused before anything was written: given back, so a retry is not turned away by a claim that is kept
            if (!$release() && !$mark->wrote) {
                $finished = true;
                throw new RuntimeException(Lang::T('The voucher could not be restored after an error. Please contact support.'), 0, $e);
            }
            $finished = true; // once it began to write it is kept used (part of the recharge may have happened)
            if (!$mark->wrote || self::txLost($outerTx)) { // (the caller's transaction is gone, and the claim with it)
                throw $e; // given back: nothing was written, the voucher can be used again
            }
            // the claim is spent and cannot be tried again: said as a partial activation (logged for an admin), not as a failure
            self::redeemPartial($id, $e->getMessage());
            return self::REDEEM_PARTIAL;
        } finally {
            array_pop(self::$claims);
        }
        if (!$ok && $mark->wrote) {
            // refused after it began to write: the voucher stays used, so not reported as a failed activation either
            $finished = true;
            self::redeemPartial($id, 'the recharge did not finish');
            return self::REDEEM_PARTIAL;
        }
        if (!$ok) {
            if (!$release()) {
                throw new RuntimeException(Lang::T('The voucher could not be restored after an error. Please contact support.'));
            }
            return false;
        }
        $finished = true;
        if (self::$lastSendFailed) {
            // the recharge and its invoice are saved (the voucher stays used), but the access did not reach the device: a partial
            // activation for an admin to sync, not a full success
            self::redeemPartial($id, 'the access was not sent to the device, sync the customer');
            return self::REDEEM_PARTIAL;
        }
        return true;
    }

    /** A voucher whose recharge failed after it began to write: logged (and sent to Telegram) for an admin to check */
    private static function redeemPartial($id, $why)
    {
        try {
            _log("Voucher #{$id} is used, but its recharge did not finish, check it: " . $why, 'Voucher');
            Message::sendTelegram("Voucher #{$id} is used, but its recharge did not finish. Check the customer's plan.\n" . $why);
        } catch (Throwable $ignored) {
        }
    }

    private static function rechargeUserRun($id_customer, $router_name, $plan_id, $gateway, $channel, $note = '', $caller_router_id = null, $charge = null)
    {
        global $config, $admin, $c, $p, $b, $t, $d, $zero, $trx, $_app_stage, $isChangePlan;
        $date_only = date("Y-m-d");
        $time_only = date("H:i:s");
        $time = date("H:i:s");
        $inv = "";
        $isVoucher = false;
        $c = [];
        if ($trx && $trx['status'] == 2) {
            // if its already paid, return it
            return;
        }

        if ($id_customer == '' or $router_name == '' or $plan_id == '') {
            return false;
        }
        if (trim($gateway) == 'Voucher' && $id_customer == 0) {
            $isVoucher = true;
        }

        // the plan and the id of its router in one statement (one snapshot): read apart, a rename between the two reads would
        // give the plan's old name no router, or a router that took the name afterwards. The device is sent to that router under
        // the name it has when it is called, so a rename made meanwhile is followed (see onRouterNow)
        $p = ORM::for_table('tbl_plans')
            ->select('tbl_plans.*')
            ->select('tbl_routers.id', '_router_id')
            ->left_outer_join('tbl_routers', ['tbl_routers.name', '=', 'tbl_plans.routers'])
            ->where('tbl_plans.id', $plan_id)
            ->find_one();
        $plan_routers = $p ? (string) $p['routers'] : null;
        $plan_router_id = ($p && $p['_router_id'] !== null && $p['_router_id'] !== '') ? (int) $p['_router_id'] : null;
        if ($p) {
            unset($p['_router_id']); // not a column of the plan: the object is saved later (getDevice)
        }
        // a RADIUS plan uses no router: a physical router name left in its routers column (a legacy plan) joins a router id that
        // means nothing for it, and the caller's id (read with the same join) neither. Both are ignored, so the plan is never sent
        // to that router or refused because it moved, and its rows are never moved to that router's name
        $radiusPlan = $p && !empty($p['is_radius']);
        if ($radiusPlan) {
            $plan_router_id = null;
            $caller_router_id = null;
        }

        if (!$isVoucher) {
            // read under the customer lock rechargeUser() took: a customer deleted meanwhile gets nothing provisioned or written
            $c = ORM::for_table('tbl_customers')->where('id', $id_customer)->find_one();
            if (!$c) {
                return false;
            }
            if ($c['status'] != 'Active') {
                _alert(Lang::T('This account status') . ' : ' . Lang::T($c['status']), 'danger', "");
            }
        } else {
            $c = [
                'fullname' => $gateway,
                'email' => '',
                'username' => $channel,
                'password' => $channel,
            ];
        }

        $add_cost = 0;
        $bills = [];
        if (!$charge && !$isVoucher) {
            $charge = Checkout::chargeOf($note, $trx, $id_customer, $plan_id);
        }
        if ($charge) {
            $bills = $charge['bills'];
            $add_cost = $charge['add_cost'];
            $note = self::chargeNote($charge, $p['name_plan'], $note);
        } elseif (isset($zero) && $zero == 1) {
            // Zero cost recharge
            $p['price'] = 0;
        } else {
            // Additional cost
            list($bills, $add_cost) = User::getBills($id_customer);
            if ($add_cost != 0 && $router_name != 'balance') {
                foreach ($bills as $k => $v) {
                    $note .= $k . " : " . Lang::moneyFormat($v) . "\n";
                }
                $note .= $p['name_plan'] . " : " . Lang::moneyFormat($p['price']) . "\n";
            }
        }


        if ($router_name != 'Custom Balance' && !$p['enabled']) { // (a top-up of any amount has no plan)
            if (!isset($admin) || !isset($admin['id']) || empty($admin['id'])) {
                r2(getUrl('home'), 'e', Lang::T('Plan Not found'));
            }
            if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
                r2(getUrl('dashboard'), 'e', Lang::T('You do not have permission to access this page'));
            }
        }

        if ($p['validity_unit'] == 'Period') {
            // if customer has attribute Expired Date use it
            $day_exp = User::getAttribute("Expired Date", $c['id']);
            if (!$day_exp) {
                // if customer no attribute Expired Date use plan expired date
                $day_exp = 20;
                if ($p['prepaid'] == 'no') {
                    $day_exp = $p['expired_date'];
                }
                if (empty($day_exp)) {
                    $day_exp = 20;
                }
            }
        }



        // Marks the recharge as having (possibly) changed something, so a voucher is not given back. Called right before the first
        // operation that can change state: the read-only checks below (the active-recharge lookup) can still fail and leave things as
        // they were, and then the voucher stays unused.
        $markWrote = function () {
            self::$wrote = true;
            if (self::$claims) {
                end(self::$claims)->wrote = true; // only the claim whose recharge this is
            }
        };

        if ($router_name == 'balance') {
            $markWrote();
            return self::rechargeBalance($c, $p, $gateway, $channel, $note, true, $charge); // (with the payment's mark, so it is credited once)
        }

        if ($router_name == 'Custom Balance') {
            if ($isVoucher) {
                return false; // a voucher is never for a custom balance (issuance does not make one): refused before anything is written, so it is given back
            }
            $markWrote();
            return self::rechargeCustomBalance($c, $p, $gateway, $channel, PaymentClaim::mark($note), $charge ? $charge['total'] : null);
        }

        /**
         * 1 Customer only can have 1 PPPOE and 1 Hotspot Plan, 1 prepaid and 1 postpaid
         */

        // the router this recharge is for, by its id: a rename keeps it, so a rename made while this runs can be told from a
        // plan moved to another router (see followRename)
        // (the plan's own router, as read with the plan, is not looked up twice)
        // a payment-gateway fulfilment passes only the router's name: the payment row names its router by id too (routers_id, saved
        // with the plan's router when the order was made), so that id is the caller's, and a plan moved to another router since is
        // refused below instead of being sent to whichever router has the name now
        if (!$radiusPlan && (int) $caller_router_id <= 0 && $trx && !empty($trx['routers_id']) && (int) $trx['routers_id'] > 0 && isset($trx['plan_id']) && (int) $trx['plan_id'] === (int) $plan_id) {
            $caller_router_id = (int) $trx['routers_id'];
        }
        // without an id the router is found by its name: two routers of one name cannot be told apart, so nothing is sent or saved
        // (refused before anything is written)
        if (!$radiusPlan && (int) $caller_router_id <= 0 && (string) $router_name !== '' && (string) $router_name !== 'radius'
            && ORM::for_table('tbl_routers')->where('name', (string) $router_name)->count() > 1) {
            try {
                _log('Recharge of plan #' . (int) $plan_id . ' refused: more than one router is named ' . $router_name, 'Package');
            } catch (Throwable $ignored) {
            }
            return false;
        }
        // the caller's id first (read with its plan before this ran): a rename between that read and this one leaves $router_name
        // naming no router, or another router that took the name, and a lookup by name would then lose the caller's router
        if ($radiusPlan) {
            $router_id = null; // a RADIUS plan has no router of its own (see above)
        } elseif ((int) $caller_router_id > 0) {
            // the plan, read now, names another router than the one the caller read it with: the plan was moved, not the router
            // renamed (a rename keeps the id). Refused before anything is written, so nothing is sent to either router
            if ($plan_router_id !== null && $plan_router_id !== (int) $caller_router_id) {
                return false;
            }
            $router_id = (int) $caller_router_id;
        } else {
            $router_id = ($plan_routers !== null && (string) $router_name === $plan_routers) ? $plan_router_id : self::routerId($router_name);
        }
        $findActive = function ($routers, $legacyRadius = false) use ($p, $isVoucher, $c, $id_customer) {
            $query = ORM::for_table('tbl_user_recharges')
                ->select('tbl_user_recharges.id', 'id')
                ->select('customer_id')
                ->select('username')
                ->select('plan_id')
                ->select('namebp')
                ->select('recharged_on')
                ->select('recharged_time')
                ->select('expiration')
                ->select('time')
                ->select('status')
                ->select('method')
                ->select('tbl_user_recharges.routers', 'routers')
                ->select('tbl_user_recharges.type', 'type')
                ->select('admin_id')
                ->select('prepaid')
                ->where('tbl_user_recharges.Type', $p['type'])
                # PPPOE or Hotspot only can have 1 per customer prepaid or postpaid
                # because 1 customer can have 1 PPPOE and 1 Hotspot Plan in mikrotik
                //->where('prepaid', $p['prepaid'])
                ->left_outer_join('tbl_plans', array('tbl_plans.id', '=', 'tbl_user_recharges.plan_id'));
            if ($legacyRadius) {
                // a recharge of a RADIUS plan saved under a router's name by an older version: only one whose plan is a RADIUS plan
                // (never a Mikrotik recharge that merely has that router's name); saved below under 'radius', so it is normalised
                $query->where_not_equal('tbl_user_recharges.routers', 'radius')->where('tbl_plans.is_radius', 1);
            } else {
                $query->where('tbl_user_recharges.routers', $routers);
            }
            if ($isVoucher) {
                // the voucher's own recharge only (customer 0): a customer whose username is the same code is not renewed by it
                $query->where('username', $c['username'])->where('customer_id', 0);
            } else {
                $query->where('customer_id', $id_customer);
            }
            return $query->find_one();
        };
        // the router by its id when it is known: renamed since the caller read its name, its active recharge was moved to the new
        // name with it, so it is found there and extended (followRename then moves this save to the new name too) rather than a
        // second one; and a router that took the old name afterwards is not mistaken for it
        // both reads in one transaction (one snapshot): a rename between them would find no active recharge and make a second one
        // with a fresh expiry. Without a known router id the name is used as given
        $findActiveNow = function () use ($findActive, $router_name, $router_id, $plan_id, $radiusPlan) {
            $snapDb = ORM::get_db();
            $snapOwn = !$snapDb->inTransaction();
            if ($snapOwn) {
                try {
                    // the snapshot is taken by the first read: both reads see the same state
                    $snapDb->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                    $snapDb->beginTransaction();
                } catch (Throwable $e) {
                    // without one snapshot a rename between the two reads could make a second recharge: stopped before either read
                    if ($snapDb->inTransaction()) {
                        try {
                            $snapDb->rollBack();
                        } catch (Throwable $ignored) {
                        }
                    }
                    throw new Exception(Lang::T('The recharge could not be checked against the router safely, nothing was saved. Try again.'), 0, $e);
                }
            }
            try {
                $renamed = self::renamedTo($router_name, $router_id, $plan_id);
                $found = $findActive($renamed !== null ? $renamed : $router_name);
                if (!$found && $radiusPlan && (string) $router_name === 'radius') {
                    $found = $findActive(null, true); // the canonical 'radius' recharge first, then a legacy one of this customer
                }
                return $found;
            } finally {
                if ($snapOwn && $snapDb->inTransaction()) {
                    $snapDb->commit();
                }
            }
        };
        $b = $findActiveNow();

        $markWrote(); // the hook below may write
        $runsBefore = self::$runs;
        run_hook("recharge_user");
        if (self::$runs !== $runsBefore) {
            // a recharge the hook ran may have renewed (or made) this customer's recharge of this kind: read again, so its new expiry
            // is the one extended here, never the one read before it. The router's name is looked up again by its id in the same
            // snapshot as the recharge: a rename made while the hook ran is followed, not the name read before it
            $b = $findActiveNow();
        }

        if ($p['validity_unit'] == 'Months') {
            // date and time from one clock reading taken now: the hook above may have run past midnight since $time was set
            $now = time();
            $date_exp = date("Y-m-d", strtotime('+' . $p['validity'] . ' month', $now));
            $time = date("H:i:s", $now);
        } else if ($p['validity_unit'] == 'Period') {
            $current_date = new DateTime($date_only);
            $exp_date = clone $current_date;
            $exp_date->modify('first day of next month');
            $exp_date->setDate($exp_date->format('Y'), $exp_date->format('m'), $day_exp);

            $min_days = 7 * $p['validity'];
            $max_days = 35 * $p['validity'];

            $days_until_exp = $exp_date->diff($current_date)->days;

            // If less than min_days away, move to the next period
            while ($days_until_exp < $min_days) {
                $exp_date->modify('+1 month');
                $days_until_exp = $exp_date->diff($current_date)->days;
            }

            // If more than max_days away, move to the previous period
            while ($days_until_exp > $max_days) {
                $exp_date->modify('-1 month');
                $days_until_exp = $exp_date->diff($current_date)->days;
            }

            // Final check to ensure we're not less than min_days or in the past
            if ($days_until_exp < $min_days || $exp_date <= $current_date) {
                $exp_date->modify('+1 month');
            }

            // Adjust for multiple periods
            if ($p['validity'] > 1) {
                $exp_date->modify('+' . ($p['validity'] - 1) . ' months');
            }

            $date_exp = $exp_date->format('Y-m-d');
            $time = "23:59:59";
        } else if ($p['validity_unit'] == 'Days') {
            $datetime = explode(' ', date("Y-m-d H:i:s", strtotime('+' . $p['validity'] . ' day')));
            $date_exp = $datetime[0];
            $time = $datetime[1];
        } else if ($p['validity_unit'] == 'Hrs') {
            $datetime = explode(' ', date("Y-m-d H:i:s", strtotime('+' . $p['validity'] . ' hour')));
            $date_exp = $datetime[0];
            $time = $datetime[1];
        } else if ($p['validity_unit'] == 'Mins') {
            $datetime = explode(' ', date("Y-m-d H:i:s", strtotime('+' . $p['validity'] . ' minute')));
            $date_exp = $datetime[0];
            $time = $datetime[1];
        }

        $outerTx = ORM::get_db()->inTransaction();
        if ($b) {
            $lastExpired = Lang::dateAndTimeFormat($b['expiration'], $b['time']);
            $isChangePlan = false;
            if ($b['namebp'] == $p['name_plan'] && $b['status'] == 'on' && $config['extend_expiry'] == 'yes') {
                // if it same internet plan, expired will extend; an expiry already past (the expiry cron has not
                // turned it off yet) is not extended from: the new period starts now, as worked out above
                $stillRunning = strtotime($b['expiration'] . ' ' . $b['time']) > time();
                switch ($stillRunning ? $p['validity_unit'] : '') {
                    case 'Months':
                        $date_exp = date("Y-m-d", strtotime($b['expiration'] . ' +' . $p['validity'] . ' months'));
                        $time = $b['time'];
                        break;
                    case 'Period':
                        $date_exp = date("Y-m-$day_exp", strtotime($b['expiration'] . ' +' . $p['validity'] . ' months'));
                        $time = date("23:59:00");
                        break;
                    case 'Days':
                        $date_exp = date("Y-m-d", strtotime($b['expiration'] . ' +' . $p['validity'] . ' days'));
                        $time = $b['time'];
                        break;
                    case 'Hrs':
                        $datetime = explode(' ', date("Y-m-d H:i:s", strtotime($b['expiration'] . ' ' . $b['time'] . ' +' . $p['validity'] . ' hours')));
                        $date_exp = $datetime[0];
                        $time = $datetime[1];
                        break;
                    case 'Mins':
                        $datetime = explode(' ', date("Y-m-d H:i:s", strtotime($b['expiration'] . ' ' . $b['time'] . ' +' . $p['validity'] . ' minutes')));
                        $date_exp = $datetime[0];
                        $time = $datetime[1];
                        break;
                }
            } else {
                $isChangePlan = true;
            }

            //if ($b['status'] == 'on') {
            $dvc = Package::getDevice($p);
            $sent = false; // the device took the renewal (dispatchCustomer returned): see the rm_pending_ marker below
            if ($_app_stage != 'Demo') {
                try {
                    if (file_exists($dvc)) {
                        // No router lock here on purpose: it is one lock for every router, and would make all recharges wait
                        // on each other. What holds instead: onRouterNow() gives the device the plan's router by its id, under
                        // the name it has at that moment, so a rename made before then is followed; a rename in the few
                        // milliseconds between that and the device's own lookup makes the lookup miss, and the failure is sent
                        // as the alert below to sync by hand. The rows saved below follow a rename through followRename().
                        // the expiry saved below (an extension counts from the current recharge's, a legacy RADIUS one included):
                        // a RADIUS device is given it rather than a period counted from now
                        self::dispatchCustomer($dvc, $p, $c, $plan_router_id, $id_customer, $date_exp . ' ' . $time);
                        $sent = true;
                    } else {
                        self::$sendFailed = true; // no driver file: nothing was sent
                        new Exception(Lang::T("Devices Not Found"));
                    }
                } catch (Throwable $e) {
                    self::$sendFailed = true;
                    Message::sendTelegram(
                        "System Error. When activate Package. You need to sync manually\n" .
                            "Router: $router_name\n" .
                            "Customer: u$c[username]\n" .
                            "Plan: p$p[name_plan]\n" .
                            $e->getMessage() . "\n" .
                            $e->getTraceAsString()
                    );
                } catch (Exception $e) {
                    self::$sendFailed = true;
                    Message::sendTelegram(
                        "System Error. When activate Package. You need to sync manually\n" .
                            "Router: $router_name\n" .
                            "Customer: u$c[username]\n" .
                            "Plan: p$p[name_plan]\n" .
                            $e->getMessage() . "\n" .
                            $e->getTraceAsString()
                    );
                }
            }
            //}

            // the renewed recharge and the transaction that records it (the note a gateway payment is recognised by) are saved
            // together: a request that stops between them leaves neither, never a renewal with nothing to show it was paid
            self::txKept($outerTx);
            $txOwn = self::txBegin();
            try {
            // if contains 'mikrotik', 'hotspot', 'pppoe', 'radius' then recharge it
            if (Validator::containsKeyword($p['device'])) {
                $b->customer_id = $id_customer;
                $b->username = $c['username'];
                $b->plan_id = $plan_id;
                $b->namebp = $p['name_plan'];
                $b->recharged_on = $date_only;
                $b->recharged_time = $time_only;
                $b->expiration = $date_exp;
                $b->time = $time;
                $b->status = "on";
                $b->method = "$gateway - $channel";
                $b->routers = $router_name;
                $b->type = $p['type'];
                if ($admin) {
                    $b->admin_id = ($admin['id']) ? $admin['id'] : '0';
                } else {
                    $b->admin_id = '0';
                }
                $b->save();
                // renewed in place (saved under the customer lock a delete holds through its removal, so none is running now): an
                // unfinished delete's marker no longer applies, or every Sync would go on skipping the renewed recharge as "being
                // deleted". Cleared whether or not the device took the access now: one that did not (a disabled router, an error) is
                // then sent by Sync customers, as the renewal paid for, instead of being held back by the marker for good
                ORM::for_table('tbl_appconfig')->where('setting', 'rm_pending_' . (int) $b->id())->delete_many();
                self::followRename('tbl_user_recharges', $b->id(), $router_name, $plan_id, $router_id);
            }

            // insert table transactions
            $t = ORM::for_table('tbl_transactions')->create();
            $t->invoice = $inv = "INV-" . Package::_raid();
            $t->username = $c['username'];
            $t->user_id = $id_customer;
            $t->plan_name = $p['name_plan'];
            if ($gateway == 'Voucher' && User::isUserVoucher($channel)) {
                //its already paid
                $t->price = 0;
            } elseif ($charge) {
                $t->price = $charge['total'];
            } else {
                // a free recharge (zero) is recorded as free, whatever amount is saved on the customer
                $t->price = (isset($zero) && $zero == 1 ? 0 : self::priceFor($p, $id_customer)) + $add_cost;
            }
            $t->recharged_on = $date_only;
            $t->recharged_time = $time_only;
            $t->expiration = $date_exp;
            $t->time = $time;
            $t->method = "$gateway - $channel";
            $t->routers = $router_name;
            $t->note = $note;
            $t->type = $p['type'];
            if ($admin) {
                $t->admin_id = ($admin['id']) ? $admin['id'] : '0';
            } else {
                $t->admin_id = '0';
            }
            $t->save();
            self::followRename('tbl_transactions', $t->id(), $router_name, $plan_id, $router_id);

            if ($p['validity_unit'] == 'Period') {
                // insert price to fields for invoice next month
                $fl = ORM::for_table('tbl_customers_fields')->where('field_name', 'Invoice')->where('customer_id', $c['id'])->find_one();
                if (!$fl) {
                    $fl = ORM::for_table('tbl_customers_fields')->create();
                    $fl->customer_id = $c['id'];
                    $fl->field_name = 'Invoice';
                    $fl->field_value = $p['price'];
                    $fl->save();
                } else {
                    $fl->customer_id = $c['id'];
                    $fl->field_value = $p['price'];
                    $fl->save();
                }
            }

            // the bills this purchase paid are counted in the same step: a payment recognised as credited is complete
            if (is_array($bills) && count($bills) > 0) {
                User::billsPaid($bills, $id_customer);
                $bills = [];
            }
            } catch (Throwable $txErr) {
                self::txEnd($txOwn, false);
                throw $txErr;
            }
            self::txEnd($txOwn, true);

            Message::sendTelegram("#u$c[username] $c[fullname] #recharge #$p[type] \n" . $p['name_plan'] .
                "\nRouter: " . $router_name .
                "\nGateway: " . $gateway .
                "\nChannel: " . $channel .
                "\nLast Expired: $lastExpired" .
                "\nNew Expired: " . Lang::dateAndTimeFormat($date_exp, $time) .
                "\nPrice: " . Lang::moneyFormat($charge ? $charge['total'] : $p['price'] + $add_cost) .
                "\nNote:\n" . $note);
        } else {
            // active plan not exists
            $dvc = Package::getDevice($p);
            if ($_app_stage != 'Demo') {
                try {
                    if (file_exists($dvc)) {
                        // No router lock here on purpose: it is one lock for every router, and would make all recharges wait
                        // on each other. What holds instead: onRouterNow() gives the device the plan's router by its id, under
                        // the name it has at that moment, so a rename made before then is followed; a rename in the few
                        // milliseconds between that and the device's own lookup makes the lookup miss, and the failure is sent
                        // as the alert below to sync by hand. The rows saved below follow a rename through followRename().
                        self::dispatchCustomer($dvc, $p, $c, $plan_router_id, $id_customer, $date_exp . ' ' . $time);
                        $sent = true;
                    } else {
                        self::$sendFailed = true; // no driver file: nothing was sent
                        new Exception(Lang::T("Devices Not Found"));
                    }
                } catch (Throwable $e) {
                    self::$sendFailed = true;
                    Message::sendTelegram(
                        "System Error. When activate Package. You need to sync manually\n" .
                            "Router: $router_name\n" .
                            "Customer: u$c[username]\n" .
                            "Plan: p$p[name_plan]\n" .
                            $e->getMessage() . "\n" .
                            $e->getTraceAsString()
                    );
                } catch (Exception $e) {
                    self::$sendFailed = true;
                    Message::sendTelegram(
                        "System Error. When activate Package. You need to sync manually\n" .
                            "Router: $router_name\n" .
                            "Customer: u$c[username]\n" .
                            "Plan: p$p[name_plan]\n" .
                            $e->getMessage() . "\n" .
                            $e->getTraceAsString()
                    );
                }
            }

            // saved together with the transaction below, as for a renewal
            self::txKept($outerTx);
            $txOwn = self::txBegin();
            try {
            // if contains 'mikrotik', 'hotspot', 'pppoe', 'radius' then recharge it
            if (Validator::containsKeyword($p['device'])) {
                $d = ORM::for_table('tbl_user_recharges')->create();
                $d->customer_id = $id_customer;
                $d->username = $c['username'];
                $d->plan_id = $plan_id;
                $d->namebp = $p['name_plan'];
                $d->recharged_on = $date_only;
                $d->recharged_time = $time_only;
                $d->expiration = $date_exp;
                $d->time = $time;
                $d->status = "on";
                $d->method = "$gateway - $channel";
                $d->routers = $router_name;
                $d->type = $p['type'];
                if ($admin) {
                    $d->admin_id = ($admin['id']) ? $admin['id'] : '0';
                } else {
                    $d->admin_id = '0';
                }
                $d->save();
                self::followRename('tbl_user_recharges', $d->id(), $router_name, $plan_id, $router_id);
            }

            // insert table transactions
            $t = ORM::for_table('tbl_transactions')->create();
            $t->invoice = $inv = "INV-" . Package::_raid();
            $t->username = $c['username'];
            $t->user_id = $id_customer;
            $t->plan_name = $p['name_plan'];
            if ($gateway == 'Voucher' && User::isUserVoucher($channel)) {
                $t->price = 0;
                // its already paid
            } elseif ($charge && (empty($charge['postpaid']) || $p['validity_unit'] != 'Period')) {
                $t->price = $charge['total']; // it was charged, so it is recorded (and its bills counted), a first period too
            } else {
                if ($p['validity_unit'] == 'Period') {
                    // Postpaid price always zero for first time. The note goes, but not a payment's mark: it is how a gateway
                    // payment that was credited is recognised
                    $note = PaymentClaim::mark($note);
                    $bills = [];
                    $t->price = 0;
                } else {
                    $t->price = $p['price'] + $add_cost;
                }
            }
            $t->recharged_on = $date_only;
            $t->recharged_time = $time_only;
            $t->expiration = $date_exp;
            $t->time = $time;
            $t->method = "$gateway - $channel";
            $t->note = $note;
            $t->routers = $router_name;
            if ($admin) {
                $t->admin_id = ($admin['id']) ? $admin['id'] : '0';
            } else {
                $t->admin_id = '0';
            }
            $t->type = $p['type'];
            $t->save();
            self::followRename('tbl_transactions', $t->id(), $router_name, $plan_id, $router_id);

            if ($p['validity_unit'] == 'Period' && $p['price'] != 0) {
                // insert price to fields for invoice next month
                $fl = ORM::for_table('tbl_customers_fields')->where('field_name', 'Invoice')->where('customer_id', $c['id'])->find_one();
                if (!$fl) {
                    $fl = ORM::for_table('tbl_customers_fields')->create();
                    $fl->customer_id = $c['id'];
                    $fl->field_name = 'Invoice';
                    // Calculating Price
                    $sd = new DateTime("$date_only");
                    $ed = new DateTime("$date_exp");
                    $td = $ed->diff($sd);
                    $fd = $td->format("%a");
                    $gi = ($p['price'] / (30 * $p['validity'])) * $fd;
                    if ($gi > $p['price']) {
                        $fl->field_value = $p['price'];
                    } else {
                        $fl->field_value = $gi;
                    }
                    $fl->save();
                } else {
                    $fl->customer_id = $c['id'];
                    $fl->field_value = $p['price'];
                    $fl->save();
                }
            }

            // the bills this purchase paid are counted in the same step: a payment recognised as credited is complete
            if (is_array($bills) && count($bills) > 0) {
                User::billsPaid($bills, $id_customer);
                $bills = [];
            }
            } catch (Throwable $txErr) {
                self::txEnd($txOwn, false);
                throw $txErr;
            }
            self::txEnd($txOwn, true);

            Message::sendTelegram("#u$c[username] $c[fullname] #buy #$p[type] \n" . $p['name_plan'] .
                "\nRouter: " . $router_name .
                "\nGateway: " . $gateway .
                "\nChannel: " . $channel .
                "\nExpired: " . Lang::dateAndTimeFormat($date_exp, $time) .
                "\nPrice: " . Lang::moneyFormat($charge ? $charge['total'] : $p['price'] + $add_cost) .
                "\nNote:\n" . $note);
        }

        if (is_array($bills) && count($bills) > 0) {
            User::billsPaid($bills, $id_customer);
        }
        run_hook("recharge_user_finish");
        
        // Process referral rewards if the class exists and it's not a balance recharge
        if (!$isVoucher 
            && class_exists('Referral') 
            && Referral::getSetting('enable_referral', 'no') === 'yes' 
            && $router_name != 'balance'
        ) {
            try {
                // Get the price of the plan for purchase reward calculation
                $price = isset($p['price']) ? $p['price'] : 0;
                
                // Check if purchase meets minimum requirement
                if (Referral::purchaseQualifiesForReward($price)) {
                    // Check if the user was referred
                    $referrer = Referral::getReferrer($id_customer);
                    if ($referrer) {
                        // If require_purchase is yes, create the rewards now
                        if (Referral::getSetting('require_purchase', 'yes') === 'yes') {
                            // Create rewards for both referrer and referred user with purchase amount
                            Referral::createReward($referrer->id, $referrer->referrer_id, $id_customer, $price, 'referrer');
                            Referral::createReward($referrer->id, $referrer->referrer_id, $id_customer, $price, 'referred');
                        }
        
                        // Find and process pending referrer rewards
                        $referrerReward = ORM::for_table('tbl_referral_rewards')
                            ->where('referred_id', $id_customer)
                            ->where('referrer_id', $referrer->referrer_id)
                            ->where('status', 'pending')
                            ->where('reward_type', 'balance')
                            ->where('reward_for', 'referrer')
                            ->find_one();
        
                        if ($referrerReward) {
                            Referral::processReferrerReward($referrerReward->id);
                        }
                        
                        // Find and process pending referred user rewards
                        $referredReward = ORM::for_table('tbl_referral_rewards')
                            ->where('referred_id', $id_customer)
                            ->where('status', 'pending')
                            ->where('reward_type', 'balance')
                            ->where('reward_for', 'referred')
                            ->find_one();
                            
                        if ($referredReward) {
                            Referral::processReferredReward($referredReward->id);
                        }
                    }
                }
            } catch (Exception $e) {
                Message::sendTelegram(
                    "Referral Reward Processing Error\n" .
                    "Customer ID: $id_customer\n" .
                    "Plan: {$p['name_plan']}\n" .
                    $e->getMessage() . "\n" .
                    $e->getTraceAsString()
                );
            }
        }
        
        // one recorded as free (a zero recharge, a first period billed next month) has no bills or tax added to it either
        Message::sendInvoice($c, $t, $charge || (float) $t['price'] == 0);
        if ($trx) {
            $trx->trx_invoice = $inv;
        }
        return $inv;
    }

    /**
     * Credits a balance plan and saves its invoice. The customer's receipt is sent here unless $notify is false: a caller that runs
     * this inside a transaction passes false and calls sendBalanceReceipt() once it has committed, so a rollback sends nothing.
     * $charge: what was paid for it (rechargeUser()): recorded on the invoice, while the credit is always the plan's price.
     */
    public static function rechargeBalance($customer, $plan, $gateway, $channel, $note = '', $notify = true, $charge = null)
    {
        global $admin;
        // insert table transactions
        $t = ORM::for_table('tbl_transactions')->create();
        $t->invoice = $inv = "INV-" . Package::_raid();
        $t->username = $customer['username'];
        $t->user_id = $customer['id'];
        $t->plan_name = $plan['name_plan'];
        $t->price = $charge ? $charge['total'] : $plan['price'];
        $t->recharged_on = date("Y-m-d");
        $t->recharged_time = date("H:i:s");
        $t->expiration = date("Y-m-d");
        $t->time = date("H:i:s");
        $t->method = "$gateway - $channel";
        $t->routers = 'balance';
        $t->type = "Balance";
        $t->note = $note;
        if ($admin) {
            $t->admin_id = ($admin['id']) ? $admin['id'] : '0';
        } else {
            $t->admin_id = '0';
        }
        // the invoice and the credit are saved together (a gateway payment runs this with no transaction around it): a request
        // that stops between them leaves neither, never an invoice, which is what a payment is recognised as credited by, with no credit
        $txOwn = self::txBegin();
        try {
            $t->save();

            // a credit that was not saved stops here (thrown), and the invoice saved for it is taken back (rolled back, or deleted when a
            // caller's own transaction is running): the payment stays unpaid, and its next status check credits it once, with an invoice of its own.
            // The balance before is the one the credit itself was added to (Balance::plus), not the one read with the customer earlier
            if (Balance::plus($customer['id'], $plan['price'], $balance_before) === false) {
                if (!$txOwn) {
                    try {
                        $t->delete();
                    } catch (Throwable $ignored) {
                    }
                }
                throw new Exception(Lang::T('The balance could not be credited.'));
            }
        } catch (Throwable $txErr) {
            self::txEnd($txOwn, false);
            throw $txErr;
        }
        self::txEnd($txOwn, true);
        if ($balance_before === null) {
            $balance_before = $customer['balance']; // not read back (see Balance::plus): the balance read with the customer
        }
        if ($notify) {
            self::sendBalanceReceipt($customer, $plan, $inv, $gateway, $channel, $balance_before);
        }
        return $t->id();
    }

    /** The customer's receipt for a balance credit ($balanceBefore: the balance before it), by the channel set in Settings */
    public static function sendBalanceReceipt($customer, $plan, $inv, $gateway, $channel, $balanceBefore)
    {
        global $config;
        $balance = $balanceBefore + $plan['price'];
        $textInvoice = Lang::getNotifText('invoice_balance');
        $textInvoice = str_replace('[[company_name]]', $config['CompanyName'], $textInvoice);
        $textInvoice = str_replace('[[address]]', $config['address'], $textInvoice);
        $textInvoice = str_replace('[[phone]]', $config['phone'], $textInvoice);
        $textInvoice = str_replace('[[invoice]]', $inv, $textInvoice);
        $textInvoice = str_replace('[[date]]', Lang::dateTimeFormat(date("Y-m-d H:i:s")), $textInvoice);
        $textInvoice = str_replace('[[trx_date]]', Lang::dateTimeFormat(date("Y-m-d H:i:s")), $textInvoice);
        $textInvoice = str_replace('[[payment_gateway]]', $gateway, $textInvoice);
        $textInvoice = str_replace('[[payment_channel]]', $channel, $textInvoice);
        $textInvoice = str_replace('[[type]]', 'Balance', $textInvoice);
        $textInvoice = str_replace('[[plan_name]]', $plan['name_plan'], $textInvoice);
        $textInvoice = str_replace('[[plan_price]]', Lang::moneyFormat($plan['price']), $textInvoice);
        $textInvoice = str_replace('[[name]]', $customer['fullname'], $textInvoice);
        $textInvoice = str_replace('[[user_name]]', $customer['username'], $textInvoice);
        $textInvoice = str_replace('[[user_password]]', $customer['password'], $textInvoice);
        $textInvoice = str_replace('[[footer]]', $config['note'], $textInvoice);
        $textInvoice = str_replace('[[balance_before]]', Lang::moneyFormat($balanceBefore), $textInvoice);
        $textInvoice = str_replace('[[balance]]', Lang::moneyFormat($balance), $textInvoice);

        if ($config['user_notification_payment'] == 'sms') {
            Message::sendSMS($customer['phonenumber'], $textInvoice);
        } else if ($config['user_notification_payment'] == 'wa') {
            Message::sendWhatsapp($customer['phonenumber'], $textInvoice);
        } else if ($config['user_notification_payment'] == 'email') {
            Message::sendEmail($customer['email'], '[' . $config['CompanyName'] . '] ' . Lang::T("Invoice") . ' ' . $inv, $textInvoice);
        }
    }

    /** @param float|null $paid the price of the order that was paid; null when the gateway did not say which: the customer's only open one */
    public static function rechargeCustomBalance($customer, $plan, $gateway, $channel, $note = '', $paid = null)
    {
        global $admin;
        if ($paid !== null) {
            $plan = ['price' => $paid];
        } else {
            $open = ORM::for_table('tbl_payment_gateway')
                ->where('username', $customer['username'])
                ->where('routers', 'Custom Balance')
                ->where('status', '1')
                ->find_many();
            if (count($open) !== 1) {
                return false; // none, or it is not known which of them was paid
            }
            $plan = $open[0];
        }
        // insert table transactions
        $t = ORM::for_table('tbl_transactions')->create();
        $t->invoice = $inv = "INV-" . Package::_raid();
        $t->username = $customer['username'];
        $t->user_id = $customer['id'];
        $t->plan_name = 'Custom Balance';
        $t->price = $plan['price'];
        $t->recharged_on = date("Y-m-d");
        $t->recharged_time = date("H:i:s");
        $t->expiration = date("Y-m-d");
        $t->time = date("H:i:s");
        $t->method = "$gateway - $channel";
        $t->routers = 'balance';
        $t->type = "Balance";
        $t->note = $note;
        if ($admin) {
            $t->admin_id = ($admin['id']) ? $admin['id'] : '0';
        } else {
            $t->admin_id = '0';
        }
        // saved together, as in rechargeBalance(): the payment's mark in the note is never there without the credit
        $txOwn = self::txBegin();
        try {
            $t->save();

            // a credit that was not saved stops here (thrown), and the invoice saved for it is taken back: the payment stays
            // unpaid, and its next status check credits it once, with an invoice of its own.
            // The balance before is the one the credit itself was added to (Balance::plus)
            if (Balance::plus($customer['id'], $plan['price'], $balance_before) === false) {
                if (!$txOwn) {
                    try {
                        $t->delete();
                    } catch (Throwable $ignored) {
                    }
                }
                throw new Exception(Lang::T('The balance could not be credited.'));
            }
        } catch (Throwable $txErr) {
            self::txEnd($txOwn, false);
            throw $txErr;
        }
        self::txEnd($txOwn, true);
        if ($balance_before === null) {
            $balance_before = $customer['balance']; // not read back (see Balance::plus): the balance read with the customer
        }
        // the payment row has no plan name: the receipt names it as the invoice does
        self::sendBalanceReceipt($customer, ['name_plan' => 'Custom Balance', 'price' => $plan['price']], $inv, $gateway, $channel, $balance_before);
        return $t->id();
    }

    public static function _raid()
    {
        return ORM::for_table('tbl_transactions')->max('id') + 1;
    }

    /**
     * @param in   tbl_transactions
     * @param string $router_name router name for this package
     * @param int   $plan_id plan id for this package
     * @param string $gateway payment gateway name
     * @param string $channel channel payment gateway
     * @return boolean
     */
    public static function createInvoice($in)
    {
        global $config, $ui, $db_pass, $UPLOAD_PATH, $root_path;
        $in = self::asPaid($in);
        $date = Lang::dateAndTimeFormat($in['recharged_on'], $in['recharged_time']);
        // who made the sale: the staff member it was recorded for, or the customer (paid online, a voucher)
        $seller = $in['admin_id'] > 0 ? Admin::_info($in['admin_id']) : null;
        $seller = $seller ? $seller['fullname'] : ($in['admin_id'] > 0 ? '-' : Lang::T('Customer'));
        $cust = ORM::for_table('tbl_customers')->where('username', $in['username'])->findOne();

        $note = '';
        //print
        $invoice = Lang::pad($config['CompanyName'], ' ', 2) . "\n";
        $invoice .= Lang::pad($config['address'], ' ', 2) . "\n";
        $invoice .= Lang::pad($config['phone'], ' ', 2) . "\n";
        $invoice .= Lang::pad("", '=') . "\n";
        $invoice .= Lang::pads("Invoice", $in['invoice'], ' ') . "\n";
        $invoice .= Lang::pads(Lang::T('Date'), $date, ' ') . "\n";
        $invoice .= Lang::pads(Lang::T('Sales'), $seller, ' ') . "\n";
        $invoice .= Lang::pad("", '=') . "\n";
        $invoice .= Lang::pads(Lang::T('Type'), $in['type'], ' ') . "\n";
        $invoice .= Lang::pads(Lang::T('Plan Name'), $in['plan_name'], ' ') . "\n";
        if (!empty($in['note'])) {
            $in['note'] = str_replace("\r", "", $in['note']);
            $tmp = explode("\n", $in['note']);
            foreach ($tmp as $t) {
                if (strpos($t, " : ") === false) {
                    if (!empty($t)) {
                        $note .= "$t\n";
                    }
                } else {
                    $tmp2 = explode(" : ", $t);
                    $invoice .= Lang::pads($tmp2[0], $tmp2[1], ' ') . "\n";
                }
            }
        }
        $invoice .= Lang::pads(Lang::T('Total'), Lang::moneyFormat($in['price']), ' ') . "\n";
        $method = explode("-", $in['method']);
        $invoice .= Lang::pads($method[0], $method[1], ' ') . "\n";
        if (!empty($note)) {
            $invoice .= Lang::pad("", '=') . "\n";
            $invoice .= Lang::pad($note, ' ', 2) . "\n";
        }
        $invoice .= Lang::pad("", '=') . "\n";
        if ($cust) {
            $invoice .= Lang::pads(Lang::T('Full Name'), $cust['fullname'], ' ') . "\n";
        }
        $invoice .= Lang::pads(Lang::T('Username'), $in['username'], ' ') . "\n";
        $invoice .= Lang::pads(Lang::T('Password'), '**********', ' ') . "\n";
        if ($in['type'] != 'Balance') {
            $invoice .= Lang::pads(Lang::T('Created On'), Lang::dateAndTimeFormat($in['recharged_on'], $in['recharged_time']), ' ') . "\n";
            $invoice .= Lang::pads(Lang::T('Expires On'), Lang::dateAndTimeFormat($in['expiration'], $in['time']), ' ') . "\n";
        }
        $invoice .= Lang::pad("", '=') . "\n";
        $invoice .= Lang::pad($config['note'], ' ', 2) . "\n";
        $ui->assign('invoice', $invoice);
        $config['printer_cols'] = 30;
        //whatsapp
        $invoice = Lang::pad($config['CompanyName'], ' ', 2) . "\n";
        $invoice .= Lang::pad($config['address'], ' ', 2) . "\n";
        $invoice .= Lang::pad($config['phone'], ' ', 2) . "\n";
        $invoice .= Lang::pad("", '=') . "\n";
        $invoice .= Lang::pads("Invoice", $in['invoice'], ' ') . "\n";
        $invoice .= Lang::pads(Lang::T('Date'), $date, ' ') . "\n";
        $invoice .= Lang::pads(Lang::T('Sales'), $seller, ' ') . "\n";
        $invoice .= Lang::pad("", '=') . "\n";
        $invoice .= Lang::pads(Lang::T('Type'), $in['type'], ' ') . "\n";
        $invoice .= Lang::pads(Lang::T('Plan Name'), $in['plan_name'], ' ') . "\n";
        if (!empty($in['note'])) {
            $invoice .= Lang::pad("", '=') . "\n";
            foreach ($tmp as $t) {
                if (strpos($t, " : ") === false) {
                    if (!empty($t)) {
                        $invoice .= Lang::pad($t, ' ', 2) . "\n";
                    }
                } else {
                    $tmp2 = explode(" : ", $t);
                    $invoice .= Lang::pads($tmp2[0], $tmp2[1], ' ') . "\n";
                }
            }
        }
        $invoice .= Lang::pads(Lang::T('Total'), Lang::moneyFormat($in['price']), ' ') . "\n";
        $invoice .= Lang::pads($method[0], $method[1], ' ') . "\n";
        if (!empty($note)) {
            $invoice .= Lang::pad("", '=') . "\n";
            $invoice .= Lang::pad($note, ' ', 2) . "\n";
        }
        $invoice .= Lang::pad("", '=') . "\n";
        if ($cust) {
            $invoice .= Lang::pads(Lang::T('Full Name'), $cust['fullname'], ' ') . "\n";
        }
        $invoice .= Lang::pads(Lang::T('Username'), $in['username'], ' ') . "\n";
        $invoice .= Lang::pads(Lang::T('Password'), '**********', ' ') . "\n";
        if ($in['type'] != 'Balance') {
            $invoice .= Lang::pads(Lang::T('Created On'), Lang::dateAndTimeFormat($in['recharged_on'], $in['recharged_time']), ' ') . "\n";
            $invoice .= Lang::pads(Lang::T('Expires On'), Lang::dateAndTimeFormat($in['expiration'], $in['time']), ' ') . "\n";
        }
        $invoice .= Lang::pad("", '=') . "\n";
        $invoice .= Lang::pad($config['note'], ' ', 2) . "\n";
        $ui->assign('whatsapp', urlencode("```$invoice```"));
        $ui->assign('in', $in);
        $ui->assign('seller', $seller);
        $ui->assign('invoice_cust', $cust ?: null);
        $ui->assign('public_url', getUrl('voucher/invoice/' . $in['id'] . '/' . md5($in['id'] . $db_pass)));
        $logoFile = $UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo.png';
        $size = is_file($logoFile) ? @getimagesize($logoFile) : false;
        if ($size && $size[0] > 0) {
            $ui->assign('logo', str_replace($root_path, '', $UPLOAD_PATH) . DIRECTORY_SEPARATOR . 'logo.png');
            $ui->assign('wlogo', $size[0]);
            $ui->assign('hlogo', $size[1]);
        }
    }

    /**
     * The transaction with the amount that was paid for it. Versions before 2026.12.27 saved it without the tax (and a first period
     * as 0), while the payment made for it has the whole amount: that one is shown. Not saved. A sale with no payment row (cash,
     * the customer's own balance) is left as recorded: what was paid is not known.
     */
    public static function asPaid($in)
    {
        if (!$in || (string) $in['invoice'] === '') {
            return $in;
        }
        $pay = ORM::for_table('tbl_payment_gateway')->where('trx_invoice', $in['invoice'])->where('username', $in['username'])->where('status', 2)->order_by_desc('id')->find_one();
        $diff = $pay ? round((float) $pay['price'] - (float) $in['price'], 2) : 0;
        if ($diff != 0) {
            if (strpos((string) $in['note'], ' : ') !== false) { // the listed amounts still add up to the total
                $in['note'] = rtrim($in['note']) . "\n" . Lang::T($diff > 0 ? 'Other charges' : 'Discount') . ' : ' . ($diff < 0 ? '-' : '') . Lang::moneyFormat(abs($diff)) . "\n";
            }
            $in['price'] = $pay['price'];
        }
        return $in;
    }

    /**
     * What a customer pays for this plan, before extra bills and tax: for a monthly period plan the amount saved on the customer
     * ("Invoice": their next bill) when there is one, otherwise the plan's price
     */
    public static function priceFor($plan, $id_customer)
    {
        if ($plan['validity_unit'] == 'Period') {
            $saved = User::getAttribute('Invoice', $id_customer);
            if (!empty($saved) && $saved != 0) {
                return $saved;
            }
        }
        return $plan['price'];
    }

    /** $note with the amounts a charge is made of ("name : amount" lines, listed on the invoice) when it is more than the plan's price */
    private static function chargeNote($charge, $planName, $note = '')
    {
        if ($charge['add_cost'] == 0 && $charge['discount'] <= 0 && $charge['tax'] <= 0) {
            return $note;
        }
        if ($note !== '' && substr($note, -1) !== "\n") {
            $note .= "\n";
        }
        // pairs, not keys: a bill may have the plan's name (or "Tax"), and is still a line of its own
        $lines = [[$planName, $charge['price']], [Lang::T('Discount'), -$charge['discount']], [Lang::T('Tax'), $charge['tax']]];
        foreach ($charge['bills'] as $k => $v) {
            $lines[] = [$k, $v];
        }
        $lines = array_values(array_filter($lines, fn($l) => $l[1] != 0));
        $text = fn($k, $v) => $k . " : " . ($v < 0 ? '-' : '') . Lang::moneyFormat(abs((float) $v)) . "\n";
        $all = implode('', array_map(fn($l) => $text(...$l), $lines));
        $max = 256; // the column's length
        if (mb_strlen($note . $all) <= $max) {
            return $note . $all;
        }
        // too long: what does not fit is one line, with room kept for it, so the lines still add up to the total
        $room = $max - mb_strlen($text(Lang::T('Other charges'), -array_sum(array_map(fn($l) => abs((float) $l[1]), $lines))));
        $rest = 0;
        $listed = $note;
        foreach ($lines as [$k, $v]) {
            if (mb_strlen($listed . $text($k, $v)) <= $room) {
                $listed .= $text($k, $v);
            } else {
                $rest += (float) $v;
            }
        }
        // no room for any (a long note): the note stays whole and the invoice shows the total only
        return $listed === $note ? $note : $listed . (round($rest, 2) != 0 ? $text(Lang::T('Other charges'), $rest) : '');
    }

    /** Where a plan, or a recharge of it ($tur), is: its router, or 'radius' for a RADIUS plan, whatever router name an old row still has */
    public static function placeOf($plan, $tur = null)
    {
        return $plan && !empty($plan['is_radius']) ? 'radius' : (string) ($tur ? $tur['routers'] : $plan['routers']);
    }

    public static function tax($price, $tax_rate = 1)
    {
        // Convert tax rate to decimal
        $tax_rate_decimal = $tax_rate / 100;
        $tax = $price * $tax_rate_decimal;
        return $tax;
    }

    /**
     * A plan on a Mikrotik router that is disabled (Network > Routers): PHPNuxBill does not use that router until it is enabled
     * again, so no command is sent to it. The recharge is still saved; Sync customers on the router sends it later.
     */
    public static function routerOff($plan)
    {
        $name = (string) ($plan['routers'] ?? '');
        if ($name === '' || stripos((string) ($plan['device'] ?? ''), 'Mikrotik') !== 0) {
            return false;
        }
        $r = ORM::for_table('tbl_routers')->select('enabled')->where('name', $name)->find_one();
        return $r && (int) $r['enabled'] !== 1;
    }

    /** The id of the router with this name, or null (no such router: "radius", a balance, or a name no longer in use) */
    public static function routerId($router_name)
    {
        $name = (string) $router_name;
        if ($name === '' || in_array($name, ['radius', 'balance', 'Custom Balance'], true)) {
            return null;
        }
        try {
            $r = ORM::for_table('tbl_routers')->select('id')->where('name', $name)->find_one();
            return $r ? (int) $r['id'] : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * The name a router has now when it no longer has $router_name (renamed since the caller read it), else null. Followed only
     * by the router's id, when it was known by that name here. Without one nothing is followed: a name no router has could be
     * a router renamed or one deleted after its plan was moved to another router (a payment or voucher made for it before),
     * and the plan cannot tell the two apart, so the request keeps the name it was made for rather than go to another router.
     */
    private static function renamedTo($router_name, $router_id, $plan_id)
    {
        $name = (string) $router_name;
        if (!$router_id || $name === '' || in_array($name, ['radius', 'balance', 'Custom Balance'], true)) {
            return null;
        }
        try {
            $r = ORM::for_table('tbl_routers')->select('name')->find_one($router_id);
            $now = $r ? (string) $r['name'] : '';
        } catch (Throwable $e) {
            return null;
        }
        return ($now !== '' && $now !== $name) ? $now : null;
    }

    /**
     * The plan as the device is to be given it: when the plan's router (by its id) has been renamed since the plan was read, a
     * copy naming the router as it is called now (the plan itself is not changed or saved); otherwise the plan as it is
     */
    private static function onRouterNow($plan, $router_id)
    {
        if (!$router_id || !is_object($plan)) {
            return $plan;
        }
        // The device finds the router by NAME. A router known by its id that cannot be read now (deleted, or the lookup
        // failed) is not answered with the plan's old name: a router created since under that name would take the customer.
        // Thrown instead: the caller sends it as the failure to sync by hand.
        try {
            $r = ORM::for_table('tbl_routers')->select('name')->find_one($router_id);
        } catch (Throwable $e) {
            throw new Exception(Lang::T('Router not found') . ': ' . $plan['routers']);
        }
        if (!$r) {
            throw new Exception(Lang::T('Router not found') . ': ' . $plan['routers']);
        }
        if ((string) $r['name'] === (string) $plan['routers']) {
            return $plan;
        }
        $copy = clone $plan;
        $copy->routers = (string) $r['name'];
        return $copy;
    }

    /**
     * The plan as a Mikrotik device must be given it to reach a recharge's account: the account is on the router the recharge was
     * made for, so a plan moved to another router since is given (as a copy, never saved) the recharge's router, as sendPassword
     * does. Any other plan is returned as it is.
     */
    public static function onRechargeRouter($plan, $tur)
    {
        if (is_object($plan) && stripos((string) $plan['device'], 'Mikrotik') === 0 && (string) $tur['routers'] !== ''
            && (string) $tur['routers'] !== (string) $plan['routers'] && !in_array((string) $tur['routers'], ['radius', 'balance', 'Custom Balance'], true)) {
            $plan = clone $plan;
            $plan->routers = (string) $tur['routers'];
        }
        return $plan;
    }

    /**
     * Sends a recharge's customer to its plan's device (add_customer), the router named as it is now (onRouterNow), under the
     * customer credential lock rechargeUser() holds. MikrotikVpn::add_customer takes its own GET_LOCKs: on a database that
     * releases the lock it holds when it takes another (MikrotikVpn::nestedLocks() false) that would silently free this one, so
     * there the credential lock is released before a VPN device is called (the one case a password change that commits during
     * the device write is not excluded; the VPN device's own locks hold instead).
     */
    private static function dispatchCustomer($dvc, $plan, $customer, $router_id, $customer_id, $expiry = null)
    {
        // the recharge's expiry ("Y-m-d H:i:s"), read by a RADIUS device's add_customer() (dispatchExpiry()) for this call only
        $prevExpiry = self::$dispatchExpiry;
        self::$dispatchExpiry = $expiry !== null ? ['plan' => (int) $plan['id'], 'at' => (string) $expiry] : null;
        try {
            self::dispatchCustomerRun($dvc, $plan, $customer, $router_id, $customer_id);
        } finally {
            self::$dispatchExpiry = $prevExpiry;
        }
    }

    /** The expiry the recharge being sent saves, while its device's add_customer() runs; null when none was given (count from now) */
    private static $dispatchExpiry = null;

    /** Runs $send, a device's add_customer() for plan $planId made outside a recharge, with the expiry ("Y-m-d H:i:s") its recharge has */
    public static function withExpiry($planId, $at, callable $send)
    {
        $prev = self::$dispatchExpiry;
        self::$dispatchExpiry = ['plan' => (int) $planId, 'at' => (string) $at];
        try {
            return $send();
        } finally {
            self::$dispatchExpiry = $prev;
        }
    }

    /** For a RADIUS device's add_customer(): the expiry of the recharge that is sending plan $planId, or null */
    public static function dispatchExpiry($planId)
    {
        $e = self::$dispatchExpiry;
        return ($e && (int) $e['plan'] === (int) $planId && strtotime($e['at']) !== false) ? $e['at'] : null;
    }

    private static function dispatchCustomerRun($dvc, $plan, $customer, $router_id, $customer_id)
    {
        $dp = self::onRouterNow($plan, $router_id);
        // the device finds the router by name: it must still be the router read by id (a name reused meanwhile is refused)
        if ($router_id && stripos((string) ($dp['device'] ?? ''), 'Mikrotik') === 0 && self::routerId($dp['routers']) !== (int) $router_id) {
            throw new Exception(Lang::T('Router not found') . ': ' . $dp['routers']);
        }
        if (self::routerOff($dp)) {
            throw new Exception(Lang::T('The router is disabled: nothing was sent to it. Use Sync customers once it is enabled again.'));
        }
        if (self::$pwState === 'busy') {
            throw new Exception(Lang::T('A password change for this customer is in progress: nothing was sent to the device. Use Sync customers to send it.'));
        }
        require_once $dvc;
        if (self::$pwState === 'held' && $plan['device'] === 'MikrotikVpn' && !MikrotikVpn::nestedLocks()) {
            self::passwordLock($customer_id, false);
            self::$pwState = 'released';
        }
        self::activated((new $plan['device'])->add_customer($customer, $dp));
    }

    /** Throws when a device's add_customer() or sync_customer() reports a failure (false) or a step left over (a non-empty string) instead of throwing: not sent in full */
    public static function activated($res)
    {
        if ($res === false || (is_string($res) && $res !== '')) {
            throw new Exception(Lang::T('The device did not finish the activation') . ($res !== false ? ': ' . $res : ''));
        }
    }

    /**
     * A router renamed while this recharge was being saved: the rename moves every row saved before it to the new name, but a
     * row written after it with the name read earlier would keep the old one. Checked once the row is saved, so one or the
     * other catches it: a row on the old name follows its plan to the router the plan names now, as long as that router is the one
     * (by id) the caller read, even when another router has taken the old name since. $id is one row's id or a list of them (a voucher batch).
     * $router_id is the id the router had under $router_name when the caller read it: the row follows only that router
     * (renamed), never a plan moved to another router while the old one was deleted. Without it nothing is moved (the two
     * cannot be told apart, see renamedTo), so the row keeps the router it was made for.
     */
    public static function followRename($table, $id, $router_name, $plan_id, $router_id = null)
    {
        $ids = array_values(array_filter(array_map('intval', (array) $id)));
        if (!$ids || !$router_id || !in_array($table, ['tbl_user_recharges', 'tbl_transactions', 'tbl_voucher', 'tbl_payment_gateway'], true)
            || in_array($router_name, ['radius', 'balance', 'Custom Balance'], true)) {
            return;
        }
        // inside a caller's transaction: if a failure below ended that whole transaction (a deadlock rolls it back), it escapes, so the
        // caller does not go on to save its own rows outside the transaction; a failure of this one statement is still best effort
        $txDb = ORM::get_db();
        $inTx = $txDb->inTransaction();
        $txLost = function () use ($txDb, $inTx) {
            return $inTx && !$txDb->inTransaction();
        };
        // a RADIUS plan uses no router: an id joined from a physical router name left in its routers column (a legacy plan) is not
        // its router, and its rows are never moved to that router's name
        try {
            $rp = ORM::for_table('tbl_plans')->select('is_radius')->find_one((int) $plan_id);
            if ($rp && !empty($rp['is_radius'])) {
                return;
            }
        } catch (Throwable $e) {
            if ($txLost()) {
                throw $e;
            }
            // not known whether the plan is RADIUS: the row is left under the name it was saved with, never moved on a guess, and a
            // repair is queued for the cron (repairRenames), which reads the plan again and moves nothing for a RADIUS one
            try {
                $row = ORM::for_table('tbl_appconfig')->create();
                $row->setting = 'router_rename_repair_' . bin2hex(random_bytes(8));
                $row->value = json_encode(['table' => $table, 'ids' => $ids, 'name' => (string) $router_name, 'router' => (int) $router_id, 'plan' => (int) $plan_id]);
                $row->save();
            } catch (Throwable $ignored) {
            }
            return;
        }
        // a payment row also names its router by id (routers_id): only one made for this router is moved, as repairRenames() does,
        // so a row another request saved meanwhile for another router that had this name is never moved to this router's name
        $pg = $table === 'tbl_payment_gateway';
        $sql = "UPDATE `$table` t JOIN `tbl_routers` r2 ON r2.id = ? SET t.routers = r2.name
                WHERE t.id IN (" . implode(',', $ids) . ") AND t.routers = ? AND r2.name <> t.routers" . ($pg ? ' AND t.routers_id = ?' : '');
        $args = array_merge([(int) $router_id, $router_name], $pg ? [(int) $router_id] : []);
        try {
            // the row follows the router it was made for, by its id, to the name that router has now: not to wherever the plan
            // points today (the plan may have moved to another router since)
            ORM::raw_execute($sql, $args);
        } catch (Throwable $e) {
            if ($txLost()) {
                throw $e;
            }
            // the recharge itself is saved. A failed move is tried once more (a lock wait or a dropped connection is usually brief),
            // so a rename that committed meanwhile does not leave the row on the old name; still failing, it keeps the saved row
            try {
                usleep(200000);
                ORM::raw_execute($sql, $args);
            } catch (Throwable $e2) {
                if ($txLost()) {
                    throw $e2;
                }
                try {
                    _log('Router rename not followed by ' . $table . ' ' . implode(',', $ids) . ': ' . $e2->getMessage(), 'Package');
                } catch (Throwable $ignored) {
                    // diagnostic only: the repair record below is still kept
                }
                // kept for the cron (repairRenames), which tries again until the rows are on the router's current name
                // one row per repair (inserted, never read and written back), so two requests adding one at once cannot lose either
                try {
                    $row = ORM::for_table('tbl_appconfig')->create();
                    $row->setting = 'router_rename_repair_' . bin2hex(random_bytes(8));
                    $row->value = json_encode(['table' => $table, 'ids' => $ids, 'name' => (string) $router_name, 'router' => (int) $router_id, 'plan' => (int) $plan_id]);
                    $row->save();
                } catch (Throwable $e3) {
                    // the log line above is all that is left of it
                }
            }
        }
    }

    /**
     * Cron: rows that followRename() could not move to their router's new name (both tries failed) are moved now. An entry is
     * dropped once its update has run (it moves nothing when the rows are already right), and kept when it fails again.
     */
    public static function repairRenames()
    {
        // each repair is a row of its own (router_rename_repair_<random>; the single list row of earlier versions too): a row is
        // removed by its id once all it holds has run, so a repair added while this runs is never lost
        $rows = ORM::for_table('tbl_appconfig')->where_raw("setting = 'router_rename_repair' OR setting LIKE 'router\\_rename\\_repair\\_%'")->find_many();
        $done = 0;
        foreach ($rows as $row) {
            $value = json_decode((string) $row['value'], true);
            $list = is_array($value) && isset($value['table']) ? [$value] : (is_array($value) ? $value : []);
            $left = [];
            foreach ($list as $e) {
                $ids = array_values(array_filter(array_map('intval', (array) ($e['ids'] ?? []))));
                if (!$ids || !in_array($e['table'] ?? '', ['tbl_user_recharges', 'tbl_transactions', 'tbl_voucher', 'tbl_payment_gateway'], true) || empty($e['router'])) {
                    continue; // not an entry this can act on
                }
                try {
                    // a RADIUS plan uses no router (as followRename()): its rows are never moved to the name of a router a legacy
                    // routers column happened to name. The entry's plan, read now (a lookup that fails keeps the entry for the next run);
                    // an entry saved before the plan was recorded is checked per row in the update below, by the row's own plan column
                    if (!empty($e['plan'])) {
                        $rp = ORM::for_table('tbl_plans')->select('is_radius')->find_one((int) $e['plan']);
                        if ($rp && !empty($rp['is_radius'])) {
                            continue; // nothing to move: the entry is dropped
                        }
                    }
                    $planCol = ['tbl_user_recharges' => 'plan_id', 'tbl_payment_gateway' => 'plan_id', 'tbl_voucher' => 'id_plan'][$e['table']] ?? null;
                    $notRadius = $planCol ? " AND NOT EXISTS (SELECT 1 FROM `tbl_plans` rp WHERE rp.id = t.`$planCol` AND rp.is_radius = 1)" : '';
                    // a payment row also names its router by id: only one made for the queued router is moved
                    $pg = $e['table'] === 'tbl_payment_gateway';
                    ORM::raw_execute("UPDATE `{$e['table']}` t JOIN `tbl_routers` r2 ON r2.id = ? SET t.routers = r2.name
                        WHERE t.id IN (" . implode(',', $ids) . ") AND t.routers = ? AND r2.name <> t.routers" . ($pg ? ' AND t.routers_id = ?' : '') . $notRadius,
                        array_merge([(int) $e['router'], (string) $e['name']], $pg ? [(int) $e['router']] : []));
                    $done++;
                } catch (Throwable $x) {
                    $left[] = $e;
                }
            }
            try {
                if ($left) {
                    $row->value = json_encode(count($left) === 1 && isset($value['table']) ? $left[0] : $left);
                    $row->save();
                } else {
                    ORM::for_table('tbl_appconfig')->where('id', $row['id'])->delete_many();
                }
            } catch (Throwable $x) {
                // kept as it was: run again next time (each update is harmless to repeat)
            }
        }
        return $done;
    }

    /**
     * A username change kept for a plan whose device could not be reached when it was made ('Pending Rename <plan id>', see
     * customers.php edit): sent to the device now, before anything else is sent there under the new name. A rename already done
     * finds no account under the old name and changes nothing. Only the entries sent are removed (one added meanwhile is kept).
     * The plan's device file must be loaded. A rename the device refuses is thrown, and the entries stay.
     */
    public static function replayPendingRenames($plan, $customerId)
    {
        $key = 'Pending Rename ' . $plan['id'];
        $pend = json_decode((string) User::getAttribute($key, $customerId), true);
        if (!is_array($pend) || !$pend) {
            return;
        }
        // only the entries for the router this plan's account is on ('r', see customers.php); an older entry names none and is sent
        // as before. Entries for another router stay in the list for that router's Sync
        $pend = array_values(array_filter($pend, function ($pr) use ($plan) {
            return is_array($pr) && (!isset($pr['r']) || (string) $pr['r'] === (string) $plan['routers']);
        }));
        if (!$pend) {
            return;
        }
        foreach ($pend as $pr) {
            // an undo kept with the record it renamed (a third entry) changes only that record: a new account that took the name
            // since is left as it is
            $args = [$plan, $pr[0], $pr[1]];
            if (isset($pr[2]) && (string) $pr[2] !== '') {
                $args[] = (string) $pr[2];
            }
            (new $plan['device'])->change_username(...$args);
        }
        // Only the entries sent are taken out, by a write that applies only while the list is still what was read: a rename an
        // edit appends meanwhile makes it miss, and the list is read again, so that rename is never overwritten
        for ($try = 0; $try < 5; $try++) {
            $row = ORM::for_table('tbl_customers_fields')->where('field_name', $key)->where('customer_id', $customerId)->find_one();
            if (!$row) {
                return;
            }
            $raw = (string) $row['field_value'];
            $now = json_decode($raw, true);
            // one occurrence per entry sent, the earliest: the same rename appended again meanwhile (A→B, B→A, A→B) is kept, in order
            $left = is_array($now) ? array_values($now) : [];
            foreach ($pend as $sent) {
                $at = array_search($sent, $left, true);
                if ($at !== false) {
                    array_splice($left, $at, 1);
                }
            }
            $st = ORM::get_db()->prepare('UPDATE tbl_customers_fields SET field_value = ? WHERE id = ? AND BINARY field_value = BINARY ?');
            $st->execute([$left ? json_encode($left) : '', (int) $row['id'], $raw]);
            if ($st->rowCount() === 1 || ($left ? json_encode($left) : '') === $raw) {
                return;
            }
        }
        throw new Exception(Lang::T('The pending username changes kept for this plan changed while they were sent: run Sync customers again.'));
    }

    /** The customer a voucher-only recharge (customer ID 0) is provisioned as: the code is its username and password */
    public static function voucherCustomer($tur)
    {
        return ['id' => 0, 'fullname' => 'Voucher', 'email' => '', 'username' => (string) $tur['username'], 'password' => (string) $tur['username'],
            'pppoe_username' => '', 'pppoe_password' => '', 'pppoe_ip' => ''];
    }

    /**
     * Call before a customer's portal password is changed (Change password, Forgot password). A PPPoE or VPN connection is
     * dialled by the customer's own router or ONU with the password saved in it; without a separate PPPoE password that is the
     * portal password, so changing it would lock the connection out at its next reconnect. The current password is kept as the
     * PPPoE password first, so the connection goes on working and only the portal password changes (an admin can change the
     * PPPoE one on the customer's page). Each device then keeps its own credential: a Mikrotik secret takes the PPPoE password,
     * a Mikrotik or RADIUS hotspot user the new one. A PPPoE plan on RADIUS alone is not kept when a hotspot plan signs in through
     * the same RADIUS database (they share one password entry there: the PPPoE plan writes the PPPoE password into it, which
     * would take the new one away from the hotspot sign-in), but a PPPoE or VPN plan on its own device (a Mikrotik secret) is
     * kept whatever else is shared: sendPassword then says the shared RADIUS entry holds the PPPoE password. Does not save: the caller saves with the new password.
     */
    public static function keepDialPassword($customer)
    {
        if (!empty($customer['pppoe_password']) || (string) $customer['password'] === '') {
            return;
        }
        $dialOther = $radiusDial = $radiusOther = false;
        foreach (ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->where('status', 'on')->find_many() as $tur) {
            $p = ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one();
            if (!$p) {
                continue;
            }
            // a recharge whose delete did not finish taking the access off (rm_pending_): sendPassword sends it nothing, so it takes
            // no part in what is shared either (as sendPassword's own scan)
            if (ORM::for_table('tbl_appconfig')->where('setting', 'rm_pending_' . (int) $tur['id'])->find_one()) {
                continue;
            }
            $type = strtoupper((string) $p['type']);
            $device = (string) $p['device'] !== '' ? (string) $p['device'] : (!empty($p['is_radius']) ? 'Radius' : '');
            // sendPassword writes nothing to a RADIUS account past its expiry: it takes no part in what is shared
            if (in_array($device, ['Radius', 'RadiusALE', 'RadiusChillispot'], true) && strtotime($tur['expiration'] . ' ' . $tur['time']) <= time()) {
                continue;
            }
            if ($device === 'Radius' && RadiusAccount::isDial($type) && RadiusAccount::name($customer) !== '') {
                $dialOther = true; // an account, and so a password, of its own (RadiusAccount)
            } elseif (($type === 'PPPOE' || $type === 'VPN') && in_array($device, ['Radius', 'RadiusALE', 'RadiusChillispot'], true)) {
                $radiusDial = true; // writes the PPPoE password (when there is one) as the account's Cleartext-Password
            } else {
                if ($type !== 'PPPOE' && $type !== 'VPN' && in_array($device, ['Radius', 'RadiusALE'], true)) {
                    $radiusOther = true; // writes the portal password as that same Cleartext-Password
                }
                if ($type === 'PPPOE' || $type === 'VPN') {
                    $dialOther = true; // a dial password of its own (Mikrotik PPPoE / VPN secret, or a VPN on a RADIUS device)
                }
            }
        }
        // Kept for a dial connection with a credential of its own always (the shared RADIUS row only means that plan's
        // PPPoE and hotspot logins cannot both be told, which sendPassword says); for a RADIUS-only dial connection kept unless
        // a RADIUS hotspot plan shares its row. sendPassword's secrets use the kept PPPoE password, never the portal one.
        if ($dialOther || ($radiusDial && !$radiusOther)) {
            $customer->pppoe_password = $customer['password'];
        }
    }

    /**
     * Sends a customer's new password to the device of each active plan, after a password change or reset. Returns the errors
     * (empty when every device took it), one per plan, so a plan that fails does not stop the others. Each kind of device is
     * told in the way that changes only the credentials, with the customer as given (the new password, even before it is saved):
     * - Voucher keeps no account (its add_customer would issue the customer a new voucher): skipped;
     * - a plan on a disabled router: nothing is sent, said as an error (Sync customers sends it once the router is enabled);
     * - a RADIUS device's add_customer starts a new period from today, and its sync_customer (customerAddPlan) disconnects the
     *   customer and deletes their accounting: an account gets only its sign-in password (customerPassword, leaving
     *   Simultaneous-Use, Port-Limit and the rest alone). One without its plan group is not re-added (that would disconnect
     *   the customer and delete their accounting): its password is written and said as an error, Sync customers restores it;
     * - a Mikrotik hotspot user is looked up and given the new password in place (its usage counters kept); a missing one
     *   is added (never by removing one first), and one made meanwhile is changed in place;
     * - a Mikrotik PPPoE secret is given its dial password in place, the router's refusal said as an error (a refused lookup
     *   too: nothing is made then); a missing one is created (one made meanwhile is changed in place);
     * - a Mikrotik VPN secret likewise (its profile, address and forwards untouched); a missing one is made by add_customer;
     * - any other device: add_customer.
     * The caller holds passwordLock() for the customer from reading it to saving it.
     */
    public static function sendPassword($customer)
    {
        global $_app_stage;
        $errors = [];
        if (strtolower((string) $_app_stage) === 'demo') {
            return $errors;
        }
        $turs = ORM::for_table('tbl_user_recharges')->where('customer_id', $customer['id'])->where('status', 'on')->find_many();
        // a RADIUS PPPoE plan and a RADIUS hotspot plan of one username share one Cleartext-Password row: the PPPoE plan writes
        // the PPPoE password into it, the hotspot plan the portal one. When they differ, the PPPoE password is written for both
        // (the connection its router dials keeps working; a hotspot sign-in is typed, and can be told), and said as an error
        // each plan is read once, for the check below and for the sending after it; one that cannot be read keeps its exception,
        // said as that plan's own error while the others are still sent
        $plans = [];
        foreach ($turs as $tur) {
            try {
                $plans[$tur['id']] = [ORM::for_table('tbl_plans')->where('id', $tur['plan_id'])->find_one(), null];
            } catch (Throwable $e) {
                $plans[$tur['id']] = [null, $e];
            }
        }
        // one decision per recharge (not expired when this ran), used for the conflict scan and for what is written below, so a recharge
        // that passes the clock between the two is not scanned as live and then skipped (or the other way round)
        $now = time();
        $eligible = [];
        // nor one whose delete did not finish taking the access off (rm_pending_, as $mayAdd below): it is not sent a password, so it
        // cannot make the hotspot plan take the dial password either
        $rmPending = function ($id) {
            return (bool) ORM::for_table('tbl_appconfig')->where('setting', 'rm_pending_' . (int) $id)->find_one();
        };
        foreach ($turs as $tur) {
            $eligible[$tur['id']] = strtotime($tur['expiration'] . ' ' . $tur['time']) > $now && !$rmPending($tur['id']);
        }
        $hsCustomer = null;
        $dialCustomer = null; // the customer with the dial password as its password: what a RADIUS dial (PPPoE / VPN) plan is sent
        $dialTurs = []; // the RADIUS dial recharges that share the password row with a hotspot one
        $pppoePass = (string) $customer['pppoe_password'];
        if ($pppoePass !== '' && $pppoePass !== (string) $customer['password']) {
            // a dial plan writes the dial password whatever its driver does with the plan type (RadiusALE's customerPassword writes
            // the portal one for a VPN): the row a VPN dials with never takes the portal password, before or after a hotspot write
            if (is_object($customer)) {
                $dialCustomer = clone $customer; // not saved: only what is sent to the RADIUS dial plan
                $dialCustomer->password = $pppoePass;
            } else {
                $dialCustomer = $customer;
                $dialCustomer['password'] = $pppoePass;
            }
            $share = [];
            foreach ($turs as $tur) {
                try {
                    // only a recharge that is sent the password below counts: an expired one is skipped there, so it cannot conflict
                    if ($plans[$tur['id']][1] === null && $eligible[$tur['id']]) {
                        $kind = (string) self::radiusShare($plans[$tur['id']][0]);
                        if ($kind === 'dial' && RadiusAccount::device($plans[$tur['id']][0]) === 'Radius' && RadiusAccount::name($customer) !== '') {
                            continue; // it has its own account, and password (RadiusAccount)
                        }
                        $share[$kind] = true;
                        if ($kind === 'dial') {
                            $dialTurs[] = $tur;
                        }
                    }
                } catch (Throwable $e) {
                    // a plan that cannot be read is said as its own error below
                }
            }
            if (isset($share['dial'], $share['other'])) {
                $errors[] = Lang::T('Hotspot and PPPoE share one RADIUS password: the PPPoE password was written, so the hotspot sign-in uses the PPPoE password, not the new one. Give the customer one password for both, or change the PPPoE password on the customer\'s page.');
                if (is_object($customer)) {
                    $hsCustomer = clone $customer; // not saved: only what is sent to the RADIUS hotspot plan
                    $hsCustomer->password = $pppoePass;
                } else {
                    $hsCustomer = $customer;
                    $hsCustomer['password'] = $pppoePass;
                }
            }
        }
        foreach ($turs as $tur) {
            $p = null;
            try {
                // read above, so a plan that cannot be read is said as that plan's error and the others are still sent
                if ($plans[$tur['id']][1] !== null) {
                    throw $plans[$tur['id']][1];
                }
                $p = $plans[$tur['id']][0];
                if (!$p) {
                    // an active recharge whose plan is gone is a failure to say (it may hold a device account), not to skip
                    throw new Exception(Lang::T('The plan of this recharge no longer exists') . ' (' . Lang::T('Plan') . ' #' . $tur['plan_id'] . ')');
                }
                // a plan saved before the device column existed has none yet: filled in (from its type) now, so the checks below
                // and the router of the recharge apply to it as to any other
                if ((string) $p['device'] === '' && is_object($p)) {
                    self::getDevice($p);
                }
                if ($p['device'] === 'Voucher') {
                    continue;
                }
                // a recharge whose delete did not finish taking the access off (rm_pending_, read now) is sent nothing, not even a new
                // password for an account that still exists: that account is being taken off. (An expired recharge with no delete
                // pending still has an existing account's password changed in place, below.)
                if ($rmPending($tur['id'])) {
                    continue;
                }
                // a Mikrotik account is on the router its recharge was made for: a plan moved to another router meanwhile does not
                // make that one the account's destination until the recharge itself is migrated
                if (is_object($p) && stripos((string) $p['device'], 'Mikrotik') === 0 && (string) $tur['routers'] !== ''
                    && (string) $tur['routers'] !== (string) $p['routers'] && !in_array((string) $tur['routers'], ['radius', 'balance', 'Custom Balance'], true)) {
                    $p = clone $p;
                    $p->routers = (string) $tur['routers'];
                }
                $dvc = self::getDevice($p);
                if ($dvc === '' || $dvc === 'none' || !file_exists($dvc)) {
                    throw new Exception(Lang::T('Devices Not Found'));
                }
                if (self::routerOff($p)) {
                    throw new Exception(Lang::T('The router is disabled: nothing was sent to it. Use Sync customers once it is enabled again.'));
                }
                require_once $dvc;
                $dev = new $p['device'];
                // a recharge past its expiry (the cron has not switched it off yet) has no account to bring back: a missing secret
                // or user is not created for it, only one that exists gets the new password
                // checked again now, not only when this began: the routers before this one can take a while, and a recharge that
                // expired meanwhile must not get a missing account created (an existing one is still updated in place)
                // a check, not a value: the device helpers ask it again after their router lookup, right before a missing account is made
                // nor for a recharge whose delete did not finish taking the access off (plan.php rm_pending_), as the Sync entry points
                // the recharge is read again too: one deleted (or switched off) since this began has no account to make
                $mayAdd = function () use ($eligible, $tur) {
                    if (!$eligible[$tur['id']] || strtotime($tur['expiration'] . ' ' . $tur['time']) <= time()) {
                        return false;
                    }
                    $cur = ORM::for_table('tbl_user_recharges')->select('status')->find_one($tur['id']);
                    return $cur && $cur['status'] === 'on'
                        && !ORM::for_table('tbl_appconfig')->where('setting', 'rm_pending_' . (int) $tur['id'])->find_one();
                };
                if ($eligible[$tur['id']] && in_array($p['device'], ['MikrotikHotspot', 'MikrotikPppoe', 'MikrotikVpn'], true)) {
                    // a username change still waiting for this device (customers.php edit, 'Pending Rename'): the account there has the
                    // old name, so the lookup below would miss it and make a second one under the new name. Renamed first, under the
                    // customer lock (taken again here: counted when the caller holds it); a refused rename is this plan's error and
                    // nothing more is sent for it
                    if (!self::passwordLock((int) $customer['id'], true, 10)) {
                        throw new Exception(Lang::T('This customer is being changed by another request. Try again in a moment.'));
                    }
                    try {
                        self::replayPendingRenames($p, (int) $customer['id']);
                    } finally {
                        self::passwordLock((int) $customer['id'], false);
                    }
                }
                if ($p['device'] === 'MikrotikHotspot') {
                    self::hotspotPassword($dev, $customer, $p, $mayAdd);
                } elseif ($p['device'] === 'MikrotikPppoe') {
                    self::pppoePassword($dev, $customer, $p, $mayAdd);
                } elseif ($p['device'] === 'MikrotikVpn') {
                    self::vpnPassword($dev, $customer, $p, $mayAdd);
                } elseif (method_exists($dev, 'customerUpsert') || method_exists($dev, 'customerPassword')) {
                    // past its expiry the account was switched off: writing the password would bring its credential back
                    if ($mayAdd()) {
                        // the PPPoE password goes to the shared row only while a dial plan that writes it there is still live
                        $dialLive = false;
                        foreach ($dialTurs as $dt) {
                            $dialLive = $dialLive || (strtotime($dt['expiration'] . ' ' . $dt['time']) > time() && !$rmPending($dt['id']));
                        }
                        $kind = self::radiusShare($p);
                        if ($kind === 'dial' && $dialCustomer !== null && $p['device'] !== 'Radius') { // (Radius takes the dial password itself)
                            $send = $dialCustomer;
                        } elseif ($kind === 'other' && $hsCustomer !== null && $dialLive) {
                            $send = $hsCustomer; // the shared row keeps the dial password (written by the dial plan too)
                        } else {
                            $send = $customer;
                        }
                        self::radiusPassword($dev, $send, $p, $tur);
                    }
                } elseif ($mayAdd()) {
                    // any other driver has no in-place password change: add_customer() would create the account or renew its access,
                    // which a recharge past its expiry must not get back
                    $dev->add_customer($customer, $p);
                }
            } catch (Throwable $e) {
                $errors[] = ($p ? $p['name_plan'] : Lang::T('Recharge') . ' #' . $tur['id']) . ': ' . $e->getMessage();
            }
        }
        return $errors;
    }

    /**
     * For a Sync entry point, right before it writes a recharge to its device: takes the customer's credential lock (passwordLock,
     * which a plan delete holds from its pending mark until the recharge is gone, and a password change holds too) and reads the
     * recharge again under it. True when it may still be sent (it exists, is on and unexpired, and no delete is under way): the
     * lock is then held until syncRelease(). False when not, with nothing held: $why is 'busy' when the lock was not got.
     */
    public static function syncHold($tur, &$why = null)
    {
        $why = '';
        $cid = (int) $tur['customer_id'];
        if (!self::passwordLock($cid, true, 10)) {
            $why = 'busy';
            return false;
        }
        try {
            $now = ORM::for_table('tbl_user_recharges')->find_one((int) $tur['id']);
            $ok = $now && $now['status'] === 'on' && strtotime($now['expiration'] . ' ' . $now['time']) > time()
                && !ORM::for_table('tbl_appconfig')->where('setting', 'rm_pending_' . (int) $tur['id'])->find_one();
        } catch (Throwable $e) {
            self::passwordLock($cid, false);
            throw $e;
        }
        if (!$ok) {
            self::passwordLock($cid, false);
        }
        return $ok;
    }

    /** Lets go of what syncHold() took */
    public static function syncRelease($tur)
    {
        self::passwordLock((int) $tur['customer_id'], false);
    }

    /**
     * One password change at a time for a customer (a database lock, so across every PHP worker): taken before the customer is
     * read for a change, held until it is saved and sent, so two changes at once (account page, Forgot password) cannot leave
     * one password saved and the other on the routers. False when not got within $wait seconds. passwordLock($id, false)
     * releases it (it also ends with the request: the connection is not persistent). While it is held nothing else may take a
     * GET_LOCK on a database that releases the held lock when it takes another (MySQL before 5.7.5, MariaDB before 10.0.2):
     * sendPassword's VPN branch checks MikrotikVpn::nestedLocks() for that, the only lock taken on its way.
     */
    public static function passwordLock($customer_id, $on = true, $wait = 20)
    {
        $name = 'phpnuxbill_pw_c_' . (int) $customer_id;
        // taken again by the same request (a recharge started from a recharge_user hook): counted here instead of asking the database
        // again, which on a database that holds one lock at a time (MySQL before 5.7.5, MariaDB before 10.0.2) would free the
        // outer one, and whose first release would free it for the outer recharge on any database
        static $held = [];
        try {
            if (!$on) {
                if (($held[$name] ?? 0) > 1) {
                    $held[$name]--;
                    return true;
                }
                unset($held[$name]);
                ORM::getDb()->query("SELECT RELEASE_LOCK('$name')");
                return true;
            }
            if (($held[$name] ?? 0) > 0) {
                $held[$name]++;
                return true;
            }
            // another customer's lock is already held by this request: on a database where GET_LOCK frees the lock already held
            // (MySQL before 5.7.5, MariaDB before 10.0.2) taking this one would silently release the outer one, so it is refused
            if ($held && (class_exists('MikrotikVpn') || DeviceLoader::load('MikrotikVpn')) && !MikrotikVpn::nestedLocks()) {
                return false;
            }
            $got = (int) ORM::getDb()->query("SELECT GET_LOCK('$name', " . (int) $wait . ")")->fetchColumn() === 1;
            if ($got) {
                $held[$name] = 1;
            }
            return $got;
        } catch (Throwable $e) {
            return !$on;
        }
    }

    /**
     * A RADIUS account's new password, and only that (customerPassword: the Cleartext-Password row; the plan's
     * Simultaneous-Use, Port-Limit, limits and expiry stay as they are). An account without its plan group is not restored here:
     * customerAddPlan (sync_customer) disconnects the customer and deletes their accounting history, so the password is
     * written and the missing group is said as an error, for Sync customers to restore. A device without customerPassword
     * (a third-party one): customerUpsert, as before.
     */
    private static function radiusPassword($dev, $customer, $plan, $tur)
    {
        $set = function () use ($dev, $customer, $plan) {
            // a driver may report a failed write by returning false instead of throwing: that is a failure, not a success
            $res = method_exists($dev, 'customerPassword') ? $dev->customerPassword($customer, $plan) : $dev->customerUpsert($customer, $plan);
            if ($res === false) {
                throw new Exception(Lang::T('The new password could not be written to RADIUS') . ': ' . $plan['name_plan']);
            }
        };
        if (!method_exists($dev, 'getTableUserPackage')) {
            $set();
            return;
        }
        // the built-in driver names a plan's group plan_<id>: that group must be the account's, not any other. A third-party driver
        // names its groups its own way, so for it any group counts
        if (get_class($dev) === 'Radius' && RadiusAccount::unsettled($customer)) {
            $set(); // sends the whole plan
            return;
        }
        $groupQuery = $dev->getTableUserPackage()->where_equal('username', get_class($dev) === 'Radius' ? RadiusAccount::login($customer, $plan['type']) : $customer['username']);
        $hasGroup = (get_class($dev) === 'Radius' && !empty($plan['id']))
            ? $groupQuery->where_equal('groupname', 'plan_' . $plan['id'])->count() > 0
            : $groupQuery->where_not_equal('groupname', '')->count() > 0;
        $set();
        if (!$hasGroup) {
            throw new Exception(Lang::T('The new password was written to RADIUS, but the account has no plan group there. Use Sync customers to restore it.'));
        }
    }

    /** The client for a Mikrotik plan's router, through the device's own info() and getClient() */
    private static function deviceClient($dev, $plan)
    {
        $router = $dev->info($plan['routers']);
        if (!$router) {
            throw new Exception(Lang::T('Router not found') . ': ' . $plan['routers']);
        }
        return $dev->getClient($router['ip_address'], $router['username'], $router['password']);
    }

    /** The .id of the hotspot user with this name ('' when there is none); a refused lookup is thrown */
    private static function hotspotUserId($client, $username)
    {
        $print = new \PEAR2\Net\RouterOS\Request('/ip/hotspot/user/print');
        $print->setArgument('.proplist', '.id');
        $print->setQuery(\PEAR2\Net\RouterOS\Query::where('name', $username));
        $res = $client->sendSync($print);
        if (($err = RouterApi::error($res)) !== null) {
            throw new Exception($err);
        }
        $res->rewind(); // error() iterated the replies: back to the first, or getProperty() has no reply to read
        return (string) $res->getProperty('.id');
    }

    /**
     * A Mikrotik hotspot user's password changed in place; the user is added only when the lookup says it is missing, and never
     * by removing one first (add_customer does): when the router refuses the add because a user of that name was made since
     * the lookup, that user is looked up again and changed in place, so the usage it has recorded meanwhile is kept
     */
    private static function hotspotPassword($dev, $customer, $plan, $mayAdd = true)
    {
        $client = self::deviceClient($dev, $plan);
        $id = self::hotspotUserId($client, $customer['username']);
        if ($id === '') {
            if (!self::mayAdd($mayAdd)) {
                return;
            }
            if (!method_exists($dev, 'addHotspotUserChecked')) {
                throw new Exception(Lang::T('Devices Not Found'));
            }
            $addErr = null;
            try {
                $dev->addHotspotUserChecked($client, $plan, $customer); // the router's refusal is thrown
            } catch (Exception $e) {
                $addErr = $e;
            }
            // Looked up again whatever the add said: a plan whose limit type is not known adds nothing, and a user made
            // meanwhile by someone else has its OLD password. Success only when a user is there and the set below, with the new
            // password, is accepted (the set is also what confirms a user the add just made).
            $id = self::hotspotUserId($client, $customer['username']);
            if ($id === '') {
                throw $addErr ?? new Exception(Lang::T('The router refused the command')); // nothing was made
            }
        }
        $set = new \PEAR2\Net\RouterOS\Request('/ip/hotspot/user/set');
        $set->setArgument('numbers', $id);
        $set->setArgument('password', $customer['password']);
        if (($err = RouterApi::error($client->sendSync($set))) !== null) {
            throw new Exception($err); // the user is left as it was, with its old password
        }
    }

    /**
     * A Mikrotik PPPoE secret given its dial password in place (the PPPoE password, else the portal one), the reply checked.
     * A missing one is created; when the router refuses that because a secret of that name was made since the lookup, that
     * secret is looked up again and given only its password (never a profile change or its address cleared)
     */
    private static function pppoePassword($dev, $customer, $plan, $mayAdd = true)
    {
        $client = self::deviceClient($dev, $plan);
        $id = $dev->getIdByCustomer($customer, $client, true); // a refused lookup is thrown: nothing is made then
        if (empty($id)) {
            if (!self::mayAdd($mayAdd)) {
                return;
            }
            if (!method_exists($dev, 'addPpoeUserChecked')) {
                throw new Exception(Lang::T('Devices Not Found'));
            }
            try {
                $dev->addPpoeUserChecked($client, $plan, $customer); // the router's refusal is thrown
                return;
            } catch (Exception $e) {
                $id = $dev->getIdByCustomer($customer, $client, true);
                if (empty($id)) {
                    throw $e; // refused for another reason: nothing was made
                }
            }
        }
        self::secretPassword($client, $id, $customer);
    }

    /**
     * A Mikrotik VPN secret given its dial password in place, like a PPPoE one: its profile, address and port forwards are left
     * as they are, so a port pool with no address free cannot fail a password change. A missing secret is made by add_customer
     * (which takes the VPN locks). On a database that releases the lock it holds when it takes another (see
     * MikrotikVpn::nestedLocks) that would free the caller's passwordLock, so there it is not made here: said as an error, and
     * Sync customers (or the next recharge) makes it.
     */
    private static function vpnPassword($dev, $customer, $plan, $mayAdd = true)
    {
        $client = self::deviceClient($dev, $plan);
        $id = $dev->getIdByCustomer($customer, $client, true); // a refused lookup is thrown: nothing is made then
        if (!empty($id)) {
            self::secretPassword($client, $id, $customer);
            return;
        }
        if (!self::mayAdd($mayAdd)) {
            return;
        }
        if (!MikrotikVpn::nestedLocks()) {
            throw new Exception(Lang::T('The VPN secret is not on the router. Use Sync customers to create it.'));
        }
        // asked once more under the VPN lock, right before the secret is made: the recharge may expire while this waits for it
        $dev->addGuard = is_callable($mayAdd) ? $mayAdd : null;
        try {
            $dev->add_customer($customer, $plan);
        } catch (Exception $e) {
            if ($e->getCode() !== MikrotikVpn::PARTIAL) {
                throw $e;
            }
            // the secret was made with the password; only a port forward is missing, finished by the next recharge or sync
        }
    }

    /** sendPassword's "may a missing account be made" (a bool, or a check asked now, after the device lookup) */
    private static function mayAdd($mayAdd)
    {
        return is_callable($mayAdd) ? (bool) $mayAdd() : (bool) $mayAdd;
    }

    /** /ppp/secret/set of the password only (the PPPoE password, else the portal one), the router's refusal thrown */
    private static function secretPassword($client, $id, $customer)
    {
        $set = new \PEAR2\Net\RouterOS\Request('/ppp/secret/set');
        $set->setArgument('numbers', $id);
        $set->setArgument('password', !empty($customer['pppoe_password']) ? $customer['pppoe_password'] : $customer['password']);
        if (($err = RouterApi::error($client->sendSync($set))) !== null) {
            throw new Exception($err);
        }
    }

    /**
     * True when a plan-rename note (services.php, plan_rename_pending_<id>) exists for this plan, was made for the profile name the
     * plan has now (__target), AND recorded the router's .id of the profile that save renamed or made (__pid), which must be
     * $profileId, the .id of the profile found under that name now: only then is it proven to be the plan's own profile, and ours to
     * update. A note made for another name, one whose write named no profile (the answer was lost before an id was known), or an
     * older note without a recorded id authorises nothing: the device leaves the profile as it is and reports it (409), so a profile
     * someone else made under that name in the meantime is never taken over. The admin removes or renames it on the router, or
     * chooses another name.
     */
    public static function renameAuthorized($plan, $profileId = null)
    {
        $note = ORM::for_table('tbl_appconfig')->where('setting', 'plan_rename_pending_' . (int) $plan['id'])->find_one();
        if (!$note) {
            return false;
        }
        $saved = json_decode((string) $note['value'], true);
        if (!is_array($saved) || !isset($saved['__target']) || (string) $saved['__target'] !== (string) $plan['name_plan']) {
            return false;
        }
        // a profile .id is only unique on one router: the note authorises nothing on another router than the one it was made for
        // (__router when the note records it, else the router of its source snapshot), so a plan moved since cannot take over a
        // profile on its new router that merely has the same .id
        $noteRouter = isset($saved['__router']) ? (string) $saved['__router'] : (isset($saved['routers']) ? (string) $saved['routers'] : null);
        if ($noteRouter === null || $noteRouter !== (string) $plan['routers']) {
            return false;
        }
        $pid = isset($saved['__pid']) ? (string) $saved['__pid'] : '';
        return $pid !== '' && $profileId !== null && hash_equals($pid, (string) $profileId);
    }

    /**
     * Which RADIUS password a plan writes: 'dial' for a PPPoE plan (the PPPoE password, when there is one), 'other' for a
     * hotspot (or other) plan that writes the portal password into that same row, null for anything else
     */
    private static function radiusShare($p)
    {
        if (!$p) {
            return null;
        }
        $type = strtoupper((string) $p['type']);
        $device = (string) $p['device'] !== '' ? (string) $p['device'] : (!empty($p['is_radius']) ? 'Radius' : '');
        // a dialled connection (PPPoE, VPN) writes the dial password, as Radius::customerUpsert() and customerPassword() do
        if (($type === 'PPPOE' || $type === 'VPN') && in_array($device, ['Radius', 'RadiusALE', 'RadiusChillispot'], true)) {
            return 'dial';
        }
        if ($type !== 'PPPOE' && $type !== 'VPN' && in_array($device, ['Radius', 'RadiusALE'], true)) {
            return 'other';
        }
        return null;
    }

    /**
     * What customers read above the plans that are not on one router: the name the owner gave them (Settings > Localisation), '' when
     * it is the default one: customers are not told how they are connected
     */
    public static function plansLabel()
    {
        global $config;
        $label = trim((string) ($config['radius_plan'] ?? ''));
        return stripos($label, 'radius') === false ? $label : '';
    }

    /** $persist false: a plan saved without its driver name is resolved in memory only (a preflight must not save form changes) */
    public static function getDevice($plan, $persist = true)
    {
        global $DEVICE_PATH;
        if ($plan === false) {
            return "none";
        }
        if (!isset($plan['device'])) {
            return "none";
        }
        if (!empty($plan['device'])) {
            // flat (Device.php) or folder style (Device/Device.php)
            if (DeviceLoader::exists($plan['device'])) {
                // a known driver that is not allowed to run (no valid licence) is a denial: never fall back to a flat file path
                return DeviceLoader::runFile($plan['device']) ?? "none";
            }
            return $DEVICE_PATH . DIRECTORY_SEPARATOR . $plan['device'] . '.php'; // legacy: a device the loader does not know
        }
        if ($plan['is_radius'] == 1) {
            $plan->device = 'Radius';
            if ($persist) {
                $plan->save();
            }
            return $DEVICE_PATH . DIRECTORY_SEPARATOR . 'Radius' . '.php';
        }
        if ($plan['type'] == 'VPN') {
            $plan->device = 'MikrotikVpn';
            if ($persist) {
                $plan->save();
            }
            return $DEVICE_PATH . DIRECTORY_SEPARATOR . 'MikrotikVpn' . '.php';
        }
        if ($plan['type'] == 'PPPOE') {
            $plan->device = 'MikrotikPppoe';
            if ($persist) {
                $plan->save();
            }
            return $DEVICE_PATH . DIRECTORY_SEPARATOR . 'MikrotikPppoe' . '.php';
        }
        $plan->device = 'MikrotikHotspot';
        if ($persist) {
            $plan->save();
        }
        return $DEVICE_PATH . DIRECTORY_SEPARATOR . 'MikrotikHotspot' . '.php';
    }
}
