<?php

namespace Playcare\Support;

/**
 * The site's Playcare endpoint, run from a three-line entry file in its web root:
 *
 *     <?php
 *     require __DIR__ . '/../vendor/autoload.php';
 *     Playcare\Support\Endpoint::run();
 *
 * Every request must carry Playcare's signature; anything else gets the same 403 and no data.
 * The action is the `gotoandplay_support_action` field, sent as Laravel's Domain::postActionResponse()
 * sends it: in the form body of a POST (what Playcare sends a php site), or in the query of a GET.
 */
final class Endpoint
{
    public const ENV = 'PLAYCARE_SITE_KEY';
    public const ACTION_FIELD = 'gotoandplay_support_action';

    /**
     * Options: `site_key`, the PLAYCARE_SITE_KEY value when it is not in the environment;
     * `nonce_dir`, where used nonces are kept (defaultNonceDir() by default);
     * `site_url`, the site's URL when the entry file's folder is not it.
     *
     * @param array{site_key?: string, nonce_dir?: string, site_url?: string} $options
     */
    public static function run(array $options = []): void
    {
        // Anything printed on the way (a notice, a deprecation) would send the headers before the status
        // and cache headers below: it is held here and dropped, so only the JSON answer goes out.
        $level = ob_get_level();
        ob_start();

        $key = SiteKey::parse($options['site_key'] ?? self::env());
        $info = Info::fromAutoloader();

        [$status, $body] = self::handle(
            Request::fromGlobals($_SERVER),
            $key,
            new FileNonceStore($options['nonce_dir'] ?? self::defaultNonceDir($info->vendorDir()) ?? ''),
            $info,
            $options['site_url'] ?? null,
        );

        while (ob_get_level() > $level) {
            ob_end_clean();
        }
        if (! headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            // Never kept by a browser, a proxy or a CDN (Cloudflare reads CDN-Cache-Control), and should
            // one keep it anyway, never served to a request with another signature.
            header('Cache-Control: private, no-store');
            header('CDN-Cache-Control: no-store');
            header('Vary: X-Playcare-Signature');
            header('X-Robots-Tag: noindex');
        }
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * `var/playcare-nonces` in the site's project, the folder that holds Composer's vendor/: the site
     * account's own, unlike a shared system temp directory where another account on the same host could
     * create or open the folder first. Null when vendor/ is unknown.
     */
    public static function defaultNonceDir(?string $vendorDir): ?string
    {
        return $vendorDir === null ? null : dirname($vendorDir).'/var/playcare-nonces';
    }

    /**
     * @return array{0: int, 1: array<string,mixed>} HTTP status and JSON body
     */
    public static function handle(Request $request, ?SiteKey $key, FileNonceStore $nonces, Info $info, ?string $siteUrl = null, ?callable $clock = null): array
    {
        $verifier = $key === null ? null : new Verifier($key, $nonces, $clock);
        if ($verifier === null || ! $verifier->verify($request)) {
            // Only a request whose signature verified gets past the nonce check to learn of a broken store.
            if ($verifier?->lastError() === 'nonce_store_unwritable') {
                return [500, ['success' => false, 'code' => 'nonce_store_unwritable', 'error' => 'The nonce directory cannot be used: missing, not writable, a symlink, owned by another user, or writable by others, or its parent folder is owned or writable by others']];
            }

            return [403, ['success' => false, 'error' => 'Unauthorized']];
        }

        $action = $request->fields()[self::ACTION_FIELD] ?? '';
        $action = is_string($action) ? $action : '';

        switch ($action) {
            case 'info':
                $answer = $info->answer($siteUrl ?? $request->siteUrl());

                return $answer === null
                    ? [500, ['success' => false, 'code' => 'packages_unreadable', 'error' => 'vendor/composer/installed.json could not be read']]
                    : [200, $answer];

            default:
                // Playcare gates nothing on the package version: this reply is what tells it the
                // package is out of date (docs/decisions/003-no-plugin-version-gates.md).
                return [400, [
                    'success' => false,
                    'code' => 'unknown_action',
                    'error' => sprintf('Unknown action "%s" — the Playcare package on this site is out of date', preg_replace('/[^a-z0-9_\-]/', '', strtolower($action))),
                ]];
        }
    }

    private static function env(): ?string
    {
        $value = getenv(self::ENV);
        if (is_string($value) && $value !== '') {
            return $value;
        }
        $value = $_ENV[self::ENV] ?? $_SERVER[self::ENV] ?? null;

        return is_string($value) ? $value : null;
    }
}
