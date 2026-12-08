<?php

namespace Playcare\Support;

/**
 * Single-use nonces as files in one directory: a nonce is claimed by creating its file (`n_<nonce>`)
 * with `fopen(…, 'x')`, which fails when the file exists, so two concurrent replays cannot both win.
 * The file's mtime is the claim's expiry; expired files are removed before every claim, a minute
 * late so a file just created (its mtime still the creation time, not yet the expiry) is never
 * taken for an expired one. Only `n_` files are ever removed.
 *
 * The directory is the site's own: created 0700, and refused when it is a symlink, another user owns
 * it or anyone but its owner may write to it, or when its parent could let someone else swap it
 * (whoever can delete a nonce file can replay that request).
 */
final class FileNonceStore
{
    public const PREFIX = 'n_';

    private string $dir;
    /** @var callable(): int */
    private $clock;

    public function __construct(string $dir, ?callable $clock = null)
    {
        $this->dir = rtrim($dir, '/\\');
        $this->clock = $clock ?? 'time';
    }

    /**
     * Whether nonces can be kept here: the directory exists (made 0700 if missing, with a deny-all
     * .htaccess and an empty index.html in case it is under the web root), is not a symlink, is owned by
     * the user PHP runs as (when the posix extension can tell), is writable, and is not writable by its
     * group or others; and its parent is owned by that user or root and not writable by its group or
     * others unless sticky (as /tmp), so nobody else can put another folder in its place. The mode
     * checks are skipped on Windows, where PHP reports every writable directory as 0777.
     */
    public function usable(): bool
    {
        if ($this->dir === '' || is_link($this->dir)) {
            return false;
        }
        if (! is_dir($this->dir)) {
            if (@mkdir($this->dir, 0700, true)) {
                @file_put_contents($this->dir.'/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
                @file_put_contents($this->dir.'/index.html', '');
            } elseif (! is_dir($this->dir)) {
                return false;
            }
        }
        clearstatcache(true, $this->dir);
        if (is_link($this->dir) || ! is_writable($this->dir)) {
            return false;
        }

        return self::safe($this->dir, false) && self::safe(dirname($this->dir), true);
    }

    /** True when this call is the first to claim the nonce, false on a replay or an unusable directory. */
    public function claim(string $nonce, int $ttl): bool
    {
        if (! preg_match('/^[0-9a-f]{32}$/D', $nonce) || ! $this->usable()) {
            return false;
        }
        $now = ($this->clock)();
        $this->prune($now);

        $path = $this->dir.'/'.self::PREFIX.$nonce;
        $handle = @fopen($path, 'x');
        if ($handle === false) {
            return false;
        }
        fclose($handle);
        // The mtime is the expiry: a file left at its creation time would be pruned early, and the
        // request could be sent again. Fail closed instead.
        if (! @touch($path, $now + $ttl)) {
            @unlink($path);

            return false;
        }

        return true;
    }

    /** Owned by the PHP user (a parent: or root) and not writable by group or others (a parent: unless sticky). */
    private static function safe(string $dir, bool $parent): bool
    {
        $perms = @fileperms($dir);
        if ($perms === false || (PHP_OS_FAMILY !== 'Windows' && ($perms & 0022) !== 0 && ! ($parent && ($perms & 01000) !== 0))) {
            return false;
        }
        if (! function_exists('posix_geteuid')) {
            return true;
        }
        $owner = @fileowner($dir);

        return $owner === posix_geteuid() || ($parent && $owner === 0);
    }

    private function prune(int $now): void
    {
        foreach (glob($this->dir.'/'.self::PREFIX.str_repeat('[0-9a-f]', 32)) ?: [] as $file) {
            clearstatcache(true, $file);
            $expires = @filemtime($file);
            if ($expires !== false && $expires < $now - 60) {
                @unlink($file);
            }
        }
    }
}
