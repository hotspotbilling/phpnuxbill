<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

_admin();
$ui->assign('_title', 'Plugin Manager');
$ui->assign('_system_menu', 'settings');

$plugin_repository = 'https://hotspotbilling.github.io/Plugin-Repository/repository.json';

$action = $routes['1'];
$ui->assign('_admin', $admin);
$csrfToken = Csrf::generateAndStoreToken();
$ui->assign('csrf_token', $csrfToken);

function plugin_installer_disabled()
{
    global $config, $disable_plugin_installer;
    return !empty($disable_plugin_installer) || ($config['disable_plugin_installer'] ?? 'no') === 'yes';
}

function validate_plugin_zip(ZipArchive $zip, $maxUncompressed = 104857600)
{
    $totalSize = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = $stat['name'] ?? '';
        $normalized = str_replace('\\', '/', $name);
        if ($name === '' || $normalized[0] === '/' || preg_match('/^[A-Za-z]:/', $normalized)) {
            return false;
        }
        foreach (explode('/', $normalized) as $part) {
            if ($part === '..') {
                return false;
            }
        }
        $attributes = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
            if ((($attributes >> 16) & 0170000) === 0120000) {
                return false;
            }
        }
        $totalSize += (int) ($stat['size'] ?? 0);
        if ($totalSize > $maxUncompressed) {
            return false;
        }
    }
    return $zip->numFiles > 0;
}

function open_validated_plugin_zip($file)
{
    $zip = new ZipArchive();
    if ($zip->open($file) !== true || !validate_plugin_zip($zip)) {
        if ($zip->status === ZipArchive::ER_OK) {
            $zip->close();
        }
        return false;
    }
    return $zip;
}

function plugin_download_allowed($url)
{
    global $config;
    $allowed = array_filter(array_map('trim', explode(',', $config['plugin_download_hosts'] ?? 'github.com,codeload.github.com')));
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return parse_url($url, PHP_URL_SCHEME) === 'https' && in_array($host, $allowed, true);
}

function download_plugin_archive($url, $file)
{
    if (!plugin_download_allowed($url)) {
        return false;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_MAXFILESIZE => 50 * 1024 * 1024,
    ]);
    $data = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $effectiveUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    if ($data === false || $status < 200 || $status >= 300 || strlen($data) > 50 * 1024 * 1024 || !plugin_download_allowed($effectiveUrl)) {
        return false;
    }
    return file_put_contents($file, $data) !== false;
}


if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
    _alert(Lang::T('You do not have permission to access this page'), 'danger', "dashboard");
}

$cache = $CACHE_PATH . File::pathFixer('/plugin_repository.json');
if (file_exists($cache) && time() - filemtime($cache) < (24 * 60 * 60)) {
    $txt = file_get_contents($cache);
    $json = json_decode($txt, true);
    if (empty($json['plugins']) && empty($json['payment_gateway'])) {
        unlink($cache);
        r2(getUrl('pluginmanager'));
    }
} else {
    $data = Http::getData($plugin_repository);
    file_put_contents($cache, $data);
    $json = json_decode($data, true);
}
switch ($action) {
    case 'refresh':
        if (file_exists($cache))
            unlink($cache);
        r2(getUrl('pluginmanager'), 's', 'Refresh success');
        break;
    case 'dlinstall':
        if (plugin_installer_disabled()) {
            r2(getUrl('pluginmanager'), 'e', 'Plugin installation is disabled by configuration');
        }
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('pluginmanager'), 'e', Lang::T('Invalid or Expired CSRF Token'));
        }
        if ($_app_stage == 'Demo') {
            r2(getUrl('pluginmanager'), 'e', 'Demo Mode cannot install as it Security risk');
        }
        if (!is_writeable($CACHE_PATH)) {
            r2(getUrl('pluginmanager'), 'e', 'Folder cache/ is not writable');
        }
        if (!is_writeable($PLUGIN_PATH)) {
            r2(getUrl('pluginmanager'), 'e', 'Folder plugin/ is not writable');
        }
        if (!is_writeable($DEVICE_PATH)) {
            r2(getUrl('pluginmanager'), 'e', 'Folder devices/ is not writable');
        }
        if (!is_writeable($UI_PATH . DIRECTORY_SEPARATOR . 'themes')) {
            r2(getUrl('pluginmanager'), 'e', 'Folder themes/ is not writable');
        }
        $cache = $CACHE_PATH . DIRECTORY_SEPARATOR . 'installer' . DIRECTORY_SEPARATOR;
        if (!file_exists($cache)) {
            mkdir($cache);
        }
        if (!empty($_FILES['zip_plugin']['tmp_name']) && ($_FILES['zip_plugin']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && $_FILES['zip_plugin']['size'] <= 50 * 1024 * 1024 && is_uploaded_file($_FILES['zip_plugin']['tmp_name'])) {
            $zip = open_validated_plugin_zip($_FILES['zip_plugin']['tmp_name']);
            if (!$zip || !$zip->extractTo($cache)) {
                if ($zip) { $zip->close(); }
                r2(getUrl('pluginmanager'), 'e', 'Invalid or unsafe plugin ZIP archive');
            }
            $zip->close();
            $plugin = basename($_FILES['zip_plugin']['name']);
            unlink($_FILES['zip_plugin']['tmp_name']);
            $success = 0;
            //moving
            if (file_exists($cache . 'plugin')) {
                File::copyFolder($cache . 'plugin' . DIRECTORY_SEPARATOR, $PLUGIN_PATH . DIRECTORY_SEPARATOR);
                $success++;
            }
            if (file_exists($cache . 'paymentgateway')) {
                File::copyFolder($cache . 'paymentgateway' . DIRECTORY_SEPARATOR, $PAYMENTGATEWAY_PATH . DIRECTORY_SEPARATOR);
                $success++;
            }
            if (file_exists($cache . 'theme')) {
                File::copyFolder($cache . 'theme' . DIRECTORY_SEPARATOR, $UI_PATH . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR);
                $success++;
            }
            if (file_exists($cache . 'device')) {
                File::copyFolder($cache . 'device' . DIRECTORY_SEPARATOR, $DEVICE_PATH . DIRECTORY_SEPARATOR);
                $success++;
            }
            if ($success == 0) {
                File::deleteFolder($cache);
                r2(getUrl('pluginmanager'), 'e', 'Uploaded ZIP has no plugin, paymentgateway, theme or device folder');
            }
            //Cleaning
            File::deleteFolder($cache);
            r2(getUrl('pluginmanager'), 's', 'Installation success');
        } else if (_post('gh_url', '') != '') {
            $ghUrl = _post('gh_url', '');
            if (!empty($config['github_token']) && !empty($config['github_username'])) {
                $ghUrl = str_replace('https://github.com', 'https://' . $config['github_username'] . ':' . $config['github_token'] . '@github.com', $ghUrl);
            }
            $plugin = basename($ghUrl);
            $file = $cache . $plugin . '.zip';
            if (!download_plugin_archive($ghUrl . '/archive/refs/heads/master.zip', $file)) {
                r2(getUrl('pluginmanager'), 'e', 'Plugin archive download failed or source is not allowed');
            }
            $zip = open_validated_plugin_zip($file);
            if (!$zip || !$zip->extractTo($cache)) {
                if ($zip) { $zip->close(); }
                r2(getUrl('pluginmanager'), 'e', 'Invalid or unsafe plugin ZIP archive');
            }
            $zip->close();
            $folder = $cache . DIRECTORY_SEPARATOR . $plugin . '-main' . DIRECTORY_SEPARATOR;
            if (!file_exists($folder)) {
                $folder = $cache . DIRECTORY_SEPARATOR . $plugin . '-master' . DIRECTORY_SEPARATOR;
            }
            $success = 0;
            if (file_exists($folder . 'plugin')) {
                File::copyFolder($folder . 'plugin' . DIRECTORY_SEPARATOR, $PLUGIN_PATH . DIRECTORY_SEPARATOR);
                $success++;
            }
            if (file_exists($folder . 'paymentgateway')) {
                File::copyFolder($folder . 'paymentgateway' . DIRECTORY_SEPARATOR, $PAYMENTGATEWAY_PATH . DIRECTORY_SEPARATOR);
                $success++;
            }
            if (file_exists($folder . 'theme')) {
                File::copyFolder($folder . 'theme' . DIRECTORY_SEPARATOR, $UI_PATH . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR);
                $success++;
            }
            if (file_exists($folder . 'device')) {
                File::copyFolder($folder . 'device' . DIRECTORY_SEPARATOR, $DEVICE_PATH . DIRECTORY_SEPARATOR);
                $success++;
            }
            if ($success == 0) {
                // old plugin and theme using this
                $check = strtolower($ghUrl);
                if (strpos($check, 'plugin') !== false) {
                    File::copyFolder($folder, $PLUGIN_PATH . DIRECTORY_SEPARATOR);
                } else if (strpos($check, 'payment') !== false) {
                    File::copyFolder($folder, $PAYMENTGATEWAY_PATH . DIRECTORY_SEPARATOR);
                } else if (strpos($check, 'theme') !== false) {
                    rename($folder, $UI_PATH . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . $plugin);
                } else if (strpos($check, 'device') !== false) {
                    File::copyFolder($folder, $DEVICE_PATH . DIRECTORY_SEPARATOR);
                }
            }
            File::deleteFolder($cache);
            r2(getUrl('pluginmanager'), 's', 'Installation success');
        } else {
            r2(getUrl('pluginmanager'), 'e', 'Nothing Installed');
        }
        break;
    case 'delete':
        if (plugin_installer_disabled()) {
            r2(getUrl('pluginmanager'), 'e', 'Plugin management is disabled by configuration');
        }
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('pluginmanager'), 'e', Lang::T('Invalid or Expired CSRF Token'));
        }
        if ($_app_stage == 'Demo') {
            r2(getUrl('pluginmanager'), 'e', 'You cannot perform this action in Demo mode');
        }
        if (!is_writeable($CACHE_PATH)) {
            r2(getUrl('pluginmanager'), 'e', 'Folder cache/ is not writable');
        }
        if (!is_writeable($PLUGIN_PATH)) {
            r2(getUrl('pluginmanager'), 'e', 'Folder plugin/ is not writable');
        }
        set_time_limit(-1);
        $tipe = $routes['2'];
        $plugin = $routes['3'];
        if (!is_string($plugin) || !preg_match('/^[A-Za-z0-9._-]+$/', $plugin)) {
            r2(getUrl('pluginmanager'), 'e', 'Invalid plugin identifier');
        }
        $file = $CACHE_PATH . DIRECTORY_SEPARATOR . $plugin . '.zip';
        if (file_exists($file))
            unlink($file);
        if ($tipe == 'plugin') {
            foreach ($json['plugins'] as $plg) {
                if ($plg['id'] == $plugin) {
                    if (!empty($config['github_token']) && !empty($config['github_username'])) {
                        $plg['github'] = str_replace('https://github.com', 'https://' . $config['github_username'] . ':' . $config['github_token'] . '@github.com', $plg['github']);
                    }
                    if (!download_plugin_archive($plg['github'] . '/archive/refs/heads/master.zip', $file)) {
                        r2(getUrl('pluginmanager'), 'e', 'Plugin archive download failed or source is not allowed');
                    }
                    $zip = open_validated_plugin_zip($file);
                    if (!$zip || !$zip->extractTo($CACHE_PATH)) {
                        if ($zip) { $zip->close(); }
                        r2(getUrl('pluginmanager'), 'e', 'Invalid or unsafe plugin ZIP archive');
                    }
                    $zip->close();
                    $folder = $CACHE_PATH . File::pathFixer('/' . $plugin . '-main/');
                    if (!file_exists($folder)) {
                        $folder = $CACHE_PATH . File::pathFixer('/' . $plugin . '-master/');
                    }
                    if (!file_exists($folder)) {
                        r2(getUrl('pluginmanager'), 'e', 'Extracted Folder is unknown');
                    }
                    scanAndRemovePath($folder, $PLUGIN_PATH . DIRECTORY_SEPARATOR);
                    File::deleteFolder($folder);
                    unlink($file);
                    r2(getUrl('pluginmanager'), 's', 'Plugin ' . $plugin . ' has been deleted');
                    break;
                }
            }
            break;
        }
        break;
    case 'install':
        if (plugin_installer_disabled()) {
            r2(getUrl('pluginmanager'), 'e', 'Plugin installation is disabled by configuration');
        }
        if (!Csrf::check(_post('csrf_token'))) {
            r2(getUrl('pluginmanager'), 'e', Lang::T('Invalid or Expired CSRF Token'));
        }
        if ($_app_stage == 'Demo') {
            r2(getUrl('pluginmanager'), 'e', 'You cannot perform this action in Demo mode');
        }
        if (!is_writeable($CACHE_PATH)) {
            r2(getUrl('pluginmanager'), 'e', 'Folder cache/ is not writable');
        }
        if (!is_writeable($PLUGIN_PATH)) {
            r2(getUrl('pluginmanager'), 'e', 'Folder plugin/ is not writable');
        }
        set_time_limit(-1);
        $tipe = $routes['2'];
        $plugin = $routes['3'];
        if (!is_string($plugin) || !preg_match('/^[A-Za-z0-9._-]+$/', $plugin)) {
            r2(getUrl('pluginmanager'), 'e', 'Invalid plugin identifier');
        }
        $file = $CACHE_PATH . DIRECTORY_SEPARATOR . $plugin . '.zip';
        if (file_exists($file))
            unlink($file);
        if ($tipe == 'plugin') {
            foreach ($json['plugins'] as $plg) {
                if ($plg['id'] == $plugin) {
                    if (!empty($config['github_token']) && !empty($config['github_username'])) {
                        $plg['github'] = str_replace('https://github.com', 'https://' . $config['github_username'] . ':' . $config['github_token'] . '@github.com', $plg['github']);
                    }
                    if (!download_plugin_archive($plg['github'] . '/archive/refs/heads/master.zip', $file)) {
                        r2(getUrl('pluginmanager'), 'e', 'Plugin archive download failed or source is not allowed');
                    }
                    $zip = open_validated_plugin_zip($file);
                    if (!$zip || !$zip->extractTo($CACHE_PATH)) {
                        if ($zip) { $zip->close(); }
                        r2(getUrl('pluginmanager'), 'e', 'Invalid or unsafe plugin ZIP archive');
                    }
                    $zip->close();
                    $folder = $CACHE_PATH . File::pathFixer('/' . $plugin . '-main/');
                    if (!file_exists($folder)) {
                        $folder = $CACHE_PATH . File::pathFixer('/' . $plugin . '-master/');
                    }
                    if (!file_exists($folder)) {
                        r2(getUrl('pluginmanager'), 'e', 'Extracted Folder is unknown');
                    }
                    File::copyFolder($folder, $PLUGIN_PATH . DIRECTORY_SEPARATOR, ['README.md', 'LICENSE']);
                    File::deleteFolder($folder);
                    unlink($file);
                    r2(getUrl('pluginmanager'), 's', 'Plugin ' . $plugin . ' has been installed');
                    break;
                }
            }
            break;
        } else if ($tipe == 'payment') {
            foreach ($json['payment_gateway'] as $plg) {
                if ($plg['id'] == $plugin) {
                    if (!empty($config['github_token']) && !empty($config['github_username'])) {
                        $plg['github'] = str_replace('https://github.com', 'https://' . $config['github_username'] . ':' . $config['github_token'] . '@github.com', $plg['github']);
                    }
                    if (!download_plugin_archive($plg['github'] . '/archive/refs/heads/master.zip', $file)) {
                        r2(getUrl('pluginmanager'), 'e', 'Plugin archive download failed or source is not allowed');
                    }
                    $zip = open_validated_plugin_zip($file);
                    if (!$zip || !$zip->extractTo($CACHE_PATH)) {
                        if ($zip) { $zip->close(); }
                        r2(getUrl('pluginmanager'), 'e', 'Invalid or unsafe plugin ZIP archive');
                    }
                    $zip->close();
                    $folder = $CACHE_PATH . File::pathFixer('/' . $plugin . '-main/');
                    if (!file_exists($folder)) {
                        $folder = $CACHE_PATH . File::pathFixer('/' . $plugin . '-master/');
                    }
                    if (!file_exists($folder)) {
                        r2(getUrl('pluginmanager'), 'e', 'Extracted Folder is unknown');
                    }
                    File::copyFolder($folder, $PAYMENTGATEWAY_PATH . DIRECTORY_SEPARATOR, ['README.md', 'LICENSE']);
                    File::deleteFolder($folder);
                    unlink($file);
                    r2(getUrl('paymentgateway'), 's', 'Payment Gateway ' . $plugin . ' has been installed');
                    break;
                }
            }
            break;
        } else if ($tipe == 'device') {
            foreach ($json['devices'] as $d) {
                if ($d['id'] == $plugin) {
                    if (!empty($config['github_token']) && !empty($config['github_username'])) {
                        $d['github'] = str_replace('https://github.com', 'https://' . $config['github_username'] . ':' . $config['github_token'] . '@github.com', $d['github']);
                    }
                    if (!download_plugin_archive($d['github'] . '/archive/refs/heads/master.zip', $file)) {
                        r2(getUrl('pluginmanager'), 'e', 'Plugin archive download failed or source is not allowed');
                    }
                    $zip = open_validated_plugin_zip($file);
                    if (!$zip || !$zip->extractTo($CACHE_PATH)) {
                        if ($zip) { $zip->close(); }
                        r2(getUrl('pluginmanager'), 'e', 'Invalid or unsafe plugin ZIP archive');
                    }
                    $zip->close();
                    $folder = $CACHE_PATH . File::pathFixer('/' . $plugin . '-main/');
                    if (!file_exists($folder)) {
                        $folder = $CACHE_PATH . File::pathFixer('/' . $plugin . '-master/');
                    }
                    if (!file_exists($folder)) {
                        r2(getUrl('pluginmanager'), 'e', 'Extracted Folder is unknown');
                    }
                    File::copyFolder($folder, $DEVICE_PATH . DIRECTORY_SEPARATOR, ['README.md', 'LICENSE']);
                    File::deleteFolder($folder);
                    unlink($file);
                    r2(getUrl('settings/devices'), 's', 'Device ' . $plugin . ' has been installed');
                    break;
                }
            }
            break;
        }
    default:
        if (class_exists('ZipArchive')) {
            $zipExt = true;
        } else {
            $zipExt = false;
        }
        $ui->assign('zipExt', $zipExt);
        $ui->assign('plugins', $json['plugins']);
        $ui->assign('pgs', $json['payment_gateway']);
        $ui->assign('dvcs', $json['devices']);
        $ui->display('admin/settings/plugin-manager.tpl');
}


function scanAndRemovePath($source, $target)
{
    $files = scandir($source);
    foreach ($files as $file) {
        if (is_file($source . $file)) {
            if (file_exists($target . $file)) {
                unlink($target . $file);
            }
        } else if (is_dir($source . $file) && !in_array($file, ['.', '..'])) {
            scanAndRemovePath($source . $file . DIRECTORY_SEPARATOR, $target . $file . DIRECTORY_SEPARATOR);
            if (file_exists($target . $file)) {
                rmdir($target . $file);
            }
        }
    }
    if (file_exists($target)) {
        rmdir($target);
    }
}
