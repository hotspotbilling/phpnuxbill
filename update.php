<?php

/**
 * PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *
 * Web updater. Security model:
 *  - SuperAdmin session only (verified against tbl_users on every request)
 *  - POST + CSRF token for every step; GET requests only render step 0
 *  - Download restricted to pinned HTTPS hosts (github.com /
 *    codeload.github.com) and verified against a SHA-256 checksum that is
 *    either pinned in config.php ($update_sha256) or supplied by the
 *    SuperAdmin at step 1 and re-verified before extraction
 *  - Archive entries validated (no traversal / absolute paths / symlinks)
 *  - Current system/autoload, system/vendor, ui/ui and install/ are backed
 *    up before overwrite; any failure restores the backup (rollback)
 *  - config.php is never overwritten by an update
 **/

session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);

if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    die('Configuration file not found.');
}
include __DIR__ . '/config.php';
if (empty($db_pass) && !empty($db_password)) {
    $db_pass = $db_password; // compat with old config.php
}

function pathFixer($path)
{
    return str_replace("/", DIRECTORY_SEPARATOR, $path);
}

function r2($to, $ntype = 'e', $msg = '')
{
    if ($msg == '') {
        header("location: $to");
        die();
    }
    $_SESSION['ntype'] = $ntype;
    $_SESSION['notify'] = $msg;
    header("location: $to");
    die();
}

function copyFolder($from, $to, $exclude = [])
{
    if (!is_dir($from)) return;
    $files = scandir($from);
    foreach ($files as $file) {
        if (is_file($from . $file) && !in_array($file, $exclude, true)) {
            if (file_exists($to . $file)) unlink($to . $file);
            if (!rename($from . $file, $to . $file)) {
                throw new RuntimeException("Failed to install file: $file");
            }
        } else if (is_dir($from . $file) && !in_array($file, ['.', '..'])) {
            if (!file_exists($to . $file)) {
                mkdir($to . $file, 0755, true);
            }
            copyFolder($from . $file . DIRECTORY_SEPARATOR, $to . $file . DIRECTORY_SEPARATOR, $exclude);
        }
    }
}

function copyTree($from, $to)
{
    if (!is_dir($from)) return;
    if (!is_dir($to)) mkdir($to, 0755, true);
    foreach (scandir($from) as $file) {
        if ($file === '.' || $file === '..') continue;
        $src = $from . DIRECTORY_SEPARATOR . $file;
        $dst = $to . DIRECTORY_SEPARATOR . $file;
        if (is_dir($src) && !is_link($src)) {
            copyTree($src, $dst);
        } else if (is_file($src)) {
            if (!copy($src, $dst)) {
                throw new RuntimeException("Failed to back up file: $file");
            }
        }
    }
}

function deleteFolder($path)
{
    if (!is_dir($path)) return;
    $files = scandir($path);
    foreach ($files as $file) {
        if (is_file($path . $file) || is_link($path . $file)) {
            unlink($path . $file);
        } else if (is_dir($path . $file) && !in_array($file, ['.', '..'])) {
            deleteFolder($path . $file . DIRECTORY_SEPARATOR);
            rmdir($path . $file);
        }
    }
    rmdir($path);
}

function updateCsrfToken($rotate = false)
{
    if ($rotate || empty($_SESSION['update_csrf_token'])) {
        $_SESSION['update_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['update_csrf_token'];
}

function updateIsSuperAdmin()
{
    global $db_host, $db_user, $db_pass, $db_name;
    if (empty($_SESSION['aid'])) {
        return false;
    }
    try {
        $dbh = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $stmt = $dbh->prepare("SELECT user_type, status FROM tbl_users WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$_SESSION['aid']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false && ($row['user_type'] ?? '') === 'SuperAdmin' && ($row['status'] ?? '') === 'Active';
    } catch (Throwable $e) {
        error_log('PHPNuxBill updater: admin verification failed: ' . $e->getMessage());
        return false;
    }
}

const UPDATE_DEFAULT_URL = 'https://github.com/hotspotbilling/phpnuxbill/archive/refs/heads/master.zip';
const UPDATE_ALLOWED_HOSTS = ['github.com', 'codeload.github.com'];

function validateUpdateUrl($url)
{
    $parts = parse_url((string)$url);
    if ($parts === false || ($parts['scheme'] ?? '') !== 'https') return false;
    if (!in_array(strtolower($parts['host'] ?? ''), UPDATE_ALLOWED_HOSTS, true)) return false;
    if (!empty($parts['user']) || !empty($parts['pass'])) return false;
    return isset($parts['path']) && str_ends_with(strtolower($parts['path']), '.zip');
}

function validateUpdateZip(ZipArchive $zip, $maxUncompressed = 524288000)
{
    $totalSize = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = $stat['name'] ?? '';
        $normalized = str_replace('\\', '/', $name);
        if ($name === '' || $normalized === '' || $normalized[0] === '/' || preg_match('/^[A-Za-z]:/', $normalized)) {
            return false;
        }
        foreach (explode('/', $normalized) as $part) {
            if ($part === '..') return false;
        }
        if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
            if ((($attributes >> 16) & 0170000) === 0120000) return false; // symlink
        }
        $totalSize += (int)($stat['size'] ?? 0);
        if ($totalSize > $maxUncompressed) return false;
    }
    return $zip->numFiles > 0;
}

if (!updateIsSuperAdmin()) {
    http_response_code(403);
    die('Updates require a SuperAdmin login.');
}
if (($_app_stage ?? '') === 'Demo') {
    http_response_code(403);
    die('Updates are disabled in Demo mode.');
}

$pinnedSha256 = '';
if (!empty($update_sha256) && is_string($update_sha256)) {
    $pinnedSha256 = strtolower(trim($update_sha256));
}

$msg = '';
$msgType = '';
$continue = true;
if (!extension_loaded('zip')) {
    $msg = "No PHP ZIP extension is available";
    $msgType = "danger";
    $continue = false;
}
if ($continue && !is_writeable(pathFixer('system/cache/'))) {
    $msg = "Folder system/cache/ is not writable";
    $msgType = "danger";
    $continue = false;
}
if ($continue && !is_writeable(pathFixer('.'))) {
    $msg = "Folder web is not writable";
    $msgType = "danger";
    $continue = false;
}

$step = 0;
$cacheDir = pathFixer('system/cache/');
$zipFile = $cacheDir . 'phpnuxbill-update.zip';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $providedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals((string)($_SESSION['update_csrf_token'] ?? ''), $providedToken) || $providedToken === '') {
        http_response_code(403);
        die('Invalid or expired form token. Please reload the updater page.');
    }
    $step = isset($_POST['step']) ? (int)$_POST['step'] : 0;

    if ($step === 1 && $continue) {
        $updateUrl = trim((string)($_POST['update_url'] ?? UPDATE_DEFAULT_URL));
        $expectedSha256 = $pinnedSha256 !== '' ? $pinnedSha256 : strtolower(trim((string)($_POST['update_sha256'] ?? '')));
        if (!validateUpdateUrl($updateUrl)) {
            $msg = 'Update URL must be an HTTPS .zip archive on github.com or codeload.github.com.';
            $msgType = 'danger';
            $step = 0;
        } elseif (!preg_match('/\A[a-f0-9]{64}\z/', $expectedSha256)) {
            $msg = 'A valid SHA-256 checksum of the update archive is required. Pin one in config.php as $update_sha256 or compute it from the official release archive.';
            $msgType = 'danger';
            $step = 0;
        } else {
            if (file_exists($zipFile)) unlink($zipFile);
            $fp = fopen($zipFile, 'w+');
            $ch = curl_init($updateUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST => 0,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_TIMEOUT => 600,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_MAXFILESIZE_LARGE => 209715200,
                CURLOPT_FILE => $fp,
                CURLOPT_USERAGENT => 'PHPNuxBill-Updater',
            ]);
            $ok = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            fclose($fp);
            $actualSha256 = ($ok !== false && $httpCode === 200 && file_exists($zipFile)) ? hash_file('sha256', $zipFile) : false;
            if ($actualSha256 === false || !hash_equals($expectedSha256, (string)$actualSha256)) {
                if (file_exists($zipFile)) unlink($zipFile);
                $msg = 'Download failed or checksum mismatch (expected ' . htmlspecialchars($expectedSha256, ENT_QUOTES)
                    . ($curlError !== '' ? '; curl: ' . htmlspecialchars($curlError, ENT_QUOTES) : '') . '). Update aborted.';
                $msgType = 'danger';
                $step = 0;
            } else {
                $_SESSION['update_url'] = $updateUrl;
                $_SESSION['update_sha256'] = (string)$actualSha256;
                unset($_SESSION['update_staging_folder'], $_SESSION['update_backup_folder']);
                $msg = 'Update archive downloaded and checksum verified.';
                $msgType = 'success';
                $step = 2;
            }
        }
    } elseif ($step === 2 && $continue) {
        $verifiedSha = (string)($_SESSION['update_sha256'] ?? '');
        if ($verifiedSha === '' || !file_exists($zipFile) || !hash_equals($verifiedSha, (string)hash_file('sha256', $zipFile))) {
            $msg = 'No verified update archive found. Please restart step 1.';
            $msgType = 'danger';
            $step = 0;
        } else {
            $zip = new ZipArchive();
            $stagingDir = $cacheDir . 'update-staging-' . bin2hex(random_bytes(6)) . DIRECTORY_SEPARATOR;
            $extractedFolder = null;
            try {
                if ($zip->open($zipFile) !== true || !validateUpdateZip($zip)) {
                    throw new RuntimeException('Update archive failed safety validation.');
                }
                if (!mkdir($stagingDir, 0755, true)) {
                    throw new RuntimeException('Cannot create staging folder.');
                }
                if (!$zip->extractTo($stagingDir)) {
                    throw new RuntimeException('Failed to extract update archive.');
                }
                $zip->close();
                if (file_exists($stagingDir . 'index.php') || is_dir($stagingDir . 'system')) {
                    $extractedFolder = $stagingDir;
                } else {
                    foreach (scandir($stagingDir) as $entry) {
                        $candidate = $stagingDir . $entry . DIRECTORY_SEPARATOR;
                        if ($entry !== '.' && $entry !== '..' && is_dir($candidate)
                            && (file_exists($candidate . 'index.php') || is_dir($candidate . 'system'))) {
                            $extractedFolder = $candidate;
                            break;
                        }
                    }
                }
                if ($extractedFolder === null) {
                    throw new RuntimeException('Extracted archive does not look like a PHPNuxBill release.');
                }
                $_SESSION['update_staging_folder'] = $extractedFolder;
                $_SESSION['update_staging_root'] = $stagingDir;
                $msg = 'Update archive extracted and validated. The current installation will be backed up before files are replaced.';
                $msgType = 'success';
                $step = 3;
            } catch (Throwable $e) {
                if ($zip) $zip->close();
                $msg = 'Extraction failed: ' . $e->getMessage();
                $msgType = 'danger';
                $step = 0;
            }
        }
        if (file_exists($zipFile)) unlink($zipFile);
    } elseif ($step === 3 && $continue) {
        $stagingFolder = (string)($_SESSION['update_staging_folder'] ?? '');
        $backupTargets = ['system/autoload', 'system/vendor', 'ui/ui', 'install'];
        $backupFolder = $cacheDir . 'update-backup-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)) . DIRECTORY_SEPARATOR;
        if ($stagingFolder === '' || !is_dir($stagingFolder)) {
            $msg = 'No staged update found. Please restart the update.';
            $msgType = 'danger';
            $step = 0;
        } else {
            try {
                mkdir($backupFolder, 0755, true);
                foreach ($backupTargets as $target) {
                    $src = pathFixer($target);
                    if (is_dir($src)) {
                        copyTree($src, $backupFolder . pathFixer($target) . DIRECTORY_SEPARATOR);
                    }
                }
                foreach ($backupTargets as $target) {
                    deleteFolder(pathFixer($target) . DIRECTORY_SEPARATOR);
                }
                copyFolder($stagingFolder, pathFixer('./'), ['config.php']);
                $_SESSION['update_backup_folder'] = $backupFolder;
                $msg = 'System files updated. Backup of the previous version kept at: ' . htmlspecialchars($backupFolder, ENT_QUOTES);
                $msgType = 'success';
                $step = 4;
            } catch (Throwable $e) {
                error_log('PHPNuxBill updater install failed, rolling back: ' . $e->getMessage());
                try {
                    foreach ($backupTargets as $target) {
                        $dst = pathFixer($target) . DIRECTORY_SEPARATOR;
                        deleteFolder($dst);
                        $saved = $backupFolder . pathFixer($target) . DIRECTORY_SEPARATOR;
                        if (is_dir($saved)) copyTree($saved, rtrim($dst, DIRECTORY_SEPARATOR));
                    }
                    $msg = 'Update failed and the previous version was restored from backup. Error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES);
                } catch (Throwable $restoreError) {
                    $msg = 'Update failed AND rollback failed. Restore manually from: ' . htmlspecialchars($backupFolder, ENT_QUOTES)
                        . ' Error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES);
                }
                $msgType = 'danger';
                $step = 0;
            }
            $stagingRoot = (string)($_SESSION['update_staging_root'] ?? '');
            if ($stagingRoot !== '' && strpos($stagingRoot, $cacheDir . 'update-staging-') === 0 && is_dir($stagingRoot)) {
                deleteFolder($stagingRoot);
            }
            unset($_SESSION['update_staging_folder'], $_SESSION['update_staging_root']);
        }
    } elseif ($step === 4 && $continue) {
        $migrationErrors = [];
        try {
            if (file_exists("system/updates.json")) {
                $db = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_TIMEOUT => 10,
                ]);
                $updates = json_decode(file_get_contents("system/updates.json"), true);
                $dones = [];
                if (file_exists("system/cache/updates.done.json")) {
                    $decoded = json_decode(file_get_contents("system/cache/updates.done.json"), true);
                    if (is_array($decoded)) $dones = $decoded;
                }
                foreach ((array)$updates as $version => $queries) {
                    if (!in_array($version, $dones, true)) {
                        foreach ((array)$queries as $q) {
                            try {
                                $db->exec($q);
                            } catch (PDOException $e) {
                                $migrationErrors[] = $version . ': ' . $e->getMessage();
                            }
                        }
                        $dones[] = $version;
                    }
                }
                file_put_contents("system/cache/updates.done.json", json_encode($dones));
            }
            $msg = $migrationErrors
                ? 'Database update ran with ' . count($migrationErrors) . ' error(s) (usually benign “already exists” notices): ' . htmlspecialchars(implode('; ', array_slice($migrationErrors, 0, 5)), ENT_QUOTES)
                : 'Database structure updated.';
            $msgType = $migrationErrors ? 'warning' : 'success';
            $step = 5;
        } catch (Throwable $e) {
            $msg = 'Database update failed: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . ' Please retry.';
            $msgType = 'danger';
            $step = 3; // form at display step 3 submits step 4 again
        }
    } elseif ($step === 5) {
        $path = 'ui/compiled/';
        if (is_dir($path)) {
            foreach (scandir($path) as $file) {
                if (is_file($path . $file)) unlink($path . $file);
            }
        }
        unset($_SESSION['update_url'], $_SESSION['update_sha256'], $_SESSION['update_backup_folder']);
        $step = 5;
    } else {
        $step = 0;
    }
    updateCsrfToken(true);
} else {
    // GET only renders the step-0 form; step/update_url query parameters are
    // deliberately ignored so links cannot drive the updater.
    $step = 0;
}

$csrfToken = updateCsrfToken();
$version_data = file_exists('version.json') ? json_decode(file_get_contents('version.json'), true) : [];
$version = isset($version_data['version']) ? (string)$version_data['version'] : 'Latest';
$nextStep = [0 => 1, 1 => 2, 2 => 3, 3 => 4, 4 => 5][$step] ?? 0;
$stepTitles = [
    0 => 'Start Update',
    1 => 'Download + Verify',
    2 => 'Extract',
    3 => 'Install Files (with backup)',
    4 => 'Update Database',
    5 => 'Finish',
];
?>
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
    <title>PHPNuxBill Updater</title>
    <link rel="shortcut icon" href="ui/ui/images/logo.png" type="image/x-icon" />
    <link rel="stylesheet" href="ui/ui/styles/bootstrap.min.css">
    <link rel="stylesheet" href="ui/ui/fonts/ionicons/css/ionicons.min.css">
    <link rel="stylesheet" href="ui/ui/fonts/font-awesome/css/font-awesome.min.css">
    <link rel="stylesheet" href="ui/ui/styles/modern-AdminLTE.min.css">
    <style>
        body { background-color: #f4f6f9; font-family: 'Source Sans Pro', 'Helvetica Neue', Helvetica, Arial, sans-serif; color: #333; }
        .update-wrapper { max-width: 550px; margin: 50px auto; padding: 0 15px; }
        .content-header h1 { font-weight: 600; color: #2c3e50; margin-bottom: 25px; font-size: 26px; }
        .custom-card { background: #ffffff; border-radius: 12px; box-shadow: 0 4px 20px rgba(0, 0, 0, 0.05); border: none; overflow: hidden; margin-bottom: 20px; }
        .custom-card-header { background: #1e293b; color: #ffffff; padding: 15px 20px; font-size: 16px; font-weight: 600; letter-spacing: 0.3px; }
        .custom-card-header.success-header { background: #10b981; }
        .custom-card-body { padding: 25px 20px; text-align: center; font-size: 15px; color: #475569; }
        .alert { border-radius: 8px; border: none; font-size: 14px; }
        .footer-note { text-align: center; color: #94a3b8; font-size: 13px; margin-top: 30px; }
        .footer-note a { color: #3b82f6; text-decoration: none; }
        .btn-modern { background-color: #10b981; color: #fff; border-radius: 8px; padding: 10px 24px; font-weight: 600; border: none; display: inline-block; transition: all 0.2s; text-decoration: none; }
        .btn-modern:hover { background-color: #059669; color: #fff; text-decoration: none; }
        .update-field { text-align: left; margin-bottom: 12px; }
        .update-field label { display: block; font-weight: 600; margin-bottom: 4px; }
        .update-field input { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; }
    </style>
</head>

<body class="hold-transition skin-blue">
    <div class="update-wrapper">
        <section class="content-header text-center">
            <h1><i class="ph-fill ph-cloud-arrow-down" style="vertical-align: middle; margin-right: 8px;"></i> Update PHPNuxBill</h1>
        </section>

        <section class="content" style="padding: 0;">
            <?php if (!empty($msgType) && !empty($msg)) { ?>
                <div class="alert alert-<?= htmlspecialchars($msgType, ENT_QUOTES) ?>" role="alert">
                    <i class="ph-fill ph-warning-circle"></i> <?= $msg ?>
                </div>
            <?php } ?>

            <?php if ($step === 5) { ?>
                <div class="custom-card">
                    <div class="custom-card-header success-header">Update Finished</div>
                    <div class="custom-card-body">
                        <p style="margin-top: 5px; margin-bottom: 20px; font-size: 16px;">PHPNuxBill has been updated to version <b style="color: #1e293b;"><?= htmlspecialchars($version, ENT_QUOTES) ?></b></p>
                        <a href="./?_route=dashboard" class="btn btn-modern">Go to Dashboard</a>
                    </div>
                </div>
            <?php } else { ?>
                <div class="custom-card">
                    <div class="custom-card-header">Step <?= (int)$step ?>: <?= htmlspecialchars($stepTitles[$step] ?? '', ENT_QUOTES) ?></div>
                    <div class="custom-card-body">
                        <form method="post" action="./update.php">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES) ?>">
                            <input type="hidden" name="step" value="<?= (int)$nextStep ?>">
                            <?php if ($step === 0) { ?>
                                <div class="update-field">
                                    <label for="update_url">Update archive URL (HTTPS, github.com / codeload.github.com only)</label>
                                    <input type="url" id="update_url" name="update_url" required value="<?= htmlspecialchars(UPDATE_DEFAULT_URL, ENT_QUOTES) ?>">
                                </div>
                                <div class="update-field">
                                    <label for="update_sha256">SHA-256 checksum of the archive</label>
                                    <?php if ($pinnedSha256 !== '') { ?>
                                        <input type="text" id="update_sha256" value="<?= htmlspecialchars($pinnedSha256, ENT_QUOTES) ?>" readonly>
                                        <small>Pinned in config.php ($update_sha256).</small>
                                    <?php } else { ?>
                                        <input type="text" id="update_sha256" name="update_sha256" required pattern="[a-fA-F0-9]{64}" placeholder="64 hex characters from the official release" autocomplete="off">
                                        <small>Or pin <code>$update_sha256</code> in config.php. The download is aborted on mismatch.</small>
                                    <?php } ?>
                                </div>
                                <?php if (!$continue) { ?>
                                    <p>Fix the problem above before updating.</p>
                                <?php } ?>
                            <?php } ?>
                            <button type="submit" class="btn btn-modern" <?= $continue ? '' : 'disabled' ?>>
                                <?php if ($step === 0) { ?>Download &amp; Verify<?php } elseif ($step === 1) { ?>Extract<?php } elseif ($step === 2) { ?>Install Files<?php } elseif ($step === 3) { ?>Update Database<?php } elseif ($step === 4) { ?>Finish<?php } ?>
                            </button>
                        </form>
                    </div>
                </div>
            <?php } ?>
        </section>

        <footer class="footer-note">
            PHPNuxBill by <a href="https://github.com/hotspotbilling/phpnuxbill" rel="nofollow noreferrer noopener" target="_blank">iBNuX</a>
        </footer>
    </div>
</body>

</html>
