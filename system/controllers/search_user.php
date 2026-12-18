<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 *
 * Admin header quick-search. Staff-only: Report accounts are read-only
 * roles and must not enumerate customer PII through this endpoint.
 **/

_admin();
if (!in_array($admin['user_type'] ?? '', ['SuperAdmin', 'Admin', 'Agent', 'Sales'], true)) {
    http_response_code(403);
    die(Lang::T('You do not have permission to access this page'));
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$query = isset($_GET['query']) && is_string($_GET['query']) ? trim($_GET['query']) : '';

// Escape LIKE wildcards so % / _ / \ are matched literally, then bind.
// MySQL's default LIKE escape character is the backslash, so no ESCAPE
// clause is required.
$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';

if ($query !== '') {
    $results = ORM::for_table('tbl_customers')
        ->where_raw('(username LIKE ? OR fullname LIKE ?)', [$like, $like])
        ->order_by_asc('username')
        ->limit(20)
        ->find_many();

    if ($results) {
        echo '<ul>';
        foreach ($results as $user) {
            echo '<li><a href="' . $_url . '?_route=customers/view/' . (int)$user->id . '"><span class="nux-suggest-icon"><i aria-hidden="true" class="ph-bold ph-user"></i></span><span class="nux-suggest-name">' . htmlspecialchars((string)$user->username, ENT_QUOTES, 'UTF-8') . '</span>';
            if (!empty($user->fullname) && $user->fullname !== $user->username) {
                echo '<span class="nux-suggest-sub">' . htmlspecialchars((string)$user->fullname, ENT_QUOTES, 'UTF-8') . '</span>';
            }
            echo '</a></li>';
        }
        echo '</ul>';
    } else {
        echo '<p>' . Lang::T('No users found.') . '</p>';
    }
} else {
    echo '<p>' . Lang::T('Please enter a search term.') . '</p>';
}
