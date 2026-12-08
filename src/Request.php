<?php

namespace Playcare\Support;

/**
 * The parts of the current HTTP request the verifier and the actions need. Mirrors the WordPress
 * plugin's Playcare\Auth\IncomingRequest: the host without its port, the raw request URI, the raw
 * body of anything but a GET, lower-case header names.
 *
 * The body is read only when body() is first called, which the verifier does after the headers, key
 * id and timestamp passed, and never more than MAX_BODY bytes of it.
 */
final class Request
{
    public const MAX_BODY = 65536;

    /** @var string|\Closure(): ?string|null */
    private string|\Closure|null $body;

    /**
     * @param string|\Closure(): ?string $body the raw body, or what reads it (null: too large)
     * @param array<string,string> $headers lower-case header name => value
     */
    public function __construct(
        public readonly string $method,
        public readonly string $host,
        public readonly string $pathAndQuery,
        string|\Closure $body,
        public readonly array $headers,
        public readonly bool $https = true,
    ) {
        $this->body = $body;
    }

    /** The raw body, read once; null when it is over MAX_BODY bytes. A GET's body is always empty. */
    public function body(): ?string
    {
        if ($this->body instanceof \Closure) {
            $this->body = ($this->body)();
        }

        return $this->body;
    }

    /** @param array<string,mixed> $server $_SERVER */
    public static function fromGlobals(array $server, ?string $body = null): self
    {
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        $host = strtolower((string) ($server['HTTP_HOST'] ?? ''));
        // A bare IPv6 literal ends in "]"; only strip a trailing ":port" from anything else.
        if (substr($host, -1) !== ']') {
            $host = (string) preg_replace('/:\d+$/', '', $host);
        }
        $headers = [];
        foreach ($server as $key => $value) {
            if (is_string($key) && str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        $https = (! empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off')
            || strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

        return new self(
            $method,
            $host,
            (string) ($server['REQUEST_URI'] ?? '/'),
            $method === 'GET' ? '' : fn () => self::readBody($server, $body),
            $headers,
            $https,
        );
    }

    /**
     * The body ($body, else php://input): null unread when Content-Length says it is over MAX_BODY, and
     * read no further than that when it does not say (chunked).
     *
     * @param array<string,mixed> $server
     */
    private static function readBody(array $server, ?string $body): ?string
    {
        if ((int) ($server['CONTENT_LENGTH'] ?? 0) > self::MAX_BODY) {
            return null;
        }
        if ($body === null) {
            $handle = @fopen('php://input', 'rb');
            $body = $handle === false ? '' : (string) @stream_get_contents($handle, self::MAX_BODY + 1);
            if ($handle !== false) {
                fclose($handle);
            }
        }

        return strlen($body) > self::MAX_BODY ? null : $body;
    }

    /**
     * The form fields Playcare sent: the query string, then the form body over it. Both are covered
     * by the signature, so nothing here comes from outside it.
     *
     * @return array<string,mixed>
     */
    public function fields(): array
    {
        $query = (string) parse_url('http://x'.$this->pathAndQuery, PHP_URL_QUERY);
        parse_str($query, $fromQuery);
        parse_str((string) $this->body(), $fromBody);

        return array_merge($fromQuery, $fromBody);
    }

    /** The folder the entry file answers from: https://example.com for https://example.com/playcare.php. */
    public function siteUrl(): string
    {
        $dir = rtrim(dirname((string) parse_url('http://x'.$this->pathAndQuery, PHP_URL_PATH)), '/\\');

        return ($this->https ? 'https' : 'http').'://'.$this->host.$dir;
    }
}
