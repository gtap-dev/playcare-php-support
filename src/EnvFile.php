<?php

namespace Playcare\Support;

use Throwable;

/**
 * Reads PLAYCARE_SITE_KEY, and nothing else, from a site's `.env` file for an entry file whose
 * environment does not have it:
 *
 *     Playcare\Support\Endpoint::run([
 *         'site_key' => getenv('PLAYCARE_SITE_KEY') ?: Playcare\Support\EnvFile::siteKey(__DIR__.'/../.env'),
 *     ]);
 *
 * Unlike a full dotenv loader, run for every anonymous request, it never throws and never prints:
 * a missing, unreadable, oversized or odd file, or a line it does not understand, gives null (and
 * Endpoint::run() then reads the environment). A `KEY=value` line, optionally after `export `, with the
 * value bare (up to a ` #` comment) or in single or double quotes; the last such line wins.
 */
final class EnvFile
{
    private const MAX_SIZE = 1048576;

    public static function siteKey(string $path): ?string
    {
        try {
            if (! is_file($path) || ! is_readable($path) || (int) @filesize($path) > self::MAX_SIZE) {
                return null;
            }
            $contents = @file_get_contents($path, false, null, 0, self::MAX_SIZE);
            if (! is_string($contents)) {
                return null;
            }

            $value = null;
            foreach (preg_split('/\r\n|\r|\n/', $contents) ?: [] as $line) {
                if (preg_match('/^\s*(?:export\s+)?'.Endpoint::ENV.'\s*=\s*(.*)$/D', $line, $m)) {
                    $value = self::value($m[1]);
                }
            }

            return $value;
        } catch (Throwable) {
            return null;
        }
    }

    private static function value(string $raw): ?string
    {
        $raw = rtrim($raw);
        if (preg_match('/^"([^"\\\\]*)"\s*(?:#.*)?$/D', $raw, $m) || preg_match("/^'([^']*)'\\s*(?:#.*)?$/D", $raw, $m)) {
            $value = $m[1];
        } elseif (preg_match('/^([^\s"\'#]*)\s*(?:#.*)?$/D', $raw, $m)) {
            $value = $m[1];
        } else {
            return null;
        }

        return $value !== '' ? $value : null;
    }
}
