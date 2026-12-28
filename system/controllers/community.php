<?php
/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

_admin();
$ui->assign('_title', 'Community');
$ui->assign('_system_menu', 'community');

$action = $routes['1'];
$ui->assign('_admin', $admin);

switch ($action) {
    case 'rollback':
        // the updater is SuperAdmin only, so the list of versions is too
        if ($admin['user_type'] !== 'SuperAdmin') {
            _alert(Lang::T('You do not have permission to access this page'), 'danger', 'dashboard');
        }
        $ui->assign('_title', Lang::T('Rollback Update'));
        $current = (string) (json_decode((string) @file_get_contents($root_path . 'version.json'), true)['version'] ?? '');
        $releases = community_releases($current);
        // Development is offered only until the first Ultimate release: before that, every release is a Legacy one
        $ultimate = array_filter($releases, fn($r) => !$r['pre'] && !community_legacy($r['tag']));
        $ui->assign('releases', $releases);
        $ui->assign('masters', community_commits('master'));
        $ui->assign('devs', $ultimate ? null : community_commits('Development'));
        $ui->assign('master_version', $master = community_master_version());
        $ui->assign('master_legacy', $master !== '' && community_legacy($master));
        $ui->assign('current_version', $current);
        $ui->display('admin/rollback.tpl');
        break;
    default:
        $ui->display('admin/community.tpl');
}

/** Whether a version is of the Legacy line (the original PHPNuxBill), which ended before 2025.11 */
function community_legacy($version)
{
    return version_compare(ltrim($version, 'vV'), '2025.11', '<');
}

/**
 * An answer from GitHub, made into what the page shows by $read. GitHub allows few anonymous requests an hour, so it is kept for ten
 * minutes; when GitHub cannot be reached the last answer is used, or an empty list.
 *
 * @param callable $read gets the decoded answer and returns the list to keep
 */
function community_github($name, $url, callable $read)
{
    global $CACHE_PATH;
    $file = (isset($CACHE_PATH) ? $CACHE_PATH : __DIR__ . '/../cache') . '/rollback_' . preg_replace('/[^A-Za-z0-9_-]/', '', $name) . '.json';
    $kept = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (is_array($kept) && time() - filemtime($file) < 600) {
        return $kept;
    }
    $raw = json_decode((string) Http::getData($url, ['User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:125.0) Gecko/20100101 Firefox/125.0'], 3000, 15000, $error, $status), true);
    if ($error !== '' || $status < 200 || $status > 299 || !is_array($raw)) {
        return is_array($kept) ? $kept : [];
    }
    $out = $read($raw); // an empty list is an answer too, and is kept as one
    @file_put_contents($file, json_encode($out));
    return $out;
}

/**
 * The published releases, newest version first
 *
 * @return array of [tag, name, date, notes, pre (a pre-release), legacy, order (against the installed version: -1 older, 0 the same, 1 newer)]
 */
function community_releases($current)
{
    $list = community_github('releases', 'https://api.github.com/repos/hotspotbilling/phpnuxbill/releases?per_page=100', function ($raw) {
        $out = [];
        foreach ($raw as $r) {
            // the tag goes into the download address: only the characters the updater accepts there
            if (!is_array($r) || !empty($r['draft']) || !preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.-]*$/', (string) ($r['tag_name'] ?? '')) || strpos($r['tag_name'], '..') !== false) {
                continue;
            }
            $notes = str_replace("\r", '', (string) ($r['body'] ?? ''));
            $out[] = [
                'tag' => $r['tag_name'],
                'name' => trim((string) ($r['name'] ?? '')) ?: $r['tag_name'],
                'date' => str_replace(['Z', 'T'], ['', ' '], (string) ($r['published_at'] ?? '')),
                // shown as plain text: without the marks of the headings and bold words
                'notes' => trim(preg_replace(['/^#+\s*/m', '/\*\*(.+?)\*\*/', '/^\* /m'], ['', '$1', '- '], $notes)),
                'pre' => !empty($r['prerelease']),
            ];
        }
        return $out;
    });
    foreach ($list as &$r) {
        $r['legacy'] = community_legacy($r['tag']);
        $r['order'] = version_compare(ltrim($r['tag'], 'vV'), $current);
    }
    unset($r);
    usort($list, fn($a, $b) => version_compare(ltrim($b['tag'], 'vV'), ltrim($a['tag'], 'vV')));
    return $list;
}

/** The version the master branch holds now, or '' when it could not be read */
function community_master_version()
{
    $v = community_github('master_version', 'https://raw.githubusercontent.com/hotspotbilling/phpnuxbill/master/version.json',
        fn($raw) => is_string($raw['version'] ?? null) ? ['version' => trim($raw['version'])] : []);
    return (string) ($v['version'] ?? '');
}

/**
 * The latest commits of a branch of the official repository, ready to show
 *
 * @return array of [sha, short, date, subject, body, author]
 */
function community_commits($branch)
{
    return community_github($branch, 'https://api.github.com/repos/hotspotbilling/phpnuxbill/commits?sha=' . rawurlencode($branch) . '&per_page=100', function ($raw) {
        $out = [];
        foreach ($raw as $c) {
            if (!is_array($c) || empty($c['sha']) || !preg_match('/^[0-9a-f]{7,40}$/', $c['sha']) || empty($c['commit']['message'])) {
                continue;
            }
            $lines = preg_split('/\R/', trim($c['commit']['message']), 2);
            $out[] = [
                'sha' => $c['sha'],
                'short' => substr($c['sha'], 0, 7),
                'date' => str_replace(['Z', 'T'], ['', ' '], (string) ($c['commit']['author']['date'] ?? '')),
                'subject' => trim($lines[0]),
                'body' => trim($lines[1] ?? ''),
                'author' => (string) ($c['commit']['author']['name'] ?? ''),
            ];
        }
        return $out;
    });
}
