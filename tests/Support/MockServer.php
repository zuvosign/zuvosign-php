<?php

declare(strict_types=1);

namespace ZuvoSign\Tests\Support;

/**
 * Starts tests/Mock/router.php under PHP's built-in server once per test run, and talks to its control routes.
 */
final class MockServer
{
    private static ?self $instance = null;

    /** @var resource */
    private $process;
    public readonly string $base;
    private readonly string $stateFile;

    private function __construct()
    {
        $this->stateFile = (string) \tempnam(\sys_get_temp_dir(), 'zs-mock-');
        $sock = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new \RuntimeException("No free port: $errstr");
        }
        $name = (string) \stream_socket_get_name($sock, false);
        \fclose($sock);
        $port = (int) \substr($name, (int) \strrpos($name, ':') + 1);
        $router = \dirname(__DIR__) . '/Mock/router.php';
        $cmd = [\PHP_BINARY, '-d', 'enable_post_data_reading=0', '-d', 'display_errors=stderr', '-S', "127.0.0.1:$port", $router];
        $env = ['ZUVOSIGN_MOCK_STATE' => $this->stateFile, 'PATH' => (string) \getenv('PATH')];
        $proc = \proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', \sys_get_temp_dir() . '/zs-mock-server.log', 'a']], $pipes, null, $env);
        if (!\is_resource($proc)) {
            throw new \RuntimeException('Cannot start the mock server.');
        }
        $this->process = $proc;
        $this->base = "http://127.0.0.1:$port";
        $deadline = \microtime(true) + 10;
        while (\microtime(true) < $deadline) {
            $c = @\fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($c !== false) {
                \fclose($c);
                return;
            }
            \usleep(50_000);
        }
        throw new \RuntimeException('The mock server did not start.');
    }

    public static function get(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
            \register_shutdown_function(static function (): void {
                self::$instance?->stop();
            });
        }
        return self::$instance;
    }

    public function stop(): void
    {
        \proc_terminate($this->process);
        @\unlink($this->stateFile);
    }

    public function reset(): void
    {
        $this->control('/__mock/reset', '{}');
    }

    /**
     * Answers the next $times requests whose "METHOD /path" starts with $match with this.
     *
     * @param array<string, string> $headers
     */
    public function force(string $match, int $status, mixed $json = null, array $headers = [], int $times = 1, ?string $text = null): void
    {
        $f = ['match' => $match, 'status' => $status, 'headers' => (object) $headers, 'times' => $times];
        if ($text !== null) {
            $f['text'] = $text;
        } else {
            $f['json'] = $json ?? new \stdClass();
        }
        $this->control('/__mock/force', (string) \json_encode($f));
    }

    /** @return list<array{method: string, path: string, query: array<string, string>, headers: array<string, string>, body: string}> */
    public function requests(): array
    {
        $raw = $this->control('/__mock/requests', '');
        $list = \json_decode($raw, true);
        $out = [];
        foreach (\is_array($list) ? $list : [] as $r) {
            if (!\is_array($r)) {
                continue;
            }
            $out[] = [
                'method' => self::text($r['method'] ?? ''),
                'path' => self::text($r['path'] ?? ''),
                'query' => self::map($r['query'] ?? []),
                'headers' => self::map($r['headers'] ?? []),
                'body' => (string) \base64_decode(self::text($r['body'] ?? ''), true),
            ];
        }
        return $out;
    }

    private static function text(mixed $v): string
    {
        return \is_scalar($v) ? (string) $v : '';
    }

    /** @return array<string, string> */
    private static function map(mixed $v): array
    {
        $out = [];
        foreach (\is_array($v) ? $v : [] as $k => $x) {
            $out[(string) $k] = self::text($x);
        }
        return $out;
    }

    /** @return array{method: string, path: string, query: array<string, string>, headers: array<string, string>, body: string} */
    public function last(): array
    {
        $r = $this->requests();
        if ($r === []) {
            throw new \RuntimeException('No request was made.');
        }
        return $r[\count($r) - 1];
    }

    private function control(string $path, string $body): string
    {
        $ctx = \stream_context_create(['http' => ['method' => 'POST', 'content' => $body, 'header' => "Content-Type: application/json\r\n", 'ignore_errors' => true, 'proxy' => '']]);
        $out = @\file_get_contents($this->base . $path, false, $ctx);
        if ($out === false) {
            throw new \RuntimeException("The mock server did not answer $path.");
        }
        return $out;
    }

    /**
     * The data part's text and every file part: [part name, file name, bytes, part headers].
     *
     * @return array{0: ?string, 1: list<array{0: string, 1: string, 2: string, 3: string}>}
     */
    public static function parseMultipart(string $contentType, string $body): array
    {
        if (\preg_match('/boundary=("?)([^";]+)\1/', $contentType, $m) !== 1) {
            return [null, []];
        }
        $data = null;
        $files = [];
        foreach (\explode('--' . $m[2], $body) as $part) {
            if ($part === '' || \str_starts_with($part, '--')) {
                continue;
            }
            $part = \substr($part, 2);
            $split = \strpos($part, "\r\n\r\n");
            if ($split === false) {
                continue;
            }
            $head = \substr($part, 0, $split);
            $content = \substr($part, $split + 4, -2);
            \preg_match('/name="([^"]*)"/', $head, $n);
            if (\preg_match('/filename="([^"]*)"/', $head, $f) === 1) {
                $files[] = [$n[1] ?? '', $f[1], $content, $head];
            } elseif (($n[1] ?? '') === 'data') {
                $data = $content;
            }
        }
        return [$data, $files];
    }
}
