<?php

namespace Playcare\Support;

/**
 * The site's half of its Playcare credentials, as one copyable value (`PLAYCARE_SITE_KEY`):
 *
 *     pcsk1.<domain uuid>.<key id>.<Ed25519 public key, base64url without padding>
 *
 * The domain uuid is part of every signed request, the key id names the key Playcare signed
 * with, and the public key verifies the signature. Nothing in it is secret. The format is pinned
 * by `site_key` in shared/signing/request-vectors.json, which Laravel tests against too.
 */
final class SiteKey
{
    public const PREFIX = 'pcsk1';

    private function __construct(
        public readonly string $domainUuid,
        public readonly string $keyId,
        /** Raw 32-byte Ed25519 public key. */
        public readonly string $publicKey,
    ) {
    }

    /**
     * The parsed value, or null when it is empty or not a `pcsk1` key, or when PHP runs without the
     * sodium extension (a web server's PHP may lack what the CLI has): no key, so every request gets the
     * plain 403 rather than a fatal error.
     */
    public static function parse(?string $value): ?self
    {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            return null;
        }
        $parts = explode('.', trim((string) $value));
        if (count($parts) !== 4 || $parts[0] !== self::PREFIX) {
            return null;
        }
        [, $uuid, $keyId, $encoded] = $parts;
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid)
            || ! preg_match('/^[0-9a-f]{1,64}$/D', $keyId)
            || ! preg_match('/^[A-Za-z0-9_-]+$/D', $encoded)) {
            return null;
        }
        $publicKey = base64_decode(strtr($encoded, '-_', '+/'), true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }

        return new self($uuid, $keyId, $publicKey);
    }

    /** @param string $publicKeyB64 standard base64, as Laravel stores it */
    public static function format(string $domainUuid, string $keyId, string $publicKeyB64): string
    {
        return implode('.', [self::PREFIX, $domainUuid, $keyId, rtrim(strtr($publicKeyB64, '+/', '-_'), '=')]);
    }
}
