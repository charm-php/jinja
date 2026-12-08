<?php
namespace Charm\Jinja;

/** @internal an undefined value; $unsafe set: what the sandbox refused (printing it gives nothing, anything else raises a SecurityError) */
final class JUndefined
{
    public function __construct(public readonly string $name = '', public readonly ?string $unsafe = null) {}
}
