<?php
namespace Charm\Jinja;

/** @internal a callable value (a macro, a builtin, a bound method) */
final class JCallable
{
    public function __construct(public readonly \Closure $fn) {}
}
