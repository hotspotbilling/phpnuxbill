<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * The ids an Idiorm query matches, in its order, as a flat list of integers: for exports that must fix their list of rows before
 * writing them (a sort by a column that can change, so a cursor cannot be used) without holding the rows themselves.
 *
 * find_array() builds one PHP array per row: about 420 bytes for an id alone (210 MB for 500,000). Here the same statement Idiorm
 * would run (its own SQL and bound values) is read one value at a time from an unbuffered result, so the list costs about 16 bytes
 * an id. The query must select exactly one column, the id (for example ->select('id') or ->select('t.id', 'id')).
 */
class QueryIds
{
    /** @return int[] */
    public static function of($query)
    {
        // the SQL and values Idiorm's own find_array() would run (ORM::_run(): _build_select(), then _values); reflection reaches
        // the protected members without setAccessible() on PHP 8.1 and later
        $build = new ReflectionMethod($query, '_build_select');
        $sql = $build->invoke($query);
        $values = new ReflectionProperty($query, '_values');
        $params = (array) $values->getValue($query);
        $conn = new ReflectionProperty($query, '_connection_name');
        $db = ORM::get_db($conn->getValue($query));

        // unbuffered on MySQL: the driver does not keep its own copy of every row either; put back as it was afterwards
        $mysql = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $was = $mysql ? $db->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY) : null;
        if ($mysql) {
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        }
        $ids = [];
        try {
            $st = $db->prepare($sql);
            // bound as ORM::_execute() binds them: a positional key 1-based, a named one by name, the type from the value
            foreach ($params as $key => $p) {
                $type = is_null($p) ? PDO::PARAM_NULL : (is_bool($p) ? PDO::PARAM_BOOL : (is_int($p) ? PDO::PARAM_INT : PDO::PARAM_STR));
                $st->bindValue(is_int($key) ? $key + 1 : $key, $p, $type);
            }
            $st->execute();
            while (($v = $st->fetchColumn()) !== false) {
                $ids[] = (int) $v;
            }
            $st->closeCursor();
        } finally {
            if ($mysql) {
                $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $was);
            }
        }
        return $ids;
    }
}
