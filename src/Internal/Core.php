<?php

declare(strict_types=1);

namespace ZuvoSign\Internal;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use ZuvoSign\Download;
use ZuvoSign\Exception\ApiConnectionException;
use ZuvoSign\Exception\ApiException;
use ZuvoSign\Exception\ApiTimeoutException;
use ZuvoSign\Exception\ConfigurationException;
use ZuvoSign\Exception\ZuvoSignException;
use ZuvoSign\Generated\Operations;
use ZuvoSign\Http\NetworkException;
use ZuvoSign\LastResponse;
use ZuvoSign\Model\Model;
use ZuvoSign\Version;

/**
 * Builds each request once, sends it with retries, and turns the answer into a model, a download or an exception.
 *
 * @internal
 */
final class Core
{
    public const DEFAULT_TIMEOUT = 60.0;
    public const DEFAULT_MAX_RETRIES = 3;
    public const RETRY_STATUSES = [429, 500, 502, 503, 504];
    public const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];
    public const BACKOFF_START = 0.5;
    public const BACKOFF_CAP = 30.0;
    public const JITTER = 0.25;
    public const LONGEST_WAIT = 120.0;

    public ?LastResponse $lastResponse = null;
    private readonly Files $files;
    /**
     * The keys, outside the objects, so var_export(), print_r() and serialize() of a client never show one.
     *
     * @var \WeakMap<self, string>|null
     */
    private static ?\WeakMap $keys = null;
    /** @var \Closure(float): void */
    private readonly \Closure $sleep;

    /** @param (\Closure(float): void)|null $sleep */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        public readonly string $baseUrl,
        public readonly int $maxRetries,
        public readonly float $timeout,
        public readonly ?string $apiVersion,
        private readonly ClientInterface $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
        ?\Closure $sleep = null,
    ) {
        if ($maxRetries < 0) {
            throw new ConfigurationException('maxRetries is 0 or more.', errorCode: 'invalid_option');
        }
        if (!($timeout > 0)) {
            throw new ConfigurationException('timeout is a number of seconds above 0.', errorCode: 'invalid_option');
        }
        self::$keys ??= new \WeakMap();
        self::$keys[$this] = $apiKey;
        $this->files = new Files($streams);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            \usleep((int) \round($seconds * 1_000_000));
        };
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'mode' => $this->mode(), 'maxRetries' => $this->maxRetries, 'timeout' => $this->timeout];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('A ZuvoSign client cannot be serialized: make a new one where you need it.');
    }

    private function apiKey(): string
    {
        return self::$keys[$this] ?? '';
    }

    public function mode(): string
    {
        return \str_starts_with($this->apiKey(), 'zs_test_') ? 'test' : 'live';
    }

    // ------------------------------------------------------------------ calls

    /**
     * One operation of the table, by its operationId.
     *
     * @param array<string, string|int> $pathParams
     * @param array<string, mixed>|null $query
     */
    public function call(
        string $operationId,
        array $pathParams = [],
        ?array $query = null,
        mixed $body = null,
        mixed $files = null,
        ?string $idempotencyKey = null,
    ): Model|Download {
        $op = Operations::ALL[$operationId];
        $path = self::pathWith($op['path'], $pathParams);
        $result = $this->send($op['method'], $path, $query, $body, $files, $idempotencyKey, $op['binary']);
        if ($result instanceof Download) {
            return $result;
        }
        $class = $op['response'];
        if ($class === null) {
            throw new \LogicException("$operationId has no typed answer");
        }
        if (!\is_array($result)) {
            $status = $this->lastResponse !== null ? $this->lastResponse->status : 0;
            throw new ApiException(
                "[$status] The API answered with JSON that is not an object.",
                $status,
                errorCode: 'http_' . $status,
                requestId: $this->lastResponse?->requestId,
                body: $result,
            );
        }
        return $class::fromArray($result);
    }

    /**
     * @template T of Model
     * @param class-string<T> $class
     * @param array<string, string|int> $pathParams
     * @param array<string, mixed>|null $query
     * @return T
     */
    public function model(
        string $class,
        string $operationId,
        array $pathParams = [],
        ?array $query = null,
        mixed $body = null,
        mixed $files = null,
        ?string $idempotencyKey = null,
    ): Model {
        $out = $this->call($operationId, $pathParams, $query, $body, $files, $idempotencyKey);
        if (!$out instanceof $class) {
            throw new \LogicException("$operationId answers " . \get_class($out) . ", not $class");
        }
        return $out;
    }

    /**
     * Builds the request once, then sends it, again on a failure that may pass, with the same Idempotency-Key.
     *
     * @param array<string, mixed>|null $query
     * @return mixed the decoded JSON, or a Download
     */
    public function send(
        string $method,
        string $path,
        ?array $query = null,
        mixed $body = null,
        mixed $files = null,
        ?string $idempotencyKey = null,
        bool $binary = false,
    ): mixed {
        [$request, $loaded] = $this->prepare($method, $path, $query, $body, $files, $idempotencyKey, $binary);
        try {
            return $this->sendWithRetries($request, $binary);
        } finally {
            Files::close($loaded);
            $b = $request->getBody();
            if ($b instanceof MultipartStream) {
                $b->close();
            }
        }
    }

    /**
     * @param array<string, mixed>|null $query
     * @return array{0: RequestInterface, 1: list<LoadedFile>}
     */
    public function prepare(
        string $method,
        string $path,
        ?array $query,
        mixed $body,
        mixed $files,
        ?string $idempotencyKey,
        bool $binary,
    ): array {
        $method = \strtoupper($method);
        if (!\str_starts_with($path, '/')) {
            throw new ConfigurationException('A path starts with /, for example /v1/envelopes.', errorCode: 'invalid_path');
        }
        $url = $this->baseUrl . $path;
        $q = self::cleanQuery($query);
        if ($q !== []) {
            $url .= (\str_contains($url, '?') ? '&' : '?') . \http_build_query($q, '', '&', \PHP_QUERY_RFC3986);
        }
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey(),
            'Accept' => $binary ? '*/*' : 'application/json',
            'User-Agent' => Version::USER_AGENT,
        ];
        if ($this->apiVersion !== null && $this->apiVersion !== '') {
            $headers['ZuvoSign-Version'] = $this->apiVersion;
        }
        if (\in_array($method, self::WRITE_METHODS, true)) {
            $key = $idempotencyKey ?? 'zs-sdk-' . self::uuid4();
            if ($key === '' || \strlen($key) > 255 || \preg_match('/^[\x21-\x7E]+$/', $key) !== 1) {
                throw new ConfigurationException('idempotencyKey is 1 to 255 visible ASCII characters.', errorCode: 'idempotency_key_invalid');
            }
            $headers['Idempotency-Key'] = $key;
        } elseif ($idempotencyKey !== null) {
            throw new ConfigurationException('idempotencyKey is only for writes (POST, PUT, PATCH, DELETE).', errorCode: 'invalid_option');
        }
        $loaded = $this->files->loadAll($files);
        $stream = null;
        if ($loaded !== []) {
            $json = $body !== null && $body !== [] ? self::json($body) : null;
            $mp = new MultipartStream($json, $loaded);
            $stream = $mp;
            $headers['Content-Type'] = $mp->contentType();
        } elseif ($body !== null) {
            $stream = $this->streams->createStream(self::json($body));
            $headers['Content-Type'] = 'application/json';
        }
        try {
            $request = $this->requests->createRequest($method, $url);
            foreach ($headers as $k => $v) {
                $request = $request->withHeader($k, $v);
            }
            if ($stream !== null) {
                $size = $stream->getSize();
                if ($size !== null) {
                    $request = $request->withHeader('Content-Length', (string) $size);
                }
                $request = $request->withBody($stream);
            }
        } catch (\Throwable $e) {
            Files::close($loaded);
            throw $e;
        }
        return [$request, $loaded];
    }

    private function sendWithRetries(RequestInterface $request, bool $binary): mixed
    {
        $attempt = 0;
        while (true) {
            $body = $request->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            try {
                $response = $this->http->sendRequest($request);
            } catch (ClientExceptionInterface $e) {
                $error = $this->transportError($e);
                $response = null;
            }
            if ($response !== null) {
                $this->record($request, $response);
                $status = $response->getStatusCode();
                if ($status >= 200 && $status < 300) {
                    return $this->result($response, $binary);
                }
                $error = $this->error($response);
            }
            $delay = $this->delayFor($error, $attempt);
            if ($delay === null) {
                throw $error;
            }
            ($this->sleep)($delay);
            $attempt++;
        }
    }

    // ------------------------------------------------------------------ answers

    private function record(RequestInterface $request, ResponseInterface $response): void
    {
        $this->lastResponse = new LastResponse($response->getStatusCode(), self::headersOf($response), $request->getMethod(), (string) $request->getUri());
    }

    /** @return array<string, string> */
    public static function headersOf(ResponseInterface $response): array
    {
        $out = [];
        foreach ($response->getHeaders() as $name => $values) {
            $out[\strtolower((string) $name)] = \implode(', ', $values);
        }
        return $out;
    }

    private function result(ResponseInterface $response, bool $binary): mixed
    {
        $headers = self::headersOf($response);
        if ($binary) {
            $type = \trim(\explode(';', $headers['content-type'] ?? 'application/octet-stream')[0]);
            $body = $response->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $name = Download::fileNameOf($headers['content-disposition'] ?? null) ?? 'download';
            return new Download($body, $name, $type !== '' ? $type : 'application/octet-stream');
        }
        $content = self::contents($response->getBody());
        if ($content === '') {
            return [];
        }
        try {
            return \json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $status = $response->getStatusCode();
            throw new ApiException(
                "[$status] The API answered with something that is not JSON.",
                $status,
                errorCode: 'http_' . $status,
                requestId: $headers['request-id'] ?? null,
                body: Errors::text($content),
                headers: $headers,
                previous: $e,
            );
        }
    }

    private function error(ResponseInterface $response): ApiException
    {
        $headers = self::headersOf($response);
        $wait = self::parseRetryAfter($headers['retry-after'] ?? null, \microtime(true));
        return Errors::fromResponse($response->getStatusCode(), self::contents($response->getBody()), $headers, $wait);
    }

    private static function contents(StreamInterface $body): string
    {
        if ($body->isSeekable()) {
            $body->rewind();
        }
        return $body->getContents();
    }

    private function transportError(ClientExceptionInterface $e): ZuvoSignException
    {
        $timeout = $e instanceof NetworkException
            ? $e->isTimeout()
            : $e instanceof NetworkExceptionInterface && \preg_match('/timed? ?out|cURL error 28/i', $e->getMessage()) === 1;
        if ($timeout) {
            $message = "No answer from {$this->baseUrl} within " . self::seconds($this->timeout) . ' seconds.';
            return new ApiTimeoutException($message, errorCode: 'timeout', previous: $e);
        }
        $short = \substr((string) \strrchr('\\' . \get_class($e), '\\'), 1);
        return new ApiConnectionException("Could not reach {$this->baseUrl}: $short.", errorCode: 'connection_error', previous: $e);
    }

    // ------------------------------------------------------------------ retries

    /** Wait before retry $attempt (0 first) when there is no Retry-After: 0.5 s doubling, at most 30 s, minus up to 25 percent. */
    public function backoff(int $attempt): float
    {
        $base = \min(self::BACKOFF_CAP, self::BACKOFF_START * (2 ** $attempt));
        return $base - $base * self::JITTER * (\random_int(0, \PHP_INT_MAX) / \PHP_INT_MAX);
    }

    /** Seconds to wait before trying again, or null when the error is final. */
    public function delayFor(ZuvoSignException $error, int $attempt): ?float
    {
        if ($attempt >= $this->maxRetries) {
            return null;
        }
        if ($error instanceof ApiConnectionException) {
            return $this->backoff($attempt);
        }
        if (!$error instanceof ApiException || !\in_array($error->status, self::RETRY_STATUSES, true)) {
            return null;
        }
        $wait = $error->retryAfter ?? $this->backoff($attempt);
        return $wait > self::LONGEST_WAIT ? null : $wait;
    }

    /** Retry-After as seconds, from a number of seconds or an HTTP date. */
    public static function parseRetryAfter(?string $value, float $now): ?float
    {
        if ($value === null || \trim($value) === '') {
            return null;
        }
        $v = \trim($value);
        if (\is_numeric($v)) {
            return \max(0.0, (float) $v);
        }
        $utc = new \DateTimeZone('UTC');
        foreach (['D, d M Y H:i:s \G\M\T', \DATE_RFC2822, 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'] as $format) {
            $at = \DateTimeImmutable::createFromFormat('!' . $format, $v, $utc);
            if ($at !== false) {
                return \max(0.0, (float) $at->format('U.u') - $now);
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ helpers

    /** @param array<string, string|int> $params */
    public static function pathWith(string $template, array $params): string
    {
        $out = $template;
        foreach ($params as $k => $v) {
            if ($v === '') {
                throw new ConfigurationException("$k is required.", errorCode: 'parameter_missing', param: $k);
            }
            $out = \str_replace('{' . $k . '}', \rawurlencode((string) $v), $out);
        }
        return $out;
    }

    /**
     * @param array<string, mixed>|null $query
     * @return array<string, string>
     */
    public static function cleanQuery(?array $query): array
    {
        $out = [];
        foreach ($query ?? [] as $k => $v) {
            if ($v === null) {
                continue;
            }
            if (\is_bool($v)) {
                $out[(string) $k] = $v ? 'true' : 'false';
            } elseif (\is_scalar($v) || $v instanceof \Stringable) {
                $out[(string) $k] = (string) $v;
            } else {
                throw new ConfigurationException("The query value $k is not text, a number or true/false.", errorCode: 'invalid_option', param: (string) $k);
            }
        }
        return $out;
    }

    /** JSON as the other libraries send it; an empty array at the top is the empty object. */
    public static function json(mixed $body): string
    {
        if ($body === []) {
            return '{}';
        }
        try {
            return \json_encode($body, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ConfigurationException('The request cannot be written as JSON: ' . $e->getMessage() . '.', errorCode: 'invalid_option', previous: $e);
        }
    }

    public static function uuid4(): string
    {
        $b = \random_bytes(16);
        $b[6] = \chr(\ord($b[6]) & 0x0f | 0x40);
        $b[8] = \chr(\ord($b[8]) & 0x3f | 0x80);
        $h = \bin2hex($b);
        return \substr($h, 0, 8) . '-' . \substr($h, 8, 4) . '-' . \substr($h, 12, 4) . '-' . \substr($h, 16, 4) . '-' . \substr($h, 20);
    }

    private static function seconds(float $s): string
    {
        return \rtrim(\rtrim(\sprintf('%.3F', $s), '0'), '.');
    }
}
