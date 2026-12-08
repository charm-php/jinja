<?php
namespace Charm\Jinja;

/** Prints as the expression that was undefined: {{ missing }}. */
class DebugUndefined extends Undefined
{
    public function print(): string
    {
        return '{{ ' . ($this->of === null ? $this->name : "no such element: {$this->of} object['{$this->name}']") . ' }}';
    }
}
