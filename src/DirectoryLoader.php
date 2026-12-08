<?php
namespace Charm\Jinja;

/** Templates as files below a directory. Names may not leave it ("..", absolute paths). */
final class DirectoryLoader implements Stamped
{
    private readonly string $dir;

    public function __construct(string $dir)
    {
        $this->dir = realpath($dir) ?: rtrim($dir, '/\\');
    }

    public function identity(): string
    {
        return $this->dir;
    }

    public function stamp(string $name): ?string
    {
        $path = $this->path($name);
        $st = $path === null ? false : @stat($path);
        return $st === false || ($st['mode'] & 0170000) !== 0100000 ? null : $st['mtime'] . '.' . $st['size'];
    }

    private function path(string $name): ?string
    {
        if ($name === '' || $name[0] === '/' || str_contains($name, '\\') || in_array('..', explode('/', $name), true) || str_contains($name, "\0")) return null;
        return "{$this->dir}/$name";
    }

    public function source(string $name): ?string
    {
        $path = $this->path($name);
        return $path !== null && is_file($path) ? file_get_contents($path) : null;
    }
}
