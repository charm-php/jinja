<?php
namespace Charm\Jinja;

/** @internal a Python dict (ordered); PHP arrays that are lists are lists. $call: the loop of {% for ... recursive %}, which is callable */
final class JDict
{
    public function __construct(public array $items = [], public ?\Closure $call = null) {}
}
