<?php

declare(strict_types=1);

namespace ZuvoSign\Internal;

/**
 * Walks every page of a list: cursor and next_cursor, or after and next_after for events. It stops when has_more is
 * false, when the next value is null, or when it repeats the one just used.
 *
 * @internal
 */
final class Pager
{
    /**
     * @template T
     * @param array<string, mixed> $params
     * @param \Closure(array<string, mixed>): array{0: list<T>, 1: bool, 2: mixed} $page items, has_more, the next value
     * @return \Generator<int, T, mixed, void>
     */
    public static function all(array $params, string $cursorParam, \Closure $page): \Generator
    {
        $query = $params;
        while (true) {
            [$items, $hasMore, $next] = $page($query);
            foreach ($items as $item) {
                yield $item;
            }
            if (!self::goOn($hasMore, $next, $query[$cursorParam] ?? null)) {
                return;
            }
            $query[$cursorParam] = $next;
        }
    }

    public static function goOn(mixed $hasMore, mixed $next, mixed $previous): bool
    {
        if ($hasMore !== true || $next === null || $next === $previous) {
            return false;
        }
        if (\is_scalar($next) && \is_scalar($previous) && (string) $next === (string) $previous) {
            return false;
        }
        return true;
    }
}
