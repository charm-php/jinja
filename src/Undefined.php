<?php
namespace Charm\Jinja;

/**
 * The value of a name or attribute that does not exist (jinja2's Undefined): prints as nothing, is false, iterates as empty, and
 * raises an UndefinedError when an attribute of it is read or it is called. The environment's `undefined:` option picks a subclass:
 * StrictUndefined, ChainableUndefined, DebugUndefined.
 * $unsafe: what the sandbox refused (printing it gives nothing, anything else raises a SecurityError).
 * $of: the type of the object that lacked the attribute or item.
 */
class Undefined
{
    public function __construct(public readonly string $name = '', public readonly ?string $unsafe = null, public readonly ?string $of = null) {}

    /** how {{ undefined }} prints */
    public function print(): string { return ''; }

    /** called when the value is used as a value (printed apart): a strict undefined raises here */
    public function check(): void {}

    public function message(): string
    {
        return $this->of === null ? "'" . ($this->name ?: 'value') . "' is undefined" : "'{$this->of} object' has no attribute '{$this->name}'";
    }

    /** reading an attribute or item of an undefined value */
    public function attr(string $name): mixed
    {
        throw $this->unsafe !== null ? new SecurityError($this->unsafe) : new UndefinedError($this->message());
    }
}
