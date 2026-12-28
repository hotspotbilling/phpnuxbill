<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

/**
 * Keeps the web server from handing out files it should never serve.
 *
 * The repository root is the web root here, so on Apache the .htaccess files are the only thing between the web and the
 * repository's own files (.git, composer.json, the install SQL, Dockerfile ...) and between the web and a script that was
 * somehow uploaded. Those files are not part of a release, so this puts the rules in place the first time it runs
 * (after an install or an update) and leaves a marker in system/cache so every later request costs one file check.
 *
 *  - the root .htaccess gets a marked block that denies repository, dependency and database files; the rewrite rules
 *    already in it are left alone, and a site without a root .htaccess is not given one;
 *  - system/uploads/.htaccess denies anything that could run as a script. Uploads are images and documents.
 *
 * The rules are RewriteRules, not Require/Order: the app already needs mod_rewrite and AllowOverride FileInfo for its own
 * routes, whereas Require and Order need AuthConfig and Limit too. A site that allows the first and not the second would
 * answer every request with an error if a rule it may not use were written to its root .htaccess.
 *
 * Servers that ignore .htaccess (nginx, for one) need the same rules in their own configuration.
 */
class WebGuard
{
    /** Raise this when the rules below change: the next request writes them again */
    const VERSION = 4;

    /** After a failed attempt (a file that is not writable) the next one waits this long, so a repair is picked up without a file check on every request */
    const RETRY_AFTER = 3600;

    const BEGIN = '# BEGIN phpnuxbill-web-guard';
    const END = '# END phpnuxbill-web-guard';

    const DONE = 'done';
    const SKIPPED = 'skipped';
    const FAILED = 'failed';

    public static function ensure($root, $uploadDir, $cacheDir)
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $marker = $cacheDir . DIRECTORY_SEPARATOR . 'webguard-' . self::VERSION . '.ok';
        $retry = $cacheDir . DIRECTORY_SEPARATOR . 'webguard-' . self::VERSION . '.try';
        if (is_file($marker) || !is_dir($cacheDir) || !is_writable($cacheDir)) {
            return;
        }
        if (is_file($retry) && time() - (int) @filemtime($retry) < self::RETRY_AFTER) {
            return;
        }
        // One request at a time does this: the rest of them carry on, and see the marker by the time they come back. The lock
        // is held from reading a file to replacing it, so no request reads a file another is half way through writing.
        $lock = @fopen($cacheDir . DIRECTORY_SEPARATOR . 'webguard.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) {
                fclose($lock);
            }
            return;
        }
        try {
            if (is_file($marker)) {
                return; // another request finished while this one waited
            }
            $results = [
                self::addBlock(rtrim($root, '/\\') . DIRECTORY_SEPARATOR . '.htaccess', self::rootRules(), false),
                self::addBlock($uploadDir . DIRECTORY_SEPARATOR . '.htaccess', self::uploadRules(), true),
            ];
            if (in_array(self::FAILED, $results, true)) {
                // a file that could not be written (permissions): tried again later, not marked as done
                @file_put_contents($retry, (string) time());
            } else {
                @file_put_contents($marker, (string) time());
                @unlink($retry);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The files that are never served, as RewriteRules. They are in both .htaccess files: a folder with its own RewriteEngine
     * rules (uploads) does not inherit the ones above it, so what the root denies would be served from there.
     */
    private static function denyRules()
    {
        return "    RewriteEngine On\n"
            // any path segment that starts with a dot (.git, .env, .gitignore ...), except .well-known
            . "    RewriteRule \"(^|/)\\.(?!well-known(/|\$))\" - [NC,F,L]\n"
            . "    RewriteRule \"\\.(sql|md|lock|log|bak|sh|dist|sample|ya?ml)\$\" - [NC,F,L]\n"
            . "    RewriteRule \"(^|/)(composer\\.json|Dockerfile|docker-compose[^/]*|config\\.sample\\.php)\$\" - [NC,F,L]\n";
    }

    /** What the root .htaccess gets */
    public static function rootRules()
    {
        return self::BEGIN . "\n"
            . "# Repository, dependency and database files are never served.\n"
            . "<IfModule mod_rewrite.c>\n"
            . self::denyRules()
            . "</IfModule>\n"
            . self::END;
    }

    /** What system/uploads/.htaccess gets */
    public static function uploadRules()
    {
        return self::BEGIN . "\n"
            . "# Uploads are images and documents: nothing in this folder may run as a script. An extension anywhere in the name\n"
            . "# counts (shell.php.jpg runs where Apache maps .php to PHP), in any case (shell.PHP), and so does one followed by a path\n"
            . "# (shell.php/x runs shell.php where the handler accepts a trailing path). The files the root denies are denied here too.\n"
            . "<IfModule mod_rewrite.c>\n"
            . self::denyRules()
            . "    RewriteRule \"\\.(php[0-9]*|phtml|pht|phps|phar|cgi|pl|py|sh|jsp|asp|aspx)(\\.|/|\$)\" - [NC,F,L]\n"
            . "</IfModule>\n"
            . self::END;
    }

    /**
     * Put the marked block in a file: added at the end, or, when the file already has a block from an earlier version, that
     * block is replaced (the rest of the file is left as it is). SKIPPED when there is nothing to do (the file is not there
     * and is not to be made, or already has this block), FAILED when it could not be written. Call with the lock held.
     */
    private static function addBlock($file, $block, $createIfMissing)
    {
        $exists = is_file($file);
        if (!$exists && !$createIfMissing) {
            return self::SKIPPED;
        }
        $current = $exists ? @file_get_contents($file) : '';
        if ($current === false) {
            return self::FAILED;
        }
        $pattern = '/' . preg_quote(self::BEGIN, '/') . '.*?' . preg_quote(self::END, '/') . '\n?/s';
        if (preg_match($pattern, $current)) {
            // a callback, not a replacement string: the block has "$" and "\" in it
            $out = preg_replace_callback($pattern, function () use ($block) {
                return $block . "\n";
            }, $current, 1);
            if ($out === $current) {
                return self::SKIPPED;
            }
        } else {
            $out = ($current === '' ? '' : rtrim($current) . "\n\n") . $block . "\n";
        }
        return self::publish($file, $out, $exists) ? self::DONE : self::FAILED;
    }

    /**
     * Replace a file in one step: the new content goes to a temporary file in the same folder, which then takes the file's
     * place, so nothing (Apache included) reads half a file, and a failed write leaves the old one as it was. When the folder
     * cannot take a new file but the file itself can be written, it is written in place.
     */
    private static function publish($file, $content, $exists)
    {
        if (is_link($file)) {
            // a link to the real file (a shared .htaccess): the real file is replaced, the link stays what it is
            $real = realpath($file);
            if ($real === false) {
                return false;
            }
            $file = $real;
        }
        $dir = dirname($file);
        if (is_writable($dir)) {
            $tmp = $dir . DIRECTORY_SEPARATOR . '.htaccess.tmp' . bin2hex(random_bytes(6)); // ".ht..." is never served
            if (@file_put_contents($tmp, $content) !== false) {
                // the new file is the web server's to read, whoever it runs as: it keeps the old file's group when this process may
                // (the old one may have been readable only through its group), and is readable by everyone, as an .htaccess is
                if ($exists) {
                    @chgrp($tmp, (int) @filegroup($file));
                }
                @chmod($tmp, ($exists ? (@fileperms($file) & 0777) : 0644) | 0444);
                if (@rename($tmp, $file)) {
                    return true;
                }
            }
            @unlink($tmp);
        }
        if ($exists && is_writable($file)) {
            return @file_put_contents($file, $content, LOCK_EX) !== false;
        }
        return false;
    }
}
