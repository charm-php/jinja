<?php
namespace Charm\Jinja;

/** An attribute or item of it is undefined again, so `a.b.c` is empty when `a` is. */
class ChainableUndefined extends Undefined
{
    public function attr(string $name): mixed { return $this; }
}
