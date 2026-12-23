<?php

declare(strict_types=1);

namespace ZuvoSign\Model;

/**
 * The base of every typed answer.
 *
 * A model is read-only. fromArray() never fails on an answer: a key this version does not know, or a value of an
 * unexpected kind, is kept in $extra under its own key, so toArray() gives back what the API sent.
 */
abstract class Model implements \JsonSerializable
{
    /** @param array<mixed> $data */
    abstract public static function fromArray(array $data): self;

    /** @return array<string, mixed> */
    abstract public function toArray(): array;

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $known
     * @return array<string, mixed>
     */
    protected static function unknown(array $data, array $known): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (!\in_array((string) $k, $known, true)) {
                $out[(string) $k] = $v;
            }
        }
        return $out;
    }

    /**
     * The value at $key, or null when it is absent or null. Sets $present to whether a non-null value is there.
     *
     * @param array<mixed> $data
     * @param-out bool $present
     */
    private static function at(array $data, string $key, ?bool &$present = null): mixed
    {
        $present = \array_key_exists($key, $data) && $data[$key] !== null;
        return $present ? $data[$key] : null;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return null
     */
    private static function keep(array $data, string $key, array &$extra): mixed
    {
        $extra[$key] = $data[$key];
        return null;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     */
    protected static function str(array $data, string $key, array &$extra): ?string
    {
        $v = self::at($data, $key, $present);
        if (!$present) {
            return null;
        }
        return \is_string($v) ? $v : self::keep($data, $key, $extra);
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     */
    protected static function int(array $data, string $key, array &$extra): ?int
    {
        $v = self::at($data, $key, $present);
        if (!$present) {
            return null;
        }
        if (\is_int($v)) {
            return $v;
        }
        if (\is_float($v) && \floor($v) === $v && \abs($v) < 9.007199254740992E15) {
            return (int) $v;
        }
        return self::keep($data, $key, $extra);
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     */
    protected static function num(array $data, string $key, array &$extra): int|float|null
    {
        $v = self::at($data, $key, $present);
        if (!$present) {
            return null;
        }
        return \is_int($v) || \is_float($v) ? $v : self::keep($data, $key, $extra);
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     */
    protected static function bool(array $data, string $key, array &$extra): ?bool
    {
        $v = self::at($data, $key, $present);
        if (!$present) {
            return null;
        }
        return \is_bool($v) ? $v : self::keep($data, $key, $extra);
    }

    /**
     * @template T of Model
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @param class-string<T> $class
     * @return T|null
     */
    protected static function model(array $data, string $key, array &$extra, string $class): ?Model
    {
        $v = self::at($data, $key, $present);
        if (!$present) {
            return null;
        }
        if (!\is_array($v) || !self::isObject($v)) {
            return self::keep($data, $key, $extra);
        }
        /** @var T */
        return $class::fromArray($v);
    }

    /**
     * @template T of Model
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @param class-string<T> $class
     * @return list<T>|null
     */
    protected static function models(array $data, string $key, array &$extra, string $class): ?array
    {
        $list = self::listAt($data, $key, $extra);
        if ($list === null) {
            return null;
        }
        $out = [];
        foreach ($list as $item) {
            if (!\is_array($item) || !self::isObject($item)) {
                return self::keep($data, $key, $extra);
            }
            /** @var T $m */
            $m = $class::fromArray($item);
            $out[] = $m;
        }
        return $out;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return list<string>|null
     */
    protected static function strs(array $data, string $key, array &$extra): ?array
    {
        $list = self::listAt($data, $key, $extra);
        if ($list === null) {
            return null;
        }
        foreach ($list as $item) {
            if (!\is_string($item)) {
                return self::keep($data, $key, $extra);
            }
        }
        /** @var list<string> $list */
        return $list;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return list<int>|null
     */
    protected static function ints(array $data, string $key, array &$extra): ?array
    {
        $list = self::listAt($data, $key, $extra);
        if ($list === null) {
            return null;
        }
        foreach ($list as $item) {
            if (!\is_int($item)) {
                return self::keep($data, $key, $extra);
            }
        }
        /** @var list<int> $list */
        return $list;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return list<int|float>|null
     */
    protected static function nums(array $data, string $key, array &$extra): ?array
    {
        $list = self::listAt($data, $key, $extra);
        if ($list === null) {
            return null;
        }
        foreach ($list as $item) {
            if (!\is_int($item) && !\is_float($item)) {
                return self::keep($data, $key, $extra);
            }
        }
        /** @var list<int|float> $list */
        return $list;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return list<bool>|null
     */
    protected static function bools(array $data, string $key, array &$extra): ?array
    {
        $list = self::listAt($data, $key, $extra);
        if ($list === null) {
            return null;
        }
        foreach ($list as $item) {
            if (!\is_bool($item)) {
                return self::keep($data, $key, $extra);
            }
        }
        /** @var list<bool> $list */
        return $list;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return list<list<int|float>>|null
     */
    protected static function numLists(array $data, string $key, array &$extra): ?array
    {
        $list = self::listAt($data, $key, $extra);
        if ($list === null) {
            return null;
        }
        foreach ($list as $row) {
            if (!\is_array($row) || !\array_is_list($row)) {
                return self::keep($data, $key, $extra);
            }
            foreach ($row as $item) {
                if (!\is_int($item) && !\is_float($item)) {
                    return self::keep($data, $key, $extra);
                }
            }
        }
        /** @var list<list<int|float>> $list */
        return $list;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return array<string, string>|null
     */
    protected static function strMap(array $data, string $key, array &$extra): ?array
    {
        $v = self::at($data, $key, $present);
        if (!$present) {
            return null;
        }
        if (!\is_array($v) || !self::isObject($v)) {
            return self::keep($data, $key, $extra);
        }
        $out = [];
        foreach ($v as $k => $item) {
            if (!\is_string($item)) {
                return self::keep($data, $key, $extra);
            }
            $out[(string) $k] = $item;
        }
        return $out;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return array<string, mixed>|null
     */
    protected static function map(array $data, string $key, array &$extra): ?array
    {
        $v = self::at($data, $key, $present);
        if (!$present) {
            return null;
        }
        if (!\is_array($v) || !self::isObject($v)) {
            return self::keep($data, $key, $extra);
        }
        $out = [];
        foreach ($v as $k => $item) {
            $out[(string) $k] = $item;
        }
        return $out;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return list<mixed>|null
     */
    protected static function list(array $data, string $key, array &$extra): ?array
    {
        return self::listAt($data, $key, $extra);
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     */
    protected static function mixed(array $data, string $key, array &$extra): mixed
    {
        return $data[$key] ?? null;
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $extra
     * @return list<mixed>|null
     */
    private static function listAt(array $data, string $key, array &$extra): ?array
    {
        $v = self::at($data, $key, $present);
        if (!$present) {
            return null;
        }
        if (!\is_array($v) || !\array_is_list($v)) {
            return self::keep($data, $key, $extra);
        }
        return $v;
    }

    /**
     * A JSON object as PHP decodes it: an array with string keys, or an empty one.
     *
     * @param array<mixed> $v
     */
    private static function isObject(array $v): bool
    {
        return $v === [] || !\array_is_list($v);
    }

    /**
     * The API's own keys again: models inside become arrays, optional keys that were absent stay absent, and what
     * fromArray() kept in $extra comes back as it was.
     *
     * @param array<string, mixed> $known
     * @param list<string> $optional
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected static function export(array $known, array $optional, array $extra): array
    {
        $out = [];
        foreach ($known as $k => $v) {
            if ($v === null && \in_array($k, $optional, true) && !\array_key_exists($k, $extra)) {
                continue;
            }
            $out[$k] = self::plain($v);
        }
        foreach ($extra as $k => $v) {
            $out[$k] = $v;
        }
        return $out;
    }

    private static function plain(mixed $v): mixed
    {
        if ($v instanceof Model) {
            return $v->toArray();
        }
        if (\is_array($v)) {
            return \array_map(static fn (mixed $x): mixed => self::plain($x), $v);
        }
        return $v;
    }
}
