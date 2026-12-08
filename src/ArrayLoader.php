<?php
namespace Charm\Jinja;

/** Templates held in an array: name => source. */
final class ArrayLoader implements Loader
{
    /** @param array<string, string> $templates */
    public function __construct(private array $templates) {}

    public function source(string $name): ?string
    {
        return $this->templates[$name] ?? null;
    }
}
