<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * Lets exactly one request credit a paid gateway transaction, once.
 *
 * A gateway tells the app a payment succeeded twice: through its webhook and through the customer coming back to the order
 * page. Both used to read the status, credit the plan and only then save the status, so two requests arriving together
 * both credited it. Two things make that safe now:
 *
 *  - a database lock on the payment, held while the customer is credited. Only one request gets it; the database drops it
 *    by itself when the request ends, however it ends (a fatal, a timeout, a killed process), so nothing is left claimed;
 *  - the credit is tagged with the payment (note()) in the transaction the recharge writes. A request that finds the tag
 *    knows an earlier one already credited the customer and died before marking the payment paid, and completes the
 *    record instead of crediting again.
 *
 * The lock is a GET_LOCK, held next to the ones a recharge takes itself (the customer's credential lock): that needs a database
 * that keeps several named locks at once (MySQL 5.7.5 or newer, MariaDB 10.0.2 or newer). On an older one taking the second
 * releases the first, and two requests could credit the same payment, as they could before this class existed.
 *
 * The payment is marked paid (status 2) only after the customer was credited, so one that failed stays payable and the
 * gateway's next call, or the customer's next visit, tries it again.
 *
 *   if (!PaymentClaim::begin($trx['id'])) { return; }   // being credited by another request, or already credited
 *   $ok = Package::rechargeUser($uid, $router, $plan, 'Gateway', $channel, PaymentClaim::note($trx['id']));
 *   PaymentClaim::finish($trx['id'], $ok);
 */
class PaymentClaim
{
    /** @var array<int,string> the locks this request holds, by payment id */
    private static $held = [];

    /** @var bool the shutdown release is set up */
    private static $registered = false;

    /**
     * The note a gateway gives rechargeUser() for this payment. It is saved on the recharge's transaction and printed on the
     * invoice, which is also how begin() recognises a payment that was already credited. (It carries a seal only this server can
     * make, and a plan that drops its note keeps the mark: see mark().)
     */
    public static function note($id)
    {
        return 'Payment ref [' . (int) $id . ':' . self::seal($id) . ']';
    }

    /**
     * The claim's mark found in a note, or '' when the note has none. A plan that does not keep its note (a postpaid "Period"
     * plan's first recharge drops it) still keeps this, so the payment is recognised as credited there as well.
     */
    public static function mark($note)
    {
        return preg_match('/Payment ref \[\d+:[0-9a-f]{16}\]/', (string) $note, $m) ? $m[0] : '';
    }

    /**
     * Part of the mark that only this server can make: a note typed by an admin (a deposit's note, a recharge's) cannot copy
     * the mark of a payment that is still unpaid and so make begin() take it for credited.
     */
    private static function seal($id)
    {
        return substr(hash_hmac('sha256', 'payment-claim:' . (int) $id, self::key()), 0, 16);
    }

    /**
     * The key the seal is made with: made once and kept in the settings table (left out of $config), so it does not change with
     * the database password or any other setting. A retry after a crash then finds the mark an earlier attempt saved.
     * The settings table has no unique setting name, so first use is serialized by a database lock, which every worker on any
     * host shares (a file lock would not reach another host or another cache folder), and read again with a locking read, which
     * sees what a competing request committed even from inside a transaction's older snapshot.
     */
    private static function key()
    {
        static $key = null;
        if ($key !== null) {
            return $key;
        }
        $db = ORM::get_db();
        $read = function ($locking) use ($db) {
            $st = $db->prepare('SELECT value FROM tbl_appconfig WHERE setting = ? ORDER BY id LIMIT 1' . ($locking ? ' LOCK IN SHARE MODE' : ''));
            $st->execute(['payment_claim_key']);
            $v = $st->fetchColumn();
            return ($v === false || $v === null || $v === '') ? null : (string) $v;
        };
        $found = $read(false);
        if ($found === null) {
            $name = self::lockName('key');
            if ((int) $db->query('SELECT GET_LOCK(' . $db->quote($name) . ', 10)')->fetchColumn() !== 1) {
                throw new RuntimeException('The payment claim key is being made by another request');
            }
            try {
                $found = $read(true); // another request may have made it while this one waited
                if ($found === null) {
                    $db->prepare('INSERT INTO tbl_appconfig (setting, value) VALUES (?, ?)')->execute(['payment_claim_key', bin2hex(random_bytes(32))]);
                    $found = $read(true);
                }
            } finally {
                $db->query('SELECT RELEASE_LOCK(' . $db->quote($name) . ')');
            }
        }
        if ($found === null) {
            throw new RuntimeException('The payment claim key could not be made');
        }
        return $key = $found;
    }

    /**
     * A database lock's name. GET_LOCK names are server-wide, so the schema is in it: two installs on one database server do not
     * hold each other's payments (a name is at most 64 characters).
     */
    private static function lockName($what)
    {
        static $schema = null;
        if ($schema === null) {
            $schema = substr(md5((string) ORM::get_db()->query('SELECT DATABASE()')->fetchColumn()), 0, 12);
        }
        return 'pnb_pg_' . $schema . '_' . $what;
    }

    /**
     * True only for the one request that may credit this payment now: it got the lock, the payment is still unpaid, and no
     * earlier attempt already credited it. Always follow with finish().
     */
    public static function begin($id)
    {
        $id = (int) $id;
        $db = ORM::get_db();
        if (!self::$registered) {
            // a connection kept open between requests would keep the lock too: it is let go when this request ends
            self::$registered = true;
            register_shutdown_function([self::class, 'releaseAll']);
        }
        try {
            self::key(); // made before the payment lock is taken, so no two locks are ever held for it at once
            $name = self::lockName((string) $id);
            if ((int) $db->query('SELECT GET_LOCK(' . $db->quote($name) . ', 0)')->fetchColumn() !== 1) {
                return false; // another request is crediting it right now
            }
        } catch (Throwable $e) {
            return false;
        }
        try {
            $st = $db->prepare('SELECT status FROM tbl_payment_gateway WHERE id = ?');
            $st->execute([$id]);
            if ((int) $st->fetchColumn() !== 1) {
                self::unlock($name);
                return false; // paid, failed or cancelled already
            }
            // credited by an attempt that died before it marked the payment paid: complete the record, do not credit again
            $st = $db->prepare('SELECT COUNT(*) FROM tbl_transactions WHERE note LIKE ?');
            $st->execute(['%' . self::note($id) . '%']); // 
            if ((int) $st->fetchColumn() > 0) {
                $db->prepare('UPDATE tbl_payment_gateway SET status = 2 WHERE id = ? AND status = 1')->execute([$id]);
                self::unlock($name);
                return false;
            }
        } catch (Throwable $e) {
            self::unlock($name);
            return false;
        }
        self::$held[$id] = $name;
        return true;
    }

    /**
     * Ends what begin() started. $credited true: the customer was credited, the payment is marked paid. False: it was not
     * (a refusal, an error), the payment stays unpaid for the next try. Either way the lock is let go.
     */
    public static function finish($id, $credited)
    {
        $id = (int) $id;
        try {
            if ($credited) {
                ORM::get_db()->prepare('UPDATE tbl_payment_gateway SET status = 2 WHERE id = ? AND status = 1')->execute([$id]);
            }
        } finally {
            if (isset(self::$held[$id])) {
                self::unlock(self::$held[$id]);
                unset(self::$held[$id]);
            }
        }
    }

    /** Shutdown: lets go of what a request that ended without finish() still holds */
    public static function releaseAll()
    {
        if (!self::$held) {
            return;
        }
        try {
            $db = ORM::get_db();
            if ($db->inTransaction()) {
                $db->rollBack(); // what was half done is not kept, so another request does not start on top of it
            }
        } catch (Throwable $e) {
        }
        foreach (self::$held as $name) {
            self::unlock($name);
        }
        self::$held = [];
    }

    private static function unlock($name)
    {
        try {
            $db = ORM::get_db();
            $db->query('SELECT RELEASE_LOCK(' . $db->quote($name) . ')');
        } catch (Throwable $e) {
            // the database lets go of it when this connection closes
        }
    }
}
