<?php
session_start([
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
]);
// step5 performs destructive file operations and was previously reachable by
// anyone at any time. Require the one-time token issued by step4.php in this
// same browser session, and consume it on success so it cannot be replayed.
// (Must run before any output, hence at the very top of the file.)
$expectedInstallToken = (string)($_SESSION['install_token'] ?? '');
$providedInstallToken = (string)($_POST['install_token'] ?? '');
if ($expectedInstallToken === '' || $providedInstallToken === '' || !hash_equals($expectedInstallToken, $providedInstallToken)) {
    http_response_code(403);
    exit('This installer step is no longer available. If the installation already completed, delete the install/ directory.');
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <title>PHPNuxBill Installer</title>
    <link rel="shortcut icon" type="image/x-icon" href="img/favicon.ico">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <!--[if lt IE 9]>
    <script src="http://html5shim.googlecode.com/svn/trunk/html5.js"></script>
    <![endif]-->

    <link type='text/css' href='css/style.css' rel='stylesheet' />
    <link type='text/css' href="css/bootstrap.min.css" rel="stylesheet">
</head>
<?php
$sourceDir = __DIR__ . '/../pages_template';
$targetDir = __DIR__ . '/../pages';
$generatedAdminPassword = null;
$installError = null;

function copyDir($src, $dst) {
    $dir = opendir($src);
    if (!$dir) {
        throw new Exception("Cannot open directory: $src");
    }

    if (!file_exists($dst)) {
        if (!mkdir($dst, 0777, true)) {
            throw new Exception("Failed to create directory: $dst");
        }
    }

    while (false !== ($file = readdir($dir))) {
        if (($file != '.') && ($file != '..')) {
            if (is_dir($src . '/' . $file)) {
                copyDir($src . '/' . $file, $dst . '/' . $file);
            } else {
                if (!copy($src . '/' . $file, $dst . '/' . $file)) {
                    throw new Exception("Failed to copy $src/$file to $dst/$file");
                }
            }
        }
    }
    closedir($dir);
}

function removeDir($dir) {
    if (!is_dir($dir)) return;
    $objects = scandir($dir);
    foreach ($objects as $object) {
        if ($object == '.' || $object == '..') continue;
        if (is_dir($dir . '/' . $object))
            removeDir($dir . '/' . $object);
        else
            if (!unlink($dir . '/' . $object)) {
                throw new Exception("Failed to delete file: $dir/$object");
            }
    }
    if (!rmdir($dir)) {
        throw new Exception("Failed to remove directory: $dir");
    }
}

try {
    if (!file_exists($sourceDir)) {
        throw new Exception("Source directory does not exist.");
    }

    copyDir($sourceDir, $targetDir);
    removeDir($sourceDir);

    // Consume the one-time token so this step cannot be re-run.
    $_SESSION['install_token'] = '';
    unset($_SESSION['install_token']);

    // Destroy the publicly-known seeded credential (admin/admin, SHA-1 in
    // install/phpnuxbill.sql): if the default hash is still in place, replace
    // it with a random password shown once below and force its use at login.
    $configFile = __DIR__ . '/../config.php';
    if (file_exists($configFile)) {
        include $configFile;
        if (empty($db_pass) && !empty($db_password)) {
            $db_pass = $db_password;
        }
        $dbh = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $stmt = $dbh->prepare("SELECT id, password FROM tbl_users WHERE username = 'admin' ORDER BY id ASC LIMIT 1");
        $stmt->execute();
        $adminRow = $stmt->fetch(PDO::FETCH_ASSOC);
        $defaultAdminHash = 'd033e22ae348aeb5660fc2140aec35850c4da997'; // sha1('admin') seeded in phpnuxbill.sql
        if ($adminRow !== false && hash_equals($defaultAdminHash, strtolower((string)$adminRow['password']))) {
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
            $generatedAdminPassword = '';
            for ($i = 0; $i < 16; $i++) {
                $generatedAdminPassword .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $upd = $dbh->prepare("UPDATE tbl_users SET password = ?, login_token = '' WHERE id = ?");
            $upd->execute([password_hash($generatedAdminPassword, PASSWORD_DEFAULT), $adminRow['id']]);
        }
    }

} catch (Exception $e) {
    $installError = $e->getMessage();
    echo 'Error: ', htmlspecialchars($e->getMessage(), ENT_QUOTES), "\n";
} catch (Throwable $e) {
    $installError = $e->getMessage();
    echo 'Error: ', htmlspecialchars($e->getMessage(), ENT_QUOTES), "\n";
}
?>
<body style='background-color: #FBFBFB;'>
    <div id='main-container'>
        <img src="img/logo.png" class="img-responsive" alt="Logo" />
        <hr>
        <div class="span12">
            <h4> PHPNuxBill Installer </h4>
            <p>
                <strong>Congratulations!</strong><br>
                You have just install PHPNuxBill !<br><br>
                <span class="text-danger">But wait!!<br>
                    <ol>
                        <li>Don't forget to rename folder <b>pages_example</b> to <b>pages</b>.<br>
                            if it not yet renamed</li>
                        <li>Activate <a href="https://github.com/hotspotbilling/phpnuxbill/wiki/Cron-Jobs" target="_blank">Cronjob</a> for Expired and Reminder.</li>
                        <li>Check <a href="https://github.com/hotspotbilling/phpnuxbill/wiki/How-It-Works---Cara-kerja" target="_blank">how PHPNuxbill Works</a></li>
                        <li><a href="https://github.com/hotspotbilling/phpnuxbill/wiki#login-page-mikrotik" target="_blank">how to link Mikrotik Login to PHPNuxBill</a></li>
                        <li>or use <a href="https://github.com/hotspotbilling/phpnuxbill-mikrotik-login-template" target="_blank">Mikrotik Login Template for PHPNuxBill</a></li>
                    </ol>
                </span><br><br>
                To Login Admin Portal:<br>
                Use this link -
                <?php
                $cururl = (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $_SERVER['SERVER_PORT'] == 443) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
                $appurl = str_replace('/install/step5.php', '', $cururl);
                $appurl = str_replace('/system', '', $appurl);
                echo '<a href="' . $appurl . '/admin">' . $appurl . '/admin</a>';
                ?>
                <br>
                Username: admin<br>
                <?php if ($generatedAdminPassword) { ?>
                    Password: <strong><?= htmlspecialchars($generatedAdminPassword, ENT_QUOTES) ?></strong>
                    (randomly generated because the public default password was still in use —
                    save it now, log in, and change it immediately)
                <?php } else { ?>
                    Password: <strong>you must change the default password now</strong>
                    (if it is still the public default <code>admin</code>, change it immediately after login)
                <?php } ?>
                <br>
                For security, Delete the <b>install</b> directory inside system folder.
            </p>
        </div>
    </div>
    <div class="footer">Copyright &copy; 2021 PHPNuxBill. All Rights Reserved<br /><br /></div>
</body>

</html>