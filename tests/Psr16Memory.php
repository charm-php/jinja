<?php
namespace Charm\Jinja\Tests;

/**
 * A minimal in-memory PSR-16 cache for the tests (psr/simple-cache is not a dependency, so this declares no interface when it is
 * absent; see CacheTest, which skips the PSR-16 test then).
 */
if (interface_exists(\Psr\SimpleCache\CacheInterface::class)) {
    final class Psr16Memory implements \Psr\SimpleCache\CacheInterface
    {
        public array $data = [];
        public int $gets = 0;
        public function get(string $key, mixed $default = null): mixed { $this->gets++; return $this->data[$key] ?? $default; }
        public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool { $this->data[$key] = $value; return true; }
        public function delete(string $key): bool { unset($this->data[$key]); return true; }
        public function clear(): bool { $this->data = []; return true; }
        public function getMultiple(iterable $keys, mixed $default = null): iterable { foreach ($keys as $k) yield $k => $this->get($k, $default); }
        public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool { foreach ($values as $k => $v) $this->set($k, $v); return true; }
        public function deleteMultiple(iterable $keys): bool { foreach ($keys as $k) unset($this->data[$k]); return true; }
        public function has(string $key): bool { return isset($this->data[$key]); }
    }
}
