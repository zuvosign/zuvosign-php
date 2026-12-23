<?php

declare(strict_types=1);

namespace ZuvoSign\Http;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ZuvoSign\Http\Psr7\HttpFactory;
use ZuvoSign\Http\Psr7\Stream;

/**
 * The small built-in PSR-18 client, on PHP's cURL extension. The library uses it when the application has no PSR-18
 * client of its own; you can also pass it yourself.
 *
 * - Never follows a redirect, and speaks only http and https.
 * - $timeout is the seconds to connect, and the seconds the transfer may go without any data (as the other ZuvoSign
 *   libraries do). A large file that keeps moving is never cut.
 * - The request body is read from its stream as cURL sends it; the answer is written to a temporary stream that
 *   stays in memory up to 2 MB and goes to a temporary file above that.
 */
final class CurlClient implements ClientInterface
{
    private ResponseFactoryInterface $responses;
    private StreamFactoryInterface $streams;

    public function __construct(
        private readonly float $timeout = 60.0,
        ?ResponseFactoryInterface $responseFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        if (!\extension_loaded('curl')) {
            throw new \LogicException('The built-in HTTP client needs the curl extension. Install ext-curl, or pass a PSR-18 client (httpClient: ...).');
        }
        if (!($timeout > 0)) {
            throw new \InvalidArgumentException('timeout is a number of seconds above 0.');
        }
        $factory = new HttpFactory();
        $this->responses = $responseFactory ?? $factory;
        $this->streams = $streamFactory ?? $factory;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $scheme = $request->getUri()->getScheme();
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new RequestException('Only http and https URLs can be sent.', $request);
        }
        $ch = \curl_init();
        $out = \fopen('php://temp/maxmemory:2097152', 'w+b');
        if ($out === false) {
            throw new RequestException('Cannot open a temporary stream for the answer.', $request);
        }
        $status = 0;
        $reason = '';
        $protocol = '1.1';
        /** @var list<array{0: string, 1: string}> $headers */
        $headers = [];

        $ms = (int) \ceil($this->timeout * 1000);
        $url = (string) $request->getUri()->withFragment('');
        if ($url === '') {
            throw new RequestException('The request has no URL.', $request);
        }
        $opts = [
            \CURLOPT_URL => $url,
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
            \CURLOPT_CONNECTTIMEOUT_MS => $ms,
            \CURLOPT_LOW_SPEED_LIMIT => 1,
            \CURLOPT_LOW_SPEED_TIME => \max(1, (int) \ceil($this->timeout)),
            \CURLOPT_NOSIGNAL => true,
            \CURLOPT_RETURNTRANSFER => false,
            \CURLOPT_HEADER => false,
            \CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$status, &$reason, &$protocol, &$headers): int {
                $t = \rtrim($line, "\r\n");
                if (\preg_match('#^HTTP/(\S+)\s+(\d{3})(?:\s+(.*))?$#', $t, $m) === 1) {
                    // A new answer (after 100 Continue, or a proxy's CONNECT): start over.
                    $protocol = $m[1];
                    $status = (int) $m[2];
                    $reason = $m[3] ?? '';
                    $headers = [];
                } elseif ($t !== '' && \str_contains($t, ':')) {
                    [$name, $value] = \explode(':', $t, 2);
                    $headers[] = [\trim($name), \trim($value)];
                }
                return \strlen($line);
            },
            \CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use ($out): int {
                $n = \fwrite($out, $data);
                return $n === false ? 0 : $n;
            },
        ];

        $method = \strtoupper($request->getMethod());
        if ($method === '') {
            throw new RequestException('The request has no method.', $request);
        }
        $body = $request->getBody();
        $size = $body->getSize();
        if ($method === 'HEAD') {
            $opts[\CURLOPT_NOBODY] = true;
        } elseif ($size === 0) {
            if ($method === 'GET') {
                $opts[\CURLOPT_HTTPGET] = true;
            } else {
                $opts[\CURLOPT_CUSTOMREQUEST] = $method;
                if ($method !== 'DELETE' && $method !== 'OPTIONS') {
                    $opts[\CURLOPT_POSTFIELDS] = ''; // Content-Length: 0
                }
            }
        } else {
            // Streamed: cURL pulls the body from the stream as it sends it, so a file is never held in memory.
            $opts[\CURLOPT_CUSTOMREQUEST] = $method;
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $opts[\CURLOPT_UPLOAD] = true;
            if ($size !== null) {
                $opts[\CURLOPT_INFILESIZE] = $size;
            }
            $opts[\CURLOPT_READFUNCTION] = static function ($ch, $fd, int $length) use ($body): string {
                return $body->eof() ? '' : $body->read($length);
            };
        }

        $lines = ['Expect:'];
        foreach ($request->getHeaders() as $name => $values) {
            $lower = \strtolower((string) $name);
            if ($lower === 'content-length' || $lower === 'expect' || $lower === 'transfer-encoding' && $size !== null) {
                continue;
            }
            foreach ($values as $v) {
                $lines[] = $name . ': ' . $v;
            }
        }
        if (isset($opts[\CURLOPT_POSTFIELDS]) && !$request->hasHeader('Content-Type')) {
            $lines[] = 'Content-Type:'; // cURL would add a form type to an empty POST
        }
        if ($size === null && isset($opts[\CURLOPT_UPLOAD])) {
            $lines[] = 'Transfer-Encoding: chunked';
        }
        $opts[\CURLOPT_HTTPHEADER] = $lines;
        $v = $request->getProtocolVersion();
        $opts[\CURLOPT_HTTP_VERSION] = match ($v) {
            '1.0' => \CURL_HTTP_VERSION_1_0,
            '1.1' => \CURL_HTTP_VERSION_1_1,
            default => \CURL_HTTP_VERSION_NONE,
        };

        try {
            if (!\curl_setopt_array($ch, $opts)) {
                throw new RequestException('cURL refused the request options.', $request);
            }
            $ok = \curl_exec($ch);
            $errno = \curl_errno($ch);
            if ($ok === false || $errno !== 0) {
                $timeout = $errno === \CURLE_OPERATION_TIMEDOUT;
                $text = \curl_error($ch);
                throw new NetworkException(($timeout ? 'Timed out' : 'Network error') . " (cURL $errno: $text).", $request, $timeout, $errno);
            }
        } catch (NetworkException | RequestException $e) {
            \fclose($out);
            throw $e;
        } catch (\Throwable $e) {
            \fclose($out);
            throw new RequestException('The request could not be sent: ' . $e->getMessage(), $request, $e);
        }

        \rewind($out);
        $response = $this->responses->createResponse($status, $reason)->withProtocolVersion($protocol);
        foreach ($headers as [$name, $value]) {
            if ($name !== '' && \preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/', $name) === 1) {
                $response = $response->withAddedHeader($name, $value);
            }
        }
        $stream = $this->streams instanceof HttpFactory ? new Stream($out) : $this->streams->createStreamFromResource($out);
        return $response->withBody($stream);
    }
}
