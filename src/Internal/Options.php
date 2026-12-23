<?php

declare(strict_types=1);

namespace ZuvoSign\Internal;

use ZuvoSign\Exception\ConfigurationException;

/**
 * The key and the base URL, checked before any request with the same rules as the other ZuvoSign libraries.
 *
 * @internal
 */
final class Options
{
    public const DEFAULT_BASE_URL = 'https://api.zuvosign.com';
    public const KEY_PREFIXES = ['zs_test_', 'zs_live_'];
    public const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];

    /**
     * A variable of the environment: $_ENV, then $_SERVER, then getenv().
     *
     * @param array<string, string>|null $env
     */
    public static function env(string $name, ?array $env = null): ?string
    {
        if ($env !== null) {
            $v = $env[$name] ?? null;
            return \is_string($v) && $v !== '' ? $v : null;
        }
        foreach ([$_ENV[$name] ?? null, $_SERVER[$name] ?? null, \getenv($name)] as $v) {
            if (\is_string($v) && $v !== '') {
                return $v;
            }
        }
        return null;
    }

    /**
     * The key from the argument, else ZUVOSIGN_API_KEY, else ZUVOSIGN_KEY.
     *
     * @param array<string, string>|null $env
     */
    public static function apiKey(#[\SensitiveParameter] ?string $apiKey, ?array $env = null): string
    {
        $key = $apiKey ?? self::env('ZUVOSIGN_API_KEY', $env) ?? self::env('ZUVOSIGN_KEY', $env);
        if ($key === null || $key === '') {
            throw new ConfigurationException(
                'No API key. Pass apiKey: ..., or set ZUVOSIGN_API_KEY. Make a test key (zs_test_...) under Developers on zuvosign.com.',
                errorCode: 'missing_api_key',
            );
        }
        $key = \trim($key);
        if (!\str_starts_with($key, self::KEY_PREFIXES[0]) && !\str_starts_with($key, self::KEY_PREFIXES[1])) {
            throw new ConfigurationException(
                'This is not a ZuvoSign API key: a key starts with zs_test_ or zs_live_.',
                errorCode: 'invalid_api_key',
            );
        }
        if (\preg_match('/\s/u', $key) === 1 || \preg_match('/[\x00-\x20\x7f]/', $key) === 1 || \strlen($key) < 12) {
            throw new ConfigurationException('The API key looks cut or has spaces in it. Copy it again.', errorCode: 'invalid_api_key');
        }
        return $key;
    }

    /**
     * https only, except http for localhost, 127.0.0.1 and [::1], so a key never goes over the network in the clear.
     *
     * @param array<string, string>|null $env
     */
    public static function baseUrl(?string $baseUrl, ?array $env = null): string
    {
        $given = $baseUrl !== null && $baseUrl !== '' ? $baseUrl : (self::env('ZUVOSIGN_BASE_URL', $env) ?? self::DEFAULT_BASE_URL);
        $raw = \rtrim(\trim($given), '/');
        $u = \parse_url($raw);
        $scheme = \is_array($u) ? \strtolower($u['scheme'] ?? '') : '';
        $host = \is_array($u) ? \strtolower(\trim($u['host'] ?? '', '[]')) : '';
        if (!\is_array($u) || ($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            throw new ConfigurationException("The base URL '$raw' is not an http(s) URL.", errorCode: 'invalid_base_url');
        }
        if ($scheme === 'http' && !\in_array($host, self::LOCAL_HOSTS, true)) {
            throw new ConfigurationException(
                'The base URL must start with https:// (http:// only for localhost), so the key is never sent in the clear.',
                errorCode: 'invalid_base_url',
            );
        }
        if (isset($u['query']) || isset($u['fragment']) || isset($u['user']) || isset($u['pass'])) {
            throw new ConfigurationException('The base URL takes no query, fragment or user name.', errorCode: 'invalid_base_url');
        }
        return $raw;
    }
}
