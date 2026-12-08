<?php
namespace Charm\Jinja;

/** @internal a Python dict (ordered); PHP arrays that are lists are lists */
final class JDict
{
    public function __construct(public array $items = []) {}
}
