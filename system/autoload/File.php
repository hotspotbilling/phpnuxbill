<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/
class File
{
    /**
     * The address of the site's favicon, for every page's <link rel="icon">: the one uploaded in Settings > General Settings
     * (system/uploads/favicon.png or favicon.ico, with its time so a new one is not hidden by the browser's cache), else the
     * default logo.
     */
    public static function favicon()
    {
        global $UPLOAD_PATH;
        foreach (['favicon.png', 'favicon.ico'] as $name) {
            $f = $UPLOAD_PATH . DIRECTORY_SEPARATOR . $name;
            if (is_file($f)) {
                return APP_URL . '/system/uploads/' . $name . '?v=' . filemtime($f);
            }
        }
        return APP_URL . '/ui/ui/images/logo.png';
    }

    /** The first of these files in system/uploads that exists, as an address with its time; null when none does. */
    private static function uploadUrl(array $names)
    {
        global $UPLOAD_PATH;
        foreach ($names as $name) {
            $f = $UPLOAD_PATH . DIRECTORY_SEPARATOR . $name;
            if (is_file($f)) {
                return APP_URL . '/system/uploads/' . $name . '?v=' . filemtime($f);
            }
        }
        return null;
    }

    /**
     * The address of the icon iOS and iPadOS use for a page added to the home screen: the App Icon of Settings > Web App, else
     * the one made with the favicon, else the default logo.
     */
    public static function appleTouchIcon()
    {
        return self::uploadUrl(['app-icon-touch.png', 'apple-touch-icon.png']) ?? APP_URL . '/ui/ui/images/logo.png';
    }

    /** Whether an App Icon of its own was uploaded (Settings > Web App), rather than the one made with the favicon. */
    public static function hasAppIcon()
    {
        global $UPLOAD_PATH;
        return is_file($UPLOAD_PATH . DIRECTORY_SEPARATOR . 'app-icon-192.png');
    }

    /**
     * The icons of the web app manifest (system/controllers/manifest.php), 192 and 512: the App Icon of Settings > Web App,
     * else those made with the favicon, else the default logo at its own size.
     */
    public static function manifestIcons()
    {
        foreach ([['app-icon-192.png', 'app-icon-512.png'], ['favicon.png', 'favicon-512.png']] as [$small, $big]) {
            $icons = [];
            foreach ([$small => '192x192', $big => '512x512'] as $name => $sizes) {
                if ($url = self::uploadUrl([$name])) {
                    $icons[] = ['src' => $url, 'sizes' => $sizes, 'type' => 'image/png', 'purpose' => 'any'];
                }
            }
            if ($icons) {
                return $icons;
            }
        }
        // no PNG uploaded (none, or an .ico favicon only): the default logo at 192 and 512, made once (again when the logo changes)
        global $UPLOAD_PATH, $root_path;
        $logo = $root_path . File::pathFixer('ui/ui/images/logo.png');
        $made = $UPLOAD_PATH . DIRECTORY_SEPARATOR . 'default-icon-512.png';
        if (is_file($logo) && (!is_file($made) || filemtime($made) < filemtime($logo))) {
            $plan = self::stageSquares($logo, [[192, false, 'default-icon-192.png'], [512, false, 'default-icon-512.png']], 'The default icon');
            if (is_array($plan)) {
                self::commitIcons([$plan]);
            }
        }
        $icons = [];
        foreach (['default-icon-192.png' => '192x192', 'default-icon-512.png' => '512x512'] as $name => $sizes) {
            if ($url = self::uploadUrl([$name])) {
                $icons[] = ['src' => $url, 'sizes' => $sizes, 'type' => 'image/png', 'purpose' => 'any'];
            }
        }
        return count($icons) === 2 ? $icons
            : [['src' => APP_URL . '/ui/ui/images/logo.png', 'sizes' => '128x128', 'type' => 'image/png', 'purpose' => 'any']];
    }

    /*
     * Icon changes are made in two steps, so a form can check every upload before any icon changes: stage...() checks an upload
     * and writes what it makes to temporary files, giving a plan (['put' => [name in system/uploads => temporary file],
     * 'remove' => [names]]) or why it was refused; commitIcons() then carries out the plans together, all or none, and
     * discardIcons() drops plans that were not carried out.
     */

    /**
     * Makes square PNGs of an image in temporary files: $outs is a list of [size, on white?, file name in system/uploads]. The
     * image is fitted, the rest transparent or white (iOS shows transparency as black, so its touch icon is on white). PNG, JPEG,
     * GIF and WebP only: SVG is refused (it can carry script), and so is an image over 4096 x 4096 (decoding it would take too
     * much memory). $what names it in the messages. Returns a plan, null (not an image it takes), or why it was refused.
     */
    private static function stageSquares($tmp, array $outs, $what)
    {
        global $UPLOAD_PATH;
        if (!function_exists('imagecreatetruecolor')) {
            return 'PHP GD is not installed';
        }
        $info = @getimagesize($tmp);
        if (!$info || !in_array($info['mime'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true) || $info[0] < 1 || $info[1] < 1) {
            return null; // told by the caller, which knows which kinds it takes
        }
        if ($info[0] > 4096 || $info[1] > 4096) {
            return Lang::T($what . ' is too large: 4096 x 4096 pixels at most.');
        }
        $src = @imagecreatefromstring((string) file_get_contents($tmp));
        if (!$src) {
            return null;
        }
        $ok = true;
        $plan = ['put' => [], 'remove' => []];
        foreach ($outs as [$size, $white, $name]) {
            $dst = imagecreatetruecolor($size, $size);
            imagealphablending($dst, false);
            imagesavealpha($dst, !$white);
            imagefill($dst, 0, 0, $white ? imagecolorallocate($dst, 255, 255, 255) : imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagealphablending($dst, true);
            $ratio = min($size / $info[0], $size / $info[1]);
            $w = max(1, (int) round($info[0] * $ratio));
            $h = max(1, (int) round($info[1] * $ratio));
            imagecopyresampled($dst, $src, (int) (($size - $w) / 2), (int) (($size - $h) / 2), 0, 0, $w, $h, $info[0], $info[1]);
            $part = self::partName($name);
            $plan['put'][$name] = $part;
            $ok = $ok && @imagepng($dst, $part);
            imagedestroy($dst);
        }
        imagedestroy($src);
        if (!$ok) {
            self::discardIcons([$plan]);
            return Lang::T($what . ' could not be saved: check that system/uploads is writable.');
        }
        return $plan;
    }

    /** A temporary file in system/uploads for the file $name, before it is put in place. */
    private static function partName($name)
    {
        global $UPLOAD_PATH;
        return $UPLOAD_PATH . DIRECTORY_SEPARATOR . $name . '.' . bin2hex(random_bytes(4)) . '.part';
    }

    /**
     * Whether a file is a whole .ico: its header (reserved 0, type 1, at least one image), every directory entry, and every
     * image inside the file and starting as a PNG or a bitmap (BITMAPINFOHEADER) does.
     */
    private static function isIco($file)
    {
        $d = (string) file_get_contents($file);
        $len = strlen($d);
        if ($len < 6) {
            return false;
        }
        $h = unpack('vreserved/vtype/vcount', $d);
        if ($h['reserved'] !== 0 || $h['type'] !== 1 || $h['count'] < 1 || $h['count'] > 255 || $len < 6 + 16 * $h['count']) {
            return false;
        }
        $dataStart = 6 + 16 * $h['count'];
        for ($i = 0; $i < $h['count']; $i++) {
            $e = unpack('Cw/Ch/Ccolors/Creserved/vplanes/vbpp/Vsize/Voffset', $d, 6 + 16 * $i);
            if ($e['size'] < 40 || $e['offset'] < $dataStart || $e['offset'] + $e['size'] > $len) {
                return false;
            }
            $head = substr($d, $e['offset'], 8);
            if ($head !== "\x89PNG\r\n\x1a\n" && !in_array(unpack('V', $head)[1], [40, 108, 124], true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Carries out icon plans together, under one lock: each file to put replaces the one there, each to remove is taken away.
     * The files there before are set aside first and put back when any step fails, so the icons are never left half changed.
     * Returns whether all was done. A plan's temporary files are gone afterwards either way.
     */
    public static function commitIcons(array $plans)
    {
        global $UPLOAD_PATH;
        $put = [];
        $remove = [];
        foreach ($plans as $plan) {
            $put = array_merge($put, $plan['put'] ?? []);
            $remove = array_merge($remove, $plan['remove'] ?? []);
        }
        $remove = array_diff(array_unique($remove), array_keys($put));
        $ok = self::withIconLock(function () use ($put, $remove, $UPLOAD_PATH) {
            $kept = []; // path => its old file set aside
            $done = [];
            $ok = true;
            foreach (array_merge(array_fill_keys($remove, null), $put) as $name => $part) {
                $final = $UPLOAD_PATH . DIRECTORY_SEPARATOR . $name;
                if (is_file($final)) {
                    $old = $final . '.' . bin2hex(random_bytes(4)) . '.old';
                    if (!@rename($final, $old)) {
                        $ok = false;
                        break;
                    }
                    $kept[$final] = $old;
                }
                if ($part !== null) {
                    if (!@rename($part, $final)) {
                        $ok = false;
                        break;
                    }
                    $done[] = $final;
                }
            }
            if (!$ok) {
                foreach ($done as $final) {
                    @unlink($final);
                }
                foreach ($kept as $final => $old) {
                    @rename($old, $final);
                }
                return false;
            }
            foreach ($kept as $old) {
                @unlink($old);
            }
            return true;
        });
        self::discardIcons($plans);
        return $ok;
    }

    /** Drops the temporary files of plans that were not carried out (those that were are gone already). */
    public static function discardIcons(array $plans)
    {
        foreach ($plans as $plan) {
            foreach ($plan['put'] ?? [] as $part) {
                if (is_file($part)) {
                    @unlink($part);
                }
            }
        }
    }

    /** Runs $fn holding the lock every icon change takes (system/cache/icons.lock), so two never mix; released on any exit. */
    private static function withIconLock(callable $fn)
    {
        global $CACHE_PATH, $UPLOAD_PATH;
        $dir = !empty($CACHE_PATH) && is_dir($CACHE_PATH) ? $CACHE_PATH : $UPLOAD_PATH;
        $fp = @fopen(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'icons.lock', 'c');
        if (!$fp || !flock($fp, LOCK_EX)) {
            if ($fp) {
                fclose($fp);
            }
            return false;
        }
        try {
            return $fn();
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Checks an uploaded favicon (Settings > General Settings) and stages it as the site's own. An image is made a 192 x 192
     * PNG, with the 512 x 512 and home screen icons made from it too, used while no App Icon of its own is uploaded (Settings >
     * Web App). An .ico file is kept as it is, with no app icons (GD cannot read one). $tmp is a file the caller has checked
     * (is_uploaded_file() for an upload). Returns a plan for commitIcons(), or why it was refused.
     */
    public static function stageFavicon($tmp, $name)
    {
        if (!is_file($tmp) || filesize($tmp) > 1024 * 1024) {
            return Lang::T('The favicon must be an image of 1 MB at most.');
        }
        if (preg_match('/\.ico$/i', (string) $name) && self::isIco($tmp)) {
            $part = self::partName('favicon.ico');
            if (!@copy($tmp, $part)) {
                return Lang::T('The favicon could not be saved: check that system/uploads is writable.');
            }
            return ['put' => ['favicon.ico' => $part], 'remove' => ['favicon.png', 'favicon-512.png', 'apple-touch-icon.png']];
        }
        $plan = self::stageSquares($tmp, [[192, false, 'favicon.png'], [512, false, 'favicon-512.png'], [180, true, 'apple-touch-icon.png']], 'The favicon');
        if ($plan === null) {
            return Lang::T('The favicon must be a PNG, JPG, GIF, WebP or ICO image.');
        }
        if (is_array($plan)) {
            $plan['remove'][] = 'favicon.ico';
        }
        return $plan;
    }

    /** A plan for commitIcons(): back to the default favicon (the App Icon of Settings > Web App, if any, stays). */
    public static function faviconRemoval()
    {
        return ['put' => [], 'remove' => ['favicon.png', 'favicon-512.png', 'favicon.ico', 'apple-touch-icon.png']];
    }

    /**
     * Checks an uploaded App Icon (Settings > Web App) and stages it: the icon of the installed app (192 and 512) and of the home
     * screen (180, on white), in place of those made with the favicon. An image only, no .ico. Returns a plan for
     * commitIcons(), or why it was refused.
     */
    public static function stageAppIcon($tmp)
    {
        if (!is_file($tmp) || filesize($tmp) > 2 * 1024 * 1024) {
            return Lang::T('The app icon must be an image of 2 MB at most.');
        }
        $plan = self::stageSquares($tmp, [[192, false, 'app-icon-192.png'], [512, false, 'app-icon-512.png'], [180, true, 'app-icon-touch.png']], 'The app icon');
        return $plan === null ? Lang::T('The app icon must be a PNG, JPG, GIF or WebP image.') : $plan;
    }

    /** A plan for commitIcons(): back to the app icons made with the favicon. */
    public static function appIconRemoval()
    {
        return ['put' => [], 'remove' => ['app-icon-192.png', 'app-icon-512.png', 'app-icon-touch.png']];
    }

    public static function copyFolder($from, $to, $exclude = [])
    {
        $files = scandir($from);
        foreach ($files as $file) {
            if (is_file($from . $file) && !in_array($file, $exclude)) {
                if (file_exists($to . $file)) unlink($to . $file);
                rename($from . $file, $to . $file);
            } else if (is_dir($from . $file) && !in_array($file, ['.', '..'])) {
                if (!file_exists($to . $file)) {
                    mkdir($to . $file);
                }
                File::copyFolder($from . $file . DIRECTORY_SEPARATOR, $to . $file . DIRECTORY_SEPARATOR, $exclude);
            }
        }
    }

    public static function deleteFolder($path)
    {
        $files = scandir($path);
        foreach ($files as $file) {
            if (is_file($path . $file)) {
                unlink($path . $file);
            } else if (is_dir($path . $file) && !in_array($file, ['.', '..'])) {
                File::deleteFolder($path . $file . DIRECTORY_SEPARATOR);
                rmdir($path . $file);
            }
        }
        rmdir($path);
    }

    public static function resizeCropImage($source_file, $dst_dir, $max_width, $max_height, $quality = 80)
    {
        $imgsize = getimagesize($source_file);
        $width = $imgsize[0];
        $height = $imgsize[1];
        $mime = $imgsize['mime'];

        switch ($mime) {
            case 'image/gif':
                $image_create = "imagecreatefromgif";
                $image = "imagegif";
                break;

            case 'image/png':
                $image_create = "imagecreatefrompng";
                $image = "imagepng";
                $quality = 7;
                break;

            case 'image/jpeg':
                $image_create = "imagecreatefromjpeg";
                $image = "imagejpeg";
                $quality = 80;
                break;

            default:
                return false;
                break;
        }

        if ($max_width == 0) {
            $max_width  = $width;
        }

        if ($max_height == 0) {
            $max_height = $height;
        }

        $widthRatio = $max_width / $width;
        $heightRatio = $max_height / $height;
        $ratio = min($widthRatio, $heightRatio);
        $nwidth  = (int)$width  * $ratio;
        $nheight = (int)$height * $ratio;

        $dst_img = imagecreatetruecolor($nwidth, $nheight);
        $white = imagecolorallocate($dst_img, 255, 255, 255);
        imagefill($dst_img, 0, 0, $white);
        $src_img = $image_create($source_file);
        imagecopyresampled($dst_img, $src_img, 0, 0, 0, 0, $nwidth, $nheight, $width, $height);

        imagepng($dst_img, $dst_dir);

        if ($dst_img) imagedestroy($dst_img);
        if ($src_img) imagedestroy($src_img);
        return file_exists($dst_dir);
    }

    public static function makeThumb($srcFile, $thumbFile, $thumbSize = 200)
    {
        /* Determine the File Type */
        $type = substr($srcFile, strrpos($srcFile, '.') + 1);
        $imgsize = getimagesize($srcFile);
        $oldW = $imgsize[0];
        $oldH = $imgsize[1];
        $mime = $imgsize['mime'];
        switch ($mime) {
            case 'image/gif':
                $src = imagecreatefromgif($srcFile);
                break;

            case 'image/png':
                $src = imagecreatefrompng($srcFile);
                break;

            case 'image/jpeg':
                $src = imagecreatefromjpeg($srcFile);
                break;

            default:
                return false;
                break;
        }
        /* Calculate the New Image Dimensions */
        $limiting_dim = 0;
        if ($oldH > $oldW) {
            /* Portrait */
            $limiting_dim = $oldW;
        } else {
            /* Landscape */
            $limiting_dim = $oldH;
        }
        /* Create the New Image */
        $new = imagecreatetruecolor($thumbSize, $thumbSize);
        /* Transcribe the Source Image into the New (Square) Image */
        imagecopyresampled($new, $src, 0, 0, ($oldW - $limiting_dim) / 2, ($oldH - $limiting_dim) / 2, $thumbSize, $thumbSize, $limiting_dim, $limiting_dim);
        imagejpeg($new, $thumbFile, 100);
        imagedestroy($new);
        return file_exists($thumbFile);
    }

    /**
     * file path fixer
     *
     * @access public
     * @param string $path
     * @return string
     */
    public static function pathFixer($path)
    {
        return str_replace("/", DIRECTORY_SEPARATOR, $path);
    }
}
