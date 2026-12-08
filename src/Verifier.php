<?php

namespace Playcare\Support;

/**
 * Verifies Playcare's X-Playcare-* signature headers. A port of the WordPress plugin's
 * Playcare\Auth\SignedRequestVerifier, which mirrors Laravel's
 * App\Services\DomainAuth\RequestSigner; shared/signing/request-vectors.json pins all three.
 */
final class Verifier
{
    public const WINDOW = 300;

    /** @var callable(): int */
    private $clock;
    private string $lastError = '';

    public function __construct(
        private readonly SiteKey $key,
        private readonly FileNonceStore $nonces,
        ?callable $clock = null,
        private readonly int $window = self::WINDOW,
    ) {
        $this->clock = $clock ?? 'time';
    }

    public static function canonical(string $method, string $host, string $pathAndQuery, string $body, string $timestamp, string $nonce, string $domainUuid): string
    {
        return implode("\n", [
            strtoupper($method),
            strtolower($host),
            $pathAndQuery === '' ? '/' : $pathAndQuery,
            hash('sha256', $body),
            $timestamp,
            $nonce,
            $domainUuid,
        ]);
    }

    public function verify(Request $request): bool
    {
        $keyId = (string) ($request->headers['x-playcare-key-id'] ?? '');
        $timestamp = (string) ($request->headers['x-playcare-timestamp'] ?? '');
        $nonce = (string) ($request->headers['x-playcare-nonce'] ?? '');
        $signature = (string) ($request->headers['x-playcare-signature'] ?? '');

        if ($keyId === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            return $this->fail('missing_header');
        }
        if (! preg_match('/^[0-9a-f]{32}$/D', $nonce) || ! ctype_digit($timestamp)) {
            return $this->fail('malformed_header');
        }
        if (! hash_equals($this->key->keyId, $keyId)) {
            return $this->fail('unknown_key');
        }
        if (abs(($this->clock)() - (int) $timestamp) > $this->window) {
            return $this->fail('timestamp_out_of_window');
        }

        // The body is read only now, after every check that needs none of it, and only up to its limit.
        $body = $request->body();
        if ($body === null) {
            return $this->fail('body_too_large');
        }

        // The site's own domain uuid is signed in: a request signed for another domain fails here.
        $canonical = self::canonical($request->method, $request->host, $request->pathAndQuery, $body, $timestamp, $nonce, $this->key->domainUuid);
        $rawSig = base64_decode($signature, true);
        if ($rawSig === false || strlen($rawSig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return $this->fail('malformed_signature');
        }
        if (! sodium_crypto_sign_verify_detached($rawSig, $canonical, $this->key->publicKey)) {
            return $this->fail('bad_signature');
        }

        // Claimed only after the signature verifies, so a forged request cannot burn a real nonce,
        // and for twice the window, so a nonce outlives every timestamp that could still pass. A store
        // that cannot keep nonces is its own reason: Playcare tells the site's owner, not "wrong key".
        if (! $this->nonces->usable()) {
            return $this->fail('nonce_store_unwritable');
        }
        if (! $this->nonces->claim($nonce, $this->window * 2)) {
            return $this->fail('nonce_replayed');
        }
        $this->lastError = '';

        return true;
    }

    public function lastError(): string
    {
        return $this->lastError;
    }

    private function fail(string $reason): bool
    {
        $this->lastError = $reason;

        return false;
    }
}
