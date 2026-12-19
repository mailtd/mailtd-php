<?php

declare(strict_types=1);

namespace MailTd\Internal;

use CurlHandle;
use InvalidArgumentException;
use MailTd\Client;
use MailTd\Exception\ApiException;
use MailTd\Exception\ProtocolException;
use MailTd\Exception\TransportException;
use SensitiveParameter;

/** @internal */
final readonly class Transport
{
    private const JSON = 'application/json';
    private const MAX_RETRY_DELAY = 30;

    private string $baseUrl;
    private CurlHandle $reader;
    public bool $personal;

    public function __construct(
        #[SensitiveParameter] private string|Auth $token,
        string $baseUrl,
        public float $timeout,
        private int $maxRetries,
    ) {
        if (is_string($token) && !self::validToken($token)) {
            throw new InvalidArgumentException('Supply a token without the Bearer prefix');
        }
        if (!is_finite($timeout) || $timeout <= 0 || $maxRetries < 0 || $maxRetries > 10) {
            throw new InvalidArgumentException('Expected a positive timeout and 0 to 10 retries');
        }

        $this->baseUrl = self::apiRoot($baseUrl);
        $this->personal = is_string($token) && (str_starts_with($token, 'td_') || str_starts_with($token, 'tm_pro_'));
        $this->reader = curl_init();
    }

    public static function validToken(#[SensitiveParameter] string $token): bool
    {
        return preg_match('/^[!-~]+$/D', $token) === 1;
    }

    public function isGuest(): bool
    {
        return $this->token === Auth::Guest;
    }

    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl];
    }

    public function get(array $path, array $query = [], ?float $timeout = null, bool $retry = true): array
    {
        return Json::object($this->read($path, $query, self::JSON, $timeout ?? $this->timeout, $retry));
    }

    public function download(array $path, string $accept = '*/*'): string
    {
        return $this->read($path, [], $accept, $this->timeout, true);
    }

    private function read(array $path, array $query, string $accept, float $timeout, bool $retry): string
    {
        $url = $this->url($path, $query);
        // Some GETs schedule a deletion before the client receives the response.
        $replayable = $retry && !isset($query['delete']);
        $handle = $replayable ? $this->reader : curl_init();
        for ($attempt = 0; ; ++$attempt) {
            try {
                return $this->execute($handle, 'GET', $url, $accept, $timeout)
                    ?? throw new ProtocolException('Missing response body');
            } catch (ApiException $error) {
                if (!$replayable || $attempt >= $this->maxRetries || !in_array($error->status, [429, 503], true)) {
                    throw $error;
                }

                $delay = $error->retryAfter ?? min(0.5 * (2 ** $attempt), self::MAX_RETRY_DELAY);
                if ($delay > self::MAX_RETRY_DELAY) {
                    throw $error;
                }
                usleep((int) ($delay * 1_000_000));
            }
        }
    }

    public function write(
        string $method,
        array $path,
        #[SensitiveParameter] array|string|null $body = null,
        array $query = [],
        ?int &$status = null,
    ): array {
        $url = $this->url($path, $query);
        $result = $this->execute(curl_init(), $method, $url, self::JSON, $this->timeout, $body, status: $status);

        return Json::object($result ?? throw new ProtocolException('Missing JSON response'));
    }

    /** Endpoints whose contract is HTTP 204. */
    public function noContent(string $method, array $path): void
    {
        $result = $this->execute(curl_init(), $method, $this->url($path, []), self::JSON, $this->timeout);
        if ($result !== null) {
            throw new ProtocolException('Expected HTTP 204');
        }
    }

    public function stream(array $path, callable $onMessage): void
    {
        $stream = new InboxStream($onMessage);
        $this->execute(curl_init(), 'GET', $this->url($path, []), 'text/event-stream', $this->timeout, stream: $stream);
    }

    private function execute(
        CurlHandle $handle,
        string $method,
        string $url,
        string $accept,
        float $timeout,
        #[SensitiveParameter] array|string|null $body = null,
        ?InboxStream $stream = null,
        ?int &$status = null,
    ): ?string {
        $headers = ["Accept: $accept"];
        if (is_string($this->token)) {
            $headers[] = "Authorization: Bearer $this->token";
        }
        $responseHeaders = [];
        $deadlineMs = max(1, (int) ceil($timeout * 1000));
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_USERAGENT => 'mailtd-php/' . Client::VERSION,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => min($deadlineMs, 10_000),
            CURLOPT_TIMEOUT_MS => $stream === null ? $deadlineMs : 0,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$key, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower($key)] = trim($value);
                }

                return strlen($line);
            },
        ];

        if (is_array($body)) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode((object) $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } elseif ($body !== null) {
            $headers[] = 'Content-Type: message/rfc822';
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        if ($stream !== null) {
            $options += $stream->options($timeout);
        }

        try {
            if (!curl_setopt_array($handle, $options)) {
                throw new TransportException('Could not configure HTTP request');
            }
            $result = curl_exec($handle);
            if ($stream?->stopped()) {
                return null;
            }
            if ($result === false) {
                throw new TransportException(curl_error($handle), curl_errno($handle));
            }

            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            if ($status < 200 || $status >= 300) {
                throw self::httpError($status, $responseHeaders, $stream?->errorBody() ?? $result);
            }
            if ($stream !== null) {
                throw new TransportException('Mail.td closed the event stream');
            }

            return $status === 204 ? null : $result;
        } finally {
            // Release callbacks and payloads, retaining only the read handle's connection cache.
            curl_reset($handle);
        }
    }

    private static function httpError(int $status, array $headers, string $body): ApiException
    {
        // A proxy may return HTML. Keep the status and request ID without echoing the page.
        $payload = json_decode($body, true);
        $hint = $headers['retry-after'] ?? $headers['ratelimit-reset'] ?? '';
        $delay = null;
        if (preg_match('/^[0-9]+$/D', $hint)) {
            $delay = (float) $hint;
        } elseif ($hint !== '' && ($date = strtotime($hint)) !== false) {
            $delay = max(0, $date - time());
        }

        return new ApiException($status, is_array($payload) ? $payload : [], $headers['x-request-id'] ?? null, $delay);
    }

    private static function apiRoot(string $base): string
    {
        $base = rtrim(trim($base), '/');
        $parts = parse_url($base);
        if (!$parts || empty($parts['host']) || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\\\\]/', $base)) {
            throw new InvalidArgumentException('Expected an HTTP(S) URL without credentials, query or fragment');
        }

        $prefix = preg_replace('~(?:/api/v2)+$|/api$~', '', $parts['path'] ?? '');
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';

        return $parts['scheme'] . '://' . $parts['host'] . $port . $prefix . '/api/v2';
    }

    private function url(array $path, array $query): string
    {
        $url = $this->baseUrl;
        foreach ($path as $part) {
            if (trim($part) === '' || $part === '.' || $part === '..') {
                throw new InvalidArgumentException('Invalid URL path segment');
            }
            $url .= '/' . ($part === '*' ? '*' : rawurlencode($part));
        }
        foreach ($query as $key => $value) {
            if (is_bool($value)) {
                $query[$key] = $value ? 'true' : 'false';
            }
        }
        $params = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $params === '' ? $url : "$url?$params";
    }
}
