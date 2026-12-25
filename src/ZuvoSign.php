<?php

declare(strict_types=1);

namespace ZuvoSign;

use Http\Discovery\Exception as DiscoveryException;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use ZuvoSign\Exception\ConfigurationException;
use ZuvoSign\Http\CurlClient;
use ZuvoSign\Http\Psr7\HttpFactory;
use ZuvoSign\Internal\Core;
use ZuvoSign\Internal\Options;
use ZuvoSign\Model\Model;
use ZuvoSign\Model\VerifyResponse;
use ZuvoSign\Resource\Brand;
use ZuvoSign\Resource\Contacts;
use ZuvoSign\Resource\Envelopes;
use ZuvoSign\Resource\Labels;
use ZuvoSign\Resource\Events;
use ZuvoSign\Resource\Recipients;
use ZuvoSign\Resource\Team;
use ZuvoSign\Resource\Templates;
use ZuvoSign\Resource\TestMode;
use ZuvoSign\Resource\Usage;
use ZuvoSign\Resource\WebhookEndpoints;

/**
 * The ZuvoSign API client.
 *
 *     $client = new ZuvoSign\ZuvoSign();            // the key from ZUVOSIGN_API_KEY
 *     $envelope = $client->envelopes->get('env_...');
 *
 * HTTP: the PSR-18 client and PSR-17 factories you pass, else the ones php-http/discovery finds in your
 * application, else the small built-in cURL client. The timeout applies to the built-in client; a client you pass
 * or one that is found keeps its own timeout rules.
 */
final class ZuvoSign
{
    public const DEFAULT_BASE_URL = Options::DEFAULT_BASE_URL;

    public readonly Envelopes $envelopes;
    public readonly Recipients $recipients;
    public readonly Templates $templates;
    public readonly Events $events;
    public readonly WebhookEndpoints $webhookEndpoints;
    public readonly TestMode $testMode;
    public readonly Usage $usage;
    public readonly Team $team;
    public readonly Contacts $contacts;
    public readonly Labels $labels;
    public readonly Brand $brand;

    private readonly Core $core;

    /**
     * @param string|null $apiKey zs_test_... or zs_live_...; else ZUVOSIGN_API_KEY, else ZUVOSIGN_KEY
     * @param string|null $baseUrl else ZUVOSIGN_BASE_URL, else https://api.zuvosign.com (https only; http only for localhost)
     * @param int $maxRetries tries after the first, on network errors, 429, 500, 502, 503 and 504
     * @param float $timeout seconds to connect, and seconds without any data (built-in client)
     * @param string|null $apiVersion sent as ZuvoSign-Version, for example 2026-12-17
     * @param (\Closure(float): void)|null $sleep how to wait between tries (for tests); usleep by default
     */
    public function __construct(
        #[\SensitiveParameter] ?string $apiKey = null,
        ?string $baseUrl = null,
        int $maxRetries = Core::DEFAULT_MAX_RETRIES,
        float $timeout = Core::DEFAULT_TIMEOUT,
        ?string $apiVersion = null,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?\Closure $sleep = null,
    ) {
        $key = Options::apiKey($apiKey);
        $url = Options::baseUrl($baseUrl);
        $requestFactory ??= self::discover(static fn () => Psr17FactoryDiscovery::findRequestFactory()) ?? new HttpFactory();
        $streamFactory ??= self::discover(static fn () => Psr17FactoryDiscovery::findStreamFactory()) ?? new HttpFactory();
        if ($maxRetries < 0) {
            throw new ConfigurationException('maxRetries is 0 or more.', errorCode: 'invalid_option');
        }
        if (!($timeout > 0)) {
            throw new ConfigurationException('timeout is a number of seconds above 0.', errorCode: 'invalid_option');
        }
        $httpClient ??= self::discover(static fn () => Psr18ClientDiscovery::find());
        if ($httpClient === null) {
            if (!\extension_loaded('curl')) {
                throw new ConfigurationException(
                    'No HTTP client: install a PSR-18 client (for example guzzlehttp/guzzle), or the PHP curl extension for the built-in one.',
                    errorCode: 'no_http_client',
                );
            }
            $httpClient = new CurlClient($timeout);
        }
        $this->core = new Core($key, $url, $maxRetries, $timeout, $apiVersion, $httpClient, $requestFactory, $streamFactory, $sleep);
        $this->envelopes = new Envelopes($this->core);
        $this->recipients = new Recipients($this->core);
        $this->templates = new Templates($this->core);
        $this->events = new Events($this->core);
        $this->webhookEndpoints = new WebhookEndpoints($this->core);
        $this->testMode = new TestMode($this->core);
        $this->usage = new Usage($this->core);
        $this->team = new Team($this->core);
        $this->contacts = new Contacts($this->core);
        $this->labels = new Labels($this->core);
        $this->brand = new Brand($this->core);
    }

    /**
     * @template T of object
     * @param \Closure(): T $find
     * @return T|null
     */
    private static function discover(\Closure $find): ?object
    {
        if (!\class_exists(Psr18ClientDiscovery::class)) {
            return null;
        }
        try {
            return $find();
        } catch (DiscoveryException) {
            return null;
        }
    }

    /** test or live, from the key's prefix. */
    public function getMode(): string
    {
        return $this->core->mode();
    }

    public function getBaseUrl(): string
    {
        return $this->core->baseUrl;
    }

    /** The raw answer of the last call (status, headers, requestId), or null before the first. */
    public function getLastResponse(): ?LastResponse
    {
        return $this->core->lastResponse;
    }

    /**
     * Checks a signed PDF or .p7m file. A file is a path, an SplFileInfo, a PSR-7 stream, a resource, or
     * ['name' => ..., 'contents' => ...].
     */
    public function verify(mixed $file, ?string $idempotencyKey = null): VerifyResponse
    {
        return $this->core->model(VerifyResponse::class, 'postVerify', [], null, null, [$file], $idempotencyKey);
    }

    /**
     * Any call by method and path, for a route this version does not name yet. Gives the decoded JSON (arrays), or a
     * Download when $binary is true.
     *
     *     $page = $client->request('GET', '/v1/envelopes', query: ['limit' => 5]);
     *
     * @param array<string, mixed> $query
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        mixed $body = null,
        mixed $files = null,
        ?string $idempotencyKey = null,
        bool $binary = false,
    ): mixed {
        return $this->core->send($method, $path, $query, $body, $files, $idempotencyKey, $binary);
    }

    /**
     * Every item of any list method, page by page:
     *
     *     foreach ($client->paginate([$client->webhookEndpoints, 'deliveries'], ['limit' => 50], 'whe_...') as $d) { ... }
     *
     * The list method gets the path arguments first, then the params. Pages with next_after follow after; pages
     * with next_cursor follow cursor.
     *
     * @param callable $listMethod
     * @param array<string, mixed> $params
     * @return \Generator<int, mixed, mixed, void>
     */
    public function paginate(callable $listMethod, array $params = [], mixed ...$pathArgs): \Generator
    {
        while (true) {
            $page = $listMethod(...[...\array_values($pathArgs), $params]);
            if ($page instanceof Model) {
                $raw = $page->toArray();
                $items = \get_object_vars($page)['data'] ?? [];
            } elseif (\is_array($page)) {
                $raw = $page;
                $items = $page['data'] ?? [];
            } else {
                return;
            }
            foreach (\is_array($items) ? $items : [] as $item) {
                yield $item;
            }
            if (\array_key_exists('next_after', $raw)) {
                $names = ['after', 'next_after'];
            } elseif (\array_key_exists('next_cursor', $raw)) {
                $names = ['cursor', 'next_cursor'];
            } else {
                return;
            }
            if (!Internal\Pager::goOn($raw['has_more'] ?? null, $raw[$names[1]], $params[$names[0]] ?? null)) {
                return;
            }
            $params[$names[0]] = $raw[$names[1]];
        }
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('A ZuvoSign client cannot be serialized: make a new one where you need it.');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->core->baseUrl, 'mode' => $this->core->mode()];
    }
}
