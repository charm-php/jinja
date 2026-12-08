<?php
namespace Charm\Jinja;

/**
 * A Loader whose templates can be checked for changes without reading them (files: one stat).
 * The Environment uses it to find a compiled template in the cache without loading the source.
 */
interface Stamped extends Loader
{
    /** what the loader's templates are named relative to, stable between processes (a directory's real path) */
    public function identity(): string;

    /** a token that changes when the template does (file size and mtime), or null if there is no such template */
    public function stamp(string $name): ?string;
}
